<?php

declare(strict_types=1);

namespace Prosper202\Extension;

/**
 * An extension's own version (`1.4.0`, `2.0.0-beta.1`) and the range of the
 * extension API it was built for (`^1.0`, `~1.2`, `1.0`).
 */
final class Version
{
    private const string VERSION = '/^(?:0|[1-9]\d{0,5})\.(?:0|[1-9]\d{0,5})\.(?:0|[1-9]\d{0,5})(?:-(?:alpha|beta|rc)\.(?:0|[1-9]\d{0,3}))?$/D';
    private const string RANGE = '/^([\^~]?)(0|[1-9]\d{0,3})\.(0|[1-9]\d{0,3})$/D';

    private function __construct()
    {
    }

    public static function isVersion(string $version): bool
    {
        return preg_match(self::VERSION, $version) === 1;
    }

    public static function isRange(string $range): bool
    {
        return preg_match(self::RANGE, $range) === 1;
    }

    public static function isNewer(string $version, string $than): bool
    {
        return version_compare($version, $than, '>');
    }

    /**
     * Whether $api (major.minor) is in $range: `^1.2` is 1.2 and every later
     * 1.x, `~1.2` and `1.2` are 1.2 alone. A range that cannot be read holds
     * nothing.
     */
    public static function inRange(string $api, string $range): bool
    {
        if (preg_match(self::RANGE, $range, $want) !== 1 || preg_match('/^(\d+)\.(\d+)$/D', $api, $have) !== 1) {
            return false;
        }
        if ((int) $have[1] !== (int) $want[2]) {
            return false;
        }

        return $want[1] === '^' ? (int) $have[2] >= (int) $want[3] : (int) $have[2] === (int) $want[3];
    }
}
