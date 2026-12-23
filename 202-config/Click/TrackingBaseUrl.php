<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Http\RequestHost;

/**
 * The base every tracking link, pixel and landing-page snippet this install
 * hands out starts with: `scheme://host[:port]/<install path>/`.
 *
 * The host is the stored tracking domain (the caller's for a link handed
 * back, the owner's for a URL sent on), or with none the host the request
 * arrived at (domainForResponse(); it was this server's own name and port)
 * or the server's own name (build()), and the path is where the install sits
 * under the document root. The API built its own from the caller's
 * preference and nothing else, so on a fresh install (an empty domain)
 * every tracking URL was a 404, a host-only domain — the form Personal
 * settings stores — gave a link with no scheme, and an install in a
 * subdirectory lost the directory. This is the pages' rule, in a form the
 * API can call: no globals, the server values passed in.
 *
 * The scheme is https unless the install says it is http-only: a domain
 * stored with a scheme keeps it (storedScheme()), and otherwise the scheme
 * the request arrived on is used — the install's own URL, which whoever
 * asked has just reached it on. The pages and the API build on
 * buildForResponse() alike (p202TrackingBaseForResponse(),
 * TrackingBaseLookup), and HandBuiltLinkSchemeTest refuses a link built on
 * a scheme chosen anywhere else.
 *
 * forRequest() and requestUrl() are the other base: this install on the
 * origin the request itself arrived at, for the URLs a response points
 * back at its own host with — the cloaked redirects (cl.php, lpc.php), the
 * tracking202outbound cookie record_simple.php hands the landing page, the
 * outbound and cloaking URLs stored with a click, the error log's script
 * URL. Those were written 'http://' . $_SERVER['SERVER_NAME'] . …, which
 * dropped the port (SERVER_NAME has none), so on an install served from a
 * non-default port every one of them pointed at port 80; forced http on an
 * HTTPS install; took nginx's configured name instead of the host the
 * browser asked for; and, in dl.php and lp.php, left out the install
 * directory. RequestHostSourceTest refuses any other reader of the Host
 * header or the server name.
 *
 * The host is the Host header, validated (RequestHost); when it is not a
 * host, the server's own name, as build() falls back to it. The scheme is
 * p202_request_is_https(), the answer the session cookie's Secure flag and
 * build() already take, which believes X-Forwarded-Proto from a proxy
 * listed in P202_TRUSTED_PROXIES: an install behind a TLS-terminating proxy
 * or CDN sees plain HTTP, and not believing the proxy would hand every HTTPS
 * visitor an http:// redirect. Behind a proxy nobody listed the scheme is
 * the web server's own (the Docker image maps the proxy's header to HTTPS
 * itself). The host is never taken from a forwarded header (no
 * X-Forwarded-Host).
 *
 * The path is the configured one (configuredPath(): path mode, the install
 * served at brand.com/t/ by the brand's own web server or CDN), or with none
 * the install's directory under the document root. Every root-absolute URL
 * starts with it, get_absolute_url()'s included. A proxy may pass the prefix
 * through or strip it: what a request asks for is read by pathInInstall(),
 * and the URL a browser sees is written by requestTarget(), which take both.
 * No forwarded header names it (no X-Forwarded-Prefix).
 */
final class TrackingBaseUrl
{
    /** The environment variable that names the base path; it wins over PATH_FILE. */
    public const PATH_ENV = 'P202_BASE_PATH';

    /** The file the install wizard keeps the base path in, under 202-config/. */
    public const PATH_FILE = 'base-path.php';

    private const PATH_MAX = 200;

    /** @var array<string, array{path: ?string, problem: ?string}> what each raw setting was read as */
    private static array $configured = [];

    private function __construct()
    {
    }

    /**
     * A base path as it is written into URLs: '/' for the root of the
     * domain, else one slash at each end.
     *
     * @throws \InvalidArgumentException naming what is wrong with it
     */
    public static function parsePath(string $value): string
    {
        $trimmed = trim(trim($value), '/');
        if ($trimmed === '') {
            return '/';
        }
        if (strlen($trimmed) > self::PATH_MAX) {
            throw new \InvalidArgumentException('The base path may be at most ' . self::PATH_MAX . ' characters.');
        }
        $segments = explode('/', $trimmed);
        foreach ($segments as $segment) {
            if (preg_match('/^[A-Za-z0-9_~-][A-Za-z0-9._~-]*$/D', $segment) !== 1) {
                throw new \InvalidArgumentException('The base path must be a path such as /t/: letters, digits,'
                    . ' ".", "_", "~" and "-" between single slashes, and no part may start with a dot.');
            }
        }
        // `/api/v3/…` with the prefix stripped would read as the prefix passed through.
        if (preg_match('/^(?:api|tracking202|202-.*|index\.php|vendor)$/Di', $segments[0]) === 1) {
            throw new \InvalidArgumentException('The base path may not start with /' . $segments[0]
                . '/: Prosper202 has a directory of its own by that name. Choose another, such as /t/.');
        }

        return '/' . $trimmed . '/';
    }

    /**
     * The base path this install is configured to be served at, or null when
     * none is. One that cannot be read is null too, and said (pathProblem()):
     * the links are then what they were before it was set.
     */
    public static function configuredPath(): ?string
    {
        return self::pathSetting()['path'];
    }

    /** Why the configured base path is not used, for Settings; null when nothing is wrong. */
    public static function pathProblem(): ?string
    {
        return self::pathSetting()['problem'];
    }

    /** What Settings says about where the install is served. */
    public static function pathSummary(): string
    {
        $problem = self::pathProblem();
        if ($problem !== null) {
            return $problem;
        }
        $path = self::configuredPath();
        if ($path === null) {
            return 'No base path is set: links use the directory the web server serves Prosper202 from';
        }

        return $path . ' (set in ' . (self::pathIsFromEnvironment() ? self::PATH_ENV : '202-config/' . self::PATH_FILE) . ')';
    }

    /** Whether the environment decides the path, so that saving PATH_FILE changes nothing. */
    public static function pathIsFromEnvironment(): bool
    {
        $env = getenv(self::PATH_ENV);

        // PHP-FPM and compose hand an unset variable on as an empty one.
        return is_string($env) && trim($env) !== '';
    }

    /** @return array{path: ?string, problem: ?string} */
    private static function pathSetting(): array
    {
        $file = dirname(__DIR__) . '/' . self::PATH_FILE;
        if (self::pathIsFromEnvironment()) {
            $source = self::PATH_ENV;
            $raw = trim((string) getenv(self::PATH_ENV));
        } else {
            $source = $file;
            $raw = null;
        }
        $key = $source . "\0" . $raw;
        if (isset(self::$configured[$key])) {
            return self::$configured[$key];
        }
        $answer = ['path' => null, 'problem' => null];
        try {
            if ($raw === null && is_file($file)) {
                $raw = include $file;
                if (!is_string($raw)) {
                    throw new \InvalidArgumentException('The file must return the path as text.');
                }
            }
            $answer['path'] = $raw === null ? null : self::parsePath($raw);
        } catch (\InvalidArgumentException | \ParseError $e) {
            $answer['problem'] = 'The base path in ' . $source . ' is not used: ' . $e->getMessage();
            // Not once per click: the pages, the API and cron say it.
            if (!defined('P202_CLICK_PATH')) {
                error_log('Prosper202: ' . $answer['problem']);
            }
        }

        return self::$configured[$key] = $answer;
    }

    /**
     * Keep $path in PATH_FILE, in one rename. False when it cannot be written.
     *
     * @throws \InvalidArgumentException when it is no base path
     */
    public static function savePath(string $path, ?string $configDir = null): bool
    {
        $content = "<?php\n// Where Prosper202 is served on its domain; " . self::PATH_ENV
            . " in the environment overrides it.\nreturn " . var_export(self::parsePath($path), true) . ";\n";
        $file = ($configDir ?? dirname(__DIR__)) . '/' . self::PATH_FILE;
        $temp = $file . '.' . bin2hex(random_bytes(8)) . '.tmp.php';
        if (@file_put_contents($temp, $content) !== strlen($content) || !@rename($temp, $file)) {
            @unlink($temp);

            return false;
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        self::$configured = [];

        return true;
    }

    /** Drop PATH_FILE, so the web server's own directory decides again. False when it is still there. */
    public static function forgetPath(?string $configDir = null): bool
    {
        $file = ($configDir ?? dirname(__DIR__)) . '/' . self::PATH_FILE;
        if (is_file($file) && !@unlink($file)) {
            return false;
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        self::$configured = [];

        return true;
    }

    /** The Path of a cookie only this install's own pages read (the sign-in's). */
    public static function cookiePath(): string
    {
        return self::configuredPath() ?? '/';
    }

    /**
     * What the request asks for, from the install's own root: `/api/v3/…`
     * whether it arrived as that (a proxy that strips the prefix), as
     * `/t/api/v3/…` (one that passes it through) or under the install's
     * directory. The query string is kept.
     *
     * @param array<string, mixed> $server normally $_SERVER
     */
    public static function pathInInstall(array $server, ?string $installRoot = null): string
    {
        $target = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '';
        foreach ([self::configuredPath() ?? '/', self::directoryPath($server, $installRoot ?? dirname(__DIR__, 2))] as $prefix) {
            if ($prefix !== '/' && self::isUnder($target, $prefix)) {
                return '/' . ltrim(substr($target, strlen(rtrim($prefix, '/'))), '/');
            }
        }

        return $target;
    }

    /**
     * The request's path and query as the browser sees them: with the
     * configured base path in front when a proxy stripped it.
     *
     * @param array<string, mixed> $server normally $_SERVER
     */
    public static function requestTarget(array $server, ?string $installRoot = null): string
    {
        $target = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '';
        if (!str_starts_with($target, '/')) {
            return '/';
        }
        $configured = self::configuredPath();
        if ($configured === null || $configured === '/' || self::isUnder($target, $configured)) {
            return $target;
        }

        return rtrim($configured, '/') . self::pathInInstall($server, $installRoot);
    }

    /**
     * The path this request's own listener serves the install at, for a call
     * straight back to it: a proxy that strips the prefix is not in between.
     *
     * @param array<string, mixed> $server normally $_SERVER
     */
    public static function listenerPath(array $server, string $installRoot): string
    {
        $target = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '';
        $configured = self::configuredPath();

        return $configured !== null && $configured !== '/' && self::isUnder($target, $configured)
            ? $configured
            : self::directoryPath($server, $installRoot);
    }

    /** Whether a request target is $prefix (`/t/`) or below it; `/t?x` is, `/tx` is not. */
    private static function isUnder(string $target, string $prefix): bool
    {
        $bare = rtrim($prefix, '/');

        return str_starts_with($target, $bare)
            && in_array(substr($target, strlen($bare), 1), ['', '/', '?'], true);
    }

    /**
     * @param string $storedDomain user 1's user_tracking_domain, as stored
     * @param array<string, mixed> $server normally $_SERVER
     * @param string $installRoot the install's directory on disk
     */
    public static function build(string $storedDomain, array $server, string $installRoot): string
    {
        $host = TrackingDomain::normalize($storedDomain);
        if ($host === '') {
            $host = self::serverHost($server);
        }
        $scheme = self::storedScheme($storedDomain);
        if ($scheme === null) {
            require_once dirname(__DIR__) . '/request-https.php';
            $scheme = p202_request_is_https($server) ? 'https' : 'http';
        }

        return $scheme . '://' . $host . self::installPath($server, $installRoot);
    }

    /** The scheme a tracking domain was saved with, `http` or `https`; null when it was saved without one. */
    public static function storedScheme(string $storedDomain): ?string
    {
        return preg_match('#^\s*(https?)://#i', $storedDomain, $m) === 1 ? strtolower($m[1]) : null;
    }

    /**
     * The scheme buildForResponse() takes from the stored domain, or null
     * when it takes the request's: a domain with no host in it is not used
     * at all, its scheme included.
     *
     * @param string $storedDomain the account's user_tracking_domain, as stored
     */
    public static function storedSchemeForResponse(string $storedDomain): ?string
    {
        return TrackingDomain::normalize($storedDomain) === '' ? null : self::storedScheme($storedDomain);
    }

    /**
     * The tracking domain of a URL handed back to the requester, `host[:port]`:
     * the stored domain when there is one, otherwise the host this request
     * arrived at (requestHost()).
     *
     * getTrackingDomain() fell back to the server's own name and port, which
     * is the address the web server listens on, not the one a browser
     * reaches: behind a reverse proxy or a Docker port mapping the links,
     * snippets and postback URLs on every page carried the internal port
     * (http://example.com:8080/… when the site answers on 443, or
     * http://localhost/… when the container's 80 is published on 8080) —
     * measured, the API's tracker URL and the setup pages all named
     * 127.0.0.1:8128 for a request that came in as proxy.example:9443. The
     * Host header is the address the requester used, so in the requester's
     * own response it is the one that works, and a forged one misleads only
     * the forger (CLAUDE.md #16). Anything sent to someone else — an email,
     * the hosted service, the server calling itself — takes the stored
     * domain instead (p202TrackingBaseUrl(), PasswordResetLink).
     *
     * @param string $storedDomain user 1's user_tracking_domain, as stored
     * @param array<string, mixed> $server normally $_SERVER
     */
    public static function domainForResponse(string $storedDomain, array $server): string
    {
        $stored = TrackingDomain::normalize($storedDomain);

        return $stored !== '' ? $stored : self::requestHost($server);
    }

    /**
     * build() for a URL handed back to the requester: with no stored domain,
     * this install on the request's own origin (forRequest()) rather than on
     * the server's name and port (domainForResponse() says why).
     *
     * @param string $storedDomain user 1's user_tracking_domain, as stored
     * @param array<string, mixed> $server normally $_SERVER
     * @param string $installRoot the install's directory on disk
     */
    public static function buildForResponse(string $storedDomain, array $server, string $installRoot): string
    {
        if (TrackingDomain::normalize($storedDomain) === '') {
            return self::forRequest($server, $installRoot);
        }

        return self::build($storedDomain, $server, $installRoot);
    }

    /**
     * This install on the origin the request arrived at:
     * `scheme://host[:port]/<install path>/`.
     *
     * @param array<string, mixed> $server normally $_SERVER
     * @param string|null $installRoot the install's directory on disk; this
     *     install's when omitted
     */
    public static function forRequest(array $server, ?string $installRoot = null): string
    {
        return self::requestOrigin($server) . self::installPath($server, $installRoot ?? dirname(__DIR__, 2));
    }

    /**
     * The URL this request was made to: its origin and REQUEST_URI (the
     * origin alone, with '/', when the request target is not a path).
     *
     * @param array<string, mixed> $server normally $_SERVER
     */
    public static function requestUrl(array $server): string
    {
        return self::requestOrigin($server) . self::requestTarget($server);
    }

    /**
     * `scheme://host[:port]` of this request.
     *
     * @param array<string, mixed> $server normally $_SERVER
     */
    public static function requestOrigin(array $server): string
    {
        require_once dirname(__DIR__) . '/request-https.php';

        return (p202_request_is_https($server) ? 'https' : 'http') . '://' . self::requestHost($server);
    }

    /**
     * `host[:port]` of this request: the Host header when it is a host
     * (RequestHost), otherwise the server's own name.
     *
     * @param array<string, mixed> $server normally $_SERVER
     */
    public static function requestHost(array $server): string
    {
        return RequestHost::fromServer($server) ?? self::serverHost($server);
    }

    /**
     * The server's own name: only host characters, and the port when it is
     * not 80 or 443. build()'s fallback, for the URLs sent to someone else.
     *
     * @param array<string, mixed> $server
     */
    private static function serverHost(array $server): string
    {
        $name = is_scalar($server['SERVER_NAME'] ?? null) ? (string) $server['SERVER_NAME'] : '';
        $host = (string) preg_replace('/[^a-zA-Z0-9.\-:\[\]]/', '', $name);
        if ($host === '') {
            $host = 'localhost';
        }
        $port = (int) ($server['SERVER_PORT'] ?? 80);
        if ($port !== 80 && $port !== 443 && $port > 0 && !str_contains($host, ':')) {
            $host .= ':' . $port;
        }

        return $host;
    }

    /**
     * The path every URL of this install starts with: the configured base
     * path, or with none the install directory relative to the document
     * root, with a slash at each end; '/' when it cannot be told.
     *
     * @param array<string, mixed> $server
     */
    public static function installPath(array $server, string $installRoot): string
    {
        return self::configuredPath() ?? self::directoryPath($server, $installRoot);
    }

    /** @param array<string, mixed> $server */
    private static function directoryPath(array $server, string $installRoot): string
    {
        $docRoot = is_scalar($server['DOCUMENT_ROOT'] ?? null) ? realpath((string) $server['DOCUMENT_ROOT']) : false;
        $root = realpath($installRoot);
        if ($docRoot === false || $root === false || !str_starts_with($root . '/', rtrim($docRoot, '/') . '/')) {
            return '/';
        }
        $relative = trim(substr($root, strlen(rtrim($docRoot, '/'))), '/');

        return $relative === '' ? '/' : '/' . $relative . '/';
    }
}
