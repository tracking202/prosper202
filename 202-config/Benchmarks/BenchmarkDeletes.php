<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

use Prosper202\Database\Connection;

/**
 * Deleting what an account contributed, for one tool or every tool. A
 * request switches the tool (or every tool) off and drops its contributions
 * still waiting to be posted, so nothing more is sent, and is written to the
 * sent log as queued before it is posted to /delete.
 * The service's receipt marks it deleted and clears the account's
 * contributions of that tool from the log (the receipt stays). When the
 * service cannot be reached the request stays queued, shown as pending,
 * and the hourly cron tries it again (retryQueued()); it is never shown as
 * done before the service says so.
 */
final class BenchmarkDeletes
{
    /** What a confirmed delete means, shown with its receipt. */
    public const DELETED_SENTENCE = 'Your rows are deleted now and kept out of every future benchmark. Benchmarks already'
        . ' published stay as they are, because they are built so that no one can tell whether a business took part.';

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
        $sendId = $this->conn->transaction(function () use ($store, $userId, $tool, $now): ?int {
            $contributorId = $store->settingsForUpdate($userId)['contributor_id'];
            $store->switchOff($userId, $tool, $now);
            if ($contributorId === null) {
                return null;
            }
            $payload = PayloadBuilder::deletion($contributorId, $tool === BenchmarkStore::EVERY_TOOL ? null : $tool);
            $store->dropQueuedContributions($userId, $tool);

            return $store->queueDelete($userId, $tool, $contributorId, $store->installHashOf($userId), $payload, $now);
        });

        if ($sendId === null) {
            return ['state' => 'nothing_sent', 'send_id' => null, 'deleted' => [], 'receipt_id' => null, 'error' => ''];
        }

        return $this->attempt($store, $userId, $sendId, $now, includeCompleted: true)
            ?? throw new \RuntimeException('The queued benchmark delete is missing.');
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
            $result = $this->attempt($store, (int) $row['user_id'], (int) $row['send_id'], $now);
            if ($result !== null) {
                $tally[$result['state']]++;
            }
        }

        return $tally;
    }

    /**
     * Recheck a delete and hold the same account lock as contribution sends
     * until the service outcome is recorded. A completed row in an older
     * queue snapshot cannot reach the service again after a new contribution.
     *
     * @return array{state: 'deleted'|'pending'|'refused', send_id: int, deleted: array<string, int>, receipt_id: ?string, error: string}|null
     */
    private function attempt(BenchmarkStore $store, int $userId, int $sendId, int $now, bool $includeCompleted = false): ?array
    {
        return $this->conn->transaction(function () use ($store, $userId, $sendId, $now, $includeCompleted): ?array {
            $store->settingsForUpdate($userId);
            $row = $store->deleteSendForUpdate($userId, $sendId);
            if ($row === null) {
                return null;
            }
            if ($row['status'] === BenchmarkStore::QUEUED) {
                return $this->postQueued($store, $userId, $sendId, (string) $row['tool'], (string) $row['install_hash'], (string) $row['payload'], $now);
            }
            if (!$includeCompleted) {
                return null;
            }
            if ($row['status'] === BenchmarkStore::DELETED) {
                $answer = json_decode((string) $row['answer'], true, flags: JSON_THROW_ON_ERROR);

                return ['state' => 'deleted', 'send_id' => $sendId, 'deleted' => $answer['deleted'], 'receipt_id' => (string) $row['receipt_id'], 'error' => ''];
            }

            return ['state' => 'refused', 'send_id' => $sendId, 'deleted' => [], 'receipt_id' => null, 'error' => (string) $row['error']];
        });
    }

    /** @return array{state: 'deleted'|'pending'|'refused', send_id: int, deleted: array<string, int>, receipt_id: ?string, error: string} */
    private function postQueued(BenchmarkStore $store, int $userId, int $sendId, string $tool, string $installHash, string $payload, int $now): array
    {
        $answer = InstallRefusal::firstAccepted(BenchmarkIdentity::inTurn($this->db, $userId, $installHash),
            fn (array $identity): ServiceAnswer => $this->post($identity, $payload));
        if ($answer->ok()) {
            $deleted = self::counts($answer->json['deleted'] ?? null);
            $receipt = is_string($answer->json['receipt_id'] ?? null) ? $answer->json['receipt_id'] : null;
            if ($deleted === null || $receipt === null) {
                $error = 'the service answered without a receipt and counts';
                $store->recordAttempt($userId, $sendId, BenchmarkStore::QUEUED, null, null, $error, $now);

                return ['state' => 'pending', 'send_id' => $sendId, 'deleted' => [], 'receipt_id' => null, 'error' => $error];
            }
            // The service's own sentence about published releases is kept with
            // the receipt as it said it; the page shows DELETED_SENTENCE.
            $published = is_string($answer->json['published'] ?? null) ? mb_substr($answer->json['published'], 0, 500) : null;
            $kept = json_encode(['deleted' => $deleted, 'published' => $published], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $store->recordAttempt($userId, $sendId, BenchmarkStore::DELETED, $receipt, $kept, null, $now);
            $store->clearAfterDelete($userId, $tool, $now);

            return ['state' => 'deleted', 'send_id' => $sendId, 'deleted' => $deleted, 'receipt_id' => $receipt, 'error' => ''];
        }
        $waiting = InstallRefusal::waitingError($answer);
        if ($waiting !== null) {
            // Never dropped: kept queued, retried hourly, and shown to an admin.
            $store->recordAttempt($userId, $sendId, BenchmarkStore::QUEUED, null, null, $waiting, $now);

            return ['state' => 'pending', 'send_id' => $sendId, 'deleted' => [], 'receipt_id' => null, 'error' => $waiting];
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
