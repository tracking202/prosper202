<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\Schema;

/** Making the tables, and changing those of an earlier version, while the store has visitors. */
final class SchemaTest extends TestCase
{
    /** @var callable|null */
    private $filter;
    /** @var string|null */
    private $file;
    /** @var string|false */
    private $log;

    protected function setUp(): void
    {
        self::tearDownAfterClass();
        $this->file = tempnam(sys_get_temp_dir(), 'prs');
        $this->log = ini_set('error_log', $this->file);
    }

    protected function tearDown(): void
    {
        $this->filter && remove_filter('query', $this->filter);
        ini_set('error_log', (string) $this->log);
        unlink($this->file);
    }

    public static function tearDownAfterClass(): void
    {
        self::assertTrue(Schema::install());
        delete_option(Background::PLACE);
    }

    private function onQuery(callable $work): void
    {
        $this->filter = $work;
        add_filter('query', $work);
    }

    /** The tables as an earlier version had them, with a row, or none at all. */
    private static function before(int $version): void
    {
        global $wpdb;
        if ($version === 0) {
            Schema::drop();
            return;
        }
        $table = Schema::table('touches');
        $wpdb->query("DELETE FROM $table");
        self::assertNotFalse($wpdb->query("DROP INDEX account_hash ON $table"));
        self::assertNotFalse($wpdb->query("ALTER TABLE $table DROP COLUMN account_hash"));
        self::assertNotFalse($wpdb->query("ALTER TABLE $table DROP COLUMN gpc"));
        self::assertSame(1, $wpdb->query("INSERT INTO $table (touch_key, visitor, touched_gmt, click_id) VALUES ('k', 'v', '2026-12-01 00:00:00', 'Kept_1')"));
        update_option(Schema::OPTION, '5', true);
    }

    private static function assertCurrent(int $version): void
    {
        global $wpdb;
        wp_cache_flush();
        self::assertTrue(Schema::isCurrent(), (string) get_option(Schema::OPTION));
        self::assertTrue(Schema::isWhole());
        $table = Schema::table('touches');
        self::assertSame($version === 0 ? array() : array('Kept_1|0'), $wpdb->get_col("SELECT CONCAT(click_id, '|', account_hash, gpc) FROM $table"));
        self::assertContains('account_hash', $wpdb->get_col("SHOW INDEX FROM $table", 2));
    }

    public function testAnotherVisitorWhoWasFirstLeavesNothingInTheLog(): void
    {
        global $wpdb;
        foreach (array(0 => 4, 5 => 3) as $version => $changes) {
            self::before($version);
            $seen = array();
            $this->onQuery(static function ($sql) use ($wpdb, &$seen) {
                if (preg_match('/^(CREATE|ALTER) TABLE /', $sql) && !isset($seen[$sql])) {
                    $seen[$sql] = true;
                    $wpdb->query($sql);
                }
                return $sql;
            });
            self::assertTrue(Schema::install());
            remove_filter('query', $this->filter);
            self::assertCount($changes, $seen, implode("\n", array_keys($seen)));
            self::assertCurrent($version);
            self::assertSame('', file_get_contents($this->file));
        }
    }

    public function testAChangeThatFailsIsInTheLogAndTriedAgain(): void
    {
        global $wpdb;
        foreach (array(array(0, 'CREATE TABLE ' . Schema::table('labels')), array(5, 'ADD COLUMN account_hash'), array(5, 'ADD COLUMN gpc'), array(5, 'ADD KEY `account_hash`')) as list($version, $refused)) {
            self::before($version);
            file_put_contents($this->file, '');
            $this->onQuery(static function ($sql) use ($refused) {
                return strpos($sql, $refused) === false || !preg_match('/^(CREATE|ALTER) TABLE /', $sql) ? $sql : 'ALTER TABLE nowhere_at_all ADD COLUMN a int';
            });
            self::assertFalse(Schema::install(), $refused);
            remove_filter('query', $this->filter);
            wp_cache_flush();
            self::assertTrue(Schema::hasFailed());
            // Some databases repeat the query in their answer; a key of a column that is not there is an error of its own.
            $said = array_filter(explode('WordPress database error', file_get_contents($this->file)), static function ($one) {
                return strpos($one, 'nowhere_at_all ADD COLUMN') !== false;
            });
            self::assertCount(1, $said, $refused . ', with its reason and once');
            self::assertTrue(Schema::install());
            self::assertCurrent($version);
        }
    }

    /** A large store's orders take seconds, and the page that notices the update is a shopper's. */
    public function testAnUpdateLeavesEveryOrderToTheBackground(): void
    {
        global $wpdb;
        $table = Schema::table('orders');
        self::assertNotFalse($wpdb->query("ALTER TABLE $table DROP COLUMN placed_gmt"));
        update_option(Schema::OPTION, '3', true);
        $asked = array();
        $this->onQuery(static function ($sql) use (&$asked, $table) {
            if (strpos($sql, $table) !== false) {
                $asked[] = strtok($sql, ' ');
            }
            return $sql;
        });
        self::assertTrue(Schema::install());
        self::assertSame(array('ALTER'), array_values(array_unique(array_diff($asked, array('SHOW', 'DESCRIBE', 'CREATE')))), implode(' ', $asked));
        self::assertSame('1970-01-01 00:00:00', $wpdb->get_row("SHOW COLUMNS FROM $table LIKE 'placed_gmt'", ARRAY_A)['Default']);
    }

    public function testSixteenFirstVisitorsAtOnce(): void
    {
        if (!wp_using_ext_object_cache() && file_exists(WP_CONTENT_DIR . '/object-cache.php')) {
            self::markTestSkipped('the pages keep a cache of their own and do not hear that the tables are dropped here');
        }
        $log = WP_CONTENT_DIR . '/debug.log';
        $said = is_file($log) ? filesize($log) : 0;
        for ($round = 0; $round < 6; $round++) {
            self::before($round % 2 ? 5 : 0);
            Background::unschedule();
            $many = curl_multi_init();
            $asks = array();
            for ($i = 0; $i < 16; $i++) {
                $asks[$i] = curl_init('http://' . getenv('P202_STORE_HOST') . '/shop/?first=' . bin2hex(random_bytes(4)));
                curl_setopt_array($asks[$i], array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => ''));
                curl_multi_add_handle($many, $asks[$i]);
            }
            do {
                curl_multi_exec($many, $left);
                curl_multi_select($many, 1);
            } while ($left);
            self::assertSame(array(200), array_values(array_unique(array_map(static function ($ask) {
                return curl_getinfo($ask, CURLINFO_RESPONSE_CODE);
            }, $asks))));
            self::assertCurrent($round % 2 ? 5 : 0);
            self::assertCount(1, as_get_scheduled_actions(array('hook' => Background::HOOK, 'status' => 'pending'), 'ids'), 'the hourly run is planned once');
            clearstatcache();
            $new = is_file($log) ? (string) file_get_contents($log, false, null, $said) : '';
            self::assertStringNotContainsString('prosper202', $new, "round $round");
        }
    }
}
