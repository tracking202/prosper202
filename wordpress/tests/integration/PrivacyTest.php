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
    const HER_TOO = 'privacy.her.other@example.com';
    const MISTYPED = 'privacy.hre@example.com';

    /** @var WC_Order[] */
    private $orders = array();
    /** @var int[] */
    private $touches = array();
    /** @var int[] */
    private $users = array();

    protected function tearDown(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        remove_all_actions('prosper202_oa_touches_deleted');
        foreach ($this->orders as $order) {
            $order->delete(true);
            $GLOBALS['wpdb']->delete(Schema::table('orders'), array('order_id' => $order->get_id()), array('%d'));
        }
        foreach ($this->touches as $touch) {
            $GLOBALS['wpdb']->delete(Schema::table('touches'), array('touch_id' => $touch), array('%d'));
        }
        foreach (array(self::HER, self::HIM, self::HER_TOO, self::MISTYPED) as $email) {
            $GLOBALS['wpdb']->delete(Schema::table('identities'), array('hash' => Identities::hash(Identities::EMAIL, $email)), array('%s'));
        }
        foreach ($this->users as $user) {
            $GLOBALS['wpdb']->delete(Schema::table('identities'), array('hash' => Identities::hash(Identities::ACCOUNT, $user)), array('%s'));
            wp_delete_user($user);
        }
    }

    /** What an order placed in this browser, and a sign-in, leave behind. */
    private function links(string $browser, ...$who): void
    {
        foreach ($who as $one) {
            $kind = is_int($one) ? Identities::ACCOUNT : Identities::EMAIL;
            Identities::link($kind, Identities::hash($kind, $one), $browser);
        }
    }

    private function account(string $email): int
    {
        $user = wp_insert_user(array('user_login' => 'privacy' . bin2hex(random_bytes(5)), 'user_pass' => 'x', 'user_email' => $email, 'role' => 'customer'));
        $this->assertIsInt($user, is_wp_error($user) ? $user->get_error_message() : '');
        return $this->users[] = $user;
    }

    private function click(string $visitor, string $id, int $age): int
    {
        return $this->touches[] = Touches::store($visitor, array('is_ad' => 2, 'platform' => 'google', 'campaign_id' => '515151', 'source' => 'google', 'click_id_type' => 'gclid', 'click_id' => $id, 'landing_path' => '/for-her/', 'referrer_host' => 'www.google.com', 'device' => 'phone'), time() - $age);
    }

    private function order(string $email, string $visitor, int $customer = 0): int
    {
        $order = wc_create_order(array('status' => 'completed', 'customer_id' => $customer));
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
        $this->assertSame(array('', '515151'), array(Touches::get($lent)['click_id'], Touches::get($lent)['campaign_id']), 'it led to her own order, whoever else has the browser');
        $this->assertNotSame($shared, Touches::get($lent)['visitor']);
        $this->assertStringContainsString('another account or email address', implode(' ', array_merge(...array_column($answers, 'messages'))));
        $this->assertSame('browser', OrderRows::get($his)['evidence']);
        $this->assertSame(array($shared), Identities::visitors(Identities::EMAIL, Identities::hash(Identities::EMAIL, self::HIM)));

        MoneySync::sync($order);
        Recorder::recredit($order);
        $this->assertSame('erased', OrderRows::get($order)['evidence'], 'reading the order again brought her back');
        $this->assertSame('', OrderRows::get($order)['email_hash']);
    }

    /** @return array{0: int[], 1: string[], 2: bool} the clicks of hers that are left, what the owner was told, and whether anything was kept */
    private function forget(string $email, int ...$clicks): array
    {
        $answers = self::erase($email);
        $left = array_values(array_filter($clicks, static function ($click) {
            return Touches::get($click) !== null;
        }));
        return array($left, array_values(array_unique(array_merge(...array_column($answers, 'messages')))), (bool) array_filter(array_column($answers, 'items_retained')));
    }

    /** @dataProvider eitherAddress */
    public function testAnAccountAndTheOtherAddressItOrdersWithAreOnePerson(string $asked): void
    {
        // Her account's address is on an order too, one from before she had the account.
        $this->order(self::HER, '');
        $account = $this->account(self::HER);
        $browser = bin2hex(random_bytes(16));
        $this->links($browser, $account, self::HER, self::HER_TOO);
        $click = $this->click($browser, 'privacy-one', 7200);
        $won = $this->click($browser, 'privacy-two', 3600);
        $order = $this->order(self::HER_TOO, $browser, $account);
        $this->assertSame((string) $won, OrderRows::get($order)['ad_touch_id']);
        $this->assertSame(array(array($won), array(), false), $this->forget($asked, $won, $this->click($browser, 'privacy-three', 60)));
        $this->assertSame('', Touches::get($won)['click_id']);
        $this->assertSame(array('', 'erased'), array(OrderRows::get($order)['visitor'], OrderRows::get($order)['evidence']));
        foreach (array(array(Identities::ACCOUNT, $account), array(Identities::EMAIL, self::HER), array(Identities::EMAIL, self::HER_TOO)) as list($kind, $who)) {
            $this->assertSame(array(), Identities::visitors($kind, Identities::hash($kind, $who)));
        }
        $this->assertTrue(Touches::get($click) === null || Touches::get($click)['click_id'] === '');
    }

    public function eitherAddress(): array
    {
        return array('the account\'s' => array(self::HER), 'the one on the order' => array(self::HER_TOO));
    }

    /** @dataProvider corrections */
    public function testAMistypedAddressIsNobodyElse(bool $relinked): void
    {
        $browser = bin2hex(random_bytes(16));
        $won = $this->click($browser, 'privacy-typed', 3600);
        $this->links($browser, self::MISTYPED);
        $order = $this->order(self::MISTYPED, $browser);
        // The shopper placed the order again with the right address, or the shop wrote it on the order.
        if ($relinked) {
            $this->links($browser, self::HER);
        }
        end($this->orders)->set_billing_email(self::HER);
        end($this->orders)->save();
        MoneySync::sync($order);
        $this->assertSame(array(Identities::hash(Identities::EMAIL, self::HER), $browser), array(OrderRows::get($order)['email_hash'], OrderRows::get($order)['visitor']));
        $idle = $this->click($browser, 'privacy-idle', 60);
        $this->assertStringContainsString('privacy-idle', wp_json_encode(self::everythingOf(self::HER)));
        $this->assertSame(array(array($won), array(), false), $this->forget(self::HER, $won, $idle));
        $this->assertSame('', Touches::get($won)['click_id']);
        $this->assertSame(array(), Identities::visitors(Identities::EMAIL, Identities::hash(Identities::EMAIL, self::MISTYPED)));
    }

    public function corrections(): array
    {
        return array('by the shopper' => array(true), 'by the shop' => array(false));
    }

    /** One step from her, and no further: somebody else's order is what makes a browser shared. */
    public function testWhoeverSharesHerBrowserKeepsTheirs(): void
    {
        $browser = bin2hex(random_bytes(16));
        $this->links($browser, self::HER, self::HIM);
        $older = $this->click($browser, 'privacy-his-older', 7200);
        $one = $this->click($browser, 'privacy-of-both', 3600);
        $hers = $this->order(self::HER, $browser);
        $his = $this->order(self::HIM, $browser);
        $this->assertSame(array((string) $one, (string) $one), array(OrderRows::get($hers)['ad_touch_id'], OrderRows::get($his)['ad_touch_id']));
        list($left, $told, $kept) = $this->forget(self::HER, $older, $one);
        $this->assertSame(array(array($older, $one), 1, true), array($left, count($told), $kept));
        $this->assertSame(array('', ''), array(Touches::get($one)['click_id'], Touches::get($one)['landing_path']));
        // The click they shared is still what brought his order, also when that is worked out again.
        $before = OrderRows::get($his);
        $this->assertSame((string) $one, $before['ad_touch_id']);
        Recorder::recredit($his);
        $this->assertSame($before, OrderRows::get($his));
        $this->assertSame(array($browser), Identities::visitors(Identities::EMAIL, Identities::hash(Identities::EMAIL, self::HIM)));
    }

    /** With WooCommerce's option to take the names off orders, its eraser would leave nothing to go by. */
    public function testTheOrdersOfOneBrowserAreFoundByAnIndex(): void
    {
        global $wpdb;
        $this->assertContains('visitor', array_column($wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i', Schema::table('orders')), ARRAY_A), 'Column_name'));
    }

    public function testItComesBeforeWooCommercesOwnEraser(): void
    {
        $this->assertSame('prosper202-order-attribution', array_key_first(array_intersect_key(apply_filters('wp_privacy_personal_data_erasers', array()), array('prosper202-order-attribution' => 1, 'woocommerce-customer-orders' => 1))));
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
