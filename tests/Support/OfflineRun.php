<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Keeps a test run on this machine: no test, no page or endpoint it serves
 * or runs, and no program those start, reaches a host by name. begin() sets
 * the run's environment, which every child process inherits:
 *
 * - RES_OPTIONS=attempts:0. The C library asks no nameserver, so a name
 *   resolves from /etc/hosts or not at all: curl, streams, fsockopen(), git,
 *   wget, python and node's fetch() alike. Http\DnsLookup reads the same option.
 * - two variables for nss-resolve (`resolve` in nsswitch.conf), which asks
 *   systemd-resolved and does not read RES_OPTIONS: no network, and no answer
 *   from its cache.
 * - no proxy variable, since a proxy looks names up for its client.
 * - a sendmail_path that delivers nothing (offline/offline.ini), since a
 *   mail server on this machine would send with its own environment.
 *
 * The C library reads RES_OPTIONS at a process's first lookup and keeps it,
 * and PHP's imap extension looks this machine up as it is loaded. So the
 * PHPUnit process, which began without the variable, is replaced by one that
 * begins with it.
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
final class OfflineRun implements Extension
{
    public const PROXIES = ['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'];
    private const NO_NAMESERVER = 'attempts:0';
    /** What begin() found in the variables it changed, for the process that takes over: JSON, null for one that was not set. */
    private const BEFORE = 'P202_OFFLINE_BEFORE';

    /** @var array<string, string>|null the environment begin() found */
    private static ?array $before = null;

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        self::begin();
    }

    public static function begin(): void
    {
        if (self::$before !== null) {
            return;
        }
        $env = getenv();
        $found = $env[self::BEFORE] ?? null;
        unset($env[self::BEFORE]);
        self::$before = $env;
        if ($found !== null) {
            foreach (json_decode($found, true, 2, JSON_THROW_ON_ERROR) as $name => $value) {
                if ($value === null) {
                    unset(self::$before[$name]);
                } else {
                    self::$before[$name] = $value;
                }
            }
        }
        $changed = array_filter(
            self::environment($env),
            static fn (?string $value, string $name): bool => ($env[$name] ?? null) !== $value,
            ARRAY_FILTER_USE_BOTH
        );
        foreach ($changed as $name => $value) {
            putenv($value === null ? $name : "$name=$value");
        }
        if ($changed !== [] && $found === null) {
            $was = array_map(static fn (string $name): ?string => $env[$name] ?? null, array_combine(array_keys($changed), array_keys($changed)));
            putenv(self::BEFORE . '=' . json_encode($was, JSON_THROW_ON_ERROR));
            self::startAgain();
        }
    }

    /**
     * Replaces this PHPUnit process with the same command under the
     * environment as it is now. Where it cannot (no pcntl, no /proc) the run
     * goes on, and OfflineRunTest fails if this process still finds a host.
     */
    private static function startAgain(): void
    {
        if (!defined('PHPUNIT_COMPOSER_INSTALL') && !defined('__PHPUNIT_PHAR__')) {
            return;
        }
        $command = is_readable('/proc/self/cmdline') ? file_get_contents('/proc/self/cmdline') : false;
        if ($command === false || $command === '' || !function_exists('pcntl_exec')) {
            return;
        }
        // Each argument ends with a NUL; the first is the name PHP was called by.
        pcntl_exec(PHP_BINARY, array_slice(explode("\0", $command), 1, -1));
        throw new \RuntimeException('PHPUnit could not be started again off the network: ' . pcntl_strerror(pcntl_get_last_error()));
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
            'RES_OPTIONS' => preg_match('/(?:^| )attempts:0$/D', $env['RES_OPTIONS'] ?? '') === 1
                ? $env['RES_OPTIONS'] : ltrim(($env['RES_OPTIONS'] ?? '') . ' ' . self::NO_NAMESERVER),
            'SYSTEMD_NSS_RESOLVE_NETWORK' => '0',
            'SYSTEMD_NSS_RESOLVE_CACHE' => '0',
            // An empty entry is PHP's own directory; a variable set to nothing reads none.
            'PHP_INI_SCAN_DIR' => in_array(__DIR__ . '/offline', explode(':', $scan ?? ''), true)
                ? $scan : ($scan === '' ? '' : $scan . ':') . __DIR__ . '/offline',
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
