<?php

declare(strict_types=1);

namespace Prosper202\Destinations\OpenAiStrategy;

use Prosper202\Attribution\AttributionReports;
use Prosper202\Attribution\ModelRepository;
use Prosper202\Attribution\ModelType;
use Prosper202\Database\Connection;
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
        $all = (new AttributionReports($this->conn))->breakdownAll($userId, $last->id, $multi->id, $default->id, 'traffic_source', $from, $to);
        foreach ($all['rows'] as $row) {
            if (!isset($sources[(int) $row['key']])) {
                continue;
            }
            $out['sources'][] = [
                'ppc_account_id' => (int) $row['key'],
                'name' => (string) $row['name'],
                'clicks' => (int) $row['clicks'],
                'cost' => $row['cost'],
                'last_touch' => ['conversions' => $row['attributed_conversions'], 'revenue' => $row['attributed_revenue']],
                'multi_touch' => ['conversions' => $row['compare_attributed_conversions'], 'revenue' => $row['compare_attributed_revenue']],
                'assisted_conversions' => (int) $row['assisted_conversions'],
            ];
        }
        foreach ($out['sources'] as $s) {
            if ((float) $s['multi_touch']['conversions'] > (float) $s['last_touch']['conversions'] * 1.2 && (float) $s['multi_touch']['conversions'] >= 1) {
                $out['notes'][] = $s['name'] . ' gets more credit when every touch counts (' . $s['multi_touch']['conversions'] . ' against ' . $s['last_touch']['conversions']
                    . ' conversions): its ads start journeys that other clicks finish. Judge it with both in mind.';
            }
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
