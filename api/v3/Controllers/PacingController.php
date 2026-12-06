<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\AccountTimezone;
use Api\V3\Support\ReportFilter;
use Api\V3\Support\StatementHelpers;
use Prosper202\Report\LocalTime;
use Prosper202\Report\Pacing\PaceEngine;
use Prosper202\Report\Pacing\Pacing;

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

    /**
     * @param ?int $now the clock, for tests; time() when null
     */
    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly ?ReportsController $reports = null,
        private readonly ?int $now = null
    ) {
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
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone($timezone));
        $todayYmd = $today->format('Y-m-d');
        $todayDay = PaceEngine::dayOf($todayYmd);
        $fromDay = $todayDay - PaceEngine::HISTORY_DAYS;
        $fromYmd = PaceEngine::dateOf($fromDay);
        [$timeFrom, $timeTo] = self::historyBounds($fromDay * 86400, $todayDay * 86400, $timezone, $now);

        $filters = array_diff_key($params, array_flip(self::OWN_PARAMS));
        $reports = $this->reports ?? new ReportsController($this->db, $this->userId);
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
            $days[] = [
                'date' => $date,
                'cost' => (float) $row['total_cost'],
                'conversions' => (float) $row['total_leads'],
                'revenue' => (float) $row['total_income'],
                'revenue_recorded' => $revenueStatus === 1,
            ];
        }

        if ($unverifiedRevenue) {
            foreach ($days as $index => $day) {
                $days[$index]['revenue'] = 0.0;
                $days[$index]['revenue_recorded'] = false;
            }
        }
        $answer = Pacing::answer($days, $todayYmd, $asked);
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
