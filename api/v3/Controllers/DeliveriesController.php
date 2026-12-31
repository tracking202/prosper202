<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\AuthException;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\QueryInt;
use Prosper202\Delivery\DeliveryLog;

/**
 * GET /deliveries: what the account sent to webhooks, Slack, Telegram, traffic sources
 * and destinations, newest first; POST /deliveries/{channel}/{id}/replay sends a
 * failed one again (Prosper202\Delivery\DeliveryLog). The same list as
 * Setup › Outbound Log.
 */
final class DeliveriesController
{
    public const PARAMS = ['channel', 'endpoint_id', 'status', 'limit', 'before'];

    /** @param list<string> $channels the ones the caller's role may see */
    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly array $channels,
    ) {
    }

    /**
     * The channels a role sees: webhooks and Slack and Telegram notices are Account › API
     * Integrations', exports Analyze › Attribution's, and the others Setup's,
     * which carry campaign data.
     *
     * @param callable(string): bool $may
     * @return list<string>
     */
    public static function channelsFor(callable $may): array
    {
        $setup = $may('access_to_setup_section') && $may('access_to_campaign_data');

        return array_keys(array_filter([
            DeliveryLog::WEBHOOK => $may('access_to_api_integrations'),
            DeliveryLog::POSTBACK => $setup,
            DeliveryLog::DESTINATION => $setup,
            DeliveryLog::SLACK => $may('access_to_api_integrations'),
            DeliveryLog::TELEGRAM => $may('access_to_api_integrations'),
            DeliveryLog::EXPORT => $may('view_attribution_reports'),
        ]));
    }

    /**
     * @param array<string, mixed> $params
     * @return array{data: list<array<string, mixed>>, next_before: string|null, channels: list<string>}
     */
    public function list(array $params): array
    {
        $filters = self::filters($params);
        if (isset($filters['channel'])) {
            $this->requireChannel($filters['channel']);
        }
        $limit = QueryInt::param($params, 'limit', DeliveryLog::DEFAULT_LIMIT, 1, DeliveryLog::MAX_LIMIT, 'deliveries to list');
        $page = (new DeliveryLog($this->db))->page($this->userId, isset($filters['channel']) ? [$filters['channel']] : $this->channels,
            $filters['status'] ?? null, $limit, $filters['before'] ?? [], $filters['endpoint_id'] ?? null);

        return [
            'data' => $page['rows'],
            'next_before' => $page['next'] === null ? null : DeliveryLog::cursor($page['next']),
            'channels' => $this->channels,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function replay(string $channel, int $deliveryId, array $payload = []): array
    {
        PayloadKeys::refuseUnknown($payload, [], 'sending a delivery again (it takes no body)');
        if (!in_array($channel, DeliveryLog::CHANNELS, true)) {
            throw new ValidationException('Unknown delivery channel', ['channel' => 'one of ' . implode(', ', DeliveryLog::CHANNELS)]);
        }
        $this->requireChannel($channel);
        $log = new DeliveryLog($this->db);
        $row = $log->find($this->userId, $channel, $deliveryId);
        if ($row === null) {
            throw new NotFoundException('No ' . $channel . ' delivery has the id ' . $deliveryId);
        }
        $why = $log->replay($this->userId, $row, time());
        if ($why !== null) {
            throw new ConflictException('Not sent again: ' . $why . '.');
        }

        return ['data' => ['channel' => $channel, 'delivery_id' => $deliveryId, 'status' => 'pending']];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{channel?: string, endpoint_id?: int, status?: string, before?: array<string, int>}
     */
    public static function filters(array $params): array
    {
        $errors = [];
        foreach (array_keys($params) as $name) {
            if (!in_array($name, self::PARAMS, true)) {
                $errors[(string) $name] = 'is not a filter of the delivery log; it takes ' . implode(', ', self::PARAMS);
            }
        }
        $filters = [];
        foreach (['channel' => DeliveryLog::CHANNELS, 'status' => DeliveryLog::STATUSES] as $name => $allowed) {
            $value = $params[$name] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (!is_string($value) || !in_array($value, $allowed, true)) {
                $errors[$name] = 'one of ' . implode(', ', $allowed);
            } else {
                $filters[$name] = $value;
            }
        }
        $before = $params['before'] ?? null;
        if ($before !== null && $before !== '') {
            $filters['before'] = is_string($before) ? DeliveryLog::readCursor($before) : null;
            if ($filters['before'] === null) {
                unset($filters['before']);
                $errors['before'] = 'the next_before of the previous page, as it was answered';
            }
        }
        if (($params['endpoint_id'] ?? '') !== '' && !isset(DeliveryLog::ENDPOINT[$filters['channel'] ?? ''])) {
            $errors['endpoint_id'] = 'names one webhook, destination or export, so send channel=' . implode(' or channel=', array_keys(DeliveryLog::ENDPOINT)) . ' with it';
        }
        if ($errors !== []) {
            throw new ValidationException('Invalid delivery log filter', $errors);
        }
        if (($params['endpoint_id'] ?? '') !== '') {
            $filters['endpoint_id'] = QueryInt::param($params, 'endpoint_id', 0, 1, PHP_INT_MAX, 'the webhook, destination or export the deliveries are of');
        }

        return $filters;
    }

    private function requireChannel(string $channel): void
    {
        if (!in_array($channel, $this->channels, true)) {
            throw new AuthException('Your role may not see ' . $channel . ' deliveries: that needs '
                . match ($channel) {
                    DeliveryLog::WEBHOOK, DeliveryLog::SLACK, DeliveryLog::TELEGRAM => 'access to Account › API Integrations',
                    DeliveryLog::EXPORT => 'permission to view attribution reports',
                    default => 'access to Setup and to campaign data',
                } . '.', 403);
        }
    }
}
