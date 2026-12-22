<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Runner\BeforeFirstTestHook;

/**
 * Keeps a test run on this machine: no test, no page or endpoint it serves
 * or runs, and no program those start, reaches a host by name. begin() sets
 * the run's environment, which every child process inherits:
 *
 * - RES_OPTIONS=attempts:0. The C library asks no nameserver, so a name
 *   resolves from /etc/hosts or not at all: curl, streams, fsockopen(), git,
 *   wget, python and node's fetch() alike. Http\DnsLookup reads the same option.
 * - no proxy variable, since a proxy looks names up for its client.
 * - a sendmail_path that delivers nothing (offline/offline.ini), since a
 *   mail server on this machine would send with its own environment.
 *
 * An address needs no lookup, so loopback stand-ins and the test database
 * answer as before, and an address written as numbers is NOT stopped. Nor
 * are a program with its own resolver (Chromium, a Go binary built without
 * cgo, node's dns.resolve()) or a C library that does not read RES_OPTIONS
 * (musl, macOS). Chromium is told separately (tests/browser/lib/offline.js),
 * and the Go CLI asks only the instance it is configured for.
 *
 * tests/bootstrap.php calls begin(), and both phpunit configurations name
 * this class as an extension, for a run given another --bootstrap.
 * tests/Support/offline.sh is the same for the shell passes.
 * OfflineRunTest holds the three together and every suite to them.
 */
final class OfflineRun implements BeforeFirstTestHook
{
    public const PROXIES = ['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'];
    private const NO_NAMESERVER = 'attempts:0';

    /** @var array<string, string>|null the environment begin() found */
    private static ?array $before = null;

    public function executeBeforeFirstTest(): void
    {
        self::begin();
    }

    public static function begin(): void
    {
        if (self::$before !== null) {
            return;
        }
        self::$before = getenv();
        foreach (self::environment(self::$before) as $name => $value) {
            putenv($value === null ? $name : "$name=$value");
        }
    }

    /**
     * What begin() changes in $env: name => value, null for a variable it removes.
     *
     * @param array<string, string> $env
     * @return array<string, string|null>
     */
    public static function environment(array $env): array
    {
        $scan = $env['PHP_INI_SCAN_DIR'] ?? null;

        return [
            // The last attempts: wins.
            'RES_OPTIONS' => ltrim(($env['RES_OPTIONS'] ?? '') . ' ' . self::NO_NAMESERVER),
            // An empty entry is PHP's own directory; a variable set to nothing reads none.
            'PHP_INI_SCAN_DIR' => ($scan === '' ? '' : $scan . ':') . __DIR__ . '/offline',
        ] + array_fill_keys(self::PROXIES, null);
    }

    /**
     * The run's own variables, for a child given an environment built from
     * scratch and not from getenv().
     *
     * @return array<string, string>
     */
    public static function variables(): array
    {
        self::begin();

        return array_intersect_key(getenv(), array_filter(self::environment([]), is_string(...)));
    }

    /**
     * The environment as it was, for a test that asks a live service because
     * the person running it said so. OfflineRunTest lists every caller.
     *
     * @return array<string, string>
     */
    public static function environmentBefore(): array
    {
        return self::$before ?? getenv();
    }
}
