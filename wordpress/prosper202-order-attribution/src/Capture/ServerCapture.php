<?php

namespace Prosper202\OrderAttribution\Capture;

use Prosper202\OrderAttribution\Plugin;

defined('ABSPATH') || exit;

/** Records the click in the page's own request, when the page is not served from a cache. Works with scripts blocked. */
final class ServerCapture
{
    public static function register(): void
    {
        // First, so a redirect that drops the address's query does not drop the click.
        add_action('template_redirect', array(self::class, 'run'), 0);
        Customers::register();
    }

    public static function run(): void
    {
        if (headers_sent() && Visitor::current() === '') {
            return; // No cookie can be set any more, and a click stored for a visitor nobody is would be lost.
        }
        Plugin::quietly(array(self::class, 'capture'), 'recording an ad click from the page');
    }

    /** @throws \RuntimeException */
    public static function capture(): void
    {
        if (!self::isPageView() || Visit::isStaff() || Visit::isBot(Visit::userAgent())) {
            return;
        }
        $state = Consent::state();
        if ($state === 'refused') {
            if (Visitor::current() !== '' || Visitor::cookie(Visitor::CLICK) !== '') {
                self::keepOutOfCaches();
                Visitor::forget();
            }
            return;
        }
        // The script sets the short cookie only once it may, so what it holds needs no second answer.
        $pending = Visitor::pending();
        $params = $state === 'allowed' || Visitor::current() !== '' ? self::params() : array();
        $touch = $params ? Visit::touch($params, self::server('HTTP_REFERER'), self::server('REQUEST_URI'), 'page', Consent::gpc()) : null;
        if (Visitor::cookie(Visitor::CLICK) !== '' || $touch) {
            self::keepOutOfCaches();
        }
        if ($pending) {
            Visit::store($pending['touch'], $pending['at']);
        }
        if ($touch) {
            Visit::store($touch, time());
        }
    }

    /**
     * LiteSpeed Cache and Breeze take gclid and the utm tags out of $_GET and REQUEST_URI to share one cached page.
     * Apache keeps the original in REDIRECT_QUERY_STRING.
     *
     * @return array<string, string>
     */
    private static function params(): array
    {
        $address = explode('?', self::server('REQUEST_URI'), 2);
        return array_merge(
            ClickParams::parse(self::server('REDIRECT_QUERY_STRING')),
            ClickParams::parse(self::server('QUERY_STRING')),
            ClickParams::parse($address[1] ?? '')
        );
    }

    /** A person opening a page, not a browser fetching one it may never show: the script reports that one if it is shown. */
    private static function isPageView(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only asks whether this is WooCommerce's ajax route.
        if (self::server('REQUEST_METHOD') !== 'GET' || isset($_GET['wc-ajax']) || is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return false;
        }
        if (preg_match('/prefetch|prerender|preview/i', self::server('HTTP_SEC_PURPOSE') . ' ' . self::server('HTTP_PURPOSE') . ' ' . self::server('HTTP_X_PURPOSE') . ' ' . self::server('HTTP_X_MOZ'))) {
            return false;
        }
        return !is_feed() && !is_robots() && !is_favicon() && !is_trackback() && !is_embed() && !is_preview() && !is_customize_preview();
    }

    /** A cached copy of a page that sets a cookie would hand one shopper's number to everybody. */
    private static function keepOutOfCaches(): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the name every page cache reads.
        }
        do_action('litespeed_control_set_nocache', 'an ad click sets a cookie'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook.
        if (headers_sent()) {
            return;
        }
        foreach (headers_list() as $header) {
            if (preg_match('/^cache-control:.*no-store/i', $header)) {
                return;
            }
        }
        // Not no-store: that would also take the page out of the browser's back button.
        header('Cache-Control: private, no-cache, must-revalidate, max-age=0');
        header('CDN-Cache-Control: no-store');
        header('Surrogate-Control: no-store');
        header('X-Accel-Expires: 0');
        header('X-LiteSpeed-Cache-Control: no-cache');
    }

    private static function server(string $name): string
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ClickParams checks every value; WordPress's own cleaning would break encoded addresses.
        $value = isset($_SERVER[$name]) ? wp_unslash($_SERVER[$name]) : '';
        return is_string($value) ? $value : '';
    }
}
