<?php

declare(strict_types=1);

namespace Prosper202\Click;

/**
 * What a click's own HTTP request said about the software that sent it
 * (202_click_request_flags), kept so bot rules can be measured against past
 * clicks before any of them decides one. Nothing here is a verdict, and no
 * header is kept whole: fetch metadata and the platform hint as codes, flags
 * for the rest, the Chrome major version the User-Agent header names, and an
 * Android app's package name from X-Requested-With.
 *
 * Browsers send fetch metadata and client hints only over HTTPS, so their
 * absence means something only where HTTPS is set. Behind a proxy that ends
 * the connection, the HTTP version is the proxy's.
 */
final readonly class RequestHeaderFlags
{
    public const ENTRY_DIRECT_LINK = 1;
    public const ENTRY_REDIRECTOR = 2;
    public const ENTRY_LANDING_SIMPLE = 3;
    public const ENTRY_LANDING_ADVANCED = 4;
    /**
     * pt.php's Google Ads tracking template (parallel tracking), whose
     * background request recorded the click through a landing page's
     * recorder. The page's script that later takes the click writes no
     * row, so the headers stay the template's. A template for a tracker
     * with no landing page sends its caller to dl.php, which records an
     * ENTRY_DIRECT_LINK with nothing to tell the two apart.
     */
    public const ENTRY_PARALLEL_TEMPLATE = 5;

    public const HTTPS = 1;
    /** Sec-Fetch-User: ?1, a navigation the user started. */
    public const FETCH_USER = 2;
    /** Sec-CH-UA was sent. */
    public const CH_UA = 4;
    /** Sec-CH-UA lists the Chromium brand. */
    public const CH_UA_CHROMIUM = 8;
    /** Sec-CH-UA-Mobile was sent. */
    public const CH_UA_MOBILE_SENT = 16;
    /** Sec-CH-UA-Mobile: ?1. */
    public const CH_UA_MOBILE = 32;
    public const ACCEPT_LANGUAGE = 64;
    /** X-Requested-With: XMLHttpRequest, a script's request rather than an app's. */
    public const REQUESTED_WITH_XHR = 128;
    /** X-Requested-With held something that is neither XMLHttpRequest nor a package name. */
    public const REQUESTED_WITH_OTHER = 256;

    /** A value a header may hold that none of its codes names. */
    public const OTHER = 255;

    private const FETCH_DEST = [
        'document' => 1, 'iframe' => 2, 'frame' => 3, 'script' => 4, 'image' => 5, 'empty' => 6,
    ];
    private const FETCH_MODE = [
        'navigate' => 1, 'no-cors' => 2, 'cors' => 3, 'same-origin' => 4, 'websocket' => 5,
    ];
    private const FETCH_SITE = [
        'none' => 1, 'same-origin' => 2, 'same-site' => 3, 'cross-site' => 4,
    ];
    /** Sec-CH-UA-Platform, unquoted; '' is the hint's "Unknown". */
    private const PLATFORM = [
        'windows' => 1, 'macos' => 2, 'linux' => 3, 'android' => 4, 'ios' => 5, 'chrome os' => 6,
        'chromeos' => 6, 'fuchsia' => 7, 'unknown' => 8, '' => 8,
    ];
    private const HTTP_VERSION = [
        'HTTP/1.0' => 10, 'HTTP/1.1' => 11, 'HTTP/2' => 20, 'HTTP/2.0' => 20, 'HTTP/3' => 30, 'HTTP/3.0' => 30,
    ];

    /** Each segment of an Android application ID starts with a letter. */
    private const PACKAGE = '/\A[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z][A-Za-z0-9_]*)+\z/';
    public const PACKAGE_CHARS = 128;

    private function __construct(
        public int $entry,
        public int $httpVersion,
        public int $fetchDest,
        public int $fetchMode,
        public int $fetchSite,
        public int $chPlatform,
        public int $chromeMajor,
        public int $flags,
        public ?string $requestedWith,
    ) {
    }

    /** This request's ($_SERVER), recorded by the entry point $entry. */
    public static function forRequest(int $entry): self
    {
        return self::fromServer($_SERVER, $entry, \Prosper202\Identity\RequestSignals::requestIsHttps($_SERVER));
    }

    /** @param array<array-key, mixed> $server */
    public static function fromServer(array $server, int $entry, bool $https): self
    {
        if ($entry < self::ENTRY_DIRECT_LINK || $entry > self::ENTRY_PARALLEL_TEMPLATE) {
            throw new \InvalidArgumentException("No click entry point is numbered $entry");
        }
        $header = static fn (string $key): ?string => is_string($server[$key] ?? null) ? trim($server[$key]) : null;

        $flags = $https ? self::HTTPS : 0;
        if ($header('HTTP_SEC_FETCH_USER') === '?1') {
            $flags |= self::FETCH_USER;
        }
        $chUa = $header('HTTP_SEC_CH_UA');
        if ($chUa !== null) {
            $flags |= self::CH_UA;
            // A brand starts a list item. Quoted parameter values follow an equals sign.
            if (preg_match('/(?:\A|,)[ \t]*"Chromium"[ \t]*(?=;|,|\z)/i', $chUa) === 1) {
                $flags |= self::CH_UA_CHROMIUM;
            }
        }
        $mobile = $header('HTTP_SEC_CH_UA_MOBILE');
        if ($mobile !== null) {
            $flags |= self::CH_UA_MOBILE_SENT;
            if ($mobile === '?1') {
                $flags |= self::CH_UA_MOBILE;
            }
        }
        if ($header('HTTP_ACCEPT_LANGUAGE') !== null && $header('HTTP_ACCEPT_LANGUAGE') !== '') {
            $flags |= self::ACCEPT_LANGUAGE;
        }

        $requestedWith = null;
        $with = $header('HTTP_X_REQUESTED_WITH');
        if ($with !== null && $with !== '') {
            if (strcasecmp($with, 'XMLHttpRequest') === 0) {
                $flags |= self::REQUESTED_WITH_XHR;
            } elseif (strlen($with) <= self::PACKAGE_CHARS && preg_match(self::PACKAGE, $with) === 1) {
                $requestedWith = $with;
            } else {
                $flags |= self::REQUESTED_WITH_OTHER;
            }
        }

        $platform = $header('HTTP_SEC_CH_UA_PLATFORM');

        return new self(
            entry: $entry,
            httpVersion: self::HTTP_VERSION[strtoupper((string) $header('SERVER_PROTOCOL'))] ?? 0,
            fetchDest: self::code(self::FETCH_DEST, $header('HTTP_SEC_FETCH_DEST')),
            fetchMode: self::code(self::FETCH_MODE, $header('HTTP_SEC_FETCH_MODE')),
            fetchSite: self::code(self::FETCH_SITE, $header('HTTP_SEC_FETCH_SITE')),
            chPlatform: self::code(self::PLATFORM, $platform === null ? null : trim($platform, '"')),
            chromeMajor: self::chromeMajor((string) $header('HTTP_USER_AGENT')),
            flags: $flags,
            requestedWith: $requestedWith,
        );
    }

    public function has(int $flag): bool
    {
        return ($this->flags & $flag) === $flag;
    }

    /**
     * The Chrome major version a Chromium browser's User-Agent names, 0 for
     * any other: Chrome on iOS says CriOS and is WebKit, which sends no hints.
     */
    private static function chromeMajor(string $userAgent): int
    {
        if (preg_match('/\bChrom(?:e|ium)\/(\d{1,4})\./', $userAgent, $m) !== 1) {
            return 0;
        }

        return (int) $m[1];
    }

    /** @param array<string, int> $codes 0 when the header was not sent, OTHER for a value no code names */
    private static function code(array $codes, ?string $value): int
    {
        if ($value === null) {
            return 0;
        }

        return $codes[strtolower($value)] ?? self::OTHER;
    }
}
