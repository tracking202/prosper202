<?php

namespace Prosper202\OrderAttribution\Admin;

use Prosper202\OrderAttribution\Background;
use Prosper202\OrderAttribution\Labels;
use Prosper202\OrderAttribution\Money\Minor;
use Prosper202\OrderAttribution\Plugin;
use Prosper202\OrderAttribution\Report\Csv;
use Prosper202\OrderAttribution\Report\Orders;
use Prosper202\OrderAttribution\Report\Query;
use Prosper202\OrderAttribution\Report\Words;
use Prosper202\OrderAttribution\Settings;

defined('ABSPATH') || exit;

/** Everything the plugin's screens can be asked to do. Each asks for the owner's rights and a nonce first. */
final class Actions
{
    const FILE_MAX = 5242880;

    public static function register(): void
    {
        add_action('load-' . Menu::HOOK, array(self::class, 'onPage'));
        foreach (array('name' => 'saveName', 'names' => 'saveNames', 'names_csv' => 'sendNames', 'report_csv' => 'sendReport', 'orders_csv' => 'sendOrders', 'run' => 'run') as $action => $method) {
            add_action('admin_post_prosper202_oa_' . $action, array(self::class, $method));
        }
    }

    /** The address of something a link does, such as a download. */
    public static function url(string $action, array $args = array()): string
    {
        return add_query_arg(array_map('rawurlencode_deep', array_merge($args, array('action' => $action, '_wpnonce' => wp_create_nonce($action)))), admin_url('admin-post.php'));
    }

    private static function allow(string $action): void
    {
        if (!current_user_can(Menu::CAPABILITY)) {
            wp_die(esc_html__('You need to be allowed to manage WooCommerce to do this.', 'prosper202-order-attribution'), '', array('response' => 403));
        }
        check_admin_referer($action);
    }

    /** Before the page is drawn: save the settings, or answer the script that opens a row. */
    public static function onPage(): void
    {
        if (!current_user_can(Menu::CAPABILITY)) {
            return;
        }
        $method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_key($_SERVER['REQUEST_METHOD']) : '';
        if ($method === 'post' && Menu::current() === 'settings') {
            self::allow('prosper202_oa_settings');
            self::saveSettings();
        }
        if ($method === 'get' && Menu::current() === 'ads' && Menu::askedExactly('below') !== '') {
            self::rowsBelow();
        }
    }

    private static function saveSettings(): void
    {
        $typed = array();
        foreach (array('window_days', 'keep_days', 'consent') as $name) {
            $typed[$name] = self::posted($name);
        }
        foreach (array('respect_gpc', 'delete_on_uninstall') as $name) {
            $typed[$name] = self::posted($name) === '' ? '0' : self::posted($name);
        }
        $errors = Settings::save($typed);
        if ($errors) {
            SettingsTab::$errors = $errors;
            SettingsTab::$typed = $typed;
            return;
        }
        self::back(Menu::url('settings'), 'success', __('Settings saved.', 'prosper202-order-attribution'));
    }

    private static function rowsBelow(): void
    {
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        try {
            AdsTab::renderBelow(Menu::askedExactly('below'));
        } catch (\Throwable $e) {
            Plugin::log('opening a row of the report: ' . $e->getMessage());
            status_header($e instanceof \InvalidArgumentException ? 400 : 503);
        }
        exit;
    }

    public static function saveName(): void
    {
        self::allow('prosper202_oa_name');
        // Kept as typed but for line ends: sanitize_text_field() would eat the "%20" of "Sale %20 off".
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked by allow(); stored through prepare() and escaped wherever it is shown.
        $name = isset($_POST['name']) && is_string($_POST['name']) ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', wp_check_invalid_utf8(wp_unslash($_POST['name'])))) : '';
        $refused = Labels::save(self::posted('platform'), self::posted('level'), self::posted('id'), $name);
        $back = wp_get_referer() ?: Menu::url('ads');
        if ($refused !== '') {
            self::back($back, 'error', $refused);
        }
        /* translators: %s: the name of a campaign or an ad */
        self::back($back, 'success', $name === '' ? __('Name removed.', 'prosper202-order-attribution') : sprintf(__('Saved as "%s".', 'prosper202-order-attribution'), $name));
    }

    public static function saveNames(): void
    {
        self::allow('prosper202_oa_names');
        $back = Menu::url('setup') . '#name-file';
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- the nonce was checked above; only PHP's own temporary name, its size and its error are read.
        $file = isset($_FILES['file']) && is_array($_FILES['file']) ? $_FILES['file'] : array();
        $path = isset($file['tmp_name']) && is_string($file['tmp_name']) ? $file['tmp_name'] : '';
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($path)) {
            self::back($back, 'error', __('No file arrived. Choose the filled-in CSV file, no larger than 5 MB, and try again.', 'prosper202-order-attribution'));
        }
        if ((int) $file['size'] > self::FILE_MAX) {
            self::back($back, 'error', __('The file is larger than 5 MB. Split it in two.', 'prosper202-order-attribution'));
        }
        $done = Labels::import($path);
        if ($done['errors']) {
            self::back($back, 'error', __('Nothing was saved. Correct these lines and bring the file again:', 'prosper202-order-attribution'), $done['errors']);
        }
        $words = __('No name was saved.', 'prosper202-order-attribution');
        if ($done['saved'] > 0) {
            /* translators: %s: number of names */
            $words = sprintf(_n('%s name saved.', '%s names saved.', $done['saved'], 'prosper202-order-attribution'), number_format_i18n($done['saved']));
        }
        if ($done['blank'] > 0) {
            /* translators: %s: number of lines */
            $words .= ' ' . sprintf(_n('%s line had no name and was left as it is.', '%s lines had no name and were left as they are.', $done['blank'], 'prosper202-order-attribution'), number_format_i18n($done['blank']));
        }
        self::back($back, $done['saved'] > 0 ? 'success' : 'error', $words);
    }

    public static function sendNames(): void
    {
        self::allow('prosper202_oa_names_csv');
        Csv::send('prosper202-names.csv', Labels::lines());
        exit;
    }

    public static function sendReport(): void
    {
        self::allow('prosper202_oa_report_csv');
        $read = RangeForm::read();
        Csv::send(self::fileName('ads', $read), self::reportLines(AdsTab::query($read)));
        exit;
    }

    /**
     * Every ad, then the links that are not ads, then the sources of the rest: together, every order of these days once.
     *
     * @return \Generator<int, array<int, string|int|null>>
     */
    public static function reportLines(array $query): \Generator
    {
        $columns = AdsTab::columns($query);
        $rows = Query::rows(array('by' => 'ad') + $query);
        $noted = array();
        foreach ($rows as $row) {
            $noted += array_filter((array) ($row['notes'] ?? array()), 'strlen');
        }
        $titles = array(
            Say::cameFrom($query['credit']), __('Campaign', 'prosper202-order-attribution'), __('Campaign id', 'prosper202-order-attribution'),
            __('Ad group or ad set', 'prosper202-order-attribution'), __('Ad group or ad set id', 'prosper202-order-attribution'),
            __('Ad', 'prosper202-order-attribution'), __('Ad id', 'prosper202-order-attribution'), __('Currency', 'prosper202-order-attribution'),
        );
        foreach ($columns as $name => $column) {
            $titles[] = $column['label'];
            if (isset($noted[$name])) {
                /* translators: %s: name of a column */
                $titles[] = sprintf(__('%s note', 'prosper202-order-attribution'), $column['label']);
            }
        }
        yield $titles;
        $withoutAd = array_map(static function ($row) {
            return array('from' => __('No ad known', 'prosper202-order-attribution') . ': ' . Words::source($row['source'])) + $row;
        }, Query::withoutAd($query));
        foreach (array_merge($rows, $withoutAd) as $row) {
            if ($row['group'] === 'none' && !isset($row['from'])) {
                continue;
            }
            $line = array($row['from'] ?? ($row['group'] === 'link' ? __('Tagged link, not an ad', 'prosper202-order-attribution') : Words::platform($row['platform'])));
            foreach (Labels::KINDS as $level) {
                array_push($line, $row[$level . '_name'] ?? '', $row[$level . '_id'] ?? '');
            }
            $line[] = $row['currency'];
            foreach ($columns as $name => $column) {
                $value = $row[$name] ?? null;
                $line[] = $value !== null && $column['type'] === 'money' ? Minor::text((int) $value, AdsTab::digits($row, (int) $value)) : $value;
                if (isset($noted[$name])) {
                    $line[] = $row['notes'][$name] ?? '';
                }
            }
            yield $line;
        }
    }

    public static function sendOrders(): void
    {
        self::allow('prosper202_oa_orders_csv');
        $read = OrdersTab::read();
        Csv::send(self::fileName('orders', $read), self::orderLines(Orders::each(OrdersTab::query($read, OrdersTab::filters())), $read['credit']));
        exit;
    }

    /**
     * @param iterable<int, array<string, mixed>> $rows
     * @return \Generator<int, array<int, string|int|null>>
     */
    public static function orderLines(iterable $rows, string $credit = 'ad'): \Generator
    {
        yield array(
            __('Order', 'prosper202-order-attribution'), __('Order date', 'prosper202-order-attribution'), __('Status', 'prosper202-order-attribution'),
            __('Kind', 'prosper202-order-attribution'), __('First order', 'prosper202-order-attribution'), Say::cameFrom($credit),
            __('Campaign', 'prosper202-order-attribution'), __('Campaign id', 'prosper202-order-attribution'),
            __('Ad group or ad set', 'prosper202-order-attribution'), __('Ad group or ad set id', 'prosper202-order-attribution'),
            __('Ad', 'prosper202-order-attribution'), __('Ad id', 'prosper202-order-attribution'), __('Clicked', 'prosper202-order-attribution'),
            __('Matched by', 'prosper202-order-attribution'), __('Landing page', 'prosper202-order-attribution'), __('Currency', 'prosper202-order-attribution'),
            __('Order total', 'prosper202-order-attribution'), __('Refunded', 'prosper202-order-attribution'), __('Worth', 'prosper202-order-attribution'),
        );
        foreach (self::numbered($rows) as $row) {
            $from = $row['group'] === 'ad' ? Words::platform($row['platform']) : ($row['group'] === 'link' ? __('Tagged link, not an ad', 'prosper202-order-attribution') . ': ' . $row['source'] : __('No ad known', 'prosper202-order-attribution') . ': ' . Words::source($row['woo_source']));
            $line = array(
                $row['number'], self::storeTime($row['created_gmt']), wc_get_order_status_name($row['status']),
                $row['kind'] === 'renewal' ? __('Renewal', 'prosper202-order-attribution') : __('Order', 'prosper202-order-attribution'),
                $row['kind'] === 'renewal' ? $row['root_number'] : '', $from,
            );
            foreach (Labels::KINDS as $level) {
                array_push($line, $row[$level . '_name'], $row[$level . '_id']);
            }
            array_push($line, $row['evidence'] === 'erased' ? '' : self::storeTime((string) $row['touched_gmt']), Say::matched($row), $row['landing_path'], $row['currency']);
            foreach (array('gross', 'refunded', 'net') as $money) {
                $line[] = Minor::text($row[$money], $row['decimals']);
            }
            yield $line;
        }
    }

    /** Adds the numbers the store shows for the order and for its first one, read a few hundred at a time. */
    private static function numbered(iterable $rows): \Generator
    {
        $some = array();
        $give = static function () use (&$some) {
            $numbers = Say::numbers(array_merge(array_column($some, 'order_id'), array_column($some, 'root_order_id')));
            foreach ($some as $row) {
                yield array('number' => $numbers[$row['order_id']], 'root_number' => $numbers[$row['root_order_id']]) + $row;
            }
            $some = array();
        };
        foreach ($rows as $row) {
            $some[] = $row;
            if (count($some) === 200) {
                yield from $give();
            }
        }
        yield from $give();
    }

    public static function run(): void
    {
        self::allow('prosper202_oa_run');
        try {
            $done = Background::run(20, false, false, true);
        } catch (\Throwable $e) {
            Plugin::log('the check could not begin: ' . $e->getMessage());
            $done = array('failed' => $e->getMessage());
        }
        list($type, $words) = self::checked($done);
        self::back(Menu::url('setup'), $type, $words);
    }

    /** @return string[] 'success' or 'error', and what Background::run() came to, in words */
    private static function checked(array $done): array
    {
        if (!empty($done['busy'])) {
            return array('success', __('It is being done right now. Look again in a minute.', 'prosper202-order-attribution'));
        }
        if ($done['failed'] !== '') {
            return array('error', __('A part of the check failed, so some orders may be out of date. Choose "Check now" again in a minute. If it stays so, send your host the lines under WooCommerce > Status > Logs > prosper202.', 'prosper202-order-attribution'));
        }
        if (!$done['finished'] || $done['left'] > 0) {
            return array('success', __('Checked a part of your orders. The rest follows by itself, or choose "Check now" again.', 'prosper202-order-attribution'));
        }
        if ($done['skipped'] > 0) {
            /* translators: %s: number of orders */
            return array('error', sprintf(_n('Checked. %s order could not be read; every other one is up to date. The reason is under WooCommerce > Status > Logs > prosper202.', 'Checked. %s orders could not be read; every other one is up to date. The reasons are under WooCommerce > Status > Logs > prosper202.', $done['skipped'], 'prosper202-order-attribution'), number_format_i18n($done['skipped'])));
        }
        return array('success', __('Checked. Every order is up to date.', 'prosper202-order-attribution'));
    }

    /** "2026-12-30 14:05:00" on the store's clock, which spreadsheets read as a date. */
    private static function storeTime(string $gmt): string
    {
        return $gmt === '' ? '' : wp_date('Y-m-d H:i:s', (int) strtotime($gmt . ' UTC'));
    }

    private static function fileName(string $what, array $read): string
    {
        return 'prosper202-' . $what . '-' . $read['range']->from . '-to-' . $read['range']->to . '.csv';
    }

    private static function posted(string $name): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- every caller went through allow().
        return isset($_POST[$name]) && is_string($_POST[$name]) ? sanitize_text_field(wp_unslash($_POST[$name])) : '';
    }

    /**
     * Goes back to a screen and says there what happened: inside the part the address ends with, or at the top.
     *
     * @param string[] $list
     * @return never
     */
    private static function back(string $url, string $type, string $words, array $list = array()): void
    {
        set_transient('prosper202_oa_flash_' . get_current_user_id(), array('type' => $type, 'words' => $words, 'list' => $list, 'part' => (string) wp_parse_url($url, PHP_URL_FRAGMENT)), 5 * MINUTE_IN_SECONDS);
        wp_safe_redirect($url);
        exit;
    }

    /** @param string $part the id of the part that is being drawn, or '' for the top of the page */
    public static function flash(string $part = ''): void
    {
        $name = 'prosper202_oa_flash_' . get_current_user_id();
        $flash = get_transient($name);
        if (!is_array($flash) || ($flash['part'] ?? '') !== $part) {
            return;
        }
        delete_transient($name);
        echo '<div class="notice notice-' . ($flash['type'] === 'success' ? 'success' : 'error') . ' inline" role="' . ($flash['type'] === 'success' ? 'status' : 'alert') . '"><p>' . esc_html($flash['words']) . '</p>';
        if ($flash['list']) {
            echo '<ul class="ul-disc">';
            foreach ($flash['list'] as $line) {
                echo '<li>' . esc_html($line) . '</li>';
            }
            echo '</ul>';
        }
        echo '</div>';
    }
}
