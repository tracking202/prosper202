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
    }

    public static function visit(): void
    {
        self::answer(static function () {
            if (headers_sent() && Visitor::current() === '') {
                return array(503, 'retry'); // No cookie can be set; the short one keeps the click for the order.
            }
            $body = file_get_contents('php://input', false, null, 0, self::BODY_MAX + 1);
            return self::record($body === false ? '' : $body);
        });
    }

    public static function forget(): void
    {
        self::answer(static function () {
            Visitor::forget();
            return array(200, 'forgotten');
        });
    }

    /**
     * 'retry' asks the script to keep the click in its short cookie; anything else is final.
     *
     * @return array{0: int, 1: string} the status and what was done
     * @throws \RuntimeException when it could not be stored
     */
    public static function record(string $body): array
    {
        if (strlen($body) > self::BODY_MAX) {
            return array(413, 'too long');
        }
        if (preg_match('/^prosper202_banner=([^&]{1,40})$/D', $body, $found)) {
            $banner = urldecode($found[1]);
            // Banners hide from programs, and many stores hide theirs from signed-in staff: only what those do find counts.
            if ($banner === 'none' && (Visit::isStaff() || Visit::isBot(Visit::userAgent()))) {
                return array(200, 'ignored');
            }
            Consent::looked($banner === 'none' ? '' : $banner);
            return array(200, 'noted');
        }
        $packet = Visitor::open($body);
        if (!$packet || !$packet['params']) {
            return array(422, 'not a visit');
        }
        if (Visit::isStaff() || Visit::isBot(Visit::userAgent())) {
            return array(200, 'ignored');
        }
        $gpc = $packet['gpc'] || Consent::gpc();
        if (!self::mayRecord($packet['consent'], $gpc)) {
            return array(200, 'no consent');
        }
        $touch = Visit::touch($packet['params'], $packet['referrer'], $packet['path'], 'script', $gpc);
        if (!$touch) {
            return array(200, 'ignored');
        }
        if (!Visit::store($touch, $packet['at'], $packet['consent'] === 'yes', $packet['tab'])) {
            return array(429, 'retry');
        }
        $waiting = Visitor::packet();
        if ($waiting && $waiting['params'] === $packet['params']) {
            Visitor::letGo();
        }
        return array(200, 'stored');
    }

    /** @param string $said what the script read: 'yes', 'implied', or '' when it found nobody asking */
    private static function mayRecord(string $said, bool $gpc): bool
    {
        if ($gpc && Settings::get('respect_gpc')) {
            return false;
        }
        // The browser reads the banner now; PHP may be reading a cookie from before the answer, or none.
        $state = Consent::state();
        if ($said === 'yes' || $state === 'allowed') {
            return true;
        }
        return $state === 'unknown' && Settings::get('consent') === 'auto' && ($said === 'implied' || $said === '' && Consent::isOnlyADoubt());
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
        wp_send_json(array('prosper202' => $result[1]), $result[0]);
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
