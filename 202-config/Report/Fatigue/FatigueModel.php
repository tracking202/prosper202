<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue;

/**
 * Which ads are wearing out, how fast, and when each crosses a target cost
 * per sale: the JavaScript fatigue engine (analyze(), fitDecay(),
 * fitCommon() and the distributions under them), statement for statement,
 * so the two answer alike (FatigueModelParityTest runs the JavaScript
 * engine under node and compares).
 *
 * The JavaScript engine reads one rate: clicks per impression. Here a day's "exposures"
 * and "events" are whatever the report measures (FatigueReport): an ad
 * platform's impressions and clicks, or Prosper202's clicks and sales. The
 * engine's names stay on the inputs (impr, clicks, spend, conv) so the two
 * read side by side.
 *
 * Every division that JavaScript answers with Infinity or NaN is fdiv()
 * here: PHP's `/` throws on zero, and the JavaScript engine never refuses.
 *
 * One input the JavaScript engine does not have: an ad marked has_conv
 * false is one whose sales cannot be counted (none of its events is tied
 * to it). It gets no sale rate, cost per sale or crossing, and its events,
 * spend and zero sales stay out of the account's sale rate and cost per
 * sale, so they neither judge it nor move the target. Unmarked ads answer
 * as the JavaScript engine does.
 *
 * And a second: `settled`, the last day whose events are all in. Sales
 * reach a click's own day as they arrive, so the newest days are short of
 * sales still to come, and fitted with the rest they slope every ad down.
 * With `settled`, each ad's trend, 7-day figures and sale rate are read up
 * to that day; the crossing is still counted from the ad's last day.
 * Without it, ads answer as the JavaScript engine does.
 */
final class FatigueModel
{
    /** Days of each ad's own most recent data the trend is fitted on. */
    public const int WINDOW = 28;

    /** In the trend, a day weighs half as much as the day this many days newer. */
    public const int HALF_LIFE = 7;

    /** Days to get a new ad live when the caller names none. */
    public const int DEFAULT_LEAD = 5;

    /** The longest lead time read; a longer one is refused by the caller. */
    public const int MAX_LEAD = 60;

    /** Beyond this many days a crossing is "not in sight" (INF). */
    public const int HORIZON = 90;

    /** The status order the queue sorts by. */
    public const array RANK = ['worn' => 0, 'wearing' => 1, 'holding' => 2, 'rising' => 3, 'thin' => 4, 'off' => 5];

    private function __construct()
    {
    }

    /**
     * @param array{ads: list<array{name: string, has_conv?: bool, days: list<array{d: int, impr: float|int,
     *     clicks: float|int, spend?: float|int, conv?: float|int}>}>,
     *     has_spend: bool, has_conv: bool, first: int, last: int} $data
     *     days are whole day numbers (days since 1970-01-01 of the account's calendar), each ad's in order
     * @param array{target?: ?float, lead?: ?int, events?: string, settled?: ?int} $opts events: the word a thin
     *     ad's reason counts its events in (the JavaScript engine's "clicks"; "sales" when the events are sales);
     *     settled: the last day whose events are all in (a day number, as the days)
     * @return array<string, mixed> the JavaScript engine's answer, in its own names
     */
    public static function analyze(array $data, array $opts = []): array
    {
        $leadIn = $opts['lead'] ?? null;
        $lead = $leadIn !== null && is_finite((float) $leadIn) && $leadIn >= 0
            ? (int) min(self::MAX_LEAD, round((float) $leadIn))
            : self::DEFAULT_LEAD;
        $settled = $opts['settled'] ?? null;
        $tot = ['impr' => 0.0, 'clicks' => 0.0, 'spend' => 0.0, 'conv' => 0.0];
        // The same sums over the ads whose sales are counted: all of them unless marked.
        $sold = ['clicks' => 0.0, 'spend' => 0.0, 'conv' => 0.0];
        foreach ($data['ads'] as $ad) {
            $counted = $ad['has_conv'] ?? true;
            foreach ($ad['days'] as $r) {
                $tot['impr'] += $r['impr'];
                $tot['clicks'] += $r['clicks'];
                $tot['spend'] += $r['spend'] ?? 0;
                $tot['conv'] += $r['conv'] ?? 0;
                if ($counted && ($settled === null || $r['d'] <= $settled)) {
                    $sold['clicks'] += $r['clicks'];
                    $sold['spend'] += $r['spend'] ?? 0;
                    $sold['conv'] += $r['conv'] ?? 0;
                }
            }
        }
        $hasConv = $data['has_conv'];
        $hasSpend = $data['has_spend'];
        $pooledCvr = $hasConv && $sold['clicks'] > 0 ? $sold['conv'] / $sold['clicks'] : null;
        // No cost at all is no cost per sale, not one of 0.
        $avgCpa = $hasConv && $hasSpend && $sold['conv'] > 0 && $sold['spend'] > 0
            ? $sold['spend'] / $sold['conv']
            : null;
        $targetIn = $opts['target'] ?? null;
        $userTarget = $targetIn !== null && is_finite((float) $targetIn) && $targetIn > 0;
        // Without a target of their own: 20% above the average cost per
        // sale, so an ad that is merely average is not "over target".
        $target = $hasConv && $hasSpend
            ? ($userTarget ? (float) $targetIn : ($avgCpa !== null ? $avgCpa * 1.2 : null))
            : null;

        $read = static function (float $drift) use (
            $data,
            $hasSpend,
            $hasConv,
            $pooledCvr,
            $target,
            $opts,
            $settled
        ): array {
            $ads = [];
            foreach ($data['ads'] as $ad) {
                $counted = $hasConv && ($ad['has_conv'] ?? true);
                $ads[] = self::readAd(
                    $ad,
                    $data,
                    $hasSpend,
                    $counted,
                    $counted ? $pooledCvr : null,
                    $target,
                    $opts['events'] ?? 'clicks',
                    $settled,
                    $drift
                );
            }

            return $ads;
        };
        // Read once to measure how far the account's day-to-day swings carry
        // over into the next day, then again with the trends' errors widened by it.
        $drift = self::drift($read(0.0));
        $ads = $read($drift);

        // The whole account's trend, so a seasonal or audience-wide slide
        // is not blamed on each ad.
        $mature = array_keys(array_filter($ads, static fn (array $a): bool => isset($a['fit'])));
        $common = self::fitCommon(array_map(static fn (int $i): array => $ads[$i]['win'], $mature));
        if ($common !== null) {
            $common['week'] = exp(7 * $common['b']) - 1;
            $common['pDown'] = self::tCdf(fdiv(-$common['b'], $common['se']), $common['df']);
        }
        self::againstAccount($ads, $mature, $drift);
        $tired = array_values(array_filter(
            $mature,
            static fn (int $i): bool => in_array($ads[$i]['status'], ['worn', 'wearing'], true)
        ));
        $allFalling = count($mature) >= 3 && count($tired) / count($mature) >= 0.6 && $common !== null
            && $common['pDown'] >= 0.9 && $common['week'] <= -0.05;
        // Falling with the account: the rest of the account fell at least 5%
        // a week beside it, most of the other judged ads (60%) fell too, and
        // it is not surely (90%) falling faster than they are.
        foreach ($tired as $i) {
            $a = $ads[$i];
            $falling = count(array_filter($mature, static fn (int $j): bool => $j !== $i && $ads[$j]['fit']['b'] < 0));
            $ads[$i]['withAccount'] = isset($a['pFaster']) && $a['acctWeek'] <= -0.05
                && $falling / (count($mature) - 1) >= 0.6
                && $a['pFaster'] < 0.9;
        }

        // The refresh queue: when the replacement should be live (the
        // crossing less the lead time), most urgent first.
        $today = $data['last'];
        foreach ($ads as $i => $a) {
            $ads[$i]['startBy'] = null;
            if (($a['status'] !== 'worn' && $a['status'] !== 'wearing') || ($a['withAccount'] ?? false)) {
                continue;
            }
            if ($a['status'] === 'worn' || $a['crossIn'] === 0) {
                $by = $today + 1;
            } elseif ($a['crossDate'] !== null) {
                $by = max($today + 1, $a['crossDate'] - $lead);
            } else {
                // No target to cross: the new one ready before the rate
                // falls another 20%.
                $dt = $a['fit']['b'] < 0 ? log(0.8) / $a['fit']['b'] : 60;
                $by = max($today + 1, (int) self::jsRound($a['last'] + min(60, $dt) - $lead));
            }
            $ads[$i]['startBy'] = $by;
        }
        usort($ads, static function (array $x, array $y): int {
            return (self::RANK[$x['status']] <=> self::RANK[$y['status']])
                ?: ((($x['withAccount'] ?? false) ? 1 : 0) <=> (($y['withAccount'] ?? false) ? 1 : 0))
                ?: (($x['startBy'] ?: 1e9) <=> ($y['startBy'] ?: 1e9))
                ?: (($y['spend7'] ?: $y['impr7']) <=> ($x['spend7'] ?: $x['impr7']));
        });

        $tiredAds = array_values(array_filter(
            $ads,
            static fn (array $a): bool => isset($a['fit']) && in_array($a['status'], ['worn', 'wearing'], true)
        ));
        $wearCost7 = null;
        if ($hasSpend) {
            $wearCost7 = 0.0;
            foreach ($tiredAds as $a) {
                if ($a['launchCtr'] && $a['ctr7'] && $a['ctr7'] < $a['launchCtr']) {
                    $wearCost7 += ($a['spend7'] ?: 0) * (1 - $a['ctr7'] / $a['launchCtr']);
                }
            }
        }

        return [
            'ads' => $ads,
            'target' => $target,
            'targetAuto' => !$userTarget && $target !== null,
            'avgCpa' => $avgCpa,
            'pooledCvr' => $pooledCvr,
            'tot' => $tot,
            'lead' => $lead,
            'common' => $common,
            'allFalling' => $allFalling,
            'drift' => $drift,
            'today' => $today,
            'mature' => count($mature),
            'tired' => count($tiredAds),
            'worn' => count(array_filter($tiredAds, static fn (array $a): bool => $a['status'] === 'worn')),
            'spendTired7' => array_sum(
                array_map(static fn (array $a): float => (float) ($a['spend7'] ?: 0), $tiredAds)
            ),
            'spend7' => array_sum(array_map(static fn (array $a): float => (float) ($a['spend7'] ?: 0), $ads)),
            // Last week's extra spend for the same clicks, because tired ads'
            // rate is below where it started (assumes the same cost per exposure).
            'wearCost7' => $wearCost7,
        ];
    }

    /**
     * One ad as the JavaScript engine's analyze() reads it, before the account's trend.
     *
     * @param array{name: string, has_conv?: bool, days: list<array<string, int|float>>} $ad
     * @param bool $hasConv whether this ad's sales are counted
     * @param ?int $settled the last day whose events are all in, or null for every day
     * @param float $drift the account's day-to-day carry-over (drift())
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function readAd(
        array $ad,
        array $data,
        bool $hasSpend,
        bool $hasConv,
        ?float $pooledCvr,
        ?float $target,
        string $events,
        ?int $settled,
        float $drift
    ): array {
        $act = [];
        foreach ($ad['days'] as $r) {
            if ($r['impr'] > 0) {
                $act[] = [
                    'd' => $r['d'], 'impr' => $r['impr'], 'clicks' => $r['clicks'],
                    'spend' => $r['spend'] ?? 0, 'conv' => $r['conv'] ?? 0,
                ];
            }
        }
        $t0 = $act !== [] ? $act[0]['d'] : 0;
        foreach ($act as $k => $r) {
            $act[$k]['t'] = $r['d'] - $t0;
            $act[$k]['x'] = $r['d'] - $data['first'];
        }
        $last = $act !== [] ? $act[count($act) - 1]['d'] : null;
        // The days read for the trend: every day, or those whose events are all in.
        $read = $settled === null
            ? $act
            : array_values(array_filter($act, static fn (array $r): bool => $r['d'] <= $settled));
        $readLast = $read !== [] ? $read[count($read) - 1]['d'] : $last;
        $win = array_values(array_filter($read, static fn (array $r): bool => $r['d'] > $readLast - self::WINDOW));
        $r7 = array_values(array_filter($read, static fn (array $r): bool => $r['d'] > $readLast - 7));
        $o = [
            'name' => $ad['name'], 'days' => $act, 'win' => $win, 'first' => $act !== [] ? $t0 : null, 'last' => $last,
            'launched' => $act !== [] && $t0 > $data['first'],
            'ageDays' => $act !== [] ? $last - $t0 + 1 : 0, 'activeDays' => count($act),
            'stopped' => $last !== null && $last < $data['last'] - 2,
            'impr' => self::sum($act, 'impr'), 'clicks' => self::sum($act, 'clicks'),
            'spend' => self::sum($act, 'spend'), 'conv' => self::sum($act, 'conv'),
            'spend7' => self::sum($r7, 'spend'), 'impr7' => self::sum($r7, 'impr'),
            'clicks7' => self::sum($r7, 'clicks'), 'conv7' => self::sum($r7, 'conv'),
            'status' => 'thin', 'why' => null, 'hasConv' => $hasConv,
            'crossIn' => null, 'crossLo' => null, 'crossHi' => null, 'crossDate' => null,
        ];
        $early = array_slice($act, 0, 3);
        $eI = self::sum($early, 'impr');
        $o['launchCtr'] = $eI > 0 ? self::sum($early, 'clicks') / $eI : null;
        $o['ctr7'] = $o['impr7'] > 0 ? $o['clicks7'] / $o['impr7'] : null;
        $o['cpm7'] = $hasSpend && $o['impr7'] > 0 ? $o['spend7'] / $o['impr7'] * 1000 : null;
        $o['cpa7'] = $hasSpend && $hasConv && $o['conv7'] > 0 ? $o['spend7'] / $o['conv7'] : null;
        if ($act === []) {
            $o['why'] = 'No exposures';

            return $o;
        }
        if ($o['stopped']) {
            $o['status'] = 'off';
            $o['why'] = 'Stopped before the data ends';

            return $o;
        }
        $wClicks = self::sum($win, 'clicks');
        $wImpr = self::sum($win, 'impr');
        if (count($win) < 5 || $wClicks < 30 || $wImpr < 2000) {
            $o['why'] = count($win) < 5
                ? 'Only ' . count($win) . ' day' . (count($win) === 1 ? '' : 's')
                    . ($settled !== null && count($read) < count($act) ? " whose $events are all in" : ' running')
                : 'Only ' . self::jsRound($wClicks) . " $events in the last " . self::WINDOW . ' days';

            return $o;
        }
        $spike = self::spike($win, $wClicks, $wImpr);
        if ($spike !== null) {
            $o['why'] = 'One day holds ' . self::jsRound($spike) . ' of its ' . self::jsRound($wClicks)
                . " $events in the last " . self::WINDOW . ' days: too uneven to read a trend';

            return $o;
        }
        $f = self::fitDecay($win, self::HALF_LIFE, $drift);
        if ($f === null) {
            $o['why'] = 'Nothing to read';

            return $o;
        }
        $o['fit'] = $f;
        $tl = $win[count($win) - 1]['t'];
        $o['ctrNow'] = exp($f['a'] + $f['b'] * ($tl - $f['tc']));
        $o['ctrFrom'] = exp($f['a'] + $f['b'] * ($win[0]['t'] - $f['tc']));
        // A rate fitted as climbing tenfold (over the window, or in a week)
        // started, or began to be tracked, inside it, or rests on a few
        // uneven days: a step extrapolated, not a trend.
        if ($o['ctrNow'] > 10 * $o['ctrFrom'] || exp(7 * $f['b']) > 10) {
            unset($o['fit'], $o['ctrNow'], $o['ctrFrom']);
            $o['why'] = 'Its rate climbs more than tenfold: a new start or a few uneven days, not a trend to read yet';

            return $o;
        }
        $o['week'] = exp(7 * $f['b']) - 1;
        $o['weekLo'] = exp(7 * ($f['b'] - 1.2816 * $f['se'])) - 1;
        $o['weekHi'] = exp(7 * ($f['b'] + 1.2816 * $f['se'])) - 1;
        $o['pDown'] = self::tCdf(fdiv(-$f['b'], $f['se']), $f['df']);
        $o['pUp'] = 1 - $o['pDown'];
        $o['drop'] = $o['launchCtr'] ? 1 - $o['ctrNow'] / $o['launchCtr'] : null;
        // The sale rate per event, pulled toward the account's with five
        // sales' worth of weight.
        $o['cvr'] = $pooledCvr
            ? (self::sum($read, 'conv') + 5) / (self::sum($read, 'clicks') + 5 / $pooledCvr)
            : null;
        $o['cpaNow'] = $o['cpm7'] !== null && $o['cvr'] ? fdiv($o['cpm7'], 1000 * $o['ctrNow'] * $o['cvr']) : null;
        $o['declining'] = $o['pDown'] >= 0.9 && $o['week'] <= -0.05;
        if ($o['cpaNow'] !== null && $target) {
            if ($o['cpaNow'] >= $target) {
                $o['crossIn'] = 0;
            } elseif ($o['declining']) {
                $gap = log(fdiv($target, $o['cpaNow']));
                $at = static fn (float $b): float => $b < 0 ? $gap / -$b : INF;
                // Counted from the ad's last day: a crossing the unsettled days already passed is today's.
                $shift = $last - $readLast;
                $cap = static fn (float $x): int|float => $x - $shift > self::HORIZON
                    ? INF
                    : ($x - $shift <= 0 ? 0 : (int) max(1, ceil($x - $shift)));
                $o['crossIn'] = $cap($at($f['b']));
                $o['crossLo'] = $cap($at($f['b'] - 1.2816 * $f['se']));
                $o['crossHi'] = $cap($at($f['b'] + 1.2816 * $f['se']));
            }
        }
        $o['crossDate'] = $o['crossIn'] !== null && is_int($o['crossIn']) ? $last + $o['crossIn'] : null;
        $worn = ($o['drop'] !== null && $o['drop'] >= 0.3) || $o['crossIn'] === 0;
        if ($o['declining'] && $o['pDown'] >= 0.95 && $worn) {
            $o['status'] = 'worn';
        } elseif ($o['declining']) {
            $o['status'] = 'wearing';
        } elseif ($o['pUp'] >= 0.9 && $o['week'] >= 0.05) {
            $o['status'] = 'rising';
        } else {
            $o['status'] = 'holding';
            if ($o['crossIn'] === 0) {
                $o['overNotTired'] = true;
            }
        }

        return $o;
    }

    /**
     * The events of the window's busiest day when one day holds most of them
     * at five times the rate of the rest: a trend fitted through it reads one
     * day as growth or collapse (a rate of 2e54 a week on a single day's sales).
     *
     * @param list<array<string, int|float>> $win
     */
    private static function spike(array $win, float $events, float $exposures): ?float
    {
        $peak = null;
        foreach ($win as $r) {
            if ($peak === null || $r['clicks'] > $peak['clicks']) {
                $peak = $r;
            }
        }
        if ($peak === null || !($peak['clicks'] > 0.5 * $events)) {
            return null;
        }
        $restEvents = $events - $peak['clicks'];
        $restExposures = $exposures - $peak['impr'];
        if ($restEvents > 0 && $restExposures > 0
            && $peak['clicks'] / $peak['impr'] < 5 * $restEvents / $restExposures) {
            return null;
        }

        return (float) $peak['clicks'];
    }

    /**
     * Quasi-Poisson regression of events on day with log(exposures) as the
     * offset: log E[events] = log(exposures) + a + b (t - tc). The variance
     * is scaled by the Pearson dispersion (phi), so day-to-day swings wider
     * than Poisson widen the error instead of hiding.
     *
     * With $halfLife, each day weighs half as much as the day $halfLife days
     * newer (the slope's variance in sandwich form, the degrees of freedom
     * those weights leave). With $drift, the account's lag-one correlation of
     * its swings (drift()), the part of the variance above Poisson is widened
     * by (1 + drift) / (1 - drift): swings that carry over into the next days
     * draw a trend that independent ones would not.
     *
     * @param list<array<string, int|float>> $rows each with t, impr and clicks
     * @return ?array{a: float, b: float, se: float, tc: float, phi: float, n: int, df: float}
     */
    public static function fitDecay(array $rows, float $halfLife = 0.0, float $drift = 0.0): ?array
    {
        $r = array_values(array_filter($rows, static fn (array $x): bool => $x['impr'] > 0));
        $n = count($r);
        if ($n < 3) {
            return null;
        }
        $newest = max(array_column($r, 't'));
        $w = [];
        $sw = $sw2 = $st = 0.0;
        foreach ($r as $k => $row) {
            $w[$k] = $halfLife > 0 ? 0.5 ** (($newest - $row['t']) / $halfLife) : 1.0;
            $sw += $w[$k];
            $sw2 += $w[$k] * $w[$k];
            $st += $w[$k] * $row['t'];
        }
        $tc = $st / $sw;
        $y = self::sum($r, 'clicks');
        $nn = self::sum($r, 'impr');
        if ($y <= 0) {
            return null;
        }
        $a = log($y / $nn);
        $b = 0.0;
        // A fit that does not settle has no estimate: events all on the
        // last days walk the slope up 0.3 a step for good.
        $settled = false;
        for ($it = 0; $it < 60; $it++) {
            $s0 = $s1 = $s2 = $g0 = $g1 = 0.0;
            foreach ($r as $k => $row) {
                $x = $row['t'] - $tc;
                $mu = $row['impr'] * exp($a + $b * $x);
                $s0 += $w[$k] * $mu;
                $s1 += $w[$k] * $mu * $x;
                $s2 += $w[$k] * $mu * $x * $x;
                $g0 += $w[$k] * ($row['clicks'] - $mu);
                $g1 += $w[$k] * ($row['clicks'] - $mu) * $x;
            }
            $det = $s0 * $s2 - $s1 * $s1;
            if (!($det > 0)) {
                break;
            }
            $da = ($s2 * $g0 - $s1 * $g1) / $det;
            $db = ($s0 * $g1 - $s1 * $g0) / $det;
            // Damp large steps, keeping the Newton direction.
            $k = abs($db) > 0.3 ? 0.3 / abs($db) : 1;
            $a += $da * $k;
            $b += $db * $k;
            if (abs($da) < 1e-10 && abs($db) < 1e-10) {
                $settled = true;
                break;
            }
        }
        if (!$settled) {
            return null;
        }
        $s0 = $s1 = $s2 = $m0 = $m1 = $m2 = $chi = 0.0;
        foreach ($r as $k => $row) {
            $x = $row['t'] - $tc;
            $mu = $row['impr'] * exp($a + $b * $x);
            $s0 += $w[$k] * $mu;
            $s1 += $w[$k] * $mu * $x;
            $s2 += $w[$k] * $mu * $x * $x;
            $m0 += $w[$k] * $w[$k] * $mu;
            $m1 += $w[$k] * $w[$k] * $mu * $x;
            $m2 += $w[$k] * $w[$k] * $mu * $x * $x;
            $chi += $w[$k] * ($row['clicks'] - $mu) * ($row['clicks'] - $mu) / max($mu, 1e-9);
        }
        $det = $s0 * $s2 - $s1 * $s1;
        // The days the weights amount to: n when every weight is 1.
        $nEff = $sw * $sw / $sw2;
        $df = $nEff - 2;
        $disp = $df > 0 ? $chi / $sw * $nEff / $df : 1.0;
        $phi = max(1.0, $disp);
        $share = $disp > 1 ? 1 - 1 / $disp : 0.0;
        $widen = 1 + $share * ((1 + $drift) / (1 - $drift) - 1);
        // The slope's variance, J^-1 M J^-1: s0 / det when every weight is 1.
        $var = $det > 0 ? max(0.0, ($s1 * $s1 * $m0 - 2 * $s1 * $s0 * $m1 + $s0 * $s0 * $m2) / ($det * $det)) : INF;
        $se = $det > 0 ? sqrt($var * $phi * $widen) : INF;

        return ['a' => $a, 'b' => $b, 'se' => $se, 'tc' => $tc, 'phi' => $phi, 'n' => $n, 'df' => max(1.0, $df)];
    }

    /**
     * How far the account's swings carry over into the next day: the lag-one
     * correlation of each fitted ad's Pearson residuals over its window,
     * pooled across ads against their variance above Poisson (so ads whose
     * swings are mostly counting noise add little), between 0 and 0.8. A
     * fitted level and slope pull a short series' correlation down by about
     * 2/n, which is added back.
     *
     * @param list<array<string, mixed>> $ads readAd()'s answers
     */
    private static function drift(array $ads): float
    {
        $cov = $excess = 0.0;
        foreach ($ads as $ad) {
            if (!isset($ad['fit'])) {
                continue;
            }
            $f = $ad['fit'];
            $n = count($ad['win']);
            $ss = $cc = 0.0;
            $prev = null;
            foreach ($ad['win'] as $row) {
                $mu = $row['impr'] * exp($f['a'] + $f['b'] * ($row['t'] - $f['tc']));
                $e = ($row['clicks'] - $mu) / sqrt(max($mu, 1e-9));
                $ss += $e * $e;
                if ($prev !== null) {
                    $cc += $e * $prev;
                }
                $prev = $e;
            }
            $cov += $cc + 2 / $n * $ss;
            $excess += max(0.0, $ss - $n);
        }

        return $excess > 0 ? max(0.0, min(0.8, $cov / $excess)) : 0.0;
    }

    /**
     * Each fitted ad against the rest of the account, day by day: its rate
     * over the others' that same day (leaving itself out, and no other ad
     * weighing more than the median ad's events), fitted as its own trend
     * is. A season, an audience-wide slide or a shared swing moves both and
     * cancels; the ad's own wear does not. Sets rel (the slope against the
     * account), relWeek, pFaster (the chance it falls faster than the
     * account) and acctWeek (the rest's weekly change beside it), with at
     * least three fitted ads and two others on some day of its window.
     *
     * @param list<array<string, mixed>> $ads
     * @param list<int> $mature the fitted ads' keys
     */
    private static function againstAccount(array &$ads, array $mature, float $drift): void
    {
        if (count($mature) < 3) {
            return;
        }
        $events = [];
        foreach ($mature as $j) {
            $events[$j] = self::sum($ads[$j]['win'], 'clicks');
        }
        $sorted = array_values($events);
        sort($sorted);
        $median = $sorted[intdiv(count($sorted), 2)];
        $byDay = [];
        foreach ($mature as $j) {
            $rate = $events[$j] / self::sum($ads[$j]['win'], 'impr');
            $scale = min(1.0, $median / $events[$j]);
            foreach ($ads[$j]['win'] as $r) {
                $byDay[$r['d']][] = [$j, $scale * $r['clicks'], $scale * $r['impr'] * $rate];
            }
        }
        foreach ($mature as $i) {
            $rows = [];
            $others = 0;
            foreach ($ads[$i]['win'] as $r) {
                $y = $e = 0.0;
                $k = 0;
                foreach ($byDay[$r['d']] as [$j, $yj, $ej]) {
                    if ($j !== $i) {
                        $y += $yj;
                        $e += $ej;
                        $k++;
                    }
                }
                $others = max($others, $k);
                // Two events' worth either side keeps a quiet day near even.
                $rows[] = ['t' => $r['t'], 'impr' => $r['impr'] * ($y + 2) / ($e + 2), 'clicks' => $r['clicks']];
            }
            if ($others < 2) {
                continue;
            }
            $f = self::fitDecay($rows, self::HALF_LIFE, $drift);
            if ($f === null) {
                continue;
            }
            $ads[$i]['rel'] = $f['b'];
            $ads[$i]['relWeek'] = exp(7 * $f['b']) - 1;
            $ads[$i]['pFaster'] = self::tCdf(fdiv(-$f['b'], $f['se']), $f['df']);
            $ads[$i]['acctWeek'] = exp(7 * ($ads[$i]['fit']['b'] - $f['b'])) - 1;
        }
    }

    /**
     * The trend the ads share: each ad keeps its own level, all share one
     * slope (fixed-effects Poisson, levels profiled out).
     *
     * @param list<list<array<string, int|float>>> $groups each row with x, impr and clicks
     * @return ?array<string, float|int>
     */
    public static function fitCommon(array $groups): ?array
    {
        $g = [];
        foreach ($groups as $group) {
            $rows = array_values(array_filter($group, static fn (array $x): bool => $x['impr'] > 0));
            if (count($rows) >= 3 && self::sum($rows, 'clicks') > 0) {
                $g[] = $rows;
            }
        }
        if (count($g) < 2) {
            return null;
        }
        $b = 0.0;
        $pass = static function () use (&$b, $g): array {
            $score = $inf = $chi = 0.0;
            $n = 0;
            foreach ($g as $rows) {
                $y = $e = 0.0;
                foreach ($rows as $r) {
                    $y += $r['clicks'];
                    $e += $r['impr'] * exp($b * $r['x']);
                }
                $a = log($y / $e);
                $m0 = $m1 = $m2 = 0.0;
                foreach ($rows as $r) {
                    $mu = $r['impr'] * exp($a + $b * $r['x']);
                    $score += ($r['clicks'] - $mu) * $r['x'];
                    $m0 += $mu;
                    $m1 += $mu * $r['x'];
                    $m2 += $mu * $r['x'] * $r['x'];
                    $chi += ($r['clicks'] - $mu) * ($r['clicks'] - $mu) / max($mu, 1e-9);
                    $n++;
                }
                $inf += $m2 - $m1 * $m1 / $m0;
            }

            return ['score' => $score, 'inf' => $inf, 'chi' => $chi, 'n' => $n];
        };
        for ($it = 0; $it < 60; $it++) {
            $p = $pass();
            if (!($p['inf'] > 0)) {
                return null;
            }
            $db = max(-0.3, min(0.3, $p['score'] / $p['inf']));
            $b += $db;
            if (abs($db) < 1e-10) {
                break;
            }
        }
        $p = $pass();
        if (!($p['inf'] > 0)) {
            return null;
        }
        $df = max(1, $p['n'] - count($g) - 1);
        $phi = max(1, $p['chi'] / $df);

        return ['b' => $b, 'se' => sqrt($phi / $p['inf']), 'df' => $df, 'phi' => (float) $phi, 'ads' => count($g)];
    }

    /** The JavaScript engine's normal CDF (Abramowitz and Stegun 26.2.17). */
    public static function normCdf(float $z): float
    {
        $t = 1 / (1 + 0.2316419 * abs($z));
        $d = 0.3989423 * exp(-$z * $z / 2);
        $p = $d * $t * (0.3193815 + $t * (-0.3565638 + $t * (1.781478 + $t * (-1.821256 + $t * 1.330274))));

        return $z > 0 ? 1 - $p : $p;
    }

    /** Student's t cumulative probability, as the JavaScript engine computes it. */
    public static function tCdf(float $t, float|int $df): float
    {
        if (!is_finite($t)) {
            return $t > 0 ? 1.0 : 0.0;
        }
        if ($df > 200) {
            return self::normCdf($t);
        }
        $p = 0.5 * self::ibeta($df / 2, 0.5, $df / ($df + $t * $t));

        return $t > 0 ? 1 - $p : $p;
    }

    private static function lgamma(float $x): float
    {
        $c = [
            76.18009172947146, -86.50532032941677, 24.01409824083091,
            -1.231739572450155, 0.1208650973866179e-2, -0.5395239384953e-5,
        ];
        $y = $x;
        $t = $x + 5.5;
        $t -= ($x + 0.5) * log($t);
        $s = 1.000000000190015;
        foreach ($c as $k) {
            $s += $k / ++$y;
        }

        return -$t + log(2.5066282746310005 * $s / $x);
    }

    private static function betacf(float $a, float $b, float $x): float
    {
        $qab = $a + $b;
        $qap = $a + 1;
        $qam = $a - 1;
        $c = 1.0;
        $d = 1 - $qab * $x / $qap;
        if (abs($d) < 1e-30) {
            $d = 1e-30;
        }
        $d = 1 / $d;
        $h = $d;
        for ($m = 1; $m <= 200; $m++) {
            $m2 = 2 * $m;
            $aa = $m * ($b - $m) * $x / (($qam + $m2) * ($a + $m2));
            $d = 1 + $aa * $d;
            if (abs($d) < 1e-30) {
                $d = 1e-30;
            }
            $c = 1 + $aa / $c;
            if (abs($c) < 1e-30) {
                $c = 1e-30;
            }
            $d = 1 / $d;
            $h *= $d * $c;
            $aa = -($a + $m) * ($qab + $m) * $x / (($a + $m2) * ($qap + $m2));
            $d = 1 + $aa * $d;
            if (abs($d) < 1e-30) {
                $d = 1e-30;
            }
            $c = 1 + $aa / $c;
            if (abs($c) < 1e-30) {
                $c = 1e-30;
            }
            $d = 1 / $d;
            $del = $d * $c;
            $h *= $del;
            if (abs($del - 1) < 1e-10) {
                break;
            }
        }

        return $h;
    }

    private static function ibeta(float $a, float $b, float $x): float
    {
        if ($x <= 0) {
            return 0.0;
        }
        if ($x >= 1) {
            return 1.0;
        }
        $bt = exp(self::lgamma($a + $b) - self::lgamma($a) - self::lgamma($b) + $a * log($x) + $b * log(1 - $x));

        return $x < ($a + 1) / ($a + $b + 2)
            ? $bt * self::betacf($a, $b, $x) / $a
            : 1 - $bt * self::betacf($b, $a, 1 - $x) / $b;
    }

    /** JavaScript's Math.round: halves go up, toward +Infinity. */
    private static function jsRound(float $x): float
    {
        return floor($x + 0.5);
    }

    /** @param list<array<string, int|float>> $rows */
    private static function sum(array $rows, string $key): float
    {
        $s = 0.0;
        foreach ($rows as $r) {
            $s += $r[$key] ?? 0;
        }

        return $s;
    }
}
