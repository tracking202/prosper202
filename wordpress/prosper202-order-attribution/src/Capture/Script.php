<?php

namespace Prosper202\OrderAttribution\Capture;

use Prosper202\OrderAttribution\Plugin;
use Prosper202\OrderAttribution\Settings;

defined('ABSPATH') || exit;

/** Prints the script that records clicks on cached pages and waits for consent. Its source is assets/capture.js. */
final class Script
{
    const HANDLE = 'prosper202-visit';

    public static function register(): void
    {
        add_action('wp_enqueue_scripts', array(self::class, 'enqueue'), 1);
        add_filter('wp_inline_script_attributes', array(self::class, 'attributes'), 10, 1);
        foreach (array('rocket_delay_js_exclusions', 'rocket_excluded_inline_js_content', 'litespeed_optm_js_defer_exc', 'litespeed_optm_gm_js_exc', 'litespeed_optimize_js_excludes', 'sgo_javascript_combine_excluded_inline_content', 'wphb_delay_js_exclusions', 'perfmatters_delay_js_exclusions', 'flying_press_exclude_from_delay:js') as $filter) {
            add_filter($filter, array(self::class, 'leaveAlone'));
        }
        add_filter('autoptimize_filter_js_exclude', array(self::class, 'leaveAlone'));
        // Says to the WP Consent API that this plugin asks it.
        add_filter('wp_consent_api_registered_' . plugin_basename(PROSPER202_OA_FILE), '__return_true');
    }

    public static function enqueue(): void
    {
        $isAmp = function_exists('amp_is_request') && amp_is_request();
        if (is_admin() || is_preview() || is_customize_preview() || is_embed() || $isAmp || Visit::isStaff()) {
            return;
        }
        // A banner plugin is asked here, and a fault in one must not cost the shop its page.
        Plugin::quietly(static function () {
            $script = self::source();
            if ($script !== '') {
                $config = wp_json_encode(self::config(), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES);
                wp_register_script(self::HANDLE, false, array(), PROSPER202_OA_VERSION, false);
                wp_enqueue_script(self::HANDLE);
                wp_add_inline_script(self::HANDLE, $script . '(window, document, ' . $config . ');');
            }
        }, 'the script that records ad clicks is missing from a page');
    }

    /**
     * Every optimiser has its own way to be told that a script must run where it stands. Delayed until a tap, this one
     * would miss the visitors who leave, and would be late for the banner.
     *
     * @param mixed $attributes
     * @return mixed
     */
    public static function attributes($attributes)
    {
        if (is_array($attributes) && ($attributes['id'] ?? '') === self::HANDLE . '-js-after') {
            $attributes += array(
                'data-cfasync' => 'false',
                'data-no-optimize' => '1',
                'data-no-defer' => '1',
                'data-no-minify' => '1',
                'data-noptimize' => '1',
                'data-pagespeed-no-defer' => '1',
                'data-no-delay-js' => '1',
                'nowprocket' => true,
            );
        }
        return $attributes;
    }

    /**
     * @param mixed $excluded a list, or for some versions a comma-separated text
     * @return mixed
     */
    public static function leaveAlone($excluded)
    {
        if (is_string($excluded)) {
            return trim($excluded . ', ' . self::HANDLE, ', ');
        }
        return array_merge((array) $excluded, array(self::HANDLE));
    }

    /** @return array<string, mixed> */
    private static function config(): array
    {
        // 1 a click id, 2 a tag, 3 a campaign's, ad group's or ad's number, 4 srsltid. No reason to record a visit: 0 a
        // detail, -3 such a number.
        $names = array_fill_keys(array_merge(ClickParams::CAMPAIGN_IDS, ClickParams::ADGROUP_IDS, ClickParams::AD_IDS), 3)
            + array_fill_keys(array_keys(ClickParams::CLICK_IDS), 1) + array('srsltid' => 4) + array_fill_keys(ClickParams::TAGS, 2);
        $names = array_intersect_key($names, array_flip(ClickParams::triggers())) + array('campaign_id' => -3) + array_fill_keys(ClickParams::names(), 0);
        $root = is_multisite() && !is_subdomain_install() && is_main_site() ? '' : self::root();
        return array(
            'url' => \WC_AJAX::get_endpoint('%%endpoint%%'),
            'names' => $names,
            'forms' => array(ClickParams::ID, ClickParams::NUMBER, ClickParams::UNFILLED),
            'mode' => Settings::get('consent'),
            'gpc' => (bool) Settings::get('respect_gpc'),
            'banner' => Consent::plugin(),
            'cookies' => (object) Consent::patterns(),
            // What a shopper must have agreed to there, which no name in the page tells.
            'ads' => Consent::plugin() === 'Real Cookie Banner' ? RealCookieBanner::adServices() : null,
            // 1 where people pay, 2 where they also place the order and only the script can tell whether they may be remembered.
            'pay' => is_checkout() ? (is_wc_endpoint_url() || !Consent::isForScript() ? 1 : 2) : 0,
            // Where this store's pages begin. Nobody can say where the addresses of a network's first site end. Not
            // home_url(), to which a translation plugin adds the language of the page.
            'root' => $root,
            // Where the page before may be, whose click id counts. A store in a folder has its landing pages beside it, too;
            // in a network other shops are there.
            'before' => is_multisite() ? $root : '/',
            'suffix' => Visitor::suffix(),
            'path' => Visitor::cookiePath(),
            'domain' => Visitor::cookieDomain(),
        );
    }

    /** As the browser writes it: a folder's other letters are escaped there. */
    private static function root(): string
    {
        $path = trailingslashit((string) wp_parse_url((string) get_option('home'), PHP_URL_PATH));
        return (string) preg_replace_callback('/[^\x21-\x7e]+/', static function ($found) {
            return rawurlencode($found[0]);
        }, $path);
    }

    /** The source without its comment lines and indents, so it stays readable in the plugin and small in the page. */
    private static function source(): string
    {
        $source = file_get_contents(PROSPER202_OA_DIR . '/assets/capture.js');
        return $source === false ? '' : trim((string) preg_replace('~^\s*(//.*)?\n?|^\s+~m', '', $source));
    }
}
