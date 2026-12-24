<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\AuthException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\RequestFlag;
use Prosper202\Attention\AttentionItem;
use Prosper202\Attention\AttentionList;
use Prosper202\Attention\AttentionSignals;
use Prosper202\Attention\Dismissals;
use Prosper202\Attention\SignalNotPermitted;

/**
 * GET /dashboard/attention: what needs attention on the caller's account
 * (Prosper202\Attention), the alerts and notices Home shows and the campaigns
 * Analyze › Wasted Spend is sure lose money, and its dismissals, which Home
 * keeps too.
 */
final class AttentionController
{
    private readonly AttentionList $list;

    /** @param array<string, string> $refused AttentionList's: signal => what the caller lacks to see it */
    public function __construct(\mysqli $db, int $userId, array $refused)
    {
        $this->list = new AttentionList($db, $userId, $refused);
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array{data: list<array<string, mixed>>, signals: array<string, array<string, mixed>>, complete: bool,
     *     alert_days: int, losing_days: int, dismissed_for_days: int}
     */
    public function list(array $params): array
    {
        PayloadKeys::refuseUnknown($params, ['include_dismissed'], 'the attention list');
        $read = $this->list->read(time(), RequestFlag::param($params, 'include_dismissed', false));

        return [
            'data' => array_map(static fn (AttentionItem $item): array => $item->toArray(), $read['items']),
            'signals' => $read['signals'],
            'complete' => $read['complete'],
            'alert_days' => AttentionSignals::ALERT_DAYS,
            'losing_days' => AttentionSignals::LOSING_DAYS,
            'dismissed_for_days' => Dismissals::STANDING_DAYS,
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function dismiss(string $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, [], 'a dismissal');
        $now = time();

        return ['data' => $this->list->dismiss($this->item($id, $now), $now)->toArray()];
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function restore(string $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, [], 'a restore');

        return ['data' => $this->list->restore($this->item($id, time()))->toArray()];
    }

    private function item(string $id, int $now): AttentionItem
    {
        try {
            $item = $this->list->find($id, $now);
        } catch (SignalNotPermitted $e) {
            throw new AuthException($e->getMessage(), 403);
        }

        return $item ?? throw new NotFoundException(
            'Nothing by that id needs attention now; GET /dashboard/attention?include_dismissed=1 lists the ids'
        );
    }
}
