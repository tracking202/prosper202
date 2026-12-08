<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

use PHPUnit\Framework\TestCase;
use Prosper202\Benchmarks\BenchmarksClient;
use Prosper202\Benchmarks\PayloadBuilder;
use Prosper202\Benchmarks\InstallRefusal;
use Prosper202\Benchmarks\ServiceAnswer;

/**
 * The benchmarks client carries the install key, so it takes the product
 * analytics' transport decision (MessagingClient::transportOptions()):
 * https, or plain http only to loopback; anything else is refused before a
 * request is made. A 200 without ok:true, a redirect or an answer that is
 * not JSON is never read as success.
 */
final class BenchmarksTransportTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        yield 'http to a public host' => ['http://my.tracking202.com/api/v3/benchmarks'];
        yield 'http to a private address' => ['http://10.0.0.5/api/v3/benchmarks'];
        yield 'http to a host named like loopback' => ['http://127.0.0.1.example.com/api/v3/benchmarks'];
        yield 'another scheme' => ['ftp://127.0.0.1/benchmarks'];
        yield 'no scheme' => ['my.tracking202.com/api/v3/benchmarks'];
    }

    /** @dataProvider refused */
    public function testCleartextOffTheHostIsRefused(string $url): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('BENCHMARKS_API_URL must be an https:// URL');
        new BenchmarksClient($url);
    }

    public function testHttpsAndLoopbackAreTaken(): void
    {
        foreach (['https://my.tracking202.com/api/v3/benchmarks', 'http://127.0.0.1:8788/x', 'http://localhost/x', ' http://[::1]:9/x '] as $url) {
            $this->assertInstanceOf(BenchmarksClient::class, new BenchmarksClient($url));
        }
    }

    public function testAnAnswerIsReadByItsStatus(): void
    {
        $this->assertTrue(ServiceAnswer::answered(200, ['ok' => true])->ok());
        foreach ([409, 422, 403, 404, 413] as $status) {
            $answer = ServiceAnswer::answered($status, ['ok' => false, 'error' => 'no', 'field' => 'contribution.period']);
            $this->assertTrue($answer->refused(), (string) $status);
            $this->assertStringContainsString('contribution.period', $answer->error);
        }
        foreach ([401, 429, 500, 503] as $status) {
            $this->assertTrue(ServiceAnswer::answered($status, ['ok' => false])->retryLater(), (string) $status);
        }
        $this->assertTrue(ServiceAnswer::unreachable('down')->retryLater());
    }

    public function testAKeyRefusalIsReadFromTheCode(): void
    {
        $coded = static fn (int $status, string $code): ServiceAnswer => ServiceAnswer::answered($status, ['ok' => false, 'error' => 'words', 'field' => null, 'code' => $code]);
        foreach ([[403, 'install_bound_elsewhere'], [401, 'key_invalid']] as [$status, $code]) {
            $this->assertTrue($coded($status, $code)->keyRefused(), $code);
            $this->assertTrue($coded($status, $code)->keyRefusedByCode(), $code);
            $this->assertFalse($coded($status, $code)->refused(), $code);
            $this->assertSame(InstallRefusal::NEEDS_INSTALL_KEY, InstallRefusal::waitingError($coded($status, $code)), $code);
        }
        foreach ([[403, 'install_blocked', InstallRefusal::BLOCKED], [401, 'install_hash_invalid', InstallRefusal::HASH_INVALID],
            [503, 'auth_unavailable', null], [403, 'a_code_from_later', null]] as [$status, $code, $waiting]) {
            $answer = $coded($status, $code);
            $this->assertFalse($answer->keyRefused(), $code);
            $this->assertFalse($answer->refused(), $code . ': about the install, never refused for good');
            $this->assertTrue($answer->retryLater(), $code);
            $this->assertSame($waiting, InstallRefusal::waitingError($answer), $code);
        }
        $this->assertTrue($coded(400, 'body_invalid_json')->refused(), 'A code about the body is a refusal like any other.');
        $this->assertStringContainsString('[install_blocked]', $coded(403, 'install_blocked')->error);
    }

    public function testA403WithNoCodeAndNoFieldIsAKeyRefusalOnlyForAWrite(): void
    {
        $legacy = ServiceAnswer::answered(403, ['ok' => false, 'error' => 'install is bound to a different account', 'field' => null]);
        $this->assertTrue($legacy->keyRefused(), 'A service from before the codes.');
        $this->assertFalse($legacy->keyRefusedByCode(), 'Not for a read: /read answers such a 403 of its own.');
        $this->assertFalse($legacy->refused());
        $this->assertSame(InstallRefusal::NEEDS_INSTALL_KEY, InstallRefusal::waitingError($legacy));
        $this->assertNull(InstallRefusal::waitingError($legacy, true));
        $this->assertTrue(ServiceAnswer::answered(403, ['ok' => false, 'error' => 'anything at all'])->keyRefused(), 'Read from the status and the field, not the words.');
        $this->assertFalse(ServiceAnswer::answered(403, ['ok' => false, 'error' => 'install is bound to a different account', 'field' => 'tool'])->keyRefused());
        $this->assertTrue(ServiceAnswer::answered(403, ['ok' => false, 'error' => 'x', 'field' => 'tool'])->refused());
        foreach ([401, 404, 409, 422, 500] as $status) {
            $this->assertFalse(ServiceAnswer::answered($status, ['ok' => false, 'error' => 'no', 'field' => null])->keyRefused(), (string) $status);
        }
        $this->assertFalse(ServiceAnswer::answered(200, ['ok' => true])->keyRefused());
        $this->assertFalse(ServiceAnswer::unreachable('down')->keyRefused());
    }

    public function testEveryWaitingErrorFitsTheErrorColumn(): void
    {
        foreach (array_keys(InstallRefusal::WAITING) as $error) {
            $this->assertLessThanOrEqual(255, mb_strlen($error), $error);
        }
    }

    public function testTheInstallsKeysAreTriedOnlyWhileTheKeyIsRefused(): void
    {
        $tried = [];
        $answers = ['a' => ['code' => 'install_bound_elsewhere', 'status' => 403], 'b' => ['code' => 'install_blocked', 'status' => 403], 'c' => null];
        $post = function (array $identity) use (&$tried, $answers): ServiceAnswer {
            $tried[] = $identity['api_key'];
            $a = $answers[$identity['api_key']];

            return $a === null ? ServiceAnswer::answered(200, ['ok' => true]) : ServiceAnswer::answered($a['status'], ['ok' => false, 'error' => 'x', 'field' => null, 'code' => $a['code']]);
        };
        $ids = array_map(static fn (string $k): array => ['api_key' => $k, 'install_hash' => 'h', 'p202_version' => ''], ['a', 'b', 'c']);
        $this->assertSame('install_blocked', InstallRefusal::firstAccepted($ids, $post)->code());
        $this->assertSame(['a', 'b'], $tried, 'A blocked install stops: no other key is tried.');
        $this->assertNull(InstallRefusal::firstAccepted([], $post)->status, 'No identity: nothing reached.');
    }

    public function testFailuresInsideA200AndRedirectsAreNotSuccess(): void
    {
        $service = self::oneShot([
            '/ok-false' => [200, '{"ok":false,"error":"nope"}'],
            '/redirect' => [302, '{"ok":true}'],
            '/not-json' => [200, '<html>'],
        ]);
        try {
            foreach (['/ok-false', '/redirect', '/not-json'] as $path) {
                $answer = (new BenchmarksClient($service['url'] . $path, 5))->contribute('{"identity":{}}');
                $this->assertNull($answer->status, $path . ': ' . $answer->error);
                $this->assertTrue($answer->retryLater());
            }
        } finally {
            proc_terminate($service['process']);
            proc_close($service['process']);
        }
    }

    public function testABodyOverTheLimitIsNotSent(): void
    {
        $answer = (new BenchmarksClient('http://127.0.0.1:9/x'))->contribute(str_repeat('x', PayloadBuilder::MAX_BODY_BYTES + 1));
        $this->assertNull($answer->status);
        $this->assertStringContainsString('64KB', $answer->error);
    }

    /**
     * @param array<string, array{int, string}> $answers path prefix => status, body
     * @return array{url: string, process: resource}
     */
    private static function oneShot(array $answers): array
    {
        $dir = sys_get_temp_dir() . '/p202-bm-oneshot-' . bin2hex(random_bytes(5));
        mkdir($dir, 0700);
        file_put_contents($dir . '/router.php', '<?php $a = ' . var_export($answers, true) . ';'
            . ' foreach ($a as $p => [$s, $b]) { if (str_starts_with($_SERVER["REQUEST_URI"], $p)) { http_response_code($s);'
            . ' if ($s === 302) { header("Location: http://127.0.0.1:9/"); } echo $b; exit; } } http_response_code(404);');
        $port = StandInService::freePort();
        $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('no server');
        }
        $until = microtime(true) + 5;
        while (microtime(true) < $until && !is_resource(@fsockopen('127.0.0.1', $port, $e, $s, 0.2))) {
            usleep(50000);
        }

        return ['url' => 'http://127.0.0.1:' . $port, 'process' => $process];
    }
}
