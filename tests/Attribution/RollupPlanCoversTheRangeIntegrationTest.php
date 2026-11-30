<?php

declare(strict_types=1);

namespace Tests\Attribution;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionReports;
use Prosper202\Database\Connection;
use Prosper202\Report\RollupDirty;
use Tests\Support\Property;

/**
 * A report's rollup plan cuts the range it was asked for into parts that
 * neither overlap nor leave a second out (documentation/invariants/rollup.md,
 * ROLLUP-14 and ROLLUP-15).
 *
 * A plan answers a range from three places: day rows, hour rows and the
 * exact computation of what is left. A second in two of them is counted
 * twice; one in none is not counted. RollupPlanTest holds subtract(), the
 * arithmetic under the plan; this runs the plan itself
 * (AttributionReports::rollupPlan(), read through reflection, on a state
 * row and marks written to a scratch database) for EVERY range whose two
 * ends are each on an hour, one second after or one second before, over
 * fifty hours that hold two UTC midnights, the built frontier and three
 * marks: 11,325 ranges, each asserted second for second by interval
 * arithmetic. Then RollupDirty::hourRuns(), which writes the marks a plan
 * reads, for every set of eight hours.
 *
 * A proof for these ranges and this state, nothing wider: not the day
 * dimension (its hours across local dates are held by RollupPlanTest and
 * RollupMatchesFullComputationTest), and not a range starting before 1970.
 *
 * @group integration
 */
final class RollupPlanCoversTheRangeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990971;
    private const OTHER = 990972;
    /** A UTC midnight, in hours since 1970: the fifty hours start six before it. */
    private const DAY = 20000 * 24;
    private const FIRST_HOUR = self::DAY - 6;
    private const HOURS = 50;
    /** Built up to here: hours 0 to 40 of the fifty are summed. */
    private const BUILT = self::FIRST_HOUR + 41;
    /** The marks: one hour, a run inside the whole day, and one that runs past the frontier. */
    private const DIRTY = [[self::FIRST_HOUR + 3, self::FIRST_HOUR + 3], [self::DAY + 30, self::DAY + 31], [self::BUILT - 2, self::BUILT + 50]];

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            self::cleanUp();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
    }

    private static function cleanUp(): void
    {
        foreach ([self::USER, self::OTHER] as $user) {
            foreach (['202_attribution_rollup_state', '202_attribution_rollup_dirty', '202_attribution_rollup_dirty_clicks'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $user");
            }
        }
    }

    private static function isDirty(int $hour): bool
    {
        foreach (self::DIRTY as [$a, $b]) {
            if ($hour >= $a && $hour <= $b) {
                return true;
            }
        }

        return false;
    }

    public function testEveryRangeIsCutIntoDaysHoursAndExactSecondsWithNoOverlapAndNoGap(): void
    {
        self::row('202_attribution_rollup_state', ['user_id' => self::USER, 'built_through_hour' => self::BUILT, 'updated_at' => 1]);
        $conn = new Connection(self::requireScratch());
        foreach (self::DIRTY as [$a, $b]) {
            RollupDirty::hours($conn, self::USER, $a, $b);
        }
        // Another account's mark over everything: no plan of USER's may read it.
        RollupDirty::hours($conn, self::OTHER, 0, self::BUILT + 100);

        $reports = new AttributionReports($conn);
        $plan = new \ReflectionMethod($reports, 'rollupPlan');
        $plan->setAccessible(true);

        $ends = [];
        for ($h = 0; $h < self::HOURS; $h++) {
            foreach ([0, 1, 3599] as $second) {
                $ends[] = (self::FIRST_HOUR + $h) * 3600 + $second;
            }
        }
        $domain = static function () use ($ends): \Generator {
            foreach ($ends as $i => $from) {
                for ($j = $i; $j < count($ends); $j++) {
                    yield [$from, $ends[$j]];
                }
            }
        };

        $served = 0;
        $checked = Property::exhaust(
            'a plan\'s days, hours and exact seconds are the range, each second once',
            $domain(),
            static function (array $range) use ($plan, $reports, &$served): void {
                [$from, $to] = $range;
                $p = $plan->invoke($reports, self::USER, false, [], 0, 'campaign', $from, $to);

                // The hours a plan may serve: wholly inside the range, summed, and not marked.
                $eligible = [];
                for ($h = intdiv($from + 3599, 3600); ($h + 1) * 3600 - 1 <= $to; $h++) {
                    if ($h < self::BUILT && !self::isDirty($h)) {
                        $eligible[] = $h;
                    }
                }
                if ($p === null) {
                    self::assertSame([], $eligible, 'no plan, though hours could be served');

                    return;
                }
                $served++;

                $fromRollup = [];
                foreach ($p['days'] as $d) {
                    for ($h = $d * 24; $h < $d * 24 + 24; $h++) {
                        self::assertArrayNotHasKey($h, $fromRollup, "hour $h is in two day rows");
                        $fromRollup[$h] = true;
                    }
                }
                foreach ($p['hourRuns'] as [$a, $b]) {
                    self::assertLessThanOrEqual($b, $a);
                    for ($h = $a; $h <= $b; $h++) {
                        self::assertArrayNotHasKey($h, $fromRollup, "hour $h is read from a day row and an hour row");
                        $fromRollup[$h] = true;
                    }
                }
                ksort($fromRollup);
                self::assertSame($eligible, array_keys($fromRollup), 'the hours read from the rollup');
                self::assertSame(max($eligible), $p['maxHour']);

                // Seconds: the rollup's hours and the exact ranges tile [from, to].
                $parts = $p['exact'];
                foreach (array_keys($fromRollup) as $h) {
                    $parts[] = [$h * 3600, $h * 3600 + 3599];
                }
                usort($parts, static fn (array $x, array $y): int => $x[0] <=> $y[0]);
                $next = $from;
                foreach ($parts as [$a, $b]) {
                    self::assertSame($next, $a, $a < $next ? "second $a is counted twice" : "second $next is not counted");
                    self::assertGreaterThanOrEqual($a, $b);
                    $next = $b + 1;
                }
                self::assertSame($to + 1, $next, 'the parts end where the range does');
            }
        );
        self::assertSame(150 * 151 / 2, $checked);
        self::assertGreaterThan(9000, $served, 'most ranges are served from the rollup, or nothing was checked');
    }

    /** ROLLUP-15: the marks hourRuns() writes are the hours it was given, as maximal runs, for every set of eight hours. */
    public function testHourRunsMarksExactlyTheHoursGivenForEverySetOfEight(): void
    {
        $conn = new Connection(self::requireScratch());
        $checked = Property::exhaust(
            'hourRuns() marks the hours given, each once, in maximal runs',
            range(1, 255),
            static function (int $set) use ($conn): void {
                self::q('DELETE FROM 202_attribution_rollup_dirty WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ')');
                $hours = [];
                for ($bit = 0; $bit < 8; $bit++) {
                    if (($set >> $bit) & 1) {
                        $hours[] = self::DAY + $bit;
                    }
                }
                // Given unsorted, with a repeat, beside another account's one hour.
                $given = array_merge(array_reverse($hours), [$hours[0]]);
                $written = RollupDirty::hourRuns($conn, [self::USER => $given, self::OTHER => [self::DAY + 3]]);

                $result = self::$db->query('SELECT hour_from, hour_to FROM 202_attribution_rollup_dirty WHERE user_id = '
                    . self::USER . ' ORDER BY hour_from');
                self::assertInstanceOf(\mysqli_result::class, $result);
                $marked = [];
                $previousEnd = null;
                $rows = $result->fetch_all();
                foreach ($rows as [$a, $b]) {
                    self::assertLessThanOrEqual((int) $b, (int) $a);
                    if ($previousEnd !== null) {
                        self::assertGreaterThan($previousEnd + 1, (int) $a, 'two runs touch or overlap');
                    }
                    $previousEnd = (int) $b;
                    for ($h = (int) $a; $h <= (int) $b; $h++) {
                        $marked[] = $h;
                    }
                }
                self::assertSame($hours, $marked);
                self::assertSame(count($rows) + 1, $written, 'the count answered is the marks written, the other account\'s one included');
            }
        );
        self::assertSame(255, $checked);
    }
}
