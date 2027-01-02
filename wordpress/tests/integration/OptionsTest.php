<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\Options;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Settings;

/** What is stored went past this request's cache: another request wrote it, or a command line without the pages' object cache. */
final class OptionsTest extends TestCase
{
    /** @var array<string, string> */
    private $rows = array();
    /** @var callable|null */
    private $filter;

    protected function setUp(): void
    {
        foreach (array(Schema::OPTION, Settings::SECRET, Settings::OPTION, Background::STATUS, Background::PLACE) as $name) {
            $this->rows[$name] = $this->row($name);
        }
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $this->filter && remove_filter('query', $this->filter);
        foreach ($this->rows as $name => $value) {
            $wpdb->delete($wpdb->options, array('option_name' => $name));
            $value === null || $wpdb->insert($wpdb->options, array('option_name' => $name, 'option_value' => $value, 'autoload' => $name === Background::PLACE ? 'no' : 'yes'));
            Options::fresh($name);
        }
    }

    private function row(string $name): ?string
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
    }

    /** Stores a value where no cache hears of it. */
    private function pastTheCache(string $name, $value): void
    {
        global $wpdb;
        get_option($name);
        $this->assertNotFalse($wpdb->update($wpdb->options, array('option_value' => maybe_serialize($value)), array('option_name' => $name)));
    }

    public function testAnUpdateByTheCommandLineDoesNotMakeEveryPageMakeTheTables(): void
    {
        update_option(Schema::OPTION, '5');
        $this->pastTheCache(Schema::OPTION, Schema::VERSION);
        $this->assertFalse(Schema::isCurrent(), 'the page still has the old version');
        $this->assertTrue(Schema::install());
        $this->assertTrue(Schema::isCurrent(), 'and would make them on each page from now on');
    }

    /** As when a page had read all options just before the option was stored, and this one just after. */
    private function alsoUnderItsOwnName(string $name): void
    {
        $this->assertNotFalse(get_option($name));
        wp_cache_set($name, get_option($name), 'options');
    }

    public function testADeletedOptionStaysDeleted(): void
    {
        update_option(Schema::OPTION, Schema::VERSION);
        $this->alsoUnderItsOwnName(Schema::OPTION);
        Options::delete(Schema::OPTION);
        Options::fresh(Settings::OPTION);
        $this->assertFalse(get_option(Schema::OPTION));
    }

    public function testThePluginSwitchedOffAndOnAgainPlansItsRun(): void
    {
        Background::unschedule();
        Background::ensureScheduled();
        $this->assertIsInt(as_next_scheduled_action(Background::HOOK));
        $this->alsoUnderItsOwnName(Background::LOOKED);
        Background::unschedule();
        $this->assertFalse(as_next_scheduled_action(Background::HOOK));
        Options::fresh(Settings::OPTION);
        Background::ensureScheduled();
        $this->assertIsInt(as_next_scheduled_action(Background::HOOK));
    }

    public function testACacheThatKnowsNoKeyDoesNotCostTheStoreItsKey(): void
    {
        $key = Settings::secret();
        $options = wp_load_alloptions();
        unset($options[Settings::SECRET]);
        wp_cache_set('alloptions', $options, 'options');
        wp_cache_delete(Settings::SECRET, 'options');
        wp_cache_set('notoptions', array(Settings::SECRET => true), 'options');
        $this->assertFalse(get_option(Settings::SECRET));
        $this->assertSame($key, Settings::secret());
        $this->assertSame($key, $this->row(Settings::SECRET));
    }

    public function testTwoFirstVisitorsUseOneKey(): void
    {
        global $wpdb;
        delete_option(Settings::SECRET);
        $theirs = str_repeat('ab', 32);
        $this->filter = function ($sql) use ($wpdb, $theirs) {
            if (stripos($sql, 'INSERT') === 0 && strpos($sql, Settings::SECRET) !== false) {
                remove_filter('query', $this->filter);
                $wpdb->insert($wpdb->options, array('option_name' => Settings::SECRET, 'option_value' => $theirs, 'autoload' => 'yes'));
            }
            return $sql;
        };
        add_filter('query', $this->filter);
        $this->assertSame($theirs, Settings::secret());
        $this->assertSame($theirs, $this->row(Settings::SECRET), 'theirs was used already');
    }

    public function testADamagedKeyIsReplacedOnce(): void
    {
        update_option(Settings::SECRET, 'cut off');
        $key = Settings::secret();
        $this->assertSame(64, strlen($key));
        $this->assertSame(array($key, $key), array(Settings::secret(), $this->row(Settings::SECRET)));
    }

    /** @dataProvider writesThatStoreNothing */
    public function testWithoutAKeyNothingIsHashed(string $instead): void
    {
        global $wpdb;
        delete_option(Settings::SECRET);
        $instead = sprintf($instead, $wpdb->options);
        $this->filter = static function ($sql) use ($instead) {
            return stripos($sql, 'INSERT') === 0 && strpos($sql, Settings::SECRET) !== false ? $instead : $sql;
        };
        add_filter('query', $this->filter);
        $shown = $GLOBALS['wpdb']->suppress_errors(true);
        try {
            $this->expectException(\RuntimeException::class);
            Settings::secret();
        } finally {
            $GLOBALS['wpdb']->suppress_errors($shown);
        }
    }

    public function writesThatStoreNothing(): array
    {
        return array('refused' => array('SELECT 1 FROM nowhere_at_all'), 'without an error' => array('SELECT 1 FROM %s WHERE 1 = 0'));
    }

    public function testARunOfTheCommandLineIsSeenOnAdminPages(): void
    {
        update_option(Background::STATUS, array('at' => time() - 9000, 'left' => 50, 'skipped' => 0), true);
        $this->assertTrue(Background::overdue());
        $now = time();
        $this->pastTheCache(Background::STATUS, array('at' => $now, 'left' => 0, 'skipped' => 2));
        $this->assertSame(array('at' => $now, 'left' => 0, 'skipped' => 2, 'failed' => false), Background::lastRun());
        $this->assertFalse(Background::overdue());
    }

    public function testASettingTheCommandLineChangedCanBeChangedOnAPage(): void
    {
        $this->assertSame(array(), Settings::save(array('window_days' => 90, 'keep_days' => 400)));
        $this->pastTheCache(Settings::OPTION, array('window_days' => 30, 'keep_days' => 800) + Settings::all());
        $this->assertSame(array(), Settings::save(array('window_days' => 30)));
        $this->assertSame(30, Settings::get('window_days'));
        $this->assertSame(800, Settings::get('keep_days'), 'not put back to what this page had read');
        $this->assertSame(30, unserialize($this->row(Settings::OPTION))['window_days']);
    }

    public function testClicksAreDeletedByTheSettingThatIsStored(): void
    {
        global $wpdb;
        $this->assertSame(array(), Settings::save(array('window_days' => 20, 'keep_days' => 30)));
        $this->pastTheCache(Settings::OPTION, array('keep_days' => 400) + Settings::all());
        $at = gmdate('Y-m-d H:i:s', time() - 60 * 86400);
        $this->assertSame(1, $wpdb->insert(Schema::table('touches'), array('visitor' => str_repeat('0c', 16), 'touched_gmt' => $at, 'is_ad' => 1)), $wpdb->last_error);
        $id = $wpdb->insert_id;
        delete_option(Background::PLACE);
        try {
            $this->assertArrayNotHasKey('busy', Background::run(20));
            $this->assertNotEmpty($wpdb->get_var($wpdb->prepare('SELECT touch_id FROM %i WHERE touch_id = %d', Schema::table('touches'), $id)));
        } finally {
            $wpdb->delete(Schema::table('touches'), array('touch_id' => $id));
        }
    }
}
