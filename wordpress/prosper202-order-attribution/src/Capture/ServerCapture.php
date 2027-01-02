<?php

namespace Prosper202\OrderAttribution\Capture;

use Prosper202\OrderAttribution\Plugin;

defined('ABSPATH') || exit;

/**
 * Records the click in the page's own request, so that it works with scripts blocked too. Where pages are cached, or
 * where PHP cannot tell whether somebody asks, it leaves that to the script.
 */
final class ServerCapture
{
    /** @var string the address whose click was stored in this request */
    private static $stored = '';

    public static function register(): void
    {
        // First, so a redirect that drops the address's query does not drop the click.
        add_action('template_redirect', array(self::class, 'run'), 0);
        // Last, when the address it goes to is settled.
        add_filter('wp_redirect', array(self::class, 'redirected'), PHP_INT_MAX);
        add_action('prosper202_oa_background', array(self::class, 'tidy'), 10, 0);
        Customers::register();
    }

    /** The counters of Visit::store(), which WordPress itself would clear away only once a day. */
    public static function tidy(): void
    {
        delete_expired_transients();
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
        if (!self::isPageView()) {
            return;
        }
        Consent::noteAnswer(); // The owner's own try counts.
        if (Visit::isStaff() || Visit::isBot(Visit::userAgent())) {
            return;
        }
        if (Consent::state() === 'refused') {
            if (Visitor::current() !== '' || Visitor::own(Visitor::CLICK) !== '') {
                self::keepOutOfCaches();
                Visitor::forget();
            }
            return;
        }
        if (!self::isHome()) {
            return;
        }
        self::takeHeld();
        // A page that sets a cookie cannot be cached, and every ad click would be such a page.
        $touch = PageCache::isActive() ? null : self::click();
        if ($touch && self::isOurs($touch)) {
            self::keepOutOfCaches();
            self::store($touch);
        }
    }

    /** @throws \RuntimeException */
    private static function store(array $touch): void
    {
        if (Visit::store($touch, time())) {
            self::$stored = self::server('REQUEST_URI');
        }
    }

    /** @throws \RuntimeException */
    private static function takeHeld(): void
    {
        if (Visitor::own(Visitor::CLICK) === '') {
            return;
        }
        $held = Visitor::held();
        // What PHP may not store yet stays in the browser, whose script sends it again.
        if ($held && !Consent::mayTakeOver()) {
            return;
        }
        self::keepOutOfCaches();
        if (!$held || Visit::store($held['touch'], $held['at'])) {
            Visitor::letGo();
        }
    }

    /**
     * Some links redirect before there is a page, as an add-to-cart link does. Their click is stored here, or goes along
     * in the new address as the script's own fragment.
     *
     * @param mixed $location
     * @return mixed
     */
    public static function redirected($location)
    {
        if (is_string($location) && $location !== '' && !headers_sent()) {
            Plugin::quietly(static function () use (&$location) {
                $location = self::carry($location);
            }, 'keeping an ad click through a redirect');
        }
        return $location;
    }

    /** @throws \RuntimeException */
    public static function carry(string $location): string
    {
        $touch = self::$stored !== self::server('REQUEST_URI') && self::isPageView() && !Visit::isStaff() && !Visit::isBot(Visit::userAgent()) ? self::click() : null;
        if (!$touch || Consent::state() === 'refused') {
            return $location;
        }
        $isOwnPage = self::isOwnPage($location);
        if ($isOwnPage && self::hasClick($location, (string) $touch['click_id'])) {
            return $location; // The next page sees it.
        }
        if (self::isHome() && self::isOurs($touch)) {
            self::keepOutOfCaches();
            self::store($touch);
            return $location;
        }
        if (!$isOwnPage || strpos($location, '#') !== false) {
            return $location;
        }
        // A kept copy would hand this click to everybody who follows that link.
        self::keepOutOfCaches();
        $path = (string) preg_replace('~[?#].*$~s', '', self::server('REQUEST_URI'));
        return $location . '#prosper202-0-' . Visitor::seal(self::params(), $path, self::server('HTTP_REFERER'), time());
    }

    /** @return array<string, int|string>|null the touch this request's address makes */
    private static function click(): ?array
    {
        $params = self::params();
        return $params ? Visit::touch($params, self::server('HTTP_REFERER'), self::server('REQUEST_URI'), 'page', Consent::gpc()) : null;
    }

    /**
     * Whether PHP stores this click, or leaves it to the script. A link without a click id, opened by a browser we know,
     * may be an old tab loaded again, which only the script can tell.
     */
    private static function isOurs(array $touch): bool
    {
        return Consent::mayRecord() && ($touch['click_id'] !== '' || Visitor::current() === '');
    }

    /** Cookies set for www.shop.example do not reach shop.example, so a visitor made on the way there would be lost. */
    private static function isHome(): bool
    {
        return ClickParams::host(self::server('HTTP_HOST')) === ClickParams::host(home_url());
    }

    private static function isOwnPage(string $location): bool
    {
        $host = wp_parse_url($location, PHP_URL_HOST);
        $path = (string) wp_parse_url($location, PHP_URL_PATH);
        return ($host === null || $host !== false && ClickParams::host($host) === ClickParams::host(home_url())) && !preg_match('~/wp-(admin|login\.php)~', $path);
    }

    private static function hasClick(string $location, string $clickId): bool
    {
        $left = ClickParams::parse((string) wp_parse_url($location, PHP_URL_QUERY));
        return $clickId !== '' ? in_array($clickId, $left, true) : (bool) array_intersect_key($left, array_flip(ClickParams::triggers()));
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
        return ClickParams::parse($address[1] ?? '')
            + ClickParams::parse(self::server('QUERY_STRING'))
            + ClickParams::parse(self::server('REDIRECT_QUERY_STRING'));
    }

    /** A person opening a page, not a browser fetching one it may never show: the script reports that one if it is shown. */
    private static function isPageView(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only asks whether this is one of WooCommerce's own routes.
        if (self::server('REQUEST_METHOD') !== 'GET' || isset($_GET['wc-ajax']) || isset($_GET['wc-api']) || is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return false;
        }
        // Newer browsers say what a request is for. Older ones, and plain programs, do not.
        if (!in_array(self::server('HTTP_SEC_FETCH_DEST'), array('', 'document'), true) || !in_array(self::server('HTTP_SEC_FETCH_MODE'), array('', 'navigate'), true)) {
            return false;
        }
        if (preg_match('/prefetch|prerender|preview/i', self::server('HTTP_SEC_PURPOSE') . ' ' . self::server('HTTP_PURPOSE') . ' ' . self::server('HTTP_X_PURPOSE') . ' ' . self::server('HTTP_X_MOZ'))) {
            return false;
        }
        if (!did_action('wp')) {
            return ($GLOBALS['pagenow'] ?? '') !== 'wp-login.php'; // A redirect before WordPress knows which page was asked for.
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
