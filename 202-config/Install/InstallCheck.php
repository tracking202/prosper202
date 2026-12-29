<?php

declare(strict_types=1);

namespace Prosper202\Install;

use Prosper202\Setup\TestAccount;
use Prosper202\Update\ReleaseFileList;

/** Whether an install is as it should be. Changes nothing. */
final readonly class InstallCheck
{
    public function __construct(private string $root, private InstallReport $report)
    {
    }

    public function configuration(): DatabaseTarget
    {
        $config = new ConfigFile($this->root);
        if (!$config->exists()) {
            throw new InstallProblem(
                'config',
                "There is no 202-config.php in {$this->root}.",
                'Run the install first.'
            );
        }
        $target = $config->read();
        $mode = @fileperms($config->path);
        if ($mode === false) {
            throw new InstallProblem('config', 'The mode of 202-config.php could not be read.');
        }
        if (($mode & 0007) !== 0) {
            $this->report->add('config', InstallReport::FAILED, sprintf(
                '202-config.php holds the database password and every user of the server may read it (mode %04o):'
                    . ' chmod 640',
                $mode & 0777
            ));
        } else {
            $this->report->add('config', InstallReport::DONE, '202-config.php is private');
        }

        return $target;
    }

    public function database(\mysqli $db): InstallState
    {
        $result = DatabaseLogin::run($db, 'database', 'SHOW GRANTS', "Reading the user's grants");
        $global = [];
        while ($result instanceof \mysqli_result && ($row = $result->fetch_row()) !== null) {
            $grant = (string) $row[0];
            if (preg_match('/\AGRANT (.+?) ON \*\.\*/', $grant, $m) === 1 && $m[1] !== 'USAGE') {
                $global[] = $m[1];
            }
        }
        $this->report->add(
            'database-user',
            $global === [] ? InstallReport::DONE : InstallReport::FAILED,
            $global === []
                ? 'The database user has no privilege on the whole server'
                : 'The database user may act on every database of the server; give Prosper202 one of its own'
        );
        $state = InstallState::of($db);
        $this->report->set('installed', $state === InstallState::Installed);
        $this->report->add('schema', match ($state) {
            InstallState::Empty => InstallReport::FAILED,
            InstallState::Unclaimed => InstallReport::UNCONFIRMED,
            InstallState::Installed => InstallReport::DONE,
        }, match ($state) {
            InstallState::Empty => 'The database has no Prosper202 tables',
            InstallState::Unclaimed => 'The tables are there; the owner has not created the first account yet',
            InstallState::Installed => 'The tables and the owner are there',
        });

        return $state;
    }

    /** Whether what runs is what was released. An install that was not made from a release zip is not asked. */
    public function releaseFiles(): void
    {
        $changed = ReleaseFileList::changed($this->root);
        if ($changed === null) {
            return;
        }
        $this->report->set('core_files_changed', count($changed));
        $this->report->add(
            'release-files',
            $changed === [] ? InstallReport::DONE : InstallReport::UNCONFIRMED,
            $changed === [] ? "Every file of the application is the release's" : count($changed)
                . ' files of the application are not as they were released: ' . ReleaseFileList::named($changed)
                . '. An upgrade puts the release\'s own in their place'
        );
    }

    /** An install is in use from here on; until then it only runs. */
    public function firstClick(\mysqli $db): void
    {
        $result = DatabaseLogin::run(
            $db,
            'first-click',
            // One row an account, from the (user_id, click_time) index; ids are not in time order.
            'SELECT user_id, MIN(click_time) AS earliest FROM 202_clicks GROUP BY user_id',
            'Reading the first click'
        );
        // A tracking check's click is not the install in use.
        $rows = array_filter(
            $result instanceof \mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [],
            static fn (array $row): bool => TestAccount::operatorOf((int) $row['user_id']) === null
        );
        $this->report->set(
            'first_click_at',
            $rows === [] ? null : gmdate('Y-m-d\TH:i:s\Z', min(array_map(intval(...), array_column($rows, 'earliest'))))
        );
    }

    /** The runs another scheduler makes, which 202-cronjobs/index.php records once there is an account. */
    public function recordedCron(\mysqli $db, int $now, int $waitSeconds): void
    {
        $deadline = $now + $waitSeconds;
        do {
            $result = DatabaseLogin::run(
                $db,
                'cron-run',
                'SELECT last_execution_time FROM 202_cronjob_logs WHERE id = 1',
                "Reading the cron job's last run"
            );
            $row = $result instanceof \mysqli_result ? $result->fetch_assoc() : null;
            $last = is_array($row) ? (int) $row['last_execution_time'] : 0;
            if ($last >= $now - 180) {
                $this->report->add('cron-run', InstallReport::DONE, 'Ran within the last three minutes');

                return;
            }
            sleep(1);
        } while (time() < $deadline);
        $this->report->add('cron-run', InstallReport::UNCONFIRMED, $last > 0
            ? 'Last ran at ' . gmdate('Y-m-d H:i', $last) . ' UTC; nothing has run it since'
            : 'Never seen to run; reports need 202-cronjobs/index.php every minute');
    }

    /** @param string $stored the version the database says it is */
    public function version(string $stored): void
    {
        $same = $stored === PROSPER202_VERSION;
        $this->report->set('version', PROSPER202_VERSION);
        $this->report->add('version', $same ? InstallReport::DONE : InstallReport::FAILED, $same
            ? 'Code and database are ' . PROSPER202_VERSION
            : 'The code is ' . PROSPER202_VERSION . " and the database {$stored}: the upgrade has not run");
    }
}
