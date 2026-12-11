<?php

declare(strict_types=1);

namespace Tests\Report\Pacing;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Pacing\PaceEngine;

/**
 * The forecast's 80% band says "about 8 times in 10 the month ends in this
 * range". This holds it to that: seeded simulated accounts whose spend follows
 * a known process, each forecast from its 63 days, and the share of months
 * whose real end lands in the band. The processes are the shapes ad spend
 * takes: steady noise, slow drift, persistent swings, a gentle trend, heavy
 * tails and odd days in the history. Sales are Poisson on the spend at a
 * rate that drifts a little, so the conversions band is held too.
 *
 * Measured at 2026-12 on 200 months a process: the old line-fit engine covered
 * 31% to 70%; this one 75% to 87%.
 */
final class PaceEngineCalibrationTest extends TestCase
{
    private const int TRIALS = 200;

    /** @return array<string, array{0: string}> */
    public static function processes(): array
    {
        return [
            'steady noise' => ['iid'],
            'persistent swings' => ['ar9'],
            'slow drift' => ['rwmild'],
            'a trend' => ['trend'],
            'heavy tails' => ['heavy'],
            'odd days in the history' => ['histout'],
        ];
    }

    /**
     * @dataProvider processes
     */
    public function testTheBandCoversAboutEightMonthsInTen(string $process): void
    {
        [$spend, $conv] = self::coverage($process, self::TRIALS);
        self::assertGreaterThanOrEqual(0.70, $spend, "$process: spend band coverage");
        self::assertLessThanOrEqual(0.93, $spend, "$process: spend band coverage");
        self::assertGreaterThanOrEqual(0.70, $conv, "$process: conversions band coverage");
        self::assertLessThanOrEqual(0.95, $conv, "$process: conversions band coverage");
    }

    /**
     * @return array{0: float, 1: float} the share of months whose spend and
     *         whose conversions landed in the forecast's 10th-90th percentile band
     */
    public static function coverage(string $process, int $trials): array
    {
        mt_srand(crc32($process));
        $inSpend = 0;
        $inConv = 0;
        for ($t = 0; $t < $trials; $t++) {
            $month = 1 + mt_rand(0, 11);
            $dim = (int) gmdate('t', gmmktime(0, 0, 0, $month, 1, 2026));
            $todayDay = mt_rand(2, $dim);
            $today = PaceEngine::dayOf(sprintf('2026-%02d-%02d', $month, $todayDay));
            $monthStart = $today - $todayDay + 1;
            $monthEnd = $monthStart + $dim - 1;
            $base = exp(log(100) + mt_rand(0, 400) / 100);
            $week = [0.75, 1.1, 1.1, 1.05, 1.0, 0.95, 0.8];
            $sig = [0.08, 0.15, 0.3][mt_rand(0, 2)];
            $cpa = [15.0, 40.0, 120.0][mt_rand(0, 2)];
            $u = 0.0;
            $lvl = 0.0;
            $rateDrift = 0.0;
            $rows = [];
            $spendEnd = 0.0;
            $convEnd = 0.0;
            for ($d = $today - PaceEngine::HISTORY_DAYS; $d <= $monthEnd; $d++) {
                $e = match ($process) {
                    'iid' => $sig * self::g(),
                    'ar9' => $u = 0.9 * $u + $sig * sqrt(1 - 0.81) * self::g(),
                    'rwmild' => ($lvl += 0.015 * self::g()) + $sig * self::g(),
                    'trend' => 0.01 * ($d - $today) + $sig * self::g(),
                    'heavy' => $sig * 0.7 * self::g() / sqrt(max(0.05, (self::g() ** 2 + self::g() ** 2 + self::g() ** 2) / 3)),
                    'histout' => $sig * self::g() + ($d < $today && mt_rand(0, 19) === 0 ? log(0.15) : 0.0),
                };
                $spend = round($base * $week[PaceEngine::dow($d)] * exp($e), 2);
                $rateDrift += 0.01 * self::g();
                $conv = (float) self::poisson($spend / $cpa * exp($rateDrift));
                if ($d < $today) {
                    $rows[] = ['date' => $d, 'spend' => $spend, 'conv' => $conv, 'rev' => null];
                }
                if ($d >= $monthStart) {
                    $spendEnd += $spend;
                    $convEnd += $conv;
                }
            }
            $r = PaceEngine::forecast($rows, false, $today, ['runs' => 400]);
            $inSpend += $spendEnd >= $r['spend']['lo'] && $spendEnd <= $r['spend']['hi'] ? 1 : 0;
            $inConv += $convEnd >= $r['conv']['lo'] && $convEnd <= $r['conv']['hi'] ? 1 : 0;
        }

        return [$inSpend / $trials, $inConv / $trials];
    }

    private static function g(): float
    {
        $u = (mt_rand() + 0.5) / (mt_getrandmax() + 1);
        $v = (mt_rand() + 0.5) / (mt_getrandmax() + 1);

        return sqrt(-2 * log($u)) * cos(2 * M_PI * $v);
    }

    private static function poisson(float $l): int
    {
        if ($l > 40) {
            return max(0, (int) round($l + sqrt($l) * self::g()));
        }
        $L = exp(-$l);
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= (mt_rand() + 0.5) / (mt_getrandmax() + 1);
        } while ($p > $L);

        return $k - 1;
    }
}
