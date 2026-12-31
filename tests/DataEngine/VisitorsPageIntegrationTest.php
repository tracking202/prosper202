<?php

declare(strict_types=1);

namespace Tests\DataEngine;

use PHPUnit\Framework\TestCase;

/**
 * The Visitors list's statement (query()) finds the page's clicks by the
 * filters and the order alone, and reads their names after. It joined some
 * twenty names to every click the page's offset skips: the last page of
 * 800,000 clicks took 18 seconds, and takes 0.4.
 *
 * Boots the app as TextFiltersEngineIntegrationTest does (it needs a
 * 202-config.php and P202_TEST_DB_*).
 *
 * @group integration
 */
final class VisitorsPageIntegrationTest extends TestCase
{
    private const USER = 990041;
    private const OTHER = 990042;
    private const FIRST = 990041000;
    private const CLICKS = 60;
    private const AT = 1767225600;

    /** What the page joins to a click: a name, and a table that may hold several rows for one click. */
    private const COMMAND = 'SELECT 2c.click_id, 2k.keyword, 2g.gclid FROM 202_dataengine AS 2c'
        . ' LEFT JOIN 202_keywords AS 2k ON (2c.keyword_id = 2k.keyword_id)'
        . ' LEFT JOIN 202_google AS 2g ON (2g.click_id = 2c.click_id) ';

    private static ?\mysqli $db = null;

    /** @var array<int, array<string, int|null>> the clicks by id */
    private static array $clicks = [];

    /** @var array<string, int> */
    private static array $ids = [];

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        $dbName = getenv('P202_TEST_DB_NAME') ?: '';
        if ($dbName === '') {
            self::markTestSkipped('Set P202_TEST_DB_NAME (and _HOST/_USER/_PASS) to run the Visitors list test.');
        }
        $GLOBALS['dbname'] = $dbName;
        $GLOBALS['dbhost'] = getenv('P202_TEST_DB_HOST') ?: '127.0.0.1';
        if (getenv('P202_TEST_DB_PORT')) {
            $GLOBALS['dbhost'] .= ':' . (int) getenv('P202_TEST_DB_PORT');
        }
        $GLOBALS['dbhostro'] = $GLOBALS['dbhost'];
        $GLOBALS['dbuser'] = getenv('P202_TEST_DB_USER') ?: 'root';
        $GLOBALS['dbpass'] = getenv('P202_TEST_DB_PASS') ?: '';
        $GLOBALS['mchost'] = '';
        if (!is_file($root . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php: tests/run-integration-suites.sh writes one.');
        }
        $prev = error_reporting(0);
        ob_start();
        require_once $root . '/202-config/connect.php';
        ob_get_clean();
        error_reporting($prev);
        foreach (get_defined_vars() as $name => $value) {
            if ($name !== 'name' && $name !== 'value') {
                $GLOBALS[$name] = $value;
            }
        }
        try {
            self::$db = \DB::getInstance()->getConnection();
        } catch (\Throwable) {
            self::$db = null;
        }
        if (!self::$db instanceof \mysqli || self::$db->connect_errno) {
            self::markTestSkipped('No database connection available.');
        }
        $check = self::$db->query("SHOW TABLES LIKE '202_dataengine'");
        if ($check instanceof \mysqli_result && $check->num_rows === 0) {
            (new \Prosper202\Database\SchemaInstaller(self::$db))->install();
        }
        self::cleanUp();
        self::seed();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db instanceof \mysqli) {
            self::cleanUp();
        }
        self::$db = null;
    }

    protected function setUp(): void
    {
        $_SESSION['user_id'] = self::USER;
        $_SESSION['user_own_id'] = self::USER;
        unset($_SESSION['publisher']);
        $_SESSION['user_timezone'] = 'UTC';
        $_POST = [];
        self::filter([]);
    }

    private static function q(string $sql): int
    {
        if (self::$db->query($sql) === false) {
            throw new \RuntimeException(self::$db->error . ' in ' . $sql);
        }

        return \Prosper202\Audit\AuditedMysqli::insertIdOf(self::$db);
    }

    /** @param array<string, int|string|null> $values */
    private static function row(string $table, array $values): int
    {
        $quoted = array_map(static fn (int|string|null $v): string => $v === null ? 'NULL' : "'$v'", $values);

        return self::q("INSERT INTO $table (" . implode(', ', array_keys($values)) . ')'
            . ' VALUES (' . implode(', ', $quoted) . ')');
    }

    private static function cleanUp(): void
    {
        $users = self::USER . ', ' . self::OTHER;
        $owned = ['dataengine', 'users_pref', 'users', 'ppc_networks', 'ppc_accounts', 'aff_networks', 'aff_campaigns'];
        foreach ($owned as $table) {
            self::q("DELETE FROM 202_$table WHERE user_id IN ($users)");
        }
        $last = self::FIRST + self::CLICKS;
        self::q('DELETE FROM 202_google WHERE click_id BETWEEN ' . self::FIRST . " AND $last");
        self::q("DELETE FROM 202_keywords WHERE keyword LIKE 'vp990041 %'");
        self::q("DELETE FROM 202_locations_isp WHERE isp_name = 'vp990041'");
        self::q("DELETE FROM 202_browsers WHERE browser_name = 'vp990041'");
        self::q("DELETE FROM 202_platforms WHERE platform_name = 'vp990041'");
        self::q("DELETE FROM 202_device_models WHERE device_name = 'vp990041'");
    }

    private static function seed(): void
    {
        foreach ([self::USER, self::OTHER] as $user) {
            $own = ['user_id' => $user];
            self::row('202_users', $own + ['user_name' => "vp$user", 'user_email' => "vp$user@example.com",
                'user_dash_email' => '', 'user_pass' => 'x', 'user_timezone' => 'UTC', 'user_time_register' => 0,
                'install_hash' => '', 'user_hash' => '']);
            $source = $own + ['ppc_network_name' => 'vp', 'ppc_network_time' => 0];
            $category = $own + ['aff_network_name' => 'vp', 'aff_network_time' => 0];
            self::$ids["source $user"] = self::row('202_ppc_networks', $source);
            self::$ids["category $user"] = self::row('202_aff_networks', $category);
            self::$ids["account $user"] = self::account($user, $user);
            self::$ids["campaign $user"] = self::campaign($user, $user);
        }
        self::row('202_users_pref', ['user_id' => self::USER, 'user_pref_show' => 'all', 'user_pref_limit' => 10,
            'user_pref_time_predefined' => '', 'user_pref_time_from' => self::AT,
            'user_pref_time_to' => self::AT + 86399]);
        // Accounts on the other user's source, and a campaign in the other user's category.
        foreach ([self::USER => self::OTHER, self::OTHER => self::USER] as $user => $owner) {
            self::$ids["stray account $user"] = self::account($user, $owner);
            self::$ids["stray campaign $user"] = self::campaign($user, $owner);
        }
        self::$ids['isp'] = self::row('202_locations_isp', ['isp_name' => 'vp990041']);
        self::$ids['browser'] = self::row('202_browsers', ['browser_name' => 'vp990041']);
        self::$ids['platform'] = self::row('202_platforms', ['platform_name' => 'vp990041']);
        self::$ids['device'] = self::row('202_device_models', ['device_name' => 'vp990041', 'device_type' => 3]);
        $keywords = [];
        foreach (['one', 'two'] as $keyword) {
            $keywords[] = self::row('202_keywords', ['keyword' => "vp990041 $keyword"]);
        }

        $named = static fn (string $what): array => array_values(array_filter(
            self::$ids,
            static fn (string $name): bool => str_contains($name, $what),
            ARRAY_FILTER_USE_KEY
        ));
        $accounts = [...$named('account'), 0, 16000001];
        $campaigns = [...$named('campaign'), 0, null, 16000001];
        for ($n = 0; $n < self::CLICKS; $n++) {
            // Five clicks a second, so a page of ten ends where a second does:
            // which clicks of one second a page takes is left to the server.
            self::$clicks[self::FIRST + $n] = [
                'click_time' => self::AT + 3600 + intdiv($n * 7 % self::CLICKS, 5),
                'ppc_account_id' => $accounts[$n % 6],
                'aff_campaign_id' => $campaigns[$n % 7],
                // The category the campaign had when the click was rolled up.
                'aff_network_id' => 0,
                'keyword_id' => $keywords[$n % 2],
                'isp_id' => $n % 3 === 0 ? self::$ids['isp'] : null,
                'browser_id' => $n % 3 === 1 ? self::$ids['browser'] : 0,
                'platform_id' => $n % 6 === 1 ? self::$ids['platform'] : 0,
                'device_id' => $n % 4 === 1 ? self::$ids['device'] : 0,
                'click_filtered' => (int) ($n % 7 === 0),
            ];
        }
        $figures = ['landing_page_id' => 0, 'clicks' => 1, 'click_out' => 1, 'leads' => 0,
            'payout' => 0, 'income' => 0, 'cost' => 0];
        foreach (self::$clicks as $id => $click) {
            self::row('202_dataengine', $click + $figures + ['user_id' => self::USER, 'click_id' => $id]);
        }
        self::row('202_dataengine', $figures + ['user_id' => self::OTHER, 'click_id' => self::FIRST + self::CLICKS,
            'click_time' => self::AT + 3600, 'ppc_account_id' => $accounts[0]]);
        // The newest click carries two click ids of Google's.
        foreach (['vp-a', 'vp-b'] as $gclid) {
            self::row('202_google', ['click_id' => self::order(false)[0], 'gclid' => $gclid, 'utm_source_id' => 0,
                'utm_medium_id' => 0, 'utm_campaign_id' => 0, 'utm_term_id' => 0, 'utm_content_id' => 0]);
        }
    }

    /** An account of $user's on $owner's traffic source. */
    private static function account(int $user, int $owner): int
    {
        return self::row('202_ppc_accounts', ['user_id' => $user, 'ppc_network_id' => self::$ids["source $owner"],
            'ppc_account_name' => 'vp', 'ppc_account_time' => 0]);
    }

    /** A campaign of $user's in $owner's category. */
    private static function campaign(int $user, int $owner): int
    {
        return self::row('202_aff_campaigns', ['user_id' => $user, 'aff_network_id' => self::$ids["category $owner"],
            'aff_campaign_name' => 'vp', 'aff_campaign_url' => '', 'aff_campaign_payout' => 1,
            'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => 0]);
    }

    /** @param array<string, int|string> $filters preferences to set; every other filter is cleared */
    private static function filter(array $filters): void
    {
        $filters += ['user_pref_show' => 'all', 'user_pref_ppc_network_id' => 0, 'user_pref_aff_network_id' => 0,
            'user_pref_isp_id' => 0, 'user_pref_browser_id' => 0, 'user_pref_platform_id' => 0,
            'user_pref_device_id' => 0];
        $set = [];
        foreach ($filters as $column => $value) {
            $set[] = "$column = '$value'";
        }
        self::q('UPDATE 202_users_pref SET ' . implode(', ', $set) . ' WHERE user_id = ' . self::USER);
    }

    /**
     * The clicks $keep keeps, as the list orders them: by time, then by id
     * the same way round.
     *
     * @param callable(int, array<string, int|null>): bool|null $keep
     * @return list<int>
     */
    private static function order(bool $oldestFirst, ?callable $keep = null): array
    {
        $times = [];
        foreach (self::$clicks as $id => $click) {
            if ($keep === null || $keep($id - self::FIRST, $click)) {
                $times[$id] = $click['click_time'];
            }
        }
        $ids = array_keys($times);
        usort($ids, static fn (int $a, int $b): int => [$times[$a], $a] <=> [$times[$b], $b]);

        return $oldestFirst ? $ids : array_reverse($ids);
    }

    /** @return list<array{click_id: string, keyword: ?string, gclid: ?string}> */
    private static function listed(array $query): array
    {
        $result = self::$db->query($query['click_sql']);
        self::assertNotFalse($result, self::$db->error . "\n" . $query['click_sql']);

        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /** @return list<int> each click once, in the order it is listed */
    private static function ids(array $rows): array
    {
        return array_values(array_unique(array_map('intval', array_column($rows, 'click_id'))));
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function orders(): iterable
    {
        yield 'as the page opens' => [null, false];
        yield 'newest first' => ['click_time DESC', false];
        yield 'oldest first' => ['click_time ASC', true];
    }

    /** @dataProvider orders */
    public function testThePagesListEveryClickOnceInOneOrder(?string $order, bool $oldestFirst): void
    {
        $expected = self::order($oldestFirst);
        $whole = self::listed(query(self::COMMAND, '2c', null, null, null, $order, 0, false));
        self::assertSame($expected, self::ids($whole), 'read without pages, as Spy reads its new clicks');

        $paged = [];
        for ($page = 0; $page * 10 < self::CLICKS; $page++) {
            $query = query(self::COMMAND, '2c', null, null, null, $order, $page, 10);
            $place = [$query['rows'], $query['from'], $query['to']];
            self::assertSame([self::CLICKS, $page * 10 + 1, $page * 10 + 10], $place);
            $rows = self::listed($query);
            $name = 'vp990041 ' . ['one', 'two'][((int) $rows[0]['click_id'] - self::FIRST) % 2];
            self::assertSame($name, $rows[0]['keyword'], 'a click is listed with its own names');
            $paged = [...$paged, ...self::ids($rows)];
        }
        // The page with the click of two Google ids lists both rows, and so one click fewer.
        $twice = self::order(false)[0];
        $page = intdiv((int) array_search($twice, $expected, true), 10);
        $short = $expected[$page * 10 + 9];
        $left = $short === $twice ? [] : [$short];
        self::assertSame(array_values(array_diff($expected, $left)), $paged);
    }

    public function testThePageIsAsLongAsAskedWhateverTheNamesHold(): void
    {
        $rows = self::listed(query(self::COMMAND, '2c', null, null, null, null, 0, 10));
        self::assertCount(10, $rows);
        $newest = array_column(array_slice($rows, 0, 2), 'gclid');
        self::assertSame(['vp-a', 'vp-b'], $newest, 'both rows of the newest click');
        self::assertSame(array_slice(self::order(false), 0, 9), self::ids($rows));
    }

    public function testADeepPageReadsNoNamesForTheClicksItSkips(): void
    {
        $lookups = static function (int $page): int {
            $read = static function (): int {
                $row = self::$db->query("SHOW SESSION STATUS LIKE 'Handler_read_key'")->fetch_assoc();

                return (int) $row['Value'];
            };
            $query = query(self::COMMAND, '2c', null, null, null, null, $page, 10);
            $before = $read();
            self::assertNotSame([], self::listed($query));

            return $read() - $before;
        };
        self::assertLessThanOrEqual($lookups(0) + 5, $lookups(5), 'fifty clicks skipped, and no lookup for any');
    }

    /** @return iterable<string, array{array<string, int|string>, callable(int, array<string, int|null>): bool}> */
    public static function filters(): iterable
    {
        $id = static fn (string $name): int => self::$ids[$name];
        $none = static fn (): bool => false;
        yield 'a traffic source: its own accounts, no other account\'s' => [
            ['user_pref_ppc_network_id' => 'source ' . self::USER],
            static fn (int $n, array $c): bool => $c['ppc_account_id'] === $id('account ' . self::USER),
        ];
        yield 'another account\'s traffic source names nothing' => [
            ['user_pref_ppc_network_id' => 'source ' . self::OTHER],
            $none,
        ];
        yield 'no traffic source: none, unknown, or another account\'s' => [
            ['user_pref_ppc_network_id' => 16777215],
            static fn (int $n, array $c): bool => $c['ppc_account_id'] !== $id('account ' . self::USER),
        ];
        yield 'a category: the campaign\'s, as it is now' => [
            ['user_pref_aff_network_id' => 'category ' . self::USER],
            static fn (int $n, array $c): bool => $c['aff_campaign_id'] === $id('campaign ' . self::USER),
        ];
        yield 'another account\'s category names nothing' => [
            ['user_pref_aff_network_id' => 'category ' . self::OTHER],
            $none,
        ];
        yield 'a carrier' => [['user_pref_isp_id' => 'isp'], static fn (int $n): bool => $n % 3 === 0];
        yield 'a browser and a platform' => [
            ['user_pref_browser_id' => 'browser', 'user_pref_platform_id' => 'platform'],
            static fn (int $n): bool => $n % 6 === 1,
        ];
        yield 'a device type' => [['user_pref_device_id' => 3], static fn (int $n): bool => $n % 4 === 1];
        yield 'a browser that is not there' => [['user_pref_browser_id' => 16000001], $none];
        yield 'filtered clicks' => [['user_pref_show' => 'filtered'], static fn (int $n): bool => $n % 7 === 0];
    }

    /**
     * @dataProvider filters
     * @param array<string, int|string> $filters a value that names a seeded record is its id
     * @param callable(int, array<string, int|null>): bool $keep
     */
    public function testAFilterKeepsItsClicks(array $filters, callable $keep): void
    {
        self::filter(array_map(static fn (int|string $v): int|string => self::$ids[$v] ?? $v, $filters));
        $expected = self::order(false, $keep);
        $all = query(self::COMMAND, '2c', null, null, null, null, 0, 100);
        self::assertSame($expected, self::ids(self::listed($all)));
        $even = query(self::COMMAND, '2c', null, null, null, null, 0, 100, null, false, 'AND 2c.click_id % 2 = 0');
        self::assertSame(
            array_values(array_filter($expected, static fn (int $id): bool => $id % 2 === 0)),
            self::ids(self::listed($even)),
            'with the page\'s own condition'
        );
    }
}
