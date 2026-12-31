<?php

declare(strict_types=1);

namespace Tests\Preflight;

use PHPUnit\Framework\TestCase;
use Prosper202\Setup\Preflight;
use Prosper202\Setup\PreflightProbe;

/**
 * Preflight's answers, one server at a time: what passes, what fails, and
 * that a check which could not run is `not_run` and never lets the report
 * say ready.
 */
final class PreflightTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /** @param array<string, mixed> $answers over a server where everything is right */
    private static function report(array $answers = [], ?string $url = 'https://track.example.com'): array
    {
        require_once dirname(__DIR__, 2) . '/202-config/version.php';
        $probe = new class ($answers) extends PreflightProbe {
            /** @param array<string, mixed> $answers */
            public function __construct(private array $answers)
            {
                parent::__construct('/nowhere', null, true);
            }

            private function answer(string $of, mixed $right): mixed
            {
                return array_key_exists($of, $this->answers) ? $this->answers[$of] : $right;
            }

            public function now(): int
            {
                return PreflightTest::now();
            }

            public function phpVersion(): string
            {
                return $this->answer('php', '8.4.21');
            }

            public function hasExtension(string $name): bool
            {
                return !in_array($name, $this->answer('missing', []), true);
            }

            public function memoryLimit(): ?int
            {
                return $this->answer('memory_limit', -1);
            }

            public function isRoot(): ?bool
            {
                return $this->answer('root', false);
            }

            public function user(): ?string
            {
                return 'www-data';
            }

            public function database(): ?array
            {
                return $this->answer('database', ['info' => '8.4.9', 'error' => null, 'partitioning' => true]);
            }

            public function isConfigured(): bool
            {
                return $this->answer('configured', false);
            }

            public function hasDependencies(): bool
            {
                return $this->answer('vendor', true);
            }

            public function isWritable(string $path): bool
            {
                return !in_array($path, $this->answer('closed', []), true);
            }

            public function freeDisk(): ?int
            {
                return $this->answer('disk', 50 << 30);
            }

            public function serverMemory(): ?int
            {
                return $this->answer('memory', 4 << 30);
            }

            public function addresses(string $host): array
            {
                return $this->answer('dns', ['addresses' => ['203.0.113.7'], 'error' => null]);
            }

            public function fetchProof(string $url): array
            {
                return $this->answer('proof', []) + ['served' => true, 'message' => '', 'tls_error' => null,
                    'certificate_expires' => PreflightTest::now() + 60 * 86400];
            }

            public function crontab(): array
            {
                return $this->answer('cron', ['allowed' => true, 'message' => '']);
            }
        };

        return (new Preflight($probe, $url))->report();
    }

    public static function now(): int
    {
        return self::NOW;
    }

    /** @return array{status: string, required: bool, message: string, observed: string} */
    private static function check(array $report, string $id): array
    {
        $found = array_column($report['checks'], null, 'id');
        self::assertArrayHasKey($id, $found);

        return $found[$id];
    }

    public function testAServerWithEverythingIsReady(): void
    {
        $report = self::report();
        self::assertSame(['pass'], array_values(array_unique(array_column($report['checks'], 'status'))));
        self::assertSame('ready', $report['verdict']);
        self::assertFalse(Preflight::stopsInstall($report['checks']));
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', self::NOW), $report['generated_at']);
        self::assertSame(PROSPER202_VERSION, $report['prosper202_version']);
        self::assertSame(count($report['checks']), count(array_unique(array_column($report['checks'], 'id'))));
    }

    /**
     * Answers, check, status, verdict, and whether it stops the install.
     *
     * @return array<string, array{array<string, mixed>, string, string, string, bool}>
     */
    public static function oneThingWrong(): array
    {
        $db = static fn (?string $info, ?bool $partitioning = true, ?string $error = null): array
            => ['database' => ['info' => $info, 'error' => $error, 'partitioning' => $partitioning]];
        $unserved = ['served' => null, 'message' => 'no route', 'certificate_expires' => null];

        return [
            'old PHP' => [['php' => '8.2.30'], 'php_version', 'fail', 'not_ready', true],
            'PHP no CI job runs' => [['php' => '8.9.1'], 'php_version', 'warn', 'ready', false],
            'a required extension' => [['missing' => ['mbstring']], 'php_extensions', 'fail', 'not_ready', true],
            'a recommended extension' => [['missing' => ['zip']], 'php_zip', 'warn', 'ready', false],
            'one of two that do' => [['missing' => ['memcache']], 'php_memcached', 'pass', 'ready', false],
            'a small memory limit' => [['memory_limit' => 64 << 20], 'php_memory_limit', 'warn', 'ready', false],
            'an unread memory limit' => [['memory_limit' => null], 'php_memory_limit', 'not_run', 'ready', false],
            'old MySQL' => [$db('5.7.44'), 'database_version', 'fail', 'not_ready', true],
            'old MariaDB' => [$db('5.5.5-10.5.29-MariaDB'), 'database_version', 'fail', 'not_ready', true],
            'MariaDB between the floor and what CI runs' => [$db('10.11.14-MariaDB'),
                'database_version', 'warn', 'ready', false],
            'a version nobody can read' => [$db('unknown'), 'database_version', 'fail', 'not_ready', true],
            'a refused connection' => [$db(null, null, 'Access denied'), 'database_version', 'fail', 'not_ready', true],
            'no database named' => [['database' => null], 'database_version', 'not_run', 'incomplete', true],
            'no partitioning' => [$db('11.4.12-MariaDB', false), 'database_partitioning', 'warn', 'ready', false],
            'partitioning not told' => [$db('11.4.12-MariaDB', null),
                'database_partitioning', 'not_run', 'ready', false],
            'no vendor' => [['vendor' => false], 'dependencies', 'fail', 'not_ready', true],
            'setup cannot write its file' => [['closed' => ['']], 'writable_directories', 'fail', 'not_ready', true],
            'closed after setup' => [['closed' => [''], 'configured' => true],
                'writable_directories', 'warn', 'ready', false],
            'no temp directory' => [['closed' => ['202-config/temp']], 'writable_directories', 'warn', 'ready', false],
            'asked as root' => [['root' => true], 'writable_directories', 'not_run', 'incomplete', false],
            'an unknown user' => [['root' => null], 'writable_directories', 'not_run', 'incomplete', false],
            'a full disk' => [['disk' => 100 << 20], 'disk_space', 'fail', 'not_ready', true],
            'a small disk' => [['disk' => 1 << 30], 'disk_space', 'warn', 'ready', false],
            'an unread disk' => [['disk' => null], 'disk_space', 'not_run', 'incomplete', false],
            'little memory' => [['memory' => 512 << 20], 'server_memory', 'warn', 'ready', false],
            'unread memory' => [['memory' => null], 'server_memory', 'not_run', 'ready', false],
            'a name with no address' => [['dns' => ['addresses' => [], 'error' => null]],
                'dns', 'fail', 'not_ready', false],
            'a lookup that timed out' => [['dns' => ['addresses' => [], 'error' => 'timed out']],
                'dns', 'not_run', 'incomplete', false],
            'another server answers' => [['proof' => ['served' => false, 'message' => 'HTTP 404']],
                'domain_ownership', 'fail', 'not_ready', false],
            'nothing could be asked' => [['proof' => $unserved], 'domain_ownership', 'not_run', 'incomplete', false],
            'no certificate read' => [['proof' => $unserved], 'tls', 'not_run', 'incomplete', false],
            'a bad certificate' => [['proof' => ['tls_error' => 'self-signed'] + $unserved],
                'tls', 'warn', 'incomplete', false],
            'a certificate near its end' => [['proof' => ['certificate_expires' => self::NOW + 5 * 86400]],
                'tls', 'warn', 'ready', false],
            'a certificate past it' => [['proof' => ['certificate_expires' => self::NOW - 86400]],
                'tls', 'warn', 'ready', false],
            'no crontab allowed' => [['cron' => ['allowed' => false, 'message' => 'no']],
                'cron', 'warn', 'ready', false],
            'cron not seen' => [['cron' => ['allowed' => null, 'message' => 'no']], 'cron', 'not_run', 'ready', false],
        ];
    }

    /**
     * @dataProvider oneThingWrong
     * @param array<string, mixed> $answers
     */
    public function testOneThingWrong(array $answers, string $id, string $status, string $verdict, bool $stops): void
    {
        $report = self::report($answers);
        self::assertSame($status, self::check($report, $id)['status']);
        self::assertSame($verdict, $report['verdict']);
        self::assertSame($stops, Preflight::stopsInstall($report['checks']));
        if ($status !== 'pass') {
            self::assertNotSame('', self::check($report, $id)['message'], 'what is wrong is said');
        }
    }

    public function testWithoutAnAddressItsThreeChecksDidNotRun(): void
    {
        foreach ([null, 'not an address'] as $url) {
            $report = self::report([], $url);
            foreach (['dns', 'domain_ownership', 'tls'] as $id) {
                self::assertSame('not_run', self::check($report, $id)['status']);
            }
            self::assertSame('incomplete', $report['verdict']);
        }
    }

    public function testAFailureOutweighsACheckThatDidNotRun(): void
    {
        self::assertSame('not_ready', self::report(['disk' => null, 'php' => '7.4.33'])['verdict']);
    }

    public function testNoRequiredCheckAtAllIsNotReady(): void
    {
        self::assertSame('incomplete', Preflight::verdict([]));
    }

    public function testHttpAndABareAddressAreWarned(): void
    {
        $report = self::report([], 'http://203.0.113.7/p202');
        self::assertSame('warn', self::check($report, 'dns')['status']);
        self::assertSame('warn', self::check($report, 'tls')['status']);
        self::assertSame('ready', $report['verdict']);
    }
}
