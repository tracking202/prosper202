<?php

declare(strict_types=1);

namespace Prosper202\Attribution;

use Prosper202\Database\Connection;
use Prosper202\Delivery\Outbox;
use Prosper202\Delivery\ReceiverTurns;
use Prosper202\Delivery\RetryPolicy;
use Prosper202\Ltv\DeliveryReason;
use Prosper202\Notifications\PostbackSender;

/**
 * Sends the files of finished exports to their webhooks, through the delivery
 * queue (Delivery\Outbox) by its rules: RetryPolicy's tries, ReceiverTurns'
 * order, a lease per send. ExportRunner writes a file and queues its delivery
 * in the transaction that completes the job; nothing here runs an export.
 *
 * What is sent is the file as it was written, on every try and when a failed
 * delivery is sent again, under the one id derived from the export
 * (WebhookSender::exportMessageId()). A file that is gone fails the delivery
 * and says so. Each export names its own webhook, so none is marked dead or
 * switched off: a refusal another try would meet the same way (an address not
 * called, a redirect, a 4xx but 408 and 429) fails that delivery alone.
 */
final class ExportDeliveries
{
    public const EVENT = 'attribution.export.completed';
    /** How the reason of a delivery whose file is gone begins: it is not sent again. */
    public const FILE_GONE = 'the export\'s file is gone';
    public const EXPIRED = 'expired: still unsent 7 days after the export was written, so it was not sent';

    /** Deliveries tried in a run. */
    private const LIMIT = 200;
    /** Rows moved in from failed jobs of before 1.9.82, and expired, in a run. */
    private const TIDY_ROWS = 200;

    private readonly Outbox $outbox;
    /** @var \Closure(): (int|float) */
    private readonly \Closure $clock;

    /** @param (callable(): (int|float))|null $clock */
    public function __construct(
        private readonly Connection $conn,
        private readonly ExportFiles $files = new ExportFiles(),
        private readonly WebhookSender $sender = new WebhookSender(),
        ?callable $clock = null,
    ) {
        $this->outbox = new Outbox($conn);
        $this->clock = $clock === null ? static fn (): float => microtime(true) : $clock(...);
    }

    /** Queue a finished export's file, in the transaction that completes the job. @param array<string, mixed> $export its row */
    public static function queue(Connection $conn, array $export, int $now): void
    {
        (new Outbox($conn))->addOne(Outbox::EXPORT, self::message($export), $now);
    }

    /**
     * @param array<string, mixed> $export
     * @return array{endpoint_id: int, user_id: int, event_name: string, message_id: string, payload: string}
     */
    private static function message(array $export): array
    {
        $id = (int) $export['export_id'];

        return ['endpoint_id' => $id, 'user_id' => (int) $export['user_id'], 'event_name' => self::EVENT,
            'message_id' => WebhookSender::exportMessageId((string) $export['webhook_secret'], $id), 'payload' => ''];
    }

    /**
     * Send what is due, for about $seconds.
     *
     * @return array{delivered: int, undelivered: int, retrying: int}
     * @throws \Prosper202\Database\Exceptions\QueryException when the queue cannot be read or written
     */
    public function sendDue(int $seconds): array
    {
        $out = ['delivered' => 0, 'undelivered' => 0, 'retrying' => 0];
        if (!$this->outbox->isReady()) {
            return $out;
        }
        $this->takeFailedJobs();
        $now = $this->now();
        $seconds = max(1, $seconds);
        // No longer run for a receiver that begins to hang: this one fits several such tries.
        $turns = new ReceiverTurns($this->conn, Outbox::EXPORT, $this->clock, ($this->clock)() + $seconds, self::LIMIT, $seconds / self::LIMIT, 0);
        /** @var array<string, true> $unanswered */
        $unanswered = [];
        $page = fn (int $exportId, array $after, int $rows): array => $this->due($exportId, $now, $after, $rows);
        foreach ($turns->rows($this->waiting($now), $page) as $row) {
            $origin = PostbackSender::origin((string) $row['webhook_url']);
            if (isset($unanswered[$origin])) {
                $turns->rest(true);
                continue;
            }
            $id = (int) $row['delivery_id'];
            $userId = (int) $row['user_id'];
            $exportId = (int) $row['export_id'];
            $lease = $this->outbox->claim($userId, $id, $this->now());
            if ($lease === null) {
                continue;
            }
            try {
                $body = $this->files->read((string) $row['file_path']);
                $why = $body === null ? self::FILE_GONE . ' from this server, so nothing was sent; make the export again' : null;
            } catch (\RuntimeException $e) {
                // Unreadable, which a later try may find mended, or a corrupt name.
                $body = null;
                $why = $e->getMessage();
            }
            $attempt = (int) $row['attempts'] + 1;
            if ($body === null && str_starts_with((string) $why, self::FILE_GONE)) {
                $this->outbox->stopped($userId, $id, $lease, (string) $why, $this->now());
                $status = Outbox::FAILED;
            } elseif ($body === null) {
                $status = $this->outbox->tried($userId, $id, $lease, $attempt, null, (string) $why, null, $this->now());
            } else {
                $result = $this->sender->send((string) $row['webhook_url'], (string) $row['webhook_secret'], $body, $exportId, $attempt);
                $turns->tried($result->delivered);
                if ($result->delivered) {
                    $this->outbox->delivered($userId, $id, $result->status, '', $this->now());
                    $out['delivered']++;
                    continue;
                }
                if ($result->retryable && $result->status === null) {
                    $unanswered[$origin] = true;
                }
                if (isset($unanswered[$origin]) || ($result->retryAfter ?? 0) > 0) {
                    $turns->rest();
                }
                $status = $this->outbox->tried($userId, $id, $lease, $attempt, $result->status,
                    DeliveryReason::redactSafely((string) $result->error, (string) $row['webhook_secret']),
                    $result->retryAfter, $this->now(), !$result->retryable);
            }
            if ($status !== null) {
                $out[$status === Outbox::PENDING ? 'retrying' : 'undelivered']++;
            }
        }
        $out['undelivered'] += $this->outbox->expire(Outbox::EXPORT, $now - RetryPolicy::MAX_AGE_SECONDS, self::EXPIRED, self::TIDY_ROWS, $this->now());

        return $out;
    }

    /**
     * Before 1.9.82 a delivery that failed failed its job, whose file was
     * ready. Such a job is completed, and its delivery kept as a failed one,
     * which can be sent again. One the old code still retries is pending, and
     * ExportRunner queues its file.
     */
    private function takeFailedJobs(): void
    {
        $store = new ExportStore($this->conn);
        foreach ($store->failedWithFile(self::TIDY_ROWS) as $export) {
            $this->conn->transaction(function () use ($store, $export): void {
                if (!$store->completeUndelivered((int) $export['export_id'], (int) $export['user_id'])) {
                    return;
                }
                $at = (int) ($export['completed_at'] ?? $export['updated_at']);
                $this->outbox->bring(Outbox::EXPORT, self::message($export) + [
                    'status' => Outbox::FAILED, 'attempts' => (int) $export['attempts'], 'next_attempt_at' => $at, 'first_failed_at' => $at,
                    'last_status_code' => $export['webhook_status_code'] === null ? null : (int) $export['webhook_status_code'],
                    'last_response_body' => DeliveryReason::redactSafely((string) $export['last_error'], (string) $export['webhook_secret']),
                    'created_at' => (int) $export['created_at'], 'updated_at' => $at,
                ]);
            });
        }
    }

    /** @return array<int, int> each export with a delivery due, and since when: what waits is few, and read by its index alone */
    private function waiting(int $now): array
    {
        $stmt = $this->conn->prepareWrite(
            "SELECT endpoint_id, MIN(next_attempt_at) AS due FROM 202_outbox FORCE INDEX (queued)
             WHERE channel = 'export' AND status = 'pending' GROUP BY endpoint_id"
        );

        return ReceiverTurns::due(array_column($this->conn->fetchAll($stmt), 'due', 'endpoint_id'), $now);
    }

    /**
     * @param array{int, int} $after
     * @return list<array<string, mixed>>
     */
    private function due(int $exportId, int $now, array $after, int $rows): array
    {
        $oldest = $now - RetryPolicy::MAX_AGE_SECONDS;
        $stmt = $this->conn->prepareWrite(
            "SELECT d.delivery_id, d.delivery_id AS turn_id, d.user_id, d.attempts, d.next_attempt_at,
                    e.export_id, e.webhook_url, e.webhook_secret, e.file_path
             FROM 202_outbox d FORCE INDEX (endpoint_due)
             JOIN 202_attribution_exports e ON e.export_id = d.endpoint_id AND e.user_id = d.user_id
             WHERE d.channel = 'export' AND d.endpoint_id = ? AND d.status = 'pending' AND d.next_attempt_at <= ?
               AND (d.next_attempt_at > ? OR (d.next_attempt_at = ? AND d.delivery_id > ?))
               AND d.lease_until <= ? AND (d.created_at >= ? OR d.replayed_at >= ?)
             ORDER BY d.next_attempt_at, d.delivery_id LIMIT ?"
        );
        $this->conn->bind($stmt, 'iiiiiiiii', [$exportId, $now, $after[0], $after[0], $after[1], $now, $oldest, $oldest, $rows]);

        return $this->conn->fetchAll($stmt);
    }

    private function now(): int
    {
        return (int) ($this->clock)();
    }
}
