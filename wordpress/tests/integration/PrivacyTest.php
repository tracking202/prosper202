<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Orders\MoneySync;
use Prosper202\OrderAttribution\Orders\Recorder;
use Prosper202\OrderAttribution\Privacy\PersonalData;
use Prosper202\OrderAttribution\Report\Query;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Touches;

final class PrivacyTest extends TestCase
{
    const HER = 'privacy.her@example.com';
    const HIM = 'privacy.him@example.com';

    /** @var WC_Order[] */
    private $orders = array();
    /** @var int[] */
    private $touches = array();

    protected function tearDown(): void
    {
        remove_all_actions('prosper202_oa_touches_deleted');
        foreach ($this->orders as $order) {
            $order->delete(true);
            $GLOBALS['wpdb']->delete(Schema::table('orders'), array('order_id' => $order->get_id()), array('%d'));
        }
        foreach ($this->touches as $touch) {
            $GLOBALS['wpdb']->delete(Schema::table('touches'), array('touch_id' => $touch), array('%d'));
        }
        foreach (array(self::HER, self::HIM) as $email) {
            $GLOBALS['wpdb']->delete(Schema::table('identities'), array('hash' => Identities::hash(Identities::EMAIL, $email)), array('%s'));
        }
    }

    private function click(string $visitor, string $id, int $age): int
    {
        return $this->touches[] = Touches::store($visitor, array('is_ad' => 2, 'platform' => 'google', 'campaign_id' => '515151', 'source' => 'google', 'click_id_type' => 'gclid', 'click_id' => $id, 'landing_path' => '/for-her/', 'referrer_host' => 'www.google.com', 'device' => 'phone'), time() - $age);
    }

    private function order(string $email, string $visitor): int
    {
        $order = wc_create_order(array('status' => 'completed'));
        $order->set_billing_email($email);
        $order->set_total('25');
        $order->save();
        $this->orders[] = $order;
        MoneySync::sync($order->get_id());
        OrderRows::save($order->get_id(), array('visitor' => $visitor));
        Recorder::recredit($order->get_id());
        return $order->get_id();
    }

    private static function everythingOf(string $email): array
    {
        $page = 1;
        $data = array();
        do {
            $part = PersonalData::export($email, $page++);
            $data = array_merge($data, $part['data']);
        } while (!$part['done']);
        return $data;
    }

    private static function erase(string $email): array
    {
        $answers = array();
        for ($page = 1; $page < 20; $page++) {
            $answers[] = $answer = PersonalData::erase($email, $page);
            if ($answer['done']) {
                return $answers;
            }
        }
        self::fail('erasing never ended');
    }

    private static function worth(): array
    {
        $day = wp_date('Y-m-d');
        $rows = array_filter(Query::rows(array('from' => gmdate('Y-m-d', time() - 5 * DAY_IN_SECONDS), 'to' => $day, 'by' => 'campaign')), static function ($row) {
            return $row['id'] === '515151';
        });
        return array(array_sum(array_column($rows, 'orders')), array_sum(array_column($rows, 'net')));
    }

    public function testAPersonIsForgottenAndTheSumsStay(): void
    {
        list($phone, $laptop, $shared) = array(bin2hex(random_bytes(16)), bin2hex(random_bytes(16)), bin2hex(random_bytes(16)));
        $hers = Identities::hash(Identities::EMAIL, self::HER);
        foreach (array($phone, $laptop, $shared) as $browser) {
            Identities::link(Identities::EMAIL, $hers, $browser);
        }
        Identities::link(Identities::EMAIL, Identities::hash(Identities::EMAIL, self::HIM), $shared);
        $old = $this->click($laptop, 'privacy-old', 9 * DAY_IN_SECONDS);
        $both = $this->click($shared, 'privacy-both', 2 * DAY_IN_SECONDS);
        $won = $this->click($phone, 'privacy-won', DAY_IN_SECONDS);
        $order = $this->order(self::HER, $phone);
        $his = $this->order(self::HIM, $shared);
        $this->assertSame((string) $won, OrderRows::get($order)['ad_touch_id']);
        $this->assertSame((string) $both, OrderRows::get($his)['ad_touch_id']);
        $lent = $this->click($shared, 'privacy-lent', 3600);
        $second = $this->order(self::HER, $shared);
        $this->assertSame((string) $lent, OrderRows::get($second)['ad_touch_id']);
        $before = self::worth();

        $told = wp_json_encode(self::everythingOf(self::HER));
        foreach (array('privacy-old', 'privacy-won', 'privacy-both', $phone, '/for-her/') as $known) {
            $this->assertStringContainsString(trim((string) wp_json_encode($known), '"'), $told);
        }
        $this->assertStringNotContainsString('"' . $his . '"', $told);

        $deleted = array();
        add_action('prosper202_oa_touches_deleted', static function ($ids) use (&$deleted) {
            $deleted = array_merge($deleted, $ids);
        });
        $answers = self::erase(strtoupper(self::HER));
        $this->assertTrue((bool) array_filter(array_column($answers, 'items_removed')));
        $this->assertTrue(end($answers)['items_retained']);

        $this->assertSame(array(), self::everythingOf(self::HER));
        $row = OrderRows::get($order);
        // First and last touch may be the older click, which then stays without anything that leads to her.
        $this->assertSame(array('', '', '', 'erased'), array($row['visitor'], $row['account_hash'], $row['email_hash'], $row['evidence']));
        foreach (array($old, $won) as $touch) {
            $left = Touches::get($touch);
            if ($left === null) {
                $this->assertContains($touch, $deleted);
                continue;
            }
            $this->assertNotContains($touch, $deleted);
            $this->assertSame(array('', '', '', ''), array($left['click_id'], $left['landing_path'], $left['referrer_host'], $left['device']));
            $this->assertNotContains($left['visitor'], array($phone, $laptop));
            $this->assertSame('515151', $left['campaign_id']);
        }
        $this->assertNotNull(Touches::get($won));
        $this->assertSame($before, self::worth());

        $this->assertSame('privacy-both', Touches::get($both)['click_id'], 'the browser is his too');
        $this->assertSame('privacy-lent', Touches::get($lent)['click_id']);
        $this->assertSame('browser', OrderRows::get($his)['evidence']);
        $this->assertSame(array($shared), Identities::visitors(Identities::EMAIL, Identities::hash(Identities::EMAIL, self::HIM)));

        MoneySync::sync($order);
        Recorder::recredit($order);
        $this->assertSame('erased', OrderRows::get($order)['evidence'], 'reading the order again brought her back');
        $this->assertSame('', OrderRows::get($order)['email_hash']);
    }

    public function testAClickNoOrderCameFromIsDeleted(): void
    {
        $browser = bin2hex(random_bytes(16));
        Identities::link(Identities::EMAIL, Identities::hash(Identities::EMAIL, self::HER), $browser);
        $click = $this->click($browser, 'privacy-alone', 60);
        $deleted = array();
        add_action('prosper202_oa_touches_deleted', static function ($ids) use (&$deleted) {
            $deleted = array_merge($deleted, $ids);
        });
        self::erase(self::HER);
        $this->assertNull(Touches::get($click));
        $this->assertSame(array($click), $deleted);
    }

    public function testAnOrderWithoutAnEmailFromHerBrowserKeepsItsAd(): void
    {
        $browser = bin2hex(random_bytes(16));
        Identities::link(Identities::EMAIL, Identities::hash(Identities::EMAIL, self::HER), $browser);
        $click = $this->click($browser, 'privacy-counter', 3600);
        $order = $this->order('', $browser);
        $this->assertSame((string) $click, OrderRows::get($order)['ad_touch_id']);
        self::erase(self::HER);
        $this->assertSame('', OrderRows::get($order)['visitor']);
        $this->assertSame(array('', '515151'), array(Touches::get($click)['click_id'] ?? null, Touches::get($click)['campaign_id'] ?? null));
    }

    public function testNobodyIsNotEverybody(): void
    {
        $guest = $this->order('', bin2hex(random_bytes(16)));
        foreach (array('', '  ', 'nobody.known@example.com') as $email) {
            $this->assertSame(array('data' => array(), 'done' => true), PersonalData::export($email));
            $answer = PersonalData::erase($email);
            $this->assertSame(array(false, false, true), array($answer['items_removed'], $answer['items_retained'], $answer['done']));
        }
        $this->assertNotSame('erased', OrderRows::get($guest)['evidence']);
    }

    public function testEverythingStoredIsNamedWhereThePluginIsDeleted(): void
    {
        $uninstall = (string) file_get_contents(PROSPER202_OA_DIR . '/uninstall.php');
        $this->assertSame(1, preg_match("/foreach \\(array\\(([^)]+)\\) as \\\$name\\)/", $uninstall, $list));
        $named = array_map(static function ($name) {
            return 'prosper202_oa_' . trim($name, " '");
        }, explode(',', $list[1]));
        $stored = array();
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(PROSPER202_OA_DIR . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = (string) file_get_contents($file->getPathname());
            $calls = preg_match_all("/\\b(?:update|add)_option\\(/", $code);
            $this->assertSame($calls, preg_match_all("/\\b(?:update|add)_option\\(\\s*(?:self::([A-Z_]+)|'([a-z0-9_]+)')/", $code, $found, PREG_SET_ORDER), $file->getPathname() . ' stores an option under a name this test cannot read');
            foreach ($found as $one) {
                if ($one[1] !== '') {
                    $this->assertSame(1, preg_match('/const ' . $one[1] . " = '([a-z0-9_]+)'/", $code, $const), $one[1]);
                }
                $stored[] = $one[1] !== '' ? $const[1] : $one[2];
            }
        }
        $stored = array_merge($stored, $GLOBALS['wpdb']->get_col("SELECT option_name FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE 'prosper202\\_oa\\_%' AND option_name NOT LIKE 'prosper202\\_oa\\_pro\\_%'"));
        $this->assertGreaterThan(5, count(array_unique($stored)));
        $this->assertSame(array(), array_values(array_diff(array_unique($stored), $named)));
    }

    public function testWordPressIsToldOfAllThree(): void
    {
        $this->assertArrayHasKey('prosper202-order-attribution', apply_filters('wp_privacy_personal_data_exporters', array()));
        $this->assertArrayHasKey('prosper202-order-attribution', apply_filters('wp_privacy_personal_data_erasers', array()));
        $this->assertNotFalse(has_action('admin_init', array(PersonalData::class, 'policy')));
    }
}
