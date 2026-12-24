<?php

declare(strict_types=1);

namespace Prosper202\Install;

/**
 * An install its hosting company has paused: the pages and the API answer
 * that, and redirects, pixels, postbacks and the cron job go on. The mark is a
 * file, so it holds with the database away and is seen before a sign-in.
 */
final class HostPause
{
    public const string FILE = '202-config/host-paused';
    public const string MESSAGE = 'This Prosper202 is paused by the company that hosts it. Its tracking links, pixels and'
        . ' postbacks keep working. Ask that company to have it resumed.';

    public static function isOn(string $root): bool
    {
        return is_file(rtrim($root, '/') . '/' . self::FILE);
    }

    /**
     * Whether a paused install still runs $script (from the install's root):
     * what the public's browsers and the networks call, and the cron job.
     */
    public static function spares(string $script): bool
    {
        return preg_match('~\A(?:tracking202/(?:static|redirect)|202-cronjobs)/~', $script) === 1;
    }

    /** @return bool whether it was not paused before */
    public static function begin(string $root, WebUser $owner): bool
    {
        if (self::isOn($root)) {
            return false;
        }
        $path = rtrim($root, '/') . '/' . self::FILE;
        if (@file_put_contents($path, "Paused by the hosting company.\n") === false) {
            throw new InstallProblem('pause', self::FILE . ' could not be written, so the install is not paused.');
        }
        $owner->own($path);

        return true;
    }

    /** @return bool whether it was paused */
    public static function end(string $root): bool
    {
        if (!self::isOn($root)) {
            return false;
        }
        if (!@unlink(rtrim($root, '/') . '/' . self::FILE)) {
            throw new InstallProblem('pause', self::FILE . ' could not be removed, so the install is still paused.');
        }

        return true;
    }
}
