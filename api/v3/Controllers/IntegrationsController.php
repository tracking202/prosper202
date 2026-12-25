<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PayloadKeys;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Click\TrackingBaseUrl;
use Prosper202\Database\Connection;
use Prosper202\Delivery\DeliveryLog;
use Prosper202\Integrations\Connections;
use Prosper202\Integrations\ConnectionTest;
use Prosper202\Integrations\Registry;
use Prosper202\Integrations\TestReport;

/**
 * GET /integrations: everything the account is connected to and how each is
 * doing; GET /integrations/{key} with its newest events and the URLs its
 * provider is given; POST /integrations/{key}/test walks a sample through it
 * (Prosper202\Integrations\Connections, ConnectionTest). What Account › API
 * Integrations shows.
 */
final class IntegrationsController
{
    private readonly Connections $connections;

    /**
     * @param \Closure(string): bool $may whether the caller's role has a permission
     * @param \Closure(string): void $requireScope throws for a key without the scope; a page has none
     * @param WebhookSender|null $sender a test's own
     */
    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        \Closure $may,
        private readonly \Closure $requireScope,
        private readonly ?WebhookSender $sender = null,
    ) {
        $this->connections = new Connections($db, $this->userId, $may);
    }

    /** @return array{data: list<array<string, mixed>>, unread: list<string>} */
    public function list(): array
    {
        $list = $this->connections->list();

        return ['data' => $list['connections'], 'unread' => $list['unread']];
    }

    /**
     * @param array<string, mixed> $server the request ($_SERVER)
     * @return array{data: array<string, mixed>}
     */
    public function get(string $key, array $server): array
    {
        $connection = $this->connection($key);
        $urls = [];
        $inbound = Registry::find($key)?->inbound;
        if ($inbound !== null) {
            $conn = new Connection($this->db);
            $stmt = $conn->prepareRead('SELECT user_tracking_domain FROM 202_users_pref WHERE user_id = ? LIMIT 1');
            $conn->bind($stmt, 'i', [$this->userId]);
            $base = TrackingBaseUrl::buildForResponse((string) ($conn->fetchOne($stmt)['user_tracking_domain'] ?? ''), $server, dirname(__DIR__, 3));
            foreach ($inbound->endpoints as $endpoint) {
                $urls[] = ['label' => $endpoint->label, 'url' => $endpoint->url($base)];
            }
        }

        return ['data' => $connection + ['urls' => $urls]];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function test(string $key, array $payload = []): array
    {
        PayloadKeys::refuseUnknown($payload, [], 'a connection\'s test (it takes no body)');
        $connection = $this->connection($key);
        [$kind, $id] = Connections::parse($key) ?? throw self::notFound($key);
        if ($connection['test'] === null) {
            throw new ValidationException($connection['name'] . ' cannot be tested', ['key' => match ($kind) {
                'integration' => 'its secret is not saved yet, so there is nothing to test it with',
                'traffic_sources' => 'a made-up postback would count as a sale at the traffic source; its log shows the real ones',
                'webhook' => 'its extension is stopped, so nothing is sent to it; the detail says what to do',
                'app' => 'an app is tested with a real install or postback, as Setup › Mobile Apps says',
                default => 'it keeps no log and has no test',
            }]);
        }
        $report = match ($kind) {
            'postbacks' => $this->tester()->postbacks(),
            'webhook' => $this->tester()->webhook((int) $id) ?? throw self::notFound($key),
            'destination' => $this->destination((int) $id),
            'ad_connection' => $this->adConnection((int) $id),
            default => $this->tester()->integration(Registry::get($key)),
        };

        return ['data' => ['key' => $key, 'name' => $connection['name'], 'sends' => $connection['test']['sends']] + $report->toArray()];
    }

    private function tester(): ConnectionTest
    {
        return new ConnectionTest($this->db, $this->userId, $this->sender);
    }

    /** What POST /destinations/{id}/test does, for a key that may. */
    private function destination(int $id): TestReport
    {
        ($this->requireScope)('destinations:write');
        $answer = (new DestinationsController($this->db, $this->userId))->test($id, [])['data'];
        $messages = array_map(static fn (mixed $m): string => is_string($m) ? $m : (string) json_encode($m), (array) ($answer['messages'] ?? []));
        $why = trim(DeliveryLog::shown(implode(' ', array_filter([(string) ($answer['reason'] ?? ''), ...$messages]))));
        $valid = $answer['valid'] === true;

        return (new TestReport())->add('Send a made-up conversion', $valid, $valid ? 'The platform accepted it as a test. Nothing was counted.'
            : 'The platform refused it' . ($why === '' ? '.' : ': ' . mb_strimwidth($why, 0, 500, '…', 'UTF-8')));
    }

    /** What POST /ad-connections/{id}/check does, for a key that may. */
    private function adConnection(int $id): TestReport
    {
        ($this->requireScope)('ad-connections:write');
        $checked = (new AdConnectionsController($this->db, $this->userId))->check($id)['data'];
        $error = $checked['last_error'];

        return (new TestReport())->add('Read the ad account', $error === null, $error === null ? 'The key was accepted for ' . $checked['account']['name'] . '.'
            : DeliveryLog::shown((string) $error));
    }

    /** @return array<string, mixed> */
    private function connection(string $key): array
    {
        return $this->connections->get($key) ?? throw self::notFound($key);
    }

    private static function notFound(string $key): NotFoundException
    {
        return new NotFoundException(Connections::parse($key) === null
            ? 'That is not a connection\'s key; GET /integrations lists them'
            : 'You have no connection ' . $key . ', or your role may not see it');
    }
}
