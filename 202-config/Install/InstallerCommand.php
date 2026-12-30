<?php

declare(strict_types=1);

namespace Prosper202\Install;

use Prosper202\Database\Connection;
use Prosper202\License\Entitlement\Bundle;
use Prosper202\License\Entitlement\Identity;
use Prosper202\License\Entitlement\Taken;
use Prosper202\License\InstallLicence;
use Prosper202\Security\PlaceholderSecret;

/**
 * bin/p202-install: the install for a terminal, a script, an agent or a
 * hosting panel's plugin. With --json its one line on stdout is the whole
 * answer (documentation/installing-from-a-terminal.md).
 */
final class InstallerCommand
{
    public const int OK = 0;
    public const int FAILED = 1;
    public const int USAGE = 2;
    /** Everything that ran worked, and something is not known to: the cron job was not seen, no owner yet. */
    public const int INCOMPLETE = 3;

    private const array DATABASE = [
        'db-host',
        'db-name',
        'db-user',
        'db-user-host',
        'db-admin-user',
        'db-read-host',
        'cache-host',
    ];

    /** command => [its options that take a value, its flags, what it does] */
    private const array COMMANDS = [
        'preflight' => [[], [], 'Say what this server lacks. Writes nothing.'],
        'install' => [
            [...self::DATABASE, 'url', 'invite-hours', 'cron-wait', 'web-user', 'tenant-id', 'deployment-id'],
            ['cron'],
            'Database, 202-config.php, tables and the owner\'s invitation; safe to run again.',
        ],
        'invite' => [
            ['url', 'invite-hours', 'web-user'],
            [],
            'Print a new owner invitation; the last one stops working.',
        ],
        'cron' => [
            ['cron-wait', 'web-user'],
            ['remove'],
            'Add the crontab line and wait to see it run; or take it out.',
        ],
        'verify' => [
            ['cron-wait', 'web-user'],
            ['recording'],
            'Check the install; --recording also writes a test click and sale, and undoes them.',
        ],
        'pause' => [['web-user'], [], 'For a hosting company: stop the pages and the API. Tracking goes on.'],
        'resume' => [[], [], 'End a pause.'],
        'licence' => [
            ['url'],
            [],
            'For a hosting company: take the signed licence file given on stdin; --url is the tracking domain if none'
                . ' is saved.',
        ],
        'upgrade' => [['zip', 'sha256', 'signature-file'], ['backup-taken'], 'Upgrade from a release zip.'],
        'upgrade-database' => [[], [], 'Only the upgrade\'s database step.'],
    ];

    /** @var array<string, string> */
    private array $options = [];
    private InstallReport $report;
    private readonly string $root;

    /**
     * @param array<string, string> $env
     * @param resource $out
     * @param resource $err
     * @param resource $in
     */
    public function __construct(
        string $root,
        private readonly array $env,
        private $out = STDOUT,
        private $err = STDERR,
        private $in = STDIN
    ) {
        $this->root = rtrim($root, '/');
        $this->report = new InstallReport();
    }

    /** @param list<string> $argv without the script's name */
    public function run(array $argv): int
    {
        $json = in_array('--json', $argv, true);
        $command = array_shift($argv) ?? 'help';
        if (in_array($command, ['help', '--help', '-h'], true)) {
            $this->line($this->out, self::help());

            return self::OK;
        }
        $this->report = new InstallReport($json ? null : function (string $step, string $status, string $detail): void {
            $this->line($this->out, sprintf('%-14s %-12s %s', $step, $status, $detail));
        });
        try {
            $this->options = self::parse($command, $argv);
        } catch (InstallProblem $e) {
            return $this->fail($e, $json, self::USAGE);
        }
        try {
            match ($command) {
                'preflight' => $this->preflight(),
                'install' => $this->install(),
                'invite' => $this->invite(),
                'cron' => $this->cron(),
                'verify' => $this->verify(),
                'pause' => $this->pause(),
                'resume' => $this->resume(),
                'licence' => $this->licence(),
                'upgrade' => $this->upgrade(),
                'upgrade-database' => $this->upgradeDatabase(),
                default => throw new \LogicException("no handler for {$command}"),
            };
        } catch (InstallProblem $e) {
            return $this->fail($e, $json, self::FAILED);
        } catch (\Throwable $e) {
            error_log('Prosper202 install: ' . get_class($e) . ': ' . $e->getMessage());

            return $this->fail(new InstallProblem($command, $e->getMessage()), $json, self::FAILED);
        }
        if ($json) {
            $this->line($this->out, json_encode($this->report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } else {
            $this->closing();
        }

        return match (true) {
            $this->report->has(InstallReport::FAILED) => self::FAILED,
            $this->report->has(InstallReport::UNCONFIRMED) => self::INCOMPLETE,
            default => self::OK,
        };
    }

    /**
     * @param list<string> $argv
     * @return array<string, string>
     */
    private static function parse(string $command, array $argv): array
    {
        if (!isset(self::COMMANDS[$command])) {
            throw new InstallProblem('usage', "There is no command '{$command}'.", 'One of: '
                . implode(', ', array_keys(self::COMMANDS)) . '.');
        }
        [$values, $flags] = self::COMMANDS[$command];
        $options = [];
        foreach ($argv as $argument) {
            if ($argument === '--json') {
                continue;
            }
            $known = preg_match('/\A--([a-z0-9-]+)(?:=(.*))?\z/s', $argument, $m) === 1;
            $name = $m[1] ?? '';
            $takesValue = in_array($name, $values, true);
            if (!$known || (!$takesValue && !in_array($name, $flags, true))) {
                throw new InstallProblem('usage', "{$command} has no option '{$argument}'.", 'It takes: '
                    . self::spell($values, $flags) . '. Passwords go in the environment, never in an option.');
            }
            if (isset($options[$name])) {
                throw new InstallProblem('usage', "--{$name} is given twice.");
            }
            if ($takesValue !== isset($m[2]) || ($takesValue && $m[2] === '')) {
                throw new InstallProblem('usage', $takesValue ? "Write --{$name}=VALUE." : "--{$name} takes no value.");
            }
            $options[$name] = $m[2] ?? '1';
        }

        return $options;
    }

    private function preflight(): void
    {
        $this->loadVersion();
        $this->terminal(WebUser::none())->preflight();
    }

    private function install(): void
    {
        $this->loadVersion();
        $owner = $this->owner();
        $hours = $this->whole('invite-hours', OwnerInvitation::DEFAULT_HOURS, 1, 720);
        $wait = $this->whole('cron-wait', 90, 0, 900);
        $url = $this->siteUrl();
        $tenant = $this->tenant();
        $terminal = $this->terminal($owner);
        $terminal->preflight();
        [$target, $named] = $this->wantedDatabase();
        $this->refuseSampleSecrets($target);
        $terminal->database($target, $named, $this->provisioner($target), $tenant);
        $db = $this->connectThroughConfig();
        if ($terminal->schema($db) !== InstallState::Installed) {
            $terminal->invite($url, $hours);
        }
        if (isset($this->options['cron'])) {
            $terminal->cron(new CronSchedule($this->root, $owner), $wait);
        } else {
            $this->report->add(
                'cron',
                InstallReport::SKIPPED,
                'Not asked for (--cron); reports need 202-cronjobs/index.php every minute'
            );
        }
    }

    private function invite(): void
    {
        $this->loadVersion();
        $owner = $this->owner();
        $hours = $this->whole('invite-hours', OwnerInvitation::DEFAULT_HOURS, 1, 720);
        $url = $this->siteUrl();
        $db = $this->connectThroughConfig();
        if (InstallState::of($db) === InstallState::Installed) {
            throw new InstallProblem('invitation', 'This install already has its first account.', 'Sign in.');
        }
        $this->terminal($owner)->invite($url, $hours);
    }

    private function cron(): void
    {
        $this->loadVersion();
        $owner = $this->owner();
        if (isset($this->options['remove'])) {
            $removed = (new CronSchedule($this->root, $owner))->remove();
            $this->report->add(
                'cron',
                $removed ? InstallReport::DONE : InstallReport::ALREADY,
                $removed ? 'Its crontab line was taken out' : 'It had no crontab line'
            );

            return;
        }
        if (!(new ConfigFile($this->root))->exists()) {
            throw new InstallProblem('cron', 'There is no 202-config.php yet.', 'Run the install first.');
        }
        $this->terminal($owner)->cron(new CronSchedule($this->root, $owner), $this->whole('cron-wait', 90, 0, 900));
    }

    private function verify(): void
    {
        $this->loadVersion();
        $owner = $this->owner();
        $wait = $this->whole('cron-wait', 90, 0, 900);
        $check = new InstallCheck($this->root, $this->report);
        $check->configuration();
        $db = $this->connectThroughConfig();
        if ($check->database($db) === InstallState::Empty) {
            return;
        }
        $check->version((string) \PROSPER202::prosper202_version());
        $check->releaseFiles();
        $check->firstClick($db);
        if (isset($this->options['recording'])) {
            (new RecordingCheck($db, $this->report))->run(time());
        }
        $schedule = new CronSchedule($this->root, $owner);
        try {
            $mark = $schedule->installedMark();
        } catch (InstallProblem) {
            $mark = null;
        }
        if ($mark !== null) {
            $this->terminal($owner)->observe($schedule, $mark, time() - 120, $wait);

            return;
        }
        // Another scheduler (a container, a panel): its runs are recorded once there is an account.
        $check->recordedCron($db, time(), $wait);
    }

    private function pause(): void
    {
        $begun = HostPause::begin($this->root, $this->owner());
        $status = $begun ? InstallReport::DONE : InstallReport::ALREADY;
        $this->report->add('pause', $status, 'Its pages and API are paused');
    }

    private function resume(): void
    {
        $ended = HostPause::end($this->root);
        $status = $ended ? InstallReport::DONE : InstallReport::ALREADY;
        $this->report->add('pause', $status, 'Its pages and API are open');
    }

    /** Unconfirmed while the install cannot take one yet, so its host asks again. */
    private function licence(): void
    {
        $text = stream_get_contents($this->in, Bundle::MAX_FILE_BYTES + 1);
        try {
            $offer = Bundle::fromText($text === false ? '' : $text);
        } catch (\InvalidArgumentException $e) {
            throw new InstallProblem('licence', $e->getMessage());
        }
        $db = $this->connectThroughConfig();
        $licence = InstallLicence::of($db);
        if (InstallState::of($db) !== InstallState::Installed || !$licence->usable()) {
            $this->report->add('licence', InstallReport::UNCONFIRMED, $licence->usable()
                ? 'This install has no owner yet, so no tracking domain to be licensed for'
                : 'This version of Prosper202 does not use signed licences yet');

            return;
        }
        if ($this->saveTrackingDomain($db)) {
            $licence = InstallLicence::of($db);
        }
        $taken = $licence->take($offer);
        if ($taken->refused()) {
            throw new InstallProblem('licence', $taken->message);
        }
        $this->report->add(
            'licence',
            $taken->outcome === Taken::SAME ? InstallReport::ALREADY : InstallReport::DONE,
            $taken->message
        );
    }

    /** The host's --url, for an owner who has saved no tracking domain; a saved one stays. */
    private function saveTrackingDomain(\mysqli $db): bool
    {
        $url = $this->siteUrl();
        if ($url === null) {
            return false;
        }
        $domain = (string) preg_replace('#\A(https?://[^/]+).*\z#s', '$1', $url);
        $conn = new Connection($db);
        $stmt = $conn->prepareWrite(
            "UPDATE 202_users_pref SET user_tracking_domain = ? WHERE user_id = 1 AND user_tracking_domain = ''"
        );
        $conn->bind($stmt, 's', [$domain]);
        $saved = $conn->executeUpdate($stmt) > 0;
        if ($saved) {
            $this->report->add(
                'tracking-domain',
                InstallReport::DONE,
                "Saved as {$domain}, for its links and its licence"
            );
        }

        return $saved;
    }

    /** @return array{string, string}|null the ids of a hosting partner's tenant */
    private function tenant(): ?array
    {
        try {
            [$tenant, $deployment] = Identity::tenant(
                $this->options['tenant-id'] ?? '',
                $this->options['deployment-id'] ?? ''
            );
        } catch (\UnexpectedValueException) {
            throw new InstallProblem(
                'usage',
                '--tenant-id and --deployment-id go together: ten_ and dep_, each followed by 32 lower-case hex'
                    . ' characters.'
            );
        }

        return $tenant === null || $deployment === null ? null : [$tenant, $deployment];
    }

    private function upgrade(): void
    {
        $zip = $this->options['zip'] ?? null;
        if ($zip === null) {
            throw new InstallProblem(
                'upgrade',
                '--zip names no release.',
                'Download the release zip and pass its path.'
            );
        }
        if (!isset($this->options['backup-taken'])) {
            throw new InstallProblem(
                'upgrade',
                'An upgrade changes the database and cannot be undone, and no backup was confirmed.',
                'Back up the database and this directory, then add --backup-taken.'
            );
        }
        $signature = null;
        if (isset($this->options['signature-file'])) {
            $signature = @file_get_contents($this->options['signature-file']);
            if ($signature === false) {
                throw new InstallProblem('upgrade', 'The signature file could not be read.');
            }
        }
        WebUser::becomeOwnerOf($this->root . '/202-config/version.php');
        $db = $this->connectThroughConfig();
        if (InstallState::of($db) !== InstallState::Installed) {
            throw new InstallProblem('upgrade', 'This install has no owner yet, so there is nothing to upgrade.');
        }
        $upgrade = new TerminalUpgrade($this->root, $this->report);
        $upgrade->files($zip, $this->options['sha256'] ?? null, $signature);
        $upgrade->databaseInNewProcess();
    }

    private function upgradeDatabase(): void
    {
        WebUser::becomeOwnerOf($this->root . '/202-config/version.php');
        $db = $this->connectThroughConfig();
        if (InstallState::of($db) !== InstallState::Installed) {
            throw new InstallProblem('upgrade', 'This install has no owner yet, so there is nothing to upgrade.');
        }
        TerminalUpgrade::database();
        $this->report->add('upgrade', InstallReport::DONE, 'The database is ' . PROSPER202_VERSION);
        TerminalUpgrade::extensions($db, $this->report);
    }

    /** @return array{DatabaseTarget, list<string>} the settings asked for, and which of them were given */
    private function wantedDatabase(): array
    {
        $named = [];
        foreach (['host' => 'db-host', 'name' => 'db-name', 'user' => 'db-user'] as $setting => $option) {
            if (isset($this->options[$option])) {
                $named[] = $setting;
            }
        }
        $target = new DatabaseTarget(
            $this->options['db-host'] ?? 'localhost',
            $this->options['db-name'] ?? 'prosper202',
            $this->options['db-user'] ?? 'prosper202',
            $this->env['P202_DB_PASS'] ?? '',
            $this->options['db-read-host'] ?? '',
            $this->options['cache-host'] ?? 'localhost'
        );

        return [$target->checked(), $named];
    }

    /** For a new install only: one that runs on a sample value is told on its pages, and never stopped. */
    private function refuseSampleSecrets(DatabaseTarget $target): void
    {
        if ((new ConfigFile($this->root))->exists()) {
            return;
        }
        if (PlaceholderSecret::isPassword($target->pass)) {
            throw new InstallProblem(
                'database',
                'The database password is a sample value anyone can guess, so nothing was written.',
                'Give the database user a password of its own, and pass it in P202_DB_PASS.'
            );
        }
        $refusal = PlaceholderSecret::installRefusal($target->pass);
        if ($refusal !== null) {
            throw new InstallProblem('config', $refusal);
        }
    }

    private function provisioner(DatabaseTarget $wanted): DatabaseProvisioner
    {
        $config = new ConfigFile($this->root);
        $host = $config->exists() ? $config->read()->host : $wanted->host;
        $adminUser = $this->options['db-admin-user'] ?? null;
        if ($adminUser === null) {
            if ($wanted->pass === '' && !$config->exists()) {
                throw new InstallProblem(
                    'database',
                    'Nothing says how to reach the database.',
                    'Either pass --db-admin-user (its password in P202_DB_ADMIN_PASS; none is needed where root'
                        . ' signs in by socket) to have a database and a user made, or name a database you made with'
                        . ' --db-name and --db-user and put its password in P202_DB_PASS.'
                );
            }

            return new ExistingProvisioner();
        }
        if (preg_match('/\A[A-Za-z0-9_.-]{1,32}\z/', $adminUser) !== 1) {
            throw new InstallProblem('database', '--db-admin-user is not a database user name.');
        }
        try {
            $admin = DatabaseLogin::open('database', $host, $adminUser, $this->env['P202_DB_ADMIN_PASS'] ?? '');
        } catch (InstallProblem $e) {
            throw new InstallProblem(
                'database',
                "Could not sign in to the database at {$host} as {$adminUser}: " . $e->getMessage(),
                'Put its password in P202_DB_ADMIN_PASS, or run this as root where root signs in by socket.',
                $e->errno,
                $e
            );
        }

        return new AdminProvisioner($admin, $this->options['db-user-host'] ?? AdminProvisioner::userHostFor($host));
    }

    private function terminal(WebUser $owner): TerminalInstall
    {
        return new TerminalInstall($this->root, $owner, $this->report);
    }

    private function owner(): WebUser
    {
        return WebUser::resolve($this->options['web-user'] ?? null);
    }

    private function siteUrl(): ?string
    {
        $url = $this->options['url'] ?? null;
        if ($url === null) {
            return null;
        }
        if (preg_match('#\Ahttps?://[A-Za-z0-9.-]+(?::[0-9]{1,5})?(?:/[A-Za-z0-9._~/-]*)?\z#', $url) !== 1) {
            throw new InstallProblem('usage', "--url is not the site's address, such as https://track.example.com.");
        }

        return $url;
    }

    private function whole(string $option, int $default, int $least, int $most): int
    {
        $given = $this->options[$option] ?? null;
        if ($given === null) {
            return $default;
        }
        if (preg_match('/\A[0-9]{1,6}\z/', $given) !== 1 || (int) $given < $least || (int) $given > $most) {
            throw new InstallProblem('usage', "--{$option} is a whole number from {$least} to {$most}.");
        }

        return (int) $given;
    }

    private function loadVersion(): void
    {
        require_once $this->root . '/202-config/version.php';
    }

    /**
     * The app's functions and its own connection, as connect.php loads them.
     * connect.php itself is not: it starts a session and stops a run whose
     * database needs the upgrade this may be about to make.
     */
    private function connectThroughConfig(): \mysqli
    {
        global $db, $database, $dbname, $dbuser, $dbpass, $dbhost, $dbhostro, $mchost;

        $config = $this->root . '/202-config.php';
        if (!is_file($config)) {
            throw new InstallProblem(
                'config',
                "There is no 202-config.php in {$this->root}.",
                'Run the install first.'
            );
        }
        if (!is_readable($config)) {
            throw new InstallProblem(
                'config',
                '202-config.php may not be read by this user.',
                "Run this as the site's user, or as root."
            );
        }
        date_default_timezone_set('GMT');
        $_SESSION['user_timezone'] = 'UTC';
        mysqli_report(MYSQLI_REPORT_STRICT);
        $this->loadVersion();
        require_once $config;
        if (!$db instanceof \mysqli) {
            throw new InstallProblem(
                'database',
                'The database named in 202-config.php could not be reached with its user.'
            );
        }
        foreach (['functions-tracking202', 'functions', 'functions-auth', 'functions-install'] as $file) {
            require_once $this->root . '/202-config/' . $file . '.php';
        }
        DatabaseLogin::run($db, 'database', "SET SESSION sql_mode = ''", 'Setting the session');

        return $db;
    }

    private function fail(InstallProblem $problem, bool $json, int $status): int
    {
        if ($json) {
            if ($status !== self::USAGE) {
                $this->report->add($problem->step, InstallReport::FAILED, $problem->getMessage());
            }
            $error = ['step' => $problem->step, 'message' => $problem->getMessage(), 'hint' => $problem->hint];
            $answer = ['ok' => false, 'complete' => false, 'error' => $error] + $this->report->jsonSerialize();
            $encoded = json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $this->line($this->out, $encoded === false ? '{"ok":false,"complete":false}' : $encoded);

            return $status;
        }
        $this->line($this->err, "Error [{$problem->step}]: " . $problem->getMessage());
        if ($problem->hint !== '') {
            $this->line($this->err, 'Hint: ' . $problem->hint);
        }

        return $status;
    }

    /** What a person does next. */
    private function closing(): void
    {
        $facts = $this->report->jsonSerialize();
        $url = $facts['claim_url'] ?? null;
        $code = $facts['claim_code'] ?? null;
        if (is_string($url)) {
            $this->line($this->out, "\nCreate the first account at:\n  {$url}");
        } elseif (is_string($code)) {
            $this->line(
                $this->out,
                "\nCreate the first account: open 202-config/claim.php on the site and give this code:\n  {$code}"
            );
        }
    }

    /** @param resource $to */
    private function line($to, string $text): void
    {
        fwrite($to, $text . "\n");
    }

    /**
     * @param list<string> $values
     * @param list<string> $flags
     */
    private static function spell(array $values, array $flags): string
    {
        $spelled = array_map(static fn (string $name): string => "--{$name}=...", $values);
        foreach ([...$flags, 'json'] as $flag) {
            $spelled[] = "--{$flag}";
        }

        return implode(', ', $spelled);
    }

    private static function help(): string
    {
        $text = "Usage: php bin/p202-install COMMAND [--option=value ...] [--json]\n\n";
        foreach (self::COMMANDS as $name => [$values, $flags, $does]) {
            $text .= "  {$name}\n      {$does}\n      " . self::spell($values, $flags) . "\n";
        }

        return $text . "\nPasswords are read from the environment: P202_DB_PASS, P202_DB_ADMIN_PASS.\n"
            . 'Exit status: 0 done, 1 failed, 2 wrong usage, 3 done but something is unconfirmed.';
    }
}
