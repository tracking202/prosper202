<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

/**
 * An account's own prior for FatigueModel (its `prior` option), estimated
 * from its history and its replay by empirical Bayes and shrunk toward a
 * starting prior (FatiguePriorSource) by how much history there is:
 *
 *  - phi, phiWeight: the account's dispersion (how much more its days vary
 *    than counting alone explains), pooled over its ads' fits, and how many
 *    days' worth of weight it carries in each ad's own; the weight is large
 *    when the ads' dispersions differ by little more than their own noise;
 *  - tau: the spread of its ads' trends a day (method of moments on the
 *    fits, each day's median trend taken out, less their errors);
 *  - weekday: its rate's log offset by day of week, each ad's days against
 *    its own centred week (weighted by the hours each day showed at, where
 *    the ad is known by the hour), shrunk toward none by its noise.
 *
 * Fits are sampled every SAMPLE_EVERY days so overlapping windows do not
 * count one stretch of an ad many times.
 */
final class FatigueAccountPrior
{
    /** Days between the replay's reads that are sampled. */
    public const int SAMPLE_EVERY = 14;

    /** Samples a prior needs before any of it is learned. */
    public const int MIN_SAMPLES = 10;

    /** The starting prior's weight, in samples, against the account's own. */
    private const float SHRINK = 20.0;

    /** The most days' worth of weight an account's dispersion carries. */
    private const float MAX_PHI_WEIGHT = 30.0;

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $history as FatigueReplay::run() takes it
     * @param array{days: array<int, array<string, list<float>>>, to: int} $replay a replay made with the starting prior
     * @return array{prior: ?array{tau: float, phi: float, phiWeight: float, weekday: list<float>}, samples: int,
     *   from: string}
     */
    public static function estimate(array $history, array $replay, FatiguePriorSource $start): array
    {
        $base = $start->prior();
        $samples = self::samples($replay);
        $n = count($samples);
        if ($n < self::MIN_SAMPLES) {
            return ['prior' => null, 'samples' => $n, 'from' => $start->name()];
        }
        [$phi, $phiWeight] = self::dispersion($samples, $n);
        $tau = self::tau($samples, $n, $base['tau']);
        $weekday = self::weekday($history, $phi);

        return [
            'prior' => ['tau' => $tau, 'phi' => $phi, 'phiWeight' => $phiWeight, 'weekday' => $weekday],
            'samples' => $n,
            'from' => $start->name(),
        ];
    }

    /**
     * Every fitted read on the sampled days: [day, its slope, its error, dispersion, df].
     *
     * @return list<array{0: int, 1: float, 2: float, 3: float, 4: float}>
     */
    private static function samples(array $replay): array
    {
        $out = [];
        foreach ($replay['days'] as $d => $reads) {
            if (($replay['to'] - $d) % self::SAMPLE_EVERY !== 0) {
                continue;
            }
            foreach ($reads as $read) {
                $out[] = [
                    $d,
                    $read[FatigueReplay::B],
                    $read[FatigueReplay::SE],
                    $read[FatigueReplay::PHI],
                    $read[FatigueReplay::DF],
                ];
            }
        }

        return $out;
    }

    /**
     * The pooled dispersion and its weight: a dispersion read from df days
     * varies by about phi * sqrt(2 / df) by chance alone; what the ads vary
     * by beyond that is theirs, and the less there is, the more the pooled
     * one is worth (2 / its relative variance, as a chi-square's days).
     *
     * @param list<array{0: int, 1: float, 2: float, 3: float, 4: float}> $samples
     * @return array{0: float, 1: float}
     */
    private static function dispersion(array $samples, int $n): array
    {
        $sw = $swPhi = 0.0;
        foreach ($samples as [, , , $phi, $df]) {
            $sw += $df;
            $swPhi += $df * $phi;
        }
        $pooled = $swPhi / $sw;
        $excess = 0.0;
        foreach ($samples as [, , , $phi, $df]) {
            $excess += ($phi - $pooled) ** 2 / ($pooled * $pooled) - 2 / $df;
        }
        $excess /= $n;
        $nu = $excess <= 2 / self::MAX_PHI_WEIGHT ? self::MAX_PHI_WEIGHT : 2 / $excess;

        return [min(50.0, max(1.0, $pooled)), $nu * $n / ($n + self::SHRINK)];
    }

    /**
     * @param list<array{0: int, 1: float, 2: float, 3: float, 4: float}> $samples
     */
    private static function tau(array $samples, int $n, float $base): float
    {
        $byDay = [];
        foreach ($samples as [$d, $b]) {
            $byDay[$d][] = $b;
        }
        $median = [];
        foreach ($byDay as $d => $bs) {
            sort($bs);
            $k = count($bs);
            $median[$d] = $k % 2 === 1 ? $bs[intdiv($k, 2)] : ($bs[$k / 2 - 1] + $bs[$k / 2]) / 2;
        }
        $m2 = $v = 0.0;
        foreach ($samples as [$d, $b, $se]) {
            $m2 += ($b - $median[$d]) ** 2;
            $v += $se * $se;
        }
        $own = max(0.005 ** 2, ($m2 - $v) / $n);
        $tau2 = ($n * $own + self::SHRINK * $base * $base) / ($n + self::SHRINK);

        return min(0.2, max(0.005, sqrt($tau2)));
    }

    /**
     * Each weekday's log offset: an ad's clicks on that weekday against what
     * its rate over the 7 days centred on each day expects, the seven
     * centred to average none, each shrunk toward none by
     * v / (v + its error's variance), v what the seven vary by beyond their
     * errors. Days are numbered from 1970-01-01, a Thursday, so a day's
     * weekday is (d + 4) % 7, as FatigueModel reads it.
     *
     * @param array<string, mixed> $history
     * @return list<float>
     */
    private static function weekday(array $history, float $phi): array
    {
        $raw = self::weekdayRaw($history, $phi);
        if ($raw === null) {
            return array_fill(0, 7, 0.0);
        }
        [$m, $var] = $raw;
        $spread = $noise = 0.0;
        for ($w = 0; $w < 7; $w++) {
            $spread += $m[$w] ** 2;
            $noise += $var[$w];
        }
        $between = max(0.0, ($spread - $noise) / 7);
        $out = [];
        for ($w = 0; $w < 7; $w++) {
            $out[] = max(-1.0, min(1.0, $m[$w] * $between / ($between + $var[$w])));
        }

        return $out;
    }

    /**
     * The seven weekday offsets, centred, and each one's error variance;
     * null when a weekday has no click.
     *
     * @param array<string, mixed> $history
     * @return ?array{0: list<float>, 1: list<float>}
     */
    private static function weekdayRaw(array $history, float $phi): ?array
    {
        $obs = array_fill(0, 7, 0.0);
        $exp = array_fill(0, 7, 0.0);
        foreach ($history['ads'] as $ad) {
            $rows = [];
            foreach ($ad['days'] as $r) {
                $rows[$r['d']] = $r;
            }
            // An ad known by the hour on every day it showed: each day's exposure is weighted by the rate
            // its hours predict, as FatigueModel reads it, so a weekday shown at other hours is not a weekday cycle.
            $hourly = $rows !== [];
            foreach ($rows as $r) {
                if ($r['impr'] > 0 && !(($r['mix'] ?? 0) > 0)) {
                    $hourly = false;
                    break;
                }
            }
            $exposure = static fn (array $r): float => $r['impr'] * ($hourly ? (float) $r['mix'] : 1.0);
            foreach ($rows as $d => $r) {
                if ($r['impr'] <= 0) {
                    continue;
                }
                $c = $i = 0.0;
                $have = 0;
                for ($k = $d - 3; $k <= $d + 3; $k++) {
                    if (isset($rows[$k]) && $rows[$k]['impr'] > 0) {
                        $c += $rows[$k]['clicks'];
                        $i += $exposure($rows[$k]);
                        $have++;
                    }
                }
                if ($have < 7 || $c <= 0) {
                    continue;
                }
                $w = ($d + 4) % 7;
                $obs[$w] += $r['clicks'];
                $exp[$w] += $exposure($r) * $c / $i;
            }
        }
        $m = $var = [];
        $sw = $swm = 0.0;
        for ($w = 0; $w < 7; $w++) {
            if ($obs[$w] < 1 || $exp[$w] <= 0) {
                return null;
            }
            $m[$w] = log($obs[$w] / $exp[$w]);
            $var[$w] = $phi / $obs[$w];
            $sw += 1 / $var[$w];
            $swm += $m[$w] / $var[$w];
        }
        $centre = $swm / $sw;
        for ($w = 0; $w < 7; $w++) {
            $m[$w] -= $centre;
        }

        return [$m, $var];
    }

    /**
     * The account's own estimates before any shrinking, each with its error
     * variance, for pooling across the install's accounts
     * (FatigueInstallPool): the log of its pooled dispersion, its ads' trend
     * spread squared (tau2, the mean of each sampled trend's squared
     * distance from its day's median less its own error variance) and its
     * weekday offsets; null with fewer than MIN_SAMPLES samples.
     *
     * @param array<string, mixed> $history
     * @param array{days: array<int, array<string, list<float>>>, to: int} $replay
     * @return ?array{samples: int, lphi: array{0: float, 1: float}, tau2: array{0: float, 1: float},
     *   weekday: ?array{0: list<float>, 1: list<float>}, phi_weight: float}
     */
    public static function raw(array $history, array $replay): ?array
    {
        $samples = self::samples($replay);
        $n = count($samples);
        if ($n < self::MIN_SAMPLES) {
            return null;
        }
        [$phi, $phiWeight] = self::dispersion($samples, $n);
        $sw = 0.0;
        $logs = [];
        foreach ($samples as [, , , $p, $df]) {
            $logs[] = [log(max(1e-6, $p)), $df];
            $sw += $df;
        }
        $lphi = log($phi);
        $v = 0.0;
        foreach ($logs as [$l, $df]) {
            $v += $df * ($l - $lphi) ** 2;
        }
        $lphiVar = max(1e-6, $v / $sw / $n);
        $byDay = [];
        foreach ($samples as [$d, $b]) {
            $byDay[$d][] = $b;
        }
        $median = [];
        foreach ($byDay as $d => $bs) {
            sort($bs);
            $k = count($bs);
            $median[$d] = $k % 2 === 1 ? $bs[intdiv($k, 2)] : ($bs[$k / 2 - 1] + $bs[$k / 2]) / 2;
        }
        $e = [];
        foreach ($samples as [$d, $b, $se]) {
            $e[] = ($b - $median[$d]) ** 2 - $se * $se;
        }
        $mean = array_sum($e) / $n;
        $ev = 0.0;
        foreach ($e as $x) {
            $ev += ($x - $mean) ** 2;
        }

        return [
            'samples' => $n, 'lphi' => [$lphi, $lphiVar], 'tau2' => [$mean, max(1e-12, $ev / ($n - 1) / $n)],
            'weekday' => self::weekdayRaw($history, $phi), 'phi_weight' => $phiWeight,
        ];
    }
}
