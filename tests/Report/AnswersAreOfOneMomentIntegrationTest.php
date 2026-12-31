<?php

declare(strict_types=1);

namespace Tests\Report;

use Api\V3\Controllers\AccountHealthController;
use Api\V3\Controllers\BudgetCurvesController;
use Api\V3\Controllers\ChannelMixController;
use Api\V3\Controllers\FatigueController;
use Api\V3\Controllers\PacingController;
use Api\V3\Controllers\PaybackController;
use Api\V3\Controllers\PlatformClaimsController;
use Api\V3\Controllers\ReportsController;
use Api\V3\Support\BidReport;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Report\Fatigue\Learning\FatigueLearningStore;
use Prosper202\Report\ReviewPlan\ReviewPlanRunner;
use Prosper202\Report\ReviewPlan\ReviewPlanStore;
use Tests\Support\SnapshotWatch;
use Tracking202\Analyze\PublishersReport;

/**
 * An answer put together from several reads is of one moment, on a real
 * server: every read of clicks, sales or spend for it is in one snapshot,
 * and a sale recorded between two of them is in all of its figures or none.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*).
 *
 * @group integration
 */
final class AnswersAreOfOneMomentIntegrationTest extends TestCase
{
    use CurrencySplitFixture;
    use ScratchReportDatabase;

    private const array WINDOW = ['time_from' => '1772409600', 'time_to' => '1773014399'];

    /** The day after the window. */
    private const int NOW = self::TO + 3600;

    /** A Google Ads export of the window, with a keyword to judge. */
    private const string EXPORT = "Keyword report\n\"March 2, 2026 - March 8, 2026\"\n"
        . "Keyword,Match type,Campaign,Clicks,Impressions,Currency code,Cost,Conversions,Conv. value\n"
        . "roof repair,Exact match,Alpha,40,900,USD,60.00,0,0\n"
        . "roof cost,Exact match,Beta,40,900,USD,80.00,10,900\n";

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/tracking202/analyze/PublishersReport.php';
        if (self::connectScratch()) {
            self::q("SET SESSION sql_mode = ''"); // as the app's connection has it
            self::seedCurrencies();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::q('DELETE FROM 202_review_plan_runs WHERE user_id = ' . self::PLAIN);
            self::q('DELETE FROM 202_review_plan_checks WHERE user_id = ' . self::PLAIN);
            self::q('DELETE FROM 202_review_plans WHERE user_id = ' . self::PLAIN);
            self::clearCurrencies();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    /** @return array<string, array{\Closure(\mysqli, int): mixed}> */
    public static function answers(): array
    {
        $report = static fn (\Closure $read): array => [static fn (\mysqli $db, int $user): mixed => $read(new ReportsController($db, $user))];
        $source = ['ppc_network_id' => (string) self::PLAIN];

        return [
            'claims' => [self::claims(...)],
            'account health' => [self::health(...)],
            'budget curves' => [self::budget(...)],
            'channel mix' => [self::mix(...)],
            'pacing' => [self::pacing(...)],
            'publishers' => [static fn (\mysqli $db, int $user): array => PublishersReport::read($db, $user, self::FROM, self::TO)],
            'target bids' => [self::bids(...)],
            'payback' => [static fn (\mysqli $db, int $user): array => (new PaybackController($db, $user))
                ->payback(self::WINDOW + ['gross_margin_pct' => '80'], self::NOW)],
            'fatigue' => [static fn (\mysqli $db, int $user): array => (new FatigueController($db, $user))->fatigue(self::WINDOW + ['by' => 'c1'])],
            'fatigue, by ad' => [static fn (\mysqli $db, int $user): array => (new FatigueController($db, $user))->fatigue(self::WINDOW + ['by' => 'ad'])],
            'fatigue learning' => [static fn (\mysqli $db, int $user): bool => (new FatigueController($db, $user))
                ->learnInto(new FatigueLearningStore(new Connection($db)), self::NOW)],
            'fatigue, no dimension asked' => [static fn (\mysqli $db, int $user): array => (new FatigueController($db, $user))->fatigue(self::WINDOW)],
            'salesBySource' => $report(static fn (ReportsController $r): array => $r->salesBySource(self::WINDOW)),
            'breakdownPages' => $report(static fn (ReportsController $r): array => $r->breakdownPages(self::WINDOW + ['breakdown' => 'campaign'], 2)),
            'waste' => $report(static fn (ReportsController $r): array => $r->waste(self::WINDOW + ['breakdown' => 'campaign'], self::NOW)),
            'pacingDays' => $report(static fn (ReportsController $r): array => $r->pacingDays(self::WINDOW + ['interval' => 'day'])),
            'channelMixTotals' => $report(static fn (ReportsController $r): array => $r->channelMixTotals(self::WINDOW + ['interval' => 'week'])),
            'weekpart' => $report(static fn (ReportsController $r): array => $r->weekpart(self::WINDOW)),
            'salesDelayCurve' => $report(static fn (ReportsController $r): mixed => $r->salesDelayCurve([], self::NOW, 30, 90)),
            'salesArrived' => $report(static fn (ReportsController $r): array => $r->salesArrived($source, self::FROM, self::TO, 2, self::NOW)),
            'botClicks' => $report(static fn (ReportsController $r): array => $r->botClicks(self::WINDOW)),
            'hourByDay' => $report(static fn (ReportsController $r): array => $r->hourByDay(self::WINDOW, self::NOW)),
            'geo' => $report(static fn (ReportsController $r): array => $r->geo(self::WINDOW, self::NOW)),
        ];
    }

    /**
     * @dataProvider answers
     * @param \Closure(\mysqli, int): mixed $read
     */
    public function testEveryReadOfOneAnswerIsInOneSnapshot(\Closure $read): void
    {
        $db = new SnapshotWatch();
        try {
            $read($db, self::PLAIN);
        } finally {
            $db->close();
        }
        self::assertSame([], $db->outside, 'read outside a snapshot');
        self::assertSame(1, $db->snapshots);
        self::assertGreaterThan(0, $db->inside, 'the answer read clicks, sales or spend');
    }

    public function testEveryReadOfAReviewPlanCheckIsInOneSnapshot(): void
    {
        $store = new ReviewPlanStore(new Connection(self::$db));
        $plan = $store->create(self::PLAIN, ['name' => 'P', 'target_mode' => 'cpa', 'target' => 40.0, 'monthly_budget' => 3000.0, 'currency' => 'USD',
            'checks' => [['check' => 'wasted_spend', 'position' => 0, 'cadence' => 'weekly', 'lookback_days' => 7, 'skip_recent_days' => null, 'min_cost' => null,
                'min_conversions' => null, 'cut_multiple' => null, 'scale_multiple' => null, 'pace_tolerance_pct' => null]]], self::NOW, new \DateTimeZone('UTC'));
        $db = new SnapshotWatch();
        try {
            $runs = (new ReviewPlanRunner(new Connection($db), $db, dirname(__DIR__, 2)))->runNow(self::PLAIN, $plan, null, self::NOW);
        } finally {
            $db->close();
        }
        self::assertSame(['clear'], array_column($runs ?? [], 'status'), json_encode($runs) ?: '');
        self::assertSame([], $db->outside, 'read outside a snapshot');
        self::assertSame(1, $db->snapshots);
        self::assertGreaterThan(1, $db->inside, 'the check read more than once');
    }

    /** @return array<string, array{\Closure(\mysqli, int): array<mixed>, int}> each reader, and the statement its snapshot is taken at */
    public static function answersThatShowASale(): array
    {
        return [
            'claims' => [self::claims(...), 2],
            'account health' => [self::health(...), 5],
            'budget curves' => [self::budget(...), 1],
            'channel mix' => [self::mix(...), 2],
            'pacing' => [self::pacing(...), 2],
            'publishers' => [static fn (\mysqli $db, int $user): array => PublishersReport::read($db, $user, self::FROM, self::TO), 1],
            'target bids' => [self::bids(...), 1],
        ];
    }

    /**
     * @dataProvider answersThatShowASale
     * @param \Closure(\mysqli, int): array<mixed> $read
     */
    public function testASaleRecordedBetweenTheReadsIsInNoneOfTheAnswer(\Closure $read, int $first): void
    {
        self::assertASaleMeanwhileIsNoPartOf(self::PLAIN, 'EUR', static fn (\mysqli $db): array => $read($db, self::PLAIN), $first);
    }

    /** @return array<string, mixed> */
    private static function claims(\mysqli $db, int $user): array
    {
        return (new PlatformClaimsController($db, $user))->claims(self::WINDOW + ['claimed_conversions' => "$user:4", 'claimed_revenue' => "$user:80"]);
    }

    /** @return array<string, mixed> */
    private static function health(\mysqli $db, int $user): array
    {
        return (new AccountHealthController($db, $user, null, self::NOW))->check(['export' => self::EXPORT, 'ppc_network_id' => $user]);
    }

    /** @return array<string, mixed> */
    private static function budget(\mysqli $db, int $user): array
    {
        return (new BudgetCurvesController($db, $user, null, self::NOW, 'UTC'))->curves(['time_from' => '2026-02-09', 'time_to' => '2026-03-08', 'group_by' => 'ppc_network']);
    }

    /** @return array<string, mixed> */
    private static function mix(\mysqli $db, int $user): array
    {
        return (new ChannelMixController($db, $user, null, self::NOW))->channelMix([]);
    }

    /** @return array<string, mixed> */
    private static function pacing(\mysqli $db, int $user): array
    {
        return (new PacingController($db, $user, null, self::NOW))->pacing(['budget' => '100']);
    }

    /** @return array<string, mixed> */
    private static function bids(\mysqli $db, int $user): array
    {
        return (new BidReport($db, $user, self::NOW))->read(self::WINDOW + ['aff_campaign_id' => (string) ($user * 10 + 1)]);
    }
}
