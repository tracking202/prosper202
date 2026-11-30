<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controller;
use Api\V3\Controllers\AppRegistrationsController;
use Api\V3\RequestContext;
use PHPUnit\Framework\TestCase;

/**
 * Reading a CRUD list page by page answers every record exactly once
 * (documentation/invariants/api.md, API-10 and API-11).
 *
 * ListOrderIsTotalTest reads each resource's default ORDER BY; this runs the
 * walk, for the default order and for every `sort=` field in both
 * directions, over records that tie on every sortable column but the id, at
 * every page size from 1 to one past the list's length, by `cursor` and by
 * `offset`. On each page `truncated` is true exactly when a record follows,
 * a cursor comes exactly with `truncated`, and `total` is the list's length.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*); writes
 * user 7102's rows.
 *
 * @group integration
 */
final class PagedListWalkIntegrationTest extends TestCase
{
    use CrudResourceFixtures;

    private const USER = 7102;
    private const ROWS = 6;

    public static function setUpBeforeClass(): void
    {
        self::connectCrudDatabase();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clearCrudRows();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        self::clearCrudRows();
    }

    protected function tearDown(): void
    {
        RequestContext::reset();
    }

    /** @return list<int> the ids of every page, in the order read */
    private static function walk(Controller $controller, string $pk, array $query, int $limit, bool $byCursor, int $length): array
    {
        $ids = [];
        $next = [];
        for ($page = 0; $page <= $length; $page++) {
            $answer = $controller->list($query + $next + ['limit' => (string) $limit]);
            foreach ($answer['data'] as $row) {
                $ids[] = $row[$pk];
            }
            $where = json_encode($query) . " limit $limit page $page";
            self::assertSame($length, $answer['pagination']['total'], "total, $where");
            self::assertSame(count($ids) < $length, $answer['truncated'], "truncated exactly when a record follows, $where");
            self::assertSame($answer['truncated'], $answer['pagination']['cursor'] !== null, "a cursor exactly with truncated, $where");
            self::assertLessThanOrEqual($limit, count($answer['data']), "a page holds at most its limit, $where");
            if (!$answer['truncated']) {
                return $ids;
            }
            $next = $byCursor ? ['cursor' => $answer['pagination']['cursor']] : ['offset' => (string) count($ids)];
        }
        self::fail('the walk did not end: ' . json_encode($query));
    }

    public function testEveryOrderOfEveryListIsWalkedWithoutARepeatOrASkip(): void
    {
        $walks = 0;
        foreach (self::crudResources() as $class => [$controller, $body]) {
            $pk = (string) self::ask($controller, 'primaryKey');
            // Records equal in every column a sort may name: only the id tells them apart.
            for ($i = 0; $i < self::ROWS; $i++) {
                $row = $body;
                if ($class === AppRegistrationsController::class) {
                    $row['app_key'] = 'com.example.walk' . self::USER . 'n' . $i;
                }
                $controller->create($row);
            }
            $all = array_column($controller->list(['limit' => '500'])['data'], $pk);
            $length = count($all);
            self::assertGreaterThanOrEqual(self::ROWS, $length);
            $expected = $all;
            sort($expected);

            $orders = [[]];
            foreach (array_keys((array) self::ask($controller, 'listSortFields')) as $sort) {
                $orders[] = ['sort' => $sort];
                $orders[] = ['sort' => $sort, 'sort_dir' => 'asc'];
                $orders[] = ['sort' => $sort, 'sort_dir' => 'desc'];
            }
            foreach ($orders as $order) {
                $whole = self::walk($controller, $pk, $order, 500, true, $length);
                for ($limit = 1; $limit <= $length + 1; $limit++) {
                    foreach ([true, false] as $byCursor) {
                        $ids = self::walk($controller, $pk, $order, $limit, $byCursor, $length);
                        self::assertSame($whole, $ids, "$class " . json_encode($order) . " limit $limit: the pages, joined, are the list");
                        $walks++;
                    }
                }
                $sorted = $whole;
                sort($sorted);
                self::assertSame($expected, $sorted, "$class " . json_encode($order) . ': every record once');
            }
        }
        self::assertGreaterThan(1000, $walks);
    }

    /**
     * What an offset cursor does not promise (the pagination section of
     * documentation/api/00-api-integrations.md says rows written between two
     * pages can make them disagree), stated as what it does do: under the
     * default newest-first order a record created between two pages is not
     * shown, the record before the break is shown twice, and no record that
     * was there when the walk began is missed.
     */
    public function testACreateBetweenTwoPagesRepeatsARecordAndMissesNone(): void
    {
        [$controller, $body] = self::crudResources()[\Api\V3\Controllers\PpcNetworksController::class];
        for ($i = 0; $i < 4; $i++) {
            $controller->create($body);
        }
        $before = array_column($controller->list(['limit' => '500'])['data'], 'ppc_network_id');
        $first = $controller->list(['limit' => '2']);
        $created = $controller->create($body)['data']['ppc_network_id'];
        $rest = [];
        $cursor = $first['pagination']['cursor'];
        while ($cursor !== null) {
            $page = $controller->list(['limit' => '2', 'cursor' => $cursor]);
            $rest = [...$rest, ...array_column($page['data'], 'ppc_network_id')];
            $cursor = $page['pagination']['cursor'];
        }
        $seen = [...array_column($first['data'], 'ppc_network_id'), ...$rest];
        self::assertSame([], array_values(array_diff($before, $seen)), 'no record of the list as it began is missed');
        self::assertNotContains($created, $seen, 'the record created after page one is on no later page');
        self::assertSame($first['data'][1]['ppc_network_id'], $rest[0], 'the last record of page one opens page two');
    }
}
