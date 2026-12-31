<?php

declare(strict_types=1);

namespace Prosper202\Install;

/**
 * The install's one crontab line. Every other line of the crontab is written
 * back as it was read. No shell is used: crontab is run by its own path with
 * its arguments as a list.
 */
final readonly class CronSchedule
{
    private const string TAG = '# prosper202 cron: ';

    private string $root;

    public function __construct(
        string $root,
        private WebUser $user,
        private string $php = PHP_BINARY,
        private string $crontab = 'crontab'
    ) {
        $this->root = rtrim($root, '/');
        foreach ([$this->root, $php] as $path) {
            // The line is read by a shell and by crontab, where % ends it.
            if (preg_match('#\A/[A-Za-z0-9/._+-]+\z#', $path) !== 1) {
                throw new InstallProblem(
                    'cron',
                    "The path {$path} cannot be written in a crontab line safely.",
                    'Add the cron job by hand: documentation/installing-from-a-terminal.md.'
                );
            }
        }
    }

    /**
     * Add the line, or leave the one that is there.
     *
     * @return array{added: bool, mark: string}
     */
    public function install(): array
    {
        $lines = $this->lines();
        $mark = $this->markIn($lines);
        if ($mark !== null) {
            return ['added' => false, 'mark' => $mark];
        }
        $mark = bin2hex(random_bytes(16));
        // A line of ours that is not as written (another PHP, edited) is replaced.
        $lines = array_values(array_filter($lines, fn (string $line): bool => !str_ends_with($line, $this->tag())));
        $lines[] = $this->line($mark);
        [$status, , $error] = $this->run(['-'], implode("\n", $lines) . "\n");
        if ($status !== 0) {
            throw new InstallProblem('cron', 'crontab refused the new line: ' . trim($error));
        }
        if ($this->markIn($this->lines()) !== $mark) {
            throw new InstallProblem('cron', 'crontab took the new line, but does not list it.');
        }

        return ['added' => true, 'mark' => $mark];
    }

    /** Take the install's line out again. @return bool whether there was one */
    public function remove(): bool
    {
        $lines = $this->lines();
        $kept = array_values(array_filter($lines, fn (string $line): bool => !str_ends_with($line, $this->tag())));
        if ($kept === $lines) {
            return false;
        }
        [$status, , $error] = $this->run(['-'], $kept === [] ? '' : implode("\n", $kept) . "\n");
        if ($status !== 0) {
            throw new InstallProblem('cron', 'crontab refused the change: ' . trim($error));
        }
        if ($this->markIn($this->lines()) !== null) {
            throw new InstallProblem('cron', 'crontab took the change, but still lists the line.');
        }

        return true;
    }

    /** The mark of the line that is installed, or null when there is none. */
    public function installedMark(): ?string
    {
        return $this->markIn($this->lines());
    }

    /** Wait until the line has run at or after $since. */
    public function waitUntilRun(string $mark, int $since, int $seconds): bool
    {
        $deadline = time() + $seconds;
        while (true) {
            $seen = CronSighting::lastRun($this->root, $mark);
            if ($seen !== null && $seen >= $since) {
                return true;
            }
            if (time() >= $deadline) {
                return false;
            }
            sleep(1);
        }
    }

    private function line(string $mark): string
    {
        return '* * * * * ' . CronSighting::VARIABLE . "={$mark} {$this->php} {$this->root}/202-cronjobs/index.php"
            . ' >/dev/null 2>&1 ' . $this->tag();
    }

    /** Names the install, so two on one server each have their line. */
    private function tag(): string
    {
        return self::TAG . $this->root;
    }

    /** @param list<string> $lines */
    private function markIn(array $lines): ?string
    {
        foreach ($lines as $line) {
            $found = preg_match('/ ' . CronSighting::VARIABLE . '=([0-9a-f]{32}) /', $line, $m) === 1;
            if ($found && $line === $this->line($m[1])) {
                return $m[1];
            }
        }

        return null;
    }

    /** @return list<string> */
    private function lines(): array
    {
        [$status, $output, $error] = $this->run(['-l'], '');
        if ($status !== 0) {
            // "no crontab for user" is an empty one; anything else is not known to be.
            if (stripos($error, 'no crontab') !== false) {
                return [];
            }
            throw new InstallProblem('cron', 'The crontab could not be read, so it was not changed: ' . trim($error));
        }

        return $output === '' ? [] : explode("\n", rtrim($output, "\n"));
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string} status, stdout, stderr
     */
    private function run(array $arguments, string $input): array
    {
        $as = $this->user->name === null ? [] : ['-u', $this->user->name];
        $error = tmpfile();
        if ($error === false) {
            throw new InstallProblem('cron', 'PHP could not make a temporary file.');
        }
        $process = @proc_open(
            [$this->crontab, ...$as, ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $error],
            $pipes
        );
        if (!is_resource($process)) {
            fclose($error);
            throw new InstallProblem(
                'cron',
                'This server has no crontab command.',
                'Install cron, or have the server\'s scheduler run 202-cronjobs/index.php every minute.'
            );
        }
        $sent = $input === '' || fwrite($pipes[0], $input) === strlen($input);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        rewind($error);
        $said = stream_get_contents($error);
        fclose($error);
        if (!$sent || $output === false) {
            throw new InstallProblem('cron', 'crontab stopped before it was done; check it with crontab -l.');
        }

        return [$status, $output, $said === false ? '' : $said];
    }
}
