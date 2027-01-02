<?php

namespace Prosper202\OrderAttribution\Admin;

use Prosper202\OrderAttribution\Money\Minor;
use Prosper202\OrderAttribution\Report\Amount;
use Prosper202\OrderAttribution\Report\Query;
use Prosper202\OrderAttribution\Report\Words;
use Prosper202\OrderAttribution\Settings;

defined('ABSPATH') || exit;

/** What each ad brought in. */
final class AdsTab
{
    /** Rows shown below one row of the table; the CSV has them all. */
    const ROWS_MAX = 100;

    public static function render(): void
    {
        $read = RangeForm::read();
        $query = self::query($read);
        $rows = Query::rows($query);
        $sums = Query::sum($rows, $query);
        $known = $sums['ad']['clicks'] + $sums['ad']['orders'] + $sums['ad']['renewal_orders'] > 0;
        $isNew = !$known && Health::lastClick() === null;

        if ($isNew) {
            self::dayOne();
            if (!$rows) {
                return;
            }
        }
        RangeForm::show('ads', $read);
        if ($isNew) {
            self::table($rows, $sums, $query, $read);
            return;
        }
        echo '<section class="p202-sheet p202-story">';
        self::headline($sums, $read);
        if ($sums['ad']['net'] > 0) {
            self::best($query, RangeForm::args($read));
        }
        if ($sums['all']['orders'] + $sums['all']['renewal_orders'] > 0) {
            self::equation($sums['ad']);
            if (!isset(self::columns($query)['cost'])) {
                echo '<p class="p202-quiet">' . esc_html__('Which ads lose money? Compare an ad\'s Worth with what the platform charged you for the same days. Worth still holds tax, shipping and the price of your goods.', 'prosper202-order-attribution') . '</p>';
            }
            Chart::show(Query::bars($query, $read['range']), $read['range']->barSize(), $query['currency'], $query['credit']);
        }
        echo '</section>';
        do_action('prosper202_oa_report_notices', $query);
        self::table($rows, $sums, $query, $read);
    }

    /** @return array<string, string> */
    public static function query(array $read): array
    {
        return array('from' => $read['range']->from, 'to' => $read['range']->to, 'credit' => $read['credit'], 'by' => 'platform', 'currency' => $read['currency']);
    }

    private static function headline(array $sums, array $read): void
    {
        $ad = $sums['ad'];
        $days = $read['range']->words();
        if ($ad['orders'] + $ad['renewal_orders'] > 0) {
            /* translators: 1: amount of money, 2: such as "49 orders and 7 renewals" */
            $line = sprintf(__('Ads brought in %1$s from %2$s.', 'prosper202-order-attribution'), self::money($ad, 'net'), Say::orders($ad['orders'], $ad['renewal_orders']));
        } elseif ($ad['clicks'] > 0) {
            /* translators: %s: number of clicks */
            $line = sprintf(_n('%s ad click, and no order from it yet.', '%s ad clicks, and no order from them yet.', $ad['clicks'], 'prosper202-order-attribution'), number_format_i18n($ad['clicks']));
        } else {
            $line = __('No ad clicks in these days.', 'prosper202-order-attribution');
        }
        echo '<h2 class="p202-headline">' . esc_html($line) . '</h2>';

        $known = '';
        if ($sums['all']['orders'] > 0) {
            $known = sprintf(
                $read['credit'] === 'ad'
                    /* translators: 1: number of orders with a known ad, 2: number of all orders, 3: percentage */
                    ? _n('The ad is known for %1$s of %2$s order (%3$s%%).', 'The ad is known for %1$s of %2$s orders (%3$s%%).', $sums['all']['orders'], 'prosper202-order-attribution')
                    /* translators: 1: number of orders counted for an ad, 2: number of all orders, 3: percentage */
                    : _n('Counted this way, %1$s of %2$s order is an ad\'s (%3$s%%).', 'Counted this way, %1$s of %2$s orders are an ad\'s (%3$s%%).', $sums['all']['orders'], 'prosper202-order-attribution'),
                number_format_i18n($ad['orders']),
                number_format_i18n($sums['all']['orders']),
                number_format_i18n(round(100 * $ad['orders'] / $sums['all']['orders']))
            );
            $known .= ' ' . __('The rest are in the table too, by where they came from.', 'prosper202-order-attribution');
            $known .= $sums['all']['renewal_orders'] > 0 ? ' ' . __('A renewal counts for the ad of its first order.', 'prosper202-order-attribution') : '';
        }
        echo '<p class="p202-lead">' . esc_html($days . '. ' . $known) . '</p>';
        $installed = (string) get_option('prosper202_oa_installed_gmt', '');
        if ($installed !== '' && $read['range']->from < wp_date('Y-m-d', (int) strtotime($installed . ' UTC'))) {
            /* translators: %s: date */
            echo '<p class="p202-quiet">' . esc_html(sprintf(__('Prosper202 began watching on %s. For orders before that day it can only go by what WooCommerce kept.', 'prosper202-order-attribution'), wp_date(get_option('date_format'), (int) strtotime($installed . ' UTC')))) . '</p>';
        }
    }

    /** The ad worth most, which the table shows only once three rows are opened. */
    private static function best(array $query, array $args): void
    {
        $row = Query::best($query);
        if ($row === null) {
            return;
        }
        $name = Words::rowName($row, 'ad');
        $campaign = Words::rowName(array('name' => $row['campaign_name'], 'id' => $row['campaign_id']) + $row, 'campaign');
        $orders = Menu::url('orders', array_merge($args, array(
            'group' => 'ad',
            'platform' => $row['platform'],
            'campaign' => Query::key($row['campaign_id'] !== '', $row['campaign_id'] !== '' ? $row['campaign_id'] : $row['campaign']),
            'adgroup' => Query::key($row['adgroup_id'] !== '', $row['adgroup_id'] !== '' ? $row['adgroup_id'] : $row['adgroup']),
            'ad' => $row['key'],
        )));
        echo '<p class="p202-best">' . wp_kses(sprintf(
            /* translators: 1: an ad's name, 2: its campaign's name, 3: ad platform, 4: amount of money, 5: such as "3 orders and 1 renewal" */
            __('Worth most: %1$s, in %2$s on %3$s: %4$s from %5$s.', 'prosper202-order-attribution'),
            '<strong><bdi>' . esc_html($name) . '</bdi></strong>',
            '<bdi>' . esc_html($campaign) . '</bdi>',
            esc_html(Words::platform($row['platform'])),
            esc_html(self::money($row, 'net')),
            '<a href="' . esc_url($orders) . '">' . esc_html(Say::orders($row['orders'], $row['renewal_orders'])) . '</a>'
        ), array('strong' => array(), 'bdi' => array(), 'a' => array('href' => array()))) . '</p>';
    }

    /** Sales + renewals - refunds = worth, in the order of the table's columns. */
    private static function equation(array $ad): void
    {
        $parts = array(
            array('', __('Sales', 'prosper202-order-attribution'), 'gross', __('from orders', 'prosper202-order-attribution')),
            array('+', __('Renewals', 'prosper202-order-attribution'), 'renewals', __('of subscriptions an ad began', 'prosper202-order-attribution')),
            array('−', __('Refunds', 'prosper202-order-attribution'), 'refunded', __('given back', 'prosper202-order-attribution')),
            array('=', __('Worth', 'prosper202-order-attribution'), 'net', __('before what the ads cost', 'prosper202-order-attribution')),
        );
        echo '<dl class="p202-sum">';
        foreach ($parts as $part) {
            printf(
                '<div class="p202-sum__part%1$s"><dt>%2$s</dt><dd>%3$s<span class="p202-sum__sign" aria-hidden="true">%4$s</span></dd><dd class="p202-quiet">%5$s</dd></div>',
                $part[2] === 'net' ? ' is-worth' : '',
                esc_html($part[1]),
                wp_kses_post(Amount::html($ad[$part[2]], self::digits($ad, $ad[$part[2]]), $ad['currency'])),
                esc_html($part[0]),
                esc_html($part[3])
            );
        }
        echo '</dl>';
    }

    private static function dayOne(): void
    {
        $tracking = Settings::get('consent') === 'always_ask';
        echo '<section class="p202-sheet p202-story"><h2 class="p202-headline">' . esc_html__('Ready. The first ad click will show here.', 'prosper202-order-attribution') . '</h2>';
        echo '<p class="p202-lead">' . esc_html__('You do not need to do anything. This is what happens next:', 'prosper202-order-attribution') . '</p><ol class="p202-steps">';
        echo '<li>' . esc_html__('Someone clicks one of your ads. Google, Meta, Microsoft, TikTok and others mark that click in the address, and Prosper202 notes it.', 'prosper202-order-attribution') . ($tracking ? ' ' . esc_html__('You chose to wait for a yes, so it is noted once they agree.', 'prosper202-order-attribution') : '') . '</li>';
        echo '<li>' . esc_html__('They buy, today or weeks later. The order is matched to that ad, and shows here within a minute.', 'prosper202-order-attribution') . '</li>';
        echo '<li>' . esc_html__('Refunds and renewals change what the ad is worth, by themselves.', 'prosper202-order-attribution') . '</li></ol>';
        echo '<p><a class="button button-primary" href="' . esc_url(Menu::url('setup')) . '">' . esc_html__('See campaign names too: 5 minutes', 'prosper202-order-attribution') . '</a> ';
        echo '<a class="button" href="' . esc_url(Menu::url('setup') . '#check-link') . '">' . esc_html__('Check one of your ad links', 'prosper202-order-attribution') . '</a></p></section>';
    }

    /** @return array<string, array{label: string, type: string, help: string}> */
    public static function columns(array $query): array
    {
        $visits = $query['credit'] !== 'ad';
        return (array) apply_filters('prosper202_oa_report_columns', array(
            'clicks' => array(
                'label' => $visits ? __('Visits', 'prosper202-order-attribution') : __('Clicks', 'prosper202-order-attribution'),
                'type' => 'number',
                'help' => $visits ? __('Visits from ads and tagged links in these days.', 'prosper202-order-attribution') : __('Ad clicks that reached your store in these days. Ad platforms count more: some people leave before the page opens, or refuse to be remembered. Where a tag manager could still add a consent banner, short visits are missing too: see "Is it working?" under Set up.', 'prosper202-order-attribution'),
            ),
            'orders' => array('label' => __('Orders', 'prosper202-order-attribution'), 'type' => 'number', 'help' => __('Orders placed in these days. Renewals are not counted here.', 'prosper202-order-attribution')),
            'gross' => array('label' => __('Sales', 'prosper202-order-attribution'), 'type' => 'money', 'help' => __('What those orders came to, with tax and shipping.', 'prosper202-order-attribution')),
            'renewals' => array('label' => __('Renewals', 'prosper202-order-attribution'), 'type' => 'money', 'sign' => '+', 'help' => __('Subscription payments in these days, for the ad that brought the first order.', 'prosper202-order-attribution')),
            'refunded' => array('label' => __('Refunds', 'prosper202-order-attribution'), 'type' => 'money', 'sign' => '−', 'help' => __('Given back on these orders and renewals, whenever that was.', 'prosper202-order-attribution')),
            'net' => array('label' => __('Worth', 'prosper202-order-attribution'), 'type' => 'money', 'sign' => '=', 'help' => __('Sales and renewals, less refunds.', 'prosper202-order-attribution')),
        ), $query);
    }

    private static function table(array $rows, array $sums, array $query, array $read): void
    {
        $columns = self::columns($query);
        $args = RangeForm::args($read);
        $open = self::opened();
        echo '<section class="p202-sheet"><div class="p202-sheet__head"><h2>' . esc_html__('By ad', 'prosper202-order-attribution') . '</h2>';
        echo '<a class="button" href="' . esc_url(Actions::url('prosper202_oa_report_csv', $args)) . '">' . esc_html__('Download as CSV', 'prosper202-order-attribution') . '</a></div>';
        echo '<div class="p202-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('Ads and what they brought in', 'prosper202-order-attribution') . '"><table role="table" class="p202-table p202-ads" data-p202-tree><thead role="rowgroup"><tr role="row"><th scope="col" role="columnheader">' . esc_html__('Ad', 'prosper202-order-attribution') . '</th>';
        foreach ($columns as $column) {
            printf(
                '<th scope="col" role="columnheader" class="p202-num" title="%1$s">%2$s%3$s</th>',
                esc_attr($column['help'] ?? ''),
                empty($column['sign']) ? '' : '<span class="p202-sign" aria-hidden="true">' . esc_html($column['sign']) . '</span> ',
                esc_html($column['label'])
            );
        }
        echo '</tr></thead><tbody role="rowgroup">';
        $known = array_filter($rows, static function ($row) {
            return $row['group'] === 'ad';
        });
        foreach ($known as $row) {
            self::row($row, $row['platform'] === '' ? 'other' : $row['platform'], 0, $columns, $query, $args, $open);
        }
        if (!$known) {
            echo '<tr role="row"><td role="cell" colspan="' . esc_attr((string) (count($columns) + 1)) . '">' . esc_html__('No ad was clicked and none brought an order in these days.', 'prosper202-order-attribution') . '</td></tr>';
        }
        echo '</tbody>';
        if ($sums['link']['clicks'] + $sums['link']['orders'] + $sums['link']['renewal_orders'] > 0) {
            echo '<tbody role="rowgroup">';
            self::row(array('group' => 'link', 'opens' => true, 'id' => '', 'platform' => '', 'title' => __('Tagged links that are not ads', 'prosper202-order-attribution'), 'note' => __('Newsletters, posts, partners', 'prosper202-order-attribution')) + $sums['link'], '~link', 0, $columns, $query, $args, $open);
            echo '</tbody>';
        }
        if ($sums['none']['orders'] + $sums['none']['renewal_orders'] > 0) {
            echo '<tbody role="rowgroup" class="p202-none">';
            self::row(array('group' => 'none', 'opens' => false, 'id' => '', 'platform' => '', 'title' => __('No ad known', 'prosper202-order-attribution'), 'note' => __('Where WooCommerce says they came from:', 'prosper202-order-attribution')) + $sums['none'], '~none', 0, $columns, $query, $args, $open);
            self::sources($query, $columns, $args, $open);
            echo '</tbody>';
        }
        echo '<tfoot role="rowgroup">';
        self::row(array('group' => 'all', 'opens' => false, 'id' => '', 'platform' => '', 'title' => __('All orders', 'prosper202-order-attribution')) + $sums['all'], '~all', 0, $columns, $query, $args, $open);
        echo '</tfoot></table></div>';
        echo '<p class="p202-quiet">' . esc_html__('Sales include tax and shipping, so they differ from WooCommerce\'s net sales. Worth is sales and renewals, less refunds.', 'prosper202-order-attribution') . '</p>';
        echo '<details class="p202-columns"><summary>' . esc_html__('What these words mean', 'prosper202-order-attribution') . '</summary><dl class="p202-facts">';
        foreach ($columns as $column) {
            if (($column['help'] ?? '') !== '') {
                echo '<div><dt>' . esc_html($column['label']) . '</dt><dd>' . esc_html($column['help']) . '</dd></div>';
            }
        }
        echo '<div><dt>' . esc_html__('No ad known', 'prosper202-order-attribution') . '</dt><dd>' . esc_html__('Most of these did not come from an ad: people search, type your address or follow a link. Some came from an ad and refused the consent banner, or clicked on another device.', 'prosper202-order-attribution') . '</dd></div>';
        echo '</dl></details>';
        if ($sums['ad']['unsure'] > 0) {
            echo '<p class="p202-quiet">' . esc_html(sprintf(
                /* translators: %s: number of orders */
                _n('%s of the orders under Meta came by a link that Facebook and Instagram mark the same way in ads and in ordinary posts. Put the Meta text from Set up into your ads, and the two are told apart.', '%s of the orders under Meta came by a link that Facebook and Instagram mark the same way in ads and in ordinary posts. Put the Meta text from Set up into your ads, and the two are told apart.', $sums['ad']['unsure'], 'prosper202-order-attribution'),
                number_format_i18n($sums['ad']['unsure'])
            )) . ' <a href="' . esc_url(Menu::url('setup') . '#names') . '">' . esc_html__('Go to Set up', 'prosper202-order-attribution') . '</a></p>';
        }
        echo '</section>';
    }

    /** Orders with no ad, by kind of source; a kind opens to its sources. */
    private static function sources(array $query, array $columns, array $args, array $open): void
    {
        $kinds = array();
        $found = Query::withoutAd($query);
        foreach ($found as $row) {
            $kind = explode(':', $row['source'], 2)[0];
            $kinds[$kind][] = $row;
        }
        foreach (Words::sourceKinds() + array_fill_keys(array_keys($kinds), '') as $kind => $title) {
            if (!isset($kinds[$kind])) {
                continue;
            }
            $sum = Query::sum($kinds[$kind], $query, false)['none'];
            $detailed = count($kinds[$kind]) > 1 || strpos($kinds[$kind][0]['source'], ':') !== false;
            self::row(array('group' => 'none', 'opens' => $detailed, 'id' => '', 'platform' => '', 'woo' => $kind . ':*', 'title' => $title !== '' ? $title : $kind) + $sum, '~none/' . rawurlencode((string) $kind), 1, $columns, $query, $args, $open);
        }
    }

    /** The rows under one row, for the script that opens it without loading the page again. */
    public static function renderBelow(string $path): void
    {
        $read = RangeForm::read();
        $query = self::query($read);
        self::below($path, self::columns($query), $query, RangeForm::args($read), array());
    }

    /** @return string[] the paths of the rows that are open */
    private static function opened(): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read only; compared and, decoded, handed to prepare().
        $open = isset($_GET['open']) && is_array($_GET['open']) ? wp_unslash($_GET['open']) : array();
        return array_slice(array_filter($open, 'is_string'), 0, 200);
    }

    /** What a path narrows the report to: platform / campaign / ad group, or ~link / source. */
    public static function narrowed(string $path): array
    {
        $parts = array_map('rawurldecode', explode('/', $path));
        if ($parts[0] === '~link') {
            return array('group' => 'link') + (isset($parts[1]) ? array('source' => $parts[1]) : array());
        }
        if ($parts[0] === '~none') {
            return array('group' => 'none') + (isset($parts[1]) ? array('woo' => $parts[1]) : array());
        }
        return array_filter(array('group' => 'ad', 'platform' => $parts[0], 'campaign' => $parts[1] ?? null, 'adgroup' => $parts[2] ?? null), static function ($value) {
            return $value !== null;
        });
    }

    private static function below(string $path, array $columns, array $query, array $args, array $open): void
    {
        $narrow = self::narrowed($path);
        $depth = substr_count($path, '/') + 1;
        if ($narrow['group'] === 'none') {
            foreach (Query::withoutAd($query) as $row) {
                if (explode(':', $row['source'], 2)[0] === $narrow['woo']) {
                    self::row(array('title' => Words::source($row['source']), 'woo' => $row['source'], 'opens' => false, 'id' => '') + $row, $path . '/' . rawurlencode($row['source']), $depth, $columns, $query, $args, $open, $path);
                }
            }
            return;
        }
        if ($narrow['group'] === 'link') {
            $level = isset($narrow['source']) ? 'campaign' : 'source';
        } else {
            $level = isset($narrow['adgroup']) ? 'ad' : (isset($narrow['campaign']) ? 'adgroup' : 'campaign');
        }
        $rows = Query::rows(array('by' => $level) + $narrow + $query);
        if ($level === 'adgroup' && count($rows) === 1 && $rows[0]['key'] === 'name:') {
            // The link names no ad group, so go straight to its ads.
            $level = 'ad';
            $rows = Query::rows(array('by' => $level) + $narrow + $query);
        }
        foreach (array_slice($rows, 0, self::ROWS_MAX) as $row) {
            $row['opens'] = $row['opens'] && $level !== 'ad' && ($row['group'] === 'ad' || $level === 'source');
            $row['title'] = Words::rowName($row, $level);
            $row['level'] = $level;
            self::row($row, $path . '/' . rawurlencode($level === 'source' ? $row['source'] : $row['key']), $depth, $columns, $query, $args, $open, $path);
        }
        if (count($rows) > self::ROWS_MAX) {
            printf(
                '<tr role="row" data-parent="%1$s"><td role="cell" colspan="%2$d" class="p202-quiet p202-deep-%3$d">%4$s</td></tr>',
                esc_attr($path),
                count($columns) + 1,
                (int) $depth,
                /* translators: 1: number of rows shown, 2: number of rows left out */
                esc_html(sprintf(__('These are the %1$s with the largest amounts. The CSV has the other %2$s too.', 'prosper202-order-attribution'), number_format_i18n(self::ROWS_MAX), number_format_i18n(count($rows) - self::ROWS_MAX)))
            );
        }
    }

    private static function row(array $row, string $path, int $depth, array $columns, array $query, array $args, array $open, string $parent = ''): void
    {
        $isOpen = $row['opens'] && in_array($path, $open, true);
        $title = $row['title'] ?? Words::platform($row['platform']);
        printf('<tr role="row" class="p202-deep-%1$d" data-path="%2$s"%3$s><th scope="row" role="rowheader">', (int) $depth, esc_attr($path), $parent === '' ? '' : ' data-parent="' . esc_attr($parent) . '"');
        if ($row['opens']) {
            $paths = $isOpen ? array_values(array_filter($open, static function ($other) use ($path) {
                return $other !== $path && strpos($other, $path . '/') !== 0;
            })) : array_merge($open, array($path));
            printf(
                '<a class="p202-open" href="%1$s" aria-expanded="%2$s">%3$s</a>',
                esc_url(Menu::url('ads', array_merge($args, array('open' => $paths)))),
                $isOpen ? 'true' : 'false',
                esc_html($title)
            );
        } else {
            echo '<span class="p202-leaf">' . esc_html($title) . '</span>';
        }
        if ($row['id'] !== '') {
            self::nameForm($row, $title);
        }
        if (!empty($row['note'])) {
            echo '<span class="p202-note">' . esc_html($row['note']) . '</span>';
        }
        echo '</th>';
        foreach ($columns as $name => $column) {
            echo '<td role="cell" class="p202-num" data-column="' . esc_attr($name) . '" data-label="' . esc_attr($column['label']) . '">';
            self::cell($row, (string) $name, $column, $path, $args);
            echo '</td>';
        }
        echo '</tr>';
        if ($isOpen) {
            self::below($path, $columns, $query, $args, $open);
        }
    }

    private static function cell(array $row, string $name, array $column, string $path, array $args): void
    {
        if ($name === 'clicks' && ($row['group'] ?? '') === 'none') {
            return;
        }
        $value = $row[$name] ?? null;
        if ($value === null) {
            echo '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__('not known', 'prosper202-order-attribution') . '</span>';
        } elseif ($column['type'] === 'money') {
            $amount = Amount::html((int) $value, self::digits($row, (int) $value), (string) $row['currency']);
            echo $value ? wp_kses_post($amount) : '<span class="p202-nil">' . wp_kses_post($amount) . '</span>';
        } elseif ($column['type'] === 'ratio') {
            echo esc_html(number_format_i18n((float) $value, 2));
        } elseif ($column['type'] === 'number') {
            $number = number_format_i18n((float) $value);
            $link = $name === 'orders' && $value > 0 ? self::ordersUrl($row, $path, $args) : '';
            echo $link === '' ? ($value ? esc_html($number) : '<span class="p202-nil">' . esc_html($number) . '</span>') : '<a href="' . esc_url($link) . '">' . esc_html($number) . '</a>';
        } else {
            echo esc_html((string) $value);
        }
        if ($name === 'renewals' && !empty($row['renewal_orders'])) {
            echo '<span class="p202-note">' . esc_html(Say::renewals((int) $row['renewal_orders'])) . '</span>';
        }
        if (isset($row['notes'][$name]) && $row['notes'][$name] !== '') {
            echo '<span class="p202-note">' . esc_html($row['notes'][$name]) . '</span>';
        }
    }

    /** The list of exactly the orders a row counts. */
    private static function ordersUrl(array $row, string $path, array $args): string
    {
        $filters = array('kind' => 'order');
        if ($path !== '~all') {
            $filters += self::narrowed($path);
            if (isset($row['woo'])) {
                $filters['woo'] = $row['woo'];
            }
            if (($row['level'] ?? '') === 'ad') {
                // An ad may sit right under its campaign, where its key holds the ad group's place in the path.
                $filters['adgroup'] = Query::key($row['adgroup_id'] !== '', $row['adgroup_id'] !== '' ? $row['adgroup_id'] : $row['adgroup']);
                $filters['ad'] = $row['key'];
            } elseif (($row['level'] ?? '') === 'campaign' && $row['group'] === 'link') {
                $filters['campaign'] = $row['key'];
            }
        }
        return Menu::url('orders', array_merge($args, $filters));
    }

    private static function nameForm(array $row, string $title): void
    {
        $level = $row['level'] ?? 'campaign';
        $field = 'p202-name-' . substr(md5($row['platform'] . '|' . $level . '|' . $row['id']), 0, 12);
        echo '<details class="p202-name' . ($row['name'] === '' ? '' : ' is-named') . '"><summary>' . ($row['name'] === '' ? esc_html__('Name it', 'prosper202-order-attribution') : esc_html__('Rename', 'prosper202-order-attribution')) . '<span class="screen-reader-text"> ' . esc_html($title) . '</span></summary>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="prosper202_oa_name">';
        foreach (array('_wpnonce' => wp_create_nonce('prosper202_oa_name'), 'platform' => $row['platform'], 'level' => $level, 'id' => $row['id']) as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }
        /* translators: %s: such as "Campaign 20987654321" */
        echo '<label for="' . esc_attr($field) . '">' . esc_html(sprintf(__('Your name for "%s"', 'prosper202-order-attribution'), Words::rowName(array('name' => '') + $row, $level))) . '</label> ';
        echo '<input type="text" id="' . esc_attr($field) . '" name="name" maxlength="190" value="' . esc_attr($row['name']) . '"> <button class="button">' . esc_html__('Save name', 'prosper202-order-attribution') . '</button></form></details>';
    }

    /** A row without an order brings no scale with it, and its zeros would be written "$0" beside "$0.00". */
    public static function digits(array $row, int $minor): int
    {
        return $minor === 0 ? max((int) $row['decimals'], Minor::digits((string) $row['currency'], wc_get_price_decimals())) : (int) $row['decimals'];
    }

    private static function money(array $row, string $column): string
    {
        return Amount::text($row[$column], $row['decimals'], $row['currency']);
    }
}
