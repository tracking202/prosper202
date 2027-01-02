<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Orders\Recorder;
use Prosper202\OrderAttribution\Orders\SharedBrowser;
use Prosper202\OrderAttribution\Privacy\PersonalData;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Touches;

/**
 * Households with a phone for each and a computer for all, who click, sign in, order, register and go in an order that
 * dice decide. Beside the store runs a diary of who did what where. Each order's ad has to be the one that the diary
 * says, and it may only get better. The diary knows people, and nothing of hashes, stamps or tables.
 */
final class OrderHouseholdsTest extends TestCase
{
    use OrderHelpers {
        tearDown as private putBack;
    }

    private $dice = 0;
    private $now = 0;
    /** @var array<int, array<string, mixed>> */
    private $people = array();
    /** @var array<int, array{who: int, at: int, browser: string, in: bool, whose?: int}> by click: in the account of who made it or in none, and whose the store wrote down that it is */
    private $clicks = array();
    /** @var array<int, array<string, mixed>> by order */
    private $bought = array();
    /** @var WC_Order[] */
    private $made = array();
    /** @var array<string, array<int, array{who: int, at: int}>> by browser: who ordered there, by order, and when each was last signed in, by person */
    private $buyers = array();
    private $signIns = array();
    /** @var array<int, string[]> by person: the browsers where they once did */
    private $places = array();
    /** @var array<string, int> by browser: who is signed in */
    private $in = array();
    /** @var string[] for whoever has to find out what went wrong */
    private $diary = array();

    protected function tearDown(): void
    {
        foreach ($this->people as $one) {
            $one['user'] && wp_delete_user($one['user']);
        }
        // Hundreds of them would make the background run of another test a long one.
        foreach ($this->made as $order) {
            $order->delete(true);
        }
        $this->people = $this->made = array();
        $this->putBack();
    }

    private function roll(int $sides): int
    {
        $this->dice = ($this->dice * 1103515245 + 12345) % 2147483648;
        return intdiv($this->dice, 65536) % $sides;
    }

    /** What is stored in this moment happened then. */
    private function past(string $browser, int $at): void
    {
        global $wpdb;
        $recent = gmdate('Y-m-d H:i:s', time() - 7200);
        $wpdb->query($wpdb->prepare('UPDATE %i SET seen_gmt = %s WHERE visitor = %s AND seen_gmt > %s', Schema::table('identities'), gmdate('Y-m-d H:i:s', $at), $browser, $recent));
    }

    private function bringUpToDate(): void
    {
        $this->nextRequest();
        Prosper202\OrderAttribution\Orders\MoneySync::flush();
        Recorder::recreditLinked();
        $_COOKIE = array();
        wp_set_current_user(0);
    }

    private function signIn(int $who, string $browser): void
    {
        $user = get_userdata($this->people[$who]['user']);
        $this->browser($browser);
        wp_set_current_user($user->ID);
        do_action('wp_login', $user->user_login, $user);
        $this->bringUpToDate();
        $this->past($browser, $this->now += 60);
        $this->in[$browser] = $who;
        $this->signIns[$browser][$who] = array('who' => $who, 'at' => $this->now);
        $this->places[$who][$browser] = $browser;
        $this->diary[] = "$who signs in on " . substr($browser, 0, 4);
    }

    private function clicks(int $who, string $browser): void
    {
        $isIn = isset($this->in[$browser]);
        wp_set_current_user($isIn ? $this->people[$who]['user'] : 0);
        $id = $this->seenAt($browser, $this->now += 60);
        wp_set_current_user(0);
        $this->clicks[$id] = array('who' => $who, 'at' => $this->now, 'browser' => $browser, 'in' => $isIn);
        $this->diary[] = "$who clicks $id on " . substr($browser, 0, 4) . ($isIn ? ', signed in' : '');
    }

    /** @param string $browser '' for an order that staff make */
    private function orders(int $who, string $browser): void
    {
        $user = $browser === '' || isset($this->in[$browser]) ? $this->people[$who]['user'] : 0;
        $browser === '' || $this->browser($browser);
        wp_set_current_user($browser === '' ? 0 : $user);
        $this->made[] = $order = $this->order($this->people[$who]['email'], array('customer' => $user));
        $browser === '' || $this->checkout($order);
        $this->bringUpToDate();
        $this->now += 60;
        $known = $this->places[$who] ?? array();
        $this->bought[$order->get_id()] = array('order' => $order, 'who' => $who, 'at' => $this->now, 'browser' => $browser, 'user' => $user);
        $may = $this->may($order->get_id());
        $ad = (int) $this->row($order)['ad_touch_id'];
        $this->diary[] = "$who orders " . $order->get_id() . ' on ' . (substr($browser, 0, 4) ?: 'the telephone') . ($user ? ' in the account' : '') . ": $ad";
        $this->assertSame($may ? max($may) : 0, $ad, $this->diary());
        $this->bought[$order->get_id()]['ad'] = $ad;
        $this->age($order, $this->now);
        if ($browser !== '') {
            $this->past($browser, $this->now);
            $this->buyers[$browser][$order->get_id()] = array('who' => $who, 'at' => $this->now);
            $this->places[$who][$browser] = $browser;
            if ($user) {
                $this->signIns[$browser][$who] = array('who' => $who, 'at' => $this->now);
            }
        }
        $this->found($who, $known);
    }

    /** @return int whoever was the first known to be at a browser after a click made in no account there, -1 for nobody yet */
    private function next(array $click): int
    {
        $next = array('who' => $click['whose'] ?? -1, 'at' => isset($click['whose']) ? 0 : PHP_INT_MAX);
        foreach (array_merge($this->buyers[$click['browser']] ?? array(), $this->signIns[$click['browser']] ?? array()) as $one) {
            $next = $one['at'] > $click['at'] && $one['at'] < $next['at'] ? $one : $next;
        }
        return $next['who'];
    }

    /** What somebody did on a browser is about to be forgotten, and with it whose the clicks before that were. */
    private function writesDown(int $who, string $browser, int $at): void
    {
        foreach ($this->clicks as $id => $click) {
            if ($click['browser'] === $browser && !$click['in'] && $click['at'] < $at && $this->next($click) === $who) {
                $this->clicks[$id]['whose'] = $who;
            }
        }
    }

    /** @return int[] the clicks that may have led to an order, as far as anybody can know */
    private function may(int $order): array
    {
        $bought = $this->bought[$order];
        $known = $this->places[$bought['who']] ?? array();
        return array_keys(array_filter($this->clicks, function ($click) use ($bought, $known) {
            return $click['at'] < $bought['at'] && ($click['browser'] === $bought['browser'] || in_array($click['browser'], $known, true)
                && ($click['in'] ? $click['who'] === $bought['who'] : in_array($this->next($click), array(-1, $bought['who']), true)));
        }));
    }

    /** Somebody is known where they were not: within the hour an order of theirs that had no ad has one, when there is one. */
    private function found(int $who, array $known): void
    {
        if (array_diff($this->places[$who] ?? array(), $known)) {
            Background::run(30);
            $this->better($who);
        }
    }

    /** An ad only makes place for an earlier one when it is known by now to be somebody else's. */
    private function better(int $found = -1): void
    {
        foreach ($this->bought as $id => $bought) {
            $ad = (int) OrderRows::get($id)['ad_touch_id'];
            $may = $this->may($id);
            if ($ad !== $bought['ad']) {
                $this->assertContains($ad, $may, "$id had {$bought['ad']}: " . $this->diary());
                $this->assertTrue($ad > $bought['ad'] || !in_array($bought['ad'], $may, true), "$id had {$bought['ad']}, has $ad: " . $this->diary());
            }
            $this->assertFalse($bought['who'] === $found && $ad === 0 && $may, "$id has none: " . $this->diary());
            $this->bought[$id]['ad'] = $ad;
        }
    }

    private function forgets(int $order): void
    {
        list('who' => $who, 'browser' => $browser, 'at' => $at) = $this->bought[$order];
        $this->writesDown($who, $browser, $at);
        unset($this->bought[$order], $this->buyers[$browser][$order]);
    }

    private function diary(): string
    {
        return implode("\n", $this->diary);
    }

    private function oneDay(): void
    {
        $this->now += 3600 * (2 + $this->roll(20));
        $who = $this->roll(count($this->people));
        $one = $this->people[$who];
        $browser = $one['browsers'][$this->roll(2)];
        $theirs = array_keys(array_filter($this->bought, static function ($bought) use ($who) {
            return $bought['who'] === $who;
        }));
        $roll = $this->roll(100);
        if ($roll < 5 && !$one['user']) {
            $known = $this->places[$who] ?? array();
            $this->people[$who]['user'] = $user = $this->customer($one['email']);
            unset($this->in[$browser]);
            wc_update_new_customer_past_orders($user);
            $this->diary[] = "$who registers";
            $this->signIn($who, $browser);
            foreach ($theirs as $id) {
                $this->bought[$id]['user'] = $user;
            }
            $this->found($who, $known);
        } elseif ($roll < 8 && $one['user']) {
            $this->diary[] = "$who's account is deleted";
            wp_delete_user($one['user']);
            $this->people[$who]['user'] = 0;
            $this->in = array_diff($this->in, array($who));
            foreach ($this->signIns as $there => $all) {
                isset($all[$who]) && $this->writesDown($who, $there, $all[$who]['at']);
                unset($this->signIns[$there][$who]);
            }
            $this->bringUpToDate();
        } elseif ($roll < 13 && $theirs) {
            $id = $theirs[$this->roll(count($theirs))];
            $order = $this->bought[$id]['order'];
            $this->diary[] = "$id of $who is deleted";
            $this->forgets($id);
            $order->delete(true);
            $this->bringUpToDate();
        } elseif ($roll < 16 && count($theirs) > 1) {
            $id = $theirs[$this->roll(count($theirs))];
            $this->diary[] = "$id of $who is made anonymous";
            $this->forgets($id);
            WC_Privacy_Erasers::remove_order_personal_data(wc_get_order($id));
            $this->bringUpToDate();
            $counted = Recorder::creditsOf(OrderRows::get($id));
            foreach (array_keys($this->bought) as $other) {
                $counted = array_diff($counted, Recorder::creditsOf(OrderRows::get($other)));
            }
            // Those lead to nobody from then on.
            $this->clicks = array_diff_key($this->clicks, array_flip($counted));
        } elseif ($roll < 20) {
            $this->orders($who, '');
        } else {
            if (($this->in[$browser] ?? $who) !== $who || $this->roll(2)) {
                unset($this->in[$browser]);
            }
            $signsIn = $one['user'] && !isset($this->in[$browser]) ? $this->roll(4) : 0;
            $signsIn === 1 && $this->signIn($who, $browser);
            $this->roll(2) && $this->clicks($who, $browser);
            $signsIn === 2 && $this->signIn($who, $browser);
            $this->roll(3) || $this->orders($who, $browser);
        }
        $this->better();
    }

    private function customer(string $email): int
    {
        $user = wp_insert_user(array('user_login' => 'h' . bin2hex(random_bytes(6)), 'user_pass' => 'x', 'user_email' => $email, 'role' => 'customer'));
        $this->assertIsInt($user);
        return $user;
    }

    /** @dataProvider households */
    public function testEachOrderHasTheAdThatWhoeverSawItAllWouldNameIt(int $seed, int $size): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        $this->on('doing_it_wrong_trigger_error', '__return_false');
        $this->setting('window_days', 90);
        $this->setting('keep_days', 400);
        $this->dice = $seed;
        $this->now = time() - 88 * 86400;
        $shared = $this->visitor();
        for ($i = 0; $i < $size; $i++) {
            $email = strtolower($this->email());
            $this->people[$i] = array('email' => $email, 'user' => $this->roll(2) ? $this->customer($email) : 0, 'browsers' => array($this->visitor(), $shared));
        }
        for ($i = 0; $i < 70; $i++) {
            $this->oneDay();
        }
        Background::run(30);
        $this->diary[] = 'an hourly run';
        $this->better();
        $this->assertNotEmpty(array_filter(array_column($this->bought, 'ad')));

        $gone = $this->people[0];
        $told = wp_json_encode(array_column(PersonalData::export($gone['email'], 1)['data'], 'item_id'));
        $ads = $counted = array();
        foreach ($this->bought as $id => $bought) {
            if ($bought['who'] === 0) {
                $ads[] = $bought['ad'];
                array_push($counted, ...Recorder::creditsOf(OrderRows::get($id)));
            }
        }
        foreach ($this->clicks as $id => $click) {
            $isHers = $click['in'] ? $click['who'] === 0 : in_array($this->next($click), array(-1, 0), true);
            // Made signed in by somebody who still has an account or an order here, it is not told even as the ad of an order of hers.
            $isAnothers = $click['in'] && $click['who'] !== 0 && ($this->people[$click['who']]['user'] || in_array($click['who'], array_column($this->bought, 'who'), true));
            $isHers = !$isAnothers && in_array($id, $ads, true) || $isHers && in_array($click['browser'], $this->places[0] ?? array(), true);
            // One that is only the first or the last of an order of hers, and somebody else's by now, may be told or not.
            if ($isHers || $isAnothers || !in_array($id, $counted, true)) {
                $this->assertSame($isHers, strpos($told, '"prosper202-click-' . $id . '"') !== false, "$id told: " . $this->diary());
            }
        }
        // Where somebody else with an order or an account was too, only what she clicked in her account is surely hers.
        $shared = array();
        foreach ($this->people as $who => $one) {
            if ($who !== 0 && ($one['user'] || in_array($who, array_column($this->bought, 'who'), true))) {
                $shared += $this->places[$who] ?? array();
            }
        }
        PersonalData::erase($gone['email']);
        $this->diary[] = '0 is erased';
        foreach ($this->bought as $id => $bought) {
            $this->assertSame((string) $bought['ad'], OrderRows::get($id)['ad_touch_id'], "$id after: " . $this->diary());
        }
        foreach ($this->clicks as $id => $click) {
            $isOthers = $click['in'] ? $click['who'] !== 0 : in_array($click['browser'], $shared, true);
            $isOthers && $this->assertNotNull(Touches::get($id), "$id is gone: " . $this->diary());
            $click['in'] && $click['who'] === 0 && $this->assertSame('', Touches::get($id)['click_id'] ?? '', "$id is there: " . $this->diary());
        }
        $hashes = array(Identities::hash('email', $gone['email']), Identities::hash('account', $gone['user']) ?: 'none');
        $hashes = array_merge($hashes, SharedBrowser::stampsOf($hashes));
        foreach (array('touches' => 'account_hash', 'identities' => 'hash', 'orders' => 'email_hash') as $table => $column) {
            $this->assertSame('0', $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT COUNT(*) FROM %i WHERE %i IN (%s, %s, %s, %s)', Schema::table($table), $column, ...$hashes)), $table);
        }
    }

    public function households(): array
    {
        $all = array();
        // P202_HOUSEHOLDS=100 for an afternoon. Else those that met the most faults when each was put back.
        $many = (int) getenv('P202_HOUSEHOLDS');
        foreach ($many ? range(1, $many) : array(1, 2, 7, 8, 14, 16, 19, 20) as $seed) {
            $all["household $seed"] = array($seed, 1 + $seed % 3);
        }
        return $all;
    }
}
