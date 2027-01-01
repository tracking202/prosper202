<?php

declare(strict_types=1);

namespace Prosper202\Report\Daypart;

/**
 * The hour-by-day model on Prosper202's own cells. Each day-and-hour
 * cell's rate (conversions or revenue per unit of exposure) is a
 * gamma-Poisson estimate shrunk toward its hour and day pattern, each
 * effect itself shrunk toward the account, with every prior's strength
 * estimated from the data (empirical Bayes). From it come the odds each
 * cell misses the target, a bid adjustment, the hours to switch off, and a
 * schedule of at most six running blocks a day (Google Ads' limit).
 *
 * The arithmetic is the engine's (tests/Report/Daypart/hour-by-day-engine.js),
 * which HourByDayModelParityTest holds it to; rounding is JavaScript's
 * Math.round() so both draw the same schedule.
 *
 * One rule is this port's own, because Prosper202's cells, unlike an ad
 * platform's export, include hours with no exposure: free traffic, or a
 * campaign that did not run then. Such an hour is not judged. Its sales do
 * not feed the hour and day effects (a free sale would make an hour look
 * cheap), it gets no bid and is not switched off, and the schedule leaves it
 * out, so a pasted schedule never turns on an hour nothing was spent in.
 */
final class HourByDayModel
{
    public const int MAX_BLOCKS = 6;
    public const float DEFAULT_CAP = 0.5;
    /** How far from the average an hour must be for its bid to move. */
    public const float MARGIN = 0.1;
    /** How sure the model must be before it moves a bid or turns an hour off. */
    public const float SURE = 0.9;

    /**
     * @param list<list<array{x: float, c: float, v: float}>> $rows one row
     *   of 24 cells per day (Monday first), or one row for every day
     *   together; x the exposure, c the conversions, v the revenue, and
     *   optionally arrived, the share (0 to 1) of the cell's eventual sales
     *   already recorded (1 when left out): a cell whose late sales are still
     *   to come counts as that share of its exposure, so its rate is what it
     *   will be once they arrive
     * @param ?float $target in the metric's own unit (cpa money per
     *   conversion, conv_rate percent, roas a multiple, epc money per click);
     *   null for the account's own average
     * @param float $cap the largest bid increase, 0.5 for +50%
     * @return array<string, mixed> `fitted` false with a `reason` when the
     *   cells cannot be judged; otherwise the fit (see fitted())
     */
    public static function fit(array $rows, HourByDayMetric $metric, ?float $target, float $cap = self::DEFAULT_CAP): array
    {
        $count = count($rows);
        if ($count !== 1 && $count !== 7) {
            throw new \InvalidArgumentException("Expected 1 or 7 rows of cells, got $count");
        }
        $S = 0.0;
        $C = 0.0;
        $V = 0.0;
        $unjudgedSales = 0.0;
        foreach ($rows as $d => $row) {
            if (count($row) !== 24) {
                throw new \InvalidArgumentException("Row $d has " . count($row) . ' cells, not 24');
            }
            foreach ($row as $h => $cell) {
                $arrived = $cell['arrived'] ?? 1.0;
                if (!is_finite($arrived) || $arrived < 0 || $arrived > 1) {
                    throw new \InvalidArgumentException(
                        "Cell (day $d, hour $h) has an arrived share of $arrived, not 0 to 1"
                    );
                }
                if ($cell['x'] < 0 || $cell['c'] < 0) {
                    return self::notFitted("A cell (day $d, hour $h) has a negative "
                        . ($cell['x'] < 0 ? $metric->exposureName() : 'conversion count')
                        . ', which the model cannot read');
                }
                if (!($cell['x'] > 0)) {
                    // Not judged: its sales stay out of every effect.
                    $unjudgedSales += $cell['c'];
                    $rows[$d][$h] = ['x' => 0.0, 'c' => 0.0, 'v' => 0.0, 'e' => 0.0, 'idle' => true];
                    continue;
                }
                $rows[$d][$h]['idle'] = false;
                $rows[$d][$h]['e'] = $cell['x'] * $arrived;
                $S += $cell['x'] * $arrived;
                $C += $cell['c'];
                $V += $cell['v'];
            }
        }
        if (!($S > 0)) {
            return self::notFitted($metric->onCost()
                ? 'No cost is recorded in this window, so there is no cost per conversion to judge; metric conv_rate judges the hours on clicks'
                : 'No ' . str_replace('_', ' ', $metric->exposureName()) . ' in this window');
        }
        if (!($C > 0)) {
            return self::notFitted($unjudgedSales > 0
                ? 'Every conversion in this window is in an hour with no ' . str_replace('_', ' ', $metric->exposureName()) . ', and those hours are not judged; pick a longer window'
                : 'There are no conversions in this window, so every hour looks the same; pick a longer window');
        }
        if ($metric->onValue() && !($V > 0)) {
            return self::notFitted('No revenue is recorded in this window, so there is nothing to judge ' . $metric->value . ' on; metric '
                . ($metric->onCost() ? 'cpa' : 'conv_rate') . ' judges the hours on conversions');
        }

        return self::fitted($rows, $metric, $target, $cap, $S, $C, $V);
    }

    /** @return array{fitted: false, reason: string} */
    private static function notFitted(string $reason): array
    {
        return ['fitted' => false, 'reason' => $reason];
    }

    /**
     * @param list<list<array{x: float, c: float, v: float, idle: bool, e: float}>> $rows
     * @return array<string, mixed>
     */
    private static function fitted(array $rows, HourByDayMetric $metric, ?float $target, float $cap, float $S, float $C, float $V): array
    {
        $n = count($rows);
        // $S is exposure weighted by the share of its sales already in, so
        // R and every rate below are what the hours will have once their
        // late sales arrive.
        $AOV = $V / $C;
        $average = match ($metric) {
            HourByDayMetric::Cpa => $S / $C,
            HourByDayMetric::ConvRate => $C / $S * 100,
            HourByDayMetric::Roas, HourByDayMetric::Epc => $V / $S,
        };
        $targetSet = $target !== null;
        $target ??= $average;

        // What the model counts: sales, or for a revenue metric revenue in
        // units of the account's order value times its dispersion (the
        // ratio of a sale's mean square value to its squared mean), so the
        // units vary about as a Poisson count would. An hour's few large
        // orders then weigh as what they are, a little more revenue, and
        // hours' order values are shrunk with their rates.
        $unit = $metric->onValue() ? $AOV * (1 + self::orderValueSpread($rows, $AOV) / ($AOV * $AOV)) : 1.0;
        foreach ($rows as $d => $row) {
            foreach ($row as $h => $cell) {
                $rows[$d][$h]['k'] = $metric->onValue() ? $cell['v'] / $unit : $cell['c'];
            }
        }
        $K = $metric->onValue() ? $V / $unit : $C;
        $R = $K / $S;

        // Hour and day effects, each a mixture over how uneven the hours (or
        // days) are, weighed by how well each spread explains the counts.
        $H = array_fill(0, 24, 1.0);
        $D = array_fill(0, $n, 1.0);
        $hourC = $hourE = $dayC = $dayE = [];
        $hourW = $dayW = [];
        for ($pass = 0; $pass < 3; $pass++) {
            $items = [];
            for ($h = 0; $h < 24; $h++) {
                $hourC[$h] = 0.0;
                $hourE[$h] = 0.0;
                for ($d = 0; $d < $n; $d++) {
                    $hourC[$h] += $rows[$d][$h]['k'];
                    $hourE[$h] += $rows[$d][$h]['e'] * $R * $D[$d];
                }
                $items[] = ['C' => $hourC[$h], 'E' => $hourE[$h]];
            }
            $hourW = GammaRate::strengthWeights($items);
            for ($h = 0; $h < 24; $h++) {
                [$mean, $var] = GammaRate::logEffect($hourC[$h], $hourE[$h], $hourW);
                $H[$h] = exp($mean + $var / 2);
            }
            if ($n > 1) {
                $items = [];
                for ($d = 0; $d < $n; $d++) {
                    $dayC[$d] = 0.0;
                    $dayE[$d] = 0.0;
                    for ($h = 0; $h < 24; $h++) {
                        $dayC[$d] += $rows[$d][$h]['k'];
                        $dayE[$d] += $rows[$d][$h]['e'] * $R * $H[$h];
                    }
                    $items[] = ['C' => $dayC[$d], 'E' => $dayE[$d]];
                }
                $dayW = GammaRate::strengthWeights($items);
                for ($d = 0; $d < $n; $d++) {
                    [$mean, $var] = GammaRate::logEffect($dayC[$d], $dayE[$d], $dayW);
                    $D[$d] = exp($mean + $var / 2);
                }
            }
        }

        // Each cell's prior: its hour's and its day's effects without the
        // cell's own sales (so a cell is not judged by itself twice), with
        // the uncertainty of both carried as a log-variance.
        $prior = [];
        $logVar = [];
        $expo = 0.0;
        for ($d = 0; $d < $n; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $cell = $rows[$d][$h];
                $e = $cell['e'] * $R;
                [$mh, $vh] = GammaRate::logEffect($hourC[$h] - $cell['k'], $hourE[$h] - $e * $D[$d], $hourW);
                [$md, $vd] = $n > 1
                    ? GammaRate::logEffect($dayC[$d] - $cell['k'], $dayE[$d] - $e * $H[$h], $dayW)
                    : [0.0, 0.0];
                $prior[$d][$h] = $R * exp($mh + $md + ($vh + $vd) / 2);
                $logVar[$d][$h] = $vh + $vd;
                $expo += $cell['e'] * $prior[$d][$h];
            }
        }
        $k = $expo > 0 ? $K / $expo : 1.0;

        // How uneven cells are beyond their hour and day, as a mixture
        // again. A cell's own spread counts for more where it is a large
        // part of its hour or day, as the leave-one-out effects then miss
        // what the rest of the row cannot show.
        $hourSq = array_fill(0, 24, 0.0);
        $hourSum = array_fill(0, 24, 0.0);
        $daySq = array_fill(0, $n, 0.0);
        $daySum = array_fill(0, $n, 0.0);
        for ($d = 0; $d < $n; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $prior[$d][$h] *= $k;
                $e = $rows[$d][$h]['e'] * $prior[$d][$h];
                $hourSq[$h] += $e * $e;
                $hourSum[$h] += $e;
                $daySq[$d] += $e * $e;
                $daySum[$d] += $e;
            }
        }
        $share = [];
        $items = [];
        for ($d = 0; $d < $n; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $e = $rows[$d][$h]['e'] * $prior[$d][$h];
                $share[$d][$h] = $n > 1
                    ? ($hourSq[$h] - $e * $e) / max(1e-12, ($hourSum[$h] - $e) ** 2)
                        + ($daySq[$d] - $e * $e) / max(1e-12, ($daySum[$d] - $e) ** 2)
                    : 0.0;
                $items[] = ['C' => $rows[$d][$h]['k'], 'E' => $e, 'V' => $logVar[$d][$h], 'S' => $share[$d][$h]];
            }
        }
        // With one row a cell is its hour: the hour mixture is its prior,
        // and there is no layer below it.
        $cellW = $n > 1 ? GammaRate::strengthWeights($items) : null;
        $strengths = GammaRate::strengths();

        // Use the largest whole five-point step within the requested cap.
        // Weighted block averages and their rounded steps stay within it.
        $capStep = floor($cap * 20) / 20;
        $grid = [];
        for ($d = 0; $d < $n; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $c = $rows[$d][$h];
                $mu = $prior[$d][$h];
                // One gamma with the mixture's mean precision: a single
                // posterior, as wide as the mixture's on average.
                $inverse = $logVar[$d][$h];
                if ($cellW !== null) {
                    foreach ($strengths as $j => $s) {
                        $inverse += $cellW[$j] * (1 + $share[$d][$h]) / $s;
                    }
                }
                $w0 = 1 / max(1e-9, $inverse);
                $a = $c['k'] + $w0;
                $b = $c['e'] + $w0 / $mu;
                $rate = $a / $b;
                $lost = null;
                $lo = GammaRate::quantile(0.1, $a, $b);
                $hi = GammaRate::quantile(0.9, $a, $b);
                $pWin = 1 - GammaRate::lowerP($a, $b * $R);
                $pDown = GammaRate::lowerP($a, $b * $R * (1 - self::MARGIN));
                $pUp = 1 - GammaRate::lowerP($a, $b * $R * (1 + self::MARGIN));
                $rel = $rate / $R;
                if ($metric->onValue()) {
                    $pLose = GammaRate::lowerP($a, $b * $target / $unit);
                    [$est, $estLo, $estHi] = [$rate * $unit, $lo * $unit, $hi * $unit];
                    $raw = $c['x'] > 0 ? $c['v'] / $c['x'] : null;
                    if ($metric->onCost()) {
                        $lost = $c['x'] - $c['x'] * $est / $target;
                    }
                    $deep = $est <= $target / 2;
                } elseif ($metric === HourByDayMetric::Cpa) {
                    $pLose = GammaRate::lowerP($a, $b / $target);
                    [$est, $estLo, $estHi] = [1 / $rate, 1 / $hi, 1 / $lo];
                    $raw = $c['c'] > 0 ? $c['x'] / $c['c'] : null;
                    $lost = $c['x'] - $c['x'] * $rate * $target;
                    $deep = $est >= 2 * $target;
                } else {
                    $pLose = GammaRate::lowerP($a, $b * $target / 100);
                    [$est, $estLo, $estHi] = [$rate * 100, $lo * 100, $hi * 100];
                    $raw = $c['x'] > 0 ? $c['c'] / $c['x'] * 100 : null;
                    $deep = $est <= $target / 2;
                }
                // A bid moves only where the hour is 9 in 10 likely to be at
                // least 10% off the average in that direction; otherwise
                // the difference may be chance and the bid stays.
                $adj = self::round5(max(-0.9, min($capStep, $rel - 1)));
                if (abs($adj) < 0.1 || ($adj < 0 && $pDown < self::SURE) || ($adj > 0 && $pUp < self::SURE)) {
                    $adj = 0.0;
                }
                $off = $pLose >= self::SURE && $deep;
                $idle = $c['idle'];
                $grid[$d][$h] = [
                    'd' => $d, 'h' => $h, 'x' => $c['x'], 'c' => $c['c'], 'v' => $c['v'],
                    'arrived' => $c['x'] > 0 ? $c['e'] / $c['x'] : 1.0,
                    'rate' => $rate, 'est' => $est, 'est_lo' => $estLo, 'est_hi' => $estHi, 'raw' => $raw,
                    'rel' => $rel, 'p_lose' => $pLose, 'p_win' => $pWin, 'p_down' => $pDown, 'p_up' => $pUp,
                    'lost' => $idle ? null : $lost,
                    'idle' => $idle, 'off' => !$idle && $off, 'adj' => $idle || $off ? null : $adj,
                ];
            }
        }

        $schedule = [];
        foreach ($grid as $d => $row) {
            $schedule[$d] = self::blocks($row, self::MAX_BLOCKS);
            // Each hour takes the setting of the block it ended up in, so
            // the hours and the schedule agree.
            foreach ($schedule[$d] as $block) {
                for ($h = $block['from']; $h < $block['to']; $h++) {
                    $grid[$d][$h]['off'] = $block['off'];
                    $grid[$d][$h]['adj'] = $block['off'] || $block['idle'] ? null : $block['adj'];
                }
            }
        }

        $flat = array_merge(...$grid);
        $losing = array_values(array_filter($flat, static fn (array $c): bool => $c['p_lose'] >= 0.8 && $c['x'] > 0));
        $winning = array_values(array_filter($flat, static fn (array $c): bool => $c['p_lose'] <= 0.2 && $c['x'] > 0));
        $offHours = 0;
        $idleHours = 0;
        foreach ($schedule as $blocks) {
            foreach ($blocks as $block) {
                if ($block['off']) {
                    $offHours += $block['to'] - $block['from'];
                } elseif ($block['idle']) {
                    $idleHours += $block['to'] - $block['from'];
                }
            }
        }

        return [
            'fitted' => true,
            'metric' => $metric,
            'target' => $target,
            'target_set' => $targetSet,
            'average' => $average,
            'cap' => $cap,
            'rows' => $n,
            'grid' => $grid,
            'schedule' => $schedule,
            'losing_cells' => count($losing),
            'losing_exposure' => array_sum(array_column($losing, 'x')),
            'losing_lost' => $metric->onCost()
                ? array_sum(array_map(static fn (array $c): float => max(0.0, (float) $c['lost']), $losing))
                : null,
            'winning_cells' => count($winning),
            'thin_cells' => count(array_filter($flat, static fn (array $c): bool => !$c['idle'] && $c['c'] < 3)),
            'hours_off' => $offHours,
            'hours_not_judged' => $idleHours,
            'exposure_off' => array_sum(array_map(static fn (array $c): float => $c['off'] ? $c['x'] : 0.0, $flat)),
            'prior_strength' => [
                'cells' => $cellW === null ? null : self::typicalStrength($cellW),
                'hours' => self::typicalStrength($hourW),
                'days' => $n > 1 ? self::typicalStrength($dayW) : null,
            ],
        ];
    }

    /**
     * Runs of hours with the same setting, merged (the cheapest neighbours
     * first, by the gap in setting times the smaller spend) until a day has
     * at most $max running blocks. A run of hours not judged (`idle`) is
     * neither running nor off and is never merged into a neighbour, unless
     * the day cannot be brought down to $max otherwise: then the shortest
     * such gap between two blocks is run with them.
     *
     * @param list<array<string, mixed>> $row a day's 24 cells
     * @return list<array{from: int, to: int, off: bool, idle: bool, adj: ?float, x: float}>
     */
    public static function blocks(array $row, int $max): array
    {
        $runs = [];
        foreach ($row as $c) {
            $idle = (bool) ($c['idle'] ?? false);
            $key = $idle ? 'idle' : ($c['off'] ? 'off' : $c['adj']);
            $last = $runs === [] ? null : count($runs) - 1;
            if ($last !== null && $runs[$last]['key'] === $key) {
                $runs[$last]['to'] = $c['h'] + 1;
                $runs[$last]['x'] += $c['x'];
                $runs[$last]['w'][] = $c;
            } else {
                $runs[] = ['key' => $key, 'from' => $c['h'], 'to' => $c['h'] + 1, 'x' => $c['x'], 'off' => !$idle && $c['off'], 'idle' => $idle, 'adj' => $idle ? null : $c['adj'], 'w' => [$c]];
            }
        }
        $running = static fn (array $runs): int => count(array_filter($runs, static fn (array $r): bool => !$r['off'] && !$r['idle']));
        $val = static fn (array $r): float => $r['off'] ? -1.0 : (float) $r['adj'];
        $guard = 0;
        while ($running($runs) > $max && count($runs) > 1 && $guard++ < 200) {
            $best = -1;
            $span = 2;
            $bestCost = INF;
            for ($i = 0; $i < count($runs) - 1; $i++) {
                $a = $runs[$i];
                $b = $runs[$i + 1];
                if ($a['idle'] || $b['idle']) {
                    continue;
                }
                $cost = abs($val($a) - $val($b)) * min($a['x'] + 1e-9, $b['x'] + 1e-9);
                if ($cost < $bestCost) {
                    $bestCost = $cost;
                    $best = $i;
                }
            }
            if ($best < 0) {
                // Only hours not judged separate the blocks left: run the
                // shortest such gap with the blocks either side of it.
                $span = 3;
                // Two running blocks first, as only that join removes one;
                // then a running block and an off one, which opens the way.
                $shortest = PHP_INT_MAX;
                for ($i = 0; $i < count($runs) - 2; $i++) {
                    [$l, $gap, $r] = [$runs[$i], $runs[$i + 1], $runs[$i + 2]];
                    if (!$gap['idle'] || $l['idle'] || $r['idle'] || ($l['off'] && $r['off'])) {
                        continue;
                    }
                    $rank = ($l['off'] || $r['off'] ? 100 : 0) + $gap['to'] - $gap['from'];
                    if ($rank < $shortest) {
                        $shortest = $rank;
                        $best = $i;
                    }
                }
                if ($best < 0) {
                    break;
                }
            }
            $merged = array_slice($runs, $best, $span);
            $a = $merged[0];
            $b = $merged[$span - 1];
            $w = array_merge(...array_column($merged, 'w'));
            $off = $a['off'] && $b['off'];
            $adj = null;
            if (!$off) {
                $num = 0.0;
                $den = 0.0;
                foreach ($w as $c) {
                    if ($c['idle'] ?? false) {
                        continue;
                    }
                    $num += ($c['off'] ? -0.9 : $c['adj']) * ($c['x'] + 1e-6);
                    $den += $c['x'] + 1e-6;
                }
                $adj = self::jsRound($num / $den * 20) / 20;
                if (abs($adj) < 0.1) {
                    $adj = 0.0;
                }
            }
            array_splice($runs, $best, $span, [['key' => $off ? 'off' : $adj, 'from' => $a['from'], 'to' => $b['to'], 'x' => array_sum(array_column($merged, 'x')), 'off' => $off, 'idle' => false, 'adj' => $adj, 'w' => $w]]);
            $joined = [];
            foreach ($runs as $r) {
                $l = count($joined) - 1;
                if ($l >= 0 && $joined[$l]['key'] === $r['key']) {
                    $joined[$l]['to'] = $r['to'];
                    $joined[$l]['x'] += $r['x'];
                    $joined[$l]['w'] = array_merge($joined[$l]['w'], $r['w']);
                } else {
                    $joined[] = $r;
                }
            }
            $runs = $joined;
        }

        return array_map(
            static fn (array $r): array => ['from' => $r['from'], 'to' => $r['to'], 'off' => $r['off'], 'idle' => $r['idle'], 'adj' => $r['adj'], 'x' => $r['x']],
            $runs
        );
    }

    /**
     * How much a sale's value varies: the mean over sales of the squared
     * gap between each cell's revenue and its sales at the account's order
     * value. Where hours' order values differ this counts that too, which
     * only widens the ranges.
     *
     * @param list<list<array{c: float, v: float}>> $rows
     */
    private static function orderValueSpread(array $rows, float $aov): float
    {
        $sum = 0.0;
        $sales = 0.0;
        foreach ($rows as $row) {
            foreach ($row as $cell) {
                $sum += ($cell['v'] - $cell['c'] * $aov) ** 2;
                $sales += $cell['c'];
            }
        }

        return $sales > 0 ? $sum / $sales : 0.0;
    }

    /**
     * The strength a mixture behaves like on average, 1 / E[1/a]: how many
     * conversions' worth of weight the pattern carries against a cell's own.
     *
     * @param list<float> $weights
     */
    private static function typicalStrength(array $weights): float
    {
        $inverse = 0.0;
        foreach (GammaRate::strengths() as $j => $a) {
            $inverse += $weights[$j] / $a;
        }

        return 1 / $inverse;
    }

    /** JavaScript's Math.round(): halves go up, -2.5 to -2. */
    public static function jsRound(float $x): float
    {
        return floor($x + 0.5);
    }

    private static function round5(float $x): float
    {
        return self::jsRound($x * 20) / 20;
    }
}
