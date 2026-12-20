<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Tests\TestCase;

/**
 * ForbidStringCastOfRequestParamRule, run through the committed
 * phpstan.neon.dist (so an unregistered rule fails here) over a fixture tree
 * that plants a string cast of a request value in every shape the rule claims
 * to cover, beside the reads it must leave alone: a value checked with
 * is_string() or is_scalar() first, which cannot be a list, and $params
 * outside the api/ directory, a name that says nothing there. Lines ending in
 * `// REPORT` must be reported, once each; no other line may be.
 *
 * @group phpstan
 */
final class StringCastOfRequestParamRuleTest extends TestCase
{
    private const IDENTIFIER = 'prosper202.stringCastOfRequestParam';

    private const FIXTURE = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Api\V3\StringCastFixture;

        final class Fixture
        {
            /**
             * @param array<string, mixed> $params
             * @param array<string, mixed> $queryParams
             * @return list<mixed>
             */
            public function reported(array $params, array $queryParams, string $key): array
            {
                $out = [];
                $out[] = (string) $params['name'];                       // REPORT
                $out[] = (string)($params['name'] ?? '');                // REPORT
                $out[] = trim((string) ($params['q'] ?? ''));            // REPORT
                $out[] = strval($params['status']);                      // REPORT
                $out[] = \strval($queryParams['cursor'] ?? '');          // REPORT
                $out[] = (string) $params['a']['b'];                     // REPORT
                $out[] = (string) $params[$key];                         // REPORT
                $out[] = (string) $_GET['name'];                         // REPORT
                $out[] = (string) $_POST['name'];                        // REPORT
                $out[] = (string) $_REQUEST['name'];                     // REPORT
                $out[] = (string) $_COOKIE['name'];                      // REPORT
                $out[] = static fn (array $params): string => (string) $params['in_a_closure']; // REPORT

                return $out;
            }

            /**
             * @param array<string, mixed> $params
             * @param array<string, mixed> $payload
             * @param array<string, mixed> $options
             * @return list<mixed>
             */
            public function notReported(array $params, array $payload, array $options, int $id): array
            {
                $out = [];
                $out[] = (string) $payload['name'];
                $out[] = (string) $options['name'];
                $out[] = (string) $id;
                $out[] = (int) $params['limit'] > 0;
                $out[] = strval(12);
                $out[] = (string) count($params);
                $out[] = is_string($params['name'] ?? null) ? (string) $params['name'] : '';
                $out[] = is_scalar($params['n']) ? (string) $params['n'] : '';
                $out[] = is_int($params['n']) || is_float($params['n']) ? (string) $params['n'] : '';
                if (is_numeric($_GET['amount'] ?? null)) {
                    $out[] = (string) $_GET['amount'];
                }
                $name = $params['name'] ?? '';
                $out[] = $name;

                return $out;
            }
        }
        PHP;

    private const OUTSIDE = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Prosper202\StringCastFixture;

        final class Outside
        {
            /** @param array<string, mixed> $params */
            public function notInTheApiTree(array $params): string
            {
                return (string) $params['name'];
            }

            /** @return list<mixed> */
            public function aPagesPost(): array
            {
                $out = [];
                $out[] = (string) ($_POST['provider'] ?? '');          // REPORT
                $out[] = strval($_GET['q']);                           // REPORT
                $out[] = trim((string) $_REQUEST['name']);             // REPORT
                $out[] = (string) ($_COOKIE['user_api'] ?? '');        // REPORT
                $out[] = (string) ($_POST['crm']['city'] ?? '');       // REPORT
                $out[] = is_string($_POST['provider'] ?? null) ? (string) $_POST['provider'] : '';
                $out[] = (int) ($_POST['webhook_id'] ?? 0);

                return $out;
            }
        }
        PHP;

    /** @var list<string> */
    private array $scratch = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->scratch) as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
        $this->scratch = [];
        parent::tearDown();
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return array<string, list<int>> file => the lines this rule reported */
    private function reportedIn(string $path): array
    {
        $binary = null;
        foreach (['/vendor/bin/phpstan', '/phpstan.phar'] as $candidate) {
            if (is_file($this->repoRoot() . $candidate)) {
                $binary = $this->repoRoot() . $candidate;
                break;
            }
        }
        if ($binary === null) {
            $this->markTestSkipped('Neither vendor/bin/phpstan nor phpstan.phar is present, so the rule is NOT being checked by this run.');
        }

        $errorLog = (string) tempnam(sys_get_temp_dir(), 'p202-strcast-stderr-');
        $this->scratch[] = $errorLog;
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $binary, 'analyse', '-c', 'phpstan.neon.dist', '--no-progress', '--error-format=json', '--memory-limit=1G', $path],
            [1 => ['pipe', 'w'], 2 => ['file', $errorLog, 'w']],
            $pipes,
            $this->repoRoot()
        );
        $this->assertIsResource($process, 'could not start PHPStan');
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        $decoded = json_decode($stdout, true);
        // No JSON is a crashed run, never "no findings" (CLAUDE.md #11).
        $this->assertIsArray($decoded, "PHPStan produced no JSON report.\nstdout: $stdout\nstderr: " . file_get_contents($errorLog));
        $this->assertArrayHasKey('files', $decoded, 'PHPStan report has no files section: ' . $stdout);

        $found = [];
        foreach ($decoded['files'] as $file => $report) {
            foreach ($report['messages'] as $message) {
                if (($message['identifier'] ?? '') === self::IDENTIFIER) {
                    $found[(string) $file][] = (int) $message['line'];
                }
            }
        }
        foreach ($found as &$lines) {
            sort($lines);
        }
        unset($lines);

        return $found;
    }

    private function write(string $path, string $contents): void
    {
        $this->assertNotFalse(file_put_contents($path, $contents));
        $this->scratch[] = $path;
    }

    private function mkdir(string $path): void
    {
        $this->assertTrue(mkdir($path, 0o700));
        $this->scratch[] = $path;
    }

    public function testEveryPlantedShapeIsReportedOnceAndNothingElseIs(): void
    {
        // A Prosper202 tree in miniature: api/ beside 202-config/, and a
        // file outside api/ carrying the same defect. Resolved, as PHPStan
        // names files (macOS's /var is /private/var).
        $root = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()) . '/p202-strcast-' . bin2hex(random_bytes(6));
        $this->mkdir($root);
        $this->mkdir($root . '/202-config');
        $this->mkdir($root . '/api');
        $this->mkdir($root . '/lib');
        $fixture = $root . '/api/Fixture.php';
        $outside = $root . '/lib/Outside.php';
        $this->write($fixture, self::FIXTURE);
        $this->write($outside, self::OUTSIDE);

        $expected = [];
        foreach ([$fixture, $outside] as $file) {
            foreach (explode("\n", (string) file_get_contents($file)) as $index => $line) {
                if (str_contains($line, '// REPORT')) {
                    $expected[realpath($file) ?: $file][] = $index + 1;
                }
            }
        }
        $this->assertSame([12, 5], array_map('count', array_values($expected)), 'the fixture lost some of its planted defects');

        $found = $this->reportedIn($root);
        ksort($expected);
        ksort($found);
        $this->assertSame($expected, $found, 'the rule did not report exactly the planted defects, once each');
    }

    public function testTheRuleIsRegisteredInTheCommittedConfig(): void
    {
        $config = (string) file_get_contents($this->repoRoot() . '/phpstan.neon.dist');
        $this->assertSame(
            1,
            preg_match('#^\s*-\s*\\\\?Prosper202\\\\PHPStan\\\\Rules\\\\ForbidStringCastOfRequestParamRule\s*$#m', $config),
            'ForbidStringCastOfRequestParamRule is not a live entry in phpstan.neon.dist\'s rules list; an unregistered rule never runs.'
        );
    }
}
