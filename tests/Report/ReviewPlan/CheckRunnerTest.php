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
            self::row(1, 500.0, 2),   // $250 a conversion: cut
            self::row(2, 300.0, 0),   // spent with nothing: cut
            self::row(3, 100.0, 4),   // $25: scale, but wasted_spend only cuts
            self::row(4, 80.0, 1),    // $80: cut
            self::row(5, 59.0, 0),    // under the $60 it takes to judge
        ]];
        $run = self::runner($reports)->run(self::plan(), self::check('wasted_spend'), self::NOW, new \DateTimeZone('UTC'));

        self::assertSame('flagged', $run['status']);
        self::assertSame(3, $run['flagged_rows']);
        self::assertSame([1, 2, 4], array_column($run['result']['rows'], 'id'));
        self::assertSame(['cut', 'cut', 'cut'], array_column($run['result']['rows'], 'action'));
        self::assertSame(250.0, $run['result']['rows'][0]['cpa']);
        self::assertNull($run['result']['rows'][1]['cpa']);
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
        $reports->pages = [[self::row(1, 500.0, 2), self::row(3, 100.0, 4), self::row(6, 90.0, 2)]];
        $run = self::runner($reports)->run(self::plan(), self::check('budget_moves', ['skip_recent_days' => 3]), self::NOW, new \DateTimeZone('UTC'));

        self::assertSame(['cut', 'scale'], array_column($run['result']['rows'], 'action'));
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
        $run = self::runner($reports)->run(self::plan(), self::check('hours_of_day', ['cadence' => 'quarterly']), self::NOW, new \DateTimeZone('UTC'));
        self::assertSame([3], array_column($run['result']['rows'], 'id'));
        self::assertSame('03:00', $run['result']['rows'][0]['name']);
        self::assertSame('2026-09-03', $reports->asked[0]['time_from'], 'a quarter back');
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
}
