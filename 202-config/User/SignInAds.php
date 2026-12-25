<?php

declare(strict_types=1);

namespace Prosper202\User;

/**
 * What the wallpaper service's answer (getWallpaper()) may put on a page
 * reached before a login: the wallpaper behind it, and the sign-in page's
 * banner. The service is remote, so an address counts only on the hosts it
 * serves from, in characters that mean nothing in an attribute or a CSS
 * url(); anything else reads as no ad. The caller still escapes.
 */
final class SignInAds
{
    private const DOMAINS = ['prosper202.com', 'tracking202.com'];

    /** Where the wallpaper's image is, besides DOMAINS. */
    private const WALLPAPER_HOSTS = ['dp5k1x6z3k332.cloudfront.net', 'tracking202-static.s3.amazonaws.com'];

    private const ALT_LENGTH = 125;

    /**
     * @param array<mixed> $answer
     * @return array{img: string, url: string}|null
     */
    public static function wallpaper(array $answer): ?array
    {
        $img = $answer['wallpaperImg'] ?? null;
        $url = $answer['wallpaperUrl'] ?? null;

        // The service's original answer links over http.
        return self::isOurs($img, ['https'], self::WALLPAPER_HOSTS) && self::isOurs($url, ['https', 'http'])
            ? ['img' => $img, 'url' => $url] : null;
    }

    /**
     * @param array<mixed> $answer
     * @return array{img: string, url: string, alt: string}|null null when no
     *         banner is live, from a service older than banners, and when any
     *         part of it is not what a banner may hold
     */
    public static function banner(array $answer): ?array
    {
        $banner = $answer['banner'] ?? null;
        if (!is_array($banner) || !is_string($banner['alt'] ?? null) || !mb_check_encoding($banner['alt'], 'UTF-8')) {
            return null;
        }
        $img = $banner['img'] ?? null;
        $url = $banner['url'] ?? null;
        if (!self::isOurs($img, ['https']) || !self::isOurs($url, ['https'])) {
            return null;
        }
        $alt = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $banner['alt']));

        return ['img' => $img, 'url' => $url, 'alt' => mb_substr($alt === '' ? 'Ad' : $alt, 0, self::ALT_LENGTH, 'UTF-8')];
    }

    /**
     * Whether $url is an address on one of DOMAINS, or on one of $hosts:
     * no user name, no port, no character that could end what holds it.
     *
     * @param list<string> $schemes
     * @param list<string> $hosts
     * @phpstan-assert-if-true string $url
     */
    private static function isOurs(mixed $url, array $schemes, array $hosts = []): bool
    {
        if (!is_string($url)
            || preg_match('~\A([a-z]+)://([a-z0-9.-]+)(?:[/?][A-Za-z0-9/?&=%._\~+:,;@!$*#-]*)?\z~', $url, $m) !== 1
            || !in_array($m[1], $schemes, true)) {
            return false;
        }

        $domain = implode('.', array_slice(explode('.', $m[2]), -2));

        return in_array($domain, self::DOMAINS, true) || in_array($m[2], $hosts, true);
    }
}
