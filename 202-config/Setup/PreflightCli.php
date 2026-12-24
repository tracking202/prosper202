<?php

declare(strict_types=1);

namespace Prosper202\Setup;

/** bin/p202-preflight, once PHP is known to be new enough. */
final class PreflightCli
{
    /**
     * @param list<string> $arguments
     * @return int the exit status
     */
    public static function run(string $root, array $arguments): int
    {
        $usage = <<<'TEXT'
            Usage: bin/p202-preflight [--url=https://your-domain.com] [--json]
                                      [--db-host=HOST --db-user=USER]

              --url       where the install will answer; without it DNS, the domain
                          and HTTPS are not checked
              --json      the report as JSON
              --db-host   the database server to check when there is no 202-config.php
              --db-user   its user; the password is read from P202_PREFLIGHT_DB_PASS

            Exit status: 0 ready, 1 not ready, 3 a required check could not run, 2 wrong usage.

            TEXT;
        $options = ['url' => null, 'db-host' => null, 'db-user' => null];
        $json = false;
        foreach ($arguments as $argument) {
            if ($argument === '--help' || $argument === '-h') {
                echo $usage;
                return 0;
            }
            if ($argument === '--json') {
                $json = true;
                continue;
            }
            $known = preg_match('/^--([a-z-]+)=(.+)$/sD', $argument, $m) === 1 && array_key_exists($m[1], $options);
            if (!$known) {
                fwrite(STDERR, "Not an option: {$argument}\n\n{$usage}");
                return 2;
            }
            $options[$m[1]] = $m[2];
        }
        if ($options['url'] !== null && Preflight::url($options['url']) === null) {
            fwrite(STDERR, "--url is not a web address such as https://your-domain.com: {$options['url']}\n");
            return 2;
        }
        if (($options['db-host'] === null) !== ($options['db-user'] === null)) {
            fwrite(STDERR, "--db-host and --db-user go together.\n");
            return 2;
        }

        $database = null;
        if ($options['db-host'] !== null && $options['db-user'] !== null) {
            $database = [
                'host' => $options['db-host'],
                'user' => $options['db-user'],
                'pass' => (string) getenv('P202_PREFLIGHT_DB_PASS'),
                'name' => '',
            ];
        } elseif (is_file($root . '/202-config.php')) {
            $source = @file_get_contents($root . '/202-config.php');
            $config = $source === false ? [] : p202_setup_config_values($source);
            if (!isset($config['dbhost'], $config['dbuser'])) {
                $why = $source === false ? 'cannot be read by this user' : 'names no database in the form setup writes';
                fwrite(STDERR, '202-config.php ' . $why . ". Name the database with --db-host and --db-user.\n");
                return 2;
            }
            $database = [
                'host' => $config['dbhost'],
                'user' => $config['dbuser'],
                'pass' => $config['dbpass'] ?? '',
                'name' => $config['dbname'] ?? '',
            ];
        }

        $report = (new Preflight(new PreflightProbe($root, $database), $options['url']))->report();
        if ($json) {
            echo json_encode(
                $report,
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            ), "\n";
        } else {
            $words = [
                Preflight::PASS => 'ok',
                Preflight::WARN => 'WARNING',
                Preflight::FAIL => 'FAIL',
                Preflight::NOT_RUN => 'NOT RUN',
            ];
            foreach ($report['checks'] as $check) {
                echo str_pad($words[$check['status']], 9) . $check['label'] . ': ' . $check['observed'] . "\n";
                if ($check['message'] !== '') {
                    echo '         ' . wordwrap($check['message'], 100, "\n         ") . "\n";
                }
            }
            echo "\n" . match ($report['verdict']) {
                Preflight::READY => 'Ready: this server can run Prosper202.',
                Preflight::NOT_READY => 'Not ready: fix what is marked FAIL.',
                default => 'Not known yet: a required check could not run. Nothing that ran failed.',
            } . "\n";
        }

        return match ($report['verdict']) {
            Preflight::READY => 0,
            Preflight::NOT_READY => 1,
            default => 3,
        };
    }
}
