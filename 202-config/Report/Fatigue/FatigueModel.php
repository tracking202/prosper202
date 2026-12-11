<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue;

use Prosper202\Conversion\Ledger\Amount;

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
 *
 * And a third: `salesSettled`, the same day when the events are not the
 * sales (an ad's clicks, all in on the day): the trend reads every day, and
 * only the sale rate, cost per sale and target leave out the days whose
 * sales are still to come.
 */
final class FatigueModel
{
    /** Days of each ad's own most recent data the trend is fitted on. */
    public const int WINDOW = 28;

    /** Events an hour's rate is drawn toward the account's average by (hourProfile). */
    public const float HOUR_PRIOR = 20.0;

    /** In the trend, a day weighs half as much as the day this many days newer. */
    public const int HALF_LIFE = 7;

    /** Days to get a new ad live when the caller names none. */
    public const int DEFAULT_LEAD = 5;

    /** The longest lead time read; a longer one is refused by the caller. */
    public const int MAX_LEAD = 60;

    /** Beyond this many days a crossing is "not in sight" (INF). */
    public const int HORIZON = 90;

    /** An ad falls on its own when it is at least this sure (97%) to be falling... */
    public const float OWN_FALL_CHANCE = 0.97;

    /** ...at least this fast (7% a week); it is wearing when today's read and yesterday's both say so. */
    public const float OWN_FALL_WEEK = -0.07;

    /** The status order the queue sorts by. */
    public const array RANK = [
        'worn' => 0, 'over_target' => 1, 'wearing' => 2, 'holding' => 3, 'rising' => 4, 'thin' => 5, 'off' => 6,
    ];

    /** A step down counts when its rate after is surely (95%) at most half its rate before... */
    public const float STEP_FACTOR = 0.5;

    /** ...and has held for at least this many days read, to the newest. */
    public const int STEP_DAYS = 3;

    private function __construct()
    {
    }

    /**
     * @param array{ads: list<array{name: string, has_conv?: bool, days: list<array{d: int, impr: float|int,
     *     clicks: float|int, spend?: float|int, conv?: float|int, revenue?: float|int}>}>,
     *     has_spend: bool, has_conv: bool, first: int, last: int} $data
     *     days are whole day numbers (days since 1970-01-01 of the account's calendar), each ad's in order;
     *     or FatigueInput::data(), read under the same settled days as $opts names
     * @param array{target?: ?float, lead?: ?int, events?: string, settled?: ?int, salesSettled?: ?int} $opts
     *     events: the word a thin ad's reason counts its events in (the JavaScript engine's "clicks"; "sales"
     *     when the events are sales); settled: the last day whose events are all in (a day number, as the
     *     days); salesSettled: the last day whose sales are all in, when that is not settled
     * @return array<string, mixed> the JavaScript engine's answer, in its own names
     */
    public static function analyze(array $data, array $opts = []): array
    {
        $leadIn = $opts['lead'] ?? null;
        $lead = $leadIn !== null && is_finite((float) $leadIn) && $leadIn >= 0
            ? (int) min(self::MAX_LEAD, round((float) $leadIn))
            : self::DEFAULT_LEAD;
        $settled = $opts['settled'] ?? null;
        $salesSettled = $opts['salesSettled'] ?? $settled;
        $fall = self::fall($opts);
        $prior = self::prior($opts);
        // Every input goes through FatigueInput: the days the model reads,
        // and the account's sums folded over every day.
        if (!isset($data['folded'])) {
            $input = new FatigueInput($settled, $opts['salesSettled'] ?? null);
            foreach ($data['ads'] as $ad) {
                $input->add($ad);
            }
            $data = $input->data($data['has_spend'], $data['has_conv'], $data['first'], $data['last']);
        }
        if ($data['folded']['settled'] !== $settled || $data['folded']['salesSettled'] !== $salesSettled) {
            throw new \LogicException('The input was read for other settled days than the ones asked');
        }
        ['tot' => $tot, 'hasConv' => $hasConv, 'hasSpend' => $hasSpend, 'pooledCvr' => $pooledCvr, 'avgCpa' => $avgCpa,
            'pooledRate' => $pooledRate, 'userTarget' => $userTarget, 'revenuePerSale' => $revenuePerSale, 'target' => $target,
            'targetBasis' => $targetBasis] = self::frame($data, $opts['target'] ?? null, $salesSettled);

        $events = $opts['events'] ?? 'clicks';
        // When the events are the sales, the rate is the sale rate, and it is what is pulled toward the account's.
        $pooledRate = $events === 'sales' ? $pooledRate : null;
        $now = self::judge(
            $data,
            $hasSpend,
            $hasConv,
            $pooledCvr,
            $pooledRate,
            $target,
            $events,
            $settled,
            $salesSettled,
            $prior
        );
        // Yesterday's read: the same model on the days up to the day before
        // the ad's newest one. An ad is wearing out only when both reads
        // find it falling on its own, so one uneven day does not flag it;
        // an ad with no traffic on the newest day is confirmed by the read
        // before its own last day, not by the same days read twice.
        $lastOf = [];
        foreach ($data['ads'] as $ad) {
            foreach ($ad['days'] as $r) {
                if ($r['impr'] > 0) {
                    $lastOf[$ad['name']] = max($lastOf[$ad['name']] ?? $r['d'], $r['d']);
                }
            }
        }
        $reads = [];
        $fellBefore = [];
        foreach ($now['mature'] as $i) {
            $name = $now['ads'][$i]['name'];
            $back = 1 + $data['last'] - ($lastOf[$name] ?? $data['last']);
            $day = $data['last'] - $back;
            if (!isset($reads[$day])) {
                $reads[$day] = [];
                $then = self::judge(
                    self::through($data, $day),
                    $hasSpend,
                    $hasConv,
                    $pooledCvr,
                    $pooledRate,
                    $target,
                    $events,
                    $settled === null ? null : $settled - $back,
                    $salesSettled === null ? null : $salesSettled - $back,
                    $prior
                );
                foreach ($then['ads'] as $a) {
                    if (isset($a['own'])) {
                        $reads[$day][$a['name']] = self::fallsOnItsOwn($a['own'], $fall);
                    }
                }
            }
            $fellBefore[$name] = $reads[$day][$name] ?? false;
        }
        $ads = $now['ads'];
        $mature = $now['mature'];
        $drift = $now['drift'];
        $accountWeek = exp(7 * $now['account']['b']) - 1;
        foreach ($mature as $i) {
            $ads[$i] = self::decide($ads[$i], $fellBefore[$ads[$i]['name']] ?? false, $accountWeek, $fall);
        }

        // The whole account's trend, to show beside the ads.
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
        // Nearly every ad falls (60% of the judged ones), and so does the
        // account: the account, not the ads, is the likelier cause.
        $fallingAds = array_filter($mature, static fn (int $i): bool => $ads[$i]['falling']);
        $allFalling = count($mature) >= 3 && count($fallingAds) / count($mature) >= 0.6 && $common !== null
            && $common['pDown'] >= 0.9 && $common['week'] <= -0.05;

        // The refresh queue: when the replacement should be live (the
        // crossing less the lead time), most urgent first.
        $today = $data['last'];
        foreach ($ads as $i => $a) {
            $ads[$i]['startBy'] = null;
            if (!in_array($a['status'], ['worn', 'over_target', 'wearing'], true) || ($a['withAccount'] ?? false)) {
                continue;
            }
            if ($a['status'] !== 'wearing' || $a['crossIn'] === 0) {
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
            'targetBasis' => $targetBasis,
            'revenuePerSale' => $revenuePerSale,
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
     * The account's sums, sale rate and target, as analyze() reads them.
     *
     * @param array<string, mixed> $data
     * @return array{tot: array<string, float>, hasConv: bool, hasSpend: bool, pooledCvr: ?float, pooledRate: ?float,
     *   avgCpa: ?float,
     *   userTarget: bool, revenuePerSale: ?float, target: ?float, targetBasis: ?string}
     */
    private static function frame(array $data, mixed $targetIn, ?int $salesSettled): array
    {
        if (!isset($data['folded'])) {
            $input = new FatigueInput(null, $salesSettled);
            foreach ($data['ads'] as $ad) {
                $input->add($ad);
            }
            $data = $input->data($data['has_spend'], $data['has_conv'], $data['first'], $data['last']);
        }
        // The account's sums; sold: over the ads whose sales are counted (all of them unless marked).
        ['tot' => $tot, 'sold' => $sold] = $data['folded'];
        $hasConv = $data['has_conv'];
        $hasSpend = $data['has_spend'];
        $pooledCvr = $hasConv && $sold['clicks'] > 0 ? $sold['conv'] / $sold['clicks'] : null;
        $pooledRate = $hasConv && $sold['impr'] > 0 && $sold['clicks'] > 0 ? $sold['clicks'] / $sold['impr'] : null;
        // No cost at all is no cost per sale, not one of 0.
        $avgCpa = $hasConv && $hasSpend && $sold['conv'] > 0 && $sold['spend'] > 0
            ? $sold['spend'] / $sold['conv']
            : null;
        $userTarget = $targetIn !== null && is_finite((float) $targetIn) && $targetIn > 0;
        // Without a target of their own: what a sale brings in, the cost
        // per sale past which an ad loses money; with no revenue recorded,
        // 20% above the average cost per sale, so an ad that is merely
        // average is not "over target".
        $revenuePerSale = $hasConv && $sold['conv'] > 0 && $sold['hasRevenue'] && !$sold['unverifiedRevenue']
            ? $sold['revenueUnits'] / (10 ** Amount::SCALE) / $sold['conv']
            : null;
        $target = null;
        $targetBasis = null;
        if ($hasConv && $hasSpend) {
            if ($userTarget) {
                [$target, $targetBasis] = [(float) $targetIn, 'yours'];
            } elseif ($revenuePerSale !== null && $revenuePerSale > 0) {
                [$target, $targetBasis] = [$revenuePerSale, 'break_even'];
            } elseif ($sold['unverifiedRevenue']) {
                $targetBasis = 'unverified_currency';
            } elseif ($sold['hasRevenue'] && $sold['revenueUnits'] <= 0) {
                $targetBasis = 'nonpositive_revenue';
            } elseif (!$sold['hasRevenue'] && $avgCpa !== null) {
                [$target, $targetBasis] = [$avgCpa * 1.2, 'above_average'];
            }
        }
        return [
            'tot' => $tot, 'hasConv' => $hasConv, 'hasSpend' => $hasSpend, 'pooledCvr' => $pooledCvr,
            'pooledRate' => $pooledRate,
            'avgCpa' => $avgCpa, 'userTarget' => $userTarget, 'revenuePerSale' => $revenuePerSale,
            'target' => $target, 'targetBasis' => $targetBasis,
        ];
    }

    /**
     * The bar an ad's own fall must pass: OWN_FALL_CHANCE and OWN_FALL_WEEK,
     * or the `fall` option's chance (0.5 to 0.999) and week (-0.5 to 0)
     * where it names them.
     *
     * @param array<string, mixed> $opts
     * @return array{chance: float, week: float}
     */
    public static function fall(array $opts): array
    {
        $fall = $opts['fall'] ?? [];
        $chance = $fall['chance'] ?? null;
        $week = $fall['week'] ?? null;
        $chance = is_int($chance) || is_float($chance) ? (float) $chance : null;
        $week = is_int($week) || is_float($week) ? (float) $week : null;

        return [
            'chance' => $chance !== null && $chance >= 0.5 && $chance <= 0.999 ? $chance : self::OWN_FALL_CHANCE,
            'week' => $week !== null && $week >= -0.5 && $week <= 0.0 ? $week : self::OWN_FALL_WEEK,
        ];
    }

    /**
     * What the model assumes before an ad's own days speak, as the `prior`
     * option sets it for an account (a learner's, FatigueLearner): `tau`,
     * the spread of an ad's own slope a day (0.005 to 0.2; 0.03 otherwise);
     * `phi` and `phiWeight`, the account's dispersion above Poisson and how
     * many days' worth of weight it carries in each ad's (1 to 50 and 0 to
     * 60; 0, none, otherwise), so an ad of a few days is not read as surer
     * than the account's ads ever are; and `weekday`, seven log offsets by
     * weekday (day number + 4, mod 7; each -1 to 1), the account's weekly
     * cycle taken out of every ad's days.
     *
     * @param array<string, mixed> $opts
     * @return array{tau: float, phi: float, phiWeight: float, weekday: list<float>}
     */
    public static function prior(array $opts): array
    {
        $p = $opts['prior'] ?? [];
        $num = static fn (mixed $v, float $lo, float $hi, float $else): float
            => (is_int($v) || is_float($v)) && $v >= $lo && $v <= $hi ? (float) $v : $else;
        $weekday = array_fill(0, 7, 0.0);
        $given = $p['weekday'] ?? null;
        if (is_array($given) && count($given) === 7) {
            foreach (array_values($given) as $i => $v) {
                $weekday[$i] = $num($v, -1.0, 1.0, 0.0);
            }
        }
        $phiWeight = $num($p['phiWeight'] ?? null, 0.0, 60.0, 0.0);

        return [
            'tau' => $num($p['tau'] ?? null, 0.005, 0.2, 0.03),
            'phi' => $num($p['phi'] ?? null, 1.0, 50.0, 1.0),
            'phiWeight' => $phiWeight,
            'weekday' => $weekday,
        ];
    }

    /**
     * Today's read alone, without yesterday's or a status: every ad as
     * judge() reads it (its fit and its own wear, `own`), for a learner that
     * replays the model day by day and decides on two days' reads itself.
     *
     * @param array<string, mixed> $data as analyze() takes it
     * @param array{target?: ?float, prior?: array<string, mixed>} $opts
     * @return array{ads: list<array<string, mixed>>, target: ?float, account: array{b: float, v: float}}
     */
    public static function reads(array $data, array $opts = []): array
    {
        $frame = self::frame($data, $opts['target'] ?? null, null);
        $now = self::judge(
            $data,
            $frame['hasSpend'],
            $frame['hasConv'],
            $frame['pooledCvr'],
            null,
            $frame['target'],
            'clicks',
            null,
            null,
            self::prior($opts)
        );

        return ['ads' => $now['ads'], 'target' => $frame['target'], 'account' => $now['account']];
    }

    /**
     * Every ad read, and each fitted one judged on its own wear (own): the
     * slope of its rate now once the days all ads shared (sharedDays()) and
     * the account's slope (accountSlope()) are taken out, averaged over the
     * shapes wear takes (shapeFit()).
     *
     * @param array<string, mixed> $data
     * @param array{tau: float, phi: float, phiWeight: float, weekday: list<float>} $prior the account's (prior())
     * @return array{ads: list<array<string, mixed>>, drift: float, mature: list<int>,
     *   account: array{b: float, v: float}}
     */
    private static function judge(
        array $data,
        bool $hasSpend,
        bool $hasConv,
        ?float $pooledCvr,
        ?float $pooledRate,
        ?float $target,
        string $events,
        ?int $settled,
        ?int $salesSettled,
        array $prior
    ): array {
        $read = static function (
            float $drift,
            array $offs
        ) use (
            $data,
            $hasSpend,
            $hasConv,
            $pooledCvr,
            $pooledRate,
            $target,
            $events,
            $settled,
            $salesSettled,
            $prior
        ): array {
            $ads = [];
            foreach ($data['ads'] as $k => $ad) {
                $counted = $hasConv && ($ad['has_conv'] ?? true);
                $ads[] = self::readAd(
                    $ad,
                    $data,
                    $hasSpend,
                    $counted,
                    $counted ? $pooledCvr : null,
                    $pooledRate,
                    $target,
                    $events,
                    $settled,
                    $salesSettled,
                    $drift,
                    $offs[$k] ?? [],
                    $prior
                );
            }

            return $ads;
        };
        // Read once to measure how far the account's day-to-day swings carry
        // over into the next day, then again with the trends' errors widened
        // by it; then both again with the days every ad shared taken out.
        $drift = self::drift($read(0.0, []));
        $ads = $read($drift, []);
        $week = self::weekdays($ads);
        $offs = [];
        if ($week !== []) {
            foreach ($data['ads'] as $k => $ad) {
                foreach ($ad['days'] as $r) {
                    $offs[$k][$r['d']] = $week[$r['d'] % 7];
                }
            }
            $drift = self::drift($read(0.0, $offs));
            $ads = $read($drift, $offs);
        }
        foreach (self::sharedDays($ads) as $k => $o) {
            foreach ($o as $d => $v) {
                $offs[$k][$d] = ($offs[$k][$d] ?? 0.0) + $v;
            }
        }
        $drift = self::drift($read(0.0, $offs));
        $ads = $read($drift, $offs);
        $mature = array_keys(array_filter($ads, static fn (array $a): bool => isset($a['fit'])));
        $account = self::accountSlope($ads, $mature);
        // With one fitted ad the account's slope is that ad's own: no step or fall to take it out of.
        $stepAccount = count($mature) < 2 ? ['b' => 0.0, 'v' => 0.0] : $account;
        foreach ($mature as $i) {
            $f = $ads[$i]['fit'];
            $own = self::shapeFit($ads[$i]['win'], $drift, $account['b'], $account['v'], $prior);
            if ($own === null) {
                // No shape to average: its trend less the account's.
                $b = $f['b'] - $account['b'];
                $se = sqrt($f['se'] * $f['se'] + $account['v']);
                $own = ['b' => $b, 'se' => $se, 'pDown' => self::tCdf(fdiv(-$b, $se), $f['df'])];
            }
            $own['week'] = exp(7 * $own['b']) - 1;
            $ads[$i]['own'] = $own;
            self::wornOnItsOwn($ads[$i], $stepAccount);
        }

        return ['ads' => $ads, 'drift' => $drift, 'mature' => $mature, 'account' => $account];
    }

    /**
     * The data as it stood on $day: every ad's days up to it.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function through(array $data, int $day): array
    {
        foreach ($data['ads'] as $k => $ad) {
            $data['ads'][$k]['days'] = array_values(array_filter(
                $ad['days'],
                static fn (array $r): bool => $r['d'] <= $day
            ));
        }
        $data['last'] = $day;

        return $data;
    }

    /**
     * @param array{b: float, se: float, pDown: float, week: float} $own
     * @param array{chance: float, week: float} $fall fall()'s bar
     */
    public static function fallsOnItsOwn(array $own, array $fall): bool
    {
        return $own['pDown'] >= $fall['chance'] && $own['week'] <= $fall['week'];
    }

    /**
     * A fitted ad's status from its own wear: wearing when today's read and
     * yesterday's both find it falling on its own, worn when it is also
     * surely (95%) falling and down 30% from launch or over the target, or
     * when its rate stepped down to half or less and stayed there (a step
     * leaves the slope after it flat, so it is never "falling"), or when
     * its last 7 days are surely half its first 3 or less. One surely past
     * the target that is neither is over_target (one past it, not surely,
     * holds and says so); one falling only with the
     * account is holding, and says so.
     *
     * @param array<string, mixed> $o readAd()'s answer, judged (own)
     * @param array{chance: float, week: float} $fall fall()'s bar
     * @return array<string, mixed>
     */
    private static function decide(array $o, bool $fellYesterday, float $accountWeek, array $fall): array
    {
        $own = $o['own'];
        $o['week'] = $own['week'];
        $o['weekLo'] = exp(7 * ($own['b'] - 1.2816 * $own['se'])) - 1;
        $o['weekHi'] = exp(7 * ($own['b'] + 1.2816 * $own['se'])) - 1;
        $o['pDown'] = $own['pDown'];
        $o['pUp'] = 1 - $own['pDown'];
        $o['withAccount'] = false;
        $fallsToday = self::fallsOnItsOwn($own, $fall);
        $o['declining'] = $fallsToday && $fellYesterday;
        $worn = ($o['drop'] !== null && $o['drop'] >= 0.3) || $o['crossIn'] === 0;
        $past = $o['crossIn'] === 0 ? '; past the target' : '';
        // Its whole rate falls as the account's ads do, and not on its own: the season or the audience.
        $withAccount = !$fallsToday && $o['falling'] && $accountWeek <= -0.05;
        if ($o['declining'] && $o['pDown'] >= 0.95 && $worn) {
            $o['status'] = 'worn';
        } elseif ($o['stepDay'] !== null) {
            $o['status'] = 'worn';
            $o['why'] = 'Stepped down ' . self::jsRound(100 * $o['stepDrop']) . '% on '
                . gmdate('Y-m-d', $o['stepDay'] * 86400) . ' and has stayed down' . $past;
        } elseif ($o['launchFell'] !== null) {
            $o['status'] = 'worn';
            $o['why'] = 'Its last 7 days are ' . self::jsRound(100 * $o['launchFell'])
                . '% below its first 3 days' . $past;
        } elseif ($o['declining']) {
            $o['status'] = 'wearing';
        } elseif ($o['overSure'] && ($fallsToday || !$withAccount)) {
            $o['status'] = 'over_target';
            $o['why'] = $fallsToday
                ? 'Past the target, and falling on its own on today\'s read; a second day in a row confirms it'
                : 'Past the target, though its rate is not falling on its own: it costs too much, not wearing out';
        } elseif ($o['pUp'] >= 0.9 && $o['week'] >= 0.05) {
            $o['status'] = 'rising';
        } else {
            $o['status'] = 'holding';
            if ($fallsToday) {
                $o['why'] = 'Falling on its own on today\'s read; a second day in a row confirms it';
            } elseif ($withAccount) {
                $o['withAccount'] = true;
                $o['why'] = 'Its rate falls with the whole account, not on its own' . $past;
            } elseif ($o['crossIn'] === 0) {
                $o['why'] = 'Its cost per sale now is past the target, but not surely: its last 7 days\' sales'
                    . ' could bring it under';
            }
        }

        return $o;
    }

    /**
     * One ad as the JavaScript engine's readAd() reads it: its figures, and
     * the trend of its whole rate (fit, with whether it is falling), before
     * it is judged on its own wear (judge(), decide()).
     *
     * @param array{name: string, has_conv?: bool, days: list<array<string, int|float>>} $ad
     * @param bool $hasConv whether this ad's sales are counted
     * @param ?int $settled the last day whose events are all in, or null for every day
     * @param ?int $salesSettled the last day whose sales are all in, or null for every day
     * @param float $drift the account's day-to-day carry-over (drift())
     * @param array<int, float> $off the swing all ads shared each day (sharedDays()), by day
     * @param array{tau: float, phi: float, phiWeight: float, weekday: list<float>} $prior the account's (prior()):
     *   its weekday offsets are known in each day's offset (`known`), its dispersion pooled into the fit
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function readAd(
        array $ad,
        array $data,
        bool $hasSpend,
        bool $hasConv,
        ?float $pooledCvr,
        ?float $pooledRate,
        ?float $target,
        string $events,
        ?int $settled,
        ?int $salesSettled,
        float $drift,
        array $off,
        array $prior
    ): array {
        $act = [];
        foreach ($ad['days'] as $r) {
            if ($r['impr'] > 0) {
                $act[] = [
                    'd' => $r['d'], 'impr' => $r['impr'], 'clicks' => $r['clicks'],
                    'spend' => $r['spend'] ?? 0, 'conv' => $r['conv'] ?? 0, 'mix' => $r['mix'] ?? null,
                ];
            }
        }
        // The days FatigueInput folded (before), read as sums from the ad's first day.
        $before = $ad['before'] ?? ['through' => null, 'n' => 0, 'impr' => 0.0, 'clicks' => 0.0, 'spend' => 0.0,
            'conv' => 0.0];
        $after = static fn (array $rows): array => $before['through'] === null ? $rows : array_values(array_filter(
            $rows,
            static fn (array $r): bool => $r['d'] > $before['through']
        ));
        $actAfter = $after($act);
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
        // The report's last 7 days, not the ad's: a stopped ad's last week is not this one.
        $end7 = $settled === null ? $data['last'] : min($settled, $data['last']);
        $r7 = array_values(array_filter($read, static fn (array $r): bool => $r['d'] > $end7 - 7));
        // The hours it showed at: a day's mix is the rate its hours predict
        // (the account's rate by hour, over its impressions by hour). The trend
        // reads each day against the mix of its last week, so a move to hours
        // that click less is not wear, and its rate now is at the hours it shows now.
        $withHours = array_filter($win, static fn (array $r): bool => ($r['mix'] ?? 0) > 0);
        $mixed = $win !== [] && count($withHours) === count($win);
        $mixNow = $mixed ? self::mixOf($r7) : null;
        foreach ($win as $k => $r) {
            $win[$k]['known'] = $prior['weekday'][($r['d'] + 4) % 7];
            $win[$k]['hour'] = $mixNow !== null ? log($r['mix'] / $mixNow) : 0.0;
            $win[$k]['off'] = ($off[$r['d']] ?? 0.0) + $win[$k]['hour'] + $win[$k]['known'];
        }
        $mixThen = $mixNow !== null
            ? self::mixOf(array_filter($win, static fn (array $r): bool => $r['d'] < $win[0]['d'] + 7))
            : null;
        // The days whose sales are in: the days read, unless the events are not the sales.
        $sold = $salesSettled === $settled
            ? $read
            : array_values(array_filter(
                $act,
                static fn (array $r): bool => $salesSettled === null || $r['d'] <= $salesSettled
            ));
        $soldEnd7 = $salesSettled === null ? $data['last'] : min($salesSettled, $data['last']);
        $s7 = array_values(array_filter($sold, static fn (array $r): bool => $r['d'] > $soldEnd7 - 7));
        $spendS7 = self::sum($s7, 'spend');
        $convS7 = self::sum($s7, 'conv');
        $o = [
            'name' => $ad['name'], 'win' => $win, 'first' => $act !== [] ? $t0 : null, 'last' => $last,
            'launched' => $act !== [] && $t0 > $data['first'],
            'ageDays' => $act !== [] ? $last - $t0 + 1 : 0, 'activeDays' => $before['n'] + count($actAfter),
            'stopped' => $last !== null && $last < $data['last'] - 2,
            'impr' => self::sum($actAfter, 'impr', $before['impr']),
            'clicks' => self::sum($actAfter, 'clicks', $before['clicks']),
            'spend' => self::sum($actAfter, 'spend', $before['spend']),
            'conv' => self::sum($actAfter, 'conv', $before['conv']),
            'spend7' => self::sum($r7, 'spend'), 'impr7' => self::sum($r7, 'impr'),
            'clicks7' => self::sum($r7, 'clicks'), 'conv7' => self::sum($r7, 'conv'),
            'status' => 'thin', 'why' => null, 'hasConv' => $hasConv,
            'mixChange' => $mixNow !== null && $mixThen !== null ? $mixNow / $mixThen - 1 : null,
            'crossIn' => null, 'crossLo' => null, 'crossHi' => null, 'crossDate' => null,
            'stepDrop' => null, 'stepDay' => null, 'launchFell' => null, 'overSure' => false,
        ];
        $early = array_slice($act, 0, 3);
        $o['early'] = $early;
        $eI = self::sum($early, 'impr');
        $o['launchCtr'] = $eI > 0 ? self::sum($early, 'clicks') / $eI : null;
        $o['ctr7'] = $o['impr7'] > 0 ? $o['clicks7'] / $o['impr7'] : null;
        $o['cpm7'] = $hasSpend && $o['impr7'] > 0 ? $o['spend7'] / $o['impr7'] * 1000 : null;
        $o['cpa7'] = $hasSpend && $hasConv && $convS7 > 0 ? $spendS7 / $convS7 : null;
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
        $f = self::fitDecay($win, self::HALF_LIFE, $drift, $prior);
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
        // The whole rate's trend, the account's movement in it: what the
        // cost per sale follows, so the crossing is read from it.
        $o['rateWeek'] = exp(7 * $f['b']) - 1;
        $o['ratePDown'] = self::tCdf(fdiv(-$f['b'], $f['se']), $f['df']);
        $o['falling'] = $o['ratePDown'] >= 0.9 && $o['rateWeek'] <= -0.05;
        $o['drop'] = $o['launchCtr'] ? 1 - $o['ctrNow'] / $o['launchCtr'] : null;
        $step = self::stepDown($win, $o['launchCtr']);
        if ($step !== null) {
            ['drop' => $o['stepDrop'], 'day' => $o['stepDay']] = $step;
        } else {
            $o['launchFell'] = self::launchFall($early, array_slice($win, -7), $f['phi']);
        }
        // The sale rate per event, pulled toward the account's with five
        // sales' worth of weight.
        $o['cvr'] = $pooledCvr
            ? (self::sum($after($sold), 'conv', $before['conv']) + 5)
                / (self::sum($after($sold), 'clicks', $before['clicks']) + 5 / $pooledCvr)
            : null;
        if ($o['cvr'] !== null && $pooledRate !== null) {
            // The events are the sales: a sale per event pulls toward nothing, so the rate is pulled toward the
            // account's sales per exposure instead, as the ratio of its level so pulled to its own.
            $e = self::sum($after($sold), 'clicks', $before['clicks']);
            $x = self::sum($after($sold), 'impr', $before['impr']);
            $o['cvr'] = $e > 0 && $x > 0 ? (($e + 5) / ($x + 5 / $pooledRate)) / ($e / $x) : 1.0;
        }
        $o['cpaNow'] = $o['cpm7'] !== null && $o['cvr'] ? fdiv($o['cpm7'], 1000 * $o['ctrNow'] * $o['cvr']) : null;
        if ($o['cpaNow'] !== null && $target) {
            if ($o['cpaNow'] >= $target) {
                $o['crossIn'] = 0;
                // Surely over: even its last 7 days' sales at their high end
                // (95%, spread as its fit read it) would cost more than the
                // target. One sale more or less at a few a day crosses it.
                $high = ($convS7 + 0.5) * exp(1.6449 * sqrt($f['phi'] / ($convS7 + 0.5)));
                $o['overSure'] = $spendS7 > $target * $high;
            } elseif ($o['falling']) {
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
        $o['status'] = 'holding';

        return $o;
    }

    /**
     * The window's rate split where two flat levels fit it best (each at
     * least STEP_DAYS days, the days' shared offsets taken out), when the
     * later level is surely (95%, its spread above Poisson read from the
     * split) at most STEP_FACTOR of the earlier one and of the launch rate:
     * how far it stepped down, and the first day of the lower level. A
     * decay fitted through a step reads the flat level after it as no
     * trend, and the drop from launch through the fitted curve as smaller
     * than it is, so the worse the drop, the less it was flagged.
     *
     * @param list<array<string, int|float>> $win
     * @param float $slopeFrom the day the launch rate is carried forward from at $slope
     * @return ?array{drop: float, day: int}
     */
    public static function stepDown(
        array $win,
        ?float $launchCtr,
        float $slope = 0.0,
        float $slopeVar = 0.0,
        float $slopeFrom = 0.0
    ): ?array {
        $n = count($win);
        if ($n < 2 * self::STEP_DAYS) {
            return null;
        }
        $e = $x = [];
        $pe = $px = $pi = [0.0];
        foreach ($win as $k => $r) {
            $e[$k] = (float) $r['clicks'];
            $x[$k] = $r['impr'] * exp(($r['off'] ?? 0.0) + $slope * ($r['d'] - $win[0]['d']));
            $pe[$k + 1] = $pe[$k] + $e[$k];
            $px[$k + 1] = $px[$k] + $x[$k];
            $pi[$k + 1] = $pi[$k] + $r['impr'];
        }
        $ll = static fn (float $ev, float $ex): float => $ev > 0 ? $ev * log($ev / $ex) : 0.0;
        $best = null;
        $bestLl = -INF;
        for ($k = self::STEP_DAYS; $k <= $n - self::STEP_DAYS; $k++) {
            $eb = $pe[$k];
            $xb = $px[$k];
            $ea = $pe[$n] - $eb;
            $xa = $px[$n] - $xb;
            if (!($xb > 0 && $xa > 0)) {
                continue;
            }
            $l = $ll($eb, $xb) + $ll($ea, $xa);
            if ($l > $bestLl) {
                $bestLl = $l;
                $best = $k;
            }
        }
        if ($best === null || !($pe[$best] > 0)) {
            return null;
        }
        $eb = $pe[$best];
        $xb = $px[$best];
        $ea = $pe[$n] - $eb;
        $xa = $px[$n] - $xb;
        $chi = 0.0;
        foreach ($e as $k => $ev) {
            $mu = $x[$k] * ($k < $best ? $eb / $xb : $ea / $xa);
            if ($mu > 0) {
                $chi += ($ev - $mu) ** 2 / $mu;
            }
        }
        $phi = max(1.0, $chi / ($n - 2));
        $dAfter = $dBefore = 0.0;
        foreach ($win as $k => $r) {
            if ($k < $best) {
                $dBefore += $r['d'] / $best;
            } else {
                $dAfter += $r['d'] / ($n - $best);
            }
        }
        $ratio = (($ea + 0.5) / $xa) / (($eb + 0.5) / $xb);
        $se = sqrt($phi * (1 / ($ea + 0.5) + 1 / ($eb + 0.5)) + $slopeVar * ($dAfter - $dBefore) ** 2);
        if (!(log($ratio) + 1.6449 * $se <= log(self::STEP_FACTOR))) {
            return null;
        }
        $after = $ea / ($pi[$n] - $pi[$best]);
        if ($launchCtr !== null && !($after <= self::STEP_FACTOR * $launchCtr * exp($slope * ($dAfter - $slopeFrom)))) {
            return null;
        }

        return ['drop' => 1 - ($ea / $xa) / ($eb / $xb), 'day' => (int) $win[$best]['d']];
    }

    /**
     * A step down or a fall from launch read on the ad's own rate: the
     * account's slope (and its variance) taken out over the trend window it
     * was measured on, never stretched back to a launch before it, so an
     * account sliding as a whole does not read as each of its ads worn out.
     *
     * @param array<string, mixed> $o readAd()'s answer, fitted
     * @param array{b: float, v: float} $account
     */
    private static function wornOnItsOwn(array &$o, array $account): void
    {
        $early = $o['early'];
        $recent = array_slice($o['win'], -7);
        $day = static fn (array $rows): float => array_sum(array_column($rows, 'd')) / max(1, count($rows));
        // The account's slope is only known over the window; before it, its path is not.
        $from = max($day($early), (float) $o['win'][0]['d']);
        $o['stepDrop'] = $o['stepDay'] = $o['launchFell'] = null;
        $step = self::stepDown($o['win'], $o['launchCtr'], $account['b'], $account['v'], $from);
        if ($step !== null) {
            ['drop' => $o['stepDrop'], 'day' => $o['stepDay']] = $step;

            return;
        }
        $gap = $day($recent) - $from;
        $o['launchFell'] = self::launchFall(
            $early,
            $recent,
            $o['fit']['phi'],
            $account['b'] * $gap,
            $account['v'] * $gap * $gap
        );
    }

    /**
     * How far the last 7 days read fell from the first 3 days the ad ran,
     * when it is surely (95%, its spread above Poisson as its fit read it)
     * to half or less: a fall from a launch before the window, or one no
     * single step inside it describes. Null when the two overlap.
     *
     * @param list<array<string, int|float>> $early
     * @param list<array<string, int|float>> $recent
     */
    public static function launchFall(
        array $early,
        array $recent,
        float $phi,
        float $shift = 0.0,
        float $shiftVar = 0.0
    ): ?float {
        if ($early === [] || $recent === [] || $recent[0]['d'] <= $early[count($early) - 1]['d']) {
            return null;
        }
        $el = self::sum($early, 'clicks');
        $nl = self::sum($early, 'impr');
        $er = self::sum($recent, 'clicks');
        $nr = self::sum($recent, 'impr');
        if (!($el > 0 && $nl > 0 && $nr > 0)) {
            return null;
        }
        $ratio = (($er + 0.5) / $nr) / (($el + 0.5) / $nl) * exp(-$shift);
        $se = sqrt(max(1.0, $phi) * (1 / ($er + 0.5) + 1 / ($el + 0.5)) + $shiftVar);
        if (!(log($ratio) + 1.6449 * $se <= log(self::STEP_FACTOR))) {
            return null;
        }

        return 1 - ($er / $nr) / ($el / $nl) * exp(-$shift);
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
        if (
            $restEvents > 0 && $restExposures > 0
            && $peak['clicks'] / $peak['impr'] < 5 * $restEvents / $restExposures
        ) {
            return null;
        }

        return (float) $peak['clicks'];
    }

    /**
     * Quasi-Poisson regression of events on day with log(exposures) as the
     * offset: log E[events] = log(exposures) + off + a + b (t - tc), off
     * being a row's own fixed offset (0 when it has none). The variance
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
     * @param list<array<string, int|float>> $rows each with t, impr and clicks, and optionally off
     * @param array{phi?: float, phiWeight?: float} $prior an account's dispersion, pooled in as phiWeight
     *   days' worth of weight (which the degrees of freedom gain)
     * @return ?array{a: float, b: float, se: float, tc: float, phi: float, n: int, df: float}
     */
    public static function fitDecay(array $rows, float $halfLife = 0.0, float $drift = 0.0, array $prior = []): ?array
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
                $mu = $row['impr'] * exp(($row['off'] ?? 0.0) + $a + $b * $x);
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
            $mu = $row['impr'] * exp(($row['off'] ?? 0.0) + $a + $b * $x);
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
        // The account's dispersion, as that many days' worth of weight.
        $pw = $prior['phiWeight'] ?? 0.0;
        if ($pw > 0) {
            $disp = (max(0.0, $df) * $disp + $pw * $prior['phi']) / (max(0.0, $df) + $pw);
            $df += $pw;
        }
        $phi = max(1.0, $disp);
        $share = $disp > 1 ? 1 - 1 / $disp : 0.0;
        $widen = 1 + $share * ((1 + $drift) / (1 - $drift) - 1);
        // The slope's variance, J^-1 M J^-1: s0 / det when every weight is 1.
        $var = $det > 0 ? max(0.0, ($s1 * $s1 * $m0 - 2 * $s1 * $s0 * $m1 + $s0 * $s0 * $m2) / ($det * $det)) : INF;
        $se = $det > 0 ? sqrt($var * $phi * $widen) : INF;

        return ['a' => $a, 'b' => $b, 'se' => $se, 'tc' => $tc, 'phi' => $phi, 'n' => $n, 'df' => max(1.0, $df)];
    }

    /**
     * The account's rate by hour of the day, as a share of its rate over
     * all hours (1 = average): each hour's events over its exposures, drawn
     * toward the average by HOUR_PRIOR events, so an hour with little
     * traffic stays near 1. Null when nothing was shown or nothing happened.
     *
     * @param array<int, array{0: int|float, 1: int|float}> $byHour hour 0..23 => [exposures, events]
     * @return array<int, float>|null hour 0..23 => share
     */
    public static function hourProfile(array $byHour): ?array
    {
        $n = $e = 0.0;
        foreach ($byHour as $h => [$exposures, $events]) {
            if (!is_int($h) || $h < 0 || $h > 23 || $exposures < 0 || $events < 0) {
                throw new \InvalidArgumentException("Not an hour's exposures and events: hour $h");
            }
            $n += $exposures;
            $e += $events;
        }
        if ($n <= 0 || $e <= 0) {
            return null;
        }
        $rate = $e / $n;
        $profile = [];
        for ($h = 0; $h < 24; $h++) {
            [$exposures, $events] = $byHour[$h] ?? [0, 0];
            $profile[$h] = ($events + self::HOUR_PRIOR) / ($exposures + self::HOUR_PRIOR / $rate) / $rate;
        }

        return $profile;
    }

    /**
     * The rate a run of days' hours predict, over their impressions: null when none has a mix.
     *
     * @param iterable<array<string, mixed>> $rows
     */
    private static function mixOf(iterable $rows): ?float
    {
        $w = $n = 0.0;
        foreach ($rows as $r) {
            if (($r['mix'] ?? 0) > 0) {
                $w += $r['impr'] * $r['mix'];
                $n += $r['impr'];
            }
        }

        return $n > 0 ? $w / $n : null;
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
                $mu = $row['impr'] * exp($row['off'] + $f['a'] + $f['b'] * ($row['t'] - $f['tc']));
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
     * The account's weekday cycle, as an offset on every ad's log rate by
     * weekday (day number mod 7): each day's departure of the fitted ads from
     * their trends (weighted by how little noise of its own each carries),
     * averaged over the days of each weekday, and drawn toward none by how
     * much the weekdays differ beyond what those days' spread explains.
     * Empty with fewer than two ads read (one ad's own weekdays cannot be
     * told from its noise) or fewer than two of each weekday.
     *
     * @param list<array<string, mixed>> $ads readAd()'s answers
     * @return array<int, float>
     */
    private static function weekdays(array $ads): array
    {
        $num = $den = [];
        $read = 0;
        foreach ($ads as $ad) {
            if (!isset($ad['fit'])) {
                continue;
            }
            $f = $ad['fit'];
            $r = [];
            foreach ($ad['win'] as $row) {
                $mu = $row['impr'] * exp($row['off'] + $f['a'] + $f['b'] * ($row['t'] - $f['tc']));
                $r[$row['d']] = log(($row['clicks'] + 0.5) / ($mu + 0.5));
            }
            $n = count($r);
            if ($n < 7) {
                continue;
            }
            $m = array_sum($r) / $n;
            $v = 0.0;
            foreach ($r as $x) {
                $v += ($x - $m) ** 2;
            }
            $w = 1 / max($v / ($n - 1), 1e-4);
            $read++;
            foreach ($r as $d => $x) {
                $num[$d] = ($num[$d] ?? 0.0) + $w * ($x - $m);
                $den[$d] = ($den[$d] ?? 0.0) + $w;
            }
        }
        if ($read < 2) {
            return [];
        }
        $by = [];
        foreach ($num as $d => $x) {
            $by[$d % 7][] = $x / $den[$d];
        }
        if (count($by) < 7) {
            return [];
        }
        $mean = [];
        $ss = 0.0;
        $df = 0;
        foreach ($by as $k => $xs) {
            if (count($xs) < 2) {
                return [];
            }
            $mean[$k] = array_sum($xs) / count($xs);
            foreach ($xs as $x) {
                $ss += ($x - $mean[$k]) ** 2;
            }
            $df += count($xs) - 1;
        }
        $s2 = $ss / $df;
        $grand = array_sum($mean) / 7;
        $between = 0.0;
        $noise = 0.0;
        foreach ($mean as $k => $m) {
            $between += ($m - $grand) ** 2;
            $noise += $s2 / count($by[$k]);
        }
        $tau2 = max(0.0, $between / 6 - $noise / 7);
        if ($tau2 <= 0) {
            return [];
        }
        $out = [];
        foreach ($mean as $k => $m) {
            $out[$k] = $tau2 / ($tau2 + $s2 / count($by[$k])) * ($m - $grand);
        }
        $c = array_sum($out) / 7;
        foreach ($out as $k => $x) {
            $out[$k] = $x - $c;
        }

        return $out;
    }

    /**
     * The swing all ads shared on each day (a weekend, a holiday, a slow day
     * on the platform), as an offset on each ad's log rate: the other fitted
     * ads' departures from their trends that day, each weighted by how little
     * noise of its own it carries, and shrunk by how much of their swings the
     * ads share (the average covariance of two ads' departures over the days
     * both ran, at least five). A straight-line drift in an ad's offsets is
     * left out of them: a slide the whole account shares stays in each ad's
     * trend, for accountSlope() to weigh. No offsets when the ads share
     * nothing, or fewer than two are fitted.
     *
     * @param list<array<string, mixed>> $ads readAd()'s answers, read without offsets
     * @return array<int, array<int, float>> each fitted ad's offset by day, by the ad's key
     */
    private static function sharedDays(array $ads): array
    {
        $res = [];
        foreach ($ads as $i => $ad) {
            if (!isset($ad['fit'])) {
                continue;
            }
            $f = $ad['fit'];
            foreach ($ad['win'] as $row) {
                $mu = $row['impr'] * exp($row['off'] + $f['a'] + $f['b'] * ($row['t'] - $f['tc']));
                $res[$i][$row['d']] = log(($row['clicks'] + 0.5) / ($mu + 0.5));
            }
        }
        if (count($res) < 2) {
            return [];
        }
        $var = [];
        foreach ($res as $i => $r) {
            $m = array_sum($r) / count($r);
            $v = 0.0;
            foreach ($r as $x) {
                $v += ($x - $m) ** 2;
            }
            $var[$i] = $v / max(1, count($r) - 2);
        }
        $cs = $cw = 0.0;
        $keys = array_keys($res);
        foreach ($keys as $x => $i) {
            foreach ($keys as $y => $j) {
                if ($y <= $x) {
                    continue;
                }
                $both = array_intersect_key($res[$i], $res[$j]);
                $n = count($both);
                if ($n < 5) {
                    continue;
                }
                $mi = $mj = 0.0;
                foreach ($both as $d => $_) {
                    $mi += $res[$i][$d];
                    $mj += $res[$j][$d];
                }
                $mi /= $n;
                $mj /= $n;
                $c = 0.0;
                foreach ($both as $d => $_) {
                    $c += ($res[$i][$d] - $mi) * ($res[$j][$d] - $mj);
                }
                $cs += $c;
                $cw += $n - 1;
            }
        }
        $shared = $cw > 0 ? max(0.0, $cs / $cw) : 0.0;
        if ($shared <= 0) {
            return [];
        }
        // Each ad's own noise: what its departures vary by beyond the shared swing.
        $own = [];
        foreach ($var as $i => $v) {
            $own[$i] = max(0.25 * $v, $v - $shared, 1e-4);
        }
        $offs = [];
        foreach ($res as $i => $r) {
            $o = [];
            foreach ($r as $d => $_) {
                $num = $den = 0.0;
                foreach ($res as $j => $rj) {
                    if ($j === $i || !isset($rj[$d])) {
                        continue;
                    }
                    $num += $rj[$d] / $own[$j];
                    $den += 1 / $own[$j];
                }
                $o[$d] = $den > 0 ? $shared / ($shared + 1 / $den) * ($num / $den) : 0.0;
            }
            // Its straight-line drift, by least squares over its days (counted from its first).
            $d0 = array_key_first($o);
            $n = count($o);
            $sx = $sy = $sxx = $sxy = 0.0;
            foreach ($o as $d => $v) {
                $t = $d - $d0;
                $sx += $t;
                $sy += $v;
                $sxx += $t * $t;
                $sxy += $t * $v;
            }
            $det = $n * $sxx - $sx * $sx;
            $q = $det > 0 ? ($n * $sxy - $sx * $sy) / $det : 0.0;
            $p = ($sy - $q * $sx) / $n;
            foreach ($o as $d => $v) {
                $o[$d] = $v - $p - $q * ($d - $d0);
            }
            $offs[$i] = $o;
        }

        return $offs;
    }

    /**
     * The account's slope, read from every fitted ad's trend at once. Most
     * of the time an account is not moving: the prior is 80% no change, 20%
     * a slope around it (normal, sd 0.02 a day, on a grid of 0.001 from -0.08
     * to 0.04). Each ad's trend is the account's plus its own, half the time
     * none of its own (normal about the account's, its error and 0.003 a day
     * besides), half the time some (wear up to halving in a week, four times
     * as likely as a rise of up to 30% a week, each blurred by its error).
     * An account whose ads mostly fall together reads as falling; one ad
     * wearing out does not move it.
     *
     * @param list<array<string, mixed>> $ads
     * @param list<int> $mature the fitted ads' keys
     * @return array{b: float, v: float} the slope's posterior mean and variance (both 0 with no fitted ad)
     */
    private static function accountSlope(array $ads, array $mature): array
    {
        if ($mature === []) {
            return ['b' => 0.0, 'v' => 0.0];
        }
        $still = 0.8;
        $sd = 0.02;
        $tau = 0.003;
        $lo = log(0.5) / 7;
        $hi = log(1.3) / 7;
        $own = static function (float $w, float $s) use ($lo, $hi): float {
            $down = (self::normCdf((0 - $w) / $s) - self::normCdf(($lo - $w) / $s)) / -$lo;
            $up = (self::normCdf(($hi - $w) / $s) - self::normCdf((0 - $w) / $s)) / $hi;

            return 0.8 * $down + 0.2 * $up;
        };
        $lik = static function (float $c) use ($ads, $mature, $own, $tau): float {
            $l = 0.0;
            foreach ($mature as $j) {
                $b = $ads[$j]['fit']['b'];
                $s = $ads[$j]['fit']['se'];
                $v = $s * $s + $tau * $tau;
                $none = exp(-0.5 * ($b - $c) ** 2 / $v) / sqrt(2 * M_PI * $v);
                $l += log(0.5 * $none + 0.5 * $own($b - $c, $s) + 1e-300);
            }

            return $l;
        };
        $l0 = $lik(0.0);
        $mx = $l0;
        $grid = [];
        for ($c = -0.08; $c <= 0.04001; $c += 0.001) {
            $grid[] = [$c, $lik($c)];
            $mx = max($mx, $grid[count($grid) - 1][1]);
        }
        $tot = $still * exp($l0 - $mx);
        $m1 = $m2 = 0.0;
        foreach ($grid as [$c, $l]) {
            $w = (1 - $still) * 0.001 * exp(-0.5 * $c * $c / ($sd * $sd)) / ($sd * sqrt(2 * M_PI)) * exp($l - $mx);
            $tot += $w;
            $m1 += $w * $c;
            $m2 += $w * $c * $c;
        }
        $b = $m1 / $tot;

        return ['b' => $b, 'v' => max(0.0, $m2 / $tot - $b * $b)];
    }

    /**
     * An ad's own slope now, averaged over the shapes wear takes (Bayesian
     * model averaging): flat (no wear; it adds no chance of falling), a
     * straight line, flat until a day and falling after it for at least
     * three days, and falling then easing off (at 3%, 6%, 10%, 15% or 20% a
     * day). The account's slope ($slopeOff, with its variance $slopeVar) is
     * taken out first.
     *
     * Each shape weighs its quasi-Poisson fit against a slope prior of
     * N(0, 0.03^2) a day (Laplace), with prior weights flat 1, line 4,
     * falling-from-a-day 1 and easing 4, each split over its days or rates.
     * The dispersion is read from the best-fitting shape (a level that steps
     * down and stays is among those read, weighing nothing) and widened by
     * $drift as fitDecay() widens it.
     *
     * @param list<array<string, int|float>> $win the ad's window: d, impr, clicks and off
     * @param array{tau?: float, phi?: float, phiWeight?: float} $learned the account's prior (prior()):
     *   the slope prior's sd a day in place of 0.03, and a dispersion pooled in as phiWeight days' worth
     * @return ?array{b: float, se: float, pDown: float} the slope's posterior mean, its sd,
     *   and its chance of being below 0
     */
    public static function shapeFit(
        array $win,
        float $drift,
        float $slopeOff = 0.0,
        float $slopeVar = 0.0,
        array $learned = []
    ): ?array
    {
        $n = count($win);
        if ($n < 5) {
            return null;
        }
        $d0 = $win[0]['d'];
        $dl = $win[$n - 1]['d'];
        $dn = $dl - $d0;
        $rows = [];
        $y = $e = 0.0;
        foreach ($win as $r) {
            $off = ($r['off'] ?? 0.0) + $slopeOff * ($r['d'] - $dl);
            $rows[] = ['tt' => $r['d'] - $d0, 'impr' => $r['impr'], 'clicks' => $r['clicks'], 'off' => $off];
            $y += $r['clicks'];
            $e += $r['impr'] * exp($off);
        }
        if ($y <= 0) {
            return null;
        }
        $a0 = log($y / $e);
        $flat = 0.0;
        foreach ($rows as $r) {
            $flat += self::devianceOf($r['clicks'], $r['impr'] * exp($r['off'] + $a0));
        }
        $models = [['fam' => 'flat', 'D' => $flat]];
        $lin = self::shapeOne($rows, static fn (int|float $t): float => (float) $t);
        if ($lin === null) {
            return null;
        }
        $models[] = ['fam' => 'lin', 'cf' => 1.0] + $lin;
        for ($k = 1; $k <= $dn - 3; $k++) {
            $h = self::shapeOne($rows, static fn (int|float $t): float => (float) max(0, $t - $k));
            if ($h !== null) {
                $models[] = ['fam' => 'hinge', 'cf' => 1.0] + $h;
            }
        }
        for ($k = 3; $k <= $dn - 6; $k++) {
            $h = self::shapeOne($rows, static fn (int|float $t): float => (float) min($t, $k));
            if ($h !== null) {
                $models[] = ['fam' => 'level'] + $h;
            }
        }
        foreach ([0.03, 0.06, 0.1, 0.15, 0.2] as $kd) {
            $h = self::shapeOne($rows, static fn (int|float $t): float => (1 - exp(-$kd * $t)) / $kd);
            if ($h !== null) {
                // The slope now is the fitted one eased by the days since the start.
                $models[] = ['fam' => 'decel', 'cf' => exp(-$kd * $dn)] + $h;
            }
        }
        $best = null;
        foreach ($models as $m) {
            if ($m['fam'] !== 'flat' && ($best === null || $m['D'] < $best['D'])) {
                $best = $m;
            }
        }
        $pw = $learned['phiWeight'] ?? 0.0;
        $phi = $pw > 0
            ? max(1.0, ($best['chi'] + $pw * $learned['phi']) / (max(1, $n - 3) + $pw))
            : max(1.0, $best['chi'] / max(1, $n - 3));
        $share = 1 - 1 / $phi;
        $phiW = $phi * (1 + $share * ((1 + $drift) / (1 - $drift) - 1));
        $prior = ['flat' => 1.0, 'lin' => 4.0, 'hinge' => 1.0, 'decel' => 4.0];
        $count = [];
        foreach ($models as $m) {
            $count[$m['fam']] = ($count[$m['fam']] ?? 0) + 1;
        }
        $tau2 = ($learned['tau'] ?? 0.03) ** 2;
        $lw = [];
        $mx = -INF;
        foreach ($models as $i => $m) {
            if (!isset($prior[$m['fam']])) {
                continue;
            }
            $l = -$m['D'] / (2 * $phiW) + log($prior[$m['fam']] / $count[$m['fam']]);
            if ($m['fam'] !== 'flat') {
                $v = $m['v'] * $phiW;
                $l += -0.5 * $m['b'] ** 2 / ($v + $tau2) + 0.5 * log($v / ($v + $tau2));
            }
            $lw[$i] = $l;
            $mx = max($mx, $l);
        }
        $w = $mean = $m2 = $pd = 0.0;
        foreach ($lw as $i => $l) {
            $m = $models[$i];
            $wi = exp($l - $mx);
            $w += $wi;
            if ($m['fam'] === 'flat') {
                continue;
            }
            $v = $m['v'] * $phiW;
            $pm = $m['cf'] * $m['b'] * $tau2 / ($tau2 + $v);
            $pv = $m['cf'] * $m['cf'] * $v * $tau2 / ($tau2 + $v) + $slopeVar;
            $mean += $wi * $pm;
            $m2 += $wi * ($pv + $pm * $pm);
            $pd += $wi * self::tCdf((0 - $pm) / sqrt($pv), max(1, $n - 3));
        }
        $mean /= $w;

        return ['b' => $mean, 'se' => sqrt(max(0.0, $m2 / $w - $mean * $mean)), 'pDown' => $pd / $w];
    }

    /**
     * One shape for shapeFit(): the rows' log rate fitted on $g(day), unweighted.
     *
     * @param list<array<string, int|float>> $rows tt, impr, clicks and off
     * @param callable(int|float): float $g
     * @return ?array{b: float, v: float, D: float, chi: float} the slope, its variance
     *   before dispersion, the deviance and Pearson's chi-square
     */
    private static function shapeOne(array $rows, callable $g): ?array
    {
        $at = [];
        foreach ($rows as $r) {
            $at[] = ['t' => $g($r['tt']), 'impr' => $r['impr'], 'clicks' => $r['clicks'], 'off' => $r['off']];
        }
        $f = self::fitDecay($at);
        if ($f === null) {
            return null;
        }
        $dev = $chi = $s0 = $s1 = $s2 = 0.0;
        foreach ($at as $r) {
            $x = $r['t'] - $f['tc'];
            $m = $r['impr'] * exp($r['off'] + $f['a'] + $f['b'] * $x);
            $dev += self::devianceOf($r['clicks'], $m);
            $chi += ($r['clicks'] - $m) ** 2 / max($m, 1e-9);
            $s0 += $m;
            $s1 += $m * $x;
            $s2 += $m * $x * $x;
        }
        $det = $s0 * $s2 - $s1 * $s1;

        return ['b' => $f['b'], 'v' => $det > 0 ? $s0 / $det : INF, 'D' => $dev, 'chi' => $chi];
    }

    /** One count's Poisson deviance against its expectation. */
    private static function devianceOf(float|int $y, float $mu): float
    {
        $m = max($mu, 1e-12);

        return 2 * (($y > 0 ? $y * log($y / $m) : 0.0) - ($y - $m));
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
    private static function sum(array $rows, string $key, float $from = 0.0): float
    {
        $s = $from;
        foreach ($rows as $r) {
            $s += $r[$key] ?? 0;
        }

        return $s;
    }
}
