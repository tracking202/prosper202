<?php

declare(strict_types=1);

namespace Tests\Attribution;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionRollup;
use Prosper202\Database\Connection;
use Prosper202\Report\RollupDirty;
use Tests\Support\Property;

/**
 * A change that commits while the rollup is re-summing its hour is either in
 * the sums or still marked when the rebuild ends (AttributionRollup rule 3;
 * documentation/invariants/rollup.md, ROLLUP-16).
 *
 * The rebuild reads the marks it will consume, then the data, and deletes
 * only the marks it read. Were the data read first, or every mark of the
 * hour deleted, a cost updated in between would be summed at its old value
 * in an hour left clean, and every report would read it stale for good.
 *
 * The second writer is real and on its own connection: it updates a click's
 * cost and marks the hour in one transaction (as CpcUpdate does), and it runs
 * at each point where the rebuild reads its clock — before the marks are
 * read, between the marks and the data, and inside the transaction after the
 * sums were read. Every such point is run. That is every point this test can
 * reach, not every interleaving of the two connections.
 *
 * @group integration
 */
final class RollupRebuildLeavesLaterMarksIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990981;
    private const CLICK = 99098101;
    /** A sealed hour long ago, and a frontier past it. */
    private const HOUR = 480_000;
    private const NOW = (self::HOUR + 100) * 3600;

    private static ?\mysqli $second = null;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        self::$second = mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::$second->query('SET SESSION innodb_lock_wait_timeout = 5');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
        self::$second?->close();
        self::$second = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    private static function cleanUp(): void
    {
        foreach (['202_attribution_rollup_state', '202_attribution_rollup_dirty', '202_attribution_rollup_dirty_clicks',
            '202_attribution_rollup', '202_clicks'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    private static function seed(): void
    {
        self::cleanUp();
        self::row('202_attribution_rollup_state', ['user_id' => self::USER, 'built_through_hour' => self::HOUR + 50, 'updated_at' => 1]);
        self::row('202_clicks', ['click_id' => self::CLICK, 'user_id' => self::USER, 'aff_campaign_id' => 7, 'landing_page_id' => 0,
            'ppc_account_id' => 0, 'click_cpc' => '1.00000', 'click_payout' => '0', 'click_time' => self::HOUR * 3600 + 5]);
        RollupDirty::hours(new Connection(self::$db), self::USER, self::HOUR, self::HOUR);
    }

    /** @return ?string the hour's summed cost by campaign, null when it has no row */
    private static function summedCost(): ?string
    {
        $result = self::$db->query('SELECT cost FROM 202_attribution_rollup WHERE user_id = ' . self::USER
            . ' AND part = ' . AttributionRollup::PART_COST . ' AND dim = ' . AttributionRollup::DIMENSION_CODES['campaign']
            . ' AND grain = ' . AttributionRollup::GRAIN_HOUR . ' AND bucket = ' . self::HOUR);
        self::assertInstanceOf(\mysqli_result::class, $result, self::$db->error);
        $rows = $result->fetch_all();
        self::assertLessThanOrEqual(1, count($rows));

        return $rows === [] ? null : (string) $rows[0][0];
    }

    private static function marks(): int
    {
        $result = self::$db->query('SELECT COUNT(*) FROM 202_attribution_rollup_dirty WHERE user_id = ' . self::USER
            . ' AND hour_from <= ' . self::HOUR . ' AND hour_to >= ' . self::HOUR);
        self::assertInstanceOf(\mysqli_result::class, $result, self::$db->error);

        return (int) $result->fetch_row()[0];
    }

    /** The second writer: the click's cost and its mark, in one transaction, committed. */
    private static function costChanges(): void
    {
        $conn = new Connection(self::$second);
        $conn->transaction(static function () use ($conn): void {
            $stmt = $conn->prepareWrite("UPDATE 202_clicks SET click_cpc = '3.00000' WHERE click_id = " . self::CLICK);
            $conn->executeUpdate($stmt);
            RollupDirty::clickCost($conn, self::CLICK);
        });
    }

    public function testACostChangedAtAnyPointOfTheRebuildIsSummedOrStillMarked(): void
    {
        // How often one rebuild reads its clock: the points the second writer can run at.
        self::seed();
        $reads = 0;
        (new AttributionRollup(new Connection(self::$db), static function () use (&$reads): int {
            $reads++;

            return self::NOW;
        }))->rebuildDirty(self::USER, self::NOW + 60);
        self::assertSame('1.00000', self::summedCost(), 'the rebuild summed the hour');
        self::assertSame(0, self::marks());
        self::assertGreaterThanOrEqual(3, $reads, 'before the marks, between marks and data, and inside the transaction');

        $inside = 0;
        $checked = Property::exhaust(
            'a cost changed while its hour is re-summed is summed or still marked',
            range(1, $reads),
            static function (int $at) use (&$inside): void {
                self::seed();
                $n = 0;
                $rollup = new AttributionRollup(new Connection(self::$db), static function () use (&$n, $at): int {
                    if (++$n === $at) {
                        self::costChanges();
                    }

                    return self::NOW;
                });
                $rollup->rebuildDirty(self::USER, self::NOW + 60);

                $cost = self::summedCost();
                self::assertNotNull($cost, "point $at: the hour was summed");
                if ($cost !== '3.00000') {
                    $inside++;
                    self::assertSame('1.00000', $cost);
                    self::assertGreaterThan(0, self::marks(), "point $at: the old cost is summed and the hour is clean");
                }

                // And the next run brings it to the new cost and consumes the mark.
                (new AttributionRollup(new Connection(self::$db), static fn (): int => self::NOW))->rebuildDirty(self::USER, self::NOW + 60);
                self::assertSame('3.00000', self::summedCost(), "point $at: after the next run");
                self::assertSame(0, self::marks(), "point $at: after the next run");
            }
        );
        self::assertSame($reads, $checked);
        self::assertGreaterThan(0, $inside, 'no point was after the sums were read: the snapshot half was not exercised');
    }
}
