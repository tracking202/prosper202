<?php

declare(strict_types=1);

namespace Tests\Report\Budget;

/**
 * Made-up daily spend and sales for the budget tests: each source's budget is
 * changed every week (the spread its curve is fitted from), with a daily
 * wobble, and its sales follow spend^bend with Poisson noise. Seeded, so the
 * same call gives the same days.
 */
final class BudgetDays
{
    private int $x;

    public function __construct(int $seed)
    {
        $this->x = $seed * 7919 + 17;
    }

    /**
     * @param list<array{
     *     name: string, spend: float, sales: float, bend: float, value: float, from?: int, to?: int
     * }> $sources
     *     spend and sales: a day at today's budget; value: revenue per sale (0 for none);
     *     from/to: the days it ran (default all)
     * @return list<array{name: string, days: list<array{d: int, spend: float, conv: float, rev: float}>}>
     */
    public function make(array $sources, int $days, int $first = 20400): array
    {
        $levels = [0.7, 1.3, 0.85, 1.45, 0.6, 1.15, 0.95];
        $out = [];
        foreach ($sources as $i => $src) {
            $rows = [];
            for ($j = 0; $j < $days; $j++) {
                if ($j < ($src['from'] ?? 0) || $j > ($src['to'] ?? $days - 1)) {
                    continue;
                }
                $week = intdiv($days - 1 - $j, 7);
                $level = $week === 0 ? 1.0 : $levels[($week + $i * 3) % 7];
                $spend = $src['spend'] * $level * exp(0.12 * $this->gauss()) * (1 + 0.06 * sin($j * 0.9));
                $mean = $src['sales'] * (($spend / $src['spend']) ** $src['bend']) * exp(0.1 * $this->gauss());
                $sales = (float) $this->poisson($mean);
                $rows[] = [
                    'd' => $first + $j,
                    'spend' => round($spend, 2),
                    'conv' => $sales,
                    'rev' => $src['value'] > 0
                        ? round($sales * $src['value'] * (0.8 + 0.4 * $this->uniform()), 2)
                        : 0.0,
                ];
            }
            $out[] = ['name' => $src['name'], 'days' => $rows];
        }

        return $out;
    }

    private function uniform(): float
    {
        $this->x = $this->x * 16807 % 2147483647;

        return $this->x / 2147483647;
    }

    private function gauss(): float
    {
        $u = $this->uniform();

        return sqrt(-2 * log($u > 0 ? $u : 1e-9)) * cos(2 * M_PI * $this->uniform());
    }

    private function poisson(float $lambda): int
    {
        if ($lambda > 60) {
            return max(0, (int) round($lambda + sqrt($lambda) * $this->gauss()));
        }
        $limit = exp(-$lambda);
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= $this->uniform();
        } while ($p > $limit);

        return $k - 1;
    }
}
