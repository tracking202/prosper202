<?php

namespace Prosper202\OrderAttribution;

use Prosper202\OrderAttribution\Money\OrderMoney;
use Prosper202\OrderAttribution\Orders\MoneySync;
use Prosper202\OrderAttribution\Orders\Recorder;
use Prosper202\OrderAttribution\Orders\Store;
use Prosper202\OrderAttribution\Privacy\PersonalData;

defined('ABSPATH') || exit;

/**
 * The work no shopper waits for, done in short slices that can stop anywhere and be run again by anyone:
 * reading orders placed before the install, mending rows that no hook kept right, matching orders again when a
 * customer's other browser becomes known, and deleting old ad clicks.
 *
 * Started by Action Scheduler every hour, and by an admin page when that has not happened. A slice walks the
 * store's orders from the newest id down and remembers how far it got. Each order it cannot handle is logged,
 * counted and passed.
 */
final class Background
{
    const HOOK = 'prosper202_oa_run';
    const MORE = 'prosper202_oa_run_more';
    const GROUP = 'prosper202';
    /** When it last ran and what is left: read by every page, and written only by a run that holds the lock. */
    const STATUS = 'prosper202_oa_background';
    /** When a page last looked whether the hourly action is there. Pages write this and nothing else: what a page knows of the rest may be out of date. */
    const LOOKED = 'prosper202_oa_background_looked';
    /** Where each job stopped. */
    const PLACE = 'prosper202_oa_background_place';
    const LOCK = 'prosper202_oa_background_lock';
    const PAGE = 500;
    /** Rows read at a time to find those whose order is gone. */
    const GONE = 5000;
    /** The most orders remembered by id as unreadable. */
    const FAILED = 1000;

    /** @var float when this slice must stop */
    private static $until = 0.0;
    /** @var array<string, mixed> */
    private static $place = array();
    /** @var array<string, int> */
    private static $done = array();
    /** @var string why a part of this slice was cut short */
    private static $failed = '';

    public static function register(): void
    {
        add_action(self::HOOK, array(self::class, 'onSchedule'), 10, 0);
        add_action(self::MORE, array(self::class, 'onSchedule'), 10, 0);
        add_action('init', array(self::class, 'ensureScheduled'), 20, 0);
        if (is_admin()) {
            add_action('shutdown', array(self::class, 'onAdminPage'), 1000, 0);
        }
    }

    /** @return array{at: int, left: int, skipped: int, failed: bool} when it last ran, orders not read yet (without those that failed when all were last read), orders it could not read, and whether a part of its work was cut short */
    public static function lastRun(): array
    {
        $status = Options::stored(self::STATUS);
        $status = is_array($status) ? $status : array();
        return array('at' => (int) ($status['at'] ?? 0), 'left' => (int) ($status['left'] ?? 0), 'skipped' => (int) ($status['skipped'] ?? 0), 'failed' => !empty($status['failed']));
    }

    /** With orders still to read, a minute is late; otherwise two missed hours are. */
    public static function overdue(): bool
    {
        return self::isLate(self::lastRun());
    }

    private static function isLate(array $last): bool
    {
        return (int) ($last['at'] ?? 0) < time() - (($last['left'] ?? 0) > 0 ? 60 : 2 * HOUR_IN_SECONDS);
    }

    public static function ensureScheduled(): void
    {
        // On every page, so from the cache. Out of date, that asks for a look too soon, and the look renews it.
        $status = get_option(self::STATUS);
        $status = is_array($status) ? $status : array();
        $was = get_option(self::LOOKED);
        $looked = (int) $was;
        // A mark this old was left by other plugins' work that ended the process, and Action Scheduler does not repeat an
        // action that did. It takes five minutes to call one dead.
        $dead = !empty($status['addons']) ? (int) $status['addons'] + 5 * MINUTE_IN_SECONDS : PHP_INT_MAX;
        // Once a day is enough while runs come.
        $isDue = $looked <= time() - (self::isLate($status) ? HOUR_IN_SECONDS : DAY_IN_SECONDS) || $looked <= $dead && $dead <= time();
        if (!$isDue || !function_exists('as_schedule_recurring_action')) {
            return;
        }
        Plugin::quietly(static function () use ($was) {
            $next = as_next_scheduled_action(self::HOOK, array(), self::GROUP);
            if ($next === true) {
                // Running, or ended without a word: whether there is a next one shows later.
                return;
            }
            if (self::looks($was) && !$next) {
                as_schedule_recurring_action(time() + 30, HOUR_IN_SECONDS, self::HOOK, array(), self::GROUP);
            }
        }, 'the hourly background run could not be scheduled; admin pages start it instead');
    }

    /** Of several pages that find a look due at once, one may look: each would plan the run for itself. */
    private static function looks($was): bool
    {
        return $was === false ? Options::add(self::LOOKED, (string) time(), true) : Options::swap(self::LOOKED, (string) $was, (string) time());
    }

    public static function unschedule(): void
    {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::HOOK);
            as_unschedule_all_actions(self::MORE);
        }
        Options::delete(self::LOOKED);
    }

    public static function onSchedule(): void
    {
        $done = self::run(20);
        $isBusy = !empty($done['busy']);
        // What failed now would in five seconds too: that waits for the hourly run. Only an action that waits counts:
        // as_next_scheduled_action() also finds the one that is running this.
        if (($isBusy ? self::lastRun()['left'] > 0 : !$done['finished'] && $done['failed'] === '') && function_exists('as_get_scheduled_actions')
            && !as_get_scheduled_actions(array('hook' => self::MORE, 'group' => self::GROUP, 'status' => 'pending', 'per_page' => 1), 'ids')) {
            as_schedule_single_action(time() + ($isBusy ? 60 : 5), self::MORE, array(), self::GROUP);
        }
    }

    /** After the page is sent, where the server can send it first; else a slice too short to notice much. */
    public static function onAdminPage(): void
    {
        if (wp_doing_ajax() || !current_user_can('edit_shop_orders') || !self::overdue()) {
            return;
        }
        Plugin::quietly(static function () {
            ignore_user_abort(true);
            $sent = (function_exists('fastcgi_finish_request') && fastcgi_finish_request())
                || (function_exists('litespeed_finish_request') && litespeed_finish_request());
            self::run($sent ? 15 : 2);
        }, 'a background run started by an admin page failed');
    }

    /**
     * One slice. A second one started meanwhile answers busy; should both run all the same, every step is a
     * comparison with the store or a delete by id, so the work is only done twice.
     *
     * @param bool $everything read each order whole, not only those whose stored amounts differ
     * @param bool $fromTop    begin again at the newest order instead of where the last slice stopped
     * @param bool $again      also try orders that were left alone because they ended a run
     * @return array<string, int|bool|string> placed, changed, removed, matched, pruned; skipped, the orders that cannot
     *         be read; left; failed, why a part was cut short, or ''; finished; or only busy and finished
     */
    public static function run(int $seconds = 20, bool $everything = false, bool $fromTop = false, bool $again = false): array
    {
        $key = self::lock($seconds + 60);
        if ($key === '') {
            return array('busy' => true, 'finished' => false);
        }
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0) {
            // What the request has used already counts against the server's limit.
            $seconds = min($seconds, max(1, (int) ($limit - (microtime(true) - (isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime(true))) - 3)));
        }
        self::$until = microtime(true) + $seconds;
        self::$done = array('placed' => 0, 'changed' => 0, 'removed' => 0, 'matched' => 0, 'pruned' => 0);
        self::$failed = '';
        $place = Options::fresh(self::PLACE);
        self::$place = is_array($place) ? $place : array();
        if ($fromTop) {
            self::$place = ($everything ? array('below_all' => 0, 'walked_all' => false, 'identity_all' => 0) : array('below' => 0)) + self::$place;
        }
        if ($fromTop || $again) {
            self::$place['walked'] = 0;
        }
        $isUpdated = (self::$place['version'] ?? '') !== PROSPER202_OA_VERSION;
        if (($again || $fromTop && $everything || $isUpdated) && empty(self::$place['inside'])) {
            // One more death, and an order is left alone again. None is tried that has just ended a run.
            self::$place['deaths'] = array_fill_keys(array_keys((array) (self::$place['deaths'] ?? array())), array(1, 0));
            self::$place['version'] = PROSPER202_OA_VERSION;
        }
        $left = self::lastRun()['left'];
        $finished = true;
        try {
            foreach (array('date' => 'orders of an earlier version', 'orphans' => 'what an earlier version left of erased people', 'later' => 'the columns and keys of a table', 'walk' => 'orders', 'match' => 'customers', 'prune' => 'old ad clicks') as $step => $what) {
                try {
                    $finished = self::$step($everything) && $finished;
                } catch (\Throwable $e) {
                    $finished = false;
                    self::$failed = $e->getMessage();
                    Plugin::log('background work on ' . $what . ' stopped early and will go on next time: ' . $e->getMessage());
                }
            }
            if ($finished) {
                self::keep(array('walked' => 0) + ($everything ? array('walked_all' => false, 'identity_all' => 0) : array()));
            }
            Plugin::quietly(static function () use (&$left) {
                // An order that failed when all were last read will fail again: it waits for the hourly run.
                $left = max(0, Store::unread(array_keys((array) (self::$place['failed'] ?? array()))) - (int) (self::$place['failed_more'] ?? 0));
            }, 'the orders still to be read could not be counted');
            // Before other plugins have their turn: one that ends the process must not make this run look undone.
            self::status(array('at' => time(), 'left' => $left, 'skipped' => self::skipped(), 'failed' => self::$failed !== ''));
            self::addOns();
        } finally {
            self::unlock($key);
        }
        return self::$done + array('skipped' => self::skipped(), 'left' => $left, 'failed' => self::$failed, 'finished' => $finished);
    }

    /** Orders that could not be read when all were last gone through, or so far this time. */
    private static function skipped(): int
    {
        $counts = array();
        foreach (array('failed', 'failing') as $name) {
            $counts[] = count((array) (self::$place[$name] ?? array())) + (int) (self::$place[$name . '_more'] ?? 0);
        }
        return max($counts);
    }

    /**
     * Writes down when the orders count as placed that version 0.1 has read: on WooCommerce's own date, as nothing better
     * is known of them. Until then OrderRows reads them so.
     */
    private static function date(): bool
    {
        global $wpdb;
        $table = Schema::table('orders');
        while (($from = self::$place['dated'] ?? 0) !== 'all') {
            if (self::late()) {
                return false;
            }
            $end = Store::rows($wpdb->prepare('SELECT order_id FROM %i WHERE order_id > %d ORDER BY order_id LIMIT 1 OFFSET 1999', $table, $from));
            $to = $end ? (int) $end[0]['order_id'] : PHP_INT_MAX;
            if ($wpdb->query($wpdb->prepare('UPDATE %i SET placed_gmt = created_gmt WHERE placed_gmt = %s AND order_id > %d AND order_id <= %d', $table, OrderRows::UNDATED, $from, $to)) === false) {
                throw DatabaseError::after('dating the orders of an earlier version');
            }
            self::keep(array('dated' => $end ? $to : 'all'));
        }
        return true;
    }

    private static function orphans(): bool
    {
        if (empty(self::$place['orphans'])) {
            PersonalData::finish();
            self::keep(array('orphans' => 'gone'));
        }
        return true;
    }

    /** Once a day at most, and an hour later each time: whatever held the table may come every night. */
    private static function later(): bool
    {
        if ((int) (self::$place['keys'] ?? 0) > time() - 25 * HOUR_IN_SECONDS) {
            return true;
        }
        $missing = Schema::missing();
        if ($missing) {
            // First, as the process may be ended while it waits for the database.
            self::keep(array('keys' => time()));
            $failed = Schema::add($missing);
            if ($failed !== '') {
                Plugin::log('a table could not be given what this version adds to it now (' . implode(', ', array_merge(...array_values($missing))) . '), which will be tried again tomorrow. Until then everything else goes on: ' . $failed, 'notice');
            }
        }
        return true;
    }

    /** Work other plugins add. One that failed, or took the whole process down, has its next turn in an hour. */
    private static function addOns(): void
    {
        $status = get_option(self::STATUS);
        $begun = (int) ($status['addons'] ?? 0);
        if ($begun > time() - HOUR_IN_SECONDS) {
            return;
        }
        if ($begun > 0) {
            Plugin::log('background work added by another plugin did not end well the last time, and is tried again');
        }
        // It stays when the process dies here.
        self::status(array('addons' => time()));
        $failed = true;
        Plugin::quietly(static function () use (&$failed) {
            do_action('prosper202_oa_background');
            $failed = false;
        }, 'background work added by another plugin failed');
        if (!$failed) {
            self::status(array('addons' => 0));
        }
    }

    /**
     * Compares the store's orders with their rows, newest first. The newest page is read every time; the rest goes
     * on from where the last slice stopped, and begins again at the top once it has reached the oldest order. Where the
     * other work takes many slices, that waits for an hour: a large store would be read again for each of them.
     */
    private static function walk(bool $everything): bool
    {
        self::recover();
        if ($everything && !empty(self::$place['walked_all'])) {
            // An earlier slice has read them all, and customers took the rest of its time.
            return true;
        }
        $cursor = $everything ? 'below_all' : 'below';
        $below = (int) (self::$place[$cursor] ?? 0);
        if (!$everything && $below === 0 && (int) (self::$place['walked'] ?? 0) > time() - HOUR_IN_SECONDS) {
            self::page(0, false);
            return true;
        }
        if ($below === 0) {
            self::$place['failing'] = array();
            self::$place['failing_more'] = 0;
        }
        if (!$everything || $below === 0) {
            $next = self::page(0, $everything);
            $below = $next > 0 && $below > 0 ? min($next, $below) : $next;
        }
        while ($below > 0 && !self::late()) {
            self::keep(array($cursor => $below));
            $below = self::page($below, $everything);
        }
        if ($below === 0) {
            self::$place['failed'] = self::$place['failing'] ?? array();
            self::$place['failed_more'] = self::$place['failing_more'] ?? 0;
        }
        self::keep(array($cursor => $below, 'inside' => false, 'trying' => 0) + ($everything ? array('walked_all' => $below === 0) : array('walked' => $below === 0 ? time() : 0)));
        return $below === 0;
    }

    /** @return int the id to go on below, 0 when this was the last page */
    private static function page(int $below, bool $everything): int
    {
        $stored = Store::page($below, self::PAGE);
        $ids = array_keys($stored);
        $last = count($ids) === self::PAGE ? (int) end($ids) : 0;
        $refunds = Store::refunds($ids);
        $rows = self::rowsOf($ids);
        $credits = array();
        foreach ($rows as $row) {
            array_push($credits, ...Recorder::creditsOf($row));
        }
        $touches = Touches::times($credits);
        $work = $keys = array();
        foreach ($stored as $id => $order) {
            if ($everything || !isset($rows[$id]) || !Recorder::isSound($rows[$id], $touches) || self::stale($rows[$id], $order, $refunds[$id] ?? array())) {
                $work[] = $id;
            } elseif (($rows[$id]['order_key'] ?? null) === '' && $order['key'] !== '') {
                $keys[$id] = Recorder::keyOf($order['key']);
            }
        }
        OrderRows::fillKeys($keys);
        unset($stored, $rows, $refunds, $credits, $touches);
        $top = $below ?: PHP_INT_MAX;
        do {
            $kept = self::rowsBetween($last, $top);
            $work = array_merge($work, array_diff($kept, $ids));
            if (!$work) {
                return $last;
            }
            rsort($work);
            // Should one of these orders bring the whole process down, the next slice finds this note and goes one by one.
            self::keep(array('inside' => true));
            foreach ($work as $count => $id) {
                if (self::late()) {
                    return $id + 1;
                }
                self::one($id);
                if ($count % 100 === 99) {
                    self::freeMemory();
                }
            }
            self::freeMemory();
            self::keep(array('inside' => false, 'trying' => 0));
            $work = array();
            $top = (int) end($kept);
        } while (count($kept) === self::GONE);
        return $last;
    }

    /** @return array<int, array<string, string>> */
    private static function rowsOf(array $ids): array
    {
        global $wpdb;
        if (!$ids) {
            return array();
        }
        $list = implode(', ', $ids);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $list is integers, the rest fixed SQL.
        return array_column(Store::rows($wpdb->prepare("SELECT o.order_id, o.kind, o.evidence, o.ad_touch_id, o.last_touch_id, o.first_touch_id, o.created_gmt, " . OrderRows::placedSql('o') . " AS placed_gmt, o.account_hash, o.email_hash, o.status, o.counted, o.currency, o.decimals, o.gross, o.tax, o.shipping, o.refunded, o.net" . (Schema::has('orders', 'order_key') ? ', o.order_key' : '') . " FROM %i o WHERE o.order_id IN ($list)", Schema::table('orders'))), null, 'order_id');
    }

    /** @return int[] the orders we have a row for in this stretch of ids, highest first and GONE at most */
    private static function rowsBetween(int $from, int $below): array
    {
        global $wpdb;
        // Compared with the store's page in PHP: MySQL takes 70 ms over the same question with 500 ids in a NOT IN.
        return array_map('intval', array_column(Store::rows($wpdb->prepare('SELECT order_id FROM %i WHERE order_id < %d AND order_id >= %d ORDER BY order_id DESC LIMIT %d', Schema::table('orders'), $below, $from, self::GONE)), 'order_id'));
    }

    private static function one(int $id): void
    {
        list($deaths, $at) = self::deaths($id);
        if ($deaths >= 2 && $at > time() - DAY_IN_SECONDS) {
            self::failed($id);
            return;
        }
        $isMarked = $deaths > 0 || !empty(self::$place['careful']);
        if ($isMarked) {
            self::keep(array('trying' => $id));
        }
        try {
            $result = MoneySync::sync($id);
            if ($result !== 'same') {
                self::$done[$result]++;
            }
            unset(self::$place['failing'][$id], self::$place['failed'][$id]);
        } catch (\Throwable $e) {
            self::failed($id);
            if (count(self::$place['failing']) <= 5) {
                Plugin::log('order ' . $id . ' was passed over: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            }
        }
        if ($deaths > 0) {
            unset(self::$place['deaths'][$id]);
        }
        if ($isMarked && empty(self::$place['careful'])) {
            self::keep(array('trying' => 0));
        }
    }

    /** @return int[] how often an order ended the run, and when it last did */
    private static function deaths(int $id): array
    {
        // Up to 0.3.0 it was the number alone.
        $died = (array) (self::$place['deaths'][$id] ?? array());
        return array((int) ($died[0] ?? 0), (int) ($died[1] ?? 0));
    }

    private static function failed(int $id): void
    {
        if (isset(self::$place['failing'][$id])) {
            return;
        }
        if (count(self::$place['failing'] ?? array()) < self::FAILED) {
            self::$place['failing'][$id] = 1;
        } else {
            self::$place['failing_more'] = (self::$place['failing_more'] ?? 0) + 1;
        }
    }

    private static function stale(array $row, array $order, array $refunds): bool
    {
        if ($order['anonymised'] && $row['evidence'] !== Recorder::ERASED) {
            return true;
        }
        try {
            $now = OrderMoney::ofStored($order, $refunds);
        } catch (\InvalidArgumentException $e) {
            return true;
        }
        // '' or a date of zeros when it has none.
        if ((int) $order['created'] > 0) {
            $now['created_gmt'] = $order['created'];
        }
        if (($row['order_key'] ?? '') !== '') {
            $now['order_key'] = Recorder::keyOf($order['key']);
        }
        if ($row['kind'] === 'order' && !in_array($row['evidence'], Recorder::FINAL_EVIDENCE, true)) {
            $now += Recorder::hashesOf((int) $order['customer'], $order['email']);
        }
        foreach ($now as $column => $value) {
            if ((string) $row[$column] !== (string) $value) {
                return true;
            }
        }
        return false;
    }

    /**
     * A slice that ended without saying so was killed: by the clock, by memory, or by one order. Its next run marks
     * each order before touching it, and an order that was being touched at two such deaths is left alone for a day.
     */
    private static function recover(): void
    {
        if (empty(self::$place['inside'])) {
            self::$place['careful'] = false;
            return;
        }
        $id = (int) (self::$place['trying'] ?? 0);
        $deaths = (array) (self::$place['deaths'] ?? array());
        if ($id > 0) {
            $count = self::deaths($id)[0] + 1;
            unset($deaths[$id]);
            $deaths[$id] = array($count, time());
            $deaths = array_slice($deaths, -50, null, true);
            if ($count >= 2) {
                Plugin::log('order ' . $id . ' ended the background run ' . $count . ' times. It is left alone for a day, or until "Check now" is chosen on the plugin\'s Setup tab');
            }
        }
        self::keep(array('careful' => true, 'trying' => 0, 'deaths' => $deaths));
    }

    /** Orders of customers whose other browsers were linked since the last run. */
    private static function match(bool $everything): bool
    {
        global $wpdb;
        $cursor = $everything ? 'identity_all' : 'identity';
        $after = (int) (self::$place[$cursor] ?? 0);
        $newest = (int) Store::rows($wpdb->prepare('SELECT MAX(identity_id) AS n FROM %i', Schema::table('identities')))[0]['n'];
        $begun = time();
        $since = $everything ? '' : (string) (self::$place['identity_since'] ?? '');
        if ($after > $newest) {
            // The newest links were deleted, with a person or a consent, or the table counts from a lower number again, as
            // after a restore. Of the others, those are new that were seen since the last time.
            $after = $everything ? $newest : 0;
            $since = $everything ? '' : gmdate('Y-m-d H:i:s', max(0, (int) (self::$place['matched'] ?? 0) - 5 * MINUTE_IN_SECONDS));
        }
        do {
            $links = Store::rows($wpdb->prepare('SELECT identity_id, kind, hash FROM %i WHERE identity_id > %d AND seen_gmt >= %s ORDER BY identity_id LIMIT 200', Schema::table('identities'), $after, $since ?: '1970-01-01 00:00:00'));
            foreach ($links as $link) {
                if (self::late()) {
                    self::keep(array($cursor => $after) + ($everything ? array() : array('identity_since' => $since)));
                    return false;
                }
                try {
                    self::$done['matched'] += Recorder::recreditCustomer($link['kind'], $link['hash'], 200);
                } catch (\Throwable $e) {
                    self::$failed = $e->getMessage();
                    Plugin::log('a customer\'s orders could not be matched again: ' . $e->getMessage());
                }
                $after = (int) $link['identity_id'];
            }
            self::freeMemory();
        } while (count($links) === 200);
        $after = max($after, $newest);
        self::keep(array($cursor => $after, 'identity' => $after, 'identity_since' => '', 'matched' => $begun));
        return true;
    }

    /** Once a day, deletes ad clicks older than keep_days that no order is credited with, then the links of browsers that have none left. */
    private static function prune(): bool
    {
        if ((int) (self::$place['pruned'] ?? 0) > time() - 20 * HOUR_IN_SECONDS) {
            return true;
        }
        $before = gmdate('Y-m-d H:i:s', time() - (int) Settings::get('keep_days') * DAY_IN_SECONDS);
        if (!self::pruneTouches($before) || !self::pruneLinks($before)) {
            return false;
        }
        self::keep(array('pruned' => time(), 'prune_at' => '', 'prune_id' => 0, 'prune_link' => 0));
        return true;
    }

    private static function pruneTouches(string $before): bool
    {
        global $wpdb;
        $touches = Schema::table('touches');
        do {
            if (self::late()) {
                return false;
            }
            // Clicks that stay are passed by time and id, so a page of them never hides the ones behind it.
            $at = (self::$place['prune_at'] ?? '') ?: '1970-01-01 00:00:00';
            $old = Store::rows($wpdb->prepare('SELECT touch_id, touched_gmt FROM %i WHERE touched_gmt < %s AND touched_gmt >= %s AND (touched_gmt > %s OR touch_id > %d) ORDER BY touched_gmt, touch_id LIMIT 1000', $touches, $before, $at, $at, (int) (self::$place['prune_id'] ?? 0)));
            if (!$old) {
                return true;
            }
            $ids = array_map('intval', array_column($old, 'touch_id'));
            $list = implode(', ', $ids);
            $credited = array();
            foreach (array('ad_touch_id', 'last_touch_id', 'first_touch_id') as $column) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a fixed column name and integers.
                $credited = array_merge($credited, array_column(Store::rows($wpdb->prepare("SELECT DISTINCT $column AS id FROM %i WHERE $column IN ($list)", Schema::table('orders'))), 'id'));
            }
            $free = array_values(array_diff($ids, array_map('intval', $credited)));
            if ($free) {
                self::delete($touches, 'touch_id', $free);
                self::$done['pruned'] += count($free);
                do_action('prosper202_oa_touches_deleted', $free);
            }
            $last = end($old);
            self::keep(array('prune_at' => $last['touched_gmt'], 'prune_id' => (int) $last['touch_id']));
        } while (count($old) === 1000);
        return true;
    }

    private static function pruneLinks(string $before): bool
    {
        global $wpdb;
        $identities = Schema::table('identities');
        do {
            if (self::late()) {
                return false;
            }
            $old = Store::rows($wpdb->prepare('SELECT i.identity_id, t.touch_id FROM %i i LEFT JOIN %i t ON t.visitor = i.visitor WHERE i.seen_gmt < %s AND i.identity_id > %d ORDER BY i.identity_id LIMIT 1000', $identities, Schema::table('touches'), $before, (int) (self::$place['prune_link'] ?? 0)));
            if (!$old) {
                return true;
            }
            self::delete($identities, 'identity_id', array_column(array_filter($old, static function ($link) {
                return $link['touch_id'] === null;
            }), 'identity_id'));
            self::keep(array('prune_link' => (int) end($old)['identity_id']));
        } while (count($old) === 1000);
        return true;
    }

    /** @param array<int, int|string> $ids */
    private static function delete(string $table, string $key, array $ids): void
    {
        global $wpdb;
        if (!$ids) {
            return;
        }
        $list = implode(', ', array_map('intval', $ids));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $list is integers.
        if ($wpdb->query($wpdb->prepare("DELETE FROM %i WHERE %i IN ($list)", $table, $key)) === false) {
            throw DatabaseError::after('deleting old rows');
        }
    }

    private static function late(): bool
    {
        return microtime(true) >= self::$until;
    }

    private static function freeMemory(): void
    {
        global $wpdb;
        $wpdb->queries = array();
        Cache::forget();
    }

    private static function keep(array $values): void
    {
        $place = array_merge(self::$place, $values);
        if ($place !== self::$place || get_option(self::PLACE) !== $place) {
            self::$place = $place;
            update_option(self::PLACE, $place, false);
        }
    }

    private static function status(array $values): void
    {
        // This request may have read its options while another run, now over, was at work.
        $status = Options::fresh(self::STATUS);
        update_option(self::STATUS, array_merge(is_array($status) ? $status : array(), $values), true);
    }

    /** @return string the key to unlock with, '' when another slice is at work */
    private static function lock(int $seconds): string
    {
        global $wpdb;
        $key = (time() + $seconds) . '.' . bin2hex(random_bytes(8));
        if (self::holds(self::held())) {
            return '';
        }
        $got = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $wpdb->options, self::LOCK, $key));
        if ($got === 1) {
            return $key;
        }
        $failure = DatabaseError::after('taking the background lock');
        // Of several that insert at once, the database may refuse all but one with a deadlock: then that one has it.
        $held = self::held();
        if (self::holds($held)) {
            return '';
        }
        if ($got !== false) {
            // Left by a slice that was killed. Of two that see it, one changes it.
            $got = $wpdb->query($wpdb->prepare('UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $key, self::LOCK, $held));
            $failure = DatabaseError::after('taking the background lock');
        }
        if ($got === false) {
            throw $failure;
        }
        return $got === 1 ? $key : '';
    }

    private static function held(): string
    {
        global $wpdb;
        $rows = Store::rows($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK));
        return $rows ? (string) $rows[0]['option_value'] : '';
    }

    private static function holds(string $held): bool
    {
        // The time alone: cast whole, "1798805355.48e59cf..." is a number with an exponent and reads as 0.
        return (int) explode('.', $held)[0] >= time();
    }

    private static function unlock(string $key): void
    {
        global $wpdb;
        if ($wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::LOCK, $key)) === false) {
            Plugin::log('the background lock could not be given back and will run out by itself: ' . $wpdb->last_error);
        }
    }
}
