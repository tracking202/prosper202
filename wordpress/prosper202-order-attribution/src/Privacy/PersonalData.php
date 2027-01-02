<?php

namespace Prosper202\OrderAttribution\Privacy;

use Prosper202\OrderAttribution\Admin\Say;
use Prosper202\OrderAttribution\DatabaseError;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Orders\Recorder;
use Prosper202\OrderAttribution\Orders\SharedBrowser;
use Prosper202\OrderAttribution\Orders\Store;
use Prosper202\OrderAttribution\Plugin;
use Prosper202\OrderAttribution\Report\Words;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Settings;
use Prosper202\OrderAttribution\Touches;

defined('ABSPATH') || exit;

/** Answers Tools > Export and Erase Personal Data, and writes the text for the store's privacy policy. */
final class PersonalData
{
    const PER_PAGE = 100;

    public static function register(): void
    {
        add_filter('wp_privacy_personal_data_exporters', static function ($exporters) {
            $exporters['prosper202-order-attribution'] = array('exporter_friendly_name' => __('Prosper202: ads and orders', 'prosper202-order-attribution'), 'callback' => array(self::class, 'export'));
            return $exporters;
        });
        // Before WooCommerce's own, which may take the names off the orders that tell whose a browser is.
        add_filter('wp_privacy_personal_data_erasers', static function ($erasers) {
            $erasers['prosper202-order-attribution'] = array('eraser_friendly_name' => __('Prosper202: ads and orders', 'prosper202-order-attribution'), 'callback' => array(self::class, 'erase'));
            return $erasers;
        }, 5);
        add_action('admin_init', array(self::class, 'policy'));
        add_action('deleted_user', array(self::class, 'onDeleted'), 10, 3);
        add_action('wpmu_delete_user', array(self::class, 'onLeaving'), 10, 2);
    }

    /**
     * @param mixed $id
     * @param mixed $reassign
     * @param mixed $user
     */
    public static function onDeleted($id, $reassign = null, $user = null): void
    {
        // A site of a network says so too of a user it only takes off its own list.
        if ($user instanceof \WP_User && !get_userdata((int) $id)) {
            Plugin::quietly(static function () use ($user) {
                self::leaveToAddress($user);
            }, 'what a deleted account came by could not be left to its address');
        }
    }

    /**
     * Before a network deletes a user, which tells none of its sites but the one that is asked.
     *
     * @param mixed $id
     * @param mixed $user
     */
    public static function onLeaving($id, $user = null): void
    {
        if (!$user instanceof \WP_User) {
            return;
        }
        // Somebody can sign in and order on a site that does not have them on its list.
        Schema::onEverySite(static function () use ($user) {
            if (get_option(Schema::OPTION) !== false) {
                Plugin::quietly(static function () use ($user) {
                    self::leaveToAddress($user);
                }, 'what a deleted account came by could not be left to its address');
            }
        });
    }

    /**
     * With an account goes what told whose its browsers and clicks were. The address it had says so from then on: a
     * request to erase it finds them, and nobody else's order is counted for them.
     *
     * @throws \RuntimeException when the database refused
     */
    private static function leaveToAddress(\WP_User $user): void
    {
        $account = Identities::hash(Identities::ACCOUNT, $user->ID);
        $email = Identities::hash(Identities::EMAIL, $user->user_email);
        if ($email === '') {
            return;
        }
        $identities = Schema::table('identities');
        $known = array_flip(self::column("SELECT visitor AS one FROM %i WHERE kind = 'email' AND hash = %s", array($identities, $email)));
        foreach (self::rows("SELECT identity_id, visitor FROM %i WHERE kind = 'account' AND hash = %s", array($identities, $account)) as $link) {
            // Its sign-in also told whose the clicks before it were.
            SharedBrowser::stamp(SharedBrowser::losing($link['visitor'], array($account), 0), $email);
            isset($known[$link['visitor']])
                ? self::write('DELETE FROM %i WHERE identity_id = %d', array($identities, (int) $link['identity_id']))
                : self::write("UPDATE %i SET kind = 'email', hash = %s WHERE identity_id = %d", array($identities, $email, (int) $link['identity_id']));
        }
        foreach (array($account => $email) + array_combine(SharedBrowser::stampsOf(array($account)), SharedBrowser::stampsOf(array($email))) as $was => $is) {
            self::write('UPDATE %i SET account_hash = %s WHERE account_hash = %s', array(Schema::table('touches'), $is, $was));
        }
        // WooCommerce takes the account off its orders too, and the background would meet that within the hour.
        self::write("UPDATE %i SET account_hash = '' WHERE account_hash = %s", array(Schema::table('orders'), $account));
    }

    /**
     * @param string $email
     * @param int $page
     * @return array{data: array<int, array<string, mixed>>, done: bool}
     */
    public static function export($email, $page = 1): array
    {
        $hashes = self::hashes((string) $email);
        $from = (max(1, (int) $page) - 1) * self::PER_PAGE;
        $data = array();
        $orders = self::ordersOf($hashes, $from);
        list($strangers, $gone, $others) = $hashes ? self::besideThem(array_values($hashes)) : array(array(), array(), array());
        $two = array($hashes['account'] ?? '', $hashes['email'] ?? '');
        $theirs = array_merge($two, SharedBrowser::stampsOf($two));
        // Of a click that was made signed in, whoever was signed in is told and nobody else. A stamp says less.
        $notAnothers = array_merge($theirs, $gone, array(SharedBrowser::SOMEBODYS));
        foreach ($orders as $row) {
            $isStrangers = in_array($row['ad_visitor'], $strangers, true) || !in_array((string) $row['ad_account'], $notAnothers, true) && strpos((string) $row['ad_account'], SharedBrowser::FIRST) !== 0;
            if ($isStrangers) {
                $row = array_merge($row, array('platform' => '', 'campaign' => '', 'campaign_id' => '', 'evidence' => ''));
            }
            $data[] = array(
                'group_id' => 'prosper202-orders',
                'group_label' => __('How your orders were matched to ads', 'prosper202-order-attribution'),
                'item_id' => 'prosper202-order-' . $row['order_id'],
                'data' => self::pairs(array(
                    __('Order', 'prosper202-order-attribution') => $row['order_id'],
                    __('Placed', 'prosper202-order-attribution') => Words::moment($row['placed']),
                    __('Ad platform', 'prosper202-order-attribution') => (string) $row['platform'] === '' ? '' : Words::platform($row['platform']),
                    __('Campaign', 'prosper202-order-attribution') => (string) $row['campaign'] !== '' ? $row['campaign'] : (string) $row['campaign_id'],
                    __('How it was matched', 'prosper202-order-attribution') => $isStrangers
                        ? __('The ad was clicked in a browser that is linked to another account or email address, so nothing is told of it here.', 'prosper202-order-attribution')
                        : Say::evidence($row),
                    __('Source noted by WooCommerce', 'prosper202-order-attribution') => $isStrangers || in_array($row['visitor'], $strangers, true) ? '' : $row['woo_source'],
                )),
            );
        }
        // The browsers known to be theirs or that placed their orders, and the entry pages WooCommerce kept with their
        // orders. Not what came while somebody else was signed in on a computer they share, or was the next to order there.
        $touches = $hashes ? self::rows(
            'SELECT t.* FROM %i t WHERE t.account_hash IN ' . self::marks($theirs) . ' OR t.visitor NOT IN ' . self::marks($strangers ?: array('')) . ' AND (t.account_hash IN ' . self::marks($gone ?: array('')) . ' AND t.touch_id NOT IN ' . self::marks($others ?: array('0'))
            . " AND (t.visitor IN (SELECT i.visitor FROM %i i WHERE i.kind IN ('account', 'email') AND i.hash IN (%s, %s)) OR t.visitor IN (SELECT v.visitor FROM %i v WHERE (v.account_hash = %s OR v.email_hash = %s) AND v.visitor <> '')) OR (t.account_hash IN " . self::marks($notAnothers) . ' OR t.account_hash LIKE %s) AND t.touch_id IN (SELECT o.ad_touch_id FROM %i o INNER JOIN %i c ON c.touch_id = o.ad_touch_id AND ' . Touches::beforeSql('c', 'o') . ' WHERE o.account_hash = %s OR o.email_hash = %s)) ORDER BY t.touch_id LIMIT %d OFFSET %d',
            array_merge(array(Schema::table('touches')), $theirs, $strangers ?: array(''), $gone ?: array(''), $others ?: array('0'), array(Schema::table('identities')), $two, array(Schema::table('orders')), $two, $notAnothers, array(SharedBrowser::FIRST . '%', Schema::table('orders'), Schema::table('touches')), $two, array(self::PER_PAGE, $from))
        ) : array();
        foreach ($touches as $row) {
            $data[] = array(
                'group_id' => 'prosper202-clicks',
                'group_label' => __('Ads and links that brought you to this store', 'prosper202-order-attribution'),
                'item_id' => 'prosper202-click-' . $row['touch_id'],
                'data' => self::pairs(array(
                    __('When', 'prosper202-order-attribution') => Words::moment($row['touched_gmt']),
                    __('Ad platform', 'prosper202-order-attribution') => $row['platform'] === '' ? '' : Words::platform($row['platform']),
                    __('Link tagged as', 'prosper202-order-attribution') => trim($row['source'] . ' ' . $row['medium']),
                    __('Campaign', 'prosper202-order-attribution') => $row['campaign'] !== '' ? $row['campaign'] : $row['campaign_id'],
                    __('Ad', 'prosper202-order-attribution') => $row['content'] !== '' ? $row['content'] : $row['ad_id'],
                    __('Search term or ad group', 'prosper202-order-attribution') => $row['term'],
                    __('Click id given by the ad platform', 'prosper202-order-attribution') => $row['click_id'],
                    __('Page opened', 'prosper202-order-attribution') => $row['landing_path'],
                    __('Website it came from', 'prosper202-order-attribution') => $row['referrer_host'],
                    __('Kind of device', 'prosper202-order-attribution') => $row['device'],
                    __('Random number of the browser', 'prosper202-order-attribution') => $row['visitor'],
                )),
            );
        }
        return array('data' => $data, 'done' => count($orders) < self::PER_PAGE && count($touches) < self::PER_PAGE);
    }

    /**
     * Forgets a person, as person() tells them apart, on whichever of their addresses the request came.
     * Ad clicks no order came from are deleted. A click an order is counted for stays as a bare
     * "this campaign, this day", with nothing left that leads to the person, so the store's sums stay right.
     *
     * @param string $email
     * @param int $page
     * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
     */
    public static function erase($email, $page = 1): array
    {
        $answer = array('items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true);
        $asked = Identities::hash(Identities::EMAIL, (string) $email);
        if ($asked === '') {
            return $answer;
        }
        try {
            $person = self::person((string) $email, $asked);
            $theirs = array_merge($person['accounts'], $person['emails']);
            // What the first page erases no longer tells whose the rest is.
            if ((int) $page <= 1 && self::isLeft($person)) {
                $answer['items_retained'] = true;
                $answer['messages'][] = __('This person shares an email address with another customer\'s account. What belongs to that account was kept. To erase that too, run a request for the account\'s own address.', 'prosper202-order-attribution');
            }
            // Those of a deleted account have its address.
            $clicks = self::column('SELECT touch_id AS one FROM %i WHERE account_hash IN ' . self::marks($theirs), array_merge(array(Schema::table('touches')), $theirs));
            self::eraseClicks($clicks);
            $answer['items_removed'] = (bool) $clicks;
            // That they were the first known after a click is no proof that they made it. It goes only with their own browsers.
            self::write('UPDATE %i SET account_hash = %s WHERE account_hash IN ' . self::marks($theirs), array_merge(array(Schema::table('touches'), SharedBrowser::SOMEBODYS), SharedBrowser::stampsOf($theirs)));
            // Browsers first: what tells whose they are is on the orders.
            list($isTheirs, $values) = self::ordersSql($person);
            $browsers = array_unique(array_merge(
                self::column("SELECT DISTINCT visitor AS one FROM %i WHERE kind IN ('account', 'email') AND hash IN " . self::marks($theirs) . ' LIMIT 50', array_merge(array(Schema::table('identities')), $theirs)),
                self::column("SELECT DISTINCT visitor AS one FROM %i WHERE $isTheirs AND visitor <> '' LIMIT 50", array_merge(array(Schema::table('orders')), $values))
            ));
            foreach (self::others($browsers, $theirs) as $browser => $others) {
                if ($others['are']) {
                    $gone = array_merge($theirs, $others['gone']);
                    self::eraseClicks(self::column('SELECT touch_id AS one FROM %i WHERE visitor = %s AND account_hash IN ' . self::marks($gone), array_merge(array(Schema::table('touches'), $browser), $gone)));
                    $answer['items_retained'] = true;
                    $answer['messages']['browser'] = __('Ad clicks of a browser that is also linked to another account or email address in this store were kept for whoever that is. They are no longer linked to the address you asked to erase.', 'prosper202-order-attribution');
                    SharedBrowser::stamp(SharedBrowser::losing($browser, $gone));
                    self::write('DELETE FROM %i WHERE visitor = %s AND hash IN ' . self::marks($gone), array_merge(array(Schema::table('identities'), $browser), $gone));
                    self::write("UPDATE %i SET visitor = '' WHERE visitor = %s AND $isTheirs", array_merge(array(Schema::table('orders'), $browser), $values));
                } else {
                    self::eraseClicks(self::column('SELECT touch_id AS one FROM %i WHERE visitor = %s', array(Schema::table('touches'), $browser)));
                    self::write("UPDATE %i SET visitor = '' WHERE visitor = %s", array(Schema::table('orders'), $browser));
                    self::write('DELETE FROM %i WHERE visitor = %s', array(Schema::table('identities'), $browser));
                }
                $answer['items_removed'] = true;
            }
            $answer['messages'] = array_values($answer['messages']);
            if (count($browsers) >= 50) {
                $answer['done'] = false;
                return $answer;
            }
            // Erased rows no longer carry the person's hashes, so the next call finds the next ones. Those that tell the
            // rest apart come last: the account's orders, and then those with the address asked for.
            $orders = self::rows(
                "SELECT order_id, root_order_id, kind, evidence, created_gmt, placed_gmt, ad_touch_id, last_touch_id, first_touch_id FROM %i WHERE $isTheirs ORDER BY CASE WHEN email_hash = %s THEN 2 WHEN account_hash <> '' THEN 1 ELSE 0 END, order_id LIMIT %d",
                array_merge(array(Schema::table('orders')), $values, array($asked, self::PER_PAGE))
            );
            if ($orders) {
                self::eraseOrders($orders);
                $answer['items_removed'] = true;
                $answer['done'] = count($orders) < self::PER_PAGE;
            }
        } catch (\RuntimeException $e) {
            Plugin::log('erasing a person\'s data: ' . $e->getMessage());
            // WordPress would call for the next page for ever if this said there is more.
            $answer = array('items_removed' => $answer['items_removed'], 'items_retained' => true, 'done' => true, 'messages' => array(__('Prosper202 could not erase everything because the database refused. Run the request again; the reason is under WooCommerce > Status > Logs > prosper202.', 'prosper202-order-attribution')));
        }
        return $answer;
    }

    /**
     * Who is meant by an address: the account it belongs to or, when it is none's, the account that ordered with it, and
     * every address on that account's orders, as when one was corrected, changed or typed in for once. Somebody else are
     * an address that is another registered customer's own, an account that only ordered with this one's address, and, as
     * nothing tells which is meant, several accounts that ordered with an address that is none's.
     *
     * @return array{asked: string, accounts: string[], emails: string[], others: string[]} hashes; accounts is never empty
     */
    private static function person(string $email, string $asked): array
    {
        $user = get_user_by('email', trim($email));
        $found = array();
        foreach (self::rows("SELECT account_hash, MAX(order_id) AS order_id FROM %i WHERE email_hash = %s AND account_hash <> '' GROUP BY account_hash", array(Schema::table('orders'), $asked)) as $row) {
            $found[$row['account_hash']] = (int) $row['order_id'];
        }
        $account = Identities::accountOf($email) ?: (count($found) === 1 ? (string) array_key_first($found) : '');
        // An email's hash is no account's, so that these queries can never match rows that name nobody.
        $person = array('asked' => $asked, 'accounts' => array($account ?: $asked), 'emails' => array($asked), 'others' => array_diff(array_map('strval', array_keys($found)), array($account)));
        if ($account === '') {
            return $person;
        }
        $emails = array();
        foreach (self::rows("SELECT email_hash, MAX(order_id) AS order_id FROM %i WHERE account_hash = %s AND email_hash <> '' GROUP BY email_hash", array(Schema::table('orders'), $account)) as $row) {
            $emails[$row['email_hash']] = (int) $row['order_id'];
        }
        $buyers = Store::buyers(array_values($emails + $found));
        if (!$user && isset($buyers[$found[$account]])) {
            $user = get_userdata($buyers[$found[$account]]['customer']);
        }
        if ($user) {
            $person['emails'][] = Identities::hash(Identities::EMAIL, $user->user_email);
        }
        foreach ($emails as $hash => $order) {
            $person[in_array(Identities::accountOf($buyers[$order]['email'] ?? ''), array('', $account), true) ? 'emails' : 'others'][] = (string) $hash;
        }
        $person['emails'] = array_values(array_unique($person['emails']));
        return $person;
    }

    /** @return array{0: string, 1: string[]} SQL for the orders that are this person's, and its values. What an account ordered with one of their other addresses is that account's. */
    private static function ordersSql(array $person): array
    {
        return array(
            '(email_hash = %s OR account_hash IN ' . self::marks($person['accounts']) . " OR account_hash = '' AND email_hash IN " . self::marks($person['emails']) . ')',
            array_merge(array($person['asked']), $person['accounts'], $person['emails']),
        );
    }

    /** Whether anything is kept because it is stored for somebody else who shares an address with this person. */
    private static function isLeft(array $person): bool
    {
        list($isTheirs, $values) = self::ordersSql($person);
        $shared = array_merge($person['emails'], $person['others']);
        $marks = self::marks($shared);
        return self::column("SELECT order_id AS one FROM %i WHERE (email_hash IN $marks OR account_hash IN $marks) AND NOT $isTheirs LIMIT 1", array_merge(array(Schema::table('orders')), $shared, $shared, $values))
            || $person['others'] && self::column('SELECT identity_id AS one FROM %i WHERE hash IN ' . self::marks($person['others']) . ' LIMIT 1', array_merge(array(Schema::table('identities')), $person['others']));
    }

    private static function marks(array $values): string
    {
        return '(' . implode(', ', array_fill(0, count($values), '%s')) . ')';
    }

    /**
     * Who else is known of each of these browsers. Somebody else is whoever has an order or an account here. An address
     * or an account that has neither is nobody's: it was mistyped and has been corrected, or the account was deleted.
     *
     * @param string[] $browsers
     * @param string[] $theirs   hashes
     * @return array<string, array{are: bool, gone: string[]}> whether there are others, and the deleted accounts on that browser that cannot have been theirs
     */
    private static function others(array $browsers, array $theirs): array
    {
        $known = array_fill_keys($browsers, array(Identities::ACCOUNT => array(), Identities::EMAIL => array()));
        foreach (array_chunk($browsers, 200) as $some) {
            $marks = self::marks($some);
            foreach (array_merge(
                self::rows("SELECT visitor, kind, hash FROM %i WHERE visitor IN $marks", array_merge(array(Schema::table('identities')), $some)),
                self::rows("SELECT DISTINCT visitor, 'account' AS kind, account_hash AS hash FROM %i WHERE visitor IN $marks AND account_hash NOT IN ('', %s) AND account_hash NOT LIKE %s", array_merge(array(Schema::table('touches')), $some, array(SharedBrowser::SOMEBODYS, SharedBrowser::FIRST . '%')))
            ) as $link) {
                if (!in_array($link['hash'], $theirs, true)) {
                    $known[$link['visitor']][$link['kind']][$link['hash']] = $link['hash'];
                }
            }
        }
        $hashes = array();
        foreach ($known as $kinds) {
            $hashes += $kinds[Identities::ACCOUNT] + $kinds[Identities::EMAIL];
        }
        $ordered = self::withOrders(array_values($hashes));
        $living = array_diff_key($hashes, $ordered) ? self::withAccounts($hashes) : array();
        return array_map(static function ($kinds) use ($ordered, $living) {
            $accounts = array_diff_key($kinds[Identities::ACCOUNT], $ordered, $living, $kinds[Identities::EMAIL]);
            // One who ordered here, and may have had an account once, can have been the deleted one.
            $maybe = array_diff_key(array_intersect_key($kinds[Identities::EMAIL], $ordered), $living);
            return array('are' => (bool) array_intersect_key($kinds[Identities::ACCOUNT] + $kinds[Identities::EMAIL], $ordered + $living), 'gone' => $maybe ? array() : array_values($accounts));
        }, $known);
    }

    /**
     * @param string[] $hashes
     * @return array<string, true> those an order has, as its account or its address
     */
    private static function withOrders(array $hashes): array
    {
        $found = array();
        foreach (array_chunk($hashes, 200) as $some) {
            foreach (array('account_hash', 'email_hash') as $column) {
                $found += array_fill_keys(self::column("SELECT DISTINCT $column AS one FROM %i WHERE $column IN " . self::marks($some), array_merge(array(Schema::table('orders')), $some)), true);
            }
        }
        return $found;
    }

    /**
     * A hash does not say whose it is, so every account is asked. That takes a second or two where there are 200,000.
     *
     * @param array<string, string> $hashes by hash
     * @return array<string, true> those that are an account's now, or its address's
     */
    private static function withAccounts(array $hashes): array
    {
        global $wpdb;
        $found = array();
        $after = 0;
        do {
            $users = self::rows('SELECT ID, user_email FROM %i WHERE ID > %d ORDER BY ID LIMIT 5000', array($wpdb->users, $after));
            foreach ($users as $user) {
                $after = (int) $user['ID'];
                foreach (array(Identities::hash(Identities::ACCOUNT, $after), Identities::hash(Identities::EMAIL, $user['user_email'])) as $hash) {
                    if (isset($hashes[$hash])) {
                        $found[$hash] = true;
                        unset($hashes[$hash]);
                    }
                }
            }
        } while ($hashes && count($users) === 5000);
        return $found;
    }

    /**
     * What an export tells nothing of: browsers that an order of theirs or its ad came from and that are linked to
     * others alone, as when the order was somebody else's first. And what it does tell on their own browsers: clicks made
     * in no account, or in a deleted one that is not known to be another's, but for those that somebody else was the next
     * to order after and no order of theirs is counted for.
     *
     * @param string[] $theirs hashes
     * @return array{0: string[], 1: string[], 2: string[]} browsers, account hashes with '' among them, and those clicks
     */
    private static function besideThem(array $theirs): array
    {
        $orders = Schema::table('orders');
        $identities = Schema::table('identities');
        $marks = self::marks($theirs);
        $strangers = array();
        foreach (array('o.visitor' => '', 't.visitor' => 'INNER JOIN %i t ON t.touch_id = o.ad_touch_id') as $browser => $join) {
            $strangers = array_merge($strangers, self::column(
                "SELECT $browser AS one FROM %i o $join INNER JOIN %i i ON i.visitor = $browser WHERE o.account_hash IN $marks OR o.email_hash IN $marks GROUP BY $browser HAVING SUM(CASE WHEN i.hash IN $marks THEN 1 ELSE 0 END) = 0",
                array_merge($join === '' ? array($orders, $identities) : array($orders, Schema::table('touches'), $identities), $theirs, $theirs, $theirs)
            ));
        }
        $own = array_unique(array_merge(
            self::column("SELECT DISTINCT visitor AS one FROM %i WHERE hash IN $marks", array_merge(array($identities), $theirs)),
            array_diff(self::column("SELECT DISTINCT visitor AS one FROM %i WHERE (account_hash IN $marks OR email_hash IN $marks) AND visitor <> ''", array_merge(array($orders), $theirs, $theirs)), $strangers)
        ));
        $gone = array_column(self::others($own, $theirs), 'gone');
        $first = array();
        foreach (array_chunk($own, 200) as $some) {
            $first += SharedBrowser::firstAfter(self::rows("SELECT touch_id, visitor, touched_gmt, account_hash FROM %i WHERE account_hash = '' AND visitor IN " . self::marks($some), array_merge(array(Schema::table('touches')), $some)));
        }
        $others = array_map('strval', array_keys(array_filter($first, static function ($who) use ($theirs) {
            return $who && !array_intersect($who, $theirs);
        })));
        foreach ($others ? array('ad_touch_id', 'last_touch_id', 'first_touch_id') : array() as $column) {
            $others = array_diff($others, self::column("SELECT DISTINCT $column AS one FROM %i WHERE account_hash IN $marks OR email_hash IN $marks", array_merge(array($orders), $theirs, $theirs)));
        }
        return array($strangers, array_values(array_unique(array_merge(array(''), ...$gone))), array_values($others));
    }

    /**
     * For one order that WooCommerce has made anonymous by itself: its clicks are cut from the person, and its email
     * from their browsers, but nothing that another order needs which still names its buyer. The renewals of a first
     * order need its clicks as it does. They take over what leads to them, so that the last one that goes, or a request to
     * erase the person, still finds them.
     *
     * @throws \RuntimeException when the database refused
     */
    public static function forgetOrder(array $order): void
    {
        $orders = Schema::table('orders');
        $id = (int) $order['order_id'];
        if ($order['kind'] === 'order' && $order['account_hash'] . $order['email_hash'] !== '') {
            self::write(
                "UPDATE %i SET account_hash = %s, email_hash = %s, evidence = %s WHERE root_order_id = %d AND order_id <> %d AND evidence = 'none'",
                array($orders, $order['account_hash'], $order['email_hash'], $order['evidence'], $id, $id)
            );
        }
        $clicks = array_values(self::clicksOf(array($order)));
        $needed = array();
        $marks = implode(', ', array_fill(0, count($clicks), '%d'));
        foreach ($clicks ? array('ad_touch_id', 'last_touch_id', 'first_touch_id') : array() as $column) {
            $needed = array_merge($needed, self::column(
                "SELECT DISTINCT r.$column AS one FROM %i r INNER JOIN %i o ON o.root_order_id = r.order_id WHERE r.$column IN ($marks) AND o.order_id <> %d AND o.evidence <> 'erased'",
                array_merge(array($orders, $orders), $clicks, array($id))
            ));
        }
        self::makeAnonymous(array_values(array_diff($clicks, $needed)));
        $email = $order['email_hash'];
        $isLast = $email !== '' && !self::column('SELECT order_id AS one FROM %i WHERE email_hash = %s AND order_id <> %d LIMIT 1', array($orders, $email, $id));
        $clicks = SharedBrowser::losing($order['visitor'], array($order['account_hash'], $email), $id);
        if ($clicks) {
            SharedBrowser::stamp($clicks, $order['account_hash'] ?: (!$isLast || self::withAccounts(array($email => $email)) ? $email : ''));
        }
        if ($isLast) {
            self::write("DELETE FROM %i WHERE kind = 'email' AND hash = %s", array(Schema::table('identities'), $email));
        }
    }

    /** @return int[] the clicks these orders are counted for; of a renewal, those of its first order once that one is erased */
    private static function clicksOf(array $orders): array
    {
        foreach ($orders as $at => $row) {
            $root = $row['kind'] === 'renewal' ? OrderRows::get((int) $row['root_order_id']) : null;
            $orders[$at] = $root !== null && $root['evidence'] === Recorder::ERASED ? $root : $row;
        }
        $named = array_map(array(Recorder::class, 'creditsOf'), $orders);
        $touches = Touches::many(array_merge(...$named));
        $theirs = array();
        foreach ($orders as $at => $row) {
            foreach (array_intersect($named[$at], array_keys($touches)) as $id) {
                // A later click has the number of one that is lost, and is somebody else's.
                if (Touches::isBefore($touches[$id], OrderRows::placedAt($row))) {
                    $theirs[$id] = $id;
                }
            }
        }
        return $theirs;
    }

    /**
     * Up to 0.3.1, erasing somebody whose account had been deleted before left the browser linked to that account. Each
     * sign-in and each order links the address too, so an account of nobody's without one is what that left. What was
     * clicked there in no account is theirs only when nobody else is known there.
     *
     * @throws \RuntimeException when the database refused
     */
    public static function finish(): void
    {
        $identities = Schema::table('identities');
        $links = self::rows("SELECT a.identity_id, a.visitor, a.hash, a.seen_gmt FROM %i a LEFT JOIN %i e ON e.visitor = a.visitor AND e.kind = 'email' WHERE a.kind = 'account' AND e.identity_id IS NULL", array($identities, $identities));
        $hashes = array_column($links, 'hash', 'hash');
        $hashes = array_diff_key($hashes, self::withOrders(array_values($hashes)));
        $hashes = $hashes ? array_diff_key($hashes, self::withAccounts($hashes)) : array();
        foreach ($links as $link) {
            if (isset($hashes[$link['hash']])) {
                $others = array_diff(self::column('SELECT hash AS one FROM %i WHERE visitor = %s', array($identities, $link['visitor'])), $hashes);
                self::eraseClicks(self::column('SELECT touch_id AS one FROM %i WHERE visitor = %s AND account_hash IN (%s, %s) AND stored_gmt <= %s', array(Schema::table('touches'), $link['visitor'], $link['hash'], $others ? $link['hash'] : '', $link['seen_gmt'])));
                self::write('DELETE FROM %i WHERE identity_id = %d', array($identities, (int) $link['identity_id']));
            }
        }
    }

    /** An order's clicks are cut from the person even when the browser is somebody else's too: they led to this order. */
    private static function eraseOrders(array $orders): void
    {
        self::makeAnonymous(array_values(self::clicksOf($orders)));
        $ids = array_map('intval', array_column($orders, 'order_id'));
        $marks = implode(', ', array_fill(0, count($ids), '%d'));
        foreach (self::rows("SELECT order_id, woo_source FROM %i WHERE order_id IN ($marks) AND woo_source <> ''", array_merge(array(Schema::table('orders')), $ids)) as $row) {
            if (self::namesSomebody($row['woo_source'])) {
                self::write('UPDATE %i SET woo_source = %s WHERE order_id = %d', array(Schema::table('orders'), self::withoutPerson($row['woo_source']), (int) $row['order_id']));
            }
        }
        self::write("UPDATE %i SET visitor = '', account_hash = '', email_hash = '', evidence = 'erased' WHERE order_id IN ($marks)", array_merge(array(Schema::table('orders')), $ids));
    }

    /** An order's source as WooCommerce noted it, without an address a link had in it: 'utm:ann@example.com' stays 'utm'. */
    public static function withoutPerson(string $wooSource): string
    {
        return self::namesSomebody($wooSource) ? explode(':', $wooSource, 2)[0] : $wooSource;
    }

    /** Whether a link's tag holds an email address, also one that was escaped once or twice. */
    private static function namesSomebody(string $tag): bool
    {
        for ($i = 0; $i < 3; $i++) {
            $tag = html_entity_decode(rawurldecode($tag), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return strpos($tag, '@') !== false || strpos($tag, "\u{FF20}") !== false;
    }

    /** @param string[] $clicks their ids */
    private static function eraseClicks(array $clicks): void
    {
        foreach (array_chunk(array_map('intval', $clicks), 200) as $some) {
            $marks = implode(', ', array_fill(0, count($some), '%d'));
            $credited = array();
            foreach (array('ad_touch_id', 'last_touch_id', 'first_touch_id') as $column) {
                $credited = array_merge($credited, self::column("SELECT DISTINCT $column AS one FROM %i WHERE $column IN ($marks)", array_merge(array(Schema::table('orders')), $some)));
            }
            $credited = array_values(array_unique(array_map('intval', $credited)));
            self::makeAnonymous($credited);
            $free = array_values(array_diff($some, $credited));
            if ($free) {
                $marks = implode(', ', array_fill(0, count($free), '%d'));
                self::write("DELETE FROM %i WHERE touch_id IN ($marks)", array_merge(array(Schema::table('touches')), $free));
                do_action('prosper202_oa_touches_deleted', $free);
            }
        }
    }

    /** @param int[] $touches */
    private static function makeAnonymous(array $touches): void
    {
        foreach ($touches as $touch) {
            $row = self::rows('SELECT touched_gmt, source, medium, campaign FROM %i WHERE touch_id = %d', array(Schema::table('touches'), $touch))[0] ?? null;
            if ($row === null) {
                continue;
            }
            // Its day without the time. Midday UTC keeps it on the same day in most of the world.
            $day = substr($row['touched_gmt'], 0, 10) . ' 12:00:00';
            // The reports add up by these three, so they stay unless a link named somebody in them.
            $tags = array_map(static function ($tag) { return self::namesSomebody($tag) ? '' : $tag; }, array($row['source'], $row['medium'], $row['campaign']));
            // The key is made from the visitor and the click id, so it has to go with them.
            self::write(
                "UPDATE %i SET visitor = %s, touch_key = %s, click_id = '', landing_path = '', referrer_host = '', device = '', account_hash = '', content = '', term = '', source = %s, medium = %s, campaign = %s, touched_gmt = %s, stored_gmt = %s WHERE touch_id = %d",
                array_merge(array(Schema::table('touches'), bin2hex(random_bytes(16)), bin2hex(random_bytes(16))), $tags, array($day, $day, $touch))
            );
        }
        if ($touches) {
            do_action('prosper202_oa_touches_anonymised', $touches);
        }
    }

    /**
     * Each of the two is always filled, so that none of these queries can match rows that name nobody.
     *
     * @return array{account: string, email: string}|array{}
     */
    private static function hashes(string $email): array
    {
        $byEmail = Identities::hash(Identities::EMAIL, $email);
        if ($byEmail === '') {
            return array();
        }
        return array('account' => Identities::accountOf($email) ?: $byEmail, 'email' => $byEmail);
    }

    private static function ordersOf(array $hashes, int $from): array
    {
        return $hashes ? self::rows(
            'SELECT o.*, ' . OrderRows::placedSql('o') . ' AS placed, t.platform, t.campaign, t.campaign_id, t.click_id, t.visitor AS ad_visitor, t.account_hash AS ad_account FROM %i o LEFT JOIN %i t ON t.touch_id = o.ad_touch_id AND ' . Touches::beforeSql('t', 'o') . ' WHERE o.account_hash = %s OR o.email_hash = %s ORDER BY o.order_id LIMIT %d OFFSET %d',
            array(Schema::table('orders'), Schema::table('touches'), $hashes['account'], $hashes['email'], self::PER_PAGE, $from)
        ) : array();
    }

    /** @return array<int, array{name: string, value: string}> */
    private static function pairs(array $values): array
    {
        $pairs = array();
        foreach ($values as $name => $value) {
            if ((string) $value !== '') {
                $pairs[] = array('name' => $name, 'value' => (string) $value);
            }
        }
        return $pairs;
    }

    private static function rows(string $sql, array $args): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every caller passes fixed SQL, whose marks are only placeholders.
        return Store::rows($wpdb->prepare($sql, $args));
    }

    /** @return string[] */
    private static function column(string $sql, array $args): array
    {
        return array_column(self::rows($sql, $args), 'one');
    }

    private static function write(string $sql, array $args): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- as above.
        if ($wpdb->query($wpdb->prepare($sql, $args)) === false) {
            throw DatabaseError::after('changing a person\'s rows');
        }
    }

    public static function policy(): void
    {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }
        $days = number_format_i18n((int) Settings::get('keep_days'));
        $text = '<p class="privacy-policy-tutorial">' . esc_html__('Prosper202 Order Attribution remembers which ad or tagged link brought a visitor, so that you can see which ads bring orders. Change this text to fit your store. It is a starting point, not legal advice.', 'prosper202-order-attribution') . '</p>';
        $text .= '<p><strong class="privacy-policy-tutorial">' . esc_html__('Suggested text:', 'prosper202-order-attribution') . ' </strong>';
        $text .= esc_html__('When you come to our store by an ad or by a link we have tagged, we note which one it was, when, the page you opened, the website you came from and whether you used a phone or a computer. We keep this with a random number in a cookie in your browser. If you then buy something, we note which ad the order came from. We use this to learn which of our ads work.', 'prosper202-order-attribution') . '</p><p>';
        $text .= esc_html__('When you order, we put such a number in your browser too, also if no ad brought you, so that we recognise it when one of our ads brings you back.', 'prosper202-order-attribution') . ' ';
        /* translators: %s: number of days */
        $text .= esc_html(sprintf(__('If you have an account with us or order more than once, we recognise your browsers as yours by a scrambled form of your account number and email address. We delete ad clicks that brought no order after %s days.', 'prosper202-order-attribution'), $days)) . ' ';
        $others = Plugin::sendsTo();
        $text .= esc_html($others
            /* translators: %s: the names of outside services, such as "Meta and Google" */
            ? sprintf(__('We send information about purchases, and about the ad click that led to one, to %s.', 'prosper202-order-attribution'), wp_sprintf('%l', $others))
            : __('This information stays on our own website: it is not sent to the ad platforms or to anyone else.', 'prosper202-order-attribution')) . '</p><p>';
        $text .= esc_html__('So that programs cannot fill our records, we count how many new visitors come by an ad, or buy something, from one network address within the hour. For this we keep the address in a scrambled form that changes every hour, and delete it after that hour.', 'prosper202-order-attribution') . '</p>';
        wp_add_privacy_policy_content('Prosper202 Order Attribution', wp_kses_post($text));
    }
}
