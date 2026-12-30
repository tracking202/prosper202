<?php

declare(strict_types=1);

namespace Tests\Report\ChannelMix;

use Prosper202\Report\ChannelMix\MixRandom;

/**
 * Weeks whose sales are made by a known model, for the channel mix tests: a
 * base with a yearly season and a trend, plus each source's spend carried
 * over (theta) and levelling off (k) times its return, with a little noise.
 */
final class SyntheticWeeks
{
    /**
     * @param list<array{id: ?int, name: string, spend: float, roi: float, k: float, theta: float}> $sources
     * @return array{weeks: list<array{week: string, start: string, revenue: float, conversions: float}>,
     *     sources: list<array{id: ?int, name: string, spend: list<float>, revenue: list<float>,
     *         conversions: list<float>}>,
     *     effects: list<float>}
     */
    public static function make(
        array $sources,
        int $n,
        int $seed = 7,
        string $first = '2024-12-02',
        float $noise = 0.16
    ): array {
        $random = new MixRandom($seed);
        $monday = new \DateTimeImmutable($first);
        $weeks = [];
        $out = [];
        $carried = array_fill(0, count($sources), 0.0);
        $effects = array_fill(0, count($sources), 0.0);
        foreach ($sources as $s) {
            $out[] = ['id' => $s['id'], 'name' => $s['name'], 'spend' => [], 'revenue' => [], 'conversions' => []];
        }
        for ($i = 0; $i < $n; $i++) {
            $day = $monday->modify("+$i weeks");
            $sales = 6000 * (1 + 0.25 * sin(2 * M_PI * $i / 52.18)) + 10 * $i;
            foreach ($sources as $j => $s) {
                $spend = $s['spend'] * (0.5 + $random->next()) * (1 + 0.4 * sin($i / (3 + $j)));
                $carried[$j] = $spend + $s['theta'] * $carried[$j];
                $effect = $s['roi'] * $s['k'] * (1 - exp(-$carried[$j] / $s['k']));
                $effects[$j] += $effect;
                $sales += $effect;
                $out[$j]['spend'][] = round($spend, 2);
                $out[$j]['revenue'][] = round($effect * 0.6, 2);
                $out[$j]['conversions'][] = round($effect * 0.6 / 50);
            }
            $sales *= 1 - $noise / 2 + $noise * $random->next();
            $weeks[] = [
                'week' => $day->format('o-\WW'),
                'start' => $day->format('Y-m-d'),
                'revenue' => round($sales, 2),
                'conversions' => round($sales / 50),
            ];
        }

        return ['weeks' => $weeks, 'sources' => $out, 'effects' => $effects];
    }

    /** @return list<array{id: ?int, name: string, spend: float, roi: float, k: float, theta: float}> */
    public static function threeSources(): array
    {
        return [
            ['id' => 3, 'name' => 'Google Ads', 'spend' => 3000, 'roi' => 2.6, 'k' => 9000, 'theta' => 0.3],
            ['id' => 5, 'name' => 'Meta', 'spend' => 2200, 'roi' => 1.1, 'k' => 4000, 'theta' => 0.15],
            ['id' => 8, 'name' => 'Newsletter sponsors', 'spend' => 900, 'roi' => 0.0, 'k' => 1e9, 'theta' => 0.0],
        ];
    }

    /**
     * Three sources that pay back, none of whose spend makes most of the
     * weeks' swings in sales, and one that does not.
     *
     * @return list<array{id: ?int, name: string, spend: float, roi: float, k: float, theta: float}>
     */
    public static function fourSources(): array
    {
        return [
            ['id' => 3, 'name' => 'Google Ads', 'spend' => 2500, 'roi' => 3.0, 'k' => 12000, 'theta' => 0.3],
            ['id' => 4, 'name' => 'Bing', 'spend' => 2500, 'roi' => 3.0, 'k' => 12000, 'theta' => 0.2],
            ['id' => 5, 'name' => 'Meta', 'spend' => 2200, 'roi' => 1.1, 'k' => 4000, 'theta' => 0.15],
            ['id' => 6, 'name' => 'TikTok', 'spend' => 2000, 'roi' => 3.0, 'k' => 12000, 'theta' => 0.1],
        ];
    }
}
