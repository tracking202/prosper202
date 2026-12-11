<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback\Simulation;

use Prosper202\Ltv\Payback\Learning\Rng;

/**
 * A simulated account: its customers as the Customer LTV tables would hold
 * them (subscriptions, payments, refunds, purchases), each source's spend
 * in the window, and the truth the payback model is judged against: each
 * source's expected revenue per new paying customer by month of tenure,
 * from TRUTH_DRAWS customers simulated to the end of the horizon with the
 * same parameters, acquired across the window as the book's were.
 */
final class BookSimulator
{
    public const float MONTH = 365.25 / 12 * 86400;
    public const int DAY = 86400;
    public const int WINDOW_DAYS = 90;
    public const int TRUTH_DRAWS = 6000;
    public const int TRUTH_MONTHS = 60;

    /**
     * @param array<string, mixed> $config Scenarios::make()
     * @return array{customers: list<array<string, mixed>>, spend: array<int, float>, truth: array<int, array<string, mixed>>,
     *     config: array<string, mixed>}
     */
    public static function simulate(array $config): array
    {
        $rng = new Rng(0xB00C ^ ($config['seed'] * 40503) ^ crc32($config['kind']));
        $now = $config['now'];
        $start = $now - (int) round($config['months'] * self::MONTH);
        $windowStart = $now - self::WINDOW_DAYS * self::DAY;
        $customers = [];
        $truth = [];
        $spend = [];
        $id = 0;
        foreach ($config['sources'] as $source) {
            $from = $source['since_days'] === null ? $start : $now - $source['since_days'] * self::DAY;
            $months = ($now - $from) / self::MONTH;
            $n = $rng->poisson($source['rate'] * $months);
            for ($k = 0; $k < $n; $k++) {
                $acq = $from + (int) floor($rng->uniform() * ($now - $from));
                $customers[] = self::customer($config, $source, $acq, $rng, $now) + ['id' => ++$id,
                    'source' => $source['id'], 'network' => $source['network'], 'acquired' => $acq];
            }
            $t = self::truth($config, $source, max($from, $windowStart), $now);
            $windowDays = ($now - max($from, $windowStart)) / self::DAY;
            // Paying customers: a trial that ends unpaid is no customer the spend bought.
            $expected = $source['rate'] * $windowDays * self::DAY / self::MONTH * $t['pay_share'];
            $cac = $source['cac_x'] * $t['ltv'];
            $spend[$source['id']] = round($expected * $cac, 2);
            $truth[$source['id']] = $t + ['cac' => $cac, 'ltv_cac' => $t['ltv'] / $cac, 'expected_customers' => $expected];
        }

        return ['customers' => $customers, 'spend' => $spend, 'truth' => $truth, 'config' => $config];
    }

    /**
     * Expected revenue by month of tenure per new paying customer of a
     * source acquired in [$from, $to), simulated without the book's end, and
     * the share of those acquired who pay (a trial may end unpaid).
     *
     * @return array{revenue: list<float>, accrual: list<float>, ltv: float, pay_share: float}
     */
    public static function truth(array $config, array $source, int $from, int $to): array
    {
        $rng = new Rng(0x7AB1E ^ ($config['seed'] * 7919) ^ ($source['id'] * 104729));
        $sum = array_fill(0, self::TRUTH_MONTHS, 0.0);
        $accrual = array_fill(0, self::TRUTH_MONTHS, 0.0);
        $end = PHP_INT_MAX;
        $paid = 0;
        for ($k = 0; $k < self::TRUTH_DRAWS; $k++) {
            $acq = $from + (int) floor($rng->uniform() * max(1, $to - $from));
            $c = self::customer($config, $source, $acq, $rng, $end, $acq + (int) ceil(self::TRUTH_MONTHS * self::MONTH) + 40 * self::DAY);
            if (!$c['paid']) {
                continue;
            }
            $paid++;
            $base = $c['bills_from'];
            foreach ($c['events'] as $e) {
                $t = $c['kind'] === 'buyer'
                    ? (int) floor(($e['at'] - $base) / self::MONTH)
                    : (int) round(($e['at'] - $base) / self::MONTH);
                if ($t >= 0 && $t < self::TRUTH_MONTHS && $e['counts']) {
                    $sum[$t] += $e['amount'];
                    if ($c['kind'] === 'annual' && $e['amount'] > 0 && $e['type'] !== 'refund') {
                        for ($m = $t; $m < min(self::TRUTH_MONTHS, $t + 12); $m++) {
                            $accrual[$m] += $e['amount'] / 12;
                        }
                    } else {
                        $accrual[$t] += $e['amount'];
                    }
                }
            }
        }
        $revenue = array_map(static fn (float $x): float => $x / max(1, $paid), $sum);
        $accrual = array_map(static fn (float $x): float => $x / max(1, $paid), $accrual);
        $ltv = $config['margin'] * array_sum($revenue);

        return ['revenue' => $revenue, 'accrual' => $accrual, 'ltv' => $ltv, 'pay_share' => $paid / self::TRUTH_DRAWS];
    }

    /**
     * One customer: their kind, subscription and every revenue event up to $now.
     *
     * @return array<string, mixed>
     */
    private static function customer(array $config, array $source, int $acq, Rng $rng, int $now, ?int $until = null): array
    {
        $until ??= $now;
        $kinds = $config['kinds'];
        $u = $rng->uniform();
        $kind = $u < $kinds['monthly'] ? 'monthly' : ($u < $kinds['monthly'] + $kinds['annual'] ? 'annual' : 'buyer');
        $sig = $config['signals'];
        $events = [];
        $add = static function (string $type, float $amount, int $at, bool $sub, bool $counts = true) use (&$events, $until): void {
            if ($at <= $until) {
                $events[] = ['type' => $type, 'amount' => round($amount, 2), 'at' => $at, 'sub' => $sub, 'counts' => $counts];
            }
        };
        if ($kind === 'buyer') {
            return self::buyer($config, $source, $acq, $rng, $add, $events, $until);
        }
        $trial = $rng->uniform() < $sig['trial_p'];
        $billsFrom = $acq + ($trial ? 14 * self::DAY : 0);
        $converts = min(0.98, ($sig['trial_conv'] ?? 1.0) * ($source['trial_conv_mult'] ?? 1.0));
        if ($trial && $converts < 1.0 && $rng->uniform() >= $converts) {
            // A trial that ends unpaid: canceled within its 14 days, no payment.
            $ends = $acq + (int) round((1 + 12 * $rng->uniform()) * self::DAY);
            $annual = $kind === 'annual';
            $price = $config['price']['median'] * $source['rev_mult'];

            return [
                'kind' => $kind,
                'paid' => false,
                'bills_from' => $billsFrom,
                'subscription' => [
                    'interval' => $annual ? 'year' : 'month',
                    'started_at' => $acq,
                    'canceled_at' => $ends > $now ? null : $ends,
                    'status' => $ends > $now ? 'trialing' : 'canceled',
                    'mrr' => round($price, 2),
                    'amount' => round($annual ? $price * $config['annual']['price_factor'] : $price, 2),
                ],
                'events' => [],
            ];
        }
        $refund7 = $rng->uniform() < ($source['refund7_p'] ?? $sig['refund7_p']);
        $orders7 = $rng->uniform() < $sig['orders7_p'];
        $p = $config['churn']['type'] === 'sbg'
            ? $rng->beta($config['churn']['a'], $config['churn']['b'])
            : $config['churn']['p'];
        $month = (int) gmdate('n', $acq);
        $m = $source['churn_mult'] * ($config['season'][$month] ?? 1.0) * ($trial ? $sig['trial_mult'] : 1.0)
            * ($refund7 ? $sig['refund7_mult'] : 1.0) * ($orders7 ? $sig['orders7_mult'] : 1.0);
        $h = min(0.95, $p * $m);
        $annual = $kind === 'annual';
        if ($annual) {
            // A yearly subscriber renews with the chance a monthly one would last half the year.
            $h = 1 - (1 - $h) ** (12 * $config['annual']['loyalty']);
        }
        $price = $config['price']['median'] * $source['rev_mult'] * exp($config['price']['sigma'] * $rng->normal());
        $intro = $rng->uniform() < $config['price']['intro_p'];
        $period = $annual ? 12 : 1;
        $payments = 1;
        while ($rng->uniform() >= $h && $payments < 400) {
            $payments++;
        }
        $mrr = $price;
        for ($k = 0; $k < $payments; $k++) {
            $at = $billsFrom + (int) round($k * $period * self::MONTH) + (int) round(($rng->uniform() - 0.5) * self::DAY);
            if ($at > $until) {
                break;
            }
            if ($annual) {
                $amount = $price * $config['annual']['price_factor'];
            } else {
                $amount = $k === 0 && $intro ? $price * $config['price']['intro_factor']
                    : $price * (1 + $config['price']['growth']) ** max(0, $k - 1);
            }
            $mrr = $annual ? $amount / 12 : $amount;
            $add('renewal', $amount, $at, true);
            if ($rng->uniform() < $config['refund_payment_p']) {
                $add('refund', -$amount, $at + 3 * self::DAY, true);
            }
        }
        if ($orders7) {
            $add('one_time', 19.0, $billsFrom + 3 * self::DAY, false, false);
        }
        if ($refund7) {
            $add('one_time', 25.0, $billsFrom + 1 * self::DAY, false, false);
            $add('refund', -25.0, $billsFrom + 4 * self::DAY, false, false);
        }
        $lastPayment = $billsFrom + (int) round(($payments - 1) * $period * self::MONTH);
        $canceled = $lastPayment + (int) round((0.1 + 0.8 * $rng->uniform()) * $period * self::MONTH);
        if ($canceled > $now) {
            $canceled = null;
        }
        usort($events, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return [
            'kind' => $kind,
            'paid' => true,
            'bills_from' => $billsFrom,
            'subscription' => [
                'interval' => $annual ? 'year' : 'month',
                'started_at' => $acq,
                'canceled_at' => $canceled,
                'status' => $canceled !== null ? 'canceled' : ($billsFrom > $now ? 'trialing' : 'active'),
                'mrr' => round($mrr, 2),
                'amount' => round($annual ? $price * $config['annual']['price_factor'] : $price, 2),
            ],
            'events' => $events,
        ];
    }

    /**
     * A repeat buyer: purchase rate λ ~ Gamma(r, α) a month, a chance p ~
     * Beta(a, b) of never buying again after each purchase (BG/NBD), each
     * purchase's value Gamma(p, ν) with ν ~ Gamma(q, γ) (Gamma-Gamma).
     *
     * @param callable(string, float, int, bool, bool=): void $add
     * @param list<array<string, mixed>> $events
     * @return array<string, mixed>
     */
    private static function buyer(array $config, array $source, int $acq, Rng $rng, callable $add, array &$events, int $until): array
    {
        $b = $config['buyers'];
        $lambda = $rng->gamma($b['r']) / $b['alpha'] * $source['buyer_mult'];
        $drop = $rng->beta($b['a'], $b['b']);
        $nu = $rng->gamma($b['q']) / $b['gamma'];
        $value = static fn (): float => max(1.0, $rng->gamma($b['p']) / $nu);
        $first = $value() * $b['first_mult'] * $source['rev_mult'];
        $add('purchase', $first, $acq, false);
        if ($rng->uniform() < $config['refund_payment_p']) {
            $add('refund', -$first, $acq + 2 * self::DAY, false);
        }
        $t = $acq;
        while (true) {
            $t += (int) round(-log($rng->uniform()) / max($lambda, 1e-9) * self::MONTH);
            if ($t > $until || $t < $acq) {
                break;
            }
            $amount = $value() * $source['rev_mult'];
            $add('purchase', $amount, $t, false);
            if ($rng->uniform() < $config['refund_payment_p']) {
                $add('refund', -$amount, $t + 2 * self::DAY, false);
            }
            // After each repeat purchase the buyer may never buy again.
            if ($rng->uniform() < $drop) {
                break;
            }
        }
        usort($events, static fn (array $x, array $y): int => $x['at'] <=> $y['at']);

        return ['kind' => 'buyer', 'paid' => true, 'bills_from' => $acq, 'subscription' => null, 'events' => $events];
    }
}
