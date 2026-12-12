<?php

declare(strict_types=1);

namespace Tests\Report\Daypart;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Daypart\HourByDayMetric;
use Prosper202\Report\Daypart\HourByDayModel;
use Prosper202\Report\Daypart\HourByDaySchedule;

/**
 * The PHP model answers every cell as the reference engine (hour-by-day-engine.js) does: the odds, the
 * estimates and the bid of each hour, and the schedule and the text pasted
 * into each platform, on grids with a real hour and day pattern, thin ones,
 * a grid with no revenue in places, and one row for every day. conv_rate
 * and epc are the engine's cpa and roas with clicks as the exposure, so
 * they are held to it too. Every case has exposure in every hour: an hour
 * with none is the port's own rule (not judged; HourByDayModelTest), which
 * the engine, written for ad platform exports, never meets.
 */
final class HourByDayModelParityTest extends TestCase
{
    /** @return list<list<array{x: float, c: float, v: float}>> */
    private static function grid(int $seed, int $rows, float $scale, bool $values = true, bool $late = false): array
    {
        mt_srand($seed);
        $out = [];
        for ($d = 0; $d < $rows; $d++) {
            for ($h = 0; $h < 24; $h++) {
                // spend follows a daily curve; sales per dollar dip at night
                // and on the weekend, with noise
                $spend = round($scale * (0.2 + sin(M_PI * $h / 24) ** 2) * (mt_rand(50, 150) / 100), 2);
                $rate = 0.02 * ($h < 6 ? 0.4 : 1.0) * ($d >= 5 ? 0.7 : 1.0) * ($h >= 18 && $h <= 21 ? 1.6 : 1.0);
                $mean = $spend * $rate;
                $sales = 0;
                $p = exp(-$mean);
                $u = mt_rand() / mt_getrandmax();
                $cum = $p;
                while ($u > $cum && $sales < 500) {
                    $sales++;
                    $p *= $mean / $sales;
                    $cum += $p;
                }
                $value = $values ? round($sales * mt_rand(40, 160), 2) : 0.0;
                $out[$d][$h] = ['x' => (float) $spend, 'c' => (float) $sales, 'v' => (float) $value];
                if ($late) {
                    // the last two days' sales still coming in
                    $out[$d][$h]['arrived'] = $d === 6 ? 0.4 + $h / 60 : ($d === 5 ? 0.85 : 1.0);
                }
            }
        }

        return $out;
    }

    /** @return list<array{0: string, 1: list<list<array{x: float, c: float, v: float}>>, 2: HourByDayMetric, 3: ?float, 4: float}> */
    private static function cases(): array
    {
        return [
            ['week, cpa at the average', self::grid(1, 7, 60), HourByDayMetric::Cpa, null, 0.5],
            ['week, cpa against a target', self::grid(2, 7, 60), HourByDayMetric::Cpa, 40.0, 0.3],
            ['thin week, cpa', self::grid(3, 7, 8), HourByDayMetric::Cpa, null, 0.5],
            ['heavy week, roas', self::grid(4, 7, 400), HourByDayMetric::Roas, null, 0.5],
            ['week, roas against a target', self::grid(5, 7, 120), HourByDayMetric::Roas, 2.5, 1.0],
            ['every day as one row, cpa', self::grid(6, 1, 300), HourByDayMetric::Cpa, null, 0.5],
            ['every day as one row, roas', self::grid(7, 1, 300), HourByDayMetric::Roas, 1.8, 0.5],
            ['week, conv_rate', self::grid(8, 7, 200, false), HourByDayMetric::ConvRate, null, 0.5],
            ['week, conv_rate against a target', self::grid(9, 7, 200, false), HourByDayMetric::ConvRate, 2.5, 0.5],
            ['week, epc', self::grid(10, 7, 200), HourByDayMetric::Epc, 0.9, 0.5],
            ['week with late sales, cpa', self::grid(11, 7, 150, true, true), HourByDayMetric::Cpa, null, 0.5],
            ['week with late sales, roas', self::grid(12, 7, 150, true, true), HourByDayMetric::Roas, null, 0.5],
        ];
    }

    private static function close(float $want, float $got, string $what): void
    {
        $tolerance = 1e-7 * max(1.0, abs($want));
        self::assertEqualsWithDelta($want, $got, $tolerance, $what);
    }

    public function testThePortAnswersAsTheEngineDoes(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('Node is required to run the reference engine.');
        }

        $cases = self::cases();
        $input = [];
        foreach ($cases as [, $rows, $metric, $target, $cap]) {
            $cells = array_map(static fn (array $row): array => array_map(
                static fn (array $c): array => [
                    'S' => $c['x'], 'C' => $c['c'], 'V' => $c['v'], 'K' => 0, 'A' => $c['arrived'] ?? 1.0,
                ],
                $row
            ), $rows);
            // conv_rate is the engine's cpa on clicks, its target the
            // clicks per conversion; epc is its roas on clicks.
            $opt = match ($metric) {
                HourByDayMetric::Cpa => ['metric' => 'cpa', 'target' => $target, 'cap' => $cap],
                HourByDayMetric::ConvRate => ['metric' => 'cpa', 'target' => $target === null ? null : 100 / $target, 'cap' => $cap],
                default => ['metric' => 'roas', 'target' => $target, 'cap' => $cap],
            };
            $input[] = ['cells' => $cells, 'opt' => $opt];
        }

        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open([$node, __DIR__ . '/hour-by-day-harness.js'], $spec, $pipes);
        self::assertIsResource($proc);
        fwrite($pipes[0], json_encode($input, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), "the engine failed: $stderr");
        $engine = json_decode((string) $stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(count($cases), $engine);

        $offSeen = false;
        $bidsSeen = false;
        foreach ($cases as $i => [$name, $rows, $metric, $target, $cap]) {
            $want = $engine[$i];
            self::assertArrayNotHasKey('error', $want, $name);
            $fit = HourByDayModel::fit($rows, $metric, $target, $cap);
            self::assertTrue($fit['fitted'], $name);
            self::assertSame(0, $fit['hours_not_judged'], "$name: every hour has exposure, as the engine's cells do");

            foreach (['aC' => 'cells', 'aH' => 'hours', 'aD' => 'days'] as $key => $layer) {
                if ($want[$key] === null) {
                    self::assertNull($fit['prior_strength'][$layer], "$name: no $layer layer");
                } else {
                    self::close($want[$key], $fit['prior_strength'][$layer], "$name: $layer prior");
                }
            }
            foreach ($want['grid'] as $d => $row) {
                foreach ($row as $h => $w) {
                    $g = $fit['grid'][$d][$h];
                    $at = "$name, day $d hour $h";
                    self::close($w['pLose'], $g['p_lose'], "$at: chance worse");
                    self::close($w['pWin'], $g['p_win'], "$at: chance better");
                    self::close($w['pDown'], $g['p_down'], "$at: chance 10% worse");
                    self::close($w['pUp'], $g['p_up'], "$at: chance 10% better");
                    self::close($w['rel'], $g['rel'], "$at: against the average");
                    if ($metric === HourByDayMetric::ConvRate) {
                        // the engine's estimate is clicks per conversion
                        self::close(100 / $w['est'], $g['est'], "$at: estimate");
                        self::close(100 / $w['estHi'], $g['est_lo'], "$at: low estimate");
                        self::close(100 / $w['estLo'], $g['est_hi'], "$at: high estimate");
                        self::assertNull($g['lost'], "$at: no money lost on clicks");
                    } else {
                        self::close($w['est'], $g['est'], "$at: estimate");
                        self::close($w['estLo'], $g['est_lo'], "$at: low estimate");
                        self::close($w['estHi'], $g['est_hi'], "$at: high estimate");
                        if ($metric->onCost()) {
                            self::close($w['lost'], $g['lost'], "$at: lost");
                        }
                    }
                    self::assertSame($w['off'], $g['off'], "$at: off");
                    self::assertSame($w['adj'] === null ? null : (float) $w['adj'], $g['adj'] === null ? null : (float) $g['adj'], "$at: bid");
                    $offSeen = $offSeen || $g['off'];
                    $bidsSeen = $bidsSeen || ($g['adj'] !== null && $g['adj'] != 0);
                }
            }
            $sched = array_map(static fn (array $b): array => array_map(
                static fn (array $x): array => ['from' => $x['from'], 'to' => $x['to'], 'off' => $x['off'], 'adj' => $x['adj'] === null ? null : (float) $x['adj']],
                $b
            ), $fit['schedule']);
            $wantSched = array_map(static fn (array $b): array => array_map(
                static fn (array $x): array => ['from' => $x['from'], 'to' => $x['to'], 'off' => $x['off'], 'adj' => $x['adj'] === null ? null : (float) $x['adj']],
                $b
            ), $want['sched']);
            self::assertSame($wantSched, $sched, "$name: schedule");
            self::assertSame($want['losers'], $fit['losing_cells'], "$name: losing cells");
            self::assertSame($want['winners'], $fit['winning_cells'], "$name: winning cells");
            self::assertSame($want['thin'], $fit['thin_cells'], "$name: thin cells");
            self::assertSame($want['offH'], $fit['hours_off'], "$name: hours off");
            self::assertSame($want['google'], HourByDaySchedule::googleAds($fit['schedule']), "$name: Google Ads text");
            self::assertSame($want['microsoft'], HourByDaySchedule::microsoftAds($fit['schedule']), "$name: Microsoft Ads text");
            self::assertSame($want['onHours'], HourByDaySchedule::onHours($fit['schedule']), "$name: on-hours text");
        }
        // the cases reach both of the schedule's decisions
        self::assertTrue($offSeen, 'some case turns an hour off');
        self::assertTrue($bidsSeen, 'some case moves a bid');
    }
}
