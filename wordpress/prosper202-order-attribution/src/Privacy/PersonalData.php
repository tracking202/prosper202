<?php

namespace Prosper202\OrderAttribution\Privacy;

use Prosper202\OrderAttribution\Admin\Say;
use Prosper202\OrderAttribution\DatabaseError;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\OrderRows;
use Prosper202\OrderAttribution\Orders\Recorder;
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
    }

    /**
     * @param string $email
     * @param int $page
     * @return array{data: array<int, array<string, mixed>>, done: bool}
     */
    public static function export($email, $page = 1): array
    {
        global $wpdb;
        $hashes = self::hashes((string) $email);
        $from = (max(1, (int) $page) - 1) * self::PER_PAGE;
        $data = array();
        $orders = self::ordersOf($hashes, $from);
        foreach ($orders as $row) {
            $data[] = array(
                'group_id' => 'prosper202-orders',
                'group_label' => __('How your orders were matched to ads', 'prosper202-order-attribution'),
                'item_id' => 'prosper202-order-' . $row['order_id'],
                'data' => self::pairs(array(
                    __('Order', 'prosper202-order-attribution') => $row['order_id'],
                    __('Placed', 'prosper202-order-attribution') => Words::moment($row['placed']),
                    __('Ad platform', 'prosper202-order-attribution') => (string) $row['platform'] === '' ? '' : Words::platform($row['platform']),
                    __('Campaign', 'prosper202-order-attribution') => (string) $row['campaign'] !== '' ? $row['campaign'] : (string) $row['campaign_id'],
                    __('How it was matched', 'prosper202-order-attribution') => Say::evidence($row),
                    __('Source noted by WooCommerce', 'prosper202-order-attribution') => $row['woo_source'],
                )),
            );
        }
        // The browsers known to be theirs or that placed their orders, and the entry pages WooCommerce kept with their
        // orders. Not what came while somebody else was signed in on a computer they share.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL of Touches.
        $touches = $hashes ? Store::rows($wpdb->prepare(
            "SELECT t.* FROM %i t WHERE t.account_hash = %s OR t.account_hash = '' AND (t.visitor IN (SELECT i.visitor FROM %i i WHERE i.kind IN ('account', 'email') AND i.hash IN (%s, %s)) OR t.visitor IN (SELECT v.visitor FROM %i v WHERE (v.account_hash = %s OR v.email_hash = %s) AND v.visitor <> '')) OR t.touch_id IN (SELECT o.ad_touch_id FROM %i o INNER JOIN %i c ON c.touch_id = o.ad_touch_id AND " . Touches::beforeSql('c', 'o') . ' WHERE o.account_hash = %s OR o.email_hash = %s) ORDER BY t.touch_id LIMIT %d OFFSET %d',
            Schema::table('touches'),
            $hashes['account'],
            Schema::table('identities'),
            $hashes['account'],
            $hashes['email'],
            Schema::table('orders'),
            $hashes['account'],
            $hashes['email'],
            Schema::table('orders'),
            Schema::table('touches'),
            $hashes['account'],
            $hashes['email'],
            self::PER_PAGE,
            $from
        )) : array();
        // phpcs:enable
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
            $clicks = self::column('SELECT touch_id AS one FROM %i WHERE account_hash IN ' . self::marks($person['accounts']), array_merge(array(Schema::table('touches')), $person['accounts']));
            self::eraseClicks($clicks);
            $answer['items_removed'] = (bool) $clicks;
            // Browsers first: what tells whose they are is on the orders.
            list($isTheirs, $values) = self::ordersSql($person);
            $browsers = array_unique(array_merge(
                self::column("SELECT DISTINCT visitor AS one FROM %i WHERE kind IN ('account', 'email') AND hash IN " . self::marks($theirs) . ' LIMIT 50', array_merge(array(Schema::table('identities')), $theirs)),
                self::column("SELECT DISTINCT visitor AS one FROM %i WHERE $isTheirs AND visitor <> '' LIMIT 50", array_merge(array(Schema::table('orders')), $values))
            ));
            foreach ($browsers as $browser) {
                if (self::hasAnotherOwner($browser, $theirs)) {
                    $answer['items_retained'] = true;
                    $answer['messages']['browser'] = __('Ad clicks of a browser that is also linked to another account or email address in this store were kept for whoever that is. They are no longer linked to the address you asked to erase.', 'prosper202-order-attribution');
                    self::write('DELETE FROM %i WHERE visitor = %s AND hash IN ' . self::marks($theirs), array_merge(array(Schema::table('identities'), $browser), $theirs));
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
                "SELECT order_id, created_gmt, placed_gmt, ad_touch_id, last_touch_id, first_touch_id FROM %i WHERE $isTheirs ORDER BY CASE WHEN email_hash = %s THEN 2 WHEN account_hash <> '' THEN 1 ELSE 0 END, order_id LIMIT %d",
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
        $account = $user ? Identities::hash(Identities::ACCOUNT, $user->ID) : (count($found) === 1 ? (string) array_key_first($found) : '');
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
            $owner = get_user_by('email', trim($buyers[$order]['email'] ?? ''));
            $person[!$owner || Identities::hash(Identities::ACCOUNT, $owner->ID) === $account ? 'emails' : 'others'][] = (string) $hash;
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
     * Whether a browser is known as somebody's who is not this person. An email that no order carries is nobody's:
     * it was mistyped and has been corrected.
     *
     * @param string[] $theirs hashes
     */
    private static function hasAnotherOwner(string $browser, array $theirs): bool
    {
        foreach (self::rows('SELECT kind, hash FROM %i WHERE visitor = %s', array(Schema::table('identities'), $browser)) as $link) {
            if (in_array($link['hash'], $theirs, true)) {
                continue;
            }
            if ($link['kind'] !== Identities::EMAIL || self::column('SELECT order_id AS one FROM %i WHERE email_hash = %s LIMIT 1', array(Schema::table('orders'), $link['hash']))) {
                return true;
            }
        }
        // Their own clicks are erased by now: one that carries an account is somebody else's.
        return (bool) self::column("SELECT touch_id AS one FROM %i WHERE visitor = %s AND account_hash <> '' LIMIT 1", array(Schema::table('touches'), $browser));
    }

    /**
     * For one order that WooCommerce has made anonymous by itself: its clicks are cut from the person, and its email
     * from their browsers, but nothing that another order needs which still names its buyer.
     *
     * @throws \RuntimeException when the database refused
     */
    public static function forgetOrder(array $order): void
    {
        $clicks = self::clicksOf(array($order));
        foreach ($clicks as $at => $click) {
            if (self::column("SELECT order_id AS one FROM %i WHERE order_id <> %d AND evidence <> 'erased' AND (ad_touch_id = %d OR last_touch_id = %d OR first_touch_id = %d) LIMIT 1", array(Schema::table('orders'), (int) $order['order_id'], $click, $click, $click))) {
                unset($clicks[$at]);
            }
        }
        self::makeAnonymous(array_values($clicks));
        if ($order['email_hash'] !== '' && !self::column('SELECT order_id AS one FROM %i WHERE email_hash = %s AND order_id <> %d LIMIT 1', array(Schema::table('orders'), $order['email_hash'], (int) $order['order_id']))) {
            self::write("DELETE FROM %i WHERE kind = 'email' AND hash = %s", array(Schema::table('identities'), $order['email_hash']));
        }
    }

    /** @return int[] the clicks these orders are counted for */
    private static function clicksOf(array $orders): array
    {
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
        $user = get_user_by('email', trim($email));
        return array('account' => $user ? Identities::hash(Identities::ACCOUNT, $user->ID) : $byEmail, 'email' => $byEmail);
    }

    private static function ordersOf(array $hashes, int $from): array
    {
        return $hashes ? self::rows(
            'SELECT o.*, ' . OrderRows::placedSql('o') . ' AS placed, t.platform, t.campaign, t.campaign_id, t.click_id FROM %i o LEFT JOIN %i t ON t.touch_id = o.ad_touch_id AND ' . Touches::beforeSql('t', 'o') . ' WHERE o.account_hash = %s OR o.email_hash = %s ORDER BY o.order_id LIMIT %d OFFSET %d',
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
