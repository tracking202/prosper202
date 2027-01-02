<?php

namespace Prosper202\OrderAttribution;

use Prosper202\OrderAttribution\Money\Minor;
use Prosper202\OrderAttribution\Orders\Recorder;
use Prosper202\OrderAttribution\Orders\Store;
use Prosper202\OrderAttribution\Report\Query;
use Prosper202\OrderAttribution\Report\Range;

defined('ABSPATH') || exit;

/**
 * Which ad brought each order, and what the order is worth.
 *
 * Every command ends with 0 when it did all it says, 1 when it did not do it, and 2 when it is done but some
 * orders could not be read.
 */
final class Cli
{
    const PLATFORMS = array('google', 'microsoft', 'meta', 'tiktok', 'pinterest', 'x', 'linkedin', 'snapchat', 'reddit', 'other');
    const ANSWERS = array('order_id', 'platform', 'click_id_type', 'click_id', 'campaign_id', 'ad_group_id', 'ad_id', 'source', 'medium', 'campaign', 'content', 'term', 'clicked_at', 'currency', 'net');
    const CUT_SHORT = 'A part of the last background run failed, so some orders may be out of date. WooCommerce > Status > Logs, source prosper202, says why.';
    const MONEY = array('order_id', 'kind', 'original_order_id', 'currency', 'decimals', 'gross', 'refunded', 'net');

    public static function register(): void
    {
        \WP_CLI::add_command('prosper202', self::class);
    }

    /**
     * Writes a CSV file with the ad of every order, or with what every order is worth.
     *
     * Orders are first brought up to date with WooCommerce.
     *
     * ## OPTIONS
     *
     * <what>
     * : answers for each order's ad, money for each order's worth.
     * ---
     * options:
     *   - answers
     *   - money
     * ---
     *
     * --file=<path>
     * : Where to write the file. An existing file is replaced once the new one is complete.
     *
     * [--from=<date>]
     * : Only orders placed on this day or later, YYYY-MM-DD in the store's time zone.
     *
     * [--to=<date>]
     * : Only orders placed on this day or earlier, YYYY-MM-DD in the store's time zone.
     *
     * ## EXAMPLES
     *
     *     wp prosper202 export answers --file=answers.csv --from=2027-01-01 --to=2027-01-31
     *     wp prosper202 export money --file=money.csv
     */
    public function export($args, $options): void
    {
        $path = is_string($options['file'] ?? null) ? trim($options['file']) : '';
        if ($path === '') {
            \WP_CLI::error('--file needs a path, for example --file=answers.csv');
        }
        list($from, $to) = self::days($options);
        $directory = dirname($path);
        if (is_dir($path) || !is_dir($directory)) {
            \WP_CLI::error(is_dir($path) ? "$path is a directory: name a file in it." : "There is no directory $directory.");
        }
        self::upToDate(false);

        $unfinished = $path . '.' . bin2hex(random_bytes(4)) . '.part';
        // phpcs:disable WordPress.WP.AlternativeFunctions -- a command line tool writing where its user said.
        $file = @fopen($unfinished, 'wb');
        if (!$file) {
            \WP_CLI::error("No file can be written in $directory.");
        }
        try {
            $count = self::write($file, $args[0], $from, $to);
            if (!fclose($file) || !rename($unfinished, $path)) {
                throw new \RuntimeException('the finished file could not be put in place');
            }
        } catch (\Throwable $e) {
            @unlink($unfinished);
            \WP_CLI::error("$path was not written: " . $e->getMessage());
        }
        // phpcs:enable
        \WP_CLI::success("$count orders written to $path");
        self::endWhole();
    }

    /**
     * Brings every order up to date with WooCommerce now, instead of waiting for the hourly run.
     *
     * ## OPTIONS
     *
     * [--all]
     * : Read every order whole and decide every ad again, not only the orders whose status or amounts differ.
     *
     * ## EXAMPLES
     *
     *     wp prosper202 sync
     *     wp prosper202 sync --all
     */
    public function sync($args, $options): void
    {
        $done = self::upToDate(!empty($options['all']));
        \WP_CLI::success(sprintf('The orders have been checked. New here: %d. Changed: %d. No longer in the store: %d.', $done['placed'], $done['changed'], $done['removed']));
        self::endWhole();
    }

    /**
     * Shows how many orders have an ad, and whether the background work is keeping up.
     *
     * ## EXAMPLES
     *
     *     wp prosper202 status
     */
    public function status(): void
    {
        global $wpdb;
        try {
            $orders = Schema::table('orders');
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL of Report\Query.
            $counts = Store::rows($wpdb->prepare('SELECT ' . OrderRows::evidenceSql('o', 'r') . ' AS evidence, CASE WHEN t.touch_id IS NULL THEN 0 ELSE 1 END AS ad, o.kind, COUNT(*) AS n FROM %i o LEFT JOIN %i r ON r.order_id = o.root_order_id ' . Query::clickSql() . ' GROUP BY 1, 2, 3', $orders, $orders, Schema::table('touches'), Query::CREDITS['ad']));
            $clicks = Store::rows($wpdb->prepare('SELECT COUNT(*) AS n FROM %i', Schema::table('touches')))[0]['n'];
            $unread = Store::unread();
        } catch (\Throwable $e) {
            \WP_CLI::error($e->getMessage());
        }
        $total = $withAd = $renewals = 0;
        $how = array();
        foreach ($counts as $row) {
            $total += (int) $row['n'];
            $renewals += $row['kind'] === 'renewal' ? (int) $row['n'] : 0;
            if ($row['ad']) {
                $withAd += (int) $row['n'];
                $how[$row['evidence']] = ($how[$row['evidence']] ?? 0) + (int) $row['n'];
            }
        }
        $last = Background::lastRun();
        \WP_CLI::line("Orders read: $total (renewals among them: $renewals)");
        \WP_CLI::line("Orders with an ad: $withAd");
        foreach (array('browser' => 'by the browser that ordered', 'account' => 'by the customer\'s account', 'email' => 'by the billing email', 'woocommerce' => 'from WooCommerce\'s own record of the visit') as $evidence => $words) {
            \WP_CLI::line(sprintf('  %s: %d', $words, $how[$evidence] ?? 0));
        }
        \WP_CLI::line("Orders not read yet: $unread");
        \WP_CLI::line("Ad and campaign arrivals kept: $clicks");
        \WP_CLI::line('Order storage: ' . (Store::usesOrderTables() ? 'WooCommerce\'s order tables' : 'WordPress posts'));
        \WP_CLI::line('Last background run: ' . ($last['at'] ? self::time($last['at']) : 'never') . (Background::overdue() ? ' (late; the next admin page starts one)' : ''));
        if ($last['skipped'] > 0) {
            \WP_CLI::warning('Orders that could not be read in the last run: ' . $last['skipped'] . '. WooCommerce > Status > Logs, source prosper202, says why.');
        }
        if ($last['failed']) {
            \WP_CLI::warning(self::CUT_SHORT);
        }
    }

    /**
     * Explains in plain words which ad an order is credited to, and why.
     *
     * ## OPTIONS
     *
     * <order_id>
     * : The order's number in the address of its edit page.
     *
     * ## EXAMPLES
     *
     *     wp prosper202 why 1042
     */
    public function why($args): void
    {
        if (!preg_match('/^[1-9]\d{0,18}$/', $args[0])) {
            \WP_CLI::error('The order id must be a whole number, for example 1042.');
        }
        $id = (int) $args[0];
        try {
            $row = OrderRows::get($id);
            if ($row === null) {
                $record = Store::record($id);
                \WP_CLI::error($record !== null && $record['type'] === 'shop_order'
                    ? "Order $id has not been read yet. Run: wp prosper202 sync"
                    : "There is no order $id in this store.");
            }
            foreach (self::explain($row) as $line) {
                \WP_CLI::line($line);
            }
        } catch (\WP_CLI\ExitException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \WP_CLI::error($e->getMessage());
        }
    }

    /** @return string[] */
    private static function explain(array $row): array
    {
        $lines = array();
        $id = (int) $row['order_id'];
        $worth = $row['currency'] . ' ' . Minor::text((int) $row['net'], (int) $row['decimals']);
        $placed = (int) strtotime($row['placed_gmt'] . ' UTC');
        $lines[] = "Order $id of " . self::time((int) strtotime($row['created_gmt'] . ' UTC')) . ", status {$row['status']}.";
        if ($row['kind'] !== 'renewal' && abs($placed - (int) strtotime($row['created_gmt'] . ' UTC')) >= 60) {
            $lines[] = 'Its ad is chosen as of ' . self::time($placed) . ', when the shopper last placed it or its subscription began.';
        }
        $lines[] = $row['counted'] ? "Worth $worth after refunds." : 'Not counted as a sale in this status.';
        if ($row['kind'] === 'renewal') {
            $root = OrderRows::get((int) $row['root_order_id']);
            $lines[] = "It renews a subscription that began with order {$row['root_order_id']}, so it shares that order's ad.";
            if ($root === null) {
                $lines[] = 'That order has not been read yet. Run: wp prosper202 sync';
                return $lines;
            }
            return array_merge($lines, array(''), self::explain($root));
        }
        if ($row['evidence'] === Recorder::NO_CONSENT) {
            $lines[] = 'The buyer did not agree to be remembered, so nothing was looked up and nothing is kept.';
            return $lines;
        }
        if ($row['evidence'] === Recorder::ERASED) {
            $touch = Recorder::adOf($row);
            $isCut = $touch === null || Touches::isCut($touch);
            $lines[] = 'The customer\'s data was erased.' . ($isCut ? ' Nothing is kept here that leads to them.' : '');
            $lines[] = $touch === null ? 'The order counts for no ad.' : 'The order still counts for its ad, ' . ($isCut ? 'of which only the campaign and the day are left: ' : 'which is kept whole for another order that still names its buyer: ') . self::describe($touch);
            return $lines;
        }

        $holders = Recorder::holders($id, $row['visitor'], array('account_hash' => $row['account_hash'], 'email_hash' => $row['email_hash']), $row['evidence'] === 'woocommerce');
        $arrivals = Recorder::arrivals($holders, $placed, $id, $row);
        $touch = Recorder::adOf($row);
        if ($touch === null) {
            $why = array(
                Recorder::STAFF => ' It was bought by somebody signed in as the store\'s staff, whose clicks are not recorded.',
                Recorder::NO_ANSWER => ' No answer to the cookie banner was found when it was ordered, so what that browser had clicked could not be used.',
            );
            $lines[] = 'No ad was found for it.' . ($why[$row['evidence']] ?? '');
        } else {
            $how = array(
                'browser' => 'The browser that placed the order had come from this ad.',
                'account' => 'Another browser the customer signed in with had come from this ad.',
                'email' => 'A browser that had ordered with the same billing email had come from this ad.',
                'woocommerce' => 'WooCommerce\'s own record of the visit holds ' . ($touch['click_id'] !== '' ? 'the ad\'s click id' : 'the tags of the ad\'s link') . '. This plugin had seen no click itself.',
            );
            $lines[] = 'Its ad: ' . self::describe($touch);
            $lines[] = $how[$row['evidence']] ?? '';
            $lines[] = (int) $touch['is_ad'] === 2
                ? 'It was the last click on an ad before the order.'
                : 'This click may have been on an ad or on an ordinary post: the address does not say. No certain ad click was found.';
        }
        if ($row['woo_source'] !== '') {
            $lines[] = 'WooCommerce\'s own source for the order: ' . $row['woo_source'];
        }
        $lines[] = '';
        $lines[] = sprintf('Browsers known to be the customer\'s: %d. What they arrived by in the %d days before the order, latest first:', count($holders), Recorder::window());
        if (!$arrivals) {
            $lines[] = '  nothing from an ad or a tagged link';
        }
        foreach (array_slice($arrivals, 0, 20) as $arrival) {
            $lines[] = ($arrival['touch_id'] === $row['ad_touch_id'] ? '* ' : '  ') . self::describe($arrival) . ' [' . $holders[$arrival['visitor']] . ']';
        }
        if (count($arrivals) > 20) {
            $lines[] = sprintf('  and %d earlier ones', count($arrivals) - 20);
        }
        return $lines;
    }

    private static function describe(array $touch): string
    {
        $kinds = array('a campaign link that is not an ad', 'an ad or an ordinary post', 'an ad');
        $parts = array(self::time((int) strtotime($touch['touched_gmt'] . ' UTC')), $kinds[(int) $touch['is_ad']] ?? '', $touch['platform'] ?: $touch['source']);
        foreach (array('campaign' => 'campaign', 'campaign_id' => 'campaign id', 'adgroup_id' => 'ad group id', 'ad_id' => 'ad id', 'click_id' => $touch['click_id_type']) as $column => $name) {
            if ($touch[$column] !== '') {
                $parts[] = $name . ' ' . (strlen($touch[$column]) > 60 ? substr($touch[$column], 0, 57) . '...' : $touch[$column]);
            }
        }
        return implode(', ', array_filter($parts, 'strlen'));
    }

    /** @param resource $file */
    private static function write($file, string $what, string $from, string $to): int
    {
        global $wpdb;
        $orders = Schema::table('orders');
        self::line($file, $what === 'money' ? self::MONEY : self::ANSWERS);
        $count = $after = 0;
        do {
            // A renewal's ad is its first order's.
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL of Report\Query.
            $rows = Store::rows($wpdb->prepare(
                'SELECT o.order_id, o.kind, o.root_order_id, o.currency, o.decimals, o.gross, o.refunded, o.net, t.platform, t.click_id_type, t.click_id, t.campaign_id, t.adgroup_id, t.ad_id, t.source, t.medium, t.campaign, t.content, t.term, t.touched_gmt
                FROM %i o LEFT JOIN %i r ON r.order_id = o.root_order_id ' . Query::clickSql() . '
                WHERE o.order_id > %d AND o.created_gmt >= %s AND o.created_gmt < %s ORDER BY o.order_id LIMIT 1000',
                $orders,
                $orders,
                Schema::table('touches'),
                Query::CREDITS['ad'],
                $after,
                $from,
                $to
            ));
            // phpcs:enable
            foreach ($rows as $row) {
                self::line($file, $what === 'money' ? self::moneyLine($row) : self::answerLine($row));
                $after = (int) $row['order_id'];
                $count++;
            }
        } while (count($rows) === 1000);
        return $count;
    }

    private static function moneyLine(array $row): array
    {
        $decimals = (int) $row['decimals'];
        return array(
            $row['order_id'],
            $row['kind'],
            $row['kind'] === 'renewal' ? $row['root_order_id'] : '',
            $row['currency'],
            $decimals,
            Minor::text((int) $row['gross'], $decimals),
            Minor::text((int) $row['refunded'], $decimals),
            Minor::text((int) $row['net'], $decimals),
        );
    }

    private static function answerLine(array $row): array
    {
        $worth = $row['currency'] === '' ? array('', '') : array($row['currency'], Minor::text((int) $row['net'], (int) $row['decimals']));
        if ($row['touched_gmt'] === null) {
            return array_merge(array($row['order_id']), array_fill(0, 12, ''), $worth);
        }
        $clicked = $row['click_id'] !== '' && $row['click_id_type'] !== '';
        return array_merge(array(
            $row['order_id'],
            in_array($row['platform'], self::PLATFORMS, true) ? $row['platform'] : 'other',
            $clicked ? $row['click_id_type'] : '',
            $clicked ? $row['click_id'] : '',
            $row['campaign_id'],
            $row['adgroup_id'],
            $row['ad_id'],
            $row['source'],
            $row['medium'],
            $row['campaign'],
            $row['content'],
            $row['term'],
            gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($row['touched_gmt'] . ' UTC')),
        ), $worth);
    }

    /** @param resource $file */
    private static function line($file, array $fields): void
    {
        if (fputcsv($file, $fields, ',', '"', '') === false) {
            throw new \RuntimeException('the disk may be full');
        }
    }

    /**
     * One whole pass over the store's orders.
     *
     * @return array<string, int>
     */
    private static function upToDate(bool $everything): array
    {
        $sum = array('placed' => 0, 'changed' => 0, 'removed' => 0);
        $waited = $failures = 0;
        $fromTop = true;
        do {
            try {
                $done = Background::run(30, $everything, $fromTop);
            } catch (\Throwable $e) {
                \WP_CLI::error('The orders could not be brought up to date: ' . $e->getMessage());
            }
            if (!empty($done['busy'])) {
                if ($waited++ >= 90) {
                    \WP_CLI::error('Another background run has been at work for over a minute. Try again shortly.');
                }
                sleep(1);
                continue;
            }
            $fromTop = false;
            foreach ($sum as $name => $count) {
                $sum[$name] += $done[$name];
            }
            $failures = $done['failed'] === '' ? 0 : $failures + 1;
            if (!$done['finished'] && $failures >= 3) {
                \WP_CLI::error('The orders could not be brought up to date: ' . $done['failed']);
            }
            if (!$done['finished']) {
                \WP_CLI::log(sprintf('%d orders brought up to date so far, %d not read yet', array_sum($sum), $done['left']));
            }
        } while (empty($done['finished']));
        return $sum;
    }

    /** Ends with 2 when some orders could not be read or the last run was cut short, so that a script does not take a file for complete. */
    private static function endWhole(): void
    {
        try {
            $missing = Store::unread();
        } catch (\Throwable $e) {
            \WP_CLI::error($e->getMessage());
        }
        $last = Background::lastRun();
        $skipped = max($missing, $last['skipped']);
        if ($skipped > 0) {
            \WP_CLI::warning("Orders that could not be read: $skipped. WooCommerce > Status > Logs, source prosper202, says why.");
        }
        if ($last['failed']) {
            \WP_CLI::warning(self::CUT_SHORT);
        }
        if ($skipped > 0 || $last['failed']) {
            \WP_CLI::halt(2);
        }
    }

    /** @return array{0: string, 1: string} UTC times: from, and the first moment after to */
    private static function days(array $options): array
    {
        $days = array();
        foreach (array('from', 'to') as $name) {
            $days[$name] = null;
            if (array_key_exists($name, $options)) {
                $text = (string) $options[$name];
                if (!Range::isDay($text)) {
                    \WP_CLI::error("--$name must be a day such as 2027-01-31.");
                }
                $days[$name] = $text;
            }
        }
        if ($days['from'] && $days['to'] && $days['from'] > $days['to']) {
            \WP_CLI::error('--from is later than --to.');
        }
        return array(
            $days['from'] ? Range::bounds($days['from'], $days['from'], wp_timezone())[0] : '1000-01-01 00:00:00',
            $days['to'] ? Range::bounds($days['to'], $days['to'], wp_timezone())[1] : '9999-12-31 00:00:00',
        );
    }

    private static function time(int $at): string
    {
        return wp_date('Y-m-d H:i:s T', $at);
    }
}
