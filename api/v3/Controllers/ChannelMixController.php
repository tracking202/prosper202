<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\AccountTimezone;
use Api\V3\Support\QueryInt;
use Api\V3\Support\ReportFilter;
use Api\V3\Support\StatementHelpers;
use Prosper202\Database\Connection;
use Prosper202\Report\ChannelMix\ChannelMix;
use Prosper202\Report\ChannelMix\MixModel;
use Prosper202\Report\LateSales\LagCurve;

/**
 * GET /reports/channel-mix: what each traffic source's spend adds to total
 * sales, whichever clicks the sales are credited to, beside the sales its
 * own clicks are credited with; what its next dollar returns; and the one
 * budget move the model can stand behind.
 *
 * The weeks are the account's complete weeks (Monday to Sunday, in its
 * timezone) before this one: the last 104 unless `weeks` says otherwise,
 * under the report filters given. A week's spend is its clicks' cost by
 * traffic source, and its sales the account's total revenue or conversions
 * on that week's clicks. Nothing is read from any ad platform.
 *
 * Each week carries the share of its sales in by now, from the account's
 * delay from click to sale (ReportsController::salesDelayCurve()), so the
 * last weeks still collecting sales are left out of the fit.
 */
final class ChannelMixController
{
    use StatementHelpers;
    use AccountTimezone;

    /** A percentage: up to 100, up to 2 decimals, no sign. */
    private const string PERCENT = '[0-9]{1,3}(?:\.[0-9]{1,2})?';

    private const array OWN_PARAMS = ['weeks', 'sales', 'margin'];

    /** Weeks one grouped read asks for; halved while a read comes back cut short. */
    private const int CHUNK_WEEKS = 26;

    /** The days a click has to convert, and the days of older clicks the delay is measured on. */
    private const int DELAY_HORIZON_DAYS = 60;
    private const int DELAY_HISTORY_DAYS = 120;

    /**
     * @param ?int $now the clock, for tests; time() when null
     * @param ?int $reruns the model's reruns, for tests; null sizes them from the data
     */
    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly ?ReportsController $reports = null,
        private readonly ?int $now = null,
        private readonly ?int $reruns = null
    ) {
    }

    /**
     * The parameters /reports/channel-mix takes: every report filter but the
     * traffic source, which is what it splits by, and its own. No window: it
     * reads whole weeks back from this one.
     *
     * @return list<string>
     */
    public static function params(): array
    {
        return [
            ...array_values(array_diff(ReportFilter::filterNames(), ['ppc_network_id'])),
            ...self::OWN_PARAMS,
        ];
    }

    /**
     * @param array<string, mixed> $params the query string
     * @return array<string, mixed>
     */
    public function channelMix(array $params): array
    {
        foreach (ReportFilter::WINDOW as $name) {
            if (array_key_exists($name, $params)) {
                throw new ValidationException('Invalid ' . $name, [
                    $name => 'Not a parameter of this report: it reads whole weeks back from this one; set how many'
                        . ' with weeks (' . MixModel::MIN_WEEKS . ' to ' . MixModel::MAX_WEEKS . ')',
                ]);
            }
        }
        if (array_key_exists('ppc_network_id', $params)) {
            throw new ValidationException('Invalid ppc_network_id', [
                'ppc_network_id' => 'Not a parameter of this report: it splits sales across every traffic source,'
                    . ' so it reads them all',
            ]);
        }
        ReportFilter::rejectUnknown($params, self::params());

        $weeks = QueryInt::param(
            $params,
            'weeks',
            ChannelMix::DEFAULT_WEEKS,
            MixModel::MIN_WEEKS,
            MixModel::MAX_WEEKS,
            'complete weeks to read, back from this one'
        );
        $asked = [
            'sales' => self::measure($params),
            'margin' => self::margin($params),
        ];
        $now = $this->now ?? time();

        $zone = new \DateTimeZone($this->accountTimezone());
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->setTime(0, 0, 0);
        $thisMonday = $today->modify('-' . ((int) $today->format('N') - 1) . ' days');
        $mondays = [];
        for ($i = $weeks; $i >= 1; $i--) {
            $mondays[] = $thisMonday->modify("-$i weeks");
        }
        $keys = array_map(static fn (\DateTimeImmutable $d): string => $d->format('o-\WW'), $mondays);
        $position = array_flip($keys);

        $filters = array_diff_key($params, array_flip(self::OWN_PARAMS));
        $reports = $this->reports ?? new ReportsController($this->db, $this->userId);

        [$totals, $rows, $sources] = (new Connection($this->db))->atOneMoment(function () use ($reports, $filters, $mondays, $thisMonday, $position, $now): array {
            $totals = $reports->channelMixTotals($filters + [
                'interval' => 'week',
                'time_from' => (string) $mondays[0]->getTimestamp(),
                'time_to' => (string) ($thisMonday->getTimestamp() - 1),
            ]);
            if ($totals['truncated'] ?? true) {
                throw new DatabaseException('The weekly timeseries was cut short');
            }
            $curve = $reports->salesDelayCurve($filters, $now, self::DELAY_HORIZON_DAYS, self::DELAY_HISTORY_DAYS);
            $rows = array_map(static fn (\DateTimeImmutable $d): array => [
                'week' => $d->format('o-\WW'),
                'start' => $d->format('Y-m-d'),
                'revenue' => 0.0,
                'conversions' => 0.0,
                'arrived' => self::arrived($curve, $d, $now),
            ], $mondays);
            $seen = [];
            foreach ($totals['data'] as $row) {
                $i = self::weekOf($row, $position);
                if (isset($seen[$i])) {
                    throw new DatabaseException('The weekly timeseries answered a week twice');
                }
                $seen[$i] = true;
                $rows[$i]['revenue'] = (float) $row['total_income'];
                $rows[$i]['conversions'] = (float) $row['total_leads'];
            }

            $sources = [];
            foreach ($this->groupedRows($reports, $filters, $mondays, $thisMonday) as $row) {
                $i = self::weekOf($row, $position);
                $id = $row['group_id'];
                if ($id !== null && !is_int($id)) {
                    throw new DatabaseException('The weekly timeseries answered a traffic source that is not an id');
                }
                $key = $id === null ? 'none' : (string) $id;
                if (!isset($sources[$key])) {
                    $name = $id === null ? 'No traffic source' : trim((string) ($row['group_name'] ?? ''));
                    $sources[$key] = [
                        'id' => $id,
                        'name' => $name === '' ? 'Traffic source #' . $id : $name,
                        'spend' => [],
                        'revenue' => [],
                        'conversions' => [],
                    ];
                }
                foreach (['spend' => 'total_cost', 'revenue' => 'total_income', 'conversions' => 'total_leads'] as $field => $column) {
                    $value = (float) $row[$column];
                    if ($value != 0.0) {
                        $sources[$key][$field][$i] = ($sources[$key][$field][$i] ?? 0.0) + $value;
                    }
                }
            }

            return [$totals, $rows, $sources];
        });

        $trackedRevenue = [
            'total' => (float) ($totals['data'][0]['window_revenue'] ?? 0.0),
            'present' => (bool) ($totals['data'][0]['window_has_revenue'] ?? false),
            'currencyVerified' => !(bool) ($totals['data'][0]['window_unverified_revenue'] ?? false),
        ];

        return [
            'data' => ChannelMix::answer($rows, array_values($sources), $asked, $this->reruns, sparse: true, trackedRevenue: $trackedRevenue) + [
                'timezone' => $totals['timezone'],
                'currency' => $totals['currency'],
            ],
            'other_currencies' => $totals['other_currencies'],
        ] + array_intersect_key($totals, ['spend_ledger' => true]);
    }

    /**
     * Every week's rows by traffic source. A grouped read carries at most
     * ReportsController::TIMESERIES_MAX_ROWS rows, so the weeks are read in
     * runs, and a run that comes back cut short is read again in halves.
     * Each run's rows are handed on as it is read, so no more than one run's
     * rows are held at once, whatever the number of traffic sources.
     *
     * @param array<string, mixed> $filters
     * @param list<\DateTimeImmutable> $mondays
     * @return \Generator<int, array<string, mixed>>
     */
    private function groupedRows(
        ReportsController $reports,
        array $filters,
        array $mondays,
        \DateTimeImmutable $end
    ): \Generator {
        $runs = array_chunk($mondays, self::CHUNK_WEEKS);
        while ($runs !== []) {
            $run = array_shift($runs);
            $next = $mondays[array_search($run[count($run) - 1], $mondays, true) + 1] ?? $end;
            $series = $reports->timeseries($filters + [
                'interval' => 'week',
                'group_by' => 'ppc_network',
                'time_from' => (string) $run[0]->getTimestamp(),
                'time_to' => (string) ($next->getTimestamp() - 1),
            ]);
            if ($series['truncated'] ?? true) {
                if (count($run) === 1) {
                    throw new DatabaseException('The weekly timeseries by traffic source was cut short in one week');
                }
                array_unshift($runs, ...array_chunk($run, intdiv(count($run) + 1, 2)));
                continue;
            }
            foreach ($series['data'] as $row) {
                yield $row;
            }
        }
    }

    /**
     * The share of a week's sales in by $now: the delay curve at the age of
     * each of its days, from the middle of the day, averaged.
     */
    private static function arrived(LagCurve $curve, \DateTimeImmutable $monday, int $now): float
    {
        $sum = 0.0;
        for ($d = 0; $d < 7; $d++) {
            $sum += $curve->at(($now - $monday->modify("+$d days")->getTimestamp()) / 86400 - 0.5);
        }

        return $sum / 7;
    }

    /**
     * The position of a timeseries row's week among the weeks asked for.
     *
     * @param array<string, mixed> $row
     * @param array<string, int> $position
     */
    private static function weekOf(array $row, array $position): int
    {
        $week = $row['period'] ?? null;
        if (!is_string($week) || !isset($position[$week])) {
            throw new DatabaseException('The weekly timeseries answered a week outside the window');
        }

        return $position[$week];
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function measure(array $params): ?string
    {
        $value = $params['sales'] ?? '';
        if ($value === '') {
            return null;
        }
        if (!is_string($value) || !in_array($value, ChannelMix::MEASURES, true)) {
            throw new ValidationException('Invalid sales', [
                'sales' => 'Valid: ' . implode(', ', ChannelMix::MEASURES)
                    . ' (what counts as a sale; revenue when there is any, when not given)',
            ]);
        }

        return $value;
    }

    /**
     * The gross margin as a share, refused by name when it is not a plain
     * percentage above 0 and at most 100 (CLAUDE.md #4).
     *
     * @param array<string, mixed> $params
     */
    private static function margin(array $params): ?float
    {
        if (!array_key_exists('margin', $params) || $params['margin'] === '') {
            return null;
        }
        $raw = $params['margin'];
        $text = is_string($raw) ? trim($raw) : null;
        if (
            $text === null || preg_match('/^' . self::PERCENT . '$/D', $text) !== 1
            || (float) $text <= 0 || (float) $text > 100
        ) {
            throw new ValidationException('Invalid margin', [
                'margin' => 'Gross margin as a percentage above 0 and at most 100, with up to 2 decimals and no'
                    . ' % sign (60 or 42.5)',
            ]);
        }

        return (float) $text / 100;
    }
}
