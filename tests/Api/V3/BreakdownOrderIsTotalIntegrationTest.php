<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;

/**
 * GET /reports/breakdown orders its rows by the metric asked for and then by
 * the breakdown's id (`ORDER BY $sortBy $sortDir, $idSql ASC`). That order is
 * total, so a walk by offset answers each row once, exactly when no two rows
 * of one answer share an id: when the GROUP BY makes one row per id
 * (documentation/invariants/api.md, API-11c).
 *
 * The argument, for every dimension of ReportsController::BREAKDOWNS, with
 * each premise read here from the source and the installed schema:
 *
 *  1. the id is ref.<id>, and <id> is the whole of a unique key of the
 *     dimension's table, or the GROUP BY is that column alone;
 *  2. every other expression of the GROUP BY is a column of ref, or of a
 *     table joined to ref on that table's own unique key (202_ips_v6 by
 *     ip_id), so one ref row gives it one value;
 *  3. hence one id is one ref row, one group, one answered row; ties on the
 *     metric are broken by distinct ids.
 *
 * A dimension added with another shape fails here until the argument is
 * made for it. BreakdownTruncationIntegrationTest walks pages across eleven
 * tied keywords on a real server.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*).
 *
 * @group integration
 */
final class BreakdownOrderIsTotalIntegrationTest extends TestCase
{
    use CrudResourceFixtures;

    private const USER = 7109;

    /** Tables joined to ref in a GROUP BY expression, by alias: [table, the column they are joined on]. */
    private const JOINED_BY_KEY = ['i6' => ['202_ips_v6', 'ip_id']];

    public static function setUpBeforeClass(): void
    {
        self::connectCrudDatabase();
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
    }

    /** @return list<list<string>> */
    private static function uniqueKeys(string $table): array
    {
        $stmt = self::$db->prepare(
            'SELECT INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0 ORDER BY INDEX_NAME, SEQ_IN_INDEX'
        );
        $stmt->bind_param('s', $table);
        $stmt->execute();
        $keys = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as [$index, $column]) {
            $keys[$index][] = $column;
        }
        $stmt->close();

        return array_values($keys);
    }

    public function testEveryBreakdownGroupsOneRowPerId(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/api/v3/Controllers/ReportsController.php');
        self::assertStringContainsString('ORDER BY $sortBy $sortDir, $idSql ASC', $source, 'the order breaks ties by the id');
        self::assertStringContainsString('$idSql = "ref.{$bd[\'id\']}";', $source, 'the id is ref.<id>');
        self::assertStringContainsString('$group = $bd[\'group\'] ?? "ref.{$bd[\'id\']}, ref.{$bd[\'name\']}";', $source);

        /** @var array<string, array<string, mixed>> $breakdowns */
        $breakdowns = (new \ReflectionClassConstant(ReportsController::class, 'BREAKDOWNS'))->getValue();
        self::assertGreaterThan(30, count($breakdowns));
        $problems = [];
        foreach ($breakdowns as $dimension => $bd) {
            $id = (string) $bd['id'];
            $group = array_map('trim', explode(',', (string) ($bd['group'] ?? "ref.$id, ref.{$bd['name']}")));
            foreach (array_keys($bd['extra'] ?? []) as $alias) {
                $group[] = trim((string) $bd['extra'][$alias]);
            }
            $idIsAKey = in_array([$id], self::uniqueKeys((string) $bd['table']), true);
            $groupIsTheId = array_values(array_unique($group)) === ["ref.$id"];
            if (!$idIsAKey && !$groupIsTheId) {
                $problems[] = "$dimension: {$bd['table']}.$id is no unique key, and the GROUP BY is more than the id";
            }
            foreach ($group as $expression) {
                if (preg_match('/^(ref|i6)\.([a-z_0-9]+)$/D', $expression, $m) !== 1) {
                    $problems[] = "$dimension: GROUP BY $expression is not a column this argument reads";
                    continue;
                }
                if ($m[1] !== 'ref') {
                    [$table, $column] = self::JOINED_BY_KEY[$m[1]];
                    if (!in_array([$column], self::uniqueKeys($table), true)) {
                        $problems[] = "$dimension: $table is joined on $column, which is no unique key";
                    }
                    if (!str_contains((string) ($bd['join'] ?? ''), "{$m[1]}.$column = ")) {
                        $problems[] = "$dimension: {$m[1]} is not joined on $column";
                    }
                }
            }
        }

        self::assertSame([], $problems, implode("\n", $problems));
    }
}
