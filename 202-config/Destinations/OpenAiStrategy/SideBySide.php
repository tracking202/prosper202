<?php

declare(strict_types=1);

namespace Prosper202\Destinations\OpenAiStrategy;

use Prosper202\Attribution\AttributionReports;
use Prosper202\Attribution\ModelRepository;
use Prosper202\Attribution\ModelType;
use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Database\Connection;
use Prosper202\Report\AccountZone;
use Prosper202\Setup\ChatGptAdsSource;

/**
 * The ChatGPT Ads traffic sources' conversions and revenue under last touch
 * beside a model that credits every touch, over one window: a ChatGPT ad
 * often starts a journey another click finishes, so last touch alone can
 * undercount it. The multi-touch model is the account's default when that
 * credits every touch, else its first active position-based, linear or
 * time-decay model; with none, the answer says how to add one.
 */
final class SideBySide
{
    private const array MULTI = [ModelType::POSITION_BASED, ModelType::LINEAR, ModelType::TIME_DECAY];

    public function __construct(private readonly Connection $conn)
    {
    }

    /** @return array<string, mixed> */
    public function read(int $userId, int $from, int $to): array
    {
        $models = (new ModelRepository($this->conn))->activeModels($userId);
        $last = null;
        $multi = null;
        $default = null;
        foreach ($models as $m) {
            if ($m->isDefault) {
                $default = $m;
            }
            if ($last === null && $m->type === ModelType::LAST_TOUCH) {
                $last = $m;
            }
        }
        if ($default !== null && in_array($default->type, self::MULTI, true)) {
            $multi = $default;
        }
        foreach (self::MULTI as $type) {
            foreach ($models as $m) {
                if ($multi === null && $m->type === $type) {
                    $multi = $m;
                }
            }
        }
        $out = ['last_touch_model' => $last?->name, 'multi_touch_model' => $multi?->name, 'sources' => [], 'notes' => []];
        if ($last === null || $multi === null || $default === null) {
            $out['notes'][] = $multi === null
                ? 'No active attribution model credits every touch, so there is nothing to compare last touch with. Add a position-based model under Attribution to see the ChatGPT ads that start journeys.'
                : 'No active last-touch model to compare with.';

            return $out;
        }
        $sources = $this->chatGptSources($userId);
        if ($sources === []) {
            $out['notes'][] = 'No traffic source is marked as ChatGPT Ads yet.';

            return $out;
        }
        $reports = new AttributionReports($this->conn);
        $report = $reports->breakdownAll($userId, $last->id, $multi->id, $default->id, 'traffic_source', $from, $to);
        $ledger = $reports->spendLedger(AccountZone::read($this->conn, $userId));
        if ($ledger !== null) {
            $out['spend_ledger'] = $ledger;
        }
        $money = $this->creditedMoney($userId, $last->id, $multi->id, $from, $to);
        $withheld = false;
        foreach ($report['rows'] as $row) {
            if (!isset($sources[(int) $row['key']])) {
                continue;
            }
            $source = $money[(int) $row['key']] ?? [];
            $counts = [];
            foreach (['last_touch' => $last->id, 'multi_touch' => $multi->id] as $model => $id) {
                $prefix = $id === $last->id ? '' : 'compare_';
                $count = $row[$prefix . 'attributed_conversions'];
                $amount = $row[$prefix . 'attributed_revenue'];
                $credit = $source[$id] ?? null;
                // The breakdown keeps each other currency's revenue beside the account's.
                $all = Amount::toUnits($amount ?? '0');
                foreach ($row[$prefix . 'other_currencies'] ?? [] as $other) {
                    $all += Amount::toUnits($other['attributed_revenue']);
                }
                // Credits can change between the breakdown and the currency read.
                $currency = $credit !== null && $credit['conversions'] === $count && Amount::toUnits($credit['revenue']) === $all
                    ? $credit['currency'] : null;
                if ($currency !== null) {
                    $amount = $credit['revenue'];
                }
                if ($currency === null && ($credit !== null || (float) $count !== 0.0 || (float) $amount !== 0.0)) {
                    $amount = null;
                    $withheld = true;
                }
                $counts[$model] = ['conversions' => $count, 'revenue' => $amount, 'currency' => $currency];
            }
            $out['sources'][] = [
                'ppc_account_id' => (int) $row['key'],
                'name' => (string) $row['name'],
                'clicks' => (int) $row['clicks'],
                'cost' => $row['cost'],
                'last_touch' => $counts['last_touch'],
                'multi_touch' => $counts['multi_touch'],
                'assisted_conversions' => (int) $row['assisted_conversions'],
            ];
        }
        if ($withheld) {
            $out['notes'][] = 'Revenue is null where credits changed or cannot be verified in one known currency. Conversion counts are retained.';
        }
        foreach ($out['sources'] as $s) {
            if ((float) $s['multi_touch']['conversions'] > (float) $s['last_touch']['conversions'] * 1.2 && (float) $s['multi_touch']['conversions'] >= 1) {
                $out['notes'][] = $s['name'] . ' gets more credit when every touch counts (' . $s['multi_touch']['conversions'] . ' against ' . $s['last_touch']['conversions']
                    . ' conversions): its ads start journeys that other clicks finish. Judge it with both in mind.';
            }
        }

        return $out;
    }

    /**
     * Rollups have no currency dimension. Check the underlying credits for
     * both models in one read using the breakdown's visit and time basis.
     * A missing ledger row must not make the other rows look homogeneous.
     *
     * @return array<int, array<int, array{conversions: string, revenue: string, currency: ?string}>>
     */
    private function creditedMoney(int $userId, int $last, int $multi, int $from, int $to): array
    {
        $stmt = $this->conn->prepareRead(
            "SELECT c.ppc_account_id, cr.model_id, SUM(cr.credit) AS conversions, SUM(cr.revenue) AS revenue,
                    MIN(COALESCE(cl.currency, '')) AS low_code, MAX(COALESCE(cl.currency, '')) AS high_code
             FROM 202_attribution_models m
             JOIN 202_attribution_credits cr ON cr.model_id = m.model_id
             JOIN 202_clicks c ON c.click_id = cr.click_id AND c.user_id = m.user_id
             LEFT JOIN 202_conversion_logs cl ON cl.conv_id = cr.conv_id AND cl.user_id = m.user_id
             WHERE m.user_id = ? AND cr.model_id IN (?, ?) AND cr.conv_time BETWEEN ? AND ?
               AND " . LatestVisit::isLatest('c') . '
             GROUP BY c.ppc_account_id, cr.model_id'
        );
        $this->conn->bind($stmt, 'iiiii', [$userId, $last, $multi, $from, $to]);
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $code = (string) $r['low_code'];
            $out[(int) $r['ppc_account_id']][(int) $r['model_id']] = [
                'conversions' => (string) $r['conversions'],
                'revenue' => (string) $r['revenue'],
                'currency' => $code !== '' && $code === $r['high_code'] ? $code : null,
            ];
        }

        return $out;
    }

    /** @return array<int, true> the account's traffic sources (ppc_account_id) of a ChatGPT Ads network */
    private function chatGptSources(int $userId): array
    {
        $stmt = $this->conn->prepareRead('SELECT a.ppc_account_id FROM 202_ppc_accounts a'
            . ' JOIN 202_ppc_networks n ON n.ppc_network_id = a.ppc_network_id AND n.user_id = a.user_id'
            . ' WHERE a.user_id = ? AND n.ppc_network_platform = ? AND a.ppc_account_deleted = 0');
        $this->conn->bind($stmt, 'is', [$userId, ChatGptAdsSource::PLATFORM]);
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $out[(int) $r['ppc_account_id']] = true;
        }

        return $out;
    }
}
