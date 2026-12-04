<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

use Prosper202\Database\Connection;

/**
 * Deleting what an account contributed, for one tool or every tool. A
 * request switches the tool (or every tool) off, so nothing more is sent,
 * and is written to the sent log as queued before it is posted to /delete.
 * The service's receipt marks it deleted and clears the account's
 * contributions of that tool from the log (the receipt stays). When the
 * service cannot be reached the request stays queued, shown as pending,
 * and the hourly cron tries it again (retryQueued()); it is never shown as
 * done before the service says so.
 */
final class BenchmarkDeletes
{
    public const REBUILT_SENTENCE = 'Your rows are deleted now. Benchmarks already published are rebuilt without them at the next nightly update.';

    /** @var \Closure(): BenchmarksClient */
    private \Closure $client;

    /** @param (callable(): BenchmarksClient)|null $client */
    public function __construct(
        private readonly Connection $conn,
        private readonly \mysqli $db,
        private readonly Registry $registry,
        ?callable $client = null
    ) {
        $this->client = $client !== null ? \Closure::fromCallable($client) : static fn (): BenchmarksClient => new BenchmarksClient();
    }

    /**
     * Ask the service to delete the account's rows of $tool ('*' for every tool).
     *
     * @return array{state: 'deleted'|'pending'|'refused'|'nothing_sent', send_id: ?int, deleted: array<string, int>, receipt_id: ?string, error: string}
     * @throws ValueRefused for a tool that is not registered
     */
    public function request(int $userId, string $tool, int $now): array
    {
        if ($tool !== BenchmarkStore::EVERY_TOOL && !$this->registry->has($tool)) {
            throw new ValueRefused('tool', 'is not a shared benchmark tool; the tools are ' . implode(', ', $this->registry->tools()));
        }
        $store = new BenchmarkStore($this->conn, $this->registry);
        $contributorId = $store->settings($userId)['contributor_id'];
        if ($contributorId === null) {
            $store->switchOff($userId, $tool, $now);

            return ['state' => 'nothing_sent', 'send_id' => null, 'deleted' => [], 'receipt_id' => null, 'error' => ''];
        }
        $payload = PayloadBuilder::deletion($contributorId, $tool === BenchmarkStore::EVERY_TOOL ? null : $tool);
        $sendId = $this->conn->transaction(function () use ($store, $userId, $tool, $payload, $now): int {
            $store->switchOff($userId, $tool, $now);

            return $store->queueDelete($userId, $tool, $payload, $now);
        });

        return $this->attempt($store, $userId, $sendId, $tool, $payload, $now);
    }

    /**
     * Every account's deletes still queued, tried again.
     *
     * @return array{deleted: int, pending: int, refused: int}
     */
    public function retryQueued(int $now, int $deadline): array
    {
        $store = new BenchmarkStore($this->conn, $this->registry);
        $tally = ['deleted' => 0, 'pending' => 0, 'refused' => 0];
        foreach ($store->queued(BenchmarkStore::KIND_DELETE) as $row) {
            if (time() > $deadline) {
                break;
            }
            $result = $this->attempt($store, (int) $row['user_id'], (int) $row['send_id'], (string) $row['tool'], (string) $row['payload'], $now);
            $tally[$result['state'] === 'deleted' ? 'deleted' : ($result['state'] === 'refused' ? 'refused' : 'pending')]++;
        }

        return $tally;
    }

    /** @return array{state: 'deleted'|'pending'|'refused', send_id: int, deleted: array<string, int>, receipt_id: ?string, error: string} */
    private function attempt(BenchmarkStore $store, int $userId, int $sendId, string $tool, string $payload, int $now): array
    {
        $identity = BenchmarkIdentity::forUser($this->db, $userId);
        $answer = $identity === null
            ? ServiceAnswer::unreachable('the account is not active')
            : $this->post($identity, $payload);
        if ($answer->ok()) {
            $deleted = self::counts($answer->json['deleted'] ?? null);
            $receipt = is_string($answer->json['receipt_id'] ?? null) ? $answer->json['receipt_id'] : null;
            if ($deleted === null || $receipt === null) {
                $error = 'the service answered without a receipt and counts';
                $store->recordAttempt($userId, $sendId, BenchmarkStore::QUEUED, null, null, $error, $now);

                return ['state' => 'pending', 'send_id' => $sendId, 'deleted' => [], 'receipt_id' => null, 'error' => $error];
            }
            $kept = json_encode(['deleted' => $deleted, 'benchmarks_rebuilt' => (string) ($answer->json['benchmarks_rebuilt'] ?? '')], JSON_THROW_ON_ERROR);
            $this->conn->transaction(function () use ($store, $userId, $sendId, $receipt, $kept, $tool, $now): void {
                $store->recordAttempt($userId, $sendId, BenchmarkStore::DELETED, $receipt, $kept, null, $now);
                $store->clearAfterDelete($userId, $tool);
            });

            return ['state' => 'deleted', 'send_id' => $sendId, 'deleted' => $deleted, 'receipt_id' => $receipt, 'error' => ''];
        }
        if ($answer->refused()) {
            $store->recordAttempt($userId, $sendId, BenchmarkStore::REFUSED, null, null, $answer->error, $now);

            return ['state' => 'refused', 'send_id' => $sendId, 'deleted' => [], 'receipt_id' => null, 'error' => $answer->error];
        }
        $store->recordAttempt($userId, $sendId, BenchmarkStore::QUEUED, null, null, $answer->error, $now);

        return ['state' => 'pending', 'send_id' => $sendId, 'deleted' => [], 'receipt_id' => null, 'error' => $answer->error];
    }

    /** @param array{api_key: string, install_hash: string, p202_version: string} $identity */
    private function post(array $identity, string $payload): ServiceAnswer
    {
        try {
            return ($this->client)()->delete(PayloadBuilder::body($identity, $payload));
        } catch (\RuntimeException | \LengthException $e) {
            return ServiceAnswer::unreachable($e->getMessage());
        }
    }

    /** @return array<string, int>|null the receipt's counts by tool, or null when they do not read */
    private static function counts(mixed $deleted): ?array
    {
        if (!is_array($deleted)) {
            return null;
        }
        $out = [];
        foreach ($deleted as $tool => $count) {
            if (!is_string($tool) || !is_int($count) || $count < 0) {
                return null;
            }
            $out[$tool] = $count;
        }

        return $out;
    }
}
