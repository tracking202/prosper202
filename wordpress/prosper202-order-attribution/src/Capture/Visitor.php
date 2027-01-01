<?php

namespace Prosper202\OrderAttribution\Capture;

use Prosper202\OrderAttribution\DatabaseError;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Settings;

defined('ABSPATH') || exit;

/** This browser's random number, and the cookies that hold it. */
final class Visitor
{
    const COOKIE = 'prosper202_visitor';
    /** Tells the script, which cannot read the cookie above, that there is something to forget. 'yes' when a banner's own yes was read, else 'set'. */
    const KNOWN = 'prosper202_known';
    /** Set by the script: a click the store has not confirmed yet. */
    const CLICK = 'prosper202_click';

    /** The longest browsers keep a cookie. */
    const KEEP_SECONDS = 400 * 86400;
    /** How long a click may wait, in a page or in the short cookie, before it is recorded. */
    const HELD_SECONDS = 7 * 86400;

    /** What the name of each cookie ends with. The sites of a network share their cookies, and a yes to one is no yes to another. */
    public static function suffix(): string
    {
        return is_multisite() ? '_' . get_current_blog_id() : '';
    }

    public static function current(): string
    {
        $value = self::own(self::COOKIE);
        return preg_match('/^[0-9a-f]{32}$/D', $value) ? $value : '';
    }

    /** Whether this browser's own yes to a banner was read, here or by the script. Having been recorded is not a yes. */
    public static function saidYes(): bool
    {
        return self::own(self::KNOWN) === 'yes' || (self::packet()['consent'] ?? '') === 'yes';
    }

    /** Whether a click of this browser was recorded, or is held because its own script found that nobody asks. */
    public static function wasRecorded(): bool
    {
        return self::current() !== '' && self::own(self::KNOWN) !== '' || self::packet() !== null;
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
        $said = $bannerSaidYes || Consent::answered();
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
            if (self::own($name) !== '') {
                self::send($name, '', 1, $name === self::COOKIE);
                unset($_COOKIE[$name . self::suffix()]);
            }
        }
        if ($visitor !== '') {
            do_action('prosper202_oa_browser_forgotten', $visitor);
        }
    }

    /**
     * A click the script could not hand over. Reading it also asks the browser to drop the short cookie.
     *
     * @return array{touch: array<string, int|string>, at: int}|null
     */
    public static function pending(): ?array
    {
        $held = self::held();
        self::letGo();
        return $held;
    }

    /** The same, left in the browser. */
    public static function held(): ?array
    {
        $packet = self::packet();
        $touch = $packet ? Visit::touch($packet['params'], $packet['referrer'], $packet['path'], 'cookie', $packet['gpc']) : null;
        return $touch ? array('touch' => $touch, 'at' => $packet['at']) : null;
    }

    /** Asks the browser to drop the short cookie. */
    public static function letGo(): void
    {
        if (self::own(self::CLICK) !== '') {
            self::send(self::CLICK, '', 1, false);
        }
    }

    /** What the script's short cookie holds, or null. */
    public static function packet(): ?array
    {
        $value = self::own(self::CLICK);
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

    /**
     * The same form as the script puts after a link's #, for a redirect that would lose the click.
     *
     * @param array<string, string> $params from ClickParams::parse()
     */
    public static function pack(array $params, string $path, string $referrer, int $at): string
    {
        $text = 'prosper202_at=' . $at . '&prosper202_path=' . rawurlencode(substr($path, 0, 300)) . '&prosper202_ref=' . rawurlencode(ClickParams::host($referrer));
        // The click ids first, should it grow too long for a link.
        foreach (array_intersect_key($params, ClickParams::CLICK_IDS) + $params as $name => $value) {
            $pair = '&' . $name . '=' . rawurlencode($value);
            $text .= strlen($text . $pair) < 2700 ? $pair : '';
        }
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a query string, which a fragment cannot hold as it is.
        return rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
    }

    /** One of this plugin's own cookies. */
    public static function own(string $name): string
    {
        return self::cookie($name . self::suffix());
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
            throw DatabaseError::after('reading what to forget');
        }
        return array_map('intval', $found);
    }

    private static function change(string $sql): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared by the callers above.
        if ($wpdb->query($sql) === false) {
            throw DatabaseError::after('forgetting a browser');
        }
    }

    private static function send(string $name, string $value, int $expires, bool $hidden): void
    {
        $name .= self::suffix();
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
