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
    /**
     * Tells the script, which cannot read the cookie above, that there is something to forget. 'yes' when a banner's own
     * yes was read, 'asked' when the script found a banner in this browser that waits for an answer, else 'set'.
     */
    const KNOWN = 'prosper202_known';
    /**
     * Written here alone, as Safari keeps what a script wrote for a week only. It tells the script that there is something
     * to forget, and by a number made of its id which click was stored last, so that the next page need not report it.
     */
    const MARK = 'prosper202_mark';
    /** Set by the script: a click the store has not confirmed yet, or at the checkout only that the buyer may be remembered. */
    const CLICK = 'prosper202_click';

    /** The longest browsers keep a cookie. */
    const KEEP_SECONDS = 400 * 86400;
    /** How long a click may wait, in a page or in the short cookie, before it is recorded. */
    const HELD_SECONDS = 7 * 86400;
    /** How long one may travel sealed from page to page. */
    const SEALED_SECONDS = 86400;
    /** What is sealed, so that a link with it stays under about 1 KB. */
    const SEALED_MAX = 630;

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

    /** Whether a banner in this browser waits for an answer, as its own script found. Nothing new may be kept of it then. */
    public static function isBeingAsked(): bool
    {
        return self::own(self::KNOWN) === 'asked';
    }

    /** Whether this browser has been recorded, or its own script found that it may be: the short cookie, with a click or without. */
    public static function wasRecorded(): bool
    {
        return self::current() !== '' && self::own(self::KNOWN) !== '' || self::packet() !== null;
    }

    /**
     * @param string $tab a number the script shares between tabs opened at once. Both arrive without a cookie; the same
     *                    number makes them one visitor, where two would leave the browser holding only the last.
     * @param string $clickId of the click that is being stored
     */
    public static function ensure(bool $bannerSaidYes = false, string $tab = '', string $clickId = ''): string
    {
        $pending = self::packet();
        $visitor = self::current();
        if ($visitor === '') {
            $tab = $tab !== '' ? $tab : ($pending['tab'] ?? '');
            $visitor = $tab !== '' ? substr(hash_hmac('sha256', 'visitor:' . $tab, Settings::secret()), 0, 32) : bin2hex(random_bytes(16));
        }
        $said = $bannerSaidYes || Consent::answered() ? 'yes' : (self::isBeingAsked() ? 'asked' : 'set');
        self::send(self::COOKIE, $visitor, time() + self::KEEP_SECONDS, true);
        self::send(self::KNOWN, $said, time() + self::KEEP_SECONDS, false);
        $mark = self::own(self::MARK);
        self::send(self::MARK, $clickId !== '' ? self::mark($clickId) : (preg_match('/^\d{1,10}$/D', $mark) ? $mark : '0'), time() + self::KEEP_SECONDS, false);
        return $visitor;
    }

    /** The number the script's sum() makes too. In floats, since not every server counts this far in whole numbers. */
    public static function mark(string $clickId): string
    {
        $all = 7.0;
        for ($i = 0; $i < strlen($clickId); $i++) {
            $all = fmod($all * 31 + ord($clickId[$i]), 4294967296.0);
        }
        return sprintf('%.0f', $all);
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
        foreach (array(self::COOKIE, self::KNOWN, self::MARK, self::CLICK) as $name) {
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
        if (!Consent::mayTakeOver()) {
            return null; // It waits in the browser for the answer.
        }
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
        $text = self::own(self::CLICK);
        return $text === '' || strlen($text) > 4096 ? null : self::open($text);
    }

    /**
     * Reads the one form a click travels in, whether posted or in the short cookie: our own fields, then the page's
     * query string untouched, or both sealed by seal().
     *
     * @return array{params: array<string, string>, path: string, referrer: string, at: int, tab: string, consent: string, zone: string, isKept: bool, gpc: bool}|null
     *         null when it holds no usable time, or one older than a click may wait
     */
    public static function open(string $text): ?array
    {
        $sealed = self::field($text, 'sealed');
        $click = $sealed === '' ? $text : self::unseal($sealed);
        $at = self::field($click, 'at');
        if (!preg_match('/^\d{9,11}$/D', $at)) {
            return null;
        }
        // A report also says what time it is by the browser's clock, so a wrong clock does not matter. A cookie cannot,
        // and what is sealed has the store's own time.
        $now = $sealed === '' ? self::field($text, 'now') : '';
        $waited = max(0, (preg_match('/^\d{9,11}$/D', $now) ? (int) $now : time()) - (int) $at);
        if ($waited > ($sealed === '' ? self::HELD_SECONDS : self::SEALED_SECONDS)) {
            return null;
        }
        $tab = self::field($text, 'tab');
        return array(
            'params' => ClickParams::parse($click),
            'path' => self::field($click, 'path'),
            'referrer' => self::field($click, 'ref'),
            'at' => time() - $waited,
            'tab' => preg_match('/^[0-9a-f]{32}$/D', $tab) ? $tab : '',
            'consent' => self::field($text, 'consent'),
            'zone' => self::field($text, 'zone'),
            'isKept' => self::field($text, 'kept') === '1',
            'gpc' => self::field($text, 'gpc') === '1',
        );
    }

    /** One of our own fields. Not parse_str(), which warns about a text with very many. */
    public static function field(string $text, string $name): string
    {
        return preg_match('/(?:^|&)prosper202_' . $name . '=([^&]*)/', $text, $found) ? urldecode($found[1]) : '';
    }

    /**
     * The same form, encrypted for this store alone, to go from page to page after a link's #: a site that such a link
     * redirects to gets it too. Nothing is stored, and the browser carries it unread.
     *
     * @param array<string, string> $params from ClickParams::parse()
     */
    public static function seal(array $params, string $path, string $referrer, int $at): string
    {
        $text = 'prosper202_at=' . $at;
        // The click ids first, and only what fits whole. An address's own escapes are not escaped again.
        $fields = array_intersect_key($params, ClickParams::CLICK_IDS) + $params
            + array('prosper202_path' => $path, 'prosper202_ref' => ClickParams::host($referrer));
        foreach ($fields as $name => $value) {
            $pair = '&' . $name . '=' . ($name === 'prosper202_path' ? strtr(rawurlencode($value), array('%25' => '%', '%2F' => '/')) : rawurlencode($value));
            $text .= strlen($text . $pair) <= self::SEALED_MAX ? $pair : '';
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- encrypted bytes, for an address.
        return rtrim(strtr(base64_encode($nonce . sodium_crypto_secretbox($text, $nonce, self::sealKey())), '+/', '-_'), '=');
    }

    /** What seal() was given, or '' when this store did not seal it. */
    private static function unseal(string $sealed): string
    {
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- as above.
        $bytes = base64_decode(strtr($sealed, '-_', '+/'), true);
        if ($bytes === false || strlen($bytes) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return '';
        }
        $text = sodium_crypto_secretbox_open(substr($bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::sealKey());
        return $text === false ? '' : $text;
    }

    /** PHP has sodium, or WordPress brings its own copy. */
    private static function sealKey(): string
    {
        return hash_hmac('sha256', 'a click between pages', Settings::secret(), true);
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
