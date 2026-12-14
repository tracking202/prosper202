<?php

declare(strict_types=1);

namespace Prosper202\Bids;

/**
 * Target and breakeven bids from a customer's unit economics: what a new
 * customer is worth over a horizon (a subscription that churns monthly, or
 * an order that repeats a number of times a year), less margin, payment
 * fees, refunds and a fixed cost per customer, and the cost per sale, per
 * click and per 1,000 views that leaves the profit the owner wants to keep.
 * Pure arithmetic on floats, no database: BidReport resolves the inputs.
 *
 * A month's revenue is discounted to today at `discount` a year, and the
 * repeat-order rate halves every `halfLife` months (0: it holds); both are
 * optional and 0 when absent. A refunded customer brings nothing: no
 * renewal and no repeat order, so the refund rate takes its share off the
 * whole stream, not off the first sale alone.
 *
 * Inputs (rates as fractions of 1):
 *  - model: 'subscription' or 'orders'
 *  - price: a subscription's monthly price, or an order's value
 *  - churn: monthly churn (subscription); repeat: extra orders a year (orders)
 *  - horizon: months of revenue counted (1 is the first sale only)
 *  - margin, fees, refunds: gross margin, payment fees, share of first-sale value refunded
 *    (taken as that share of customers, each losing their whole stream)
 *  - fixed: cost of each new customer (fulfilment, onboarding, commission)
 *  - cr: click to lead or sale; close: lead to customer (1 when one step)
 *  - keep: share of a customer's profit kept rather than spent on ads
 *  - current: the cost per click paid now (0 for none)
 *  - platforms: list of {name, ctr, crMult}
 *  - discount: a year's discount rate; halfLife: months for the repeat rate to halve (both optional)
 *
 * The month counting: the first payment lands at month 0, so revenue over
 * one month is the first payment alone, and a CPA the first sale covers pays
 * back at once. With no discount, no decay and no refunds analyze() answers
 * as the JavaScript bid calculator it was ported from does, to the float
 * (BidEngineTest holds the two to each other); refunds differ on purpose,
 * since the calculator let a refunded customer go on renewing.
 *
 * @phpstan-type Inputs array{model: string, price: float, churn: float, repeat: float, horizon: int,
 *     margin: float, fees: float, refunds: float, fixed: float, cr: float, close: float, keep: float,
 *     current: float, platforms: list<array{name: string, ctr: float, crMult: float}>,
 *     discount?: float, halfLife?: float}
 */
final class BidEngine
{
    /** Months payback() looks ahead before it answers "not within" (null). */
    public const int PAYBACK_MONTHS = 60;

    /** How far each driver is moved, up and down, to rank what moves the target. */
    public const float DRIVER_STEP = 0.2;

    /** @var list<array{k: string, label: string, inverse: bool}> */
    private const array DRIVERS = [
        ['k' => 'price', 'label' => 'Price', 'inverse' => false],
        ['k' => 'margin', 'label' => 'Gross margin', 'inverse' => false],
        ['k' => 'cr', 'label' => 'Click conversion rate', 'inverse' => false],
        ['k' => 'close', 'label' => 'Close rate', 'inverse' => false],
        ['k' => 'churn', 'label' => 'Monthly churn', 'inverse' => true],
        ['k' => 'repeat', 'label' => 'Repeat orders', 'inverse' => false],
        ['k' => 'refunds', 'label' => 'Refund rate', 'inverse' => true],
        ['k' => 'fixed', 'label' => 'Cost per customer', 'inverse' => true],
    ];

    /**
     * Revenue from one new customer over $months, refunds aside: the first
     * payment at month 0, each later month's discounted to today.
     *
     * @param Inputs $i
     */
    public static function revenue(array $i, int $months): float
    {
        if ($months <= 0) {
            return 0.0;
        }
        $discount = $i['discount'] ?? 0.0;
        $perMonth = $discount > 0 ? (1 + $discount) ** (-1 / 12) : 1.0;
        if ($i['model'] === 'subscription') {
            $ratio = (1 - $i['churn']) * $perMonth;

            return $i['price'] * ($ratio >= 1 ? $months : (1 - $ratio ** $months) / (1 - $ratio));
        }
        $halfLife = $i['halfLife'] ?? 0.0;
        $decay = $halfLife > 0 ? 0.5 ** (1 / $halfLife) : 1.0;
        $ratio = $decay * $perMonth;
        $later = max(0, $months - 1);
        // Repeat orders at months 1 to $months - 1, each month's rate a
        // twelfth of the year's, decayed and discounted from month 0.
        $repeats = $ratio >= 1 ? $later : $ratio * (1 - $ratio ** $later) / (1 - $ratio);

        return $i['price'] * (1 + $i['repeat'] * $repeats / 12);
    }

    /**
     * Profit before ads from one new customer over $months: a refunded
     * customer's whole stream is lost (the share `refunds` of customers),
     * and the fixed cost is paid for every customer.
     *
     * @param Inputs $i
     */
    public static function profit(array $i, int $months): float
    {
        return self::revenue($i, $months) * (1 - $i['refunds']) * ($i['margin'] - $i['fees']) - $i['fixed'];
    }

    /**
     * @param Inputs $i
     * @return array{rate: float, first: float, life: float, maxCpa: float, firstCpa: float, tgtCpa: float,
     *     maxCpc: float, firstCpc: float, tgtCpc: float, revLife: float, revFirst: float}
     */
    public static function core(array $i): array
    {
        $rate = $i['cr'] * $i['close'];
        $first = self::profit($i, 1);
        $life = self::profit($i, $i['horizon']);
        $maxCpa = max(0.0, $life);
        $firstCpa = max(0.0, $first);
        $tgtCpa = $maxCpa * (1 - $i['keep']);

        return [
            'rate' => $rate,
            'first' => $first,
            'life' => $life,
            'maxCpa' => $maxCpa,
            'firstCpa' => $firstCpa,
            'tgtCpa' => $tgtCpa,
            'maxCpc' => $maxCpa * $rate,
            'firstCpc' => $firstCpa * $rate,
            'tgtCpc' => $tgtCpa * $rate,
            'revLife' => self::revenue($i, $i['horizon']),
            'revFirst' => self::revenue($i, 1),
        ];
    }

    /**
     * Months until a customer's cumulative profit covers $cpa, interpolated
     * within the month; 0 when the first sale covers it, null when it is not
     * covered within PAYBACK_MONTHS.
     *
     * @param Inputs $i
     */
    public static function payback(array $i, float $cpa): ?float
    {
        if (!($cpa > 0)) {
            return 0.0;
        }
        if (self::profit($i, 1) >= $cpa) {
            return 0.0;
        }
        for ($m = 2; $m <= self::PAYBACK_MONTHS; $m++) {
            $a = self::profit($i, $m - 1);
            $b = self::profit($i, $m);
            if ($b >= $cpa) {
                return $m - 2 + ($b > $a ? ($cpa - $a) / ($b - $a) : 1);
            }
        }

        return null;
    }

    /**
     * Each input that applies, moved DRIVER_STEP better and worse: how far
     * the target cost per click moves, the widest swing first.
     *
     * @param Inputs $i
     * @return list<array{k: string, label: string, better: float, worse: float}>
     */
    public static function drivers(array $i, float $step = self::DRIVER_STEP): array
    {
        $base = self::core($i)['tgtCpc'];
        $rows = [];
        foreach (self::DRIVERS as $d) {
            if (!self::applies($d['k'], $i)) {
                continue;
            }
            $at = static function (float $f) use ($i, $d): float {
                $j = $i;
                $k = $d['k'];
                $j[$k] = $i[$k] * $f;
                // A share moved past what it can be is a scenario that cannot
                // happen: stop at 100%, as the inputs do. (The JavaScript
                // calculator stopped margin at 99%.)
                if (in_array($k, ['margin', 'close', 'cr', 'refunds'], true)) {
                    $j[$k] = min(1.0, $j[$k]);
                }
                if ($k === 'churn') {
                    $j['churn'] = min(0.99, $j['churn']);
                }

                return self::core($j)['tgtCpc'];
            };
            $up = $at($d['inverse'] ? 1 - $step : 1 + $step);
            $down = $at($d['inverse'] ? 1 + $step : 1 - $step);
            $rows[] = ['k' => $d['k'], 'label' => $d['label'], 'better' => $up - $base, 'worse' => $down - $base];
        }
        // Stable, as the browser's sort is: equal swings keep the list's order.
        $order = array_flip(array_column($rows, 'k'));
        usort($rows, static function (array $a, array $b) use ($order): int {
            $swing = ($b['better'] - $b['worse']) <=> ($a['better'] - $a['worse']);

            return $swing !== 0 ? $swing : $order[$a['k']] <=> $order[$b['k']];
        });

        return $rows;
    }

    /**
     * What is wrong with the inputs, as the owner would fix it; empty when
     * analyze() can run.
     *
     * @param Inputs $i
     * @return list<string>
     */
    public static function problems(array $i): array
    {
        $problems = [];
        if (!($i['price'] > 0)) {
            $problems[] = 'Enter a price or order value above zero.';
        }
        if (!($i['cr'] > 0 && $i['cr'] <= 1)) {
            $problems[] = 'Click conversion rate has to be between 0% and 100%.';
        }
        if (!($i['close'] > 0 && $i['close'] <= 1)) {
            $problems[] = 'Close rate has to be between 0% and 100%.';
        }
        if (!($i['margin'] > 0 && $i['margin'] <= 1)) {
            $problems[] = 'Gross margin has to be between 0% and 100%.';
        }
        if ($i['model'] === 'subscription' && !($i['churn'] >= 0 && $i['churn'] < 1)) {
            $problems[] = 'Monthly churn has to be under 100%.';
        }

        return $problems;
    }

    /**
     * The whole answer: core() and the ROAS figures, the profit curve,
     * payback at the target, each platform's bids, the current bid's
     * outcome when there is one, and the drivers. Throws when problems()
     * is not empty.
     *
     * @param Inputs $i
     * @return array<string, mixed>
     */
    public static function analyze(array $i): array
    {
        $problems = self::problems($i);
        if ($problems !== []) {
            throw new \InvalidArgumentException(implode(' ', $problems));
        }
        $c = self::core($i);
        $out = $c;
        $out['breakevenRoas'] = $c['maxCpa'] > 0 ? $c['revLife'] / $c['maxCpa'] : null;
        $out['firstRoas'] = $c['firstCpa'] > 0 ? $c['revFirst'] / $c['firstCpa'] : null;
        $out['targetRoas'] = $c['tgtCpa'] > 0 ? $c['revLife'] / $c['tgtCpa'] : null;
        // What an ad platform reports: it sees only the first sale's value.
        $out['platformRoasTarget'] = $c['tgtCpa'] > 0 ? $c['revFirst'] / $c['tgtCpa'] : null;
        $out['platformRoasBreak'] = $c['maxCpa'] > 0 ? $c['revFirst'] / $c['maxCpa'] : null;
        $curve = [];
        for ($t = 0; $t < max(1, $i['horizon']); $t++) {
            $curve[] = self::profit($i, $t + 1);
        }
        $out['curve'] = $curve;
        $out['paybackTarget'] = self::payback($i, $c['tgtCpa']);
        $out['platforms'] = [];
        foreach ($i['platforms'] as $p) {
            $conversion = min(1.0, $i['cr'] * ($p['crMult'] > 0 ? $p['crMult'] : 1));
            $rate = $conversion * $i['close'];
            $cpc = $c['tgtCpa'] * $rate;
            $maxCpc = $c['maxCpa'] * $rate;
            $out['platforms'][] = $p + [
                'rate' => $rate,
                'tgtCpc' => $cpc,
                'maxCpc' => $maxCpc,
                'tgtCpm' => $cpc * $p['ctr'] * 1000,
                'maxCpm' => $maxCpc * $p['ctr'] * 1000,
            ];
        }
        if ($i['current'] > 0) {
            $cpa = $i['current'] / $c['rate'];
            $out['current'] = [
                'cpc' => $i['current'],
                'cpa' => $cpa,
                'perCustomer' => $c['life'] - $cpa,
                'perThousand' => 1000 * ($c['rate'] * $c['life'] - $i['current']),
                'needRate' => $c['life'] > 0 ? $i['current'] / $c['life'] : null,
                'needRateTgt' => $c['tgtCpa'] > 0 ? $i['current'] / $c['tgtCpa'] : null,
                'payback' => self::payback($i, $cpa),
            ];
        }
        $out['tornado'] = self::drivers($i);
        $out['firstLoss'] = $c['first'] <= 0;

        return $out;
    }

    /** @param Inputs $i */
    private static function applies(string $k, array $i): bool
    {
        return match ($k) {
            'close' => $i['close'] < 1,
            'churn' => $i['model'] === 'subscription' && $i['horizon'] > 1,
            'repeat' => $i['model'] === 'orders' && $i['horizon'] > 1 && $i['repeat'] > 0,
            'refunds' => $i['refunds'] > 0,
            'fixed' => $i['fixed'] > 0,
            default => true,
        };
    }
}
