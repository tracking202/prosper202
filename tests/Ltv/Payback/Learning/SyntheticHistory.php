<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback\Learning;

use Prosper202\Ltv\Payback\Learning\History;
use Prosper202\Ltv\Payback\Learning\Rng;

/**
 * Histories built in memory, for the model's tests: monthly subscriptions
 * that began over the last $months months, each leaving at every renewal
 * with its own chance ($churn gives it), cancelling half-way through the
 * period it does not renew, paying $price at each renewal it reaches.
 */
final class SyntheticHistory
{
    public const int NOW = 1795132800;

    /**
     * @param callable(Rng): float $churn a subscriber's chance of leaving at each renewal
     * @param callable(int): int $source subscriber index => ppc_account id
     * @param callable(Rng): array{0: bool, 1: int, 2: bool, 3: float} $signals trial, other payments and
     *     refund in the first week, first payment (none: no trial, nothing else, $price)
     */
    public static function subscriptions(
        int $n,
        callable $churn,
        float $price = 50.0,
        int $months = 30,
        int $seed = 7,
        ?callable $source = null,
        ?History $into = null,
        ?callable $signals = null
    ): History {
        $rng = new Rng($seed);
        $h = $into ?? new History(self::NOW, 'USD');
        $period = History::MONTH_SECONDS;
        $base = $h->subscriptions();
        for ($i = 0; $i < $n; $i++) {
            $start = (int) (self::NOW - $rng->uniform() * $months * $period);
            $p = $churn($rng);
            $payments = 1;
            $end = 0;
            while (true) {
                $renewal = $start + $payments * $period;
                if ($renewal > self::NOW) {
                    break;
                }
                if ($rng->uniform() < $p) {
                    $end = (int) ($renewal - 0.5 * $period);
                    break;
                }
                $payments++;
            }
            if ($end === 0) {
                // Still billing; one whose next renewal has not come may
                // still cancel before it.
                $next = $start + $payments * $period;
                if ($next > self::NOW && $rng->uniform() < 0.5 * $p) {
                    $end = (int) min(self::NOW - 60, $next - 0.5 * $period);
                    $end = max($end, $start);
                }
            }
            $id = $source !== null ? $source($i) : 1;
            [$trial, $orders7, $refund7, $first] = $signals !== null ? $signals($rng) : [false, 0, false, $price];
            $h->addSubscription($start, $start, $end, false, $first, $trial, $orders7, $refund7, $base + $i + 1,
                (int) gmdate('n', $start), ['ppc_network' => 1, 'ppc_account' => $id, 'campaign' => 1]);
            for ($k = 0; $k < $payments; $k++) {
                $h->addRevenue(false, History::block($start), $k, $price);
            }
        }

        return $h;
    }
}
