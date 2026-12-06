<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

use Prosper202\Database\Connection;

/**
 * The daily send. For every account with a tool switched on and a group
 * picked, the open half-year period's contribution is built
 * (NextContribution), written to the sent log as queued, then posted to
 * /contribute and the answer recorded. A period the service holds is sent
 * again only when the group or the bucketed values change, as the next
 * revision with replaces true. A row the service could not be reached for
 * stays queued and its stored bytes are posted again, unchanged, by the next
 * run, until its period closes (then it is marked expired, never sent); one
 * it refused stays refused. A tool with a delete still queued sends nothing
 * until the delete is confirmed (deletes are answered first:
 * BenchmarkDeletes).
 *
 * A run takes minutes and the owner may switch a tool off or delete what it
 * shared while it does: the switch and the queued deletes are read again
 * under the account's lock before a row is queued and before each post, and
 * the post is made holding that lock, so a switch-off or a delete either
 * lands first and nothing is posted, or waits for the post and its delete
 * reaches the service after it (BenchmarkDeletes takes the same lock).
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

    /** @return array{sent: int, queued: int, refused: int, nothing: int, expired: int} */
    public function run(int $now, int $deadline): array
    {
        $store = new BenchmarkStore($this->conn, $this->registry);
        $tally = ['sent' => 0, 'queued' => 0, 'refused' => 0, 'nothing' => 0, 'expired' => 0];
        $on = [];
        foreach ($store->switchedOn() as $pair) {
            $on[$pair['user_id'] . "\0" . $pair['tool']] = $pair;
        }
        $open = Period::current($now);

        // Rows still queued from earlier runs: expired once their period has
        // closed, otherwise posted again, unchanged, for tools still switched on.
        foreach ($store->queued(BenchmarkStore::KIND_CONTRIBUTE) as $row) {
            if (time() > $deadline) {
                return $tally;
            }
            [$userId, $tool] = [(int) $row['user_id'], (string) $row['tool']];
            if ((string) $row['period'] !== $open) {
                $store->expire($userId, (int) $row['send_id'], $now);
                $tally['expired']++;
                continue;
            }
            if (!isset($on[$userId . "\0" . $tool]) || $this->deletePending($store, $userId, $tool)) {
                continue;
            }
            $outcome = $this->postIfStillSending($store, $userId, $tool, (int) $row['send_id'], (string) $row['payload'], $now);
            if ($outcome !== null) {
                $tally[$outcome]++;
            }
        }

        foreach ($on as $pair) {
            if (time() > $deadline) {
                break;
            }
            [$userId, $tool] = [$pair['user_id'], $pair['tool']];
            if ($this->deletePending($store, $userId, $tool)) {
                continue;
            }
            $next = NextContribution::of($store, $this->registry, $userId, $tool, $now);
            if ($next->state !== NextContribution::READY || $next->payload === null) {
                $tally['nothing']++;
                continue;
            }
            $payload = $next->payload;
            // Queue under the account's lock, and only if no other run has
            // written the period's log since NextContribution read it.
            $sendId = $this->conn->transaction(function () use ($store, $userId, $tool, $next, $payload, $now): ?int {
                $store->settingsForUpdate($userId);
                if (!$this->stillSends($store, $userId, $tool)) {
                    return null;
                }
                $latest = $store->latestInPeriod($userId, $tool, $payload->version, $payload->period);
                $latestId = $latest === null ? null : (int) $latest['send_id'];

                return $latestId === $next->latestSendId ? $store->queueContribution($userId, $payload, $next->revision, $now) : null;
            });
            if ($sendId === null) {
                $tally['nothing']++;
                continue;
            }
            $tally[$this->postIfStillSending($store, $userId, $tool, $sendId, $payload->json, $now) ?? 'nothing']++;
        }

        return $tally;
    }

    /**
     * Post a queued row holding the account's lock, if the tool is still
     * switched on, no delete of it is queued and the row is still queued;
     * null, and nothing posted, otherwise. The owner's save and delete wait
     * for the post (at most the client's timeout, under the server's lock
     * wait), which is what keeps a delete from reaching the service before
     * a contribution it should have removed.
     *
     * @return 'sent'|'queued'|'refused'|null
     */
    private function postIfStillSending(BenchmarkStore $store, int $userId, string $tool, int $sendId, string $payloadJson, int $now): ?string
    {
        return $this->conn->transaction(function () use ($store, $userId, $tool, $sendId, $payloadJson, $now): ?string {
            $store->settingsForUpdate($userId);
            if (!$this->stillSends($store, $userId, $tool) || !$store->isQueued($userId, $sendId)) {
                return null;
            }

            return $this->post($store, $userId, $tool, $sendId, $payloadJson, $now);
        });
    }

    /** Read under the account's lock (settingsForUpdate()): the tool is switched on and no delete of it is queued. */
    private function stillSends(BenchmarkStore $store, int $userId, string $tool): bool
    {
        return ($store->switches($userId)[$tool] ?? false) && !$this->deletePending($store, $userId, $tool);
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
        $identity = BenchmarkIdentity::forUser($this->db, $userId, allowInstallKey: false);
        if ($identity === null) {
            $store->recordAttempt($userId, $sendId, BenchmarkStore::QUEUED, null, null, 'the account is not active', $now);

            return 'queued';
        }
        if ($identity['api_key'] === '') {
            $store->recordAttempt($userId, $sendId, BenchmarkStore::QUEUED, null, null, InstallRefusal::NEEDS_OWN_KEY, $now);

            return 'queued';
        }
        // Only ever under the account's own key: under another customer's it
        // would count toward that customer's vote and privacy budget.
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
        $waiting = $answer->keyRefused() ? InstallRefusal::NEEDS_OWN_KEY : InstallRefusal::waitingError($answer);
        if ($waiting !== null) {
            // Not sent and not refused: the same bytes go on the next run.
            $store->recordAttempt($userId, $sendId, BenchmarkStore::QUEUED, null, null, $waiting, $now);

            return 'queued';
        }
        if ($answer->refused()) {
            $store->recordAttempt($userId, $sendId, BenchmarkStore::REFUSED, null, null, $answer->error, $now);

            return 'refused';
        }
        $store->recordAttempt($userId, $sendId, BenchmarkStore::QUEUED, null, null, $answer->error, $now);

        return 'queued';
    }
}
