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
    private const float AOV_WEIGHT = 5.0;

    /**
     * @param list<list<array{x: float, c: float, v: float}>> $rows one row
     *   of 24 cells per day (Monday first), or one row for every day
     *   together; x the exposure, c the conversions, v the revenue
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
                if ($cell['x'] < 0 || $cell['c'] < 0) {
                    return self::notFitted("A cell (day $d, hour $h) has a negative "
                        . ($cell['x'] < 0 ? $metric->exposureName() : 'conversion count')
                        . ', which the model cannot read');
                }
                if (!($cell['x'] > 0)) {
                    // Not judged: its sales stay out of every effect.
                    $unjudgedSales += $cell['c'];
                    $rows[$d][$h] = ['x' => 0.0, 'c' => 0.0, 'v' => 0.0, 'idle' => true];
                    continue;
                }
                $rows[$d][$h]['idle'] = false;
                $S += $cell['x'];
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
     * @param list<list<array{x: float, c: float, v: float, idle: bool}>> $rows
     * @return array<string, mixed>
     */
    private static function fitted(array $rows, HourByDayMetric $metric, ?float $target, float $cap, float $S, float $C, float $V): array
    {
        $n = count($rows);
        $R = $C / $S;
        $AOV = $V / $C;
        $average = match ($metric) {
            HourByDayMetric::Cpa => $S / $C,
            HourByDayMetric::ConvRate => $C / $S * 100,
            HourByDayMetric::Roas, HourByDayMetric::Epc => $V / $S,
        };
        $targetSet = $target !== null;
        $target ??= $average;

        $hourT = [];
        for ($h = 0; $h < 24; $h++) {
            $hs = 0.0;
            $hc = 0.0;
            for ($d = 0; $d < $n; $d++) {
                $hs += $rows[$d][$h]['x'];
                $hc += $rows[$d][$h]['c'];
            }
            $hourT[$h] = ['C' => $hc, 'E' => $hs * $R];
        }
        $dayT = [];
        for ($d = 0; $d < $n; $d++) {
            $ds = 0.0;
            $dc = 0.0;
            for ($h = 0; $h < 24; $h++) {
                $ds += $rows[$d][$h]['x'];
                $dc += $rows[$d][$h]['c'];
            }
            $dayT[$d] = ['C' => $dc, 'E' => $ds * $R];
        }
        $aH = GammaRate::priorStrength($hourT, 2, 200);
        $aD = $n > 1 ? GammaRate::priorStrength($dayT, 2, 200) : 200.0;
        $hEff = array_map(static fn (array $x): float => ($x['C'] + $aH) / ($x['E'] + $aH), $hourT);
        $dEff = $n > 1 ? array_map(static fn (array $x): float => ($x['C'] + $aD) / ($x['E'] + $aD), $dayT) : [1.0];

        $m = [];
        $expo = 0.0;
        for ($d = 0; $d < $n; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $m[$d][$h] = $R * $hEff[$h] * $dEff[$d];
                $expo += $rows[$d][$h]['x'] * $m[$d][$h];
            }
        }
        $k = $expo > 0 ? $C / $expo : 1.0;
        $items = [];
        for ($d = 0; $d < $n; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $m[$d][$h] *= $k;
                $items[] = ['C' => $rows[$d][$h]['c'], 'E' => $rows[$d][$h]['x'] * $m[$d][$h]];
            }
        }
        $aC = GammaRate::priorStrength($items, 2, 200);

        // Use the largest whole five-point step within the requested cap.
        // Weighted block averages and their rounded steps stay within it.
        $capStep = floor($cap * 20) / 20;
        $grid = [];
        for ($d = 0; $d < $n; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $c = $rows[$d][$h];
                $prior = $m[$d][$h];
                $w0 = 1 / (1 / $aC + 1 / ($hourT[$h]['C'] + $aH) + ($n > 1 ? 1 / ($dayT[$d]['C'] + $aD) : 0));
                $a = $c['c'] + $w0;
                $b = $c['x'] + $w0 / $prior;
                $rate = $a / $b;
                $aov = $metric->onValue() ? ($c['v'] + self::AOV_WEIGHT * $AOV) / ($c['c'] + self::AOV_WEIGHT) : $AOV;
                $lo = GammaRate::quantile(0.1, $a, $b);
                $hi = GammaRate::quantile(0.9, $a, $b);
                $lost = null;
                switch ($metric) {
                    case HourByDayMetric::Cpa:
                        $pLose = GammaRate::lowerP($a, $b / $target);
                        [$est, $estLo, $estHi] = [1 / $rate, 1 / $hi, 1 / $lo];
                        $raw = $c['c'] > 0 ? $c['x'] / $c['c'] : null;
                        $rel = $rate / $R;
                        $lost = $c['x'] - $c['x'] * $rate * $target;
                        $pWin = 1 - GammaRate::lowerP($a, $b * $R);
                        $deep = $est >= 2 * $target;
                        break;
                    case HourByDayMetric::ConvRate:
                        $pLose = GammaRate::lowerP($a, $b * $target / 100);
                        [$est, $estLo, $estHi] = [$rate * 100, $lo * 100, $hi * 100];
                        $raw = $c['x'] > 0 ? $c['c'] / $c['x'] * 100 : null;
                        $rel = $rate / $R;
                        $pWin = 1 - GammaRate::lowerP($a, $b * $R);
                        $deep = $est <= $target / 2;
                        break;
                    default:
                        $pLose = $aov > 0 ? GammaRate::lowerP($a, $b * $target / $aov) : 1.0;
                        [$est, $estLo, $estHi] = [$rate * $aov, $lo * $aov, $hi * $aov];
                        $raw = $c['x'] > 0 ? $c['v'] / $c['x'] : null;
                        $rel = ($rate * $aov) / ($R * $AOV);
                        if ($metric->onCost()) {
                            $lost = $c['x'] - $c['x'] * $rate * $aov / $target;
                        }
                        $pWin = $aov > 0 ? 1 - GammaRate::lowerP($a, $b * $R * $AOV / $aov) : 0.0;
                        $deep = $est <= $target / 2;
                }
                $adj = self::round5(max(-0.9, min($capStep, $rel - 1)));
                if (abs($adj) < 0.1) {
                    $adj = 0.0;
                }
                // A bid goes up only where the hour is 8 in 10 likely to beat
                // the average; a thin hour leaning on a good day stays at 0.
                if ($adj > 0 && $pWin < 0.8) {
                    $adj = 0.0;
                }
                $off = $pLose >= 0.9 && $deep;
                $idle = $c['idle'];
                $grid[$d][$h] = [
                    'd' => $d, 'h' => $h, 'x' => $c['x'], 'c' => $c['c'], 'v' => $c['v'],
                    'rate' => $rate, 'est' => $est, 'est_lo' => $estLo, 'est_hi' => $estHi, 'raw' => $raw,
                    'rel' => $rel, 'p_lose' => $pLose, 'p_win' => $pWin, 'lost' => $idle ? null : $lost,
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
            'prior_strength' => ['cells' => $aC, 'hours' => $aH, 'days' => $aD],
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
