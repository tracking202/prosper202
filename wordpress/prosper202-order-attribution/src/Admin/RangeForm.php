<?php

namespace Prosper202\OrderAttribution\Admin;

use Prosper202\OrderAttribution\Report\Query;
use Prosper202\OrderAttribution\Report\Range;

defined('ABSPATH') || exit;

/** The row above a report that says which days, which currency and who gets the credit. */
final class RangeForm
{
    /**
     * What the address asks for, or the last 30 days in the store's currency.
     *
     * @return array{range: Range, currency: string, currencies: array<string, int>, credit: string, error: string}
     */
    public static function read(): array
    {
        $now = new \DateTimeImmutable('now', wp_timezone());
        $asked = Menu::asked('range');
        $range = null;
        $error = '';
        if ($asked === 'custom') {
            $range = Range::custom(Menu::asked('from'), Menu::asked('to'));
            $error = $range ? '' : __('Choose a first and a last day, the first one earlier, no more than ten years apart. Showing the last 30 days until then.', 'prosper202-order-attribution');
        } elseif (isset(Range::presets()[$asked])) {
            $range = Range::preset($asked, $now);
        }
        $range = $range ?: Range::preset(Range::DEFAULT_PRESET, $now);
        $credit = Menu::asked('credit');
        $currencies = Query::currencies(array('from' => $range->from, 'to' => $range->to));
        $currency = strtoupper(Menu::asked('currency'));
        if (!isset($currencies[$currency])) {
            $own = get_woocommerce_currency();
            $currency = isset($currencies[$own]) || !$currencies ? $own : (string) key($currencies);
        }
        return array('range' => $range, 'currency' => $currency, 'currencies' => $currencies, 'credit' => isset(Query::CREDITS[$credit]) ? $credit : 'ad', 'error' => $error);
    }

    /** @return array<string, string> the address's own words for it, to carry to another screen */
    public static function asked(): array
    {
        $args = array();
        foreach (array('range', 'from', 'to', 'credit', 'currency') as $name) {
            if (Menu::asked($name) !== '') {
                $args[$name] = Menu::asked($name);
            }
        }
        return $args;
    }

    /** @return array<string, string> for links that must show the same days, currency and credit */
    public static function args(array $read): array
    {
        $args = array('range' => $read['range']->preset);
        if ($read['range']->preset === 'custom') {
            $args += array('from' => $read['range']->from, 'to' => $read['range']->to);
        }
        if ($read['credit'] !== 'ad') {
            $args['credit'] = $read['credit'];
        }
        if (count($read['currencies']) > 1) {
            $args['currency'] = $read['currency'];
        }
        return $args;
    }

    /** @return array<string, string> */
    public static function credits(): array
    {
        return array(
            'ad' => __('the last ad clicked', 'prosper202-order-attribution'),
            'last' => __('the last visit, ad or not', 'prosper202-order-attribution'),
            'first' => __('the first visit, ad or not', 'prosper202-order-attribution'),
        );
    }

    /**
     * @param array<string, mixed>  $read  from read()
     * @param array<string, string> $extra other arguments of the address to keep
     */
    public static function show(string $tab, array $read, array $extra = array(), bool $withCredit = true): void
    {
        $args = self::args($read);
        $now = $read['range']->preset;
        $others = array_diff_key($args, array('range' => 1, 'from' => 1, 'to' => 1));
        echo '<div class="p202-range"><ul class="p202-presets">';
        foreach (Range::presets() as $preset => $label) {
            printf(
                '<li><a href="%1$s"%2$s>%3$s</a></li>',
                esc_url(Menu::url($tab, array_merge($extra, $others, array('range' => $preset)))),
                $preset === $now ? ' aria-current="true"' : '',
                esc_html($label)
            );
        }
        echo '<li><details class="p202-custom"' . ($now === 'custom' || $read['error'] !== '' ? ' open' : '') . '><summary' . ($now === 'custom' ? ' aria-current="true"' : '') . '>' . esc_html__('Choose days', 'prosper202-order-attribution') . '</summary>';
        self::open($tab, array_merge($extra, $others, array('range' => 'custom')));
        $from = $read['error'] !== '' ? Menu::asked('from') : $read['range']->from;
        $to = $read['error'] !== '' ? Menu::asked('to') : $read['range']->to;
        $wrong = $read['error'] !== '' ? ' aria-invalid="true" aria-describedby="p202-range-error"' : '';
        echo '<label>' . esc_html__('From', 'prosper202-order-attribution') . ' <input type="date" name="from" required value="' . esc_attr($from) . '"' . $wrong . '></label> '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $wrong is one of two fixed texts.
        echo '<label>' . esc_html__('to', 'prosper202-order-attribution') . ' <input type="date" name="to" required value="' . esc_attr($to) . '"' . $wrong . '></label> '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- as above.
        echo '<button class="button">' . esc_html__('Show these days', 'prosper202-order-attribution') . '</button></form>';
        if ($read['error'] !== '') {
            echo '<p class="p202-error" id="p202-range-error">' . esc_html($read['error']) . '</p>';
        }
        echo '</details></li></ul>';

        if ($withCredit || count($read['currencies']) > 1) {
            self::open($tab, array_merge($extra, array_diff_key($args, $others)), 'p202-choices');
            if ($withCredit) {
                echo '<label for="p202-credit">' . esc_html__('Each order counts for', 'prosper202-order-attribution') . '</label> <select name="credit" id="p202-credit">';
                foreach (self::credits() as $credit => $label) {
                    printf('<option value="%1$s"%2$s>%3$s</option>', esc_attr($credit), selected($credit, $read['credit'], false), esc_html($label));
                }
                echo '</select> ';
            }
            if (count($read['currencies']) > 1) {
                echo '<label for="p202-currency">' . esc_html__('paid in', 'prosper202-order-attribution') . '</label> <select name="currency" id="p202-currency">';
                foreach ($read['currencies'] as $currency => $orders) {
                    /* translators: 1: currency code, 2: number of orders */
                    $label = sprintf(_n('%1$s (%2$s order)', '%1$s (%2$s orders)', $orders, 'prosper202-order-attribution'), $currency, number_format_i18n($orders));
                    printf('<option value="%1$s"%2$s>%3$s</option>', esc_attr($currency), selected($currency, $read['currency'], false), esc_html($label));
                }
                echo '</select> ';
            }
            echo '<button class="button">' . esc_html__('Show', 'prosper202-order-attribution') . '</button></form>';
        }
        echo '</div>';
    }

    /** Opens a form that asks this page again, with what it must keep. */
    public static function open(string $tab, array $keep, string $class = ''): void
    {
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '"' . ($class === '' ? '' : ' class="' . esc_attr($class) . '"') . '>';
        foreach (array_merge(array('page' => Menu::PAGE, 'tab' => $tab), $keep) as $name => $value) {
            if (is_string($value) && $value !== '') {
                echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
            }
        }
    }
}
