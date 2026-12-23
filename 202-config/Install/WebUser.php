<?php

declare(strict_types=1);

namespace Prosper202\Install;

/**
 * Who the installed files belong to. Run as root, the install gives what it
 * writes to the web server's user, so the site can read it and no one else
 * can; run as any other user, what it writes is that user's already.
 */
final readonly class WebUser
{
    private const array USUAL = ['www-data', 'apache', 'nginx', 'http'];

    private function __construct(public ?string $name)
    {
    }

    /** Whoever runs this. */
    public static function none(): self
    {
        return new self(null);
    }

    /**
     * Run by root on a site's files, go on as the user who owns them: files
     * root put there could not be replaced by the site's own upgrade.
     */
    public static function becomeOwnerOf(string $path): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        $uid = @fileowner($path);
        $user = $uid === false ? false : posix_getpwuid($uid);
        if ($user === false) {
            throw new InstallProblem('upgrade', 'The owner of ' . basename($path) . ' could not be read.');
        }
        if ($user['uid'] === 0) {
            return;
        }
        $became = posix_initgroups($user['name'], $user['gid'])
            && posix_setgid($user['gid'])
            && posix_setuid($user['uid']);
        if (!$became) {
            throw new InstallProblem(
                'upgrade',
                "Root could not continue as {$user['name']}, who owns the site's files."
            );
        }
    }

    public static function resolve(?string $named): self
    {
        if (!function_exists('posix_geteuid') || !function_exists('posix_getpwnam')) {
            if ($named !== null) {
                throw new InstallProblem('config', 'PHP has no posix extension, so --web-user cannot be used.');
            }

            return new self(null);
        }
        if ($named !== null) {
            if (preg_match('/\A[a-z_][a-z0-9_-]{0,31}\z/', $named) !== 1 || posix_getpwnam($named) === false) {
                throw new InstallProblem('config', "There is no user '{$named}' on this server.");
            }
            $me = posix_getpwuid(posix_geteuid());
            if (posix_geteuid() !== 0 && ($me === false || $me['name'] !== $named)) {
                throw new InstallProblem('config', '--web-user names another user, which only root can give files to.');
            }

            return new self(posix_geteuid() === 0 ? $named : null);
        }
        if (posix_geteuid() !== 0) {
            return new self(null);
        }
        foreach (self::USUAL as $name) {
            if (posix_getpwnam($name) !== false) {
                return new self($name);
            }
        }
        throw new InstallProblem(
            'config',
            "Running as root, and the web server's user is not one of " . implode(', ', self::USUAL) . '.',
            'Name it with --web-user.'
        );
    }

    /** @throws InstallProblem rather than leave a secret the site cannot read, or loosen its mode */
    public function own(string $path): void
    {
        if ($this->name === null) {
            return;
        }
        $user = posix_getpwnam($this->name);
        if ($user === false || !@chown($path, $user['uid']) || !@chgrp($path, $user['gid'])) {
            throw new InstallProblem('config', basename($path) . " could not be given to the user '{$this->name}'.");
        }
    }
}
