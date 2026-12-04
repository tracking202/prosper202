<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

use Prosper202\Database\Connection;
use Prosper202\Report\AccountZone;

/**
 * The daily send: for every account with a tool switched on and a group
 * picked, the last completed month (in the account's zone) is built
 * (NextContribution), written to the sent log as queued, then posted to
 * /contribute and the answer recorded. A month the service has acknowledged
 * is never sent again; one it could not be reached for stays queued and its
 * stored bytes are posted again, unchanged, by the next run; one it refused
 * stays refused. A tool with a delete still queued sends nothing until the
 * delete is confirmed (deletes are answered first: BenchmarkDeletes).
 */
final class ContributionSender
{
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

    /** @return array{sent: int, queued: int, refused: int, nothing: int} */
    public function run(int $now, int $deadline): array
    {
        $store = new BenchmarkStore($this->conn, $this->registry);
        $tally = ['sent' => 0, 'queued' => 0, 'refused' => 0, 'nothing' => 0];
        $on = [];
        foreach ($store->switchedOn() as $pair) {
            $on[$pair['user_id'] . "\0" . $pair['tool']] = $pair;
        }

        // Months still queued from earlier runs, for tools still switched on.
        foreach ($store->queued(BenchmarkStore::KIND_CONTRIBUTE) as $row) {
            if (time() > $deadline) {
                return $tally;
            }
            $key = (int) $row['user_id'] . "\0" . (string) $row['tool'];
            if (!isset($on[$key]) || $this->deletePending($store, (int) $row['user_id'], (string) $row['tool'])) {
                continue;
            }
            $tally[$this->post($store, (int) $row['user_id'], (string) $row['tool'], (int) $row['send_id'], (string) $row['payload'], $now)]++;
        }

        foreach ($on as $pair) {
            if (time() > $deadline) {
                break;
            }
            [$userId, $tool] = [$pair['user_id'], $pair['tool']];
            if ($this->deletePending($store, $userId, $tool)) {
                continue;
            }
            $next = NextContribution::of($store, $this->registry, $userId, $tool, AccountZone::read($this->conn, $userId), $now);
            if ($next->state !== NextContribution::READY || $next->payload === null) {
                $tally['nothing']++;
                continue;
            }
            $sendId = $store->queueContribution($userId, $next->payload, $now);
            $tally[$this->post($store, $userId, $tool, $sendId, $next->payload->json, $now)]++;
        }

        return $tally;
    }

    private function deletePending(BenchmarkStore $store, int $userId, string $tool): bool
    {
        foreach ($store->queuedDeletes($userId) as $row) {
            if ((string) $row['tool'] === $tool || (string) $row['tool'] === BenchmarkStore::EVERY_TOOL) {
                return true;
            }
        }

        return false;
    }

    /** @return 'sent'|'queued'|'refused' */
    private function post(BenchmarkStore $store, int $userId, string $tool, int $sendId, string $payloadJson, int $now): string
    {
        $identity = BenchmarkIdentity::forUser($this->db, $userId);
        if ($identity === null) {
            $store->recordAttempt($userId, $sendId, BenchmarkStore::QUEUED, null, null, 'the account is not active', $now);

            return 'queued';
        }
        try {
            $answer = ($this->client)()->contribute(PayloadBuilder::body($identity, $payloadJson));
        } catch (\RuntimeException | \LengthException $e) {
            $answer = ServiceAnswer::unreachable($e->getMessage());
        }
        if ($answer->ok()) {
            $status = is_string($answer->json['status'] ?? null) ? $answer->json['status'] : '';
            if (!in_array($status, BenchmarkStore::ACKNOWLEDGED, true)) {
                $store->recordAttempt($userId, $sendId, BenchmarkStore::QUEUED, null, null, 'the service answered an unknown status', $now);

                return 'queued';
            }
            $receipt = is_string($answer->json['receipt_id'] ?? null) ? $answer->json['receipt_id'] : null;
            $store->recordAttempt($userId, $sendId, $status, $receipt, null, null, $now);
            // A read answered "contribute to read" before this may be answered now.
            $store->clearReads($userId, $tool);

            return 'sent';
        }
        if ($answer->refused()) {
            $store->recordAttempt($userId, $sendId, BenchmarkStore::REFUSED, null, null, $answer->error, $now);

            return 'refused';
        }
        $store->recordAttempt($userId, $sendId, BenchmarkStore::QUEUED, null, null, $answer->error, $now);

        return 'queued';
    }
}
