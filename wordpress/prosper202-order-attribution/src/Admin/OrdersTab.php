<?php

namespace Prosper202\OrderAttribution\Admin;

use Prosper202\OrderAttribution\Labels;
use Prosper202\OrderAttribution\Report\Amount;
use Prosper202\OrderAttribution\Report\Orders;
use Prosper202\OrderAttribution\Report\Words;

defined('ABSPATH') || exit;

/** Every order, its ad, how the two were matched, and its money. */
final class OrdersTab
{
    const PER_PAGE = 25;
    /** With more orders than this, some hosts end the making of the file. */
    const MANY = 100000;

    public static function render(): void
    {
        $read = self::read();
        $filters = self::filters();
        $query = self::query($read, $filters);
        $page = max(1, absint(Menu::asked('paged')));
        $found = Orders::page($query + array('page' => $page, 'per_page' => self::PER_PAGE));
        $searching = $filters['search'] !== '';

        RangeForm::show('orders', $read, self::kept($filters), false);
        self::filterForm($read, $filters);

        echo '<section class="p202-sheet"><div class="p202-sheet__head"><h2>';
        echo esc_html(Say::orders($found['total'] - $found['renewals'], $found['renewals']));
        echo '</h2>';
        if ($found['total'] > 0) {
            echo '<a class="button" href="' . esc_url(Actions::url('prosper202_oa_orders_csv', array_merge(RangeForm::args($read), self::kept($filters)))) . '">' . esc_html__('Download as CSV', 'prosper202-order-attribution') . '</a>';
        }
        echo '</div>';
        if ($found['total'] > self::MANY) {
            /* translators: %s: number of orders */
            echo '<p class="p202-quiet">' . esc_html(sprintf(__('A file of %s orders can take a few minutes, and is sent only once it is complete. Some hosts stop it before that: if nothing comes, choose fewer days and download it in parts.', 'prosper202-order-attribution'), number_format_i18n($found['total']))) . '</p>';
        }
        $chosen = self::chosen($filters);
        if ($chosen !== '') {
            echo '<p class="p202-chosen">' . esc_html($chosen) . ' <a href="' . esc_url(Menu::url('orders', self::usual($read))) . '">' . esc_html__('Show all orders', 'prosper202-order-attribution') . '</a></p>';
        }
        if ($read['credit'] !== 'ad') {
            /* translators: %s: such as "the first visit, ad or not" */
            echo '<p class="p202-chosen">' . esc_html(sprintf(__('Each order here is shown with %s, as chosen in the Ads report.', 'prosper202-order-attribution'), RangeForm::credits()[$read['credit']]));
            echo ' <a href="' . esc_url(Menu::url('orders', array_merge(self::usual($read), self::kept($filters)))) . '">' . esc_html__('Show the last ad clicked, as everywhere else', 'prosper202-order-attribution') . '</a></p>';
        }
        if ($searching) {
            echo '<p class="p202-quiet">' . esc_html__('A search looks through every day and every status.', 'prosper202-order-attribution') . '</p>';
        }
        if (!$found['rows']) {
            echo '<p>' . ($searching
                ? esc_html__('No order matches. Search by order number, customer name or the whole email address.', 'prosper202-order-attribution')
                : esc_html__('No orders in these days with these choices. Choose more days, or show all orders.', 'prosper202-order-attribution')) . '</p></section>';
            return;
        }
        self::table($found['rows']);
        echo '<p class="p202-quiet">' . esc_html__('Worth is the order total, with tax and shipping, less refunds. Matched by says how the click and the order were found to be the same buyer\'s.', 'prosper202-order-attribution') . '</p>';
        self::pages($found['total'], $page, $read, $filters);
        echo '</section>';
    }

    /** As the Ads report's, but with every currency until one is chosen: each order here has its own. */
    public static function read(): array
    {
        return (Menu::asked('currency') === '' ? array('currency' => '') : array()) + RangeForm::read();
    }

    /** @return array<string, string> the same days and currency, with each order's ad by the usual rule */
    private static function usual(array $read): array
    {
        return array_diff_key(RangeForm::args($read), array('credit' => 1));
    }

    /** @return array<string, string> what the address narrows the list to, each '' when it does not */
    public static function filters(): array
    {
        $filters = array('search' => Menu::asked('search'), 'show' => Menu::asked('show'), 'evidence' => Menu::asked('evidence'), 'uncounted' => Menu::asked('uncounted') === '1' ? '1' : '');
        foreach (array('group', 'platform', 'source', 'campaign', 'adgroup', 'ad', 'woo') as $name) {
            $filters[$name] = Menu::askedExactly($name);
        }
        $filters['kind'] = in_array(Menu::asked('kind'), array('order', 'renewal'), true) ? Menu::asked('kind') : '';
        if (!isset((Words::matches() + Words::reasons())[$filters['evidence']])) {
            $filters['evidence'] = '';
        }
        foreach (array('campaign', 'adgroup', 'ad') as $level) {
            if (strncmp($filters[$level], 'id:', 3) !== 0 && strncmp($filters[$level], 'name:', 5) !== 0) {
                $filters[$level] = '';
            }
        }
        if ($filters['show'] !== '') {
            // The list's own choice replaces what a link from the report had narrowed it to.
            foreach (array('group', 'platform', 'source', 'campaign', 'adgroup', 'ad', 'woo') as $name) {
                $filters[$name] = '';
            }
            if (in_array($filters['show'], array('ad', 'link', 'none'), true)) {
                $filters['group'] = $filters['show'];
            } elseif (in_array($filters['show'], Labels::PLATFORMS, true)) {
                $filters['group'] = 'ad';
                $filters['platform'] = $filters['show'];
            }
            $filters['show'] = '';
        }
        return $filters;
    }

    /** @return array<string, mixed> for Report\Orders */
    public static function query(array $read, array $filters): array
    {
        $query = array('from' => $read['range']->from, 'to' => $read['range']->to, 'credit' => $read['credit'], 'currency' => count($read['currencies']) > 1 ? $read['currency'] : '');
        // '' is a real source and a real name ("not known"), so only what the address gave narrows the list.
        foreach ($filters as $name => $value) {
            if ($value !== '' || ($name === 'source' && $filters['group'] === 'link' && isset($_GET['source']))) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only.
                $query[$name] = $value;
            }
        }
        return $query;
    }

    private static function kept(array $filters): array
    {
        return array_filter($filters, 'strlen');
    }

    private static function filterForm(array $read, array $filters): void
    {
        RangeForm::open('orders', RangeForm::args($read), 'p202-choices');
        $chosen = $filters['platform'] !== '' ? $filters['platform'] : $filters['group'];
        echo '<label for="p202-show">' . esc_html__('Show', 'prosper202-order-attribution') . '</label> <select name="show" id="p202-show">';
        $choices = array('all' => __('all orders', 'prosper202-order-attribution'), 'ad' => __('orders from any ad', 'prosper202-order-attribution'), 'none' => __('orders with no ad known', 'prosper202-order-attribution'));
        foreach ($choices + array_combine(Labels::PLATFORMS, array_map(array(Words::class, 'platform'), Labels::PLATFORMS)) as $value => $label) {
            printf('<option value="%1$s"%2$s>%3$s</option>', esc_attr($value), selected($value, $chosen === '' ? 'all' : $chosen, false), esc_html($label));
        }
        $ways = Words::matches() + array(
            'no_consent' => __('No: consent refused', 'prosper202-order-attribution'),
            'no_answer' => __('No: banner not answered', 'prosper202-order-attribution'),
            'staff' => __('No: bought by staff', 'prosper202-order-attribution'),
        );
        echo '</select> <label for="p202-evidence">' . esc_html__('matched by', 'prosper202-order-attribution') . '</label> <select name="evidence" id="p202-evidence"><option value="">' . esc_html__('any way', 'prosper202-order-attribution') . '</option>';
        foreach ($ways as $value => $label) {
            printf('<option value="%1$s"%2$s>%3$s</option>', esc_attr($value), selected($value, $filters['evidence'], false), esc_html($label));
        }
        echo '</select> <label class="p202-search"><span class="screen-reader-text">' . esc_html__('Search orders', 'prosper202-order-attribution') . '</span> <input type="search" name="search" value="' . esc_attr($filters['search']) . '" placeholder="' . esc_attr__('Order number, email or name', 'prosper202-order-attribution') . '"></label> ';
        echo '<label><input type="checkbox" name="uncounted" value="1"' . checked($filters['uncounted'], '1', false) . '> ' . esc_html__('unpaid and cancelled too', 'prosper202-order-attribution') . '</label> ';
        echo '<button class="button">' . esc_html__('Show', 'prosper202-order-attribution') . '</button></form>';
    }

    /** What a link from the report narrowed the list to, in words. */
    private static function chosen(array $filters): string
    {
        $words = array();
        if ($filters['platform'] !== '') {
            $words[] = Words::platform($filters['platform']);
        } elseif ($filters['group'] === 'link') {
            $words[] = __('Tagged links that are not ads', 'prosper202-order-attribution') . ($filters['source'] !== '' ? ': ' . $filters['source'] : '');
        } elseif ($filters['group'] === 'none' && $filters['woo'] === '') {
            $words[] = __('No ad known', 'prosper202-order-attribution');
        }
        foreach (array('campaign', 'adgroup', 'ad') as $level) {
            if ($filters[$level] === '' || ($filters[$level] === 'name:' && $level === 'adgroup')) {
                continue;
            }
            list($how, $value) = explode(':', $filters[$level], 2);
            $name = $how === 'id' ? Labels::name($filters['platform'], $level, $value) : $value;
            $words[] = Words::rowName(array('name' => $name, 'id' => $how === 'id' ? $value : '', 'platform' => $filters['platform']), $level);
        }
        if ($filters['woo'] !== '') {
            $words[] = substr($filters['woo'], -2) === ':*' ? (Words::sourceKinds()[substr($filters['woo'], 0, -2)] ?? $filters['woo']) : Words::source($filters['woo']);
        }
        if ($filters['kind'] !== '') {
            $words[] = $filters['kind'] === 'renewal' ? __('renewals only', 'prosper202-order-attribution') : __('without renewals', 'prosper202-order-attribution');
        }
        return implode(', ', $words);
    }

    private static function table(array $rows): void
    {
        $orders = Say::load(array_column($rows, 'order_id'));
        $roots = Say::numbers(array_column(array_filter($rows, static function ($row) {
            return $row['kind'] === 'renewal';
        }), 'root_order_id'));
        $money = array('gross' => __('Order total', 'prosper202-order-attribution'), 'refunded' => __('Refunded', 'prosper202-order-attribution'), 'net' => __('Worth', 'prosper202-order-attribution'));
        echo '<div class="p202-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('Orders and their ads', 'prosper202-order-attribution') . '"><table role="table" class="p202-table p202-orders"><thead role="rowgroup"><tr role="row">';
        foreach (array(__('Order', 'prosper202-order-attribution'), __('Came from', 'prosper202-order-attribution'), __('Matched by', 'prosper202-order-attribution')) as $label) {
            echo '<th scope="col" role="columnheader">' . esc_html($label) . '</th>';
        }
        foreach ($money as $label) {
            echo '<th scope="col" role="columnheader" class="p202-num">' . esc_html($label) . '</th>';
        }
        echo '</tr></thead><tbody role="rowgroup">';
        foreach ($rows as $row) {
            $order = $orders[$row['order_id']] ?? null;
            echo '<tr role="row"><th scope="row" role="rowheader">';
            /* translators: %s: order number */
            $number = sprintf(__('#%s', 'prosper202-order-attribution'), $order ? $order->get_order_number() : $row['order_id']);
            if ($order) {
                $address = Say::address($order);
                echo ($address !== '' ? '<a href="' . esc_url($address) . '">' . esc_html($number) . '</a> ' : esc_html($number) . ' ') . esc_html(trim($order->get_formatted_billing_full_name()));
            } else {
                echo esc_html($number) . ' <span class="p202-quiet">' . esc_html__('(no longer in WooCommerce)', 'prosper202-order-attribution') . '</span>';
            }
            echo '<span class="p202-note">' . esc_html(Words::moment($row['created_gmt']));
            if ($row['kind'] === 'renewal') {
                /* translators: %s: order number */
                echo '<br>' . esc_html(sprintf(__('Renewal of order #%s', 'prosper202-order-attribution'), $roots[$row['root_order_id']]));
            }
            if (!$row['counted']) {
                /* translators: %s: order status */
                echo '<br>' . esc_html(sprintf(__('%s, so not counted', 'prosper202-order-attribution'), Say::status($row['status'])));
            }
            echo '</span></th><td role="cell" data-label="' . esc_attr__('Came from', 'prosper202-order-attribution') . '">';
            self::cameFrom($row);
            echo '</td><td role="cell" data-label="' . esc_attr__('Matched by', 'prosper202-order-attribution') . '">';
            self::matchedBy($row);
            echo '</td>';
            foreach ($money as $column => $label) {
                echo '<td role="cell" class="p202-num" data-column="' . esc_attr($column) . '" data-label="' . esc_attr($label) . '">' . ($row[$column] ? '' : '<span class="p202-nil">') . wp_kses_post(Amount::html($row[$column], $row['decimals'], $row['currency'])) . ($row[$column] ? '' : '</span>') . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }

    /** The ad, its campaign and its own name; or where WooCommerce says the order came from. */
    public static function cameFrom(array $row): void
    {
        if ($row['group'] === 'ad') {
            echo '<strong>' . esc_html(Words::platform($row['platform'])) . '</strong>';
            $names = self::names($row);
            if ($names !== '') {
                echo '<span class="p202-note">' . esc_html($names) . '</span>';
            }
            return;
        }
        if ($row['group'] === 'link') {
            /* translators: %s: where a link was put, such as newsletter */
            echo esc_html(sprintf(__('A tagged link: %s', 'prosper202-order-attribution'), $row['source'])) . ((string) $row['campaign'] !== '' ? '<span class="p202-note">' . esc_html($row['campaign']) . '</span>' : '');
            return;
        }
        echo esc_html__('No ad known', 'prosper202-order-attribution') . '<span class="p202-note">' . esc_html(Words::source($row['woo_source'])) . '</span>';
    }

    /** "Spring sale, Blue mug video": the campaign and the ad, named or by number. */
    public static function names(array $row): string
    {
        $names = array();
        foreach (array('campaign', 'ad') as $level) {
            $name = $row[$level . '_name'];
            if ($name !== '' || (string) $row[$level . '_id'] !== '') {
                $names[] = Words::rowName(array('name' => $name, 'id' => (string) $row[$level . '_id'], 'platform' => $row['platform']), $level);
            }
        }
        return implode(', ', $names);
    }

    private static function matchedBy(array $row): void
    {
        $words = Say::matched($row);
        if ($words === '') {
            echo '<span class="p202-nil"><span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__('not matched', 'prosper202-order-attribution') . '</span></span>';
            return;
        }
        // These sentences speak of an ad; another rule may show a link that is none.
        echo '<span' . ($row['group'] === 'link' ? '' : ' title="' . esc_attr(Say::evidence($row)) . '"') . '>' . esc_html($words) . '</span>';
        if ($row['kind'] !== 'renewal' && $row['touched_gmt'] !== null && $row['evidence'] !== 'erased') {
            $clicked = (int) strtotime($row['touched_gmt'] . ' UTC');
            $ordered = (int) strtotime(($row['root_placed_gmt'] ?: $row['created_gmt']) . ' UTC');
            /* translators: %s: length of time */
            echo '<span class="p202-note">' . esc_html(sprintf(__('clicked %s before', 'prosper202-order-attribution'), Words::between($clicked, $ordered))) . '</span>';
        }
    }

    private static function pages(int $total, int $page, array $read, array $filters): void
    {
        $pages = (int) ceil($total / self::PER_PAGE);
        if ($pages < 2) {
            return;
        }
        $links = paginate_links(array(
            'base' => add_query_arg('paged', '%#%', Menu::url('orders', array_merge(RangeForm::args($read), self::kept($filters)))),
            'format' => '',
            'total' => $pages,
            'current' => min($page, $pages),
            'prev_text' => __('Newer', 'prosper202-order-attribution'),
            'next_text' => __('Older', 'prosper202-order-attribution'),
        ));
        echo '<nav class="p202-pages" aria-label="' . esc_attr__('Pages of orders', 'prosper202-order-attribution') . '">' . wp_kses_post((string) $links) . '</nav>';
    }
}
