<?php

namespace Prosper202\OrderAttribution\Capture;

use Prosper202\OrderAttribution\Plugin;
use Prosper202\OrderAttribution\Settings;

defined('ABSPATH') || exit;

/**
 * Where the script reports a click: WooCommerce's own ajax route, which hosts and caches already leave alone.
 *
 * There is no nonce. A cached page would carry one that has expired, and none is needed: all a caller can do is add
 * an ad click to, or remove this plugin's cookies from, its own browser. Another site cannot do it for a visitor, because
 * a request that names another origin is refused and the cookie is SameSite=Lax.
 */
final class Endpoint
{
    const BODY_MAX = 12288;

    public static function register(): void
    {
        add_action('wc_ajax_prosper202_visit', array(self::class, 'visit'));
        add_action('wc_ajax_prosper202_forget', array(self::class, 'forget'));
        add_action('wc_ajax_prosper202_seal', array(self::class, 'seal'));
        add_filter('pys_skip_session', array(self::class, 'needsNoSession'));
    }

    /**
     * PixelYourSite opens a PHP session for every request. Behind a page cache ours would be a visitor's first, and some
     * caches stop serving a browser that has the session's cookie.
     *
     * @param mixed $skip what PixelYourSite decided
     * @return mixed
     */
    public static function needsNoSession($skip)
    {
        $asked = isset($_GET['wc-ajax']) ? sanitize_text_field(wp_unslash($_GET['wc-ajax'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only.
        return in_array($asked, array('prosper202_visit', 'prosper202_forget', 'prosper202_seal'), true) ? true : $skip;
    }

    public static function visit(): void
    {
        self::answer(static function () {
            if (headers_sent() && Visitor::current() === '') {
                return array(503, 'retry'); // No cookie can be set; the short one keeps the click for the order.
            }
            return self::record(self::body());
        });
    }

    /**
     * Encrypts a click for the browser to carry while its banner waits for an answer. Nothing of it is stored or logged.
     * Says too whether a tag manager is known to bring no banner there, and hears of the one it does bring.
     */
    public static function seal(): void
    {
        self::answer(static function () {
            $body = self::body();
            return strlen($body) > self::BODY_MAX ? array(413, 'too long') : self::sealed($body);
        });
    }

    /** @return array{0: int, 1: string, 2?: array<string, string|bool>} */
    public static function sealed(string $body): array
    {
        $banner = Visitor::field($body, 'banner');
        if ($banner !== '') {
            TagManager::noteBanner();
            Consent::noteWaiting($banner);
        }
        $packet = Visitor::open($body);
        if (!$packet || !$packet['params']) {
            return $banner !== '' ? array(200, 'noted') : array(422, 'not a visit');
        }
        return array(200, 'sealed', array(
            'click' => Visitor::seal($packet['params'], $packet['path'], $packet['referrer'], $packet['at']),
            'free' => $banner === '' && $packet['zone'] !== '' && TagManager::isFree($packet['zone']),
        ));
    }

    public static function forget(): void
    {
        self::answer(static function () {
            Visitor::forget();
            return array(200, 'forgotten');
        });
    }

    /**
     * 'retry' asks the script to keep the click in its short cookie, and 'asked' to have it wait for the store's banner, of
     * which a page that was kept from before it does not know. Anything else is final.
     *
     * @return array{0: int, 1: string, 2?: array<string, string>} the status and what was done
     * @throws \RuntimeException when it could not be stored
     */
    public static function record(string $body): array
    {
        if (strlen($body) > self::BODY_MAX) {
            return array(413, 'too long');
        }
        $packet = Visitor::open($body);
        if (!$packet || !$packet['params']) {
            return array(422, 'not a visit');
        }
        if (Visit::isStaff() || Visit::isBot(Visit::userAgent())) {
            return array(200, 'ignored');
        }
        $gpc = $packet['gpc'] || Consent::gpc();
        $banner = Consent::banner();
        if ($packet['consent'] !== '') {
            TagManager::noteBanner();
        }
        if (!Consent::mayAccept($packet['consent'], $gpc)) {
            return $banner !== '' && Consent::state() === 'unknown' ? array(200, 'asked', array('banner' => Consent::plugin())) : array(200, 'no consent');
        }
        Consent::noteAnswer($packet['consent']);
        if ($packet['consent'] === 'yes' && !$packet['isKept']) {
            Consent::noteYes();
        }
        $touch = Visit::touch($packet['params'], $packet['referrer'], $packet['path'], 'script', $gpc);
        if (!$touch) {
            return array(200, 'ignored');
        }
        if (!Visit::store($touch, $packet['at'], $packet['consent'] === 'yes', $packet['tab'])) {
            return array(429, 'retry');
        }
        $waiting = Visitor::packet();
        if ($waiting && $waiting['tab'] === $packet['tab'] && !array_diff_assoc($waiting['params'], $packet['params'])) {
            Visitor::letGo();
        }
        if ($packet['zone'] !== '' && $packet['consent'] === '' && $banner === '' && Settings::get('consent') === 'auto') {
            TagManager::noteNone($packet['zone']);
        }
        return array(200, 'stored');
    }

    private static function body(): string
    {
        $body = file_get_contents('php://input', false, null, 0, self::BODY_MAX + 1);
        return $body === false ? '' : $body;
    }

    private static function answer(callable $work): void
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        if ($method !== 'POST') {
            header('Allow: POST');
            $result = array(405, 'retry');
        } elseif (!self::isOwnPage()) {
            $result = array(403, 'retry');
        } else {
            $result = array(503, 'retry');
            Plugin::quietly(static function () use ($work, &$result) {
                $result = $work();
            }, 'recording an ad click from the script');
        }
        wp_send_json(array('prosper202' => $result[1]) + ($result[2] ?? array()), $result[0]);
    }

    /** Browsers say where a request comes from, in one of two headers. One that says neither is an old one, or not a browser. */
    private static function isOwnPage(): bool
    {
        $site = isset($_SERVER['HTTP_SEC_FETCH_SITE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_SEC_FETCH_SITE'])) : '';
        $origin = isset($_SERVER['HTTP_ORIGIN']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_ORIGIN'])) : '';
        if ($site !== '') {
            return $site === 'same-origin';
        }
        return $origin === '' || in_array(ClickParams::host($origin), Visit::ownHosts(), true);
    }
}
