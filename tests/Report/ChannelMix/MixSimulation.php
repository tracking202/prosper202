<?php

declare(strict_types=1);

namespace Tests\Report\ChannelMix;

use Prosper202\Report\ChannelMix\ChannelMix;
use Prosper202\Report\ChannelMix\MixRandom;

/**
 * Weeks for the channel mix's calibration tests, each from its own seed:
 * sales with autocorrelated noise and two sources of known returns, for the
 * coverage of the ranges; and a source whose budget follows demand and adds
 * nothing, for the demand checks.
 */
final class MixSimulation
{
    private static function gauss(MixRandom $r): float
    {
        return sqrt(-2 * log(max(1e-12, $r->next()))) * cos(2 * M_PI * $r->next());
    }

    /**
     * Search returns 2.0 a dollar and Meta 1.0, each carried over and
     * levelling off; the weekly noise is AR(1) with coefficient $phi, so
     * neighbouring weeks miss the same way, as real sales do. The returns
     * are the true average (sales made over spend) and the true next return
     * (what 10% more spend in every week would make, per dollar of it).
     *
     * @return array{rows: list<array{d: int, y: float, x: list<float>}>, roi: list<float>, mroi: list<float>}
     */
    public static function returns(int $seed, int $n, float $phi, float $noise): array
    {
        $r = new MixRandom($seed);
        $sources = [[2500, 2.0, 8000, 0.3], [1800, 1.0, 5000, 0.15]];
        $carried = [0.0, 0.0];
        $raised = [0.0, 0.0];
        $made = [0.0, 0.0];
        $madeRaised = [0.0, 0.0];
        $spent = [0.0, 0.0];
        $e = 0.0;
        $rows = [];
        $monday = new \DateTimeImmutable('2024-12-02');
        for ($i = 0; $i < $n; $i++) {
            $y = 6000 * (1 + 0.2 * sin(2 * M_PI * $i / 52.18)) + 8 * $i;
            $x = [];
            foreach ($sources as $j => [$spend, $roi, $k, $theta]) {
                $s = $spend * (0.4 + 1.2 * $r->next());
                $carried[$j] = $theta * $carried[$j] + (1 - $theta) * $s;
                $raised[$j] = $theta * $raised[$j] + (1 - $theta) * $s * 1.1;
                $effect = $roi * $k * (1 - exp(-$carried[$j] / $k));
                $made[$j] += $effect;
                $madeRaised[$j] += $roi * $k * (1 - exp(-$raised[$j] / $k));
                $spent[$j] += $s;
                $y += $effect;
                $x[] = $s;
            }
            $e = $phi * $e + sqrt(1 - $phi * $phi) * self::gauss($r);
            $rows[] = [
                'd' => ChannelMix::dayOf($monday->modify("+$i weeks")->format('Y-m-d')),
                'y' => $y * (1 + $noise * $e),
                'x' => $x,
            ];
        }

        return [
            'rows' => $rows,
            'roi' => [$made[0] / $spent[0], $made[1] / $spent[1]],
            'mroi' => [($madeRaised[0] - $made[0]) / (0.1 * $spent[0]), ($madeRaised[1] - $made[1]) / (0.1 * $spent[1])],
        ];
    }

    /**
     * Demand that drifts (AR(1) on its log, coefficient $rho) under a yearly
     * season and a trend. Search adds nothing: its budget is a quarter of
     * this week's demand ('now', as when spend is bought per search) or of
     * last week's ('lag', as when a budget is raised after good weeks), or a
     * steady 1,500 ('none'). Meta's spend is set apart from demand and
     * returns $metaReturn.
     *
     * @return array{weeks: list<array{week: string, start: string, revenue: float, conversions: float}>,
     *     sources: list<array{id: int, name: string, spend: list<float>, revenue: list<float>, conversions: list<float>}>}
     */
    public static function demand(int $seed, int $n, string $follows, float $rho = 0.7, float $metaReturn = 1.0): array
    {
        $r = new MixRandom($seed);
        $level = 0.0;
        $demand = [];
        for ($i = 0; $i < $n; $i++) {
            $level = $rho * $level + 0.12 * self::gauss($r);
            $demand[] = 6000 * (1 + 0.25 * sin(2 * M_PI * $i / 52.18)) * exp($level) + 10 * $i;
        }
        $weeks = [];
        $search = [];
        $meta = [];
        $carried = 0.0;
        $monday = new \DateTimeImmutable('2024-12-02');
        for ($i = 0; $i < $n; $i++) {
            $s = match ($follows) {
                'now' => 0.25 * $demand[$i],
                'lag' => 0.25 * $demand[max(0, $i - 1)],
                'none' => 1500.0,
            } * (0.85 + 0.3 * $r->next());
            $m = 1200 * (0.5 + $r->next());
            $carried = $m + 0.3 * $carried;
            $y = ($demand[$i] + $metaReturn * $carried * 0.7) * (0.95 + 0.1 * $r->next());
            $search[] = round($s, 2);
            $meta[] = round($m, 2);
            $day = $monday->modify("+$i weeks");
            $weeks[] = [
                'week' => $day->format('o-\WW'),
                'start' => $day->format('Y-m-d'),
                'revenue' => round($y, 2),
                'conversions' => round($y / 50),
            ];
        }
        $source = static fn (int $id, string $name, array $spend): array => [
            'id' => $id,
            'name' => $name,
            'spend' => $spend,
            'revenue' => array_map(static fn (float $v): float => $v * 0.5, $spend),
            'conversions' => array_map(static fn (float $v): float => round($v / 100), $spend),
        ];

        return ['weeks' => $weeks, 'sources' => [$source(1, 'Search', $search), $source(2, 'Meta', $meta)]];
    }
}
