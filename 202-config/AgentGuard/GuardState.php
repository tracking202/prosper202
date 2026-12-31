<?php

declare(strict_types=1);

namespace Prosper202\AgentGuard;

use Prosper202\Conversion\Ledger\LedgerReportSql;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Report\AccountZone;
use Prosper202\Report\LateSales\LagCurve;

/**
 * The live state a decision is made on, read from the account's own data:
 * spend today and this month from the spend ledger, every ad platform's in
 * the policy's currency, with the day and month the account's (its time
 * zone, as the reports count them); spend per full hour for the spike
 * check; for the kill switch, the hours of clicks old enough to judge with
 * their spend, the sales and value their clicks have brought and the share
 * of their sales the measured delay says is in (salesHistory()); the kill
 * switch; the changes guarded keys made, and the budgets the caps add up
 * with those changes laid over them (countedBudgets()). Budgets come from
 * the caller (the ad platform's own answer), when the call needs them.
 *
 * What cannot be read is named in `unknown`, never read as zero: the gate
 * turns an allow that rested on it into an ask (CLAUDE.md #11).
 */
final class GuardState
{
    /** A click's sales count as final this many days after it; the delay is measured on clicks at least this old. */
    public const DELAY_HORIZON_DAYS = 30;
    /** The days of such clicks the delay is measured on, and of clicks a sale's value is measured on. */
    public const HISTORY_DAYS = 90;
    /** Fewer measured sales than this is no measurement: the delay, or a sale's value, is not known. */
    public const MIN_MEASURED_SALES = 20;
    /** The share of a click's sales that must be in before its hour is judged. */
    public const JUDGED_SHARE = 0.5;

    public function __construct(private readonly Connection $conn, private readonly GuardStore $store)
    {
    }

    /**
     * @param array<string, mixed> $policy a normalized policy
     * @param array{budgets: array<string, float>, paused_budgets: array<string, float>}|null $budgets
     * @param string|null $about the id of what the call changes, for its cooldown (GuardStore::changesSince())
     * @return array{state: array<string, mixed>, unknown: array<string, string>}
     */
    public function read(int $userId, array $policy, bool $killed, int $nowMs, ?array $budgets = null, ?string $budgetsUnknown = null, ?string $about = null): array
    {
        $unknown = [];
        $currency = (string) $policy['currency'];
        $now = intdiv($nowMs, 1000);
        $hourNow = $now - $now % 3600;
        [$todayStart, $monthStart, $monthDaysLeft] = self::accountCalendar(AccountZone::read($this->conn, $userId), $now);
        $k = $policy['kill_switch'];
        $a = $policy['anomaly'];
        $killHours = (int) ($k['hours'] ?: 6);
        $baseline = (int) ($a['baseline_hours'] ?: 24);

        if (!$this->syncsSpend($userId)) {
            $unknown['spend'] = 'No ad connection syncs its spend, so spend so far is not known.';
        }
        $spendToday = 0.0;
        $spendMonth = 0.0;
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

        // The spike check compares full hours: the hour under way has only part of its spend.
        $lastFull = $hourNow - 3600;
        $firstHour = $lastFull - $baseline * 3600;
        $spendByHour = $this->spendByHour($userId, $currency, $firstHour, $lastFull + 3600);
        $hours = [];
        for ($h = $firstHour; $h <= $lastFull; $h += 3600) {
            $hours[] = ['spend' => $spendByHour[$h] ?? 0.0];
        }

        $window = max(86400000, (int) ($policy['steps']['cooldown_hours'] * 3600000));
        $state = [
            'now' => $nowMs,
            'spend_today' => $spendToday,
            'spend_month' => $spendMonth,
            'month_days_left' => $monthDaysLeft,
            'killed' => $killed,
            'changes' => $this->store->changesSince($userId, $nowMs, $window, $about),
            'hours' => $hours,
        ];
        $cpaOn = $k['target_cpa'] > 0 && $k['cpa_multiple'] > 0;
        $roasOn = $k['roas_floor'] > 0;
        if ($cpaOn || $roasOn) {
            $unknown += $this->readKill($userId, $currency, $now, $killHours, $roasOn, $state);
        }
        if ($budgets !== null) {
            $state['budgets'] = $budgets['budgets'];
            $state['paused_budgets'] = $budgets['paused_budgets'];
            $state['counted_budgets'] = self::countedBudgets($budgets['budgets'], $budgets['paused_budgets'], $this->store->budgetChangesSince($userId, $nowMs));
        }
        if ($budgetsUnknown !== null) {
            $unknown['budgets'] = $budgetsUnknown;
        }

        return ['state' => $state, 'unknown' => $unknown];
    }

    /**
     * The start of the account's day and month and the days left in its
     * month after today, at $now in $timezone. A day starts at its own
     * midnight in the zone (CLAUDE.md #26, #29), never at UTC's.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    public static function accountCalendar(string $timezone, int $now): array
    {
        $zone = new \DateTimeZone($timezone);
        $local = (new \DateTimeImmutable('@' . $now))->setTimezone($zone);
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $local->format('Y-m-d'), $zone);
        $month = \DateTimeImmutable::createFromFormat('!Y-m-d', $local->format('Y-m-01'), $zone);
        if ($day === false || $month === false) {
            throw new \RuntimeException('The AI agent limits could not read the account\'s day in ' . $timezone);
        }

        return [$day->getTimestamp(), $month->getTimestamp(), (int) $local->format('t') - (int) $local->format('j')];
    }

    /**
     * The running budgets the caps add up: what the call read, with each
     * change logged as run in the last 24 hours laid over it, so a change
     * the platform's answer does not show yet still counts. A raise counts
     * at the larger of the two amounts, a campaign turned on moves from the
     * paused budgets, a campaign made counts at its logged budget, and one
     * the call did not list counts at its logged one. A pause takes nothing
     * away: a budget the call still lists stays counted. Over-counting
     * refuses a change it could have allowed; under-counting let two
     * changes checked on one stale read go over the cap together.
     *
     * @param array<string, float> $budgets
     * @param array<string, float> $paused
     * @param list<array{kind: string, campaign: ?string, to: ?float, log_id: int}> $changes oldest first
     * @return array<string, float>
     */
    public static function countedBudgets(array $budgets, array $paused, array $changes): array
    {
        $counted = $budgets;
        foreach ($changes as $c) {
            $id = $c['campaign'];
            $to = $c['to'];
            switch ($c['kind']) {
                case 'budget':
                    if ($id === null || $to === null) {
                        break;
                    }
                    if (array_key_exists($id, $counted)) {
                        $counted[$id] = max($counted[$id], $to);
                    } elseif (!array_key_exists($id, $paused)) {
                        $counted[$id] = $to;
                    }
                    break;
                case 'enable':
                    if ($id !== null && !array_key_exists($id, $counted) && array_key_exists($id, $paused)) {
                        $counted[$id] = $paused[$id];
                    }
                    break;
                case 'create':
                    if ($to !== null && $to > 0) {
                        $key = $id ?? 'made by logged change ' . $c['log_id'];
                        $counted[$key] = max($counted[$key] ?? 0.0, $to);
                    }
                    break;
            }
        }

        return $counted;
    }

    /**
     * Spend per hour start in [$from, $to), the policy's currency only.
     *
     * @return array<int, float>
     */
    private function spendByHour(int $userId, string $currency, int $from, int $to): array
    {
        $stmt = $this->conn->prepareWrite('SELECT hour_start, SUM(spend) AS spend FROM ' . TableRegistry::SPEND_LEDGER
            . ' WHERE user_id = ? AND hour_start >= ? AND hour_start < ? AND currency = ? GROUP BY hour_start');
        $this->conn->bind($stmt, 'iiis', [$userId, $from, $to, $currency]);
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $out[(int) $r['hour_start']] = (float) $r['spend'];
        }

        return $out;
    }

    /**
     * The kill switch's hours: the $killHours hours of clicks before the
     * newest ones too young for JUDGED_SHARE of their sales to be in, each
     * with its spend, the sales (clicks with a counted sale) and the value
     * its clicks have brought so far, and the share of their sales in by
     * now; and a sale's value dispersion for the return floor. Writes them
     * into $state and answers what is not known.
     *
     * @param array<string, mixed> $state
     * @return array<string, string>
     */
    private function readKill(int $userId, string $currency, int $now, int $killHours, bool $roasOn, array &$state): array
    {
        $unknown = [];
        $history = $this->salesHistory($userId, $currency, $now);
        if ($roasOn) {
            $v = $history['value'];
            if ($v['n'] >= self::MIN_MEASURED_SALES && $v['mean'] > 0) {
                $state['sale_value_dispersion'] = $v['m2'] / $v['mean'];
            } else {
                $unknown['sale_value'] = 'Sales in ' . $currency . ' from the last ' . self::HISTORY_DAYS . ' days\' clicks: ' . $v['n'] . ', fewer than the '
                    . self::MIN_MEASURED_SALES . ' with a value the return floor needs to know how much a sale\'s value varies, so return on spend is not judged yet.';
            }
        }
        $curve = $history['curve'];
        if ($curve === null) {
            $unknown['sales_delay'] = 'The delay from click to sale is measured on clicks ' . self::DELAY_HORIZON_DAYS . ' to ' . (self::DELAY_HORIZON_DAYS + self::HISTORY_DAYS)
                . ' days old, and ' . $history['measured'] . ' of the ' . self::MIN_MEASURED_SALES . ' sales it needs are there, so the kill switch cannot tell sales still to come from sales missing yet.';

            return $unknown;
        }
        $delayHours = (int) ceil($curve->daysTo(self::JUDGED_SHARE) * 24 - 1e-9);
        $lastEnd = intdiv($now - $delayHours * 3600, 3600) * 3600;
        $first = $lastEnd - $killHours * 3600;
        $spend = $this->spendByHour($userId, $currency, $first, $lastEnd);
        $sales = [];
        $value = [];
        $stmt = $this->conn->prepareWrite('SELECT cl.click_time - (cl.click_time % 3600) AS hour_start, cl.currency,'
            . ' COUNT(DISTINCT IF(cl.reverses_conv_id IS NULL, cl.click_id, NULL)) AS sales, SUM(cl.click_payout) AS value'
            . ' FROM 202_conversion_logs cl WHERE cl.user_id = ? AND cl.click_time >= ? AND cl.click_time < ? AND cl.conv_time <= ?'
            . ' AND ' . LedgerReportSql::countedPredicate('cl')
            . ' GROUP BY hour_start, cl.currency');
        $this->conn->bind($stmt, 'iiii', [$userId, $first, $lastEnd, $now]);
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $h = (int) $r['hour_start'];
            // A sale in another currency answers spend in that currency, which
            // is not counted either: counting it here would lower the cost per
            // sale of the policy's currency.
            if ((string) $r['currency'] === $currency) {
                $sales[$h] = ($sales[$h] ?? 0) + (int) $r['sales'];
                $value[$h] = ($value[$h] ?? 0.0) + (float) $r['value'];
                continue;
            }
            $other = (string) $r['currency'] !== '' ? (string) $r['currency'] : 'no recorded currency';
            if ((int) $r['sales'] !== 0) {
                $unknown['conv_currency'] = 'Some conversions are in ' . $other . ', not ' . $currency
                    . ', so cost per conversion over the kill switch\'s hours is not known.';
            }
            if ((float) $r['value'] != 0.0) {
                $unknown['value_currency'] = 'Some sales are in ' . $other
                    . ', not ' . $currency . ', so return on spend over the kill switch\'s hours is not known.';
            }
        }
        $hours = [];
        for ($h = $first; $h < $lastEnd; $h += 3600) {
            $hours[] = [
                'spend' => $spend[$h] ?? 0.0,
                'sales' => $sales[$h] ?? 0,
                'value' => $value[$h] ?? 0.0,
                'arrived' => $history['within_share'] * $curve->at(($now - ($h + 1800)) / 86400),
            ];
        }
        $state['kill_hours'] = $hours;
        $state['kill_delay_hours'] = $delayHours;

        return $unknown;
    }

    /**
     * What the account's past sales say: the delay from a click to its
     * first counted sale, over the clicks of HISTORY_DAYS days that are at
     * least DELAY_HORIZON_DAYS old (so each has had the horizon), as a
     * LagCurve, with the share of those sales that came within the horizon;
     * and the value a click with a sale brought, in $currency, over the
     * last HISTORY_DAYS days' clicks (n, mean, mean square; a negative net
     * value counts as 0).
     *
     * @return array{curve: ?LagCurve, measured: int, within_share: float, value: array{n: int, mean: float, m2: float}}
     */
    public function salesHistory(int $userId, string $currency, int $now): array
    {
        $horizon = self::DELAY_HORIZON_DAYS;
        $to = $now - $horizon * 86400;
        $from = $to - self::HISTORY_DAYS * 86400;
        // LagCurve::bucketOf(), in SQL: hourly under two days, daily after, -1 from the horizon on.
        $stmt = $this->conn->prepareWrite('SELECT CASE WHEN sale_lag >= ? THEN -1 WHEN sale_lag < ? THEN FLOOR(sale_lag / 3600) ELSE ? + FLOOR(sale_lag / 86400) END AS bucket, COUNT(*) AS sales'
            . ' FROM (SELECT GREATEST(MIN(CAST(cl.conv_time AS SIGNED)) - CAST(cl.click_time AS SIGNED), 0) AS sale_lag FROM 202_conversion_logs cl'
            . ' WHERE cl.user_id = ? AND cl.deleted = 0 AND cl.click_time >= ? AND cl.click_time < ? AND cl.reverses_conv_id IS NULL AND ' . LedgerReportSql::countedPredicate('cl')
            . ' GROUP BY cl.click_id, cl.click_time) lags GROUP BY bucket');
        $this->conn->bind($stmt, 'iiiiii', [$horizon * 86400, LagCurve::HOURLY_DAYS * 86400, LagCurve::HOURLY_DAYS * 24 - LagCurve::HOURLY_DAYS, $userId, $from, $to]);
        $buckets = [];
        $after = 0;
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $bucket = (int) $r['bucket'];
            if ($bucket < 0) {
                $after += (int) $r['sales'];
            } else {
                $buckets[$bucket] = (int) $r['sales'];
            }
        }
        $within = array_sum($buckets);
        $curve = $within >= self::MIN_MEASURED_SALES ? LagCurve::measured($buckets, $horizon) : null;

        $stmt = $this->conn->prepareWrite('SELECT COUNT(*) AS n, COALESCE(SUM(GREATEST(v, 0)), 0) AS total, COALESCE(SUM(POW(GREATEST(v, 0), 2)), 0) AS squares'
            . ' FROM (SELECT SUM(cl.click_payout) AS v FROM 202_conversion_logs cl WHERE cl.user_id = ? AND cl.deleted = 0 AND cl.currency = ? AND cl.click_time >= ? AND cl.conv_time <= ?'
            . ' AND ' . LedgerReportSql::countedPredicate('cl') . ' GROUP BY cl.click_id HAVING SUM(cl.reverses_conv_id IS NULL) > 0) sold');
        $this->conn->bind($stmt, 'isii', [$userId, $currency, $now - self::HISTORY_DAYS * 86400, $now]);
        $row = $this->conn->fetchOne($stmt);
        $n = $row === null ? 0 : (int) $row['n'];

        return [
            'curve' => $curve,
            'measured' => $within,
            'within_share' => $within + $after > 0 ? $within / ($within + $after) : 0.0,
            'value' => ['n' => $n, 'mean' => $n > 0 ? (float) $row['total'] / $n : 0.0, 'm2' => $n > 0 ? (float) $row['squares'] / $n : 0.0],
        ];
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
        if (isset($unknown['sales_delay'])) {
            $policy['kill_switch']['target_cpa'] = 0;
            $policy['kill_switch']['roas_floor'] = 0;
        }
        if (isset($unknown['sale_value'])) {
            $policy['kill_switch']['roas_floor'] = 0;
        }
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
                'value_currency', 'sale_value' => $k['roas_floor'] > 0,
                'sales_delay' => $kill,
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
