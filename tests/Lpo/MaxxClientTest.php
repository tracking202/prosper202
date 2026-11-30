<?php

declare(strict_types=1);

namespace Tests\Lpo;

use PHPUnit\Framework\TestCase;
use Prosper202\Lpo\MaxxClient;

/**
 * MaxxClient sends each request to Maxx's agent API, /api/v1/mcp/lpo on the
 * control plane, with the install's customer key as its Bearer and the
 * actor headers Maxx's change feed names the writer by, and returns the
 * answer as it came: its status and its decoded body, or null for a body
 * that is not JSON.
 */
final class MaxxClientTest extends TestCase
{
    /** @var list<array{0: string, 1: string, 2: ?string, 3: list<string>}> */
    private array $sent = [];

    private function client(int $status, string $answer): MaxxClient
    {
        return new MaxxClient('cust_key_1', 'https://maxx.example.test/', function (string $method, string $url, ?string $body, array $headers) use ($status, $answer): array {
            $this->sent[] = [$method, $url, $body, $headers];

            return [$status, $answer];
        });
    }

    public function testAGetGoesToTheAgentApiWithTheKeyAndTheActor(): void
    {
        $answer = $this->client(200, '{"valid":true,"data":{"sites":[]}}')->get('/experiments/exp_abcdefgh1234/stats', ['days' => '14']);

        self::assertSame(['status' => 200, 'body' => ['valid' => true, 'data' => ['sites' => []]]], $answer);
        [$method, $url, $body, $headers] = $this->sent[0];
        self::assertSame('GET', $method);
        self::assertSame('https://maxx.example.test/api/v1/mcp/lpo/experiments/exp_abcdefgh1234/stats?days=14', $url);
        self::assertNull($body);
        self::assertContains('Authorization: Bearer cust_key_1', $headers);
        self::assertContains('X-Actor-Type: agent', $headers);
        self::assertContains('X-Actor-Label: ' . MaxxClient::ACTOR_LABEL, $headers);
    }

    public function testAPostSendsItsBodyAsJsonAndAnEmptyOneAsAnObject(): void
    {
        $client = $this->client(200, '{"valid":true,"data":{}}');
        $client->post('/experiments/exp_abcdefgh1234/status', ['status' => 'paused', 'expected_version' => 3]);
        $client->post('/sites/p202_abcdefgh1234/revoke', []);

        self::assertSame('{"status":"paused","expected_version":3}', $this->sent[0][2]);
        self::assertSame('{}', $this->sent[1][2], 'Laravel reads [] as a list; Maxx expects an object');
    }

    public function testAnAnswerThatIsNotJsonComesBackWithANullBody(): void
    {
        self::assertSame(['status' => 502, 'body' => null], $this->client(502, '<html>Bad gateway</html>')->get('/sites'));
    }
}
