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
    ];

    /**
     * Sites whose order is not a literal: what builds it, and why it is total.
     * `Controller.php` and RotatorsController take ListQuery::orderBy(), which
     * ends every order with the primary key (ListQueryTest), or the list's own
     * (ListOrderIsTotalTest). ReportsController ends with the breakdown's id.
     * ClicksController orders by every column of 202_clicks, which has no
     * unique key (testTheClickListOrdersByEveryColumnOfItsTable).
     */
    private const BUILT = [
        'Controller.php' => 'ORDER BY $orderBy LIMIT ? OFFSET ?',
        'Controllers/RotatorsController.php' => 'ORDER BY $orderBy LIMIT ? OFFSET ?',
        'Controllers/ReportsController.php' => 'ORDER BY $sortBy $sortDir, $idSql ASC',
        'Controllers/ClicksController.php' => 'ORDER BY " . self::LIST_ORDER . \'',
    ];

    /**
     * Tables with no unique key to order by, whose paged read may tie two
     * rows. The list only shrinks: 202_clicks, which has none, is ordered by
     * every column instead.
     *
     * @var list<string>
     */
    private const NO_UNIQUE_KEY = [];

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

    /**
     * GET /clicks pages 202_clicks, which has no unique key: two visits of one
     * click in one second tie on time and click. Its order names every column
     * of the table, so rows that tie are equal in each column, and every
     * value the list answers is read from those columns or from a table
     * joined by the click (its PRIMARY KEY is click_id) or by one of them.
     * A column added to the table fails here until the order names it.
     */
    public function testTheClickListOrdersByEveryColumnOfItsTable(): void
    {
        $order = (string) (new \ReflectionClassConstant(\Api\V3\Controllers\ClicksController::class, 'LIST_ORDER'))->getValue();
        $named = [];
        foreach (explode(',', $order) as $term) {
            self::assertSame(1, preg_match('/^c\.([a-z_]+)(?: (?:ASC|DESC))?$/D', trim($term), $m), "an order term: $term");
            $named[] = $m[1];
        }
        $stmt = self::$db->prepare(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '202_clicks' ORDER BY ORDINAL_POSITION"
        );
        $stmt->execute();
        $columns = array_column($stmt->get_result()->fetch_all(MYSQLI_NUM), 0);
        $stmt->close();
        self::assertNotSame([], $columns);
        $sorted = $named;
        sort($sorted);
        sort($columns);
        self::assertSame($columns, $sorted, 'GET /clicks orders by each column of 202_clicks, once');
        self::assertSame(['click_time', 'click_id'], array_slice($named, 0, 2), 'newest visit first');
        foreach (['202_clicks_record', '202_clicks_rotator', '202_clicks_advance', '202_clicks_site', '202_clicks_filter_reason'] as $byClick) {
            self::assertContains(['click_id'], self::uniqueKeys($byClick), "$byClick holds one row per click");
        }
    }

    /**
     * The LTV, goal and attribution repositories' paged reads, which the API
     * serves: file => each read's ORDER BY as written and what makes it total.
     * Two rows of one answer never tie on the whole order: it ends in the
     * table's primary key, or in the key its GROUP BY makes one row of, and
     * no join repeats a row (each joins on a unique key: a customer's field
     * value by (customer_id, field_id), a product by product_id).
     */
    private const REPOSITORY_SITES = [
        '202-config/Goals/MysqlGoalRepository.php' => [
            ['ORDER BY goal_id LIMIT ? OFFSET ?', '202_goals', ['goal_id']],
            ['ORDER BY outcome_id LIMIT ? OFFSET ?', '202_goal_outcomes', ['outcome_id']],
        ],
        '202-config/Ltv/MysqlSubscriptionRepository.php' => [
            ['ORDER BY s.updated_at DESC, s.subscription_id DESC', '202_subscriptions', ['subscription_id']],
        ],
        '202-config/Ltv/MysqlCompanyRepository.php' => [
            ['GROUP BY co.company_id, co.name, co.domain, co.created_at
             ORDER BY total_revenue DESC, contacts DESC, co.company_id ASC', '202_companies', ['company_id']],
        ],
        '202-config/Ltv/MysqlLtvRepository.php' => [
            ['ORDER BY c.{$sortBy} {$sortDir}, c.customer_id DESC', '202_customers', ['customer_id']],
            // Grouped by the dimension's id (each a primary key: a campaign, account, landing page).
            ['GROUP BY {$bd[\'id\']}, {$bd[\'name\']}, sp.spend
            ORDER BY total_revenue DESC, {$bd[\'id\']} ASC', null, []],
            ['GROUP BY pc.product_id, name, p.sku
            ORDER BY total_revenue DESC, pc.product_id ASC', '202_products', ['product_id']],
        ],
        // Grouped by the company name, the order's last term: one row per
        // name as the column's collation compares names, so no two tie.
        '202-config/Ltv/MysqlEngagementRepository.php' => [
            ['ORDER BY engagements DESC, total_revenue DESC, cu.company ASC', null, []],
        ],
    ];

    public function testTheRepositoriesPagedReadsOrderByAUniqueKey(): void
    {
        $root = dirname(__DIR__, 3) . '/';
        $seen = [];
        foreach (['202-config/Ltv', '202-config/Goals', '202-config/Attribution'] as $dir) {
            foreach (glob($root . $dir . '/*.php') ?: [] as $file) {
                $paged = preg_match_all('/LIMIT \? OFFSET \?/', (string) file_get_contents($file));
                if ($paged > 0) {
                    $seen[substr($file, strlen($root))] = $paged;
                }
            }
        }
        ksort($seen);
        $listed = array_map('count', self::REPOSITORY_SITES);
        ksort($listed);
        self::assertSame($listed, $seen, 'every paged repository read is listed');
        foreach (self::REPOSITORY_SITES as $file => $sites) {
            $source = (string) file_get_contents($root . $file);
            foreach ($sites as [$order, $table, $key]) {
                self::assertStringContainsString($order, $source, "$file orders as listed");
                if ($table !== null) {
                    self::assertContains($key, self::uniqueKeys($table), "$table's " . implode(', ', $key) . ' is a unique key');
                }
            }
        }
        self::assertContains(['customer_id', 'field_id'], self::uniqueKeys('202_customer_field_values'), 'a custom-field filter join repeats no customer');
        foreach (['202_aff_campaigns' => 'aff_campaign_id', '202_ppc_accounts' => 'ppc_account_id', '202_landing_pages' => 'landing_page_id'] as $table => $id) {
            self::assertContains([$id], self::uniqueKeys($table), "an LTV breakdown's $id is a key");
        }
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
