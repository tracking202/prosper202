<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;

/**
 * Every read a v3 controller pages with LIMIT ? OFFSET ? is ordered by
 * columns that hold a unique key of its table, so no two rows tie and a page
 * break neither repeats nor skips one (documentation/invariants/api.md,
 * API-11).
 *
 * ListOrderIsTotalTest holds the CRUD base's listOrderBy(); these are the
 * reads written by hand beside it. Each site's ORDER BY is read from the
 * source and its columns compared with the table's PRIMARY and UNIQUE keys in
 * the installed schema. A site whose order is built at run time is listed
 * with what builds it. A new paged read fails here until it is listed. The
 * key is the driving table's: a join that multiplies its rows is not seen.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*).
 *
 * @group integration
 */
final class PagedReadsOrderByAUniqueKeyIntegrationTest extends TestCase
{
    use CrudResourceFixtures;

    private const USER = 7103;

    /** file => [table, ...] for each `ORDER BY <columns> LIMIT ? OFFSET ?` in it, in source order. */
    private const SITES = [
        'Controllers/DestinationsController.php' => ['202_destination_deliveries'],
        'Controllers/AppInstallsController.php' => ['202_app_installs'],
        'Controllers/ConversionsController.php' => ['202_conversion_logs'],
        'Controllers/LtvController.php' => ['202_products'],
        'Controllers/AppNotificationsController.php' => ['202_notification_pending'],
        'Controllers/AppPostbacksController.php' => ['202_app_postbacks'],
        'Controllers/ClicksController.php' => ['202_clicks'],
    ];

    /**
     * Sites whose order is not a literal: what builds it, and why it is total.
     * `Controller.php` and RotatorsController take ListQuery::orderBy(), which
     * ends every order with the primary key (ListQueryTest), or the list's own
     * (ListOrderIsTotalTest). ReportsController ends with the breakdown's id.
     */
    private const BUILT = [
        'Controller.php' => 'ORDER BY $orderBy LIMIT ? OFFSET ?',
        'Controllers/RotatorsController.php' => 'ORDER BY $orderBy LIMIT ? OFFSET ?',
        'Controllers/ReportsController.php' => 'ORDER BY $sortBy $sortDir, $idSql ASC',
    ];

    /**
     * Tables with no unique key to order by. 202_clicks holds one row per
     * visit and nothing tells two visits of one click in one second apart
     * (Prosper202\Click\LatestVisit): GET /clicks can repeat one such row and
     * skip the other across a page break. The list only shrinks.
     */
    private const NO_UNIQUE_KEY = ['202_clicks'];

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

    /** @return list<list<string>> the column lists of the table's unique keys */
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

    public function testEveryPagedReadIsListedAndOrdersByAUniqueKey(): void
    {
        $root = dirname(__DIR__, 3) . '/api/v3/';
        $seen = [];
        $problems = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            $name = substr($file->getPathname(), strlen($root));
            $paged = preg_match_all('/LIMIT \? OFFSET \?/', $source);
            if ($paged === 0) {
                continue;
            }
            $seen[] = $name;
            if (isset(self::BUILT[$name])) {
                self::assertSame(1, $paged, "$name pages one read");
                self::assertStringContainsString(self::BUILT[$name], $source, "$name builds its order as listed");
                continue;
            }
            $tables = self::SITES[$name] ?? null;
            if ($tables === null) {
                $problems[] = "$name pages a read this test does not list";
                continue;
            }
            preg_match_all('/ORDER BY ([A-Za-z0-9_., ]+?)\s+LIMIT \? OFFSET \?/', $source, $orders);
            if (count($orders[1]) !== $paged || $paged !== count($tables)) {
                $problems[] = "$name: $paged paged reads, " . count($orders[1]) . ' with a literal ORDER BY, ' . count($tables) . ' listed';
                continue;
            }
            foreach ($orders[1] as $i => $order) {
                $columns = [];
                foreach (explode(',', $order) as $term) {
                    $column = preg_replace('/\s+(ASC|DESC)$/i', '', trim($term));
                    $columns[] = substr((string) strrchr('.' . $column, '.'), 1);
                }
                $unique = false;
                foreach (self::uniqueKeys($tables[$i]) as $key) {
                    $unique = $unique || array_diff($key, $columns) === [];
                }
                $excused = in_array($tables[$i], self::NO_UNIQUE_KEY, true);
                if ($unique && $excused) {
                    $problems[] = "{$tables[$i]} has a unique key in $name's order now: take it off NO_UNIQUE_KEY";
                } elseif (!$unique && !$excused) {
                    $problems[] = "$name: ORDER BY $order holds no unique key of {$tables[$i]}";
                }
            }
        }
        sort($seen);
        $listed = [...array_keys(self::SITES), ...array_keys(self::BUILT)];
        sort($listed);
        self::assertSame([], $problems, implode("\n", $problems));
        self::assertSame($listed, $seen, 'every listed file still pages a read');
    }
}
