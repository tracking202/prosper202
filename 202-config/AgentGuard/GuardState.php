<?php

declare(strict_types=1);

namespace Prosper202\AgentGuard;

use Prosper202\Conversion\Ledger\LedgerReportSql;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * The live state a decision is made on, read from the account's own data:
 * spend today and this month (UTC days, as the guard's monthly projection
 * counts them) and per hour from the spend ledger, conversions and their
 * value per hour from the conversion ledger, the kill switch, and the
 * changes guarded keys made. Budgets come from the caller (the ad
 * platform's own answer), when the call needs them.
 *
 * What cannot be read is named in `unknown`, never read as zero: the gate
 * turns an allow that rested on it into an ask (CLAUDE.md #11).
 */
final class GuardState
{
    public function __construct(private readonly Connection $conn, private readonly GuardStore $store)
    {
    }

    /**
     * @param array<string, mixed> $policy a normalized policy
     * @param array{budgets: array<string, float>, paused_budgets: array<string, float>}|null $budgets
     * @return array{state: array<string, mixed>, unknown: array<string, string>}
     */
    public function read(int $userId, array $policy, bool $killed, int $nowMs, ?array $budgets = null, ?string $budgetsUnknown = null): array
    {
        $unknown = [];
        $currency = (string) $policy['currency'];
        $now = intdiv($nowMs, 1000);
        $hourNow = $now - $now % 3600;
        $todayStart = $now - $now % 86400;
        $monthStart = gmmktime(0, 0, 0, (int) gmdate('n', $now), 1, (int) gmdate('Y', $now));
        $k = $policy['kill_switch'];
        $a = $policy['anomaly'];
        $killHours = (int) ($k['hours'] ?: 6);
        $baseline = (int) ($a['baseline_hours'] ?: 24);
        $hourCount = max($killHours, $baseline + 1);
        $firstHour = $hourNow - ($hourCount - 1) * 3600;

        if (!$this->syncsSpend($userId)) {
            $unknown['spend'] = 'No ad connection syncs its spend, so spend so far is not known.';
        }
        $spendToday = 0.0;
        $spendMonth = 0.0;
        $hourSpend = array_fill(0, $hourCount, 0.0);
        $stmt = $this->conn->prepareWrite('SELECT currency, SUM(IF(hour_start >= ?, spend, 0)) AS today, SUM(spend) AS month FROM '
            . TableRegistry::SPEND_LEDGER . ' WHERE user_id = ? AND hour_start >= ? GROUP BY currency');
        $this->conn->bind($stmt, 'iii', [$todayStart, $userId, $monthStart]);
        foreach ($this->conn->fetchAll($stmt) as $r) {
            if ((string) $r['currency'] !== $currency) {
                $unknown['spend_currency'] = 'Some spend is in ' . (string) $r['currency'] . ', not the policy\'s ' . $currency . ', and is not counted against the caps.';
                continue;
            }
            $spendToday += (float) $r['today'];
            $spendMonth += (float) $r['month'];
        }

        $stmt = $this->conn->prepareWrite('SELECT hour_start, SUM(spend) AS spend FROM ' . TableRegistry::SPEND_LEDGER
            . ' WHERE user_id = ? AND hour_start >= ? AND hour_start <= ? AND currency = ? GROUP BY hour_start');
        $this->conn->bind($stmt, 'iiis', [$userId, $firstHour, $hourNow, $currency]);
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $i = intdiv((int) $r['hour_start'] - $firstHour, 3600);
            if ($i >= 0 && $i < $hourCount) {
                $hourSpend[$i] += (float) $r['spend'];
            }
        }

        $hourConv = array_fill(0, $hourCount, 0.0);
        $hourValue = array_fill(0, $hourCount, 0.0);
        $stmt = $this->conn->prepareWrite('SELECT cl.conv_time - (cl.conv_time % 3600) AS hour_start, cl.currency,'
            . ' SUM(cl.reverses_conv_id IS NULL) AS conv, SUM(cl.click_payout) AS value'
            . ' FROM 202_conversion_logs cl WHERE cl.user_id = ? AND cl.conv_time >= ? AND cl.conv_time < ?'
            . ' AND ' . LedgerReportSql::countedPredicate('cl')
            . ' GROUP BY hour_start, cl.currency');
        $this->conn->bind($stmt, 'iii', [$userId, $firstHour, $hourNow + 3600]);
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $i = intdiv((int) $r['hour_start'] - $firstHour, 3600);
            if ($i < 0 || $i >= $hourCount) {
                continue;
            }
            // A sale in another currency answers spend in that currency, which
            // is not counted either: counting it here would lower the cost per
            // conversion of the policy's currency.
            if ((string) $r['currency'] === $currency) {
                $hourConv[$i] += (float) $r['conv'];
                $hourValue[$i] += (float) $r['value'];
                continue;
            }
            // Only the kill switch's own hours decide what it does not know.
            if ($i < $hourCount - $killHours) {
                continue;
            }
            $other = (string) $r['currency'] !== '' ? (string) $r['currency'] : 'no recorded currency';
            if ((float) $r['conv'] != 0.0) {
                $unknown['conv_currency'] = 'Some conversions are in ' . $other . ', not ' . $currency
                    . ', so cost per conversion over the kill switch\'s hours is not known.';
            }
            if ((float) $r['value'] != 0.0) {
                $unknown['value_currency'] = 'Some sales are in ' . $other
                    . ', not ' . $currency . ', so return on spend over the kill switch\'s hours is not known.';
            }
        }
        $hours = [];
        for ($i = 0; $i < $hourCount; $i++) {
            $hours[] = ['spend' => $hourSpend[$i], 'conv' => $hourConv[$i], 'value' => $hourValue[$i]];
        }

        $window = max(86400000, (int) ($policy['steps']['cooldown_hours'] * 3600000));
        $state = [
            'now' => $nowMs,
            'spend_today' => $spendToday,
            'spend_month' => $spendMonth,
            'killed' => $killed,
            'changes' => $this->store->changesSince($userId, $nowMs, $window),
            'hours' => $hours,
        ];
        if ($budgets !== null) {
            $state['budgets'] = $budgets['budgets'];
            $state['paused_budgets'] = $budgets['paused_budgets'];
        }
        if ($budgetsUnknown !== null) {
            $unknown['budgets'] = $budgetsUnknown;
        }

        return ['state' => $state, 'unknown' => $unknown];
    }

    /**
     * The policy the kill switch is judged by: a rule whose figures are not
     * known is left out, so it neither trips nor is kept on (an allow that
     * rests on it asks, through relevantUnknowns()). Without this, sales in
     * another currency read as no sales, and the cost-per-conversion rule
     * tripped on every write.
     *
     * @param array<string, mixed> $policy
     * @param array<string, string> $unknown
     * @return array<string, mixed>
     */
    public static function killPolicy(array $policy, array $unknown): array
    {
        if (isset($unknown['conv_currency'])) {
            $policy['kill_switch']['target_cpa'] = 0;
        }
        if (isset($unknown['value_currency'])) {
            $policy['kill_switch']['roas_floor'] = 0;
        }

        return $policy;
    }

    /**
     * Which unknowns an allow rests on, for a tool of this kind under this
     * policy. Pausing never rests on any: it only lowers spend.
     *
     * @param array<string, mixed> $policy
     * @param array<string, string> $unknown
     * @return array<string, string>
     */
    public static function relevantUnknowns(array $policy, string $kind, array $unknown): array
    {
        if (in_array($kind, ['pause', 'read'], true)) {
            return [];
        }
        $c = $policy['caps'];
        $k = $policy['kill_switch'];
        $caps = $c['daily_spend'] > 0 || $c['monthly_spend'] > 0;
        $kill = ($k['target_cpa'] > 0 && $k['cpa_multiple'] > 0) || $k['roas_floor'] > 0;
        $spike = $policy['anomaly']['spend_multiple'] > 0;
        $grows = in_array($kind, ['budget', 'enable', 'create'], true);
        $out = [];
        foreach ($unknown as $what => $why) {
            $matters = match ($what) {
                'spend', 'spend_currency' => $kill || ($grows || $kind === 'bid') && ($caps || $spike),
                'conv_currency' => $k['target_cpa'] > 0 && $k['cpa_multiple'] > 0,
                'value_currency' => $k['roas_floor'] > 0,
                'budgets' => $grows && ($caps || ($kind === 'enable' && $c['campaign_daily_budget'] > 0)),
                default => true,
            };
            if ($matters) {
                $out[$what] = $why;
            }
        }

        return $out;
    }

    private function syncsSpend(int $userId): bool
    {
        $stmt = $this->conn->prepareWrite('SELECT COUNT(*) AS n FROM 202_ad_spend_sync s'
            . ' JOIN 202_ad_connections c ON c.connection_id = s.connection_id AND c.user_id = s.user_id'
            . ' WHERE s.user_id = ? AND s.enabled = 1 AND c.deleted_at IS NULL');
        $this->conn->bind($stmt, 'i', [$userId]);
        $row = $this->conn->fetchOne($stmt);

        return $row !== null && (int) $row['n'] > 0;
    }
}
