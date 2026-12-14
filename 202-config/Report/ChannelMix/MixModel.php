<?php

declare(strict_types=1);

namespace Prosper202\Report\ChannelMix;

/**
 * A weekly marketing mix model: what each channel's spend adds to total
 * sales, whoever the clicks credit.
 *
 * Weekly sales = intercept + trend + a yearly season (from 52 weeks) + each
 * channel's effect. A channel's effect is its spend carried over into the
 * following weeks (adstock: a = θ·a + (1 − θ)·spend) and levelled off as
 * it grows (saturation: K·(1 − e^(−a/K))), times a return that is never
 * below zero. The fit is ridge regression on standardised columns, its
 * shrinkage chosen by generalised cross-validation (GCV); each channel's
 * carryover and saturation are chosen one channel at a time by the same
 * score, three passes, the score counting one degree of freedom for each
 * carryover above 0 and each saturation that bends, since choosing them
 * fits the weeks too. A channel the fit wants negative is dropped.
 *
 * Ranges come from a block wild bootstrap: each rerun keeps every week's
 * miss in its week, flips the sign of whole runs of weeks together (the
 * run as long as the misses' week-to-week correlation calls for,
 * Politis-White on an AR(1), 2 to 13 weeks), refits, and redraws every
 * channel's carryover and saturation, and the shrinkage, in proportion to
 * how well they fit. Misses keep their size where they had it and their
 * run where weeks miss together, so the ranges are not narrowed by either;
 * the 80% ranges were measured to hold the truth at about that rate on
 * autocorrelated noise (MixModelTest). The figures reported are the
 * reruns' medians. The random stream is seeded from the data's shape, so
 * the same weeks give the same answer.
 *
 * demandChecks() asks whether a channel's budget follows sales: whether
 * last week's sales, trend and season out, predict this week's spend
 * (Newey-West t, its own lags and the other channels held), and how far
 * its spend and sales move together once trend and season are out. What
 * neither can see is a budget that follows this week's demand alone: the
 * weeks read the same as spend that makes sales, so ChannelMix reads a
 * strong correlation as unidentified rather than as an effect.
 *
 * Pure arithmetic: no database, no clock, no request.
 */
final class MixModel
{
    /** Carryover tried for each channel: the share of last week's effect kept. */
    public const array THETAS = [0, 0.15, 0.3, 0.45, 0.6, 0.75, 0.85];
    /** Saturation scale as a multiple of mean carried-over spend; 1e4 is a straight line. */
    public const array KMULT = [0.75, 1.5, 3, 1e4];
    /** Ridge shrinkage tried, per row, on standardised columns. */
    public const array LAMS = [0.001, 0.003, 0.01, 0.03, 0.1, 0.3];

    public const int MIN_WEEKS = 20;
    public const int MAX_WEEKS = 156;
    public const int MAX_CHANNELS = 12;
    /** Weeks a holdout leaves out of the fit to measure its miss, from 40 weeks. */
    public const int HOLDOUT_WEEKS = 8;
    /** The share of spend a "next dollar" return adds. */
    public const float NEXT_SPEND = 0.1;
    /** The demand check's regression needs this many more weeks than columns. */
    public const int FEEDBACK_SPARE_ROWS = 20;

    /** The shortest and longest runs of weeks the bootstrap flips together. */
    private const int MIN_BLOCK = 2;
    private const int MAX_BLOCK = 13;
    private const int SEED = 424242;

    private function __construct()
    {
    }

    /**
     * @param list<array{d: int, y: float, x: list<float>}> $weeks oldest first, one row a week:
     *        d the week's first day (days since 1970-01-01), y its sales, x each channel's spend
     * @param int $channels how many spend figures each week carries
     * @param ?int $reruns the bootstrap's reruns; null sizes it from the data
     * @return ?array<string, mixed> null when no fit can be made of these numbers
     */
    public static function analyse(array $weeks, int $channels, ?int $reruns = null): ?array
    {
        $n = count($weeks);
        $C = $channels;
        if ($n < self::MIN_WEEKS || $n > self::MAX_WEEKS) {
            throw new \InvalidArgumentException(
                'The model takes ' . self::MIN_WEEKS . ' to ' . self::MAX_WEEKS . " weeks, not $n"
            );
        }
        if ($C < 1 || $C > self::MAX_CHANNELS) {
            throw new \InvalidArgumentException('The model takes 1 to ' . self::MAX_CHANNELS . " channels, not $C");
        }
        $y = [];
        $X = array_fill(0, $C, []);
        foreach ($weeks as $i => $week) {
            if (count($week['x']) !== $C) {
                throw new \InvalidArgumentException("Week $i carries " . count($week['x']) . " spend figures, not $C");
            }
            $y[] = (float) $week['y'];
            foreach ($week['x'] as $j => $spend) {
                $X[$j][] = max(0.0, (float) $spend);
            }
        }
        $base = self::design($weeks);
        $colsFor = static fn (int $j, int $t, int $k): array
            => self::channelCol($X[$j], (float) self::THETAS[$t], (float) self::KMULT[$k])['col'];

        // Start every channel at moderate carryover and saturation, then improve one channel at a time.
        $hp = array_fill(0, $C, ['t' => 2, 'k' => 2]);
        $cache = [];
        for ($j = 0; $j < $C; $j++) {
            $cache[$j] = $colsFor($j, 2, 2);
        }
        $cur = self::bestLam($y, $base, $cache, self::shapeDf($hp));
        if ($cur === null) {
            return null;
        }
        $scores = array_fill(0, $C, []);
        for ($pass = 0; $pass < 3; $pass++) {
            $changed = false;
            for ($j = 0; $j < $C; $j++) {
                $sc = [];
                foreach (array_keys(self::THETAS) as $t) {
                    foreach (array_keys(self::KMULT) as $k) {
                        $trial = $cache;
                        $trial[$j] = $colsFor($j, $t, $k);
                        $f = self::fitOnce($y, $base, $trial, $cur['l']);
                        $trialHp = $hp;
                        $trialHp[$j] = ['t' => $t, 'k' => $k];
                        $sc[] = ['t' => $t, 'k' => $k, 'g' => $f === null ? INF : self::score($f, self::shapeDf($trialHp))];
                    }
                }
                $scores[$j] = $sc;
                $b = $sc[0];
                foreach ($sc as $s) {
                    if ($s['g'] < $b['g']) {
                        $b = $s;
                    }
                }
                if ($b['t'] !== $hp[$j]['t'] || $b['k'] !== $hp[$j]['k']) {
                    $hp[$j] = ['t' => $b['t'], 'k' => $b['k']];
                    $cache[$j] = $colsFor($j, $b['t'], $b['k']);
                    $changed = true;
                }
            }
            $cur = self::bestLam($y, $base, $cache, self::shapeDf($hp));
            if ($cur === null) {
                return null;
            }
            if (!$changed) {
                break;
            }
        }
        $lam = $cur['l'];
        $fit = $cur['f'];

        // Each channel's settings weighted by how well they fit, tempered (n/8, not n/2)
        // so settings that fit nearly as well keep a real share in the reruns: which
        // curve the weeks follow is itself uncertain, and the ranges have to carry it.
        $hw = [];
        foreach ($scores as $sc) {
            $hw[] = self::fitWeights(array_column($sc, 'g'), $n);
        }
        $lamScores = [];
        foreach (self::LAMS as $l) {
            $f = self::fitOnce($y, $base, $cache, $l);
            $lamScores[] = $f === null ? INF : self::score($f, self::shapeDf($hp));
        }
        $lw = self::fitWeights($lamScores, $n);

        $spendTot = [];
        foreach ($X as $x) {
            $spendTot[] = array_sum($x);
        }
        $ySum = 0.0;
        foreach ($y as $v) {
            $ySum += $v;
        }
        $ym = $ySum / $n;

        $point = self::effects($X, $spendTot, $fit['chB'], $hp);

        // Block wild bootstrap of the misses, with settings redrawn from their weights.
        // The misses are scaled up for every parameter the fit spent, the curve's included.
        $infl = sqrt($n / max(1, $n - $fit['df'] - self::shapeDf($hp)));
        $res = [];
        foreach ($y as $i => $v) {
            $res[] = ($v - $fit['pred'][$i]) * $infl;
        }
        $block = self::blockLength($res);
        $B = $reruns ?? max(120, min(300, (int) round(300 * 600 / ($n * $C))));
        $rng = new MixRandom(self::SEED + $n * 31 + $C);
        $pick = static function (array $w) use ($rng): int {
            $u = $rng->next();
            $i = 0;
            $last = count($w) - 1;
            while ($i < $last && $u > $w[$i]) {
                $u -= $w[$i];
                $i++;
            }

            return $i;
        };
        $boot = array_fill(0, $C, ['contrib' => [], 'roi' => [], 'mroi' => []]);
        $bootMroi = [];
        $kinds = count(self::KMULT);
        for ($b = 0; $b < $B; $b++) {
            // Each week keeps its own miss, so a busy season's larger misses stay in it, and
            // each run of $block weeks has its sign flipped together, so misses that run on
            // for weeks stay together. The runs start at a random week.
            $ys = array_fill(0, $n, 0.0);
            for ($i = -(int) floor($rng->next() * $block); $i < $n; $i += $block) {
                $sign = $rng->next() < 0.5 ? -1.0 : 1.0;
                for ($k = max(0, $i); $k < $i + $block && $k < $n; $k++) {
                    $ys[$k] = $fit['pred'][$k] + $sign * $res[$k];
                }
            }
            $set = [];
            $cols = [];
            foreach ($hw as $j => $w) {
                $g = $pick($w);
                $set[$j] = ['t' => intdiv($g, $kinds), 'k' => $g % $kinds];
            }
            foreach ($set as $j => $st) {
                $cols[$j] = $colsFor($j, $st['t'], $st['k']);
            }
            $f = self::fitOnce($ys, $base, $cols, self::LAMS[$pick($lw)]);
            if ($f === null) {
                continue;
            }
            $ef = self::effects($X, $spendTot, $f['chB'], $set);
            $row = [];
            foreach ($ef as $j => $e) {
                $boot[$j]['contrib'][] = $e['contrib'];
                $boot[$j]['roi'][] = $e['roi'];
                $boot[$j]['mroi'][] = $e['mroi'];
                $row[] = $e['mroi'];
            }
            $bootMroi[] = $row;
        }

        $spendAll = array_sum($spendTot);
        $chans = [];
        foreach ($X as $j => $x) {
            $th = (float) self::THETAS[$hp[$j]['t']];
            $km = (float) self::KMULT[$hp[$j]['k']];
            $c = self::channelCol($x, $th, $km);
            $meanA = array_sum($c['A']) / $n;
            $m = $spendTot[$j] / $n;
            $cv = 0.0;
            if ($m > 0) {
                $ss = 0.0;
                foreach ($x as $v) {
                    $ss += ($v - $m) * ($v - $m);
                }
                $cv = sqrt($ss / $n) / $m;
            }
            $roiRuns = $boot[$j]['roi'];
            $r = [
                'spend' => $spendTot[$j],
                'share' => $spendAll > 0 ? $spendTot[$j] / $spendAll : 0.0,
                'theta' => $th,
                'half_life' => $th > 0 ? log(0.5) / log($th) : 0.0,
                'sat_level' => $km > 1e3 ? 0.0 : 1 - exp(-$meanA / $c['K']),
                'linear' => $km > 1e3,
                'cv' => $cv,
                'zero_weeks' => count(array_filter($x, static fn (float $v): bool => $v == 0.0)),
                'weeks_with_spend' => count(array_filter($x, static fn (float $v): bool => $v > 0.0)),
                'contrib' => $point[$j]['contrib'],
                'roi' => $point[$j]['roi'],
                'mroi' => $point[$j]['mroi'],
                'series' => $point[$j]['series'],
                'dropped' => !$fit['active'][$j] || $fit['chB'][$j] <= 0,
                'contrib_range' => self::q3($boot[$j]['contrib']),
                'roi_range' => self::q3($roiRuns),
                'mroi_range' => self::q3($boot[$j]['mroi']),
                'p_zero' => $roiRuns === []
                    ? 1.0
                    : count(array_filter($roiRuns, static fn (float $v): bool => $v <= 1e-9)) / count($roiRuns),
            ];
            // The bagged figures (the reruns' medians) are steadier than the one best fit.
            if (count($roiRuns) > 20) {
                $r['fit_roi'] = $r['roi'];
                $r['roi'] = $r['roi_range']['mid'];
                $r['contrib'] = $r['contrib_range']['mid'];
                $r['mroi'] = $r['mroi_range']['mid'];
            }
            $r['clear'] = $r['roi_range']['lo'] !== null && $r['roi_range']['lo'] > 0;
            $chans[] = $r;
        }

        // Fit quality: in-sample R² and the average miss on the last weeks, held out.
        $sst = 0.0;
        foreach ($y as $v) {
            $sst += ($v - $ym) * ($v - $ym);
        }
        $r2 = $sst > 0 ? 1 - $fit['rss'] / $sst : 0.0;
        $mape = null;
        if ($n >= 40) {
            $idx = range(0, $n - self::HOLDOUT_WEEKS - 1);
            $f = self::fitOnce($y, $base, $cache, $lam, $idx);
            if ($f !== null) {
                $e = 0.0;
                $k = 0;
                for ($i = $n - self::HOLDOUT_WEEKS; $i < $n; $i++) {
                    if ($y[$i] != 0.0) {
                        $e += abs(($y[$i] - $f['pred'][$i]) / $y[$i]);
                        $k++;
                    }
                }
                $mape = $k > 0 ? $e / $k : null;
            }
        }
        $media = 0.0;
        foreach ($chans as $c) {
            $media += $c['contrib'];
        }
        $baseSeries = [];
        foreach ($fit['pred'] as $i => $p) {
            $s = 0.0;
            foreach ($chans as $c) {
                $s += $c['series'][$i];
            }
            $baseSeries[] = $p - $s;
        }

        $seasonal = false;
        foreach ($base as $b) {
            $seasonal = $seasonal || $b['name'] === 's1';
        }
        $together = [];
        for ($a = 0; $a < $C; $a++) {
            for ($b = $a + 1; $b < $C; $b++) {
                $r = self::corr($X[$a], $X[$b]);
                if ($r > 0.7) {
                    $together[] = ['a' => $a, 'b' => $b, 'r' => $r];
                }
            }
        }
        $demand = self::demandChecks($X, $y, $base);
        foreach ($demand as $j => $d) {
            $chans[$j]['responds_t'] = $d['t'];
            $chans[$j]['moves_r'] = $d['r'];
        }

        return [
            'n' => $n,
            'channels' => $chans,
            'r2' => $r2,
            'mape' => $mape,
            'y_sum' => $ySum,
            'media' => $media,
            'base' => $ySum - $media,
            'pred' => $fit['pred'],
            'base_series' => $baseSeries,
            'seasonal' => $seasonal,
            'lambda' => $lam,
            'reruns' => count($bootMroi),
            'together' => $together,
            'boot_mroi' => $bootMroi,
        ];
    }

    /**
     * Whether each channel's spend looks set by demand rather than the other
     * way round, which the fit cannot tell apart: a budget raised when sales
     * would have risen anyway is credited with those sales.
     *
     * `t` asks whether spend follows sales: the t statistic of this week's
     * sales (less trend and season) in a regression of next week's spend on
     * it, with the spend's own last two weeks, the other channels' spend this
     * week, and trend and season next week held fixed. Spend set
     * independently of sales is not predicted by them once its own past is
     * known; spend raised after good weeks is. The standard error is Newey
     * and West's with each week's residual scaled for its leverage (HC3), so
     * a run of weeks or one large week does not make chance read as a
     * finding. Null where there are too few weeks for the regression.
     *
     * `r` is the correlation of spend and sales week by week once trend and
     * season are taken out of both: near 1, the weeks cannot say whether the
     * spend moved the sales or the sales moved the spend.
     *
     * @param list<list<float>> $X
     * @param list<float> $y
     * @param list<array{v: list<float>}> $base
     * @return list<array{t: ?float, r: float}>
     */
    public static function demandChecks(array $X, array $y, array $base): array
    {
        $n = count($y);
        $C = count($X);
        $design = static function (int $i) use ($base): array {
            $row = [1.0];
            foreach ($base as $b) {
                $row[] = $b['v'][$i];
            }

            return $row;
        };
        $baseRows = array_map($design, range(0, $n - 1));
        $yDev = self::olsResiduals($baseRows, $y);
        $out = [];
        foreach ($X as $j => $x) {
            $xDev = self::olsResiduals($baseRows, $x);
            $r = $yDev === null || $xDev === null ? 0.0 : self::corr($xDev, $yDev);
            $t = null;
            $rows = [];
            $next = [];
            for ($i = 1; $i < $n - 1; $i++) {
                $row = $design($i + 1);
                $row[] = $x[$i];
                $row[] = $x[$i - 1];
                foreach ($X as $k => $other) {
                    if ($k !== $j) {
                        $row[] = $other[$i];
                    }
                }
                $row[] = $yDev === null ? 0.0 : $yDev[$i];
                $rows[] = $row;
                $next[] = $x[$i + 1];
            }
            if ($yDev !== null && count($rows) - count($rows[0] ?? []) >= self::FEEDBACK_SPARE_ROWS) {
                $t = self::hacT($rows, $next);
            }
            $out[] = ['t' => $t, 'r' => $r];
        }

        return $out;
    }

    /**
     * Least-squares residuals of $y on $rows; null when the columns are collinear.
     *
     * @param list<list<float>> $rows
     * @param list<float> $y
     * @return ?list<float>
     */
    private static function olsResiduals(array $rows, array $y): ?array
    {
        $p = count($rows[0]);
        $XtX = array_fill(0, $p, array_fill(0, $p, 0.0));
        $Xty = array_fill(0, $p, 0.0);
        foreach ($rows as $i => $row) {
            for ($a = 0; $a < $p; $a++) {
                $Xty[$a] += $row[$a] * $y[$i];
                for ($b = 0; $b < $p; $b++) {
                    $XtX[$a][$b] += $row[$a] * $row[$b];
                }
            }
        }
        $beta = self::solve($XtX, $Xty);
        if ($beta === null) {
            return null;
        }
        $out = [];
        foreach ($rows as $i => $row) {
            $fit = 0.0;
            foreach ($row as $a => $v) {
                $fit += $v * $beta[$a];
            }
            $out[] = $y[$i] - $fit;
        }

        return $out;
    }

    /**
     * The t statistic of the last column's coefficient in a least-squares fit,
     * with a Newey-West (Bartlett, floor(4·(n/100)^(2/9)) lags) standard error
     * of residuals scaled by 1/(1 − leverage). Null when the columns are
     * collinear or the error is not positive.
     *
     * @param list<list<float>> $rows
     * @param list<float> $y
     */
    private static function hacT(array $rows, array $y): ?float
    {
        $n = count($rows);
        $p = count($rows[0]);
        $XtX = array_fill(0, $p, array_fill(0, $p, 0.0));
        $Xty = array_fill(0, $p, 0.0);
        foreach ($rows as $i => $row) {
            for ($a = 0; $a < $p; $a++) {
                $Xty[$a] += $row[$a] * $y[$i];
                for ($b = 0; $b < $p; $b++) {
                    $XtX[$a][$b] += $row[$a] * $row[$b];
                }
            }
        }
        $inv = self::inverse($XtX);
        if ($inv === null) {
            return null;
        }
        $beta = array_fill(0, $p, 0.0);
        for ($a = 0; $a < $p; $a++) {
            for ($b = 0; $b < $p; $b++) {
                $beta[$a] += $inv[$a][$b] * $Xty[$b];
            }
        }
        $last = $p - 1;
        $c = $inv[$last];
        $score = [];
        foreach ($rows as $i => $row) {
            $fit = 0.0;
            $lev = 0.0;
            $dot = 0.0;
            foreach ($row as $a => $v) {
                $fit += $v * $beta[$a];
                $dot += $c[$a] * $v;
                $u = 0.0;
                foreach ($row as $b => $w) {
                    $u += $inv[$a][$b] * $w;
                }
                $lev += $v * $u;
            }
            $score[] = $dot * ($y[$i] - $fit) / max(1e-6, 1 - $lev);
        }
        $lags = (int) floor(4 * ($n / 100) ** (2 / 9));
        $var = 0.0;
        foreach ($score as $v) {
            $var += $v * $v;
        }
        for ($l = 1; $l <= $lags; $l++) {
            $g = 0.0;
            for ($i = $l; $i < $n; $i++) {
                $g += $score[$i] * $score[$i - $l];
            }
            $var += 2 * (1 - $l / ($lags + 1)) * $g;
        }

        return $var > 0 && is_finite($var) ? $beta[$last] / sqrt($var) : null;
    }

    /**
     * The move by next-dollar return: from the lowest among the channels
     * money may leave to the highest among those it may go to, with the
     * share of reruns that rank the two the same way. Null with fewer than
     * 21 reruns or no such pair.
     *
     * @param array<string, mixed> $model analyse()'s answer
     * @param list<bool> $mayGive the channels money may be taken from
     * @param list<bool> $mayTake the channels money may be moved to
     * @return ?array{from: int, to: int, p: float}
     */
    public static function ranking(array $model, array $mayGive, array $mayTake): ?array
    {
        $runs = $model['boot_mroi'];
        if (count($runs) <= 20) {
            return null;
        }
        $mroi = array_column($model['channels'], 'mroi');
        $takers = array_keys(array_filter($mayTake));
        if ($takers === []) {
            return null;
        }
        usort($takers, static fn (int $a, int $b): int => [$mroi[$b], $a] <=> [$mroi[$a], $b]);
        $top = $takers[0];
        $givers = array_values(array_filter(
            array_keys(array_filter($mayGive)),
            static fn (int $j): bool => $j !== $top
        ));
        if ($givers === []) {
            return null;
        }
        usort($givers, static fn (int $a, int $b): int => [$mroi[$a], $a] <=> [$mroi[$b], $b]);
        $low = $givers[0];
        $agree = count(array_filter($runs, static fn (array $m): bool => $m[$top] > $m[$low]));

        return ['from' => $low, 'to' => $top, 'p' => $agree / count($runs)];
    }

    /**
     * The non-channel columns: trend, and from 52 weeks a yearly season as two
     * sine and cosine pairs. A column that does not vary is left out.
     *
     * @param list<array{d: int}> $weeks
     * @return list<array{name: string, v: list<float>, pen: float}>
     */
    public static function design(array $weeks): array
    {
        $n = count($weeks);
        $base = [];
        $trend = [];
        foreach ($weeks as $i => $w) {
            $trend[] = $i / $n;
        }
        $base[] = ['name' => 'trend', 'v' => $trend, 'pen' => 0.2];
        if ($n >= 52) {
            $d0 = $weeks[0]['d'];
            foreach ([1, 2] as $k) {
                $sin = [];
                $cos = [];
                foreach ($weeks as $w) {
                    $angle = 2 * M_PI * $k * (($w['d'] - $d0) / 7) / 52.18;
                    $sin[] = sin($angle);
                    $cos[] = cos($angle);
                }
                $base[] = ['name' => 's' . $k, 'v' => $sin, 'pen' => 0.5];
                $base[] = ['name' => 'c' . $k, 'v' => $cos, 'pen' => 0.5];
            }
        }

        return array_values(array_filter($base, static function (array $b) use ($n): bool {
            $m = array_sum($b['v']) / $n;
            foreach ($b['v'] as $v) {
                if (abs($v - $m) > 1e-12) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Spend carried over: a = θ·a + (1 − θ)·spend, starting from the mean of the first 4 weeks.
     *
     * @param list<float> $x
     * @return list<float>
     */
    public static function adstock(array $x, float $theta): array
    {
        $n = count($x);
        $out = [];
        $a = 0.0;
        $k0 = min(4, $n);
        for ($i = 0; $i < $k0; $i++) {
            $a += $x[$i] / $k0;
        }
        for ($i = 0; $i < $n; $i++) {
            $a = $theta * $a + (1 - $theta) * $x[$i];
            $out[] = $a;
        }

        return $out;
    }

    /** g(a) = K·(1 − e^(−a/K)): slope 1 at no spend, levelling off at K. */
    public static function sat(float $a, float $K): float
    {
        return $K > 1e8 ? $a : $K * (1 - exp(-$a / $K));
    }

    /**
     * @param list<float> $x
     * @return array{col: list<float>, K: float, A: list<float>}
     */
    public static function channelCol(array $x, float $theta, float $kmult): array
    {
        $A = self::adstock($x, $theta);
        $m = 0.0;
        foreach ($A as $v) {
            $m += $v;
        }
        $m /= count($A);
        $K = $kmult * ($m != 0.0 ? $m : 1.0);
        $col = [];
        foreach ($A as $v) {
            $col[] = self::sat($v, $K);
        }

        return ['col' => $col, 'K' => $K, 'A' => $A];
    }

    /**
     * One ridge fit. Columns are standardised, the intercept is free, and a
     * channel the fit wants negative is dropped and the rest refitted.
     *
     * @param list<float> $y
     * @param list<array{v: list<float>, pen: float}> $baseCols
     * @param list<list<float>> $chanCols
     * @param ?list<int> $idx the weeks to fit on; all when null
     * @return ?array{n: int, b0: float, chB: list<float>, pred: list<float>, rss: float, df: float, gcv: float,
     *     active: list<bool>}
     */
    public static function fitOnce(array $y, array $baseCols, array $chanCols, float $lam, ?array $idx = null): ?array
    {
        $rows = $idx ?? array_keys($y);
        $n = count($rows);
        $cols = [];
        foreach ($baseCols as $b) {
            $cols[] = ['v' => $b['v'], 'pen' => $b['pen'], 'ch' => -1];
        }
        foreach ($chanCols as $j => $c) {
            $cols[] = ['v' => $c, 'pen' => 1.0, 'ch' => $j];
        }
        $active = array_fill(0, count($cols), true);
        for ($pass = 0; $pass < 6; $pass++) {
            $use = array_keys(array_filter($active));
            $q = count($use);
            $mu = [];
            $sd = [];
            foreach ($use as $k => $ci) {
                $v = $cols[$ci]['v'];
                $s = 0.0;
                foreach ($rows as $r) {
                    $s += $v[$r];
                }
                $mu[$k] = $s / $n;
                $ss = 0.0;
                foreach ($rows as $r) {
                    $d = $v[$r] - $mu[$k];
                    $ss += $d * $d;
                }
                $sdk = sqrt($ss / $n);
                $sd[$k] = $sdk != 0.0 && !is_nan($sdk) ? $sdk : 1.0;
            }
            $ym = 0.0;
            foreach ($rows as $r) {
                $ym += $y[$r];
            }
            $ym /= $n;
            $XtX = array_fill(0, $q, array_fill(0, $q, 0.0));
            $Xty = array_fill(0, $q, 0.0);
            foreach ($rows as $r) {
                $z = [];
                foreach ($use as $k => $ci) {
                    $z[$k] = ($cols[$ci]['v'][$r] - $mu[$k]) / $sd[$k];
                }
                $yy = $y[$r] - $ym;
                for ($a = 0; $a < $q; $a++) {
                    $Xty[$a] += $z[$a] * $yy;
                    for ($b = $a; $b < $q; $b++) {
                        $XtX[$a][$b] += $z[$a] * $z[$b];
                    }
                }
            }
            for ($a = 0; $a < $q; $a++) {
                for ($b = 0; $b < $a; $b++) {
                    $XtX[$a][$b] = $XtX[$b][$a];
                }
            }
            $A = $XtX;
            foreach ($use as $k => $ci) {
                $A[$k][$k] += $lam * $n * $cols[$ci]['pen'];
            }
            $bz = self::solve($A, $Xty);
            if ($bz === null) {
                return null;
            }
            $neg = false;
            foreach ($use as $k => $ci) {
                if ($cols[$ci]['ch'] >= 0 && $bz[$k] < 0) {
                    $active[$ci] = false;
                    $neg = true;
                }
            }
            if ($neg) {
                continue;
            }
            $beta = [];
            $b0 = $ym;
            foreach ($use as $k => $ci) {
                $beta[$k] = $bz[$k] / $sd[$k];
            }
            foreach ($use as $k => $ci) {
                $b0 -= $beta[$k] * $mu[$k];
            }
            $pred = [];
            foreach (array_keys($y) as $i) {
                $s = $b0;
                foreach ($use as $k => $ci) {
                    $s += $beta[$k] * $cols[$ci]['v'][$i];
                }
                $pred[] = $s;
            }
            $rss = 0.0;
            foreach ($rows as $r) {
                $d = $y[$r] - $pred[$r];
                $rss += $d * $d;
            }
            $Ai = self::inverse($A);
            $df = 1.0;
            if ($Ai !== null) {
                for ($a = 0; $a < $q; $a++) {
                    for ($b = 0; $b < $q; $b++) {
                        $df += $Ai[$a][$b] * $XtX[$b][$a];
                    }
                }
            }
            $chB = array_fill(0, count($chanCols), 0.0);
            foreach ($use as $k => $ci) {
                if ($cols[$ci]['ch'] >= 0) {
                    $chB[$cols[$ci]['ch']] = $beta[$k];
                }
            }
            $activeCh = [];
            foreach ($cols as $ci => $c) {
                if ($c['ch'] >= 0) {
                    $activeCh[$c['ch']] = $active[$ci];
                }
            }
            $dof = max(1, $n - $df);

            return [
                'n' => $n,
                'b0' => $b0,
                'chB' => $chB,
                'pred' => $pred,
                'rss' => $rss,
                'df' => $df,
                'gcv' => $n * $rss / ($dof * $dof),
                'active' => $activeCh,
            ];
        }

        return null;
    }

    /**
     * Gaussian elimination with partial pivoting; null when $A is singular.
     *
     * @param list<list<float>> $A square
     * @param list<float> $b
     * @return ?list<float>
     */
    public static function solve(array $A, array $b): ?array
    {
        $x = self::eliminate($A, [$b]);

        return $x === null ? null : $x[0];
    }

    /**
     * @param list<list<float>> $A square
     * @return ?list<list<float>> the inverse, row by row
     */
    private static function inverse(array $A): ?array
    {
        $n = count($A);
        $units = [];
        for ($j = 0; $j < $n; $j++) {
            $e = array_fill(0, $n, 0.0);
            $e[$j] = 1.0;
            $units[] = $e;
        }
        $columns = self::eliminate($A, $units);
        if ($columns === null) {
            return null;
        }
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                $out[$i][$j] = $columns[$j][$i];
            }
        }

        return $out;
    }

    /**
     * Solves A·x = b for each right-hand side. The row operations depend only
     * on A, so each b gets exactly the arithmetic a solve of it alone would.
     *
     * @param list<list<float>> $A
     * @param list<list<float>> $rhs
     * @return ?list<list<float>>
     */
    private static function eliminate(array $A, array $rhs): ?array
    {
        $n = count($A);
        $m = count($rhs);
        $M = [];
        for ($i = 0; $i < $n; $i++) {
            $row = array_values($A[$i]);
            foreach ($rhs as $b) {
                $row[] = $b[$i];
            }
            $M[] = $row;
        }
        $width = $n + $m;
        for ($c = 0; $c < $n; $c++) {
            $p = $c;
            for ($r = $c + 1; $r < $n; $r++) {
                if (abs($M[$r][$c]) > abs($M[$p][$c])) {
                    $p = $r;
                }
            }
            if (!(abs($M[$p][$c]) >= 1e-12)) {
                return null;
            }
            if ($p !== $c) {
                [$M[$c], $M[$p]] = [$M[$p], $M[$c]];
            }
            $pivot = $M[$c];
            for ($r = $c + 1; $r < $n; $r++) {
                $f = $M[$r][$c] / $pivot[$c];
                if ($f != 0.0 && !is_nan($f)) {
                    for ($k = $c; $k < $width; $k++) {
                        $M[$r][$k] -= $f * $pivot[$k];
                    }
                }
            }
        }
        $out = [];
        for ($j = 0; $j < $m; $j++) {
            $x = array_fill(0, $n, 0.0);
            $col = $n + $j;
            for ($r = $n - 1; $r >= 0; $r--) {
                $s = $M[$r][$col];
                for ($k = $r + 1; $k < $n; $k++) {
                    $s -= $M[$r][$k] * $x[$k];
                }
                $x[$r] = $s / $M[$r][$r];
            }
            $out[] = $x;
        }

        return $out;
    }

    /**
     * The shrinkage with the lowest GCV score, and its fit.
     *
     * @param list<float> $y
     * @param list<array{v: list<float>, pen: float}> $base
     * @param list<list<float>> $chs
     * @param int $shapeDf the parameters the channels' curves spent (shapeDf())
     * @return ?array{l: float, f: array<string, mixed>}
     */
    private static function bestLam(array $y, array $base, array $chs, int $shapeDf): ?array
    {
        $best = null;
        foreach (self::LAMS as $l) {
            $f = self::fitOnce($y, $base, $chs, $l);
            if ($f !== null && ($best === null || self::score($f, $shapeDf) < self::score($best['f'], $shapeDf))) {
                $best = ['l' => $l, 'f' => $f];
            }
        }

        return $best;
    }

    /**
     * A fit's GCV score with the parameters its channels' curves spent counted as
     * degrees of freedom: a curve chosen from the data is fitted to it like a
     * coefficient, and an uncounted one lets a steep curve win on noise (and a
     * steep curve credits a channel with sales below any spend it ever had).
     *
     * @param array{rss: float, df: float} $f
     */
    private static function score(array $f, int $shapeDf): float
    {
        $n = $f['n'];
        $dof = max(1.0, $n - $f['df'] - $shapeDf);

        return $n * $f['rss'] / ($dof * $dof);
    }

    /**
     * The parameters a set of channel curves spends: one for each carryover
     * above zero and one for each saturation that is not a straight line.
     *
     * @param array<int, array{t: int, k: int}> $hp
     */
    private static function shapeDf(array $hp): int
    {
        $df = 0;
        foreach ($hp as $h) {
            $df += (self::THETAS[$h['t']] > 0 ? 1 : 0) + (self::KMULT[$h['k']] < 1e3 ? 1 : 0);
        }

        return $df;
    }

    /**
     * How many weeks the bootstrap flips together: the rule for an AR(1)
     * series (Politis and White's optimal block, (2ρ/(1 − ρ²))^(2/3)·n^(1/3)),
     * from the misses' week-to-week correlation, between MIN_BLOCK and
     * MAX_BLOCK and at most a quarter of the weeks.
     *
     * @param list<float> $res
     */
    public static function blockLength(array $res): int
    {
        $n = count($res);
        $m = array_sum($res) / $n;
        $c0 = 0.0;
        $c1 = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $c0 += ($res[$i] - $m) ** 2;
            if ($i > 0) {
                $c1 += ($res[$i] - $m) * ($res[$i - 1] - $m);
            }
        }
        $rho = $c0 > 0 ? max(0.0, min(0.9, $c1 / $c0)) : 0.0;
        $b = (int) ceil((2 * $rho / (1 - $rho * $rho)) ** (2 / 3) * $n ** (1 / 3));

        return max(self::MIN_BLOCK, min(self::MAX_BLOCK, intdiv($n, 4), $b));
    }

    /**
     * Weights for settings from their scores: e^(−(n/8)·ln(g/g0)), summing to 1.
     *
     * @param list<float> $scores
     * @return list<float>
     */
    private static function fitWeights(array $scores, int $n): array
    {
        $g0 = min($scores);
        $w = [];
        foreach ($scores as $g) {
            $w[] = is_finite($g) && $g0 > 0 ? exp(-($n / 8) * log($g / $g0)) : 0.0;
        }
        $W = array_sum($w);
        if (!($W > 0) || !is_finite($W)) {
            // A perfect fit scores 0: all the weight goes to the best setting.
            $best = (int) array_search($g0, $scores, true);

            return array_map(static fn (int $i): float => $i === $best ? 1.0 : 0.0, array_keys($scores));
        }

        return array_map(static fn (float $v): float => $v / $W, $w);
    }

    /**
     * What each channel adds, its average return, and the return on the next 10% of spend.
     *
     * @param list<list<float>> $X
     * @param list<float> $spendTot
     * @param list<float> $chB
     * @param array<int, array{t: int, k: int}> $settings
     * @return list<array{contrib: float, roi: float, mroi: float, series: list<float>}>
     */
    private static function effects(array $X, array $spendTot, array $chB, array $settings): array
    {
        $out = [];
        foreach ($X as $j => $x) {
            $th = (float) self::THETAS[$settings[$j]['t']];
            $c = self::channelCol($x, $th, (float) self::KMULT[$settings[$j]['k']]);
            $sum = 0.0;
            foreach ($c['col'] as $v) {
                $sum += $v;
            }
            $contrib = $sum * $chB[$j];
            $x2 = array_map(static fn (float $v): float => $v * (1 + self::NEXT_SPEND), $x);
            $up = 0.0;
            foreach (self::adstock($x2, $th) as $v) {
                $up += self::sat($v, $c['K']);
            }
            $up *= $chB[$j];
            $spent = $spendTot[$j];
            $out[] = [
                'contrib' => $contrib,
                'roi' => $spent > 0 ? $contrib / $spent : 0.0,
                'mroi' => $spent > 0 ? ($up - $contrib) / (self::NEXT_SPEND * $spent) : 0.0,
                'series' => array_map(static fn (float $v): float => $v * $chB[$j], $c['col']),
            ];
        }

        return $out;
    }

    /**
     * @param list<float> $a
     * @return array{lo: ?float, mid: ?float, hi: ?float} the 10th, 50th and 90th percentiles; null with no runs
     */
    private static function q3(array $a): array
    {
        return ['lo' => self::quantile($a, 0.1), 'mid' => self::quantile($a, 0.5), 'hi' => self::quantile($a, 0.9)];
    }

    /** @param list<float> $values */
    public static function quantile(array $values, float $q): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values, SORT_NUMERIC);
        $last = count($values) - 1;
        $i = $last * $q;
        $lo = (int) floor($i);

        return $values[$lo] + ($values[min($last, $lo + 1)] - $values[$lo]) * ($i - $lo);
    }

    /**
     * Pearson correlation; 0 when either series does not vary.
     *
     * @param list<float> $a
     * @param list<float> $b
     */
    public static function corr(array $a, array $b): float
    {
        $n = count($a);
        $ma = array_sum($a) / $n;
        $mb = array_sum($b) / $n;
        $sab = 0.0;
        $saa = 0.0;
        $sbb = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $sab += ($a[$i] - $ma) * ($b[$i] - $mb);
            $saa += ($a[$i] - $ma) * ($a[$i] - $ma);
            $sbb += ($b[$i] - $mb) * ($b[$i] - $mb);
        }

        return $saa > 0 && $sbb > 0 ? $sab / sqrt($saa * $sbb) : 0.0;
    }
}
