<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

/** bin/p202-upgrade-plan. */
final class PlanCli
{
    private const string USAGE = <<<'TEXT'
        Usage: bin/p202-upgrade-plan [--json] [--schema=FILE] [--save-schema=FILE] [--check=FILE]

        Says what upgrading this install's database to this version will change. It
        only reads: it writes nothing and takes no lock.

          --json          the plan as JSON; keep it to compare later with --check
          --schema        plan from a schema saved earlier, without a database
          --save-schema   save what was read of the database (its tables and
                          columns, none of its rows) to plan from elsewhere
          --check         whether a plan kept with --json still holds

        Exit status: 0 nothing is in the way, 1 something is, 2 wrong usage,
        3 the database, the files or the saved file could not be read.

        TEXT;

    /**
     * @param list<string> $arguments
     * @return int the exit status
     */
    public static function run(string $root, array $arguments): int
    {
        $options = ['schema' => null, 'save-schema' => null, 'check' => null];
        $json = false;
        foreach ($arguments as $argument) {
            if ($argument === '--help' || $argument === '-h') {
                echo self::USAGE;

                return 0;
            }
            if ($argument === '--json') {
                $json = true;
            } elseif (preg_match('/\A--([a-z-]+)=(.+)\z/s', $argument, $m) === 1 && array_key_exists($m[1], $options)) {
                $options[$m[1]] = $m[2];
            } else {
                return self::fail('Not an option: ' . $argument . "\n\n" . self::USAGE, 2);
            }
        }
        if ($options['schema'] !== null && $options['save-schema'] !== null) {
            return self::fail("--schema and --save-schema do not go together: a saved schema is saved already.\n", 2);
        }

        try {
            $live = $options['schema'] === null ? self::readInstall($root)
                : LiveSchema::fromArray(self::readJson($options['schema']));
            $target = Target::onDisk($root);
            if ($options['save-schema'] !== null) {
                self::save($options['save-schema'], $live->toArray());
            }
            if ($options['check'] !== null) {
                $stale = Plan::fromArray(self::readJson($options['check']))->staleness($live, $target);
                echo $json ? self::json(['holds' => $stale === null, 'why' => $stale]) : ($stale === null
                    ? "The plan still holds.\n" : 'The plan is out of date: ' . $stale . ". Make a new one.\n");

                return $stale === null ? 0 : 1;
            }
            $plan = Planner::plan($live, $target);
        } catch (UnreadableSchema | UnreadablePlan | \RuntimeException $e) {
            return self::fail($e->getMessage() . "\n", 3);
        }
        echo $json ? self::json($plan->toArray()) : self::words($plan);

        return $plan->mayRun() || ($plan->state === State::Current) ? 0 : 1;
    }

    private static function readInstall(string $root): LiveSchema
    {
        $source = @file_get_contents($root . '/202-config.php');
        if ($source === false) {
            throw new \RuntimeException('202-config.php is missing or cannot be read by this user');
        }
        $config = p202_setup_config_values($source);
        if (!isset($config['dbhost'], $config['dbuser'], $config['dbname'])) {
            throw new \RuntimeException('202-config.php names no database in the form setup writes');
        }
        try {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $db = new \mysqli();
            // The server itself refuses a write on this connection.
            $db->options(MYSQLI_INIT_COMMAND, 'SET SESSION TRANSACTION READ ONLY');
            $db->real_connect($config['dbhost'], $config['dbuser'], $config['dbpass'] ?? '', $config['dbname']);
            $db->set_charset('utf8mb4');
            $live = LiveSchema::read($db);
            $db->close();
        } catch (\mysqli_sql_exception $e) {
            throw new \RuntimeException(
                'the database could not be read [errno ' . $e->getCode() . ']: ' . $e->getMessage(),
                0,
                $e
            );
        }

        return $live;
    }

    /** @return array<mixed> */
    private static function readJson(string $file): array
    {
        $text = @file_get_contents($file);
        if ($text === false) {
            throw new \RuntimeException($file . ' could not be read');
        }
        $data = json_decode($text, true);
        if (!is_array($data)) {
            throw new \RuntimeException($file . ' is not JSON this writes: ' . json_last_error_msg());
        }

        return $data;
    }

    /** @param array<mixed> $data */
    private static function save(string $file, array $data): void
    {
        if (@file_put_contents($file, self::json($data)) === false) {
            throw new \RuntimeException($file . ' could not be written');
        }
    }

    /** @param array<mixed> $data */
    private static function json(array $data): string
    {
        return json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                | JSON_INVALID_UTF8_SUBSTITUTE
        ) . "\n";
    }

    private static function words(Plan $plan): string
    {
        $out = [$plan->why, ''];
        if ($plan->operations !== []) {
            $changes = $backups = $stops = $slow = $rewritten = [];
            foreach ($plan->operations as $operation) {
                foreach ($operation->changes as $change) {
                    $changes[$change->what] = ($changes[$change->what] ?? 0) + 1;
                    if ($change->rows > 0 && $change->work !== Change::METADATA) {
                        $slow[] = [
                            $change->bytes,
                            $change->say() . ' (' . $change->work . ', about ' . number_format($change->rows)
                                . ' rows)',
                        ];
                    }
                }
                foreach ($operation->rewrites as $table => $rewrite) {
                    if ($rewrite['rows'] > 0) {
                        $rewritten[] = [
                            $rewrite['rows'],
                            $table . ', about ' . number_format($rewrite['rows']) . ' rows: ' . $rewrite['what'],
                        ];
                    }
                }
                if ($operation->needsBackup) {
                    $backups[] = $operation->id . ': ' . $operation->title;
                }
                if ($operation->stopsOldVersion !== null) {
                    $stops[] = $operation->id . ': ' . $operation->stopsOldVersion;
                }
            }
            $counted = implode(
                ', ',
                array_map(static fn (string $what, int $n): string => $what . ' ' . $n, array_keys($changes), $changes)
            );
            $out[] = 'Upgrading to ' . $plan->target->version . ' takes ' . count($plan->operations) . ' operations: '
                . ($counted === '' ? 'no change to a table' : $counted) . '.';
            if (!$plan->described) {
                $out[] = 'What the steps before ' . Ladder::DESCRIBED_FROM
                    . ' change is not written down, so this list is not all of it.';
            }
            $most = static fn (array $a, array $b): int => $b[0] <=> $a[0];
            usort($slow, $most);
            usort($rewritten, $most);
            $out = [...$out, '', ...self::part('What takes longest, largest table first', array_column($slow, 1)),
                ...self::part('Rows it may write to', array_column($rewritten, 1)),
                ...self::part('Only a backup brings back what these change', $backups),
                ...self::part('The version before cannot go on working beside it after these', $stops)];
        }
        $say = static fn (Difference $d): string => $d->table . ' ' . $d->part . ' ' . $d->name . ': '
            . ($d->live ?? 'not there')
            . ($d->wanted === null ? '' : ', this version has ' . $d->wanted) . '. ' . $d->why;
        $out = [...$out, ...self::part('IN THE WAY: nothing may run until this is settled', $plan->blockers),
            ...self::part(
                'Not as this version needs it, and the upgrade does not mend it',
                array_map($say, $plan->left)
            ),
            ...self::part('Your own changes, which are kept', array_map($say, $plan->customizations)),
            ...self::part('Tables this version does not know, which are kept', $plan->otherTables),
            ...self::part('Views, triggers and foreign keys of your own, which are kept', $plan->attached)];

        return rtrim(implode("\n", $out)) . "\n";
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private static function part(string $title, array $lines): array
    {
        if ($lines === []) {
            return [];
        }
        $shown = array_slice($lines, 0, 12);
        $more = count($lines) - count($shown);

        return [$title . ':', ...array_map(static fn (string $l): string => '  ' . $l, $shown),
            ...($more > 0 ? ['  and ' . $more . ' more: --json lists them all'] : []), ''];
    }

    private static function fail(string $message, int $status): int
    {
        fwrite(STDERR, $message);

        return $status;
    }
}
