<?php

namespace Prosper202\OrderAttribution\Capture;

use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Settings;

defined('ABSPATH') || exit;

/** This browser's random number, and the cookies that hold it. */
final class Visitor
{
    const COOKIE = 'prosper202_visitor';
    /** Tells the script, which cannot read the cookie above, that there is something to forget. 'yes' when a banner's own yes was read. */
    const KNOWN = 'prosper202_known';
    /** Set by the script: a click the store has not confirmed yet. */
    const CLICK = 'prosper202_click';

    /** The longest browsers keep a cookie. */
    const KEEP_SECONDS = 400 * 86400;
    /** How long a click may wait, in a page or in the short cookie, before it is recorded. */
    const HELD_SECONDS = 7 * 86400;

    public static function current(): string
    {
        $value = self::cookie(self::COOKIE);
        return preg_match('/^[0-9a-f]{32}$/D', $value) ? $value : '';
    }

    /**
     * @param string $tab a number the script shares between tabs opened at once. Both arrive without a cookie; the same
     *                    number makes them one visitor, where two would leave the browser holding only the last.
     */
    public static function ensure(bool $bannerSaidYes = false, string $tab = ''): string
    {
        $pending = self::packet();
        $visitor = self::current();
        if ($visitor === '') {
            $tab = $tab !== '' ? $tab : ($pending['tab'] ?? '');
            $visitor = $tab !== '' ? substr(hash_hmac('sha256', 'visitor:' . $tab, Settings::secret()), 0, 32) : bin2hex(random_bytes(16));
        }
        $said = $bannerSaidYes || ($pending['consent'] ?? '') === 'yes' || Consent::answered();
        self::send(self::COOKIE, $visitor, time() + self::KEEP_SECONDS, true);
        self::send(self::KNOWN, $said ? 'yes' : 'set', time() + self::KEEP_SECONDS, false);
        return $visitor;
    }

    /** @throws \RuntimeException when the rows could not be deleted; the cookies then stay, so the next page tries again */
    public static function forget(): void
    {
        global $wpdb;
        $visitor = self::current();
        if ($visitor !== '') {
            $touches = self::ids($wpdb->prepare('SELECT touch_id FROM %i WHERE visitor = %s', Schema::table('touches'), $visitor));
            foreach (array_chunk($touches, 200) as $some) {
                self::forgetTouches($some);
            }
            self::change($wpdb->prepare('DELETE FROM %i WHERE visitor = %s', Schema::table('identities'), $visitor));
        }
        foreach (array(self::COOKIE, self::KNOWN, self::CLICK) as $name) {
            if (self::cookie($name) !== '') {
                self::send($name, '', 1, $name === self::COOKIE);
                unset($_COOKIE[$name]);
            }
        }
    }

    /**
     * A click the script could not hand over. Reading it also asks the browser to drop the short cookie.
     *
     * @return array{touch: array<string, int|string>, at: int}|null
     */
    public static function pending(): ?array
    {
        $packet = self::packet();
        if (self::cookie(self::CLICK) !== '') {
            self::send(self::CLICK, '', 1, false);
        }
        $touch = $packet ? Visit::touch($packet['params'], $packet['referrer'], $packet['path'], 'cookie', $packet['gpc']) : null;
        return $touch ? array('touch' => $touch, 'at' => $packet['at']) : null;
    }

    /** What the script's short cookie holds, or null. */
    public static function packet(): ?array
    {
        $value = self::cookie(self::CLICK);
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a query string, which a cookie cannot hold as it is.
        $text = $value !== '' && strlen($value) <= 4096 ? base64_decode(strtr($value, '-_', '+/'), true) : false;
        return $text === false ? null : self::open($text);
    }

    /**
     * Reads the one form a click travels in, whether posted or in the short cookie: our own fields, then the page's
     * query string untouched.
     *
     * @return array{params: array<string, string>, path: string, referrer: string, at: int, tab: string, consent: string, gpc: bool}|null
     *         null when it holds no usable time, or one older than a click may wait
     */
    public static function open(string $text): ?array
    {
        parse_str($text, $sent);
        $field = static function ($name) use ($sent) {
            $value = $sent['prosper202_' . $name] ?? '';
            return is_string($value) ? $value : '';
        };
        if (!preg_match('/^\d{9,11}$/D', $field('at'))) {
            return null;
        }
        // A report also says what time it is by the browser's clock, so a wrong clock does not matter. A cookie cannot.
        $now = preg_match('/^\d{9,11}$/D', $field('now')) ? (int) $field('now') : time();
        $waited = max(0, $now - (int) $field('at'));
        if ($waited > self::HELD_SECONDS) {
            return null;
        }
        return array(
            'params' => ClickParams::parse($text),
            'path' => $field('path'),
            'referrer' => $field('ref'),
            'at' => time() - $waited,
            'tab' => preg_match('/^[0-9a-f]{32}$/D', $field('tab')) ? $field('tab') : '',
            'consent' => $field('consent'),
            'gpc' => $field('gpc') === '1',
        );
    }

    public static function cookie(string $name): string
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each caller checks the exact form it needs.
        $value = isset($_COOKIE[$name]) ? wp_unslash($_COOKIE[$name]) : '';
        return is_string($value) ? $value : '';
    }

    /** @param int[] $touches */
    private static function forgetTouches(array $touches): void
    {
        global $wpdb;
        $credited = array();
        $list = implode(',', $touches);
        foreach (array('ad_touch_id', 'last_touch_id', 'first_touch_id') as $column) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $list is whole numbers read from our own table.
            $credited = array_merge($credited, self::ids($wpdb->prepare("SELECT DISTINCT %i FROM %i WHERE %i IN ($list)", $column, Schema::table('orders'), $column)));
        }
        $gone = array_values(array_diff($touches, $credited));
        if ($gone) {
            $list = implode(',', $gone);
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
            self::change($wpdb->prepare("DELETE FROM %i WHERE touch_id IN ($list)", Schema::table('touches')));
            do_action('prosper202_oa_touches_deleted', $gone);
        }
    }

    /** @return int[] */
    private static function ids(string $sql): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared by the callers above.
        $found = $wpdb->get_col($sql);
        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('reading what to forget failed: ' . $wpdb->last_error);
        }
        return array_map('intval', $found);
    }

    private static function change(string $sql): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared by the callers above.
        if ($wpdb->query($sql) === false) {
            throw new \RuntimeException('forgetting a browser failed: ' . $wpdb->last_error);
        }
    }

    private static function send(string $name, string $value, int $expires, bool $hidden): void
    {
        if ($value !== '') {
            $_COOKIE[$name] = $value;
        }
        if (headers_sent()) {
            return;
        }
        setcookie($name, $value, array(
            'expires' => $expires,
            'path' => self::cookiePath(),
            'domain' => self::cookieDomain(),
            'secure' => self::isSecure(),
            'httponly' => $hidden,
            'samesite' => 'Lax',
        ));
    }

    public static function cookiePath(): string
    {
        return defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/';
    }

    public static function cookieDomain(): string
    {
        return defined('COOKIE_DOMAIN') && COOKIE_DOMAIN ? COOKIE_DOMAIN : '';
    }

    /** A proxy that ends https can leave PHP thinking it is http, so the store's own address counts too. */
    private static function isSecure(): bool
    {
        return is_ssl() || strpos(home_url(), 'https://') === 0;
    }
}
