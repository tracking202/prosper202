<?php

namespace Prosper202\OrderAttribution\Admin;

use Prosper202\OrderAttribution\Report\Amount;

defined('ABSPATH') || exit;

/** Worth over time, from ads and from everything else, as stacked bars made of plain boxes. */
final class Chart
{
    /** @param array<string, array<string, int>> $bars from Query::bars() */
    public static function show(array $bars, string $size, string $currency, string $credit = 'ad'): void
    {
        if (count($bars) < 2) {
            return;
        }
        $scale = max(array_column($bars, 'decimals'));
        $top = 0;
        foreach ($bars as $day => $bar) {
            foreach (array('ad', 'other') as $part) {
                $bars[$day][$part] = max(0, $bar[$part]) * 10 ** ($scale - $bar['decimals']);
            }
            $top = max($top, $bars[$day]['ad'] + $bars[$day]['other']);
        }
        if ($top === 0) {
            return;
        }
        $step = self::step($top);
        $height = (int) ceil($top / $step) * $step;
        $titles = array(
            'day' => __('Worth by day', 'prosper202-order-attribution'),
            'week' => __('Worth by week', 'prosper202-order-attribution'),
            'month' => __('Worth by month', 'prosper202-order-attribution'),
        );
        $fromAds = __('From ads', 'prosper202-order-attribution');
        // Counted for a visit, the rest also holds orders that a tagged link brought.
        $others = $credit === 'ad' ? __('No ad known', 'prosper202-order-attribution') : __('The rest', 'prosper202-order-attribution');

        echo '<figure class="p202-chart"><figcaption><span class="p202-chart__title">' . esc_html($titles[$size]) . '</span>';
        echo '<span class="p202-key is-ad">' . esc_html($fromAds) . '</span><span class="p202-key is-other">' . esc_html($others) . '</span></figcaption>';
        $axis = '';
        echo '<div class="p202-chart__plot" aria-hidden="true" data-p202-chart><div class="p202-chart__grid">';
        for ($line = 0; $line <= $height; $line += $step) {
            $label = esc_html(self::short($line, $scale, $currency));
            $axis .= '<span>' . $label . '</span>';
            printf('<span style="bottom:%1$s%%">%2$s</span>', esc_attr(self::percent($line, $height)), $label); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
        }
        echo '</div><div class="p202-chart__axis">' . wp_kses($axis, array('span' => array())) . '</div><div class="p202-chart__bars">';
        $labels = self::labelled(array_keys($bars), $size);
        foreach ($bars as $day => $bar) {
            printf(
                '<div class="p202-bar" data-title="%1$s" data-ad="%2$s" data-other="%3$s">',
                esc_attr(self::name($day, $size)),
                esc_attr(Amount::text($bar['ad'], $scale, $currency)),
                esc_attr(Amount::text($bar['other'], $scale, $currency))
            );
            foreach (array('other', 'ad') as $part) {
                if ($bar[$part] > 0) {
                    printf('<i class="is-%1$s" style="height:%2$s%%"></i>', esc_attr($part), esc_attr(self::percent($bar[$part], $height)));
                }
            }
            if (isset($labels[$day])) {
                echo '<span class="p202-bar__label' . (array_search($day, array_keys($labels), true) % 2 ? ' is-minor' : '') . '">' . esc_html($labels[$day]) . '</span>';
            }
            echo '</div>';
        }
        echo '</div></div>';

        echo '<details class="p202-chart__table"><summary>' . esc_html__('The same as a table', 'prosper202-order-attribution') . '</summary><div class="p202-scroll"><table class="p202-table"><caption class="screen-reader-text">' . esc_html($titles[$size]) . '</caption><thead><tr><th scope="col">' . esc_html(array('day' => __('Day', 'prosper202-order-attribution'), 'week' => __('Week', 'prosper202-order-attribution'), 'month' => __('Month', 'prosper202-order-attribution'))[$size]) . '</th><th scope="col" class="p202-num">' . esc_html($fromAds) . '</th><th scope="col" class="p202-num">' . esc_html($others) . '</th></tr></thead><tbody>';
        foreach ($bars as $day => $bar) {
            printf(
                '<tr><th scope="row">%1$s</th><td class="p202-num">%2$s</td><td class="p202-num">%3$s</td></tr>',
                esc_html(self::name($day, $size)),
                wp_kses_post(Amount::html($bar['ad'], $scale, $currency)),
                wp_kses_post(Amount::html($bar['other'], $scale, $currency))
            );
        }
        echo '</tbody></table></div></details></figure>';
    }

    /** The widest of 1, 2, 2.5 and 5 times a power of ten that leaves three to five lines. */
    public static function step(int $top): int
    {
        $power = 1;
        while ($power * 10 <= $top) {
            $power *= 10;
        }
        foreach (array(0.2, 0.25, 0.5, 1, 2, 2.5) as $times) {
            $step = (int) ($power * $times);
            if ($step >= 1 && $step == $power * $times && $top / $step <= 5) {
                return $step;
            }
        }
        return max(1, $power * 5);
    }

    private static function percent(int $part, int $whole): string
    {
        return number_format(100 * $part / $whole, 2, '.', '');
    }

    /** "$1.5K" for the axis, where the whole amount would not fit. */
    private static function short(int $minor, int $decimals, string $currency): string
    {
        $value = $minor / 10 ** $decimals;
        $units = array(1000000000 => __('B', 'prosper202-order-attribution'), 1000000 => __('M', 'prosper202-order-attribution'), 1000 => __('K', 'prosper202-order-attribution'));
        $unit = '';
        foreach ($units as $size => $letter) {
            if ($value >= $size * ($size === 1000 ? 10 : 1)) {
                $value /= $size;
                $unit = $letter;
                break;
            }
        }
        $digits = floor($value) == $value ? 0 : ($value * 10 == floor($value * 10) ? 1 : 2);
        $text = html_entity_decode(wp_strip_all_tags(wc_price($value, array('currency' => $currency, 'decimals' => $digits))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim($unit === '' ? $text : (string) preg_replace('/(\d)(?!.*\d)/u', '$1' . $unit, $text));
    }

    private static function name(string $day, string $size): string
    {
        $utc = new \DateTimeZone('UTC');
        $at = (new \DateTimeImmutable($day, $utc))->getTimestamp();
        if ($size === 'month') {
            return wp_date(_x('F Y', 'PHP date format for a month', 'prosper202-order-attribution'), $at, $utc);
        }
        $date = wp_date(get_option('date_format'), $at, $utc);
        /* translators: %s: the first day of a week */
        return $size === 'week' ? sprintf(__('Week from %s', 'prosper202-order-attribution'), $date) : $date;
    }

    /**
     * A few bars with a date under them: always the first, then evenly on.
     *
     * @param string[] $days
     * @return array<string, string>
     */
    private static function labelled(array $days, string $size): array
    {
        $utc = new \DateTimeZone('UTC');
        $every = max(1, (int) ceil(count($days) / 6));
        $labels = array();
        foreach ($days as $i => $day) {
            if ($i % $every === 0) {
                $labels[$day] = wp_date($size === 'month' ? _x('M Y', 'PHP date format for a month on a chart', 'prosper202-order-attribution') : _x('j M', 'PHP date format for a day on a chart', 'prosper202-order-attribution'), (new \DateTimeImmutable($day, $utc))->getTimestamp(), $utc);
            }
        }
        return $labels;
    }
}
