<?php

declare(strict_types=1);

namespace Prosper202\Install;

/**
 * Whether this browser session may create the first account or change the
 * database settings before there is one: it wrote 202-config.php in the
 * wizard, gave the invitation, or gave the database password that is in
 * 202-config.php, which only someone who can read the server's files has.
 */
final class InstallOwner
{
    /** @param array<array-key, mixed> $session */
    public static function holds(array $session, string $root): bool
    {
        $mark = $session['p202_install_owner'] ?? null;

        return is_string($mark) && hash_equals(self::mark($root), $mark);
    }

    /** Called with the session open. A new id, so one planted before the proof does not carry it. */
    public static function grant(string $root): void
    {
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }
        $_SESSION['p202_install_owner'] = self::mark($root);
    }

    public static function knowsDatabasePassword(ConfigFile $config, #[\SensitiveParameter] string $typed): bool
    {
        try {
            $pass = $config->read()->pass;
        } catch (InstallProblem) {
            return false;
        }

        // An install whose database takes no password has none to know.
        return $pass !== '' && hash_equals($pass, $typed);
    }

    /** Names the install: PHP's sessions are often shared by every site on the server. */
    private static function mark(string $root): string
    {
        $path = realpath($root);

        return hash('sha256', 'prosper202 install owner' . "\0" . ($path === false ? $root : $path));
    }
}
