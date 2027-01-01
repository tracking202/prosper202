<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Setup\TestAccount;
use Prosper202\Setup\TrackingCheck\InstallAnswer;
use Prosper202\Setup\TrackingCheck\InstallRequests;

/**
 * Where the tracking check's requests go: the stored tracking domain at the
 * address that was checked, or this server's own listener, never a host the
 * request claimed, and never on to a redirect.
 */
final class InstallRequestsTest extends TestCase
{
    private const SERVER = ['REQUEST_METHOD' => 'POST', 'SERVER_NAME' => 'attacker.example', 'HTTP_HOST' => 'attacker.example',
        'SERVER_ADDR' => '127.0.0.1', 'SERVER_PORT' => '8080'];

    /** @var list<array<int, mixed>> */
    private array $sent = [];

    /** @param list<string> $addresses what the domain resolves to */
    private function requests(string $domain, array $addresses, ?string $domainError = null): InstallRequests
    {
        return new InstallRequests(
            $domain,
            self::SERVER,
            dirname(__DIR__, 2),
            new WebhookGuard(static fn (string $host, float $seconds): array => $addresses, ''),
            function (array $options) use ($domainError): array {
                $this->sent[] = $options;
                $listener = str_contains($options[CURLOPT_URL], ':8080');

                return ['status' => 302, 'location' => 'https://elsewhere.example/', 'body' => '', 'error' => $listener ? null : $domainError];
            }
        );
    }

    private function assertGoesToThisListener(array $options): void
    {
        self::assertSame('http://attacker.example:8080/x.php', $options[CURLOPT_URL]);
        self::assertSame(['attacker.example:8080:127.0.0.1'], $options[CURLOPT_RESOLVE], 'the name is pinned to this server');
        self::assertSame(['', '*'], [$options[CURLOPT_PROXY], $options[CURLOPT_NOPROXY]]);
        self::assertSame([false, 0], [$options[CURLOPT_FOLLOWLOCATION], $options[CURLOPT_MAXREDIRS]]);
        self::assertSame([InstallRequests::CONNECT_TIMEOUT, InstallRequests::TIMEOUT], [$options[CURLOPT_CONNECTTIMEOUT], $options[CURLOPT_TIMEOUT]]);
    }

    public function testTheStoredDomainIsAskedAtTheAddressThatWasChecked(): void
    {
        $answer = $this->requests('https://t.example.com', ['93.184.216.34'])->get('x.php');
        self::assertCount(1, $this->sent);
        self::assertStringStartsWith('https://t.example.com/', $this->sent[0][CURLOPT_URL]);
        self::assertStringContainsString('93.184.216.34', implode(' ', (array) ($this->sent[0][CURLOPT_RESOLVE] ?? $this->sent[0][CURLOPT_CONNECT_TO] ?? [])));
        self::assertFalse($this->sent[0][CURLOPT_FOLLOWLOCATION]);
        self::assertSame([InstallAnswer::BY_DOMAIN, null, 302], [$answer->reachedBy, $answer->domainProblem, $answer->status]);
    }

    public function testWithNoDomainThisServerAnswers(): void
    {
        $answer = $this->requests('', [])->get('x.php');
        self::assertCount(1, $this->sent);
        $this->assertGoesToThisListener($this->sent[0]);
        self::assertSame([InstallAnswer::BY_LISTENER, null], [$answer->reachedBy, $answer->domainProblem]);
    }

    public function testAPrivateAddressIsNotAskedAndIsSaid(): void
    {
        $requests = $this->requests('https://t.example.com', ['10.0.0.5']);
        $first = $requests->get('x.php');
        $second = $requests->get('x.php');
        self::assertCount(2, $this->sent, 'the domain was never asked');
        foreach ($this->sent as $options) {
            $this->assertGoesToThisListener($options);
        }
        self::assertSame(InstallAnswer::BY_LISTENER, $first->reachedBy);
        self::assertNotNull($first->domainProblem);
        self::assertSame($first->domainProblem, $second->domainProblem, 'every later answer says why');
    }

    public function testADomainThatDoesNotAnswerIsAskedOnce(): void
    {
        $requests = $this->requests('https://t.example.com', ['93.184.216.34'], 'Connection timed out');
        $requests->get('x.php');
        $answer = $requests->get('x.php');
        self::assertCount(3, $this->sent);
        $this->assertGoesToThisListener($this->sent[2]);
        self::assertSame([InstallAnswer::BY_LISTENER, 'Connection timed out'], [$answer->reachedBy, $answer->domainProblem]);
    }

    public function testATestAccountIsOutsideTheOperatorsIds(): void
    {
        self::assertSame(8000001, TestAccount::idFor(1));
        self::assertSame(8388607, TestAccount::idFor(TestAccount::MAX_OPERATOR));
        self::assertSame([1, null, null, null], array_map(TestAccount::operatorOf(...), [8000001, 8000000, 1, 8388608]));
        foreach ([0, -1, TestAccount::MAX_OPERATOR + 1, TestAccount::BASE + 1] as $id) {
            try {
                TestAccount::idFor($id);
                self::fail("$id has a test account");
            } catch (\RangeException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
