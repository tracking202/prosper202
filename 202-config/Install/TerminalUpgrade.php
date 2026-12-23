<?php

declare(strict_types=1);

namespace Prosper202\Install;

use Prosper202\Update\ReleaseFiles;
use Prosper202\Update\ReleaseSignature;

/**
 * An upgrade from a zip on this server: checked, newer, its files put in
 * place as the in-app upgrade does, then the database step in a new process,
 * which runs the new code. 202-config.php is not in a release, so it stays.
 */
final readonly class TerminalUpgrade
{
    private string $root;

    public function __construct(string $root, private InstallReport $report)
    {
        $this->root = rtrim($root, '/');
    }

    public function files(string $zipFile, ?string $sha256, ?string $signature): void
    {
        $claim = ReleaseFiles::claim($this->root);
        if ($claim['lock'] === null) {
            throw new InstallProblem('release', (string) $claim['problem']);
        }
        // The copy is what is checked and installed: the zip that was named
        // may be somewhere another user can swap it.
        $copy = $this->root . '/202-config/temp/upgrade-' . bin2hex(random_bytes(8)) . '.zip';
        try {
            if (!@copy($zipFile, $copy)) {
                throw new InstallProblem('release', 'The zip could not be copied into 202-config/temp.');
            }
            $checked = ReleaseCheck::verify($copy, $sha256, $signature);
            self::withoutDirectory($copy);
            $version = ReleaseSignature::zipVersion($copy);
            if ($version === null) {
                throw new InstallProblem('release', 'The zip does not say which version it is; nothing was changed.');
            }
            if (version_compare($version, PROSPER202_VERSION, '==')) {
                $this->report->add('release', InstallReport::ALREADY, "The files are {$version} already");

                return;
            }
            if (version_compare($version, PROSPER202_VERSION, '<')) {
                throw new InstallProblem(
                    'release',
                    "The zip is {$version}, older than this install's " . PROSPER202_VERSION . '; nothing was changed.'
                );
            }
            $result = ReleaseFiles::install($copy, $this->root);
            if (!$result['installed']) {
                throw new InstallProblem('release', (string) $result['problem']);
            }
            $this->report->add('release', InstallReport::DONE, "{$checked}. Files of {$version} are in place");
        } finally {
            if (is_file($copy)) {
                @unlink($copy);
            }
            $claim['lock']->release();
        }
    }

    /** The published zip holds one directory, prosper202/; the files are put in place without it. */
    private static function withoutDirectory(string $copy): void
    {
        $directory = 'prosper202/';
        $zip = new \ZipArchive();
        if ($zip->open($copy) !== true) {
            throw new InstallProblem('release', 'The release could not be opened as a zip; nothing was changed.');
        }
        if ($zip->locateName($directory . '202-config/version.php') === false) {
            $zip->close();

            return;
        }
        $done = true;
        for ($i = 0, $count = $zip->numFiles; $done && $i < $count; $i++) {
            $entry = $zip->getNameIndex($i);
            $done = is_string($entry) && str_starts_with($entry, $directory) && ($entry === $directory
                ? $zip->deleteIndex($i)
                : $zip->renameIndex($i, substr($entry, strlen($directory))));
        }
        if (!$zip->close() || !$done) {
            throw new InstallProblem('release', 'The zip is not a Prosper202 release; nothing was changed.');
        }
    }

    /** The database step, in a process that loads the files just put in place. */
    public function databaseInNewProcess(): void
    {
        $process = @proc_open(
            [PHP_BINARY, $this->root . '/bin/p202-install', 'upgrade-database'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new InstallProblem('upgrade', 'The database step could not be started.', self::again());
        }
        $said = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new InstallProblem(
                'upgrade',
                'The new files are in place, but the database step failed: ' . trim($said === false ? '' : $said),
                self::again()
            );
        }
        $this->report->add('upgrade', InstallReport::DONE, 'The database step ran');
    }

    /** In the new process: the ladder, whose answer is true only once the database is the code's version. */
    public static function database(): void
    {
        if (!upgrade_needed()) {
            return;
        }
        if (\UPGRADE::upgrade_databases('') !== true) {
            throw new InstallProblem('upgrade', \UPGRADE::$lastRunBusy
                ? 'Another upgrade of this database is running.'
                : implode(' ', \UPGRADE::failures()), self::again());
        }
    }

    private static function again(): string
    {
        return 'Run bin/p202-install upgrade-database once it is put right; it carries on from where it stopped.';
    }
}
