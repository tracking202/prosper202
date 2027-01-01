<?php

namespace Prosper202\OrderAttribution\Capture;

use Prosper202\OrderAttribution\Touches;

defined('ABSPATH') || exit;

/** Turns an arrival into a stored touch: shared by the page itself, the script's report and the short cookie. */
final class Visit
{
    /** More ad links than a person opens in an hour. */
    const HOURLY_MAX = 30;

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
     * @return bool false when this browser has reported more visits than a person makes
     * @throws \RuntimeException when it could not be stored
     */
    public static function store(array $touch, int $at, bool $bannerSaidYes = false, string $tab = ''): bool
    {
        $known = Visitor::current();
        if ($known !== '' && count(Touches::between(array($known), time() - 3600, time(), self::HOURLY_MAX)) >= self::HOURLY_MAX) {
            return false;
        }
        Touches::store(Visitor::ensure($bannerSaidYes, $tab), $touch, $at);
        if (is_user_logged_in()) {
            Customers::linkAccount(wp_get_current_user());
        }
        return true;
    }

    /** Signed-in people who run the store: their test clicks are not customers'. */
    public static function isStaff(): bool
    {
        return (bool) apply_filters('prosper202_oa_is_staff', is_user_logged_in() && self::runsTheStore(wp_get_current_user()));
    }

    public static function runsTheStore(\WP_User $user): bool
    {
        return user_can($user, 'manage_woocommerce') || user_can($user, 'edit_posts');
    }

    /** Programs that open ad links: ad reviewers, search engines, link previews. A browser always names itself. */
    public static function isBot(string $userAgent): bool
    {
        return $userAgent === '' || preg_match('/(?<!cu)bot(?![a-z])|crawl|spider|slurp|external(hit|agent|fetcher)|facebookcatalog|mediapartners|adsbot|lighthouse|page ?speed|gtmetrix|pingdom|uptime|bingpreview|google(-| web )?preview|embedly|^whatsapp/i', $userAgent);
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
