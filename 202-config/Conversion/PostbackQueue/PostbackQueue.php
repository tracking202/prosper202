<?php

declare(strict_types=1);

namespace Prosper202\Conversion\PostbackQueue;

use Prosper202\Click\LatestVisit;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * 202_postback_queue: the server postbacks answered before they were
 * recorded. A receipt is `queued` until its conversion is on file (`done`) or
 * it has used its tries (`failed`, kept whole so it can be tried again).
 *
 * One click's receipts are taken in the order they came: only its oldest
 * unfinished one is ever offered. A claim is a statement of its own that counts
 * the try before the work and moves the row out of the selection for
 * LEASE_SECONDS, so a killed worker's receipt comes back by itself and a
 * receipt that kills its worker runs out of tries. Two workers on one receipt
 * is safe: the writer recognises the second.
 */
final class PostbackQueue
{
    public const QUEUED = 'queued';
    public const DONE = 'done';
    public const FAILED = 'failed';

    /** Seconds to wait after each failed try; the last try is the one after the last wait. */
    public const WAITS = [10, 30, 60, 120, 300, 600, 1800];
    public const MAX_TRIES = 8;
    public const LEASE_SECONDS = 60;
    /** How long a failure that is the server's, not the receipt's, is tried before it is `failed` too. */
    public const OUTAGE_SECONDS = 259200;
    /** Unfinished receipts one click may have; the next postback for it is recorded before it is answered. */
    public const MAX_PER_CLICK = 50;
    public const DONE_KEPT_SECONDS = 86400;
    public const FAILED_KEPT_SECONDS = 2592000;

    private const TABLE = TableRegistry::POSTBACK_QUEUE;
    private const COLUMNS = 'q.receipt_id, q.user_id, q.click_id, q.endpoint, q.attempts, q.next_attempt_at, q.received_at, q.inbound_id, q.payload, q.last_error';
    private const OLDEST_OF_ITS_CLICK = 'NOT EXISTS (SELECT 1 FROM 202_postback_queue AS earlier WHERE earlier.click_id = q.click_id'
        . " AND earlier.user_id = q.user_id AND earlier.status = 'queued' AND earlier.receipt_id < q.receipt_id)";

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * The receipt's id once it is committed; null when this postback is to be
     * recorded before it is answered. It is received when its sale is dated,
     * which is when the request came: a second look at the clock can be a
     * second later.
     */
    public function accept(string $endpoint, Receipt $receipt): ?int
    {
        $came = (int) $receipt->log['conv_time'];
        $payload = $receipt->encode();
        if ($payload === null || $this->isOnFile($receipt) || $this->unfinishedOf($receipt->clickId()) >= self::MAX_PER_CLICK) {
            return null;
        }
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_postback_queue (user_id, click_id, endpoint, status, next_attempt_at, received_at, payload)'
            . " VALUES (?, ?, ?, 'queued', ?, ?, ?)"
        );
        $this->conn->bind($stmt, 'iisiis', [$receipt->userId(), $receipt->clickId(), $endpoint, $came, $came, $payload]);

        return $this->conn->executeInsert($stmt);
    }

    /** A retry of a sale on file, or an id-less hit on a converted click, is answered by the writer: it has little to do. */
    private function isOnFile(Receipt $receipt): bool
    {
        if ($receipt->transactionId === '') {
            $stmt = $this->conn->prepareRead(
                'SELECT 1 AS found FROM ' . LatestVisit::of('?') . ' AS c WHERE ' . LatestVisit::anyVisitIsLead('c')
            );
            $this->conn->bind($stmt, 'i', [$receipt->clickId()]);
        } else {
            $stmt = $this->conn->prepareRead(
                'SELECT 1 AS found FROM 202_conversion_logs WHERE click_id = ? AND user_id = ? AND transaction_id = ? LIMIT 1'
            );
            $this->conn->bind($stmt, 'iis', [$receipt->clickId(), $receipt->userId(), $receipt->transactionId]);
        }

        return $this->conn->fetchOne($stmt) !== null;
    }

    public function unfinishedOf(int $clickId): int
    {
        $stmt = $this->conn->prepareWrite('SELECT COUNT(*) AS n FROM ' . self::TABLE . " WHERE click_id = ? AND status = 'queued'");
        $this->conn->bind($stmt, 'i', [$clickId]);

        return (int) ($this->conn->fetchOne($stmt)['n'] ?? 0);
    }

    /**
     * Receipts due now, each the oldest unfinished of its click.
     *
     * @return list<array<string, mixed>>
     */
    public function due(int $now, int $limit): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT ' . self::COLUMNS . ' FROM ' . self::TABLE . " AS q WHERE q.status = 'queued' AND q.next_attempt_at <= ? AND "
            . self::OLDEST_OF_ITS_CLICK . ' ORDER BY q.next_attempt_at, q.receipt_id LIMIT ?'
        );
        $this->conn->bind($stmt, 'ii', [$now, $limit]);

        return $this->conn->fetchAll($stmt);
    }

    /** @return array<string, mixed>|null the click's oldest unfinished receipt, due or not */
    public function oldestOf(int $clickId): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT ' . self::COLUMNS . ' FROM ' . self::TABLE . " AS q WHERE q.click_id = ? AND q.status = 'queued' ORDER BY q.receipt_id LIMIT 1"
        );
        $this->conn->bind($stmt, 'i', [$clickId]);

        return $this->conn->fetchOne($stmt);
    }

    /** Counts a try and holds the receipt for LEASE_SECONDS; false when another worker took it since it was read. */
    public function claim(int $userId, int $receiptId, int $attempts, int $now): bool
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE ' . self::TABLE . " SET attempts = attempts + 1, next_attempt_at = ? WHERE receipt_id = ? AND user_id = ? AND status = 'queued' AND attempts = ?"
        );
        $this->conn->bind($stmt, 'iiii', [$now + self::LEASE_SECONDS, $receiptId, $userId, $attempts]);

        return $this->conn->executeUpdate($stmt) === 1;
    }

    /** Its conversion is on file. The first worker to say so is believed; false for a later one. */
    public function finish(int $userId, int $receiptId, string $outcome, ?int $conversionId, int $now): bool
    {
        return $this->end($userId, $receiptId, self::DONE, $outcome, $conversionId, '', $now, ', payload = NULL');
    }

    /** No try is left: the receipt keeps what it needs to be tried again. */
    public function fail(int $userId, int $receiptId, string $outcome, string $error, int $now): bool
    {
        return $this->end($userId, $receiptId, self::FAILED, $outcome, null, $error, $now, '');
    }

    private function end(int $userId, int $receiptId, string $status, string $outcome, ?int $conversionId, string $error, int $now, string $also): bool
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE ' . self::TABLE . ' SET status = ?, outcome = ?, conversion_id = ?, last_error = ?, finished_at = ?' . $also
            . " WHERE receipt_id = ? AND user_id = ? AND status = 'queued'"
        );
        $this->conn->bind($stmt, 'ssisiii', [$status, $outcome, $conversionId, mb_substr($error, 0, 500, 'UTF-8'), $now, $receiptId, $userId]);

        return $this->conn->executeUpdate($stmt) === 1;
    }

    /** @param int $tries what the receipt has used, this one included unless it is not held against it */
    public function retryAt(int $userId, int $receiptId, string $error, int $at, int $tries): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE ' . self::TABLE . " SET next_attempt_at = ?, last_error = ?, attempts = ? WHERE receipt_id = ? AND user_id = ? AND status = 'queued'"
        );
        $this->conn->bind($stmt, 'isiii', [$at, mb_substr($error, 0, 500, 'UTF-8'), $tries, $receiptId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Name the log line of the request, written after the receipt was. A worker
     * that finished before this found no line to settle, so what it said is answered.
     *
     * @return array{status: string, outcome: string, conversion_id: int|null, last_error: string}|null
     */
    public function nameInboundRow(int $userId, int $receiptId, int $inboundId): ?array
    {
        $stmt = $this->conn->prepareWrite('UPDATE ' . self::TABLE . ' SET inbound_id = ? WHERE receipt_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'iii', [$inboundId, $receiptId, $userId]);
        $this->conn->executeUpdate($stmt);
        $stmt = $this->conn->prepareWrite('SELECT status, outcome, conversion_id, last_error FROM ' . self::TABLE . ' WHERE receipt_id = ?');
        $this->conn->bind($stmt, 'i', [$receiptId]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null || $row['status'] === self::QUEUED ? null : [
            'status' => (string) $row['status'],
            'outcome' => (string) $row['outcome'],
            'conversion_id' => $row['conversion_id'] === null ? null : (int) $row['conversion_id'],
            'last_error' => (string) $row['last_error'],
        ];
    }

    public function inboundRowOf(int $receiptId): ?int
    {
        $stmt = $this->conn->prepareWrite('SELECT inbound_id FROM ' . self::TABLE . ' WHERE receipt_id = ?');
        $this->conn->bind($stmt, 'i', [$receiptId]);
        $id = $this->conn->fetchOne($stmt)['inbound_id'] ?? null;

        return $id === null ? null : (int) $id;
    }

    /**
     * The account's receipts not recorded yet, and the newest that failed.
     *
     * @return array{enabled: bool, waiting: int, oldest_waiting_at: int|null, failed: int, failed_receipts: list<array<string, mixed>>}
     */
    public function status(int $userId, int $limit = 50): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT status, COUNT(*) AS n, MIN(received_at) AS oldest FROM ' . self::TABLE
            . " WHERE user_id = ? AND status IN ('queued', 'failed') GROUP BY status"
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $counts = array_column($this->conn->fetchAll($stmt), null, 'status');
        $stmt = $this->conn->prepareRead(
            'SELECT receipt_id, endpoint, click_id, received_at, finished_at, attempts, outcome, last_error, inbound_id, payload FROM ' . self::TABLE
            . " WHERE user_id = ? AND status = 'failed' ORDER BY receipt_id DESC LIMIT ?"
        );
        $this->conn->bind($stmt, 'ii', [$userId, $limit]);
        $failed = array_map(static function (array $row): array {
            try {
                $receipt = Receipt::decode($row['payload'] === null ? null : (string) $row['payload']);
            } catch (UnreadableReceipt) {
                $receipt = null;
            }

            return [
                'receipt_id' => (int) $row['receipt_id'],
                'endpoint' => (string) $row['endpoint'],
                'click_id' => (int) $row['click_id'],
                'transaction_id' => $receipt === null || $receipt->transactionId === '' ? null : $receipt->transactionId,
                'received_at' => (int) $row['received_at'],
                'failed_at' => (int) $row['finished_at'],
                'attempts' => (int) $row['attempts'],
                'outcome' => (string) $row['outcome'],
                'error' => (string) $row['last_error'],
                'inbound_id' => $row['inbound_id'] === null ? null : (int) $row['inbound_id'],
            ];
        }, $this->conn->fetchAll($stmt));

        return [
            'enabled' => FastPostbacks::enabledFor($this->conn, $userId),
            'waiting' => (int) ($counts[self::QUEUED]['n'] ?? 0),
            'oldest_waiting_at' => isset($counts[self::QUEUED]) ? (int) $counts[self::QUEUED]['oldest'] : null,
            'failed' => (int) ($counts[self::FAILED]['n'] ?? 0),
            'failed_receipts' => $failed,
        ];
    }

    /** Give the account's failed receipts, or one of them, their tries back; how many. */
    public function retry(int $userId, ?int $receiptId, int $now): int
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE ' . self::TABLE . " SET status = 'queued', attempts = 0, next_attempt_at = ?, finished_at = NULL"
            . " WHERE user_id = ? AND status = 'failed'" . ($receiptId === null ? '' : ' AND receipt_id = ?')
        );
        $receiptId === null
            ? $this->conn->bind($stmt, 'ii', [$now, $userId])
            : $this->conn->bind($stmt, 'iii', [$now, $userId, $receiptId]);

        return $this->conn->executeUpdate($stmt);
    }

    public static function retryMessage(int $queued): string
    {
        return $queued === 0 ? 'No postback has failed, so there was nothing to try again.'
            : ($queued === 1 ? '1 postback is' : $queued . ' postbacks are')
                . ' waiting again. The next postback or the next cron run records ' . ($queued === 1 ? 'it.' : 'them.');
    }

    /** Receipts recorded over a day ago, and failed ones nobody tried again in 30 days. */
    public function prune(int $now, int $batch = 5000): int
    {
        $gone = 0;
        foreach ([self::DONE => self::DONE_KEPT_SECONDS, self::FAILED => self::FAILED_KEPT_SECONDS] as $status => $kept) {
            $stmt = $this->conn->prepareWrite('SELECT DISTINCT user_id FROM ' . self::TABLE . ' WHERE status = ? AND finished_at < ?');
            $this->conn->bind($stmt, 'si', [$status, $now - $kept]);
            foreach (array_column($this->conn->fetchAll($stmt), 'user_id') as $userId) {
                do {
                    $stmt = $this->conn->prepareWrite('DELETE FROM ' . self::TABLE . ' WHERE user_id = ? AND status = ? AND finished_at < ? LIMIT ?');
                    $this->conn->bind($stmt, 'isii', [(int) $userId, $status, $now - $kept, $batch]);
                    $went = $this->conn->executeUpdate($stmt);
                    $gone += $went;
                } while ($went === $batch);
            }
        }

        return $gone;
    }
}
