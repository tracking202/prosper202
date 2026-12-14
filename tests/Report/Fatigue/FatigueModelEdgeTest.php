<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\FatigueModel;

/**
 * Days no trend describes, and inputs with nothing to read, answer "not
 * judged" with a reason, never a figure no ad could have (a rate of 2e54 a
 * week, a target of 0).
 */
final class FatigueModelEdgeTest extends TestCase
{
    /**
     * @param list<int> $events
     * @return array{name: string, days: list<array<string, int|float>>}
     */
    private static function ad(string $name, array $events, float $spend = 10.0): array
    {
        $days = [];
        foreach ($events as $t => $n) {
            $days[] = ['d' => 100 + $t, 'impr' => 1000, 'clicks' => $n, 'spend' => $spend, 'conv' => $n];
        }

        return ['name' => $name, 'days' => $days];
    }

    /**
     * @param list<array{name: string, days: list<array<string, int|float>>}> $ads
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    private static function analyze(array $ads, array $opts = []): array
    {
        $last = 100;
        foreach ($ads as $ad) {
            $last = max($last, $ad['days'][count($ad['days']) - 1]['d']);
        }

        return FatigueModel::analyze(
            ['ads' => $ads, 'has_spend' => true, 'has_conv' => true, 'first' => 100, 'last' => $last],
            $opts + ['events' => 'sales']
        );
    }

    public function testAFitThatNeverSettlesIsNoFit(): void
    {
        $rows = [];
        foreach ([0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 200] as $t => $n) {
            $rows[] = ['t' => $t, 'impr' => 1000, 'clicks' => $n];
        }
        self::assertNull(FatigueModel::fitDecay($rows), 'all events on the last day have no finite slope');
    }

    public function testOneDayHoldingMostSalesIsNotReadAsATrend(): void
    {
        foreach ([
            'only that day' => [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 200],
            'last' => [2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 300],
            'first' => [300, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2, 2],
            'middle' => [2, 2, 2, 2, 2, 2, 300, 2, 2, 2, 2, 2, 2, 2],
        ] as $case => $events) {
            $a = self::analyze([self::ad('A', $events)])['ads'][0];
            self::assertSame('thin', $a['status'], $case);
            self::assertStringStartsWith('One day holds', (string) $a['why'], $case);
            self::assertArrayNotHasKey('week', $a, $case);
            self::assertNull($a['crossIn'], $case);
        }
    }

    public function testARateSteppingUpIsNotReadAsATrend(): void
    {
        $a = self::analyze([self::ad('A', [0, 0, 0, 1, 0, 1, 1, 0, 1, 1, 0, 1, 236, 239])])['ads'][0];
        self::assertSame('thin', $a['status']);
        self::assertStringStartsWith('Its rate climbs more than tenfold', (string) $a['why']);
        self::assertArrayNotHasKey('week', $a);
    }

    public function testNoJudgedAdHasAnAbsurdWeeklyChange(): void
    {
        // Seeded, so the same days every run.
        $rng = new FatigueRandom(20261202);
        for ($i = 0; $i < 3000; $i++) {
            $n = 5 + (int) floor(10 * $rng->next());
            $base = (int) floor(7 * $rng->next());
            $events = [];
            for ($k = 0; $k < $n; $k++) {
                $events[] = (int) floor(($base + 1) * $rng->next());
            }
            for ($j = 0; $j < 3; $j++) {
                $events[(int) floor($n * $rng->next())] += 5 + (int) floor(296 * $rng->next());
            }
            $a = self::analyze([self::ad('A', $events)])['ads'][0];
            if (isset($a['week'])) {
                self::assertLessThanOrEqual(9.0, $a['week'], json_encode($events));
                self::assertTrue(is_finite($a['ctrNow']), json_encode($events));
            }
        }
    }

    public function testTheWeeksSpendIsTheReportsLastSevenDaysForEveryAd(): void
    {
        $live = self::ad('live', array_fill(0, 30, 20), 10.0);
        // Ran the first ten days at 100 a day and stopped.
        $stopped = self::ad('stopped', array_fill(0, 10, 20), 100.0);
        foreach ([[], ['settled' => 127], ['settled' => 127, 'salesSettled' => 125]] as $opts) {
            $m = self::analyze([$live, $stopped], $opts);
            $by = array_column($m['ads'], null, 'name');
            $case = json_encode($opts);
            self::assertSame('off', $by['stopped']['status'], $case);
            self::assertEqualsWithDelta(0.0, $by['stopped']['spend7'], 1e-9, "$case: none of its spend is this week's");
            self::assertNull($by['stopped']['cpa7'], $case);
            self::assertEqualsWithDelta(70.0, $by['live']['spend7'], 1e-9, $case);
            self::assertEqualsWithDelta(70.0, $m['spend7'], 1e-9, "$case: the summary's week");
        }
        // An ad that ran on two of the week's days spent on two.
        $gappy = self::ad('gappy', array_fill(0, 30, 20), 10.0);
        foreach ($gappy['days'] as $j => $day) {
            if ($day['d'] >= 123 && $day['d'] <= 127) {
                $gappy['days'][$j]['impr'] = 0;
                $gappy['days'][$j]['clicks'] = 0;
                $gappy['days'][$j]['conv'] = 0;
                $gappy['days'][$j]['spend'] = 0.0;
            }
        }
        self::assertEqualsWithDelta(20.0, self::analyze([$gappy])['ads'][0]['spend7'], 1e-9);
    }

    public function testReadByAClicksValueTheSaleRateIsPulledTowardTheAccounts(): void
    {
        // The events are the sales: 1,000 clicks a day, one ad selling 40 of them, the other 10.
        $high = self::ad('high', array_fill(0, 28, 40));
        $low = self::ad('low', array_fill(0, 28, 10));
        $m = self::analyze([$high, $low]);
        $by = array_column($m['ads'], null, 'name');
        $pooled = (28 * 50) / (2 * 28 * 1000);
        foreach (['high' => 40, 'low' => 10] as $name => $daily) {
            $e = 28 * $daily;
            $x = 28 * 1000;
            self::assertEqualsWithDelta((($e + 5) / ($x + 5 / $pooled)) / ($e / $x), $by[$name]['cvr'], 1e-12, $name);
            self::assertEqualsWithDelta(10.0 / (1000 * $by[$name]['ctrNow'] * $by[$name]['cvr']), $by[$name]['cpaNow'], 1e-9);
        }
        self::assertLessThan(1.0, $by['high']['cvr'], 'pulled down toward the account');
        self::assertGreaterThan(1.0, $by['low']['cvr'], 'pulled up toward the account');
        // Read by the ledger's clicks, a sale per event is what is pulled, as before.
        $clicks = FatigueModel::analyze(
            ['ads' => [$high, $low], 'has_spend' => true, 'has_conv' => true, 'first' => 100, 'last' => 127],
            ['events' => 'clicks']
        );
        foreach ($clicks['ads'] as $a) {
            self::assertEqualsWithDelta(1.0, $a['cvr'], 1e-12, 'a sale per event, every event a sale');
        }
    }

    public function testNoCostIsNoTargetNotAZeroOne(): void
    {
        $steady = [20, 22, 19, 21, 20, 18, 22, 21, 20, 19, 21, 20, 22, 20];
        $m = self::analyze([self::ad('A', $steady, 0.0), self::ad('B', $steady, 0.0)]);
        self::assertNull($m['avgCpa']);
        self::assertNull($m['target']);
        self::assertFalse($m['targetAuto']);
    }

    public function testWithoutATargetOfTheirOwnASaleIsWorthWhatItBringsIn(): void
    {
        $steady = [20, 22, 19, 21, 20, 18, 22, 21, 20, 19, 21, 20, 22, 20];
        $earning = static function (array $ad, float $perSale): array {
            foreach ($ad['days'] as $j => $day) {
                $ad['days'][$j]['revenue'] = $day['conv'] * $perSale;
            }

            return $ad;
        };
        // 10 a day of cost over 20 sales: 0.50 a sale; each sale brings in 4.
        $m = self::analyze([$earning(self::ad('A', $steady), 4.0), $earning(self::ad('B', $steady), 4.0)]);
        self::assertEqualsWithDelta(4.0, $m['target'], 1e-9);
        self::assertSame('break_even', $m['targetBasis']);
        self::assertTrue($m['targetAuto']);
        // Days whose sales are not all in leave the revenue as they leave the sales.
        $late = $earning(self::ad('A', $steady), 4.0);
        $late['days'][13]['revenue'] = 400.0;
        $settled = self::analyze([$late, $earning(self::ad('B', $steady), 4.0)], ['settled' => 112]);
        self::assertEqualsWithDelta(4.0, $settled['target'], 1e-9, 'the unsettled day is not read');
        // Their own target comes first; with no revenue, the average plus 20%.
        $own = self::analyze([$earning(self::ad('A', $steady), 4.0)], ['target' => 2.5]);
        self::assertSame([2.5, 'yours'], [$own['target'], $own['targetBasis']]);
        $plain = self::analyze([self::ad('A', $steady), self::ad('B', $steady)]);
        self::assertSame('above_average', $plain['targetBasis']);
        self::assertEqualsWithDelta($plain['avgCpa'] * 1.2, $plain['target'], 1e-9);
        self::assertNull($plain['revenuePerSale']);
    }

    public function testSettlementWithZeroOrNegativeNetRevenueHasNoProfitabilityTarget(): void
    {
        $ad = self::ad('A', array_fill(0, 14, 20));
        $ad['days'][0]['revenue'] = -280.0;
        foreach ([0.0, 280.0] as $laterRevenue) {
            $ad['days'][1]['revenue'] = $laterRevenue;
            $model = self::analyze([$ad]);
            self::assertSame(($laterRevenue - 280.0) / 280.0, $model['revenuePerSale']);
            self::assertSame('nonpositive_revenue', $model['targetBasis']);
            self::assertNull($model['target']);
            self::assertFalse($model['targetAuto']);
        }

        $explicit = self::analyze([$ad], ['target' => 2.5]);
        self::assertSame([2.5, 'yours'], [$explicit['target'], $explicit['targetBasis']]);
        self::assertSame(0.0, $explicit['revenuePerSale']);
    }

    public function testACrossingTheUnsettledDaysPassedIsAlready(): void
    {
        // Falling 8% a day: settled two days before the end, a crossing two
        // days past the last settled day is already behind the ad's last day.
        $events = [];
        for ($t = 0; $t < 14; $t++) {
            $events[] = (int) round(60 * exp(-0.08 * $t));
        }
        $ad = self::ad('A', $events);
        $plain = self::analyze([$ad], ['target' => 1.0])['ads'][0];
        self::assertIsInt($plain['crossIn']);
        self::assertGreaterThan(2, $plain['crossIn']);
        // A target the settled fit crosses within the two unsettled days.
        $settled = self::analyze([$ad], ['settled' => 111])['ads'][0];
        $target = $settled['cpaNow'] * exp(-$settled['fit']['b'] * 1.5);
        $read = self::analyze([$ad], ['settled' => 111, 'target' => $target])['ads'][0];
        self::assertSame(0, $read['crossIn'], 'crossed a day and a half after the last settled day');
        self::assertSame('worn', $read['status']);
    }

    public function testTheTrendIsTheRecentOne(): void
    {
        // Fell for two weeks, then held for two: weighted, it falls less.
        $rows = [];
        for ($t = 0; $t < 28; $t++) {
            $rows[] = ['t' => $t, 'impr' => 1000, 'clicks' => (int) round(100 * exp(-0.05 * min($t, 14)))];
        }
        $even = FatigueModel::fitDecay($rows);
        $recent = FatigueModel::fitDecay($rows, FatigueModel::HALF_LIFE);
        self::assertNotNull($even);
        self::assertNotNull($recent);
        self::assertLessThan(-0.02, $even['b']);
        self::assertGreaterThan($even['b'] * 0.8, $recent['b'], 'the held weeks count most');
        self::assertLessThan(28.0, $recent['df'], 'weighted days count as fewer');
    }

    public function testRunsOfGoodAndBadDaysWidenTheRange(): void
    {
        $noisy = [];
        $quiet = [];
        foreach ([90, 130, 70, 120, 85, 140, 60, 110, 95, 125, 75, 115, 80, 135] as $t => $n) {
            $noisy[] = ['t' => $t, 'impr' => 1000, 'clicks' => $n];
            $quiet[] = ['t' => $t, 'impr' => 1000, 'clicks' => 100];
        }
        $plain = FatigueModel::fitDecay($noisy, FatigueModel::HALF_LIFE);
        $drifting = FatigueModel::fitDecay($noisy, FatigueModel::HALF_LIFE, 0.5);
        self::assertNotNull($plain);
        self::assertNotNull($drifting);
        self::assertSame($plain['b'], $drifting['b'], 'the slope is the same');
        self::assertGreaterThan($plain['se'] * 1.3, $drifting['se']);
        // Days that scatter no more than chance carry nothing over to widen.
        self::assertSame(
            FatigueModel::fitDecay($quiet, FatigueModel::HALF_LIFE)['se'],
            FatigueModel::fitDecay($quiet, FatigueModel::HALF_LIFE, 0.5)['se']
        );
    }

    /**
     * @return list<int>
     */
    private static function falling(float $perDay, int $start = 200): array
    {
        $events = [];
        for ($t = 0; $t < 21; $t++) {
            $events[] = (int) round($start * exp(-$perDay * $t));
        }

        return $events;
    }

    public function testAFallTheWholeAccountSharesIsWithTheAccount(): void
    {
        $m = self::analyze([
            self::ad('A', self::falling(0.03)), self::ad('B', self::falling(0.03, 180)),
            self::ad('C', self::falling(0.03, 220)), self::ad('D', self::falling(0.03, 160)),
        ]);
        // Every ad's rate falls 19% a week, but none falls on its own: the
        // account's fall is not any ad's wear, so none is flagged.
        self::assertTrue($m['allFalling']);
        foreach ($m['ads'] as $ad) {
            self::assertTrue($ad['falling'], $ad['name'] . ' its whole rate falls');
            self::assertSame('holding', $ad['status'], $ad['name']);
            self::assertTrue($ad['withAccount'], $ad['name'] . ' falls with the rest');
            self::assertStringStartsWith('Its rate falls with the whole account', (string) $ad['why'], $ad['name']);
            self::assertNull($ad['startBy'], $ad['name']);
        }
    }

    public function testAnAdFallingFasterThanTheRestIsItsOwnWear(): void
    {
        $m = self::analyze([
            self::ad('Fast', self::falling(0.08)), self::ad('B', self::falling(0.03, 180)),
            self::ad('C', self::falling(0.03, 220)), self::ad('D', self::falling(0.03, 160)),
        ]);
        $fast = array_values(array_filter($m['ads'], static fn (array $a): bool => $a['name'] === 'Fast'))[0];
        self::assertSame('worn', $fast['status']);
        self::assertGreaterThanOrEqual(0.9, $fast['pFaster']);
        self::assertFalse($fast['withAccount'], 'surely faster than the rest');
        foreach ($m['ads'] as $ad) {
            if ($ad['name'] !== 'Fast') {
                self::assertSame('holding', $ad['status'], $ad['name'] . ' falls only with the account');
            }
        }
    }

    public function testOneBigFallingAdIsNotTheWholeAccount(): void
    {
        // A small noisy ad, tired at 2% a day, beside one big ad falling 6% a
        // day and two holding: the account reads as falling beside it, but
        // only one of the others falls.
        $tired = [];
        foreach ([3, -4, 2, -1, 5, -3, 0, 4, -2, -5, 3, 1, -3, 2, 4, -4, 1, -2, 3, 0, -1] as $t => $z) {
            $tired[] = (int) round(40 * exp(-0.02 * $t)) + $z;
        }
        $m = self::analyze([
            self::ad('Tired', $tired), self::ad('Big', self::falling(0.06, 400)),
            self::ad('B', self::falling(0.0, 150)), self::ad('C', self::falling(-0.005, 150)),
        ]);
        $ad = array_values(array_filter($m['ads'], static fn (array $a): bool => $a['name'] === 'Tired'))[0];
        self::assertSame('worn', $ad['status']);
        self::assertLessThanOrEqual(-0.05, $ad['acctWeek']);
        self::assertLessThan(0.9, $ad['pFaster']);
        self::assertFalse($ad['withAccount'], 'most of the others hold');
    }
    public function testOneDaysReadIsNotEnoughToFlagAnAd(): void
    {
        // Steady for 17 days, then falling 12% a day beside two steady ads:
        // the first day the fall reads as the ad's own it waits for a second.
        $one = [100, 104, 97, 101, 99, 103, 98, 102, 100, 96, 104, 99, 101, 100, 98, 102, 101, 99, 103, 100, 97, 101];
        $two = [80, 83, 78, 81, 79, 82, 80, 77, 83, 80, 81, 79, 82, 78, 80, 81, 83, 79, 80, 82, 78, 81];
        $late = [];
        foreach ($one as $t => $n) {
            $late[] = (int) round($n * exp(-0.12 * max(0, $t - 16)));
        }
        $read = static function (int $days) use ($one, $two, $late): array {
            $m = self::analyze([
                self::ad('Late', array_slice($late, 0, $days)),
                self::ad('One', array_slice($one, 0, $days)),
                self::ad('Two', array_slice($two, 0, $days)),
            ]);

            return array_values(array_filter($m['ads'], static fn (array $a): bool => $a['name'] === 'Late'))[0];
        };
        $first = $read(21);
        self::assertSame('holding', $first['status']);
        self::assertGreaterThanOrEqual(FatigueModel::OWN_FALL_CHANCE, $first['pDown'], 'today it falls on its own');
        self::assertLessThanOrEqual(FatigueModel::OWN_FALL_WEEK, $first['week']);
        self::assertStringStartsWith('Falling on its own on today', (string) $first['why']);
        self::assertNull($first['startBy']);
        $second = $read(22);
        self::assertSame('worn', $second['status'], 'a second day running confirms it');
        self::assertNull($second['why']);
    }
    public function testSwingsEveryAdSharesDoNotHideOneAdsOwnFall(): void
    {
        // Four ads move together by up to 35% from day to day (a shared
        // swing, as a holiday or an auction moves them); one also falls 2% a
        // day. Taking the shared days out leaves its own fall plain.
        $rng = new FatigueRandom(42);
        $swing = [];
        for ($t = 0; $t < 21; $t++) {
            $swing[] = exp(0.35 * (2 * $rng->next() - 1));
        }
        $events = static function (float $base, float $perDay) use ($swing): array {
            $out = [];
            foreach ($swing as $t => $s) {
                $out[] = (int) round($base * $s * exp(-$perDay * $t));
            }

            return $out;
        };
        $m = self::analyze([
            self::ad('Own', $events(300, 0.02)), self::ad('One', $events(250, 0.0)),
            self::ad('Two', $events(350, 0.0)), self::ad('Three', $events(200, 0.0)),
        ]);
        foreach ($m['ads'] as $ad) {
            if ($ad['name'] === 'Own') {
                self::assertSame('worn', $ad['status']);
                self::assertLessThan(0.0, $ad['weekHi'], 'its whole range falls');
            } elseif ($ad['name'] === 'Three') {
                // Two thirds of the others' sales for the same spend: past the
                // default target (the average cost per sale plus 20%) on its
                // cost now, though its last 7 days' sales could bring it under.
                self::assertSame(0, $ad['crossIn']);
                self::assertFalse($ad['overSure']);
                self::assertSame('holding', $ad['status']);
                self::assertStringStartsWith('Its cost per sale now is past the target, but not surely', (string) $ad['why']);
            } else {
                self::assertSame('holding', $ad['status'], $ad['name']);
            }
        }
    }

    public function testAnHoursRateIsDrawnTowardTheAccountsByItsTraffic(): void
    {
        // 2% by day over a million impressions, 1% at night over a hundred.
        $p = FatigueModel::hourProfile([14 => [1000000, 20000], 2 => [100, 1]]);
        self::assertNotNull($p);
        self::assertCount(24, $p);
        $rate = 20001 / 1000100;
        self::assertEqualsWithDelta(0.02 / $rate, $p[14], 0.001, 'a busy hour keeps its own rate');
        self::assertEqualsWithDelta((1 + 20) / (100 + 20 / $rate) / $rate, $p[2], 1e-12);
        self::assertGreaterThan(0.95, $p[2], 'a quiet hour stays near the average');
        self::assertSame(1.0, round($p[7], 12), 'an hour with no traffic is the average');
        self::assertNull(FatigueModel::hourProfile([3 => [500, 0]]), 'nothing happened');
        self::assertNull(FatigueModel::hourProfile([]));
        $this->expectException(\InvalidArgumentException::class);
        FatigueModel::hourProfile([24 => [10, 1]]);
    }

    public function testAMoveToHoursThatClickLessIsNotWear(): void
    {
        // One ad alone, steady at the hours it shows; from day 14 it shows at
        // hours that click 30% less (mix 0.7). Read by its days alone that is
        // a fall; read with its hours it holds, and says its hours moved.
        $rows = static function (float $perDay, int $from, float $factor): array {
            $days = [];
            for ($t = 0; $t < 21; $t++) {
                $mix = $t >= $from ? $factor : 1.0;
                $n = (int) round(300 * $mix * exp(-$perDay * $t));
                $days[] = [
                    'd' => 100 + $t, 'impr' => 1000, 'clicks' => $n, 'spend' => 10.0, 'conv' => $n, 'mix' => $mix,
                ];
            }

            return $days;
        };
        $moved = ['name' => 'Moved', 'days' => $rows(0.0, 14, 0.7)];
        $noHours = $moved;
        foreach ($noHours['days'] as $j => $day) {
            unset($noHours['days'][$j]['mix']);
        }
        self::assertContains(self::analyze([$noHours])['ads'][0]['status'], ['wearing', 'worn'], 'its days alone fall');
        // Its cost per sale is 43% above what it was, past the default
        // target: that is over the target, not wear.
        self::assertSame('over_target', self::analyze([$moved])['ads'][0]['status']);
        $a = self::analyze([$moved], ['target' => 1000.0])['ads'][0];
        self::assertSame('holding', $a['status']);
        self::assertEqualsWithDelta(0.0, $a['week'], 0.01);
        self::assertEqualsWithDelta(-0.3, $a['mixChange'], 1e-9);
        self::assertEqualsWithDelta(0.21, $a['ctrNow'], 0.005, 'its rate now is at the hours it shows now');

        // Wear the hours hide: falling 4% a day while moving to hours that
        // click 30% more reads as the same fall as at hours that never moved.
        $hidden = ['name' => 'Hidden', 'days' => $rows(0.04, 10, 1.3)];
        $unmoved = self::analyze([['name' => 'Unmoved', 'days' => $rows(0.04, 10, 1.0)]])['ads'][0];
        $h = self::analyze([$hidden])['ads'][0];
        self::assertContains($h['status'], ['wearing', 'worn']);
        self::assertEqualsWithDelta($unmoved['week'], $h['week'], 0.005);
        foreach ($hidden['days'] as $j => $day) {
            unset($hidden['days'][$j]['mix']);
        }
        self::assertSame('holding', self::analyze([$hidden])['ads'][0]['status'], 'its days alone hide it');
    }

    public function testARateThatStepsDownAndStaysDownIsWornHoweverFarItFell(): void
    {
        // A step leaves the rate after it flat, so the decay never reads as
        // falling: 60 sales a day to 1 read as holding while 60 to 30 read as
        // worn. Each step is worn, dated, and in the refresh plan.
        $data = FatigueCases::data(FatigueCases::stepped(), true, true);
        foreach ([[], ['target' => 1000.0]] as $opts) {
            $m = FatigueModel::analyze($data, $opts + ['events' => 'sales']);
            $by = array_column($m['ads'], null, 'name');
            $steps = ['Collapsed mid-window' => 15, 'Collapsed 6 days ago' => 24, 'Collapsed 3 days ago' => 27];
            foreach ($steps as $name => $at) {
                $a = $by[$name];
                self::assertSame('worn', $a['status'], $name);
                self::assertSame(FatigueCases::FIRST + $at, $a['stepDay'], "$name: the first day of the lower level");
                self::assertGreaterThan(0.9, $a['stepDrop'], $name);
                self::assertStringStartsWith('Stepped down ', (string) $a['why'], $name);
                $day = gmdate('Y-m-d', (FatigueCases::FIRST + $at) * 86400);
                self::assertStringContainsString($day, (string) $a['why']);
                self::assertSame($m['today'] + 1, $a['startBy'], "$name: a new ad live tomorrow");
            }
            self::assertSame('worn', $by['Halved']['status'], 'a milder step is worn too');
            self::assertSame($m['today'] + 1, $by['Halved']['startBy']);
            self::assertSame('holding', $by['Steady one']['status']);
            self::assertNull($by['Steady one']['stepDay']);
            self::assertSame('holding', $by['Steady two']['status']);
        }
        $m = FatigueModel::analyze($data, ['events' => 'sales']);
        $by = array_column($m['ads'], null, 'name');
        self::assertStringEndsWith('; past the target', (string) $by['Collapsed mid-window']['why']);
    }

    public function testAnAdPastTheTargetThatIsNotFallingIsOverTarget(): void
    {
        // 10 sales a day for 500 a day, each sale bringing in 40: steady, and
        // losing money on every sale.
        $data = FatigueCases::data(FatigueCases::stepped(), true, true);
        $m = FatigueModel::analyze($data, ['events' => 'sales']);
        $by = array_column($m['ads'], null, 'name');
        $over = $by['Over the target, flat'];
        self::assertSame(0, $over['crossIn']);
        self::assertSame('over_target', $over['status']);
        self::assertNull($over['stepDay']);
        self::assertStringStartsWith('Past the target, though', (string) $over['why']);
        self::assertSame($m['today'] + 1, $over['startBy']);
        self::assertArrayNotHasKey('overNotTired', $over);
        // Ranked after the worn ads and before the rest.
        $names = array_column($m['ads'], 'name');
        self::assertSame(4, array_search('Over the target, flat', $names, true));

        $r = \Api\V3\Controllers\FatigueController::present($m, $data, [], 'utm_content');
        $rows = array_column($r['data'], null, 'name');
        self::assertSame('over_target', $rows['Over the target, flat']['status']);
        self::assertNotNull($rows['Over the target, flat']['new_ad_live_by']);
        self::assertNotNull($rows['Collapsed 3 days ago']['new_ad_live_by']);
        self::assertSame(1, $r['summary']['statuses']['over_target']);
        self::assertSame(4, $r['summary']['worn']);

        // Under a target it does not reach, it holds.
        $m = FatigueModel::analyze($data, ['events' => 'sales', 'target' => 1000.0]);
        $by = array_column($m['ads'], null, 'name');
        self::assertSame('holding', $by['Over the target, flat']['status']);
        self::assertNull($by['Over the target, flat']['startBy']);
    }

    public function testAStepNeedsThreeDaysAfterItAndAFallToHalf(): void
    {
        $steady = array_fill(0, 30, 40);
        $two = $steady;
        $two[28] = $two[29] = 1;
        $third = $steady;
        for ($t = 20; $t < 30; $t++) {
            $third[$t] = 28;
        }
        // Up from 20 a day at launch to 60, and back to 22: a step from its
        // high, not from its launch.
        $back = array_merge([20, 20, 20], array_fill(0, 17, 60), array_fill(0, 10, 22));
        $m = self::analyze([
            self::ad('Two low days', $two), self::ad('Down a third', $third), self::ad('Steady', $steady),
            self::ad('Back near launch', $back),
        ]);
        foreach ($m['ads'] as $a) {
            self::assertNull($a['stepDay'], $a['name']);
        }
        self::assertNull(FatigueModel::stepDown([], null));
    }

    public function testAWholeAccountSlidingSinceLaunchIsNoAdsStepOrFall(): void
    {
        // Every ad's rate falls 3% a day for 40 days, to under a third of its
        // first days, as the account's does: no ad fell on its own. One whose
        // rate also drops to a quarter of the rest's on day 30 did.
        $slide = static function (int $start, int $stepAt = 99) {
            $events = [];
            for ($t = 0; $t < 40; $t++) {
                $events[] = (int) round($start * exp(-0.03 * $t) * ($t >= $stepAt ? 0.25 : 1.0));
            }

            return $events;
        };
        $m = self::analyze([
            self::ad('A', $slide(200)), self::ad('B', $slide(180)), self::ad('C', $slide(220)),
            self::ad('D', $slide(160)), self::ad('Stepped', $slide(240, 30)),
        ]);
        $by = array_column($m['ads'], null, 'name');
        foreach (['A', 'B', 'C', 'D'] as $name) {
            self::assertNull($by[$name]['stepDay'], $name);
            self::assertNull($by[$name]['launchFell'], $name);
            self::assertSame('holding', $by[$name]['status'], $name);
            self::assertTrue($by[$name]['withAccount'], $name);
        }
        self::assertSame('worn', $by['Stepped']['status']);
        self::assertSame(130, $by['Stepped']['stepDay']);
        self::assertEqualsWithDelta(0.75, $by['Stepped']['stepDrop'], 0.03, 'its own drop, the account\'s taken out');
    }

    /**
     * Six ads launched 150 days before the data ends, flat until the account
     * moves by $move a day over its last $days days; Worn fell to 40% of its
     * launch over its first 40 days.
     *
     * @return array<string, array<string, mixed>> the ads read, by name
     */
    private static function longRun(float $move, int $days): array
    {
        $ads = [];
        foreach (['Worn' => 120, 'A' => 120, 'B' => 100, 'C' => 140, 'D' => 90, 'E' => 130] as $name => $start) {
            $rows = [];
            for ($t = 0; $t < 150 + $days; $t++) {
                $own = $name === 'Worn' ? max(0.4, 1 - 0.015 * $t) : 1.0;
                $n = (int) round($start * $own * exp($move * max(0, $t - 149)));
                $rows[] = ['d' => 100 + $t, 'impr' => 4000, 'clicks' => $n, 'spend' => 10.0, 'conv' => $n];
            }
            $ads[] = ['name' => $name, 'days' => $rows];
        }

        return array_column(self::analyze($ads)['ads'], null, 'name');
    }

    public function testAnAccountMovingOnlyLatelyIsNotStretchedBackToALaunchLongBefore(): void
    {
        // The account's slope is read over the trend window; the 150 flat days
        // before it are not assumed to have moved at that slope.
        foreach ([[0.03, 10, true], [-0.01, 28, true], [-0.03, 10, false]] as [$move, $days, $wornToo]) {
            $by = self::longRun($move, $days);
            $label = sprintf('%+.0f%% a day for %d days', 100 * $move, $days);
            foreach (['A', 'B', 'C', 'D', 'E'] as $name) {
                self::assertNull($by[$name]['launchFell'], "$name, $label");
                self::assertNotSame('worn', $by[$name]['status'], "$name, $label");
            }
            if ($wornToo) {
                self::assertSame('worn', $by['Worn']['status'], "a worn ad is still worn, $label");
                self::assertGreaterThan(0.5, $by['Worn']['launchFell'], $label);
            }
        }
    }

    public function testAFallFromLaunchBeforeTheWindowIsWornAndAFallFromAHighIsNot(): void
    {
        $data = FatigueCases::data(FatigueCases::longer(), true, true);
        $by = array_column(FatigueModel::analyze($data, ['events' => 'sales', 'target' => 1000.0])['ads'], null, 'name');
        $fell = $by['Fell before the window'];
        self::assertNull($fell['stepDay'], 'no step inside its last 28 days');
        self::assertSame('worn', $fell['status']);
        self::assertGreaterThan(0.9, $fell['launchFell']);
        self::assertStringStartsWith('Its last 7 days are ', (string) $fell['why']);
        self::assertNotNull($fell['startBy']);
        $back = $by['Back near launch'];
        self::assertNull($back['stepDay'], 'down from its high, not to half its launch');
        self::assertNull($back['launchFell']);
        self::assertSame('holding', $by['Steady one']['status']);
    }

    public function testAnAccountsOnlyFittedAdThatSteppedDownIsWorn(): void
    {
        // With one fitted ad the account's slope is the ad's own, so taking it
        // out would explain the ad's step away.
        foreach ([0, 95] as $launch) {
            foreach (range(1, 8) as $seed) {
                $data = FatigueCases::data([FatigueCases::alone($seed, $launch)], true, true);
                $a = FatigueModel::analyze($data, ['events' => 'sales'])['ads'][0];
                $label = "launched on day $launch, seed $seed";
                self::assertSame('worn', $a['status'], $label);
                self::assertSame(FatigueCases::FIRST + 110, $a['stepDay'], $label);
                self::assertNotNull($a['startBy'], "$label: in the refresh plan");
            }
        }
    }
}
