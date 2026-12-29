<?php

declare(strict_types=1);

namespace Prosper202\Install;

use Prosper202\Database\Connection;
use Prosper202\Extension\ExtensionUpkeep;
use Prosper202\Update\ReleaseFileList;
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
            $changed = ReleaseFileList::changed($this->root);
            $result = ReleaseFiles::install($copy, $this->root);
            if (!$result['installed']) {
                throw new InstallProblem('release', (string) $result['problem']);
            }
            $this->report->add('release', InstallReport::DONE, "{$checked}. Files of {$version} are in place");
            if ($changed !== null) {
                $this->report->set('core_files_changed', count($changed));
            }
            if ($changed !== null && $changed !== []) {
                $this->report->add('release-files', InstallReport::DONE, count($changed) . ' files had been changed or'
                    . ' deleted here since the last release and were replaced: ' . ReleaseFileList::named($changed));
            }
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
        $log = tmpfile();
        $process = $log === false ? false : @proc_open(
            [PHP_BINARY, $this->root . '/bin/p202-install', 'upgrade-database', '--json'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $log],
            $pipes
        );
        if (!is_resource($process)) {
            throw new InstallProblem('upgrade', 'The database step could not be started.', self::again());
        }
        $said = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        $answer = json_decode($said === false ? '' : $said, true);
        if (!is_array($answer) || ($answer['ok'] ?? null) !== true) {
            throw new InstallProblem(
                'upgrade',
                'The new files are in place, but the database step failed: '
                    . (is_string($answer['error']['message'] ?? null) ? $answer['error']['message']
                        : "it ended with status {$status} and no answer. " . self::written($log)),
                self::again()
            );
        }
        $this->report->add('upgrade', InstallReport::DONE, 'The database step ran');
        foreach (is_array($answer['steps'] ?? null) ? $answer['steps'] : [] as $step) {
            if (($step['step'] ?? null) === 'extensions' && is_string($step['status'] ?? null)) {
                $this->report->add('extensions', $step['status'], (string) ($step['detail'] ?? ''));
            }
        }
        foreach (['extensions_enabled', 'extensions_failing'] as $count) {
            if (is_int($answer[$count] ?? null)) {
                $this->report->set($count, $answer[$count]);
            }
        }
    }

    /**
     * What the process wrote, by the file's name: this handle's own position
     * was moved by the process, unseen, and a seek back to 0 does nothing.
     *
     * @param resource $log
     */
    private static function written($log): string
    {
        return trim((string) @file_get_contents((string) stream_get_meta_data($log)['uri'], false, null, 0, 500));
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

    /** What the upgrade meant for the extensions. It stands whatever they do. */
    public static function extensions(\mysqli $db, InstallReport $report): void
    {
        try {
            ['enabled' => $enabled, 'failing' => $failing] = ExtensionUpkeep::after(new Connection($db), time());
        } catch (\Throwable $e) {
            $report->add(
                'extensions',
                InstallReport::UNCONFIRMED,
                'The extensions were not all checked: ' . $e->getMessage()
            );

            return;
        }
        $report->set('extensions_enabled', $enabled);
        $report->set('extensions_failing', $failing);
        if ($enabled > 0) {
            $report->add(
                'extensions',
                $failing === 0 ? InstallReport::DONE : InstallReport::UNCONFIRMED,
                $failing === 0 ? "All {$enabled} extensions work with this version"
                    : "{$failing} of {$enabled} extensions do not work now; My Account › Extensions says why"
            );
        }
    }

    private static function again(): string
    {
        return 'Run bin/p202-install upgrade-database once it is put right; it carries on from where it stopped.';
    }
}
