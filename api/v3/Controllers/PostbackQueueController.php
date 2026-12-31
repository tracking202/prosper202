<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PayloadKeys;
use Prosper202\Conversion\PostbackQueue\PostbackQueue;
use Prosper202\Database\Connection;

/** The account's postbacks answered and not recorded yet, and the ones that failed. */
final class PostbackQueueController
{
    private readonly PostbackQueue $queue;

    public function __construct(\mysqli $db, private readonly int $userId)
    {
        $this->queue = new PostbackQueue(new Connection($db));
    }

    /**
     * @param array<string, mixed> $params
     * @return array{data: array<string, mixed>}
     */
    public function show(array $params): array
    {
        if ($params !== []) {
            throw new ValidationException('Invalid postback queue request', array_map(
                static fn (): string => 'is not a filter of the postback queue; it takes none',
                $params
            ));
        }

        return ['data' => $this->queue->status($this->userId)];
    }

    /**
     * Try the failed receipts again, or the one receipt_id names.
     *
     * @param array<string, mixed> $payload
     * @return array{data: array{queued: int, message: string}}
     */
    public function retry(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, ['receipt_id'], 'postback queue retry');
        $receiptId = $payload['receipt_id'] ?? null;
        if (array_key_exists('receipt_id', $payload) && (!is_int($receiptId) || $receiptId < 1)) {
            throw new ValidationException('Invalid postback queue retry', [
                'receipt_id' => 'must be a receipt_id of GET /conversions/postback-queue, or left out for every failed one',
            ]);
        }
        $queued = $this->queue->retry($this->userId, $receiptId, time());
        if ($queued === 0 && $receiptId !== null) {
            throw new NotFoundException('No failed postback has receipt_id ' . $receiptId . '.');
        }

        return ['data' => ['queued' => $queued, 'message' => PostbackQueue::retryMessage($queued)]];
    }
}
