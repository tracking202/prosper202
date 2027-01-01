<?php

declare(strict_types=1);

namespace Prosper202\HostSurvey;

/**
 * Reads what the hosting survey asks from this server. A panel or container
 * shows only by a file it leaves; one that shows none is unknown and never
 * "none" or "no", since open_basedir or a jailed account hides the same files.
 */
final class HostProbe
{
    /** Each panel's own directory. */
    private const PANELS = [
        'cpanel' => ['/usr/local/cpanel'],
        'plesk' => ['/usr/local/psa', '/opt/psa'],
        'directadmin' => ['/usr/local/directadmin'],
        'cyberpanel' => ['/usr/local/CyberCP'],
        'hestia' => ['/usr/local/hestia'],
        'aapanel' => ['/www/server/panel'],
        'cloudpanel' => ['/home/clp'],
        'cwp' => ['/usr/local/cwpsrv'],
        'ispconfig' => ['/usr/local/ispconfig'],
        'webmin' => ['/etc/webmin'],
        'runcloud' => ['/etc/runcloud'],
    ];

    /** Left at the root by Docker, and by Podman. */
    private const CONTAINER_FILES = ['/.dockerenv', '/run/.containerenv'];

    /** @param string $root Prefixed to every path looked at; tests give a directory of their own */
    public function __construct(private readonly string $root = '')
    {
    }

    /** @param string $serverInfo mysqli's server_info */
    public function values(string $serverInfo, string $phpVersion = PHP_VERSION): HostValues
    {
        return HostValues::of([
            'panel' => $this->panel(),
            'container' => $this->container(),
            'php' => self::php($phpVersion),
            'database' => self::database($serverInfo),
        ]);
    }

    /** The one panel whose directory is there; none, or more than one, is unknown. */
    private function panel(): string
    {
        $found = [];
        foreach (self::PANELS as $panel => $paths) {
            foreach ($paths as $path) {
                if (@is_dir($this->root . $path)) {
                    $found[$panel] = true;
                }
            }
        }

        return count($found) === 1 ? (string) array_key_first($found) : HostValues::UNKNOWN;
    }

    /** "no" only where the first process is seen to be the machine's own systemd. */
    private function container(): string
    {
        foreach (self::CONTAINER_FILES as $file) {
            if (@file_exists($this->root . $file)) {
                return 'yes';
            }
        }
        $groups = @file_get_contents($this->root . '/proc/1/cgroup');
        if (!is_string($groups)) {
            return HostValues::UNKNOWN;
        }
        if (preg_match('~docker|kubepods|containerd|libpod~', $groups) === 1) {
            return 'yes';
        }

        return preg_match('~^0::/init\.scope$~m', $groups) === 1 ? 'no' : HostValues::UNKNOWN;
    }

    private static function php(string $version): string
    {
        $short = preg_match('/^(\d+\.\d+)(?!\d)/', $version, $m) === 1 ? $m[1] : '';

        return array_key_exists($short, HostValues::LISTS['php'][1]) ? $short : 'other';
    }

    private static function database(string $serverInfo): string
    {
        require_once dirname(__DIR__) . '/version.php'; // not loaded on every path the API runs
        $read = database_version_check($serverInfo);
        if ($read['version'] === '') {
            return HostValues::UNKNOWN;
        }
        $product = strtolower($read['product']);
        [$major, $minor] = explode('.', $read['version']);
        foreach (["$product-$major.$minor", "$product-$major"] as $listed) {
            if (array_key_exists($listed, HostValues::LISTS['database'][1])) {
                return $listed;
            }
        }

        return "$product-other";
    }
}
