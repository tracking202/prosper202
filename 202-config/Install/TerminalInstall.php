<?php

declare(strict_types=1);

namespace Prosper202\Install;

/**
 * The install without a browser, up to the owner's invitation. Each step
 * looks at what is there rather than at a record of what was done, so a run
 * that stopped is finished by running it again, and a finished install is
 * left alone.
 */
final class TerminalInstall
{
    private const array EXTENSIONS = ['mysqli', 'curl', 'json', 'mbstring', 'openssl', 'xml'];

    private readonly string $root;
    private readonly ConfigFile $config;
    private bool $wroteConfig = false;

    public function __construct(string $root, private readonly WebUser $owner, private readonly InstallReport $report)
    {
        $this->root = rtrim($root, '/');
        $this->config = new ConfigFile($this->root);
    }

    /** What this server lacks; nothing is written. */
    public function preflight(): void
    {
        $lacks = [];
        if (!php_version_supported()) {
            $lacks[] = 'PHP ' . PROSPER202_MIN_PHP_VERSION . ' or newer (this is ' . PHP_VERSION . ')';
        }
        foreach (self::EXTENSIONS as $extension) {
            if (!extension_loaded($extension)) {
                $lacks[] = "the PHP extension {$extension}";
            }
        }
        if (!is_file($this->root . '/vendor/autoload.php')) {
            $lacks[] = 'vendor/ (use the release zip, or run composer install --no-dev)';
        }
        if (!$this->config->exists() && !is_writable($this->root)) {
            $lacks[] = "leave to write in {$this->root}";
        }
        if ($lacks !== []) {
            throw new InstallProblem('preflight', 'This server lacks ' . implode('; ', $lacks) . '.');
        }
        $this->report->add('preflight', InstallReport::DONE, 'PHP ' . PHP_VERSION . ' with what Prosper202 needs');
    }

    /**
     * The configuration and the database. The configuration is written first,
     * so a run stopped between the two still knows the password it chose.
     *
     * @param DatabaseTarget $wanted the settings asked for; an empty password means
     *        "the one in 202-config.php, or a new one"
     * @param list<string> $named which settings the caller gave (host, name, user), compared with an existing file
     * @param array{string, string}|null $tenant a hosting partner's tenant and deployment
     */
    public function database(
        DatabaseTarget $wanted,
        array $named,
        DatabaseProvisioner $provisioner,
        ?array $tenant = null
    ): DatabaseTarget {
        $existed = $this->config->exists();
        if ($existed) {
            $target = $this->config->read();
            foreach ($named as $setting) {
                if ($target->{$setting} !== $wanted->{$setting}) {
                    throw new InstallProblem(
                        'config',
                        "202-config.php is there already and names another database {$setting}; it was left as it is.",
                        'Run again without that option to finish the install it describes, or edit the file by hand.'
                    );
                }
            }
            if ($wanted->pass !== '' && !hash_equals($target->pass, $wanted->pass)) {
                throw new InstallProblem(
                    'config',
                    '202-config.php is there already with another password; it was left as it is.'
                );
            }
            if ($tenant !== null && $this->config->tenant() !== $tenant) {
                throw new InstallProblem(
                    'config',
                    '202-config.php is there already, for another deployment; it was left as it is.'
                );
            }
            $this->report->add('config', InstallReport::ALREADY, '202-config.php was there, and was left as it is');
        } else {
            $target = $wanted->pass !== '' ? $wanted : new DatabaseTarget(
                $wanted->host,
                $wanted->name,
                $wanted->user,
                DatabaseTarget::newPassword(),
                $wanted->readHost,
                $wanted->cacheHost
            );
            $target->checked();
            $provisioner->check($target);
            $this->config->create($target, $this->owner, $tenant);
            $this->wroteConfig = true;
        }
        try {
            $made = $provisioner->apply($target);
        } catch (InstallProblem $e) {
            if (!$existed && !@unlink($this->config->path)) {
                error_log("Prosper202 install: remove {$this->config->path}; its database could not be made");
            }
            throw $e;
        }
        if (!$existed) {
            $this->report->add('config', InstallReport::DONE, 'Wrote 202-config.php, readable by its owner and group');
        }
        $this->report->add(
            'database',
            $made ? InstallReport::DONE : InstallReport::ALREADY,
            "{$target->name} at {$target->host}, as {$target->user}"
        );

        return $target;
    }

    /** The tables. $db is the connection 202-config.php opened. */
    public function schema(\mysqli $db): InstallState
    {
        $version = database_version_check((string) $db->server_info);
        if ($version['error'] !== null) {
            throw new InstallProblem('schema', $version['error'] . ' This is ' . $version['version'] . '.');
        }
        $state = InstallState::of($db);
        if ($state === InstallState::Installed && $this->wroteConfig) {
            // Another directory's install: two copies of the code on one database would each run its jobs.
            if (!@unlink($this->config->path)) {
                error_log("Prosper202 install: remove {$this->config->path}; it names another install's database");
            }
            throw new InstallProblem(
                'schema',
                'That database already holds a Prosper202 install with an owner, so nothing was installed.',
                'Name another database, or copy that install\'s 202-config.php here if this is where it is moving to.'
            );
        }
        if ($state === InstallState::Installed) {
            $this->report->add('schema', InstallReport::ALREADY, 'This install has an owner; nothing was changed');
            $this->report->set('installed', true);

            return $state;
        }
        DatabaseLogin::run($db, 'schema', "SET SESSION sql_mode = ''", 'Setting the session');
        InstallSchema::create($db);
        try {
            InstallSchema::partition();
        } catch (\Throwable $e) {
            // Tracking works without them, as after the web installer.
            error_log('Prosper202 install: partitioning was skipped: ' . $e->getMessage());
        }
        $this->report->add(
            'schema',
            $state === InstallState::Empty ? InstallReport::DONE : InstallReport::ALREADY,
            'The tables of ' . PROSPER202_VERSION
        );
        $this->report->set('installed', false);
        // The claim page's lock and the cron job's sighting are written there by the web user.
        $this->owner->own($this->root . '/202-config/temp');

        return InstallState::Unclaimed;
    }

    /** @param ?string $url the site's address, for the link */
    public function invite(?string $url, int $hours): void
    {
        $code = (new OwnerInvitation($this->root))->issue($this->owner, time(), $hours);
        $this->report->add(
            'invitation',
            InstallReport::DONE,
            "Works once, for {$hours} hours; an earlier one no longer does"
        );
        $this->report->set('claim_code', $code);
        $this->report->set(
            'claim_url',
            $url === null ? null : rtrim($url, '/') . '/202-config/claim.php#code=' . $code
        );
    }

    /** Add the cron line and wait for it to run. */
    public function cron(CronSchedule $schedule, int $waitSeconds): void
    {
        $since = time();
        $line = $schedule->install();
        $this->report->add(
            'cron',
            $line['added'] ? InstallReport::DONE : InstallReport::ALREADY,
            'One crontab line, every minute'
        );
        $this->observe($schedule, $line['mark'], $since, $waitSeconds);
    }

    public function observe(CronSchedule $schedule, string $mark, int $since, int $waitSeconds): void
    {
        $ran = $schedule->waitUntilRun($mark, $since, $waitSeconds);
        $this->report->add(
            'cron-run',
            $ran ? InstallReport::DONE : InstallReport::UNCONFIRMED,
            $ran ? 'Seen to run' : "Not seen to run in {$waitSeconds} seconds; check that the cron service is running"
        );
    }
}
