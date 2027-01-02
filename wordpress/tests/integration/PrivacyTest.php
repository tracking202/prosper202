<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Orders\MoneySync;
use Prosper202\OrderAttribution\Orders\Recorder;
use Prosper202\OrderAttribution\Orders\SharedBrowser;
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
    /** @var array<int, array{0: string, 1: callable}> */
    private $hooks = array();

    protected function tearDown(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        foreach ($this->hooks as $hook) {
            remove_filter(...$hook);
        }
        foreach ($this->orders as $order) {
            $id = $order->get_id();
            $order->delete(true);
            $GLOBALS['wpdb']->delete(Schema::table('orders'), array('order_id' => $id), array('%d'));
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

    /** Listens until the test ends. Other plugins may be listening beside it. */
    private function on(string $hook, callable $work, int $args = 1): void
    {
        add_filter($hook, $work, 10, $args);
        $this->hooks[] = array($hook, $work);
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
        // He was the first to order there after it, and it is his.
        $this->assertSame(1, $GLOBALS['wpdb']->update(Schema::table('orders'), array('placed_gmt' => gmdate('Y-m-d H:i:s', time() - 7200)), array('order_id' => $his)));
        $lent = $this->click($shared, 'privacy-lent', 3600);
        $second = $this->order(self::HER, $shared);
        $this->assertSame((string) $lent, OrderRows::get($second)['ad_touch_id']);
        $before = self::worth();

        $told = wp_json_encode(self::everythingOf(self::HER));
        foreach (array('privacy-old', 'privacy-won', 'privacy-lent', $phone, '/for-her/') as $known) {
            $this->assertStringContainsString(trim((string) wp_json_encode($known), '"'), $told);
        }
        $this->assertStringNotContainsString('privacy-both', $told);
        $this->assertStringNotContainsString('"' . $his . '"', $told);

        $deleted = array();
        $this->on('prosper202_oa_touches_deleted', static function ($ids) use (&$deleted) {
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

    /** Shops put an address in their own links, as a newsletter tool does. WooCommerce notes the link's source too. */
    public function testWhatALinkSaysOfHerGoesAndItsCampaignStays(): void
    {
        $browser = bin2hex(random_bytes(16));
        $twice = rawurlencode(rawurlencode(self::HER));
        foreach (array(
            array(array('source' => 'google', 'medium' => 'cpc', 'campaign' => 'Spring & co', 'content' => 'hello-anna', 'term' => self::HER), array('google', 'cpc', 'Spring & co')),
            array(array('source' => self::HER, 'medium' => 'a' . rawurlencode('@') . 'b.example', 'campaign' => 'for ' . $twice, 'content' => '', 'term' => ''), array('', '', '')),
            array(array('source' => 'mail', 'medium' => 'a&#64;b.example', 'campaign' => "her\u{FF20}b.example", 'content' => 'x', 'term' => 'x'), array('mail', '', '')),
        ) as $i => list($tags, $left)) {
            $touch = $this->touches[] = Touches::store($browser, $tags + array('is_ad' => 2, 'platform' => 'google', 'campaign_id' => '515151', 'click_id_type' => 'gclid', 'click_id' => 'privacy-tags-' . $i), time() - 7200 + 60 * $i);
            $order = $this->order(self::HER, $browser);
            $this->assertSame((string) $touch, OrderRows::get($order)['ad_touch_id']);
            $woo = wc_get_order($order);
            $woo->update_meta_data('_wc_order_attribution_source_type', 'utm');
            $woo->update_meta_data('_wc_order_attribution_utm_source', $tags['source']);
            $woo->save();
            Recorder::recredit($order);
            MoneySync::sync($order);
            $this->assertSame('utm:' . $tags['source'], OrderRows::get($order)['woo_source']);
            $cases[] = array($touch, $order, $left, strpos($tags['source'], '@') === false ? 'utm:' . $tags['source'] : 'utm');
        }
        $this->assertStringContainsString(self::HER, (string) wp_json_encode(self::everythingOf(self::HER)), 'the export tells of it');
        $before = self::worth();
        self::erase(self::HER);
        foreach ($cases as list($touch, $order, $left, $source)) {
            $row = Touches::get($touch);
            $this->assertSame(array_merge($left, array('', '', '515151')), array($row['source'], $row['medium'], $row['campaign'], $row['content'], $row['term'], $row['campaign_id']));
            $this->assertSame($source, OrderRows::get($order)['woo_source']);
            // A refund long after, for which the order is read again.
            $woo = wc_get_order($order);
            $woo->set_total('20');
            $woo->save();
            Recorder::place($woo, false);
            $this->assertSame(array($source, 'erased', '2000'), array(OrderRows::get($order)['woo_source'], OrderRows::get($order)['evidence'], OrderRows::get($order)['gross']));
        }
        $this->assertSame(array($before[0], $before[1] - 1500), self::worth());
        foreach (array('touches', 'orders') as $table) {
            $rows = (string) wp_json_encode($GLOBALS['wpdb']->get_results($GLOBALS['wpdb']->prepare('SELECT * FROM %i', Schema::table($table))));
            $this->assertStringNotContainsString(explode('@', self::HER)[0], $rows, $table);
        }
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
        $why = (new ReflectionClass(Prosper202\OrderAttribution\Cli::class))->getMethod('explain');
        $why->setAccessible(true);
        $why = implode("\n", $why->invoke(null, OrderRows::get($order)));
        $this->assertStringContainsString('only the campaign and the day are left', $why);
        $this->assertStringContainsString('campaign id 515151', $why);
        foreach (array(array(Identities::ACCOUNT, $account), array(Identities::EMAIL, self::HER), array(Identities::EMAIL, self::HER_TOO)) as list($kind, $who)) {
            $this->assertSame(array(), Identities::visitors($kind, Identities::hash($kind, $who)));
        }
        $this->assertTrue(Touches::get($click) === null || Touches::get($click)['click_id'] === '');
    }

    public function eitherAddress(): array
    {
        return array('the account\'s' => array(self::HER), 'the one on the order' => array(self::HER_TOO));
    }

    /** A renewal's own row names nobody, and nobody's browser placed it. Should one ever, it says what the screens say. */
    public function testTheExportSaysOfARenewalWhatTheScreensSay(): void
    {
        $visitor = bin2hex(random_bytes(16));
        $this->links($visitor, self::HER);
        $this->click($visitor, 'privacy-renewed', 3600);
        $first = $this->order(self::HER, $visitor);
        $renewal = $this->order(self::HER, $visitor);
        OrderRows::save($renewal, array('root_order_id' => $first, 'kind' => 'renewal'));
        $said = array();
        foreach (self::everythingOf(self::HER) as $item) {
            foreach ($item['data'] as $pair) {
                $pair['name'] === 'How it was matched' && $said[$item['item_id']] = $pair['value'];
            }
        }
        $this->assertSame(array('prosper202-order-' . $first => 'The browser that clicked the ad placed this order.', 'prosper202-order-' . $renewal => 'The browser that clicked the ad placed the first order.'), $said);
    }

    /** @dataProvider eitherAddress */
    public function testWhatIsUnderHerOtherAddressGoesToo(string $asked): void
    {
        $account = $this->account(self::HER);
        list($phone, $laptop) = array(bin2hex(random_bytes(16)), bin2hex(random_bytes(16)));
        // Signed in on the phone she ordered with her other address. On the laptop she did so as a guest.
        $this->links($phone, $account, self::HER, self::HER_TOO);
        $one = $this->click($phone, 'privacy-phone', 3600);
        $first = $this->order(self::HER_TOO, $phone, $account);
        $this->links($laptop, self::HER_TOO);
        $two = $this->click($laptop, 'privacy-laptop', 1800);
        $second = $this->order(self::HER_TOO, $laptop);
        $idle = $this->click($laptop, 'privacy-laptop-idle', 60);
        list($left, $told, $kept) = $this->forget($asked, $one, $two, $idle);
        $this->assertSame(array(array($one, $two), array(), false), array($left, $told, $kept));
        foreach (array($first => $one, $second => $two) as $order => $click) {
            $row = OrderRows::get($order);
            $this->assertSame(array('erased', '', '', '', (string) $click, ''), array($row['evidence'], $row['visitor'], $row['account_hash'], $row['email_hash'], $row['ad_touch_id'], Touches::get($click)['click_id']));
        }
        $this->assertSame(array(), Identities::visitors(Identities::EMAIL, Identities::hash(Identities::EMAIL, self::HER_TOO)));
    }

    /** What ties the addresses together must not be erased before what it leads to. A page is a hundred orders. */
    public function testALongHistoryUnderTwoAddressesIsErasedPageByPage(): void
    {
        global $wpdb;
        $account = $this->account(self::HER);
        $of = static function ($kind, $who) {
            return Identities::hash($kind, $who);
        };
        $table = Schema::table('orders');
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE order_id > 900000000', $table));
        $rows = array();
        for ($i = 1; $i <= 250; $i++) {
            // The one order that names both comes first, the guest's orders of the other address last.
            $email = $i === 1 || $i > 130 ? self::HER_TOO : self::HER;
            $rows[] = $wpdb->prepare("(%d, %d, '2020-01-01 00:00:00', '2020-01-01 00:00:00', %s, %s)", 900000000 + $i, 900000000 + $i, $i > 130 ? '' : $of('account', $account), $of('email', $email));
        }
        $add = $wpdb->prepare('INSERT INTO %i (order_id, root_order_id, created_gmt, synced_gmt, account_hash, email_hash) VALUES ', $table) . implode(', ', $rows);
        foreach (array(self::HER, self::HER_TOO) as $asked) {
            $this->assertSame(250, $wpdb->query($add));
            $this->assertGreaterThan(2, count(self::erase($asked)));
            $left = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE order_id > 900000000 AND evidence <> 'erased'", $table));
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE order_id > 900000000', $table));
            $this->assertSame('0', $left, $asked);
        }
    }

    /** He is registered here. Once she had an order sent to his address. */
    public function testAnotherCustomersOwnAddressIsNotHers(): void
    {
        list($her, $him) = array($this->account(self::HER), $this->account(self::HIM));
        list($phone, $his) = array(bin2hex(random_bytes(16)), bin2hex(random_bytes(16)));
        $this->links($phone, $her, self::HER);
        $one = $this->click($phone, 'privacy-hers', 3600);
        $gift = $this->order(self::HIM, $phone, $her);
        $this->links($his, $him, self::HIM);
        $two = $this->click($his, 'privacy-his', 1800);
        $signedIn = $this->order(self::HIM, $his, $him);
        $guest = $this->order(self::HIM, $his);
        $before = array(OrderRows::get($signedIn), OrderRows::get($guest));

        list(, $told, $kept) = $this->forget(self::HER);
        $this->assertSame(array('erased', ''), array(OrderRows::get($gift)['evidence'], Touches::get($one)['click_id']));
        $this->assertSame($before, array(OrderRows::get($signedIn), OrderRows::get($guest)));
        $this->assertSame('privacy-his', Touches::get($two)['click_id']);
        $this->assertSame(array($his), Identities::visitors(Identities::ACCOUNT, Identities::hash(Identities::ACCOUNT, $him)));
        $this->assertSame(array(true, 1), array($kept, count($told)));
        $this->assertStringContainsString('the account\'s own address', $told[0]);

        // Asked for his address, what is his goes, and nothing of it was hers.
        list(, $told, $kept) = $this->forget(self::HIM);
        $this->assertSame(array('erased', 'erased', ''), array(OrderRows::get($signedIn)['evidence'], OrderRows::get($guest)['evidence'], Touches::get($two)['click_id']));
        $this->assertSame(array(array(), false), array($told, $kept));
    }

    /** An address that is no account's, and two accounts have ordered with: its orders go, the accounts stay. */
    public function testAnAddressTwoAccountsOrderWithLeavesTheAccounts(): void
    {
        list($her, $him) = array($this->account(self::HER), $this->account(self::HIM));
        $shared = array($this->order(self::HER_TOO, '', $her), $this->order(self::HER_TOO, '', $him));
        $own = array($this->order(self::HER, '', $her), $this->order(self::HIM, '', $him));
        list(, $told, $kept) = $this->forget(self::HER_TOO);
        $evidence = static function ($order) {
            return OrderRows::get($order)['evidence'];
        };
        $this->assertSame(array(array('erased', 'erased'), array('none', 'none')), array(array_map($evidence, $shared), array_map($evidence, $own)));
        $this->assertSame(array(true, 1), array($kept, count($told)));
    }

    public function testWhatAnotherAccountOrderedWithHerOtherAddressIsNotHers(): void
    {
        list($her, $him) = array($this->account(self::HER), $this->account(self::HIM));
        list($hers, $his) = array($this->order(self::HER_TOO, '', $her), $this->order(self::HER_TOO, '', $him));
        list(, $told, $kept) = $this->forget(self::HER);
        $this->assertSame(array('erased', 'none'), array(OrderRows::get($hers)['evidence'], OrderRows::get($his)['evidence']));
        $this->assertSame(array(true, 1), array($kept, count($told)));
    }

    /** His sign-in stored the click. That his account was never linked to the browser does not make it hers. */
    public function testAClickOfAnotherAccountIsKeptThoughNoLinkTellsOfIt(): void
    {
        list($her, $him) = array($this->account(self::HER), $this->account(self::HIM));
        $browser = bin2hex(random_bytes(16));
        $this->links($browser, $her, self::HER);
        wp_set_current_user($him);
        $his = $this->click($browser, 'privacy-unlinked', 1800);
        wp_set_current_user(0);
        list($left, $told, $kept) = $this->forget(self::HER, $his);
        $this->assertSame(array(array($his), 1, true), array($left, count($told), $kept));
        $this->assertSame('privacy-unlinked', Touches::get($his)['click_id']);
    }

    /** On a computer two people share, the clicks that came while one was signed in are that one's. */
    public function testAClickMadeInHerAccountIsHersOnASharedBrowser(): void
    {
        list($her, $him) = array($this->account(self::HER), $this->account(self::HIM));
        $browser = bin2hex(random_bytes(16));
        $this->links($browser, $her, self::HER, $him, self::HIM);
        $open = $this->click($browser, 'privacy-nobodys', 7200);
        wp_set_current_user($her);
        $hers = $this->click($browser, 'privacy-hers', 5400);
        $won = $this->click($browser, 'privacy-hers-won', 3600);
        wp_set_current_user($him);
        $his = $this->click($browser, 'privacy-his', 1800);
        wp_set_current_user(0);
        $order = $this->order(self::HER, '', $her);
        $touches = array('first' => OrderRows::get($order)['first_touch_id'], 'ad' => OrderRows::get($order)['ad_touch_id']);

        $told = wp_json_encode(self::everythingOf(self::HER));
        foreach (array('privacy-nobodys' => true, 'privacy-hers' => true, 'privacy-his' => false) as $id => $isTold) {
            $this->assertSame($isTold, strpos($told, '"' . $id . '"') !== false, $id);
        }

        $this->forget(self::HER);
        $this->assertNull(Touches::get($hers));
        $this->assertSame(array('', ''), array(Touches::get($won)['click_id'], Touches::get($won)['account_hash']));
        $this->assertSame(array('privacy-his', Identities::hash(Identities::ACCOUNT, $him)), array(Touches::get($his)['click_id'], Touches::get($his)['account_hash']));
        $this->assertSame('1', $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT COUNT(*) FROM %i WHERE account_hash <> '' AND touch_id IN (%d, %d, %d, %d)", Schema::table('touches'), $open, $hers, $won, $his)));
        $this->assertSame(array((string) $open, (string) $won), array($touches['first'], $touches['ad']));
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
        // Nothing tells yet whether the shop corrected her address or gave her somebody's order: she is told only of what is known as hers.
        $export = wp_json_encode(self::everythingOf(self::HER));
        $this->assertSame(array($relinked, $relinked, !$relinked), array(strpos($export, 'privacy-idle') !== false, strpos($export, 'privacy-typed') !== false, strpos($export, 'linked to another account or email address') !== false));
        $this->assertSame(array(array($won), array(), false), $this->forget(self::HER, $won, $idle));
        $this->assertSame('', Touches::get($won)['click_id']);
        $this->assertSame(array(), Identities::visitors(Identities::EMAIL, Identities::hash(Identities::EMAIL, self::MISTYPED)));
    }

    public function corrections(): array
    {
        return array('by the shopper' => array(true), 'by the shop' => array(false));
    }

    /** What she came by in her account: one click an order is counted for, one that brought nothing, and one of before she signed in. */
    private function shopper(string $browser, string $email, int $before = 0): array
    {
        $user = $this->account($email);
        $clicks = array('open' => $this->click($browser, 'open-' . $user, $before + 9000));
        $this->links($browser, $user, $email);
        wp_set_current_user($user);
        $clicks['idle'] = $this->click($browser, 'idle-' . $user, $before + 7200);
        $clicks['won'] = $this->click($browser, 'won-' . $user, $before + 3600);
        $GLOBALS['wpdb']->query('UPDATE ' . Schema::table('touches') . ' SET stored_gmt = touched_gmt WHERE touch_id IN (' . implode(', ', $clicks) . ')');
        wp_set_current_user(0);
        return array($user, $clicks);
    }

    /** @param bool $isTold false as with the plugin off, or before 0.3.2 */
    private static function deleteAccount(int $user, bool $isTold = true): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        $isTold || remove_action('deleted_user', array(PersonalData::class, 'onDeleted'), 10);
        self::assertTrue(wp_delete_user($user));
        $isTold || add_action('deleted_user', array(PersonalData::class, 'onDeleted'), 10, 3);
        MoneySync::flush();
    }

    /** @dataProvider orderOfActs */
    public function testAnAccountThatIsDeletedLeavesNothingToARequest(string $acts): void
    {
        $browser = bin2hex(random_bytes(16));
        list($user, $clicks) = $this->shopper($browser, self::HER);
        $order = $this->order(self::HER, $browser, $user);
        $guest = $this->order(self::HER, $browser);
        $this->assertSame((string) $clicks['won'], OrderRows::get($order)['ad_touch_id']);
        $told = array();
        foreach (explode(', ', $acts) as $act) {
            if ($act === 'erased') {
                $told[] = $this->forget(self::HER, ...array_values($clicks));
            } elseif ($act === 'an hourly run') {
                Background::run(30);
                $this->assertSame('', OrderRows::get($order)['account_hash']);
                $this->assertSame((string) $clicks['won'], OrderRows::get($order)['ad_touch_id']);
            } elseif ($act === 'registered again') {
                $this->account(self::HER);
            } else {
                $export = wp_json_encode(self::everythingOf(self::HER));
                self::deleteAccount($user, $act === 'deleted');
                if (!$told) {
                    $this->assertSame($export, wp_json_encode(self::everythingOf(self::HER)), 'she is told the same as before');
                    $this->assertStringContainsString('idle-' . $user, $export);
                }
            }
        }
        $this->assertSame(array(array(array($clicks['open'], $clicks['won']), array(), false)), $told);
        $this->assertSame('', Touches::get($clicks['open'])['click_id']);
        $this->assertSame(array('', ''), array(Touches::get($clicks['won'])['click_id'], Touches::get($clicks['won'])['account_hash']));
        foreach (array($order, $guest) as $one) {
            $this->assertSame(array('erased', '', (string) $clicks['won']), array(OrderRows::get($one)['evidence'], OrderRows::get($one)['visitor'], OrderRows::get($one)['ad_touch_id']));
        }
        $this->assertSame('0', $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT COUNT(*) FROM %i WHERE visitor = %s OR hash IN (%s, %s)', Schema::table('identities'), $browser, Identities::hash(Identities::EMAIL, self::HER), Identities::hash(Identities::ACCOUNT, $user))));
    }

    public function orderOfActs(): array
    {
        $acts = array('deleted, erased', 'deleted, an hourly run, erased', 'erased, deleted', 'deleted, registered again, erased', 'deleted unseen, erased', 'deleted unseen, an hourly run, erased', 'deleted unseen, an hourly run, registered again, erased');
        return array_combine($acts, array_chunk($acts, 1));
    }

    /**
     * He is not she: what he came by stays, whether he has an account, had one, or ordered as a guest.
     *
     * @dataProvider others
     */
    public function testADeletedAccountTakesNothingOfWhoeverSharesItsBrowser(string $he, bool $isTold): void
    {
        $browser = bin2hex(random_bytes(16));
        list($her, $hers) = $this->shopper($browser, self::HER);
        $this->order(self::HER, $browser, $her);
        list($him, $his) = $this->shopper($browser, self::HIM, 86400);
        if ($he === 'ordered as a guest') {
            self::deleteAccount($him);
            $this->order(self::HIM, $browser);
        } elseif ($he === 'had an account') {
            $order = $this->order(self::HIM, $browser, $him);
            self::deleteAccount($him);
            Background::run(30);
            $this->assertSame('', OrderRows::get($order)['account_hash']);
        }
        self::deleteAccount($her, $isTold);
        Background::run(30);
        list($left, $told, $kept) = $this->forget(self::HER, $hers['idle'], $hers['won'], $his['idle'], $his['won']);
        $this->assertSame(array(array($hers['won'], $his['idle'], $his['won']), 1, true), array($left, count($told), $kept));
        $this->assertSame(array('', 'idle-' . $him), array(Touches::get($hers['won'])['click_id'], Touches::get($his['idle'])['click_id']));
        $this->assertSame(array($browser), Identities::visitors(Identities::EMAIL, Identities::hash(Identities::EMAIL, self::HIM)));
        foreach (array(array(Identities::EMAIL, self::HER), array(Identities::ACCOUNT, $her)) as $who) {
            $this->assertSame(array(), Identities::visitors($who[0], Identities::hash(...$who)));
        }
        $this->assertSame('0', $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT COUNT(*) FROM %i WHERE account_hash IN (%s, %s)', Schema::table('touches'), Identities::hash(Identities::EMAIL, self::HER), Identities::hash(Identities::ACCOUNT, $her))));
    }

    public function others(): array
    {
        return array(
            'he has an account' => array('has an account', true),
            'he has an account, hers went unseen' => array('has an account', false),
            'he had an account' => array('had an account', true),
            'he ordered as a guest' => array('ordered as a guest', true),
        );
    }

    /** Hers went before the plugin could note whose it was, and he may have had one too. */
    public function testADeletedAccountThatMayHaveBeenHisIsKept(): void
    {
        $browser = bin2hex(random_bytes(16));
        list($her, $hers) = $this->shopper($browser, self::HER);
        $this->order(self::HER, $browser, $her);
        $this->links($browser, self::HIM);
        $this->order(self::HIM, $browser);
        self::deleteAccount($her, false);
        Background::run(30);
        list($left, $told, $kept) = $this->forget(self::HER, $hers['idle']);
        $this->assertSame(array(array($hers['idle']), 1, true), array($left, count($told), $kept));
        // Once he is erased as well, it is nobody's.
        $this->assertSame(array(array(), array(), false), $this->forget(self::HIM, $hers['idle']));
    }

    public function testWhatADeletedAccountCameByIsItsAddressesAndNobodyElses(): void
    {
        $browser = bin2hex(random_bytes(16));
        list($her, $clicks) = $this->shopper($browser, self::HER);
        // The one above is the first of her order.
        $clicks['too'] = $this->click($browser, 'too-' . $her, 8000);
        $this->links($browser, self::HIM);
        self::deleteAccount($her);
        $this->assertSame((string) $clicks['won'], OrderRows::get($this->order(self::HER, ''))['ad_touch_id']);
        $this->assertSame('0', OrderRows::get($this->order(self::HIM, ''))['ad_touch_id']);
        $told = wp_json_encode(self::everythingOf(self::HIM));
        $this->assertSame(array(false, false, false), array(strpos($told, 'open-' . $her) !== false, strpos($told, 'idle-' . $her) !== false, strpos($told, 'won-' . $her) !== false));
        $this->assertStringContainsString('too-' . $her, wp_json_encode(self::everythingOf(self::HER)));
        // That she was the first known after it is no proof that she clicked it, and he was there too.
        PersonalData::erase(self::HER);
        $this->assertSame(array(SharedBrowser::SOMEBODYS, 'too-' . $her, null), array(Touches::get($clicks['too'])['account_hash'] ?? 'gone', Touches::get($clicks['too'])['click_id'] ?? 'gone', Touches::get($clicks['idle'])));
    }

    /** As 0.3.1 left it: the account was gone, so its link and its clicks were kept for whoever that might be. */
    public function testWhatAnEarlierErasureLeftIsFinished(): void
    {
        $browsers = array(bin2hex(random_bytes(16)), bin2hex(random_bytes(16)));
        list($her, $hers) = $this->shopper($browsers[0], self::HER);
        list($him, $his) = $this->shopper($browsers[1], self::HIM);
        $GLOBALS['wpdb']->delete(Schema::table('identities'), array('kind' => 'email', 'visitor' => $browsers[0]));
        $GLOBALS['wpdb']->delete(Schema::table('identities'), array('kind' => 'email', 'visitor' => $browsers[1]));
        $later = $this->click($browsers[0], 'of-whoever-came-back', 60);
        self::deleteAccount($her, false);
        // Nobody asked for what an order still names.
        $tablet = bin2hex(random_bytes(16));
        $open = $this->click($tablet, 'privacy-open', 7200);
        Identities::link(Identities::ACCOUNT, $named = Identities::hash(Identities::ACCOUNT, 999999999), $tablet);
        $GLOBALS['wpdb']->update(Schema::table('orders'), array('account_hash' => $named), array('order_id' => $this->order('order-of@example.com', '')));
        $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare('UPDATE %i SET seen_gmt = %s WHERE visitor IN (%s, %s)', Schema::table('identities'), gmdate('Y-m-d H:i:s', time() - 600), ...$browsers));
        update_option(Background::PLACE, array_diff_key((array) get_option(Background::PLACE), array('orphans' => 1)));
        Background::run(30);
        $this->assertSame(array(null, null, null), array_map(array(Touches::class, 'get'), array_values($hers)));
        $this->assertSame('of-whoever-came-back', Touches::get($later)['click_id']);
        $this->assertSame(array(), Identities::visitors(Identities::ACCOUNT, Identities::hash(Identities::ACCOUNT, $her)));
        $this->assertSame('idle-' . $him, Touches::get($his['idle'])['click_id']);
        $this->assertSame(array($browsers[1]), Identities::visitors(Identities::ACCOUNT, Identities::hash(Identities::ACCOUNT, $him)));
        $this->assertSame(array('privacy-open', array($tablet)), array(Touches::get($open)['click_id'], Identities::visitors(Identities::ACCOUNT, $named)));
    }

    /** On a computer she shared. He lives there, and all that told of his address was an order made anonymous since. */
    public function testWhatAnEarlierErasureLeftIsToldFromWhatIsSomebodyElses(): void
    {
        $shared = bin2hex(random_bytes(16));
        list($her, $hers) = $this->shopper($shared, self::HER);
        list($him, $his) = $this->shopper($shared, self::HIM);
        $GLOBALS['wpdb']->delete(Schema::table('identities'), array('kind' => 'email', 'visitor' => $shared));
        self::deleteAccount($her, false);
        PersonalData::finish();
        $this->assertSame(array(null, null), array_map(array(Touches::class, 'get'), array($hers['idle'], $hers['won'])));
        foreach (array('open-' . $her => $hers['open'], 'open-' . $him => $his['open'], 'idle-' . $him => $his['idle']) as $id => $click) {
            $this->assertSame($id, Touches::get($click)['click_id'] ?? 'gone');
        }
        $this->assertSame(array(), Identities::visitors(Identities::ACCOUNT, Identities::hash(Identities::ACCOUNT, $her)));
        $this->assertSame(array($shared), Identities::visitors(Identities::ACCOUNT, Identities::hash(Identities::ACCOUNT, $him)));
    }

    /** In a network an account can sign in and order in a shop that does not have it on its list. */
    public function testAnAccountThatLeavesANetworkIsForgottenInEveryShop(): void
    {
        $browser = bin2hex(random_bytes(16));
        list($her, $clicks) = $this->shopper($browser, self::HER);
        $this->on('pre_get_blogs_of_user', static function () {
            return array();
        });
        do_action('wpmu_delete_user', $her, get_userdata($her));
        $address = Identities::hash(Identities::EMAIL, self::HER);
        $this->assertSame(array(SharedBrowser::stampsOf(array($address))[0], $address), array(Touches::get($clicks['open'])['account_hash'], Touches::get($clicks['idle'])['account_hash']));
        $this->assertSame(array(), Identities::visitors(Identities::ACCOUNT, Identities::hash(Identities::ACCOUNT, $her)));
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
        $this->on('prosper202_oa_touches_deleted', static function ($ids) use (&$deleted) {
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
            if ($file->getFilename() === 'Options.php') {
                continue; // It is given the name, by a call that is read here.
            }
            $code = (string) file_get_contents($file->getPathname());
            // Options::delete() clears every place it is cached in.
            $this->assertSame(0, preg_match_all('/\\bdelete_option\\(/', $code), $file->getPathname());
            $calls = preg_match_all("/\\b(?:(?:update|add)_option|Options::(?:add|save|swap))\\(/", $code);
            $this->assertSame($calls, preg_match_all("/\\b(?:(?:update|add)_option|Options::(?:add|save|swap))\\(\\s*(?:self::([A-Z_]+)|'([a-z0-9_]+)')/", $code, $found, PREG_SET_ORDER), $file->getPathname() . ' stores an option under a name this test cannot read');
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
