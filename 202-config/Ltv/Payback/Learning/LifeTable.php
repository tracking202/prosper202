<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * Subscription lifetimes as an actuary's life table: each cell is a number
 * of subscriptions that made `payments` payments (one per billing period,
 * the first at the start) and then either left (`churned`) or are still
 * billing (censored), having been observed only from the point they had
 * survived `entered` renewals (left truncation: a subscription that began
 * before the account's revenue history did is known to have lasted at
 * least that long, and counting its early renewals as observed would read
 * churn as lower than it is).
 *
 * A lifetime model is judged on it through the survival function S(t), the
 * chance of surviving t renewals: a lifetime of n payments that ended has
 * likelihood S(n - 1) - S(n), one still billing S(n - 1), and each is
 * divided by S(entered).
 */
final class LifeTable
{
    /** @var array<string, array{payments: int, churned: bool, entered: int, count: float}> */
    private array $cells = [];

    public function add(int $payments, bool $churned, int $entered = 0, float $count = 1.0): void
    {
        if ($payments < 1 || $entered < 0 || $entered > $payments - 1 || !($count > 0)) {
            throw new \InvalidArgumentException(
                "A lifetime of $payments payments entered after $entered renewals is not a lifetime"
            );
        }
        $key = $payments . ':' . ($churned ? 1 : 0) . ':' . $entered;
        if (isset($this->cells[$key])) {
            $this->cells[$key]['count'] += $count;
        } else {
            $this->cells[$key] = ['payments' => $payments, 'churned' => $churned, 'entered' => $entered,
                'count' => $count];
        }
    }

    /** @return list<array{payments: int, churned: bool, entered: int, count: float}> */
    public function cells(): array
    {
        return array_values($this->cells);
    }

    public function isEmpty(): bool
    {
        return $this->cells === [];
    }

    /** Subscriptions in the table. */
    public function count(): float
    {
        return array_sum(array_column($this->cells, 'count'));
    }

    /** Subscriptions that left. */
    public function churned(): float
    {
        $n = 0.0;
        foreach ($this->cells as $cell) {
            $n += $cell['churned'] ? $cell['count'] : 0.0;
        }

        return $n;
    }

    /** Renewal opportunities observed: each one a chance to leave. */
    public function opportunities(): float
    {
        $n = 0.0;
        foreach ($this->cells as $cell) {
            $n += $cell['count'] * (($cell['churned'] ? $cell['payments'] : $cell['payments'] - 1) - $cell['entered']);
        }

        return $n;
    }

    /** The most payments any cell made. */
    public function longest(): int
    {
        return $this->cells === [] ? 0 : max(array_column($this->cells, 'payments'));
    }

    /**
     * Expected cancellations over what was observed when renewal t + 1 is
     * left with chance $hazards[t], each multiplied by $multiplier.
     *
     * @param list<float> $hazards
     */
    public function expected(array $hazards, float $multiplier = 1.0): float
    {
        $cum = [0.0];
        $longest = $this->longest();
        for ($t = 0; $t < $longest; $t++) {
            $h = min(0.999, $multiplier * ($hazards[$t] ?? $hazards[count($hazards) - 1]));
            $cum[] = $cum[$t] + $h;
        }
        $e = 0.0;
        foreach ($this->cells as $cell) {
            $last = $cell['churned'] ? $cell['payments'] : $cell['payments'] - 1;
            $e += $cell['count'] * ($cum[$last] - $cum[$cell['entered']]);
        }

        return $e;
    }
}
