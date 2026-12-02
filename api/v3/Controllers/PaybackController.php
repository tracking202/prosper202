<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\HttpException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\AccountTimezone;
use Api\V3\Support\PageRows;
use Api\V3\Support\QueryInt;
use Api\V3\Support\StatementHelpers;
use Api\V3\Support\TimeBound;
use Prosper202\Database\Connection;
use Prosper202\Ltv\Payback\PaybackEngine;
use Prosper202\Ltv\Payback\PaybackMeasures;
use Prosper202\Ltv\Payback\PaybackReport;

/**
 * GET /reports/payback: how many months each traffic source takes to pay back
 * what a customer cost, and its lifetime value against that cost
 * (PaybackReport). The cost is the reports' (GET /reports/breakdown, the
 * spend ledger's where it has the hour) over the window; the revenue per
 * account, churn and expansion are the source's customers' as they stand.
 *
 * Prosper202 does not know a business's gross margin, so it is asked for
 * (gross_margin_pct): a payback on revenue rather than gross profit is
 * shorter than the real one by the margin, and reads as the real one.
 */
class PaybackController
{
    use StatementHelpers;
    use AccountTimezone;

    public const array PARAMS = [
        'by', 'period', 'time_from', 'time_to', 'gross_margin_pct', 'other_spend',
        'annual_discount_pct', 'horizon_months', 'limit', 'offset',
    ];

    /** The window when none is named: recent enough to be today's cost. */
    public const string DEFAULT_PERIOD = 'last90';

    /** Pages of the reports' breakdown read for the spend: 10,000 sources. */
    private const int MAX_SPEND_PAGES = 20;

    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function payback(array $params, ?int $now = null): array
    {
        $unknown = array_values(array_diff(array_map('strval', array_keys($params)), self::PARAMS));
        if ($unknown !== []) {
            throw new ValidationException(
                'Unknown parameter(s): ' . implode(', ', $unknown),
                array_fill_keys($unknown, 'is not accepted here (accepted: ' . implode(', ', self::PARAMS) . ')')
            );
        }
        $by = $params['by'] ?? '';
        if ($by === '') {
            $by = 'ppc_network';
        }
        if (!is_string($by) || !in_array($by, PaybackMeasures::SOURCES, true)) {
            throw new ValidationException(
                'Invalid by',
                ['by' => 'Valid values: ' . implode(', ', PaybackMeasures::SOURCES)]
            );
        }
        $grossMargin = self::decimal(
            $params,
            'gross_margin_pct',
            null,
            0.0,
            100.0,
            false,
            'your gross margin as a percent of revenue, for example 80'
        );
        if ($grossMargin === null) {
            throw new ValidationException('gross_margin_pct is required', [
                'gross_margin_pct' => 'Required: your gross margin as a percent of revenue, above 0 and at most 100,'
                    . ' for example 80. Prosper202 knows your revenue, not what it costs you to deliver it.',
            ]);
        }
        $otherSpend = self::decimal(
            $params,
            'other_spend',
            0.0,
            0.0,
            1e12,
            true,
            'spend no click carries (salaries, tools) in the window'
        );
        $discount = self::decimal(
            $params,
            'annual_discount_pct',
            0.0,
            0.0,
            90.0,
            true,
            'the discount annual plans get, as a percent'
        );
        $horizon = QueryInt::param(
            $params,
            'horizon_months',
            PaybackEngine::DEFAULT_HORIZON_MONTHS,
            PaybackEngine::MIN_HORIZON_MONTHS,
            PaybackEngine::MAX_HORIZON_MONTHS,
            'months of gross profit lifetime value counts'
        );
        $limit = QueryInt::param($params, 'limit', 50, 1, 500, 'rows per page');
        $offset = QueryInt::param($params, 'offset', 0, 0, PHP_INT_MAX, 'rows to skip');

        $window = $this->window($params);
        [$from, $to] = $window['bounds'];
        $now ??= time();

        try {
            $reports = new ReportsController($this->db, $this->userId);
            $currency = $reports->accountCurrency();
            [$spend, $totalSpend] = $this->spend($reports, $by, $window['params']);
            $zone = $this->accountTimezone();
            $measures = new PaybackMeasures(new Connection($this->db));
            $newCustomers = $measures->newCustomers($this->userId, $by, $from, $to);
            $subscriptions = $measures->subscriptions($this->userId, $by, $currency, $now);
            $movement = $measures->revenueMovement($this->userId, $by, $currency, $zone, $now);
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new DatabaseException('Payback read failed: ' . $e->getMessage(), $e);
        }

        $report = PaybackReport::build($spend, $totalSpend, $newCustomers, $subscriptions, $movement['rows'], [
            'gross_margin' => $grossMargin / 100,
            'annual_discount' => $discount / 100,
            'horizon_months' => $horizon,
            'other_spend' => $otherSpend,
            'currency' => $currency,
        ]);
        // The rows are worked out whole (each needs every source's spend); the
        // page is the slice, read one past its end so `truncated` is a fact.
        [$page, $truncated] = PageRows::cut(
            array_slice($report['rows'], $offset, PageRows::fetchLimit($limit)),
            $limit
        );

        return [
            'data' => $page,
            'total' => $report['total'],
            'by' => $by,
            'currency' => $currency,
            'window' => $window['answer'],
            'settings' => [
                'gross_margin_pct' => $grossMargin,
                'annual_discount_pct' => $discount,
                'horizon_months' => $horizon,
                'other_spend' => $otherSpend,
                'min_paying_customers' => PaybackReport::MIN_PAYING_CUSTOMERS,
            ],
            'measured_over' => [
                'churn_window_days' => PaybackMeasures::CHURN_WINDOW_DAYS,
                'revenue_from' => $movement['from'],
                'revenue_to' => $movement['to'],
            ],
            'truncated' => $truncated,
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    /**
     * The window the spend and the new customers are both counted over: a
     * period, or time_from/time_to, never both (the reports intersect them,
     * the LTV reads let a period replace them, and the two counts have to
     * agree). Neither is DEFAULT_PERIOD.
     *
     * @param array<string, mixed> $params
     * @return array{params: array<string, mixed>, bounds: array{0: ?int, 1: ?int}, answer: array<string, mixed>}
     */
    private function window(array $params): array
    {
        $given = static fn (string $key): bool => isset($params[$key]) && $params[$key] !== '';
        $zone = fn (): string => $this->accountTimezone();
        if ($given('period') && ($given('time_from') || $given('time_to'))) {
            throw new ValidationException('Send period or time_from/time_to, not both', [
                'period' => 'Leave period out when time_from or time_to names the window',
            ]);
        }
        if ($given('time_from') || $given('time_to')) {
            $windowParams = array_intersect_key($params, ['time_from' => 1, 'time_to' => 1]);
            [$from, $to] = TimeBound::window($windowParams, $zone);

            return [
                'params' => $windowParams,
                'bounds' => [$from, $to],
                'answer' => ['period' => null, 'time_from' => $from, 'time_to' => $to],
            ];
        }
        $period = $given('period') ? $params['period'] : self::DEFAULT_PERIOD;
        [$from, $to] = TimeBound::period($period, $zone);

        return [
            'params' => ['period' => $period],
            'bounds' => [$from, $to],
            'answer' => ['period' => $period, 'time_from' => $from, 'time_to' => $to],
        ];
    }

    /**
     * Each source's cost in the window and the window's whole cost, as the
     * reports state them.
     *
     * @param array<string, mixed> $window
     * @return array{0: list<array{id: int, name: string, cost: float}>, 1: float}
     */
    private function spend(ReportsController $reports, string $by, array $window): array
    {
        $rows = [];
        $offset = 0;
        for ($pages = 0;; $pages++) {
            if ($pages === self::MAX_SPEND_PAGES) {
                $most = self::MAX_SPEND_PAGES * ReportsController::BREAKDOWN_MAX_LIMIT;
                throw new DatabaseException("More than $most sources by $by: too many to read spend for");
            }
            $page = $reports->breakdown($window + [
                'breakdown' => $by,
                'limit' => ReportsController::BREAKDOWN_MAX_LIMIT,
                'offset' => $offset,
            ]);
            foreach ($page['data'] as $row) {
                $rows[] = [
                    'id' => (int) $row['id'],
                    'name' => (string) $row['name'],
                    'cost' => (float) $row['total_cost'],
                ];
            }
            if ($page['truncated'] !== true) {
                break;
            }
            $offset += ReportsController::BREAKDOWN_MAX_LIMIT;
        }
        $summary = $reports->summary($window);

        return [$rows, (float) $summary['data']['total_cost']];
    }

    /**
     * A decimal number from $params, strictly: digits with an optional
     * fraction, within [$min, $max] ($min itself only when $minIncluded).
     * Absent or '' is $default; anything else is a 422 naming the field.
     *
     * @param array<string, mixed> $params
     */
    private static function decimal(
        array $params,
        string $name,
        ?float $default,
        float $min,
        float $max,
        bool $minIncluded,
        string $what
    ): ?float {
        if (!array_key_exists($name, $params) || $params[$name] === '' || $params[$name] === null) {
            return $default;
        }
        $raw = $params[$name];
        $text = is_int($raw) || is_float($raw) ? (string) $raw : (is_string($raw) ? $raw : '');
        $number = preg_match('/^[0-9]{1,13}(\.[0-9]{1,6})?$/D', $text) === 1 ? (float) $text : null;
        if ($number === null || $number > $max || $number < $min || (!$minIncluded && $number == $min)) {
            $lower = $minIncluded ? "at least $min" : "above $min";
            $refusal = "A number $lower and at most " . self::shown($max) . ": $what";
            throw new ValidationException('Invalid ' . $name, [$name => $refusal]);
        }

        return $number;
    }

    private static function shown(float $n): string
    {
        return $n >= 1e9 ? number_format($n, 0, '.', '') : rtrim(rtrim(number_format($n, 6, '.', ''), '0'), '.');
    }
}
