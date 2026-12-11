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
use Prosper202\Database\Connection;
use Prosper202\Ltv\Cohort\CohortCurves;
use Prosper202\Ltv\Cohort\CohortMeasures;
use Prosper202\Ltv\Cohort\CohortReport;

/**
 * GET /reports/cohort-curves: customer retention by the month of first
 * payment, the curve fitted to it and extended to 36 months with ranges, and
 * lifetime value over 12, 24 and 36 months (CohortReport), for the whole
 * account by cohort or per traffic source. Lifetime value is revenue unless
 * gross_margin_pct is given (settings.value_basis says which), and retention
 * is read through the last settled month (window.settled_through).
 *
 * It answers counts, rates and money per cohort or source and names no
 * customer, so it is a reports read like GET /reports/payback.
 */
class CohortCurvesController
{
    use StatementHelpers;
    use AccountTimezone;

    public const array PARAMS = ['by', 'months', 'gross_margin_pct', 'discount_rate_pct', 'limit', 'offset'];

    /** `by` values: one row per cohort, or per traffic source. */
    public const array BY = ['cohort', 'ppc_network', 'ppc_account', 'campaign'];

    public const int DEFAULT_MONTHS = 24;
    public const int MIN_MONTHS = 2;
    public const int MAX_MONTHS = 60;

    /** A source row fits its own curve with ranges, so a page of them is kept short. */
    public const int MAX_SOURCE_LIMIT = 50;
    public const int DEFAULT_SOURCE_LIMIT = 10;

    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function curves(array $params, ?int $now = null): array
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
            $by = 'cohort';
        }
        if (!is_string($by) || !in_array($by, self::BY, true)) {
            throw new ValidationException('Invalid by', ['by' => 'Valid values: ' . implode(', ', self::BY)]);
        }
        $months = QueryInt::param(
            $params,
            'months',
            self::DEFAULT_MONTHS,
            self::MIN_MONTHS,
            self::MAX_MONTHS,
            'cohort months to read, ending with last month'
        );
        $margin = self::decimal($params, 'gross_margin_pct', null, 0.0, 100.0, false, 'your gross margin as a percent'
            . ' of revenue, for example 80; lifetime value is revenue when it is left out');
        // Its default is 0.0, so it is never null.
        $discount = self::decimal($params, 'discount_rate_pct', 0.0, 0.0, 50.0, true, 'a yearly rate future'
            . ' revenue is discounted at, as a percent') ?? 0.0;
        $sourceRows = $by !== 'cohort';
        $limit = QueryInt::param(
            $params,
            'limit',
            $sourceRows ? self::DEFAULT_SOURCE_LIMIT : self::MAX_MONTHS,
            1,
            $sourceRows ? self::MAX_SOURCE_LIMIT : self::MAX_MONTHS,
            'rows per page'
        );
        $offset = QueryInt::param($params, 'offset', 0, 0, PHP_INT_MAX, 'rows to skip');
        $now ??= time();

        try {
            $currency = (new ReportsController($this->db, $this->userId))->accountCurrency();
            $zone = $this->accountTimezone();
            $thisMonth = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone($zone))
                ->modify('first day of this month')->setTime(0, 0);
            $first = $thisMonth->modify("-$months months");
            $lastKey = (int) $thisMonth->format('Y') * 12 + (int) $thisMonth->format('n') - 2;
            $firstKey = $lastKey - $months + 1;
            $measures = new CohortMeasures(new Connection($this->db));
            $from = $first->getTimestamp();
            $to = $thisMonth->getTimestamp();
            // Source rows must fit the page even when the account's total
            // includes revenue from thousands of sources.
            $customers = [];
            $revenue = [];
            $makeup = $measures->makeup($this->userId, $from, $to, $now);
            $gaps = $measures->paymentGaps($this->userId, $zone, $to, $now);
            $share = $makeup['customers'] > 0 ? $makeup['without_subscription'] / $makeup['customers'] : 1.0;
            $maturing = CohortReport::maturingMonths($gaps, $share);
            $activeMaturing = CohortReport::maturingMonths($gaps, $share, CohortReport::ACTIVE_MATURING_MISS);
            $page = [];
            $truncated = false;
            $built = [];
            $addCustomers = static function (array $row) use (&$built, $firstKey, $lastKey): void {
                CohortReport::addCustomers($built[$row['id'] ?? 0]['cohorts'], $row, $firstKey, $lastKey);
            };
            $addRevenue = static function (array $row) use (&$built, $lastKey): void {
                $built[$row['id'] ?? 0]['other'] += CohortReport::addRevenue(
                    $built[$row['id'] ?? 0]['cohorts'],
                    $row,
                    $lastKey
                );
            };
            if (!$sourceRows) {
                $customers = $measures->customers($this->userId, null, $zone, $from, $to, $now);
                $revenue = $measures->revenue($this->userId, null, $currency, $zone, $from, $to, $now);
            } elseif (!$measures->stageSources($this->userId, $by, $from, $to, $now)) {
                $measures->unstagedSourcePage(
                    $this->userId,
                    $by,
                    $currency,
                    $zone,
                    $from,
                    $to,
                    $now,
                    PageRows::fetchLimit($limit),
                    $offset,
                    static function (string $kind, array $row) use (
                        &$page,
                        &$built,
                        &$customers,
                        &$revenue,
                        $addCustomers,
                        $addRevenue
                    ): void {
                        switch ($kind) {
                            case 'page':
                                $page[] = $row;
                                $built[$row['id'] ?? 0] = ['cohorts' => [], 'other' => 0];
                                break;
                            case 'customers':
                                $customers[] = $row;
                                break;
                            case 'revenue':
                                $revenue[] = $row;
                                break;
                            case 'sourceCustomers':
                                $addCustomers($row);
                                break;
                            case 'sourceRevenue':
                                $addRevenue($row);
                                break;
                        }
                    }
                );
                [$page, $truncated] = PageRows::cut($page, $limit);
            } else {
                $customers = $measures->customers($this->userId, null, $zone, $from, $to, $now);
                [$page, $truncated] = PageRows::cut(
                    $measures->sources($this->userId, $by, $from, $to, $now, PageRows::fetchLimit($limit), $offset),
                    $limit
                );
                $ids = array_column($page, 'id');
                foreach ($page as $source) {
                    $built[$source['id'] ?? 0] = ['cohorts' => [], 'other' => 0];
                }
                if ($page !== []) {
                    $measures->eachCustomers(
                        $this->userId,
                        $by,
                        $zone,
                        $from,
                        $to,
                        $now,
                        $ids,
                        $addCustomers
                    );
                }
                $measures->eachRevenue(
                    $this->userId,
                    $by,
                    $currency,
                    $zone,
                    $from,
                    $to,
                    $now,
                    $ids,
                    $addRevenue,
                    static function (array $row) use (&$revenue): void {
                        $revenue[] = $row;
                    }
                );
            }
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new DatabaseException('Cohort curves read failed: ' . $e->getMessage(), $e);
        } finally {
            ($measures ?? null)?->clearStaging();
        }

        $settings = ['gross_margin' => $margin === null ? null : $margin / 100, 'discount_rate' => $discount / 100];
        $all = CohortReport::cohorts($customers, $revenue, $firstKey, $lastKey);
        $account = CohortReport::account(
            $all['cohorts'],
            $lastKey,
            $all['other_currency'],
            $settings,
            $maturing,
            $activeMaturing
        );
        $account['total']['refunded_customers'] = $makeup['refunded'];
        if ($sourceRows) {
            $rows = array_map(static function (array $source) use (
                $built,
                $lastKey,
                $settings,
                $maturing,
                $activeMaturing
            ): array {
                $own = $built[$source['id'] ?? 0];
                $cohorts = CohortReport::built($own['cohorts'], $own['other'])['cohorts'];

                return CohortReport::source(
                    $source['id'],
                    $source['name'],
                    $cohorts,
                    $lastKey,
                    $settings,
                    $maturing,
                    $activeMaturing
                );
            }, $page);
        } else {
            [$rows, $truncated] = PageRows::cut(
                array_slice($account['rows'], $offset, PageRows::fetchLimit($limit)),
                $limit
            );
        }

        return [
            'data' => $rows,
            'total' => $account['total'],
            'by' => $by,
            'currency' => $currency,
            'window' => [
                'months' => $months,
                'first_cohort' => CohortReport::label($firstKey),
                'last_cohort' => CohortReport::label($lastKey),
                'observed_through' => CohortReport::label($lastKey),
                'settled_through' => CohortReport::label($lastKey - $maturing),
                'maturing_months' => $maturing,
                'time_from' => $from,
                'time_to' => $to - 1,
            ],
            'settings' => [
                'gross_margin_pct' => $margin,
                'value_basis' => $margin === null ? 'revenue' : 'gross_profit',
                'discount_rate_pct' => $discount,
                'horizons' => CohortCurves::HORIZONS,
                'revenue_months' => CohortReport::ARPA_MONTHS,
                'min_customers' => CohortReport::MIN_CUSTOMERS,
                'min_source_customers' => CohortReport::MIN_SOURCE_CUSTOMERS,
            ],
            'truncated' => $truncated,
            'limit' => $limit,
            'offset' => $offset,
        ];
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
            $lower = $minIncluded ? 'at least ' . self::shown($min) : 'above ' . self::shown($min);
            throw new ValidationException('Invalid ' . $name, [
                $name => "A number $lower and at most " . self::shown($max) . ": $what",
            ]);
        }

        return $number;
    }

    private static function shown(float $n): string
    {
        return rtrim(rtrim(number_format($n, 6, '.', ''), '0'), '.');
    }
}
