<?php

declare(strict_types=1);

namespace Tests\Report\ReviewPlan;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\ReviewPlan\CheckRunner;
use Prosper202\Report\ReviewPlan\ReportReader;

/**
 * What a check finds in the reports it reads. ReviewPlanIntegrationTest runs
 * the same checks over the real ReportsController; this one pins the
 * judging, the paging and the pacing arithmetic against answers built here.
 */
final class CheckRunnerTest extends TestCase
{
    /** Wednesday 2026-12-02 12:00 UTC. */
    private const NOW = 1796212800;

    /** @param array<string, mixed> $over */
    private static function plan(array $over = []): array
    {
        return $over + ['id' => 1, 'name' => 'p', 'target_mode' => 'cpa', 'target' => 40.0, 'monthly_budget' => 3000.0, 'checks' => []];
    }

    /** @param array<string, mixed> $over */
    private static function check(string $key, array $over = []): array
    {
        return $over + [
            'id' => 1, 'check' => $key, 'cadence' => 'weekly', 'position' => 0, 'lookback_days' => null,
            'skip_recent_days' => null, 'cut_multiple' => null, 'scale_multiple' => null, 'min_cost' => null,
            'min_conversions' => null, 'pace_tolerance_pct' => null, 'next_run_at' => null, 'last_run_at' => null,
        ];
    }

    private static function row(int $id, float $cost, int $leads, float $income = 0.0): array
    {
        return ['id' => $id, 'name' => 'row ' . $id, 'total_clicks' => 10, 'total_cost' => $cost, 'total_leads' => $leads, 'total_income' => $income];
    }

    private static function runner(FakeReports $reports): CheckRunner
    {
        return new CheckRunner($reports, dirname(__DIR__, 3));
    }

    public function testRowsPastTheActionPointsAreFlagged(): void
    {
        $reports = new FakeReports();
        $reports->pages = [[
            self::row(1, 500.0, 2),   // $250 a conversion, 12.5 expected on target: cut
            self::row(2, 300.0, 0),   // spent with nothing, 7.5 expected: cut
            self::row(3, 100.0, 4),   // $25: scale, but wasted_spend only cuts
            self::row(4, 80.0, 1),    // $80, but 1 of 2 expected happens 41% of the time on target: watch
            self::row(5, 59.0, 0),    // under the $60 it takes to judge
        ]];
        $run = self::runner($reports)->run(self::plan(), self::check('wasted_spend'), self::NOW, new \DateTimeZone('UTC'));

        self::assertSame('flagged', $run['status']);
        self::assertSame(2, $run['flagged_rows']);
        self::assertSame([1, 2, 4], array_column($run['result']['rows'], 'id'));
        self::assertSame(['cut', 'cut', 'watch'], array_column($run['result']['rows'], 'action'));
        self::assertSame([2, 0, 1], [$run['result']['cut'], $run['result']['scale'], $run['result']['watch']]);
        self::assertSame(4, $run['result']['rows_judged']);
        self::assertSame(250.0, $run['result']['rows'][0]['cpa']);
        self::assertSame(0.0003, $run['result']['rows'][0]['chance_if_on_target'], 'P(X ≤ 2) for Poisson(12.5)');
        self::assertSame(0.406, $run['result']['rows'][2]['chance_if_on_target'], 'P(X ≤ 1) for Poisson(2)');
        self::assertNull($run['result']['rows'][1]['cpa']);
        self::assertSame(1.0, $run['result']['share_arrived']);
        self::assertSame(60.0, $run['result']['action_points']['cut_at']);
        self::assertNull($run['result']['action_points']['scale_at']);
        self::assertSame(5, $run['result']['rows_read']);
        self::assertTrue($run['result']['complete']);
        // Weekly looks back 14 days ending yesterday, real clicks only.
        $asked = $reports->asked[0];
        self::assertSame(['2026-11-18', '2026-12-01', 'real', 'keyword', 'total_cost', 'DESC', 500, 0], [
            $asked['time_from'], $asked['time_to'], $asked['show'], $asked['breakdown'], $asked['sort'],
            $asked['sort_dir'], $asked['limit'], $asked['offset'],
        ]);
        self::assertSame((new \DateTimeImmutable('2026-11-18 00:00', new \DateTimeZone('UTC')))->getTimestamp(), $run['window_from']);
        self::assertSame((new \DateTimeImmutable('2026-12-02 00:00', new \DateTimeZone('UTC')))->getTimestamp() - 1, $run['window_to']);
    }

    public function testACheckThatScalesFlagsBothWays(): void
    {
        $reports = new FakeReports();
        // Row 3: $20 a conversion, 20 where 10 are expected on target.
        $reports->pages = [[self::row(1, 500.0, 2), self::row(3, 400.0, 20), self::row(6, 90.0, 2), self::row(7, 100.0, 4)]];
        $run = self::runner($reports)->run(self::plan(), self::check('budget_moves', ['skip_recent_days' => 3]), self::NOW, new \DateTimeZone('UTC'));

        self::assertSame(['cut', 'scale'], array_column($run['result']['rows'], 'action'), 'row 7, 4 where 2.5 are expected, is not past chance');
        self::assertSame([1, 3], array_column($run['result']['rows'], 'id'));
        self::assertSame(1, $run['result']['cut']);
        self::assertSame(1, $run['result']['scale']);
        self::assertSame('campaign', $reports->asked[0]['breakdown']);
        self::assertSame('2026-11-28', $reports->asked[0]['time_to']);
    }

    public function testNothingPastThePointsIsClear(): void
    {
        $reports = new FakeReports();
        $reports->pages = [[self::row(1, 120.0, 3)]];
        $run = self::runner($reports)->run(self::plan(), self::check('wasted_spend'), self::NOW, new \DateTimeZone('UTC'));
        self::assertSame('clear', $run['status']);
        self::assertSame(0, $run['flagged_rows']);
        self::assertSame([], $run['result']['rows']);
    }

    public function testPagingStopsWhereRowsAreTooSmallToJudge(): void
    {
        $reports = new FakeReports();
        $big = array_map(static fn (int $i): array => self::row($i, 1000.0 - $i, 30), range(1, 500));
        $small = array_map(static fn (int $i): array => self::row($i, 10.0, 0), range(501, 1000));
        $reports->pages = [$big, $small, $small];
        $reports->truncated = true;
        $run = self::runner($reports)->run(self::plan(), self::check('wasted_spend'), self::NOW, new \DateTimeZone('UTC'));
        self::assertCount(2, $reports->asked, 'the second page ends under the $60 it takes to judge');
        self::assertSame(500, $reports->asked[1]['offset']);
        self::assertTrue($run['result']['complete']);
    }

    public function testAReportThatNeverEndsSaysTheRunStoppedShort(): void
    {
        $reports = new FakeReports();
        $page = array_map(static fn (int $i): array => self::row($i, 1000.0, 0), range(1, 500));
        $reports->pages = array_fill(0, 6, $page);
        $reports->truncated = true;
        $run = self::runner($reports)->run(self::plan(), self::check('wasted_spend'), self::NOW, new \DateTimeZone('UTC'));
        self::assertCount(5, $reports->asked);
        self::assertFalse($run['result']['complete']);
        self::assertSame(2500, $run['flagged_rows']);
        self::assertCount(CheckRunner::KEEP_FLAGGED, $run['result']['rows']);
    }

    public function testHoursOfTheDayReadTheDaypart(): void
    {
        $reports = new FakeReports();
        $reports->daypart = array_map(
            static fn (int $h): array => ['hour_of_day' => $h, 'total_clicks' => 5, 'total_cost' => $h === 3 ? 400.0 : 50.0, 'total_leads' => $h === 3 ? 1 : 2, 'total_income' => 0.0],
            range(0, 23)
        );
        $reports->summary = ['total_cost' => 0.0];
        $run = self::runner($reports)->run(self::plan(), self::check('hours_of_day', ['cadence' => 'quarterly']), self::NOW, new \DateTimeZone('UTC'));
        self::assertSame([3], array_column($run['result']['rows'], 'id'));
        self::assertSame('03:00', $run['result']['rows'][0]['name']);
        self::assertSame('2026-09-03', $reports->asked[0]['time_from'], 'a quarter back');
    }

    /**
     * 200 checks of 30 rows, every row on target ($40 a conversion), spends
     * from $20 to $3,000: the old judging cut about one judged row in six
     * (any row that spent 1.5 × the target with no conversion, or one
     * conversion short) and scaled as many. Seeded, so the count is fixed.
     */
    public function testRowsOnTargetAreAlmostNeverCalled(): void
    {
        mt_srand(614);
        $calls = 0;
        $judged = 0;
        $checksWithACall = 0;
        for ($check = 0; $check < 200; $check++) {
            $rows = [];
            for ($i = 0; $i < 30; $i++) {
                $cost = round(exp(log(20) + (log(3000) - log(20)) * mt_rand() / mt_getrandmax()), 2);
                $rows[] = self::row($i + 1, $cost, self::poisson($cost / 40.0));
            }
            $reports = new FakeReports();
            $reports->pages = [$rows];
            $run = self::runner($reports)->run(self::plan(), self::check('budget_moves'), self::NOW, new \DateTimeZone('UTC'));
            $calls += $run['flagged_rows'];
            $judged += $run['result']['rows_judged'];
            $checksWithACall += $run['flagged_rows'] > 0 ? 1 : 0;
        }
        self::assertGreaterThan(4000, $judged);
        self::assertLessThan(0.01, $calls / $judged, "$calls of $judged rows on target were cut or scaled");
        self::assertLessThanOrEqual(20, $checksWithACall, 'at most one check in ten makes any call on rows that are all on target');
    }

    /**
     * Rows at twice the target are still found: a call where the spend is
     * enough to tell, a row to watch where it is not.
     */
    public function testRowsAtTwiceTheTargetAreCutOnceTheSpendTells(): void
    {
        mt_srand(6141);
        $cut = 0;
        $watched = 0;
        $big = 0;
        for ($check = 0; $check < 100; $check++) {
            $rows = [];
            foreach ([800.0, 1500.0, 3000.0, 100.0] as $i => $cost) {
                $rows[] = self::row($i + 1, $cost, self::poisson($cost / 80.0));
            }
            $reports = new FakeReports();
            $reports->pages = [$rows];
            $run = self::runner($reports)->run(self::plan(), self::check('wasted_spend'), self::NOW, new \DateTimeZone('UTC'));
            foreach ($run['result']['rows'] as $row) {
                $big += $row['cost'] >= 800 && $row['action'] === 'cut' ? 1 : 0;
                $cut += $row['action'] === 'cut' ? 1 : 0;
                $watched += $row['action'] === 'watch' ? 1 : 0;
            }
        }
        self::assertGreaterThan(240, $big, 'of 300 rows at twice the target that spent 20 or more targets\' worth');
        self::assertGreaterThan(0, $watched);
    }

    public function testSalesStillToComeAreAllowedFor(): void
    {
        $reports = new FakeReports();
        // Half of the window's eventual sales are in: 3 seen are 6 to come in all, $50 each.
        $reports->arrived = static fn (string $date): float => 0.5;
        $reports->pages = [[self::row(1, 300.0, 3), self::row(2, 300.0, 0)]];
        $run = self::runner($reports)->run(self::plan(), self::check('wasted_spend'), self::NOW, new \DateTimeZone('UTC'));

        self::assertSame(0.5, $run['result']['share_arrived']);
        self::assertSame([2], array_column($run['result']['rows'], 'id'), 'row 1 is $50 a sale once its sales are in, inside the $60 cut point');
        self::assertSame('cut', $run['result']['rows'][0]['action'], '0 where 3.75 of 7.5 are in by now');
        self::assertSame([['days' => 15]], $reports->lateAsked, 'from Nov 18 to today, Dec 2');
    }

    public function testTheShareArrivedIsWeightedBySpend(): void
    {
        $reports = new FakeReports();
        // Dec 1 is half in and holds three quarters of the spend; the rest is whole.
        $reports->arrived = static fn (string $date): float => $date === '2026-12-01' ? 0.5 : 1.0;
        $reports->dayCost = static fn (string $date): float => $date === '2026-12-01' ? 390.0 : 10.0;
        $reports->pages = [[self::row(1, 120.0, 3)]];
        $run = self::runner($reports)->run(self::plan(), self::check('wasted_spend'), self::NOW, new \DateTimeZone('UTC'));
        // 13 days × $10 + $390 × 0.5, over $520.
        self::assertSame(round((130 + 195) / 520, 4), $run['result']['share_arrived']);
    }

    public function testAWindowPastTheHorizonReadsNoLateSales(): void
    {
        $reports = new FakeReports();
        $reports->pages = [[self::row(1, 300.0, 0)]];
        $run = self::runner($reports)->run(self::plan(), self::check('wasted_spend', ['skip_recent_days' => 31]), self::NOW, new \DateTimeZone('UTC'));
        self::assertSame([], $reports->lateAsked);
        self::assertSame(1.0, $run['result']['share_arrived']);
    }

    public function testALateSalesAnswerWithoutTheCurveIsAFailure(): void
    {
        $reports = new FakeReports();
        $reports->pages = [[self::row(1, 300.0, 0)]];
        $reports->withoutCurve = true;
        $this->expectException(\UnexpectedValueException::class);
        self::runner($reports)->run(self::plan(), self::check('wasted_spend'), self::NOW, new \DateTimeZone('UTC'));
    }

    public function testAReturnIsTestedInTheChecksOwnOrderValue(): void
    {
        $plan = self::plan(['target_mode' => 'roas', 'target' => 3.0]);
        $reports = new FakeReports();
        // $100 orders. Row 1: 0.67x on $3,000 (90 orders' worth expected, 20 in); row 2: 2.5x on $200.
        $reports->pages = [[self::row(1, 3000.0, 20, 2000.0), self::row(2, 200.0, 5, 500.0), self::row(3, 1000.0, 50, 5000.0)]];
        $run = self::runner($reports)->run($plan, self::check('budget_moves', ['min_cost' => 50.0]), self::NOW, new \DateTimeZone('UTC'));
        self::assertSame([[1, 'cut'], [3, 'scale']], array_map(static fn (array $r): array => [$r['id'], $r['action']], $run['result']['rows']));
    }

    /** A return is not judged on part of what a row earned, nor its sales read into the order value. */
    public function testARowThatEarnedInAnotherCurrencyIsNotJudgedOnItsReturn(): void
    {
        $mixed = self::row(4, 3000.0, 30, 10.0) + ['other_currencies' => [['currency' => 'USD', 'conversions' => 29, 'amount' => 9000.0]]];
        $rows = [self::row(1, 3000.0, 20, 2000.0), self::row(2, 200.0, 5, 500.0), self::row(3, 1000.0, 50, 5000.0)];
        $check = self::check('budget_moves', ['min_cost' => 50.0]);
        $run = static function (string $mode, float $target, array $rows) use ($check): array {
            $reports = new FakeReports();
            $reports->pages = [$rows];

            return self::runner($reports)->run(self::plan(['target_mode' => $mode, 'target' => $target]), $check, self::NOW, new \DateTimeZone('UTC'))['result'];
        };
        $alone = $run('roas', 3.0, $rows);
        self::assertEquals(['rows_read' => 4, 'rows_in_other_currencies' => 1] + $alone, $run('roas', 3.0, [$mixed, ...$rows]));
        self::assertArrayNotHasKey('rows_in_other_currencies', $alone);
        $refunded = ['other_currencies' => [['currency' => 'USD', 'conversions' => 1, 'amount' => 0.0]]];
        self::assertEquals($alone, $run('roas', 3.0, [$rows[0] + $refunded, $rows[1], $rows[2]]), 'refunded in full, it is no revenue');
        self::assertSame(4, $run('cpa', 40.0, [$mixed, ...$rows])['rows_judged'], 'a cost per sale reads no revenue');
    }

    public function testAReturnWithNoOrderValueToReadIsOnlyWatched(): void
    {
        $plan = self::plan(['target_mode' => 'roas', 'target' => 3.0]);
        $reports = new FakeReports();
        $reports->pages = [[self::row(1, 5000.0, 0), self::row(2, 400.0, 0)]];
        $run = self::runner($reports)->run($plan, self::check('wasted_spend', ['min_cost' => 50.0]), self::NOW, new \DateTimeZone('UTC'));
        self::assertSame('clear', $run['status'], 'with no sale in the check, a sale\'s value is unknown');
        self::assertSame(['watch', 'watch'], array_column($run['result']['rows'], 'action'));
        self::assertNull($run['result']['rows'][0]['chance_if_on_target']);
    }

    private static function poisson(float $mu): int
    {
        $limit = exp(-$mu);
        if ($limit === 0.0) {
            return max(0, (int) round($mu + sqrt($mu) * sqrt(-2 * log(max(1e-12, mt_rand() / mt_getrandmax()))) * cos(2 * M_PI * mt_rand() / mt_getrandmax())));
        }
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= mt_rand() / mt_getrandmax();
        } while ($p > $limit);

        return $k - 1;
    }

    public function testPacingProjectsTheMonth(): void
    {
        $reports = new FakeReports();
        $reports->summary = ['total_cost' => 150.0, 'total_leads' => 3, 'total_income' => 0.0];
        // Dec 2: Dec 1 is the month so far, $150 a day projects $4,650 against $3,000.
        $run = self::runner($reports)->run(self::plan(), self::check('pacing'), self::NOW, new \DateTimeZone('UTC'));
        self::assertSame('flagged', $run['status']);
        self::assertSame(['2026-12-01', '2026-12-01'], [$reports->asked[0]['time_from'], $reports->asked[0]['time_to']]);
        self::assertSame(4650.0, $run['result']['projected']);
        self::assertSame(55.0, $run['result']['off_pct']);
        self::assertSame('over', $run['result']['direction']);
        self::assertSame(95.0, $run['result']['daily_budget_to_land'], '$2,850 left over 30 days');

        $reports->summary['total_cost'] = 100.0;
        $run = self::runner($reports)->run(self::plan(), self::check('pacing', ['pace_tolerance_pct' => 5.0]), self::NOW, new \DateTimeZone('UTC'));
        self::assertSame('clear', $run['status'], '$3,100 is within 5%');
        self::assertNull($run['result']['direction']);
    }

    public function testPacingOnTheFirstJudgesTheMonthJustEnded(): void
    {
        $reports = new FakeReports();
        $reports->summary = ['total_cost' => 2000.0, 'total_leads' => 3, 'total_income' => 0.0];
        $first = (new \DateTimeImmutable('2026-12-01 09:00', new \DateTimeZone('UTC')))->getTimestamp();
        $run = self::runner($reports)->run(self::plan(), self::check('pacing'), $first, new \DateTimeZone('UTC'));
        self::assertSame(['2026-11-01', '2026-11-30'], [$reports->asked[0]['time_from'], $reports->asked[0]['time_to']]);
        self::assertSame('under', $run['result']['direction']);
        self::assertNull($run['result']['daily_budget_to_land']);
    }

    public function testAPageCheckIsDueWithWhereItIsDone(): void
    {
        $run = self::runner(new FakeReports())->run(self::plan(), self::check('cohort_retention', ['cadence' => 'launch']), self::NOW, new \DateTimeZone('UTC'));
        self::assertSame('due', $run['status']);
        self::assertSame('Customer cohorts', $run['result']['title']);
        self::assertSame('p202 ltv cohorts', $run['result']['command']);
    }

    public function testACheckProsper202DoesNotDoIsUnavailable(): void
    {
        $run = self::runner(new FakeReports())->run(self::plan(), self::check('channel_mix', ['cadence' => 'launch']), self::NOW, new \DateTimeZone('UTC'));
        self::assertSame('unavailable', $run['status']);
        self::assertSame(0, $run['flagged_rows']);
    }

    public function testAnAnswerWithoutNumbersIsAFailureNotAZero(): void
    {
        $reports = new FakeReports();
        $reports->pages = [[['id' => 1, 'name' => 'x', 'total_cost' => '500', 'total_leads' => 0, 'total_income' => 0.0]]];
        $this->expectException(\UnexpectedValueException::class);
        self::runner($reports)->run(self::plan(), self::check('wasted_spend'), self::NOW, new \DateTimeZone('UTC'));
    }
}

final class FakeReports implements ReportReader
{
    /** @var list<list<array<string, mixed>>> */
    public array $pages = [];
    public bool $truncated = false;
    /** @var list<array<string, mixed>> */
    public array $daypart = [];
    /** @var array<string, mixed> */
    public array $summary = [];
    /** @var list<array<string, mixed>> */
    public array $asked = [];
    /** @var list<array<string, mixed>> */
    public array $lateAsked = [];
    /** @var (callable(string): float)|null the curve's share arrived by date; whole by default */
    public $arrived = null;
    /** @var (callable(string): float)|null each day's cost; $10 by default */
    public $dayCost = null;
    public bool $withoutCurve = false;

    public function breakdown(array $params): array
    {
        $this->asked[] = $params;
        $page = $this->pages[count($this->asked) - 1] ?? [];

        return ['data' => $page, 'truncated' => $this->truncated && $page !== []];
    }

    public function daypart(array $params): array
    {
        $this->asked[] = $params;

        return ['data' => $this->daypart];
    }

    public function summary(array $params): array
    {
        $this->asked[] = $params;

        return ['data' => $this->summary, 'currency' => 'USD'];
    }

    public function lateSales(array $params): array
    {
        $this->lateAsked[] = $params;
        $days = [];
        $today = new \DateTimeImmutable('2026-12-02');
        for ($i = $params['days'] - 1; $i >= 0; $i--) {
            $date = $today->modify("-$i days")->format('Y-m-d');
            $day = ['date' => $date, 'total_cost' => $this->dayCost === null ? 10.0 : ($this->dayCost)($date)];
            if (!$this->withoutCurve) {
                $day['curve_share_arrived'] = $this->arrived === null ? 1.0 : ($this->arrived)($date);
            }
            $days[] = $day;
        }

        return ['data' => ['days' => $days]];
    }
}
