<?php

declare(strict_types=1);

namespace Prosper202\Http;

/**
 * The visitor's user agent as a conversion stores it: as sent, or, where the
 * masking switch holds back for the visitor (PrivacyPurpose::Masking, as for
 * their address), reduced to the browser and system families and their major
 * versions. That tells a phone from a desktop and a browser from a script,
 * and not one phone from another: device models, builds and app versions go.
 *
 * The result is built from the lists here, never cut from what was sent, so
 * text nobody foresaw is dropped. It still reads as a browser's user agent
 * (the systems are written as Chrome's reduced one writes them), which the
 * ad platforms' matching asks for.
 */
final class StoredUserAgent
{
    /** What the first bracket names => what is kept; {v} is the system's major version. */
    private const SYSTEMS = [
        '/\b(iPhone|iPod|iPad)\b.*?\bOS (?<v>\d{1,3})(?!\d)/' => '$1; CPU iPhone OS {v} like Mac OS X',
        '/\bAndroid (?<v>\d{1,3})(?!\d)/' => 'Linux; Android {v}; K',
        '/\bAndroid\b/' => 'Linux; Android; K',
        '/\bWindows NT\b/' => 'Windows NT 10.0; Win64; x64',
        '/\bMacintosh\b/' => 'Macintosh; Intel Mac OS X 10_15_7',
        '/\bCrOS\b/' => 'X11; CrOS x86_64 14541.0.0',
        '/\b(?:Linux|X11)\b/' => 'X11; Linux x86_64',
        '/\bcompatible; ([A-Za-z-]{1,32})\/(?<v>\d{1,4})(?!\d)/' => 'compatible; $1/{v}',
    ];
    private const PRODUCTS = '/(?<![A-Za-z])(AppleWebKit|Gecko|Version|Chrome|CriOS|Firefox|FxiOS|Edg|EdgA|EdgiOS|OPR|SamsungBrowser|Mobile|Safari)'
        . '(?:\/(\d{1,4})(?!\d))?(?![A-Za-z])/';

    private function __construct()
    {
    }

    /** @param array<string, mixed> $server normally $_SERVER */
    public static function fromServer(array $server, bool $masked): string
    {
        $agent = $server['HTTP_USER_AGENT'] ?? '';
        if (!is_string($agent)) {
            return '';
        }

        return $masked ? self::reduce($agent) : $agent;
    }

    public static function reduce(string $agent): string
    {
        $agent = substr($agent, 0, 2048);
        if (!str_starts_with($agent, 'Mozilla/')) {
            // A script or a network's server: its product and major version.
            return preg_match('/\A([A-Za-z][A-Za-z-]{0,31})\/(\d{1,4})(?!\d)/', $agent, $m) === 1 ? "$m[1]/$m[2]" : '';
        }
        $parts = ['Mozilla/5.0'];
        $bracket = preg_match('/\(([^()]*)/', $agent, $m) === 1 ? $m[1] : '';
        foreach (self::SYSTEMS as $pattern => $kept) {
            if (preg_match($pattern, $bracket, $m) === 1) {
                $parts[] = '(' . strtr($kept, ['$1' => $m[1] ?? '', '{v}' => $m['v'] ?? '']) . ')';
                break;
            }
        }
        $products = (string) preg_replace('/\([^()]*\)/', ' ', $agent);
        preg_match_all(self::PRODUCTS, $products, $found, PREG_SET_ORDER);
        foreach ($found as $product) {
            // Mobile/15E148 names a build: the word is what matters.
            $version = $product[1] === 'Mobile' ? '' : ($product[2] ?? '');
            $parts[$product[1]] ??= $product[1] . ($version === '' ? '' : '/' . $version);
        }

        return implode(' ', $parts);
    }
}
