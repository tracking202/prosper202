<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * The account health check's answer, as POST /reports/account-health, the
 * Analyze page and the CLI read it: the export read, the 55 checks run
 * (AccountAudit), and each check's status in plain words.
 */
final class HealthCheck
{
    /** AccountAudit's statuses, as the answer names them. */
    public const array STATUS = [
        'pass' => 'pass',
        'warn' => 'review',
        'fail' => 'fix',
        'na' => 'not_checked',
        'skip' => 'not_applicable',
    ];

    /** AccountAudit's money kinds, as the answer names them. */
    public const array MONEY_KIND = [
        'waste' => 'no_conversions',
        'excess' => 'above_average_cost',
        'likely' => 'likely_waste',
        'stake' => 'spend_affected',
        'missed' => 'budget_room',
    ];

    private const array READ = [
        'campaigns' => 'campaigns',
        'adgroups' => 'ad_groups',
        'keywords' => 'keywords',
        'negatives' => 'negatives',
        'ads' => 'ads',
        'terms' => 'search_terms',
    ];

    private const array SYMBOLS = ['USD' => '$', 'EUR' => '€', 'GBP' => '£', 'JPY' => '¥', 'INR' => '₹'];

    /** How a currency is written before an amount: a symbol, or the code and a space. */
    public static function symbol(string $currency): string
    {
        return self::SYMBOLS[$currency] ?? $currency . ' ';
    }

    /**
     * @param string $currencyFrom 'export' when the export named the currency, else 'account'
     * @param array<string, mixed>|null $tracked what TrackedSales matched, with the
     *     source and window it read; null when the export's own counts were used
     * @param array<string, mixed>|null $gap TrackedSales::gapCheck()'s result, scored with the checks
     * @param bool $salesMayStillArrive under TrackedSales::ARRIVED_SHARE of the dates' sales are expected in by now
     * @return array<string, mixed>
     */
    public static function answer(AccountExport $d, string $currency, string $currencyFrom, ?array $tracked, ?array $gap = null, bool $salesMayStillArrive = false): array
    {
        $audit = new AccountAudit(self::symbol($currency), $tracked === null ? [] : TrackedSales::doubts($gap, $salesMayStillArrive));
        if ($tracked === null) {
            $a = $audit->audit($d);
        } else {
            // The waste checks read the tracked sales; every other check,
            // and the totals answered, Google's own counts.
            $on = false;
            $a = $audit->audit($d, static function (string $id) use ($d, &$on): void {
                $want = in_array($id, TrackedSales::TRACKED_CHECKS, true);
                if ($want !== $on) {
                    TrackedSales::counts($d, $want);
                    $on = $want;
                }
            }, $gap === null ? [] : [$gap]);
            TrackedSales::counts($d, false);
        }
        $levels = $tracked['judged_on'] ?? null;

        $checks = [];
        foreach ($a['results'] as $r) {
            $scored = in_array($r['s'], ['pass', 'warn', 'fail'], true);
            $checks[] = [
                'id' => $r['id'],
                'area' => $r['g'],
                'weight' => $r['w'],
                'title' => $r['t'],
                'status' => self::STATUS[$r['s']],
                'evidence' => $r['ev'] ?? null,
                'items' => $r['items'] ?? [],
                'money' => self::cents($r['money'] ?? null),
                'money_kind' => ($r['money'] ?? 0) > 0 ? self::MONEY_KIND[$r['kind'] ?? 'waste'] : null,
                'fix' => $r['fix'] ?? null,
                'needs' => $r['need'] ?? null,
                'why' => $r['why'] ?? null,
                'threshold_is_rule_of_thumb' => $r['rule'],
                'copy' => $r['copy'] ?? null,
                'copy_label' => $r['copyLabel'] ?? null,
                'judged_on' => $scored ? TrackedSales::judgedOn($r['id'], $levels) : null,
            ];
        }
        $biggest = $a['biggest'];
        $read = ['reports' => $d->blocks];
        foreach (self::READ as $from => $to) {
            $read[$to] = $d->read[$from] ?? 0;
        }

        return [
            'read' => $read,
            'skipped' => array_map(static fn (string $what, int $n): array => ['what' => $what, 'count' => $n], array_keys($d->skipped), array_values($d->skipped)),
            'range' => $d->range,
            'currency' => $currency,
            'currency_from' => $currencyFrom,
            'totals' => [
                'cost' => self::cents($d->cost),
                'conversions' => self::finite($d->conv),
                'cost_per_conversion' => self::cents($d->cpa),
                'from' => $d->costFrom !== '' ? str_replace(' ', '_', $d->costFrom) : null,
            ],
            'score' => $a['score'],
            'raw_score' => $a['raw'],
            'grade' => $a['grade'],
            'min_checks' => $a['min'],
            'checked' => $a['checked'],
            'total' => $a['total'],
            'pass' => $a['pass'],
            'review' => $a['warn'],
            'fix' => $a['fail'],
            'not_checked' => $a['na'],
            'not_applicable' => $a['skip'],
            'biggest_leak' => $biggest === null ? null : [
                'id' => $biggest['id'],
                'title' => $biggest['t'],
                'leak' => $biggest['leak'],
                'money' => self::cents($biggest['money']),
                'money_kind' => self::MONEY_KIND[$biggest['kind'] ?? 'waste'],
            ],
            'areas' => AccountAudit::areas($a['results']),
            'checks' => $checks,
            'issues' => array_column($a['issues'], 'id'),
            'tracked' => $tracked,
            'fix_list' => $audit->fixList($a),
        ];
    }

    private static function cents(mixed $x): ?float
    {
        if (!is_int($x) && !is_float($x)) {
            return null;
        }

        return is_finite((float) $x) ? Numbers::round((float) $x * 100) / 100 : null;
    }

    private static function finite(float $x): ?float
    {
        return is_finite($x) ? Numbers::round($x * 100) / 100 : null;
    }
}
