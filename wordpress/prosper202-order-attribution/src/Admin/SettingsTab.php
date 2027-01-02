<?php

namespace Prosper202\OrderAttribution\Admin;

use Prosper202\OrderAttribution\Plugin;
use Prosper202\OrderAttribution\Settings;

defined('ABSPATH') || exit;

final class SettingsTab
{
    /** @var array<string, string> refused settings and why, when this page view is a refused save */
    public static $errors = array();
    /** @var array<string, string> what the owner typed, when it was refused */
    public static $typed = array();

    public static function render(): void
    {
        $now = array_merge(Settings::all(), self::$typed);
        if (self::$errors) {
            echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html__('Nothing was saved yet: correct the field marked below.', 'prosper202-order-attribution') . '</p></div>';
        }
        echo '<form method="post" action="' . esc_url(Menu::url('settings')) . '" class="p202-sheet p202-settings"><h2 class="screen-reader-text">' . esc_html__('Settings', 'prosper202-order-attribution') . '</h2>';
        wp_nonce_field('prosper202_oa_settings');
        echo '<table class="form-table" role="presentation"><tbody>';

        self::days('window_days', __('Days an ad gets the credit', 'prosper202-order-attribution'), (string) $now['window_days'], __('An order counts for an ad clicked up to this many days before it. 90 suits most stores. Orders already matched keep their ad.', 'prosper202-order-attribution'));

        echo '<tr><th scope="row">' . esc_html__('Asking shoppers first', 'prosper202-order-attribution') . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__('Asking shoppers first', 'prosper202-order-attribution') . '</legend>';
        $choices = array(
            'auto' => array(__('Follow the banner', 'prosper202-order-attribution'), __('If shoppers are asked first, by a consent banner or because a Google tag says so, wait for their yes. If nobody asks, record clicks at once. Where a tag manager may still add a banner, a page has to be open for ten seconds first, until Prosper202 has seen from enough shoppers that none comes. Where a banner is set up to ask in one US state only, clicks wait for it in the whole US, since a browser does not say which state it is in.', 'prosper202-order-attribution')),
            'always_ask' => array(__('Always wait for a yes', 'prosper202-order-attribution'), __('Record nothing until a banner says yes. This works only with a banner Prosper202 can read: "Is it working?" under Set up says whether it does. With any other, or with none, nothing is recorded.', 'prosper202-order-attribution')),
            'not_needed' => array(__('Do not wait', 'prosper202-order-attribution'), __('Record clicks at once, whatever a banner says. Choose this only if you know that the law where your shoppers live allows it.', 'prosper202-order-attribution')),
        );
        foreach ($choices as $value => $words) {
            printf(
                '<p><label><input type="radio" name="consent" value="%1$s"%2$s aria-describedby="p202-consent-%1$s"> %3$s</label><br><span class="description" id="p202-consent-%1$s">%4$s</span></p>',
                esc_attr($value),
                checked($value, $now['consent'], false),
                esc_html($words[0]),
                esc_html($words[1])
            );
        }
        self::error('consent');
        echo '</fieldset></td></tr>';

        self::tick('respect_gpc', __('Do Not Sell signal', 'prosper202-order-attribution'), __('Do not remember shoppers whose browser sends Global Privacy Control', 'prosper202-order-attribution'), (string) (int) $now['respect_gpc'], self::signal());
        self::days('keep_days', __('Days to keep clicks', 'prosper202-order-attribution'), (string) $now['keep_days'], __('Clicks that brought no order are deleted after this many days. Clicks that did are kept with their order.', 'prosper202-order-attribution'));
        self::tick('delete_on_uninstall', __('When you delete the plugin', 'prosper202-order-attribution'), __('Delete everything it recorded too', 'prosper202-order-attribution'), (string) (int) $now['delete_on_uninstall'], __('Left unticked, its tables stay, so you can install it again and carry on, whatever WordPress asks when you delete it. Your WooCommerce orders are never touched.', 'prosper202-order-attribution'));

        echo '</tbody></table><p class="submit"><button class="button button-primary">' . esc_html__('Save settings', 'prosper202-order-attribution') . '</button></p></form>';
    }

    private static function signal(): string
    {
        $others = Plugin::sendsTo();
        return $others
            /* translators: %s: the names of outside services, such as "Meta and Google" */
            ? sprintf(__('Some browsers send this signal to say "do not sell or share my data". An add-on in your store sends sales to %s. Tick it if you want to leave those shoppers out of everything Prosper202 records.', 'prosper202-order-attribution'), wp_sprintf('%l', $others))
            : __('Some browsers send this signal to say "do not sell or share my data". Prosper202 does neither: what it records stays in your store. Tick it if you want to leave those shoppers out all the same.', 'prosper202-order-attribution');
    }

    private static function days(string $name, string $label, string $value, string $help): void
    {
        $wrong = isset(self::$errors[$name]);
        echo '<tr><th scope="row"><label for="p202-' . esc_attr($name) . '">' . esc_html($label) . '</label></th><td>';
        printf(
            '<input type="text" inputmode="numeric" class="small-text" id="p202-%1$s" name="%1$s" value="%2$s" aria-describedby="p202-%1$s-help%3$s"%4$s> %5$s',
            esc_attr($name),
            esc_attr($value),
            $wrong ? ' p202-' . esc_attr($name) . '-error' : '',
            $wrong ? ' aria-invalid="true"' : '',
            esc_html__('days', 'prosper202-order-attribution')
        );
        self::error($name);
        echo '<p class="description" id="p202-' . esc_attr($name) . '-help">' . esc_html($help) . '</p></td></tr>';
    }

    private static function tick(string $name, string $title, string $label, string $value, string $help): void
    {
        echo '<tr><th scope="row">' . esc_html($title) . '</th><td>';
        printf(
            '<label><input type="checkbox" name="%1$s" value="1"%2$s aria-describedby="p202-%1$s-help"> %3$s</label>',
            esc_attr($name),
            checked($value, '1', false),
            esc_html($label)
        );
        self::error($name);
        echo '<p class="description" id="p202-' . esc_attr($name) . '-help">' . esc_html($help) . '</p></td></tr>';
    }

    private static function error(string $name): void
    {
        if (isset(self::$errors[$name])) {
            echo '<p class="p202-error" id="p202-' . esc_attr($name) . '-error">' . esc_html(self::$errors[$name]) . '</p>';
        }
    }
}
