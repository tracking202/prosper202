<?php

declare(strict_types=1);

namespace Tests\Report\Pacing;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Pacing\PaceEngine;
use Prosper202\Report\Pacing\Pacing;

/**
 * What the forecast reads from the days: spend data that has not finished
 * importing, a lone odd day, sales still to come on recent clicks, and last
 * month's spend for a first look with no budget entered.
 */
final class PaceEngineInputsTest extends TestCase
{
    private const string TODAY = '2026-11-16';

    /** @return list<array{date: int, spend: float, conv: float, rev: null}> 63 steady days near $1,000 */
    private static function steady(): array
    {
        mt_srand(7);
        $today = PaceEngine::dayOf(self::TODAY);
        $rows = [];
        for ($d = $today - 63; $d < $today; $d++) {
            $rows[] = ['date' => $d, 'spend' => round(1000 * (0.9 + mt_rand(0, 200) / 1000), 2),
                'conv' => (float) mt_rand(15, 25), 'rev' => null];
        }

        return $rows;
    }

    public function testADayTheSpendDataHasNotFinishedIsForecastNotRead(): void
    {
        $today = PaceEngine::dayOf(self::TODAY);
        $rows = self::steady();
        $normal = PaceEngine::forecast($rows, false, $today, ['budget' => 30000]);

        // Yesterday's import stopped at $150; the spend data reaches only the day before.
        $rows[62]['spend'] = 150.0;
        $late = PaceEngine::forecast($rows, false, $today, ['budget' => 30000, 'spendThrough' => $today - 2]);

        self::assertSame($today - 2, $late['through']);
        self::assertEqualsWithDelta($normal['spend']['mid'], $late['spend']['mid'], 0.01 * $normal['spend']['mid']);
        self::assertGreaterThan(0.5, $late['pOver'], 'the chance of going over stays where the steady days put it');
        self::assertGreaterThan(800.0, $late['mtd']['estimated'], 'yesterday is forecast at about a normal day');
        self::assertEqualsWithDelta($late['mtd']['spend'] - 150.0, $late['mtd']['known'], 1e-9);
    }

    public function testWhatAnUnfinishedDayRecordedIsTheLeastItComesTo(): void
    {
        $today = PaceEngine::dayOf(self::TODAY);
        $rows = self::steady();
        // A big day not yet finished: its $5,000 recorded stands, whatever the pace says.
        $rows[62]['spend'] = 5000.0;
        $r = PaceEngine::forecast($rows, false, $today, ['spendThrough' => $today - 2, 'runs' => 400]);
        self::assertGreaterThanOrEqual(5000.0, $r['mtd']['estimated']);
    }

    public function testALoneOddDayIsLeftOutOfThePaceAndStillCounts(): void
    {
        $today = PaceEngine::dayOf(self::TODAY);
        $rows = self::steady();
        $normal = PaceEngine::forecast($rows, false, $today, []);
        $rows[62]['spend'] = 150.0;
        $odd = PaceEngine::forecast($rows, false, $today, []);

        self::assertSame([$today - 1], $odd['outliers']);
        self::assertEqualsWithDelta($normal['level'], $odd['level'], 0.02 * $normal['level']);
        self::assertEqualsWithDelta($normal['mtd']['spend'] - ($normal['all'][62]['spend'] - 150.0), $odd['mtd']['spend'], 1e-9);
        // Its spend is short of a normal day by about $850; the rest of the month is not.
        $short = $normal['all'][62]['spend'] - 150.0;
        self::assertEqualsWithDelta($normal['spend']['mid'] - $short, $odd['spend']['mid'], 0.01 * $normal['spend']['mid']);
    }

    public function testTwoLowDaysInARowAreAChangeNotAnOddDay(): void
    {
        $today = PaceEngine::dayOf(self::TODAY);
        $rows = self::steady();
        $rows[61]['spend'] = 300.0;
        $rows[62]['spend'] = 310.0;
        $r = PaceEngine::forecast($rows, false, $today, []);
        self::assertSame([], $r['outliers']);
        self::assertLessThan(800.0, $r['level'], 'the level moves toward the new spend');
    }

    /** @return array<string, array{0: int}> */
    public static function lags(): array
    {
        return ['2 days' => [2], '5 days' => [5]];
    }

    /**
     * Sales arrive an exponential delay after the click; the true cost per
     * sale is $50. Read by click date, recent days are short of their sales;
     * with those still to come added, the rate is the true one.
     *
     * @dataProvider lags
     */
    public function testSalesStillToComeKeepTheCostPerSaleTrue(int $lag): void
    {
        $today = PaceEngine::dayOf(self::TODAY);
        $rows = [];
        for ($d = $today - 63; $d < $today; $d++) {
            $share = 1 - exp(-($today - $d - 0.5) / $lag);
            $seen = round(20.0 * $share);
            $rows[] = ['date' => $d, 'spend' => 1000.0, 'conv' => $seen, 'rev' => null,
                'toCome' => 20.0 - $seen, 'toComeVar' => 20.0 * (1 - $share), 'complete' => $share >= 0.95];
        }
        $r = PaceEngine::forecast($rows, false, $today, ['runs' => 400]);
        self::assertEqualsWithDelta(50.0, 1 / $r['rate'], 0.5);
        self::assertEqualsWithDelta(50.0, $r['cpa'], 2.0);
        $month = 0.0;
        foreach ($rows as $row) {
            if ($row['date'] >= $r['month']['start']) {
                $month += $row['toCome'];
            }
        }
        self::assertEqualsWithDelta($month, $r['mtd']['toCome'], 1e-9);
    }

    public function testNoBudgetOnTheFirstLookPlansAgainstLastMonthsSpend(): void
    {
        $days = [];
        $lastMonth = 0.0;
        for ($d = PaceEngine::dayOf('2026-10-01'); $d < PaceEngine::dayOf(self::TODAY); $d++) {
            $date = PaceEngine::dateOf($d);
            $days[] = ['date' => $date, 'cost' => 1000.0, 'conversions' => 20.0, 'revenue' => 0.0];
            if (str_starts_with($date, '2026-10')) {
                $lastMonth += 1000.0;
            }
        }
        $first = Pacing::answer($days, self::TODAY, [], ['assume_budget' => true]);
        self::assertSame('last_month', $first['budget_source']);
        self::assertEqualsWithDelta($lastMonth, $first['budget'], 1e-9);
        self::assertSame(['month' => '2026-10', 'spend' => $lastMonth, 'usable' => true], $first['last_month']);
        self::assertNotNull($first['plan']);
        self::assertStringContainsString('last month', implode(' ', $first['notes']));

        $api = Pacing::answer($days, self::TODAY, []);
        self::assertNull($api['budget'], 'the API plans against no budget it was not given');
        self::assertNull($api['budget_source']);
        self::assertEqualsWithDelta($lastMonth, $api['last_month']['spend'], 1e-9);

        $asked = Pacing::answer($days, self::TODAY, ['budget' => 25000.0], ['assume_budget' => true]);
        self::assertSame('asked', $asked['budget_source']);
        self::assertSame(25000.0, $asked['budget']);
    }

    public function testAMonthTrackedFromPartWayThroughIsNotABudget(): void
    {
        $days = [];
        for ($d = PaceEngine::dayOf('2026-10-20'); $d < PaceEngine::dayOf(self::TODAY); $d++) {
            $days[] = ['date' => PaceEngine::dateOf($d), 'cost' => 1000.0, 'conversions' => 20.0, 'revenue' => 0.0];
        }
        $a = Pacing::answer($days, self::TODAY, [], ['assume_budget' => true]);
        self::assertFalse($a['last_month']['usable']);
        self::assertNull($a['budget']);
        self::assertNull($a['budget_source']);
    }

    public function testTheAnswerSaysWhichDaysWereLeftOutAndWhatIsUnallocated(): void
    {
        $days = [];
        foreach (self::steady() as $row) {
            $days[] = ['date' => PaceEngine::dateOf($row['date']), 'cost' => $row['spend'],
                'conversions' => $row['conv'], 'revenue' => 0.0];
        }
        $days[50]['cost'] = 90.0;
        $days[62]['cost'] = 150.0;
        $a = Pacing::answer($days, self::TODAY, [], [
            'spend_through' => '2026-11-14',
            'unallocated' => ['2026-11-03' => 40.0, '2026-10-30' => 5.0],
        ]);
        self::assertSame([
            ['date' => $days[50]['date'], 'reason' => 'odd_day', 'spend' => 90.0],
            ['date' => '2026-11-15', 'reason' => 'spend_incomplete', 'spend' => 150.0],
        ], $a['left_out']);
        self::assertSame('2026-11-14', $a['so_far']['spend_complete_through']);
        self::assertEqualsWithDelta(40.0, $a['so_far']['unallocated'], 1e-9);
        self::assertTrue($a['so_far']['unallocated_included']);
        $notes = implode(' ', $a['notes']);
        self::assertStringContainsString('complete through 2026-11-14', $notes);
        self::assertStringContainsString('40.00', $notes);
        self::assertStringContainsString($days[50]['date'], $notes);
    }
}
