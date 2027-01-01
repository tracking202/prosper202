<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\RequestFlagsRetention;
use Prosper202\Database\Connection;

/**
 * Clicks' request headers (202_click_request_flags) aged out ahead of their
 * clicks by user 1's user_request_headers_days, on a real server: a row
 * recorded before the cutoff goes and its click stays, one at the cutoff
 * stays, a backlog drains in batches across runs, an install whose owner has
 * no preferences row keeps the default, and a stored value that is not a
 * number of days deletes nothing.
 *
 * The clock is in 2001, so the cutoffs fall before any row another class
 * writes into the shared scratch database.
 *
 * @group integration
 */
final class RequestFlagsRetentionIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const FIRST_CLICK = 99081101;

    /** 2001-09-09 01:46:40 UTC. */
    private const NOW = 1_000_000_000;

    /** Midnight UTC that began 2001-09-07: the cutoff of 2 days at NOW. */
    private const TWO_DAY_CUTOFF = 999_820_800;

    /** @var array<string, string|null>|null user 1's preferences row before the class ran */
    private static ?array $ownerPrefs = null;

    private string $zone = 'UTC';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $result = self::$db->query('SELECT * FROM 202_users_pref WHERE user_id = 1');
        self::assertInstanceOf(\mysqli_result::class, $result);
        self::$ownerPrefs = $result->fetch_assoc();
        self::cleanUp();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::cleanUp();
        self::q('DELETE FROM 202_users_pref WHERE user_id = 1');
        if (self::$ownerPrefs !== null) {
            self::row('202_users_pref', self::$ownerPrefs);
        }
        self::$db->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        $this->zone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
    }

    private static function cleanUp(): void
    {
        $range = 'BETWEEN ' . self::FIRST_CLICK . ' AND ' . (self::FIRST_CLICK + 99);
        self::q("DELETE FROM 202_click_request_flags WHERE click_id $range");
        self::q("DELETE FROM 202_clicks WHERE click_id $range");
    }

    private static function ownerDays(?int $days): void
    {
        self::q('DELETE FROM 202_users_pref WHERE user_id = 1');
        if ($days !== null) {
            self::q("INSERT INTO 202_users_pref (user_id, user_request_headers_days) VALUES (1, $days)");
        }
    }

    private static function flags(int $clickId, int $recordedAt): void
    {
        self::q('INSERT INTO 202_click_request_flags (click_id, entry, flags, recorded_at)'
            . " VALUES ($clickId, 1, 0, $recordedAt)");
    }

    /** @return list<int> the class's clicks that still have headers */
    private static function kept(): array
    {
        $result = self::$db->query('SELECT click_id FROM 202_click_request_flags WHERE click_id BETWEEN '
            . self::FIRST_CLICK . ' AND ' . (self::FIRST_CLICK + 99) . ' ORDER BY click_id');
        self::assertInstanceOf(\mysqli_result::class, $result);

        $rows = $result->fetch_all(MYSQLI_ASSOC);

        return array_map(static fn (array $r): int => (int) $r['click_id'], $rows);
    }

    private static function retention(
        int $batch = RequestFlagsRetention::BATCH,
        ?callable $clock = null,
    ): RequestFlagsRetention {
        return new RequestFlagsRetention(new Connection(self::$db), $batch, $clock ?? static fn (): int => self::NOW);
    }

    public function testHeadersBeforeTheCutoffGoAndTheirClicksStay(): void
    {
        self::ownerDays(2);
        $old = self::FIRST_CLICK;
        self::flags($old, self::TWO_DAY_CUTOFF - 1);
        self::flags($old + 1, self::TWO_DAY_CUTOFF);
        self::flags($old + 2, self::NOW);
        self::q('INSERT INTO 202_clicks (click_id, user_id, ppc_account_id, click_cpc, click_time)'
            . " VALUES ($old, 1, 0, 0, "
            . (self::TWO_DAY_CUTOFF - 1) . ')');

        $report = self::retention()->run(self::NOW + 60);

        self::assertSame(2, $report['days']);
        self::assertSame(self::TWO_DAY_CUTOFF, $report['cutoff']);
        self::assertSame(1, $report['rows']);
        self::assertTrue($report['complete']);
        self::assertSame([$old + 1, $old + 2], self::kept());
        $click = self::$db->query("SELECT COUNT(*) AS n FROM 202_clicks WHERE click_id = $old");
        self::assertInstanceOf(\mysqli_result::class, $click);
        self::assertSame('1', $click->fetch_assoc()['n'], 'the click itself is click retention\'s to delete');
    }

    public function testABacklogDrainsInBatchesUpToTheDeadlineAndThenOnTheNextRun(): void
    {
        self::ownerDays(2);
        for ($i = 0; $i < 5; $i++) {
            self::flags(self::FIRST_CLICK + $i, self::TWO_DAY_CUTOFF - 100 + $i);
        }
        self::flags(self::FIRST_CLICK + 10, self::NOW);
        // Each read of the clock is a second later: the cutoff, then a
        // check before each batch; a deadline 3 seconds on allows two.
        $tick = self::NOW;
        $clock = static function () use (&$tick): int {
            return $tick++;
        };

        $first = self::retention(2, $clock)->run(self::NOW + 3);

        self::assertSame(4, $first['rows']);
        self::assertSame(2, $first['batches']);
        self::assertFalse($first['complete']);
        self::assertSame([self::FIRST_CLICK + 4, self::FIRST_CLICK + 10], self::kept(), 'oldest first');

        $second = self::retention(2)->run(self::NOW + 60);

        self::assertSame(1, $second['rows']);
        self::assertTrue($second['complete']);
        self::assertSame([self::FIRST_CLICK + 10], self::kept());
    }

    public function testAnOwnerWithNoPreferencesRowKeepsTheDefault(): void
    {
        self::ownerDays(null);
        $cutoff = self::NOW - (self::NOW % 86400) - RequestFlagsRetention::DEFAULT_DAYS * 86400;
        self::flags(self::FIRST_CLICK, $cutoff - 1);
        self::flags(self::FIRST_CLICK + 1, $cutoff);

        $report = self::retention()->run(self::NOW + 60);

        self::assertSame(RequestFlagsRetention::DEFAULT_DAYS, $report['days']);
        self::assertSame($cutoff, $report['cutoff']);
        self::assertSame([self::FIRST_CLICK + 1], self::kept());
    }

    public function testANewPreferencesRowHoldsTheDefault(): void
    {
        self::q('DELETE FROM 202_users_pref WHERE user_id = 1');
        self::q('INSERT INTO 202_users_pref (user_id) VALUES (1)');

        self::assertSame(RequestFlagsRetention::DEFAULT_DAYS, self::retention()->ownerDays());
    }

    public function testAStoredValueThatIsNotANumberOfDaysDeletesNothing(): void
    {
        self::ownerDays(0);
        self::flags(self::FIRST_CLICK, 1);

        try {
            self::retention()->run(self::NOW + 60);
            self::fail('a stored 0 must not be read as a number of days');
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString('user_request_headers_days is 0', $e->getMessage());
        }
        self::assertSame([self::FIRST_CLICK], self::kept());
    }

    public function testTheDeleteWalksTheRecordedAtIndex(): void
    {
        $first = self::FIRST_CLICK;
        $last = $first + 8192;
        $fresh = [];
        for ($click = $first + 1; $click <= $last; $click++) {
            $recordedAt = self::TWO_DAY_CUTOFF + ($click - $first) * 15;
            $fresh[] = "($click, 1, 0, $recordedAt)";
        }

        try {
            // Expire a small tail of a populated table, where an index range matters.
            self::flags($first, self::TWO_DAY_CUTOFF - 1);
            self::q('INSERT INTO 202_click_request_flags (click_id, entry, flags, recorded_at) VALUES '
                . implode(', ', $fresh));
            self::q('ANALYZE TABLE 202_click_request_flags');

            $result = self::$db->query('EXPLAIN DELETE FROM 202_click_request_flags WHERE recorded_at < '
                . self::TWO_DAY_CUTOFF . ' ORDER BY recorded_at LIMIT ' . RequestFlagsRetention::BATCH);
            self::assertInstanceOf(\mysqli_result::class, $result);
            $plan = $result->fetch_assoc();

            self::assertSame('recorded_at', $plan['key'], 'plan: ' . json_encode($plan));
        } finally {
            self::q("DELETE FROM 202_click_request_flags WHERE click_id BETWEEN $first AND $last");
        }
    }
}
