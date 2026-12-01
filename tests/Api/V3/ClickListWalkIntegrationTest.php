<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ClicksController;
use PHPUnit\Framework\TestCase;

/**
 * Reading GET /clicks page by page answers every row of the list once
 * (documentation/invariants/api.md, API-11b).
 *
 * 202_clicks has one row per visit and no unique key, and rows written
 * before 1.9.79 can share a click and a second. Ordered by time and click
 * only, such rows tied, and the server sorted the ties differently for each
 * page: four visits with payouts 1 to 4 answered 2, 3, 3, 4 by pages of one.
 * The forced case is here on the real controller and the installed table,
 * with two visits equal in every column besides, and the walk is run for
 * every page size from 1 to one past the list's length.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*); writes
 * user 7107's clicks.
 *
 * @group integration
 */
final class ClickListWalkIntegrationTest extends TestCase
{
    use CrudResourceFixtures;

    private const USER = 7107;
    private const CLICK_IDS = [990710701, 990710702, 990710703];

    public static function setUpBeforeClass(): void
    {
        self::connectCrudDatabase();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clear();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::clear();
    }

    private static function clear(): void
    {
        self::$db->query('DELETE FROM 202_clicks WHERE user_id = ' . self::USER);
    }

    /** @param array<string, int|string> $row */
    private static function insert(array $row): void
    {
        $row += ['user_id' => self::USER, 'ppc_account_id' => 0, 'click_cpc' => '0.10000'];
        $columns = implode(', ', array_keys($row));
        $marks = implode(', ', array_fill(0, count($row), '?'));
        $stmt = self::$db->prepare("INSERT INTO 202_clicks ($columns) VALUES ($marks)");
        $values = array_values(array_map('strval', $row));
        $stmt->bind_param(str_repeat('s', count($values)), ...$values);
        $stmt->execute();
        $stmt->close();
    }

    /** @return list<string> each row of the answer as its JSON */
    private static function page(int $limit, int $offset): array
    {
        $answer = (new ClicksController(self::$db, self::USER))->list(['limit' => (string) $limit, 'offset' => (string) $offset]);

        return array_map(static fn (array $row): string => (string) json_encode($row), $answer['data']);
    }

    /**
     * The list's order on the bare table, where MariaDB sorts a LIMIT by a
     * priority queue that leaves ties in no fixed order: ordered by time and
     * click only, pages of two of six tied rows read 6,2 / 2,3 / 3,4 … and
     * payout 1 was on none. The plan the controller's joins get happened to
     * keep ties in one order here; nothing promises it.
     */
    public function testTheListOrderWalksTiedRowsOnceWhateverThePlan(): void
    {
        $second = time() - 600;
        foreach ([1, 2, 3, 4, 5, 6] as $payout) {
            self::insert(['click_id' => self::CLICK_IDS[0], 'click_time' => $second, 'click_payout' => $payout]);
        }
        self::insert(['click_id' => self::CLICK_IDS[0], 'click_time' => $second, 'click_payout' => 7]);
        self::insert(['click_id' => self::CLICK_IDS[0], 'click_time' => $second, 'click_payout' => 7]);
        $order = (string) (new \ReflectionClassConstant(ClicksController::class, 'LIST_ORDER'))->getValue();
        $read = static function (int $limit, int $offset) use ($order): array {
            $stmt = self::$db->prepare("SELECT c.* FROM 202_clicks c WHERE c.user_id = ? ORDER BY $order LIMIT ? OFFSET ?");
            $user = self::USER;
            $stmt->bind_param('iii', $user, $limit, $offset);
            $stmt->execute();
            $rows = array_map(static fn (array $row): string => (string) json_encode($row), $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
            $stmt->close();

            return $rows;
        };
        $whole = $read(100, 0);
        self::assertCount(8, $whole);
        for ($limit = 1; $limit <= 9; $limit++) {
            $walked = [];
            for ($offset = 0; $offset < 8; $offset += $limit) {
                $walked = [...$walked, ...$read($limit, $offset)];
            }
            self::assertSame($whole, $walked, "pages of $limit of the bare table joined are the list");
        }
    }

    public function testEveryPageSizeWalksTheListOnce(): void
    {
        $second = time() - 600;
        [$a, $b, $c] = self::CLICK_IDS;
        // One click, eight visits in one second: six that differ in payout
        // (two also in campaign, ordering them the other way) and two equal
        // in every column; a second click in that second and one before it.
        foreach ([1, 2, 3, 4, 5, 6] as $payout) {
            self::insert(['click_id' => $a, 'click_time' => $second, 'click_payout' => $payout] + ($payout > 4 ? ['aff_campaign_id' => 10 - $payout] : []));
        }
        self::insert(['click_id' => $a, 'click_time' => $second, 'click_payout' => 7]);
        self::insert(['click_id' => $a, 'click_time' => $second, 'click_payout' => 7]);
        self::insert(['click_id' => $b, 'click_time' => $second, 'click_payout' => 8]);
        self::insert(['click_id' => $c, 'click_time' => $second - 1, 'click_payout' => 9]);
        $count = 10;

        $whole = self::page(500, 0);
        self::assertCount($count, $whole);
        $payouts = array_map(static fn (string $row): float => (float) json_decode($row, true)['click_payout'], $whole);
        sort($payouts);
        self::assertSame([1.0, 2.0, 3.0, 4.0, 5.0, 6.0, 7.0, 7.0, 8.0, 9.0], $payouts, 'the list is every row');

        for ($limit = 1; $limit <= $count + 1; $limit++) {
            $walked = [];
            for ($offset = 0; $offset < $count; $offset += $limit) {
                $walked = [...$walked, ...self::page($limit, $offset)];
            }
            self::assertSame($whole, $walked, "pages of $limit joined are the list, each row once and in its order");
        }
    }
}
