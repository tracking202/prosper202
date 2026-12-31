<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\AccountTimezone;
use Api\V3\Support\ReportFilter;
use Api\V3\Support\StatementHelpers;
use Prosper202\Database\Connection;
use Prosper202\Report\LocalTime;
use Prosper202\Report\Pacing\PaceEngine;
use Prosper202\Report\Pacing\Pacing;
use Prosper202\Spend\LedgerCost;

/**
 * GET /reports/pacing: where this month's spend lands at today's pace, the
 * chance it passes a monthly budget, and the average daily budget for the
 * days left that lands it on that budget, or on a target cost per sale
 * where that binds first.
 *
 * The month is the account's current one, in its timezone, and the days are
 * its own: the last 63 days through yesterday, by day, under the report
 * filters given (one traffic source, one campaign...). Today counts as a day
 * left, since it is not over. Nothing is read from any ad platform: the
 * caller gives the budget, the target and the current daily budget.
 */
final class PacingController
{
    use StatementHelpers;
    use AccountTimezone;

    /** A money figure: digits, up to 2 decimals, no sign or thousands separators. */
    private const string MONEY = '[0-9]{1,12}(?:\.[0-9]{1,2})?';

    private const array OWN_PARAMS = ['budget', 'target_cpa', 'daily_budget', 'platform'];

    /** A platform whose spend data is older than this many days is taken to have stopped, not to lag. */
    public const int STALE_DAYS = 14;

    /** A day counts as complete once this share of its expected sales has arrived. */
    public const float ARRIVED = 0.95;

    /** @var \Closure(int, int, string, string): array<string, float> */
    private readonly \Closure $unallocated;

    /**
     * @param ?int $now the clock, for tests; time() when null
     * @param bool $assumeBudget with no budget asked, plan against last month's spend (the page's
     *        first look); the API never assumes one
     * @param ?\Closure(int, int, string, string): array<string, float> $unallocated the spend no click
     *        carries per day (LedgerCost::unallocatedByDay() on this connection by default)
     */
    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly ?ReportsController $reports = null,
        private readonly ?int $now = null,
        private readonly bool $assumeBudget = false,
        ?\Closure $unallocated = null
    ) {
        $this->unallocated = $unallocated ?? fn (int $from, int $to, string $currency, string $timezone): array
            => LedgerCost::unallocatedByDay(new Connection($this->db), $this->userId, $from, $to, $currency, $timezone);
    }

    /**
     * The parameters /reports/pacing takes: every report filter, and its own.
     * No window: the month is the current one.
     *
     * @return list<string>
     */
    public static function params(): array
    {
        return [...ReportFilter::filterNames(), ...self::OWN_PARAMS];
    }

    /**
     * @param array<string, mixed> $params the query string
     * @return array<string, mixed>
     */
    public function pacing(array $params): array
    {
        foreach (ReportFilter::WINDOW as $name) {
            if (array_key_exists($name, $params)) {
                throw new ValidationException('Invalid ' . $name, [
                    $name => 'Not a parameter of this report: it paces the current month, from the last '
                        . PaceEngine::HISTORY_DAYS . ' days through yesterday',
                ]);
            }
        }
        ReportFilter::rejectUnknown($params, self::params());

        $asked = [
            'budget' => self::money($params, 'budget'),
            'target_cpa' => self::money($params, 'target_cpa'),
            'daily_budget' => self::money($params, 'daily_budget'),
            'platform' => self::platform($params),
        ];

        $now = $this->now ?? time();
        $timezone = $this->accountTimezone();
        $zone = new \DateTimeZone($timezone);
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone);
        $todayYmd = $today->format('Y-m-d');
        $todayDay = PaceEngine::dayOf($todayYmd);
        $fromDay = $todayDay - PaceEngine::HISTORY_DAYS;
        $fromYmd = PaceEngine::dateOf($fromDay);
        [$timeFrom, $timeTo] = self::historyBounds($fromDay * 86400, $todayDay * 86400, $timezone, $now);

        $filters = array_diff_key($params, array_flip(self::OWN_PARAMS));
        $reports = $this->reports ?? new ReportsController($this->db, $this->userId);
        [$series, $days, $unverifiedRevenue, $context] = (new Connection($this->db))->atOneMoment(function () use ($reports, $filters, $timeFrom, $timeTo, $fromYmd, $todayYmd, $timezone, $zone, $today, $now): array {
            $series = $reports->pacingDays($filters + [
                'interval' => 'day',
                'time_from' => (string) $timeFrom,
                'time_to' => (string) $timeTo,
            ]);
            if ($series['truncated'] ?? true) {
                throw new DatabaseException('The daily timeseries was cut short');
            }

            $days = [];
            $previous = '';
            $unverifiedRevenue = false;
            foreach ($series['data'] as $row) {
                $date = $row['period'] ?? null;
                $isDay = is_string($date) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date) === 1;
                if (!$isDay || $date <= $previous) {
                    throw new DatabaseException('The daily timeseries answered an invalid or out-of-order day');
                }
                $previous = $date;
                // If a clock rolls back into yesterday, today's first few minutes can
                // fall between two in-range intervals in the enclosing UTC query.
                if ($date < $fromYmd || $date >= $todayYmd) {
                    continue;
                }
                $revenueStatus = (int) ($row['revenue_status'] ?? 0);
                $unverifiedRevenue = $unverifiedRevenue || $revenueStatus === 2;
                $days[$date] = [
                    'date' => $date,
                    'cost' => (float) $row['total_cost'],
                    'conversions' => (float) $row['total_leads'],
                    'revenue' => (float) $row['total_income'],
                    'revenue_recorded' => $revenueStatus === 1,
                ];
            }

            if ($unverifiedRevenue) {
                foreach ($days as $date => $day) {
                    $days[$date]['revenue'] = 0.0;
                    $days[$date]['revenue_recorded'] = false;
                }
            }
            $context = ['filtered' => self::filtered($filters), 'assume_budget' => $this->assumeBudget];
            $ledger = $series['spend_ledger'] ?? null;
            if (is_array($ledger)) {
                $context += $this->spendThrough($ledger, $zone, $today->setTime(0, 0, 0));
                // Spend no click carries is the account's, in no filtered view.
                $unallocated = ($this->unallocated)($timeFrom, $timeTo, (string) $series['currency'], $timezone);
                $context['unallocated'] = $unallocated;
                if (!$context['filtered']) {
                    foreach ($unallocated as $date => $spend) {
                        if ($date < $fromYmd || $date >= $todayYmd) {
                            throw new DatabaseException('Unallocated spend answered a day outside the window');
                        }
                        $days[$date] ??= ['date' => $date, 'cost' => 0.0, 'conversions' => 0.0, 'revenue' => 0.0, 'revenue_recorded' => false];
                        $days[$date]['cost'] += $spend;
                    }
                    ksort($days);
                }
            }
            $context += $this->lateSales($reports, $filters, $now, $days);

            return [$series, $days, $unverifiedRevenue, $context];
        });
        $answer = Pacing::answer(array_values($days), $todayYmd, $asked, $context);
        if ($unverifiedRevenue) {
            $answer['notes'][] = 'Revenue and ROAS are unavailable because some revenue could not be verified in the account currency.';
        }

        return [
            'data' => $answer + [
                'today' => $todayYmd,
                'timezone' => $series['timezone'],
                'currency' => $series['currency'],
            ],
            'other_currencies' => $series['other_currencies'],
        ] + array_intersect_key($series, ['spend_ledger' => true]);
    }

    /**
     * Enclose the instants whose local date falls in the given half-open wall-clock range.
     * Intersect it with each constant-offset interval, so a skipped midnight does not shift
     * the other bound and a repeated midnight is included only on the correct day.
     *
     * @return array{0: int, 1: int} inclusive Unix seconds for the report query
     */
    private static function historyBounds(int $wallFrom, int $wallTo, string $timezone, int $now): array
    {
        $offsets = LocalTime::offsets($timezone, $now);
        // The first offset applies from the beginning of time, even when the list starts at epoch 0.
        $from = null;
        $to = null;
        foreach ($offsets as $i => [$start, $offset]) {
            $intervalFrom = $i === 0 ? $wallFrom - $offset : max($start, $wallFrom - $offset);
            $intervalTo = min($offsets[$i + 1][0] ?? $now + 1, $wallTo - $offset, $now + 1);
            if ($intervalFrom < $intervalTo) {
                $from ??= $intervalFrom;
                $to = $intervalTo - 1;
            }
        }
        if ($from === null || $to === null) {
            throw new \LogicException('The pacing history window has no instants');
        }

        return [$from, $to];
    }

    /**
     * The last day the spend ledger holds every hour of, for each platform
     * that wrote to it in the last STALE_DAYS days: the days after it are
     * costed partly at click CPC (LedgerCost), so they are forecast rather
     * than read. A platform with nothing newer is named, not waited for: it
     * may have stopped spending.
     *
     * @param array<string, mixed> $ledger timeseries()'s spend_ledger
     * @return array{spend_through: ?string, stale_platforms: array<string, string>}
     */
    private function spendThrough(array $ledger, \DateTimeZone $zone, \DateTimeImmutable $today): array
    {
        $cutoff = $today->modify('-' . self::STALE_DAYS . ' days')->getTimestamp();
        $through = null;
        $stale = [];
        foreach ($ledger['reaches_by_platform'] ?? [] as $platform => $reaches) {
            if (!is_int($reaches)) {
                throw new DatabaseException('The spend ledger answered a reach that is not a time');
            }
            // A day is whole once the ledger reaches its end: the day before
            // the one the reach falls in.
            $day = (new \DateTimeImmutable('@' . $reaches))->setTimezone($zone)->setTime(0, 0, 0)->modify('-1 day');
            if ($reaches < $cutoff) {
                $stale[(string) $platform] = $day->format('Y-m-d');
                continue;
            }
            $through = $through === null || $day < $through ? $day : $through;
        }

        return ['spend_through' => $through?->format('Y-m-d'), 'stale_platforms' => $stale];
    }

    /**
     * The sales still to come on each recent day's clicks, from
     * GET /reports/late-sales over the last RATE_DAYS days and today: what the
     * conversion rate and the month's sales add to the sales seen. A day the
     * late-sales estimate cannot judge is read as it stands.
     *
     * @param array<string, mixed> $filters
     * @param array<string, array<string, mixed>> $days
     * @return array{late_sales: string, to_come?: array<string, array<string, float|bool>>}
     */
    private function lateSales(ReportsController $reports, array $filters, int $now, array $days): array
    {
        if ($days === []) {
            return ['late_sales' => 'none'];
        }
        try {
            $late = $reports->lateSales($filters + ['days' => (string) (PaceEngine::RATE_DAYS + 1)], $now);
        } catch (ValidationException) {
            // Too many traffic sources for one read: the days stand as seen.
            return ['late_sales' => 'too_many_sources'];
        }
        $toCome = [];
        $unknown = false;
        foreach ($late['data']['days'] as $day) {
            $date = (string) $day['date'];
            if (!isset($days[$date])) {
                continue;
            }
            if (!$day['estimate_known']) {
                $unknown = true;
                continue;
            }
            $spread = ((float) $day['sales_high'] - (float) $day['sales_low']) / (2 * 1.2816);
            $toCome[$date] = [
                'to_come' => max(0.0, (float) $day['sales_to_come']),
                'variance' => max((float) $day['sales_to_come'], $spread * $spread),
                'income_to_come' => max(0.0, (float) $day['income_expected'] - (float) $day['total_income']),
                'complete' => (float) $day['share_arrived'] >= self::ARRIVED,
            ];
        }

        return ['late_sales' => $unknown ? 'partly_unknown' : 'measured', 'to_come' => $toCome];
    }

    /** Whether a report filter narrows the days to part of the account. @param array<string, mixed> $filters */
    private static function filtered(array $filters): bool
    {
        foreach ($filters as $value) {
            if ($value !== '' && $value !== null && $value !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * One optional money figure, refused by name when it is not a plain
     * number above zero (CLAUDE.md #4).
     *
     * @param array<string, mixed> $params
     */
    private static function money(array $params, string $name): ?float
    {
        if (!array_key_exists($name, $params) || $params[$name] === '') {
            return null;
        }
        $raw = $params[$name];
        $text = is_string($raw) ? trim($raw) : null;
        if ($text === null || preg_match('/^' . self::MONEY . '$/D', $text) !== 1 || (float) $text <= 0) {
            throw new ValidationException('Invalid ' . $name, [
                $name => 'A number above zero with up to 2 decimals and no currency sign or thousands separators'
                    . ' (45000 or 52.5)',
            ]);
        }

        return (float) $text;
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function platform(array $params): string
    {
        $value = $params['platform'] ?? '';
        if ($value === '') {
            return 'none';
        }
        if (!is_string($value) || !in_array($value, Pacing::PLATFORMS, true)) {
            throw new ValidationException('Invalid platform', [
                'platform' => 'Valid: ' . implode(', ', Pacing::PLATFORMS)
                    . ' (whose budget rules cap a day and the month)',
            ]);
        }

        return $value;
    }
}
