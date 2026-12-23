<?php

declare(strict_types=1);

namespace Prosper202\Install;

use Prosper202\Click\TrackingBaseUrl;

/**
 * The container's start (build/scripts/write-config.php): the same steps as
 * the terminal's, from the environment, on every start.
 *
 * Given DB_USER and DB_PASSWORD (a managed database), those are used as they
 * are. Given only MySQL's root password, root is used to make a user for this
 * database alone, and is not written down: the user's password is derived
 * from root's, so every container of the stack works out the same one.
 */
final class ContainerInstall
{
    private const int WAIT_SECONDS = 30;

    /**
     * @param array<string, string> $env
     * @param \Closure(string): void $say one line for the container's log
     */
    public function __construct(
        private readonly string $root,
        private readonly array $env,
        private readonly \Closure $say
    ) {
    }

    public function run(WebUser $owner): void
    {
        $config = new ConfigFile($this->root);
        $derived = $this->derivedTarget();
        if ($config->exists()) {
            // Left as it is. One this wrote is given its database again, for
            // a start whose database was not up yet.
            ($this->say)('202-config.php already exists; leaving it untouched.');
            $written = $config->read();
            $ours = $derived !== null && $written->user === $derived->user && $written->name === $derived->name;
            if ($ours && $this->isRefused($written)) {
                $this->makeDatabase($written);
            }
        } else {
            $target = $derived === null ? $this->givenTarget() : $this->makeDatabase($derived);
            $config->create($target, $owner);
            ($this->say)("Wrote 202-config.php (db host={$target->host}, user={$target->user}).");
        }
        if ($this->env('P202_CONTAINER_ROLE') !== 'worker') {
            $this->invite($config, $owner);
        }
    }

    /** A user named in the environment, with its password. */
    private function givenTarget(): DatabaseTarget
    {
        $user = $this->env('DB_USER');
        if ($user === '') {
            throw new InstallProblem('config', 'Neither MYSQL_ROOT_PASSWORD nor DB_USER and DB_PASSWORD is set.');
        }
        $pass = $this->env('DB_PASSWORD');

        return $this->target($user, $pass !== '' ? $pass : $this->env('MYSQL_ROOT_PASSWORD'))->checked();
    }

    /** Null when the environment names the user itself. */
    private function derivedTarget(): ?DatabaseTarget
    {
        $rootPassword = $this->env('MYSQL_ROOT_PASSWORD');
        if ($rootPassword === '' || $this->env('DB_USER') !== '') {
            return null;
        }
        $name = $this->databaseName();
        $user = 'p202_app_' . substr(hash('sha256', $name), 0, 12);
        $key = hash_hmac('sha256', "prosper202 database user\0{$name}", $rootPassword, true);
        $pass = rtrim(strtr(base64_encode($key), '+/', '-_'), '=') . 'aA1_';

        return $this->target($user, $pass)->checked();
    }

    /**
     * The target once its database and user exist. When the server refuses to
     * make them the stack starts on root, as it always did, and says so: a
     * tracker that does not start loses clicks.
     */
    private function makeDatabase(DatabaseTarget $target): DatabaseTarget
    {
        $rootPassword = $this->env('MYSQL_ROOT_PASSWORD');
        try {
            $admin = $this->connectAsRoot($target->host, $rootPassword);
        } catch (InstallProblem $e) {
            ($this->say)('WARNING: the database could not be reached as root, so its user was not made: '
                . $e->getMessage() . '. ' . ($e->errno === DatabaseLogin::ACCESS_DENIED
                    ? 'Correct MYSQL_ROOT_PASSWORD and recreate this container.'
                    : 'Start this container again once the database is up.'));

            return $target;
        }
        try {
            if ((new AdminProvisioner($admin, '%', resetPassword: true))->apply($target)) {
                ($this->say)("Made the database user {$target->user}, which may act on {$target->name} alone.");
            }

            return $target;
        } catch (InstallProblem $e) {
            ($this->say)('WARNING: running as the root database user, because one of its own could not be made: '
                . $e->getMessage());

            return $this->target('root', $rootPassword);
        } finally {
            $admin->close();
        }
    }

    /** Whether the server is up and does not let the target in. */
    private function isRefused(DatabaseTarget $target): bool
    {
        try {
            DatabaseLogin::open('database', $target->host, $target->user, $target->pass, $target->name)->close();
        } catch (InstallProblem $e) {
            return in_array(
                $e->errno,
                [DatabaseLogin::ACCESS_DENIED, DatabaseLogin::DATABASE_DENIED, DatabaseLogin::NO_DATABASE],
                true
            );
        }

        return false;
    }

    private function connectAsRoot(string $host, #[\SensitiveParameter] string $password): \mysqli
    {
        $wait = $this->env('P202_DB_WAIT');
        $deadline = time() + (ctype_digit($wait) ? min(600, (int) $wait) : self::WAIT_SECONDS);
        while (true) {
            try {
                return DatabaseLogin::open('database', $host, 'root', $password);
            } catch (InstallProblem $e) {
                // A refusal will not change by waiting; a server that is not up yet will.
                if ($e->errno === DatabaseLogin::ACCESS_DENIED || time() >= $deadline) {
                    throw $e;
                }
                sleep(1);
            }
        }
    }

    /** Until there is an account, each start prints a new invitation; the last one printed works. */
    private function invite(ConfigFile $config, WebUser $owner): void
    {
        $target = $config->read();
        try {
            $db = DatabaseLogin::open('invitation', $target->host, $target->user, $target->pass, $target->name);
            $state = InstallState::of($db);
            $db->close();
        } catch (InstallProblem $e) {
            ($this->say)('No owner invitation was made, because the database could not be read: ' . $e->getMessage()
                . '. Start this container again once it is up.');

            return;
        }
        if ($state === InstallState::Installed) {
            return;
        }
        $code = (new OwnerInvitation($this->root))->issue($owner, time());
        ($this->say)('This install has no owner yet. Within ' . OwnerInvitation::DEFAULT_HOURS . ' hours, open');
        ($this->say)('  ' . $this->siteUrl() . '/202-config/claim.php#code=' . $code);
        ($this->say)('to create the first account. The link works once; a restart prints a new one.');
    }

    /** The site's address with its base path, and no slash at the end. */
    private function siteUrl(): string
    {
        try {
            $path = rtrim(TrackingBaseUrl::parsePath($this->env(TrackingBaseUrl::PATH_ENV)), '/');
        } catch (\InvalidArgumentException $e) {
            throw new InstallProblem('config', TrackingBaseUrl::PATH_ENV . ': ' . $e->getMessage(), '', 0, $e);
        }
        foreach (['P202_PUBLIC_ORIGIN', 'SERVICE_URL_WEB', 'RENDER_EXTERNAL_URL'] as $name) {
            $url = rtrim($this->env($name), '/');
            if (preg_match('#\Ahttps?://[^\s\#?]+\z#', $url) === 1) {
                // A platform's address may have the path in it already.
                return parse_url($url, PHP_URL_PATH) === $path ? $url : $url . $path;
            }
        }

        return 'http://<this site>' . $path;
    }

    private function target(string $user, #[\SensitiveParameter] string $pass): DatabaseTarget
    {
        $host = $this->env('DB_HOST') !== '' ? $this->env('DB_HOST') : 'db';

        return new DatabaseTarget(
            $host,
            $this->databaseName(),
            $user,
            $pass,
            $this->env('DB_HOST_RO') !== '' ? $this->env('DB_HOST_RO') : $host,
            $this->env('MC_HOST') !== '' ? $this->env('MC_HOST') : 'memcached'
        );
    }

    private function databaseName(): string
    {
        return $this->env('MYSQL_DATABASE') !== '' ? $this->env('MYSQL_DATABASE') : 'prosper202';
    }

    private function env(string $name): string
    {
        return $this->env[$name] ?? '';
    }
}
