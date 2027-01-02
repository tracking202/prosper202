<?php

namespace Prosper202\OrderAttribution\Capture;

use Prosper202\OrderAttribution\Settings;
use Prosper202\OrderAttribution\Touches;

defined('ABSPATH') || exit;

/** Turns an arrival into a stored touch: shared by the page itself, the script's report and the short cookie. */
final class Visit
{
    /** More ad links than a person opens in an hour. */
    const HOURLY_MAX = 30;
    /** More new visitors than one network address sends in an hour: an office, a school or a phone network's shared address fits. */
    const NEW_MAX = 120;
    /**
     * How many times that for an address that stands for many people: a proxy such as Cloudflare, which names theirs, but
     * anybody can invent those, or everybody, where the host passes on no public address at all.
     */
    const SHARED_TIMES = 25;
    /** How many new visitors without any address, never a week apart, say that the host passes on whatever a visitor sends. One may be a test. */
    const NO_ADDRESS = 10;

    /**
     * The touch's columns, ready to store, or null when there is nothing to record.
     *
     * @param array<string, string> $params from ClickParams::parse()
     * @return array<string, int|string>|null
     */
    public static function touch(array $params, string $referrer, string $path, string $seenBy, bool $gpc): ?array
    {
        $touch = ClickParams::read($params, $referrer, self::tidyPath($path), self::userAgent());
        if ($touch && in_array($touch['referrer_host'], self::ownHosts(), true)) {
            if ($touch['click_id'] === '') {
                // A tagged link from one page of the store to another is not an arrival, and must not replace one.
                return null;
            }
            $touch['referrer_host'] = '';
        }
        if (!$touch) {
            return null;
        }
        $touch['seen_by'] = $seenBy;
        $touch['gpc'] = $gpc ? 1 : 0;
        $touch = apply_filters('prosper202_oa_touch', $touch, $params);
        return is_array($touch) && $touch ? $touch : null;
    }

    /**
     * @return bool false when this browser, or its network address, has sent more than people do
     * @throws \RuntimeException when it could not be stored
     */
    public static function store(array $touch, int $at, bool $bannerSaidYes = false, string $tab = ''): bool
    {
        $known = Visitor::current();
        // A number we have no click of is anybody's invention, so that browser counts as a new one.
        $isKnown = $known !== '' && Touches::between(array($known), 0, time(), 1);
        if ($isKnown ? Touches::storedSince($known, time() - 3600) >= self::HOURLY_MAX : !self::mayBeNew()) {
            return false;
        }
        Touches::store(Visitor::ensure($bannerSaidYes, $tab, (string) $touch['click_id']), $touch, $at);
        if (is_user_logged_in() && !Visitor::isBeingAsked()) {
            Customers::linkAccount(wp_get_current_user());
        }
        return true;
    }

    /**
     * The number of the browser that places an order, made now when it has none, so that an ad clicked there later is
     * known to be this buyer's, on whatever device they buy next. Recorder has asked Consent::allowed() before.
     *
     * @return string '' when it gets none
     */
    public static function buyer(): string
    {
        $known = Visitor::current();
        if ($known !== '' && Visitor::own(Visitor::KNOWN) !== '' || headers_sent() || self::isStaff() || self::isBot(self::userAgent())) {
            return $known;
        }
        return $known !== '' || self::mayBeNew() ? Visitor::ensure() : '';
    }

    /**
     * Counts new visitors by network address, so that a program without cookies cannot fill the table. The address is kept
     * only as a keyed hash that is another one each hour.
     */
    private static function mayBeNew(): bool
    {
        $max = (int) apply_filters('prosper202_oa_new_visitors_max', self::NEW_MAX);
        if ($max < 1) {
            return true;
        }
        list($peer, $named, $isClaim) = self::networks();
        $many = $max * self::SHARED_TIMES;
        $counters = $peer === '' ? array('' => $many) : ($named === '' ? array($peer => $max) : array($peer . '|' . $named => $max, $peer . '|all' => $many));
        // A host's proxy that passes on a visitor's own header, and adds nothing, shows itself by those who send none.
        // There an address may be made up each time, also where the server has put it into REMOTE_ADDR. So all that are
        // named share a limit of their own. Without that sign it is far higher, or one who floods a store behind a better
        // proxy would shut out its shoppers.
        $sign = self::counter('no address');
        $without = (int) get_transient($sign);
        $isPassedOn = $without >= self::NO_ADDRESS;
        if ($peer === '') {
            set_transient($sign, min($without + 1, self::NO_ADDRESS), 7 * DAY_IN_SECONDS);
        } elseif ($isPassedOn || $isClaim) {
            $counters['named'] = $isPassedOn ? $many : $many * self::SHARED_TIMES;
        }
        $counts = array();
        foreach ($counters as $address => $most) {
            $key = self::counter(intdiv(time(), 3600) . ':' . $address);
            $counts[$key] = (int) get_transient($key) + 1;
            if ($counts[$key] > $most) {
                return false;
            }
        }
        foreach ($counts as $key => $count) {
            set_transient($key, $count, 3600 - time() % 3600);
        }
        return true;
    }

    /**
     * A mark for the network this request comes from, which only the server tells and many share: two signs of a keyed hash
     * of its larger block. '' where what it sees may be a header's word.
     */
    public static function network(): string
    {
        $peer = self::networks()[0];
        if ($peer === '' || (int) get_transient(self::counter('no address')) >= self::NO_ADDRESS) {
            return '';
        }
        return substr(hash_hmac('sha256', 'network:' . substr($peer, 0, strlen($peer) === 8 ? 6 : 12), Settings::secret()), 0, 2);
    }

    private static function counter(string $of): string
    {
        return 'prosper202_oa_new_' . substr(hash_hmac('sha256', 'address:' . $of, Settings::secret()), 0, 32);
    }

    /**
     * @return array{0: string, 1: string, 2: bool} the public address this request came from; when that one passed it on,
     *         the one it names; and whether even the first is only what a header says, as PHP itself sees a private one
     */
    private static function networks(): array
    {
        $found = array();
        $seen = self::addresses('REMOTE_ADDR');
        foreach (array_reverse(array_merge(self::addresses('HTTP_X_FORWARDED_FOR'), $seen)) as $address) {
            // The host's own proxy in front of PHP is none.
            if (self::isPublic($address)) {
                // Of an IPv6 address, the half its owner cannot choose.
                $bytes = bin2hex((string) inet_pton($address));
                $found[] = strlen($bytes) === 32 ? substr($bytes, 0, 16) : $bytes;
            }
        }
        return array($found[0] ?? '', $found[1] ?? '', !self::isPublic($seen[0] ?? ''));
    }

    private static function isPublic(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** @return string[] */
    private static function addresses(string $header): array
    {
        // A server that listens on IPv6 for both kinds writes an IPv4 address as ::ffff:81.2.3.4.
        return isset($_SERVER[$header]) ? (array) preg_replace('/^\s*(::ffff:(?=[\d.]+\s*$))?|\s+$/i', '', explode(',', sanitize_text_field(wp_unslash($_SERVER[$header])))) : array();
    }

    /** Signed-in people who run the store: their test clicks are not customers'. */
    public static function isStaff(): bool
    {
        return (bool) apply_filters('prosper202_oa_is_staff', is_user_logged_in() && self::runsTheStore(wp_get_current_user()));
    }

    public static function runsTheStore(\WP_User $user): bool
    {
        return user_can($user, 'manage_woocommerce') || user_can($user, 'edit_shop_orders') || user_can($user, 'edit_posts');
    }

    /** Programs that open ad links: ad reviewers, search engines, link previews. A browser always names itself. */
    public static function isBot(string $userAgent): bool
    {
        return $userAgent === '' || preg_match('/(?<!cu)bot(?![a-z])|crawl|spider|slurp|external(hit|agent|fetcher)|facebookcatalog|mediapartners|adsbot|lighthouse|page ?speed|gtmetrix|pingdom|uptime|bingpreview|google(-| web )?preview|embedly|^whatsapp|google(other|-[a-z])'
            . '|^(curl|wget|java|okhttp|go-http-client|apache-httpclient|libwww-perl|node-fetch|node|axios|undici|got|guzzlehttp|postmanruntime|insomnia|httpie|wordpress|ruby|php|dart|deno|bun|powershell)([\/ (]|$)|python|aiohttp|httpx|scrapy|(chatgpt|claude|perplexity|mistralai)-user/i', $userAgent);
    }

    public static function userAgent(): string
    {
        return isset($_SERVER['HTTP_USER_AGENT']) ? substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])), 0, 500) : '';
    }

    /** @return string[] */
    public static function ownHosts(): array
    {
        $asked = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : '';
        return array_values(array_filter(array_unique(array(ClickParams::host(home_url()), ClickParams::host(site_url()), ClickParams::host($asked)))));
    }

    /** One page, one path: with or without the closing slash, as the store's own links have it. */
    private static function tidyPath(string $path): string
    {
        $path = (string) preg_replace('~[?#].*$~s', '', $path);
        $bare = rtrim($path, '/');
        return $bare === '' || preg_match('~\.[a-z0-9]{2,5}$~i', $bare) ? $path : user_trailingslashit($bare);
    }
}
