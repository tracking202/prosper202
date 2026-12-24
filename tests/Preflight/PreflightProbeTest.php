<?php

declare(strict_types=1);

namespace Tests\Preflight;

use PHPUnit\Framework\TestCase;
use Prosper202\Setup\PreflightProbe;
use Tests\Support\ScratchDir;

/** The address check against a real web server, and bin/p202-preflight as a program. */
final class PreflightProbeTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    private string $dir = '';
    /** @var resource|null */
    private $server = null;
    private string $base = '';

    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/p202-preflight-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir . '/site/.well-known', 0755, true) && mkdir($dir . '/other', 0755));
        $this->dir = $dir;
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        ScratchDir::remove($this->dir);
    }

    private function serve(string $directory): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $null = ['file', '/dev/null', 'w'];
        $command = [PHP_BINARY, '-S', $address, '-t', $directory];
        $this->server = proc_open($command, [['file', '/dev/null', 'r'], $null, $null], $pipes) ?: null;
        for ($i = 0; $i < 50 && !($up = @stream_socket_client('tcp://' . $address)); $i++) {
            usleep(100000);
        }
        self::assertNotFalse($up ?? false, 'the server started');
        $this->base = 'http://' . $address;
    }

    /** @return list<string> */
    private function left(): array
    {
        $names = [...scandir($this->dir . '/site'), ...scandir($this->dir . '/site/.well-known')];

        return array_values(array_diff($names, ['.', '..', '.well-known']));
    }

    public function testTheServerOfThisDirectoryIsRecognisedAndNothingIsLeft(): void
    {
        $this->serve($this->dir . '/site');
        $answer = (new PreflightProbe($this->dir . '/site', null, true))->fetchProof($this->base);
        self::assertTrue($answer['served'], $answer['message']);
        self::assertSame([], $this->left());
    }

    public function testAnotherDirectoryIsNot(): void
    {
        $this->serve($this->dir . '/other');
        $answer = (new PreflightProbe($this->dir . '/site', null, true))->fetchProof($this->base);
        self::assertFalse($answer['served']);
        self::assertStringContainsString('HTTP 404', $answer['message']);
        self::assertSame([], $this->left());
    }

    public function testAnAddressNobodyAnswersOnIsNotAnAnswer(): void
    {
        $answer = (new PreflightProbe($this->dir . '/site', null, true))->fetchProof('http://127.0.0.1:1');
        self::assertNull($answer['served']);
        self::assertStringContainsString('could not reach', $answer['message']);
        self::assertSame([], $this->left());
    }

    /** The web page's address is the request's Host header, so it reaches public addresses only. */
    public function testTheWebPageAsksNoPrivateAddress(): void
    {
        $this->serve($this->dir . '/site');
        $probe = new PreflightProbe($this->dir . '/site', null, false);
        $answer = $probe->fetchProof($this->base);
        self::assertNull($answer['served']);
        self::assertStringContainsString('loopback', $answer['message']);
        self::assertSame(['an address that is not public'], $probe->addresses('localhost')['addresses']);
        self::assertNull($probe->crontab()['allowed']);
        self::assertSame([], $this->left());
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private static function program(array $arguments): array
    {
        $process = proc_open(
            [PHP_BINARY, self::ROOT . '/bin/p202-preflight', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    public function testTheProgramsExitStatusIsItsVerdict(): void
    {
        [$status, $out, $err] = self::program(['--json', '--db-host=127.0.0.1:1', '--db-user=nobody']);
        self::assertSame('', $err);
        $report = json_decode($out, true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('not_ready', $report['verdict']);
        self::assertSame(1, $status);
        $database = array_column($report['checks'], null, 'id')['database_version'];
        self::assertSame('fail', $database['status']);
        self::assertStringContainsString('did not accept the connection', $database['message']);

        [$status, $text] = self::program(['--db-host=127.0.0.1:1', '--db-user=nobody']);
        self::assertSame(1, $status);
        self::assertStringContainsString('FAIL     Database: No connection', $text);
        self::assertStringContainsString('NOT RUN  Domain name (DNS): Not checked', $text);
    }

    public function testWrongUsageIsRefused(): void
    {
        foreach ([['--urk'], ['--url='], ['--url=ftp://x'], ['--db-host=127.0.0.1']] as $arguments) {
            [$status, $out, $err] = self::program($arguments);
            self::assertSame(2, $status, implode(' ', $arguments));
            self::assertSame('', $out);
            self::assertNotSame('', $err);
        }
    }
}
