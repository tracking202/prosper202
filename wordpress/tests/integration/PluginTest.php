<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Admin\SettingsTab;
use Prosper202\OrderAttribution\Plugin;
use Prosper202\OrderAttribution\Privacy\PersonalData;

/** What the plugin says of itself beside an add-on, and how it behaves on a network (tests/uninstall.sh does that for real). */
final class PluginTest extends TestCase
{
    /** @var callable|null what stands in for an add-on; the real one may be listening beside it */
    private $addOn;

    protected function tearDown(): void
    {
        if ($this->addOn) {
            remove_filter('prosper202_oa_sends_to', $this->addOn);
        }
    }

    private static function settings(): string
    {
        ob_start();
        SettingsTab::render();
        return html_entity_decode((string) ob_get_clean(), ENT_QUOTES);
    }

    /** The text WordPress offers the owner under Settings, Privacy. */
    private static function policy(): string
    {
        require_once ABSPATH . 'wp-admin/includes/admin.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
        $kept = array($GLOBALS['wp_actions']['admin_init'] ?? null, $GLOBALS['current_screen'] ?? null);
        $GLOBALS['wp_actions']['admin_init'] = 1;
        set_current_screen('dashboard');
        $texts = new ReflectionProperty(WP_Privacy_Policy_Content::class, 'policy_content');
        $texts->setAccessible(true);
        $texts->setValue(null, array());
        try {
            PersonalData::policy();
            return html_entity_decode((string) ($texts->getValue()[0]['policy_text'] ?? ''), ENT_QUOTES);
        } finally {
            $texts->setValue(null, array());
            list($GLOBALS['wp_actions']['admin_init'], $GLOBALS['current_screen']) = $kept;
        }
    }

    public function testItSaysThatNothingLeavesTheStoreOnlyWhileThatIsTrue(): void
    {
        self::assertSame(array(), Plugin::sendsTo());
        self::assertStringContainsString('stays in your store', self::settings());
        self::assertStringContainsString('it is not sent to the ad platforms or to anyone else', self::policy());

        $this->addOn = static function (array $names) {
            return array_merge($names, array('Meta', 'Google <b>', 'Meta', '', null));
        };
        add_filter('prosper202_oa_sends_to', $this->addOn);
        self::assertSame(array('Meta', 'Google <b>'), Plugin::sendsTo());
        foreach (array('settings' => self::settings(), 'policy' => self::policy()) as $where => $text) {
            self::assertStringContainsString('Meta and Google <b>', $text, $where);
            self::assertStringNotContainsString('stays in your store', $text, $where);
            self::assertStringNotContainsString('not sent to the ad platforms', $text, $where);
        }
    }

    public function testASiteDeletedFromANetworkTakesOurTablesWithIt(): void
    {
        global $wpdb;
        $tables = apply_filters('wpmu_drop_tables', array('posts' => 'x_posts'), 1);
        foreach (array('touches', 'identities', 'orders', 'labels') as $name) {
            self::assertContains($wpdb->get_blog_prefix(1) . 'prosper202_' . $name, $tables);
        }
        self::assertSame('x_posts', $tables['posts']);
    }
}
