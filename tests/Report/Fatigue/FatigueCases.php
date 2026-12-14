<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue;

/**
 * Days of ads the fatigue tests share: whole numbers drawn from a seeded
 * generator of their own (no mt_rand, whose sequence PHP versions have
 * changed), so the JavaScript engine and the app read the very same figures.
 */
final class FatigueCases
{
    /** [t, degrees of freedom] pairs the parity test asks tCdf() about directly. */
    public const array PROBES = [
        [-1.5, 10], [0.0, 3], [2.2, 1], [-0.3, 12], [1.9, 40], [-2.6, 250], [3.0, 7], [-4.5, 2],
    ];

    /** The first day of every case: 2026-11-01 as days since 1970-01-01. */
    public const int FIRST = 20393;

    /**
     * @return list<array{data: array<string, mixed>, options: array<string, mixed>}>
     */
    public static function all(): array
    {
        $rng = new FatigueRandom(20261206);
        $mixed = [
            self::ad($rng, 'Worn hero video', 28, 0, 40000, 0.030, -0.06, 0.0025, 0.4),
            self::ad($rng, 'Wearing carousel', 28, 0, 25000, 0.020, -0.025, 0.0020, 0.4),
            self::ad($rng, 'Holding static', 28, 0, 30000, 0.015, 0.0, 0.0030, 0.35),
            self::ad($rng, 'Rising UGC', 28, 10, 20000, 0.012, 0.03, 0.0030, 0.35),
            self::ad($rng, 'New test', 28, 25, 3000, 0.010, 0.0, 0.0020, 0.3),
            self::ad($rng, 'Paused banner', 28, 0, 15000, 0.012, -0.02, 0.0020, 0.3, 0.15, 6),
            self::ad($rng, 'Tiny audience', 28, 0, 300, 0.01, 0.0, 0.0, 0.3),
        ];
        $falling = [];
        foreach (['A', 'B', 'C', 'D'] as $k => $name) {
            $falling[] = self::ad(
                $rng,
                "Seasonal $name",
                21,
                0,
                20000 + 4000 * $k,
                0.02 + 0.002 * $k,
                -0.03 - 0.004 * $k,
                0.0025,
                0.5
            );
        }
        $falling[] = self::ad($rng, 'Seasonal fast', 21, 0, 22000, 0.025, -0.09, 0.0025, 0.5);
        $noisy = [
            self::ad($rng, 'Noisy one', 30, 0, 18000, 0.02, -0.02, 0.002, 0.4, 0.5),
            self::ad($rng, 'Noisy two', 30, 0, 18000, 0.02, 0.01, 0.002, 0.4, 0.5),
            self::ad($rng, 'Over target already', 30, 0, 18000, 0.004, -0.005, 0.0005, 0.6),
        ];

        $fading = [
            self::ad($rng, 'Slow fade', 28, 7, 30000, 0.02, -0.01, 0.003, 0.3, 0.04),
            self::ad($rng, 'Steady', 28, 0, 30000, 0.02, 0.0, 0.003, 0.3, 0.04),
            self::ad($rng, 'Climbing', 28, 0, 30000, 0.02, 0.012, 0.003, 0.3, 0.04),
        ];

        // A newer ad wearing beside two steady ones: falling on its own on
        // two days running, but not yet 30% down or over the target.
        $fresh = new FatigueRandom(20261207);
        $wearing = [
            self::ad($fresh, 'Fresh wear', 28, 14, 30000, 0.02, -0.025, 0.003, 0.3, 0.1),
            self::ad($fresh, 'Steady one', 28, 0, 30000, 0.02, 0.0, 0.003, 0.3, 0.1),
            self::ad($fresh, 'Steady two', 28, 0, 25000, 0.018, 0.0, 0.003, 0.3, 0.1),
        ];

        return [
            ['data' => self::data($fading, true, true), 'options' => ['target' => 90.0]],
            ['data' => self::data($fading, false, false), 'options' => ['lead' => 4]],
            ['data' => self::data($fading, true, true), 'options' => ['target' => 200.0, 'lead' => 70]],
            ['data' => self::data($mixed, true, true), 'options' => []],
            ['data' => self::data($mixed, true, true), 'options' => ['target' => 40.0, 'lead' => 9]],
            ['data' => self::data($mixed, false, false), 'options' => ['lead' => 0]],
            ['data' => self::data($mixed, true, false), 'options' => []],
            ['data' => self::data($falling, true, true), 'options' => []],
            ['data' => self::data($noisy, true, true), 'options' => ['target' => 25.0]],
            ['data' => self::data([$mixed[0]], true, true), 'options' => ['target' => 1000.0, 'lead' => 3]],
            ['data' => self::data(self::uneven(), true, true), 'options' => []],
            ['data' => ['has_spend' => true] + self::data($fading, false, true), 'options' => []],
            ['data' => self::data($wearing, true, true), 'options' => []],
            ['data' => self::data(self::withRevenue($mixed, 55.0), true, true), 'options' => []],
            ['data' => self::data(self::withRevenue($mixed, 55.0), true, true), 'options' => ['target' => 40.0]],
            // A bar a learner moved: looser, stricter, and out of range (the defaults stand).
            ['data' => self::data($wearing, true, true), 'options' => ['fall' => ['chance' => 0.8, 'week' => -0.03]]],
            ['data' => self::data($mixed, true, true), 'options' => ['fall' => ['chance' => 0.99, 'week' => -0.15]]],
            ['data' => self::data($fading, true, true), 'options' => ['fall' => ['chance' => 1.5, 'week' => 0]]],
            // An account's own prior: a wider slope spread, its dispersion pooled into each ad's, a weekly cycle.
            ['data' => self::data($mixed, true, true), 'options' => ['prior' => [
                'tau' => 0.06, 'phi' => 3.5, 'phiWeight' => 10,
                'weekday' => [0.1, -0.05, 0.0, 0.08, -0.12, 0.02, -0.03],
            ]]],
            ['data' => self::data($wearing, true, true), 'options' => [
                'prior' => ['tau' => 0.012, 'phi' => 2.0, 'phiWeight' => 30],
                'fall' => ['chance' => 0.87, 'week' => -0.05],
            ]],
            ['data' => self::data($falling, true, true), 'options' => ['prior' => ['tau' => 9, 'weekday' => [1, 2]]]],
            // The newest two days still short of the sales to come, read with and without them left out.
            [
                'data' => $late = self::data(self::lateSales(self::withRevenue($mixed, 55.0), 2), true, true),
                'options' => [],
            ],
            ['data' => $late, 'options' => ['salesSettled' => $late['last'] - 2]],
            ['data' => $late, 'options' => ['salesSettled' => $late['last'] - 2, 'target' => 40.0]],
            [
                'data' => $lateWear = self::data(self::lateSales($wearing, 1), true, true),
                'options' => ['salesSettled' => $lateWear['last'] - 1],
            ],
            // A weekday cycle every ad shares, and an ad that stopped the day before the data ends.
            ['data' => self::data(self::weekly($wearing, 0.35), true, true), 'options' => []],
            ['data' => self::data(self::weekly($mixed, 0.2), true, true), 'options' => ['target' => 40.0]],
            [
                'data' => self::data([
                    self::ad(
                        new FatigueRandom(20261211),
                        'Stopped yesterday',
                        28,
                        0,
                        30000,
                        0.02,
                        -0.03,
                        0.003,
                        0.3,
                        0.1,
                        1
                    ),
                    ...$wearing,
                ], true, true),
                'options' => [],
            ],
            // The account's only fitted ad, stepping to 40% for its last 10 days.
            ['data' => self::data([self::alone(4, 0)], true, true), 'options' => []],
            // Hours read: one steady ad moved to hours that click 30% less, the others' hours wandering.
            [
                'data' => self::data(self::hours(new FatigueRandom(20261208), $wearing, 1, 20, 0.7), true, true),
                'options' => [],
            ],
            [
                'data' => self::data(self::hours(new FatigueRandom(20261209), $mixed, 2, 12, 1.25), true, true),
                'options' => [],
            ],
            // Rates that step down and stay down, and an ad past the target that is not falling.
            ['data' => self::data(self::stepped(), true, true), 'options' => []],
            ['data' => self::data(self::stepped(), true, true), 'options' => ['target' => 1000.0]],
            ['data' => self::data(self::stepped(), false, false), 'options' => []],
            ['data' => self::data(self::longer(), true, true), 'options' => []],
            ['data' => self::data(self::longer(), true, true), 'options' => ['target' => 1000.0]],
            // Long histories, most of whose days FatigueInput folds: gaps, a pause, an ad back for one day,
            // days with cost and no exposures, hours read, and sales still to come.
            [
                'data' => $long = self::data(self::longHistory(new FatigueRandom(20261212), 400), true, true),
                'options' => [],
            ],
            ['data' => $long, 'options' => ['salesSettled' => $long['last'] - 3, 'target' => 30.0, 'lead' => 8]],
            [
                'data' => self::data(self::longHistory(new FatigueRandom(20261213), 150), true, false),
                'options' => [],
            ],
            // One day without its hours: that ad is read by its days alone.
            [
                'data' => self::data(
                    self::withoutMix(self::hours(new FatigueRandom(20261210), $fading, 1, 18, 0.75), 2, 5),
                    true,
                    true
                ),
                'options' => [],
            ],
            // Read by a click's value: exposures are clicks, events are sales, its rate pulled toward the account's.
            ['data' => self::data(self::asSales($noisy), true, true), 'options' => ['events' => 'sales', 'target' => 25.0]],
            [
                'data' => $sales = self::data(self::asSales(self::withRevenue($mixed, 55.0)), true, true),
                'options' => ['events' => 'sales', 'salesSettled' => $sales['last'] - 2],
            ],
            // Hours read with an account's own weekly cycle and bar: both offsets in one fit.
            [
                'data' => self::data(self::hours(new FatigueRandom(20261211), $wearing, 1, 20, 0.7), true, true),
                'options' => [
                    'prior' => ['tau' => 0.03, 'phi' => 2.5, 'phiWeight' => 15,
                        'weekday' => [0.1, -0.05, 0.0, 0.08, -0.12, 0.02, -0.03]],
                    'fall' => ['chance' => 0.87, 'week' => -0.05],
                ],
            ],
        ];
    }

    /**
     * The same ads with every day's events scaled by a weekday cycle of size $size (log), the same for every ad.
     *
     * @param list<array{name: string, days: list<array<string, int|float>>}> $ads
     * @return list<array{name: string, days: list<array<string, int|float>>}>
     */
    public static function weekly(array $ads, float $size): array
    {
        $cycle = [0.9, 0.4, 0.1, -0.2, -0.5, -1.1, 0.4];
        foreach ($ads as $k => $ad) {
            foreach ($ad['days'] as $j => $r) {
                $ads[$k]['days'][$j]['clicks'] = (int) round($r['clicks'] * exp($size * $cycle[$r['d'] % 7]));
            }
        }

        return $ads;
    }

    /**
     * The same ads read by a click's value: each day's events become its exposures and its sales its events.
     *
     * @param list<array{name: string, days: list<array<string, int|float>>}> $ads
     * @return list<array{name: string, days: list<array<string, int|float>>}>
     */
    public static function asSales(array $ads): array
    {
        foreach ($ads as $i => $ad) {
            foreach ($ad['days'] as $j => $r) {
                $sales = (int) round($r['clicks'] * 0.08 + 0.5 * ($r['conv'] ?? 0));
                $ads[$i]['days'][$j]['impr'] = $r['clicks'];
                $ads[$i]['days'][$j]['clicks'] = $sales;
                $ads[$i]['days'][$j]['conv'] = $sales;
            }
        }

        return $ads;
    }

    /**
     * The same ads with no sales yet on each one's last $days days.
     *
     * @param list<array{name: string, days: list<array<string, int|float>>}> $ads
     * @return list<array{name: string, days: list<array<string, int|float>>}>
     */
    public static function lateSales(array $ads, int $days): array
    {
        foreach ($ads as $i => $ad) {
            $n = count($ad['days']);
            for ($j = max(0, $n - $days); $j < $n; $j++) {
                $ads[$i]['days'][$j]['conv'] = 0;
                $ads[$i]['days'][$j]['revenue'] = 0;
            }
        }

        return $ads;
    }

    /**
     * The same ads with the hours they showed at: each day's mix (the rate
     * its hours predict, 1 = the account's average) wanders by up to 10%, and
     * ad $moved moves to hours at $factor from its day $from on, its clicks
     * moving with them.
     *
     * @param list<array{name: string, days: list<array<string, int|float>>}> $ads
     * @return list<array{name: string, days: list<array<string, int|float>>}>
     */
    public static function hours(FatigueRandom $rng, array $ads, int $moved, int $from, float $factor): array
    {
        foreach ($ads as $i => $ad) {
            foreach ($ad['days'] as $j => $day) {
                $wander = 0.9 + 0.2 * $rng->next();
                $step = $i === $moved && $j >= $from ? $factor : 1.0;
                $ads[$i]['days'][$j]['mix'] = round($wander * $step, 6);
                $ads[$i]['days'][$j]['clicks'] = (int) round($day['clicks'] * $wander * $step);
            }
        }

        return $ads;
    }

    /**
     * The same ads with ad $ad's day $day missing its hours.
     *
     * @param list<array{name: string, days: list<array<string, int|float>>}> $ads
     * @return list<array{name: string, days: list<array<string, int|float>>}>
     */
    public static function withoutMix(array $ads, int $ad, int $day): array
    {
        unset($ads[$ad]['days'][$day]['mix']);

        return $ads;
    }

    /**
     * The same ads with each sale bringing in $perSale.
     *
     * @param list<array{name: string, days: list<array<string, int|float>>}> $ads
     * @return list<array{name: string, days: list<array<string, int|float>>}>
     */
    public static function withRevenue(array $ads, float $perSale): array
    {
        foreach ($ads as $i => $ad) {
            foreach ($ad['days'] as $j => $day) {
                $ads[$i]['days'][$j]['revenue'] = round(($day['conv'] ?? 0) * $perSale, 2);
            }
        }

        return $ads;
    }

    /**
     * Ads over 30 days whose sales step from 60 a day to a lower level and
     * stay there (15, 6 and 3 days from the end, to 1, 1, 3 and 30 a day),
     * one steady ad that costs more per sale than a sale brings in, and two
     * steady ads, each sale bringing in 40.
     *
     * @return list<array{name: string, days: list<array<string, int|float>>}>
     */
    public static function stepped(): array
    {
        $rng = new FatigueRandom(20261204);
        $ads = [
            'Collapsed mid-window' => [15, 60, 1, 500.0],
            'Collapsed 6 days ago' => [24, 60, 1, 500.0],
            'Collapsed 3 days ago' => [27, 60, 3, 500.0],
            'Halved' => [20, 60, 30, 500.0],
            'Over the target, flat' => [30, 10, 10, 500.0],
            'Steady one' => [30, 30, 30, 500.0],
            'Steady two' => [30, 36, 36, 600.0],
        ];
        $out = [];
        foreach ($ads as $name => [$at, $before, $after, $spend]) {
            $days = [];
            for ($t = 0; $t < 30; $t++) {
                $n = (int) round(($t < $at ? $before : $after) * (0.85 + 0.3 * $rng->next()));
                $days[] = [
                    'd' => self::FIRST + $t, 'impr' => 1000, 'clicks' => $n, 'spend' => $spend, 'conv' => $n,
                    'revenue' => 40.0 * $n,
                ];
            }
            $out[] = ['name' => $name, 'days' => $days];
        }

        return $out;
    }

    /**
     * An account's only ad, from day $launch to day 120: about 120 clicks
     * and 6 sales a day, stepping to 40% for its last 10 days.
     *
     * @return array{name: string, days: list<array<string, int|float>>}
     */
    public static function alone(int $seed, int $launch): array
    {
        $rng = new FatigueRandom(20261210 + $seed);
        $days = [];
        for ($t = $launch; $t < 120; $t++) {
            $level = $t < 110 ? 1.0 : 0.4;
            $sales = 0;
            for ($k = 0; $k < 60; $k++) {
                $sales += $rng->next() < 0.1 * $level ? 1 : 0;
            }
            $clicks = (int) round(120 * $level * (0.8 + 0.4 * $rng->next()));
            $days[] = ['d' => self::FIRST + $t, 'impr' => 4000, 'clicks' => $clicks, 'spend' => 40.0, 'conv' => $sales];
        }

        return ['name' => 'Alone', 'days' => $days];
    }

    /**
     * Ads over 40 days: one that fell from 60 sales a day to 2 on day 8,
     * before its last 28 days; one up from 20 a day at launch to 60 and
     * back to 22 from day 30 (a step from its high, not from its launch);
     * two steady ones.
     *
     * @return list<array{name: string, days: list<array<string, int|float>>}>
     */
    public static function longer(): array
    {
        $rng = new FatigueRandom(20261205);
        $levels = [
            'Fell before the window' => static fn (int $t): int => $t < 8 ? 60 : 2,
            'Back near launch' => static fn (int $t): int => $t < 3 ? 20 : ($t < 30 ? 60 : 22),
            'Steady one' => static fn (int $t): int => 30,
            'Steady two' => static fn (int $t): int => 34,
        ];
        $out = [];
        foreach ($levels as $name => $level) {
            $days = [];
            for ($t = 0; $t < 40; $t++) {
                $n = (int) round($level($t) * (0.85 + 0.3 * $rng->next()));
                $days[] = [
                    'd' => self::FIRST + $t, 'impr' => 1000, 'clicks' => $n, 'spend' => 300.0, 'conv' => $n,
                    'revenue' => 40.0 * $n,
                ];
            }
            $out[] = ['name' => $name, 'days' => $days];
        }

        return $out;
    }

    /**
     * Ads over $days days, in the shapes a long window holds: steady, fading,
     * paused for a stretch in the middle, back for its last day only after
     * months off, stopped a week before the end, launched late, fallen
     * before the last month, with days that cost and showed nothing, hours
     * read on some, and revenue that is no whole number.
     *
     * @return list<array{name: string, days: list<array<string, int|float>>}>
     */
    public static function longHistory(FatigueRandom $rng, int $days): array
    {
        $ads = [
            self::ad($rng, 'Long steady', $days, 0, 30000, 0.02, 0.0, 0.003, 0.3, 0.1),
            self::ad($rng, 'Long fade', $days, 0, 30000, 0.03, -0.004, 0.003, 0.3, 0.1),
            self::ad($rng, 'Paused mid-way', $days, 0, 25000, 0.02, 0.0, 0.003, 0.3, 0.1),
            self::ad($rng, 'Back for a day', $days, 0, 25000, 0.02, -0.002, 0.003, 0.3, 0.1),
            self::ad($rng, 'Stopped a week ago', $days, 0, 25000, 0.02, 0.0, 0.003, 0.3, 0.1, 7),
            self::ad($rng, 'Launched late', $days, $days - 40, 30000, 0.025, -0.02, 0.003, 0.3, 0.1),
            self::ad($rng, 'Fell early', $days, 0, 30000, 0.02, 0.0, 0.003, 0.3, 0.1),
            self::ad($rng, 'Days with cost alone', $days, 0, 30000, 0.02, -0.003, 0.003, 0.3, 0.1),
        ];
        $n = count($ads[0]['days']);
        $ads[2]['days'] = array_values(array_filter(
            $ads[2]['days'],
            static fn (array $r): bool => $r['d'] < self::FIRST + intdiv($days, 3)
                || $r['d'] >= self::FIRST + intdiv($days, 3) + 60
        ));
        $ads[3]['days'] = [...array_slice($ads[3]['days'], 0, 20), $ads[3]['days'][$n - 1]];
        foreach ($ads[6]['days'] as $j => $r) {
            $ads[6]['days'][$j]['clicks'] = $j < 10 ? 4 * $r['clicks'] : $r['clicks'];
        }
        foreach ($ads[7]['days'] as $j => $r) {
            if ($j % 9 === 4) {
                $ads[7]['days'][$j] = ['d' => $r['d'], 'impr' => 0, 'clicks' => 0, 'spend' => 12.34, 'conv' => 0];
            }
        }
        foreach ([0, 1] as $i) {
            foreach ($ads[$i]['days'] as $j => $r) {
                $ads[$i]['days'][$j]['mix'] = round(0.9 + 0.2 * $rng->next(), 6);
                $ads[$i]['days'][$j]['revenue'] = round(3.33 * $r['conv'], 2);
            }
        }

        return $ads;
    }

    /**
     * Ads whose days no trend describes: one day holding most of the
     * events, events on the last days alone (a fit that never settles),
     * and a rate that steps up two days from the end; and one steady ad.
     *
     * @return list<array{name: string, days: list<array<string, int|float>>}>
     */
    public static function uneven(): array
    {
        $ads = [
            'One big day' => [2, 3, 2, 2, 3, 2, 300, 2, 3, 2, 2, 3, 2, 2],
            'Last two days only' => [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 100, 100],
            'Stepped up' => [0, 0, 0, 1, 0, 1, 1, 0, 1, 1, 0, 1, 236, 239],
            'Steady' => [20, 22, 19, 21, 20, 18, 22, 21, 20, 19, 21, 20, 22, 20],
        ];
        $out = [];
        foreach ($ads as $name => $events) {
            $days = [];
            foreach ($events as $t => $n) {
                $days[] = ['d' => self::FIRST + $t, 'impr' => 1000, 'clicks' => $n, 'spend' => 10.0, 'conv' => $n];
            }
            $out[] = ['name' => $name, 'days' => $days];
        }

        return $out;
    }

    /**
     * One ad: $days days from FIRST + $start (the last $stop days off), its
     * daily exposures around $volume, a rate $rate falling (or rising) by
     * $slope a day in log terms, sales at $cvr per event, cost $cpm per
     * thousand exposures, and day-to-day swings $noise wider than Poisson.
     *
     * @return array{name: string, days: list<array<string, int|float>>}
     */
    public static function ad(
        FatigueRandom $rng,
        string $name,
        int $days,
        int $start,
        int $volume,
        float $rate,
        float $slope,
        float $cvr,
        float $cpm,
        float $noise = 0.15,
        int $stop = 0
    ): array {
        $out = [];
        for ($t = 0; $t < $days - $start - $stop; $t++) {
            $impr = (int) round($volume * (0.8 + 0.4 * $rng->next()));
            $swing = 1 + $noise * (2 * $rng->next() - 1);
            $clicks = (int) round($impr * $rate * exp($slope * $t) * $swing);
            $sales = (int) floor($clicks * $cvr * 2 * $rng->next() + $rng->next());
            $out[] = [
                'd' => self::FIRST + $start + $t,
                'impr' => $impr,
                'clicks' => $clicks,
                'spend' => round($impr / 1000 * $cpm * 10, 2),
                'conv' => $cvr > 0 ? $sales : 0,
            ];
        }

        return ['name' => $name, 'days' => $out];
    }

    /**
     * @param list<array{name: string, days: list<array<string, int|float>>}> $ads
     * @return array{ads: list<array<string, mixed>>, has_spend: bool, has_conv: bool, first: int, last: int}
     */
    public static function data(array $ads, bool $spend, bool $conv): array
    {
        $first = PHP_INT_MAX;
        $last = PHP_INT_MIN;
        foreach ($ads as $i => $ad) {
            foreach ($ad['days'] as $j => $day) {
                $first = min($first, $day['d']);
                $last = max($last, $day['d']);
                if (!$spend) {
                    $ads[$i]['days'][$j]['spend'] = 0;
                }
                if (!$conv) {
                    $ads[$i]['days'][$j]['conv'] = 0;
                }
            }
        }

        return ['ads' => $ads, 'has_spend' => $spend, 'has_conv' => $conv, 'first' => $first, 'last' => $last];
    }

    /**
     * The JavaScript engine's names for the same data.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function forEngine(array $data): array
    {
        return [
            'ads' => $data['ads'],
            'hasSpend' => $data['has_spend'],
            'hasConv' => $data['has_conv'],
            'first' => $data['first'],
            'last' => $data['last'],
        ];
    }
}
