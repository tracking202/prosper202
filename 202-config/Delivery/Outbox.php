<?php

declare(strict_types=1);

namespace Prosper202\Delivery;

use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;

/**
 * The delivery queue (202_outbox): what this install owes a receiver, written
 * in the transaction of the row it is about, sent by a worker, and kept as
 * the log of what became of it.
 *
 * - A worker claims a row by leasing it: lease_until is both the lease and
 *   the claim's name, so a failure reported by a claim that was replaced
 *   changes nothing. A success always settles a waiting row.
 * - A row whose worker died is due again once its lease ends.
 * - message_id is the idempotency key the receiver sees: one for the row's
 *   life, a replay included.
 * - Rows are written, and deleted, by primary key only, a few at a time: a
 *   range written here would hold gaps a conversion's own insert waits for
 *   inside its transaction.
 */
final class Outbox
{
    /** LTV webhook events; endpoint_id is the webhook (Ltv\WebhookDispatcher). */
    public const WEBHOOK = 'webhook';
    /** Slack notices; endpoint_id is the account, which has one Slack webhook (Notifications\SlackNoticeQueue). */
    public const SLACK = 'slack';
    /** Telegram notices; endpoint_id is the account, which has one bot (Notifications\TelegramNoticeQueue). */
    public const TELEGRAM = 'telegram';
    /** An attribution export's file; endpoint_id is the export and payload is '': the file is its own (Attribution\ExportDeliveries). */
    public const EXPORT = 'export';
    /** Every channel whose rows are here. */
    public const CHANNELS = [self::WEBHOOK, self::SLACK, self::TELEGRAM, self::EXPORT];

    public const PENDING = 'pending';
    public const DELIVERED = 'delivered';
    public const FAILED = 'failed';
    public const STATUSES = [self::PENDING, self::DELIVERED, self::FAILED];

    /** Seconds a claim holds a row: longer than any send. */
    public const LEASE_SECONDS = 300;
    /** Rows one INSERT takes. */
    public const INSERT_ROWS = 500;
    /** Tries of a worker's write that is a deadlock's victim. */
    public const DEADLOCK_TRIES = 3;
    private const DELETE_ROWS = 200;
    private const ANSWER_BYTES = 1000;
    /** Set with the change that fails a row: when it first did, kept through every retry and replay. */
    private const FIRST_FAILED = 'first_failed_at = IF(first_failed_at = 0, ?, first_failed_at)';

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * Queue rows, due now, in the caller's transaction if it holds one.
     *
     * @param list<array{endpoint_id: int, user_id: int, event_name: string, message_id: string, payload: string}> $rows
     * @throws QueryException when they were not all written
     */
    public function add(string $channel, array $rows, int $now): void
    {
        foreach (array_chunk($rows, self::INSERT_ROWS) as $chunk) {
            $written = $this->conn->executeUpdate($this->insert($channel, $chunk, $now));
            if ($written !== count($chunk)) {
                throw new QueryException('Queued ' . $written . ' of ' . count($chunk) . ' ' . $channel . ' deliveries');
            }
        }
    }

    /**
     * Queue one row as add() does: its number.
     *
     * @param array{endpoint_id: int, user_id: int, event_name: string, message_id: string, payload: string} $row
     * @throws QueryException when it was not written
     */
    public function addOne(string $channel, array $row, int $now): int
    {
        $id = $this->conn->executeInsert($this->insert($channel, [$row], $now));
        if ($id < 1) {
            throw new QueryException('The ' . $channel . ' delivery was not queued');
        }

        return $id;
    }

    /**
     * @param list<array{endpoint_id: int, user_id: int, event_name: string, message_id: string, payload: string}> $rows
     * @return \mysqli_stmt
     */
    private function insert(string $channel, array $rows, int $now)
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_outbox (channel, endpoint_id, user_id, event_name, message_id, payload,
                status, attempts, next_attempt_at, created_at, updated_at)
             VALUES ' . implode(', ', array_fill(0, count($rows), "(?, ?, ?, ?, ?, ?, 'pending', 0, ?, ?, ?)"))
        );
        $values = [];
        foreach ($rows as $row) {
            array_push($values, $channel, $row['endpoint_id'], $row['user_id'], $row['event_name'],
                $row['message_id'], $row['payload'], $now, $now, $now);
        }
        $this->conn->bind($stmt, str_repeat('siisssiii', count($rows)), $values);

        return $stmt;
    }

    /**
     * Whether a sender can record what it sends here: not between a deploy
     * and its upgrade, which adds the table or a column, when what waits is
     * left waiting.
     */
    public function isReady(): bool
    {
        try {
            $this->conn->prepareWrite('SELECT first_failed_at FROM 202_outbox LIMIT 0')->close();
        } catch (\Throwable $e) {
            if (self::isMissing($e) || Connection::isMysqlError($e, 1054, 'first_failed_at')) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /** Whether the failure is this code running before the upgrade made the table. */
    public static function isMissing(\Throwable $e): bool
    {
        return Connection::isMysqlError($e, 1146, '') && str_contains($e->getMessage(), '202_outbox');
    }

    /**
     * Take in a row another queue held, as it stood there.
     *
     * @param array{endpoint_id: int, user_id: int, event_name: string, message_id: string, payload: string, status: string,
     *     attempts: int, next_attempt_at: int, first_failed_at: int, last_status_code: int|null, last_response_body: string|null,
     *     created_at: int, updated_at: int} $row
     * @throws QueryException when it was not written
     */
    public function bring(string $channel, array $row): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_outbox (channel, endpoint_id, user_id, event_name, message_id, payload, status, attempts,
                next_attempt_at, first_failed_at, last_status_code, last_response_body, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $this->conn->bind($stmt, 'siissssiiiisii', [$channel, $row['endpoint_id'], $row['user_id'], $row['event_name'],
            $row['message_id'], $row['payload'], $row['status'], $row['attempts'], $row['next_attempt_at'], $row['first_failed_at'],
            $row['last_status_code'], $row['last_response_body'] === null ? null : self::text($row['last_response_body']),
            $row['created_at'], $row['updated_at']]);
        if ($this->conn->executeUpdate($stmt) !== 1) {
            throw new QueryException('A ' . $channel . ' delivery was not taken into the queue');
        }
    }

    /** Lease a due row: the lease, which every report of this try names, or null when another worker has it. */
    public function claim(int $userId, int $deliveryId, int $now): ?int
    {
        $lease = $now + self::LEASE_SECONDS;

        return $this->write(
            "UPDATE 202_outbox SET lease_until = ?
             WHERE delivery_id = ? AND user_id = ? AND status = 'pending' AND next_attempt_at <= ? AND lease_until <= ?",
            'iiiii',
            [$lease, $deliveryId, $userId, $now, $now]
        ) === 1 ? $lease : null;
    }

    /** The receiver took it. A Slack or Telegram notice's text, which nothing sends again, is not kept. */
    public function delivered(int $userId, int $deliveryId, ?int $statusCode, string $answer, int $now): void
    {
        $this->write(
            "UPDATE 202_outbox SET status = 'delivered', attempts = attempts + 1, lease_until = 0,
                last_status_code = ?, last_response_body = ?, updated_at = ?, payload = IF(channel IN ('slack', 'telegram'), '', payload)
             WHERE delivery_id = ? AND user_id = ? AND status = 'pending'",
            'isiii',
            [$statusCode, self::text($answer), $now, $deliveryId, $userId]
        );
    }

    /**
     * A try that failed: due again after RetryPolicy's wait, or failed when
     * it was the last or the receiver is gone.
     *
     * @param bool $final whether another try could only fail the same way (a refused address, a removed Slack webhook, a blocked Telegram bot)
     * @return string|null the row's status now, null when this claim no longer held it
     */
    public function tried(
        int $userId,
        int $deliveryId,
        int $lease,
        int $attempt,
        ?int $statusCode,
        string $answer,
        ?int $retryAfter,
        int $now,
        bool $final = false
    ): ?string {
        $status = $final || $attempt >= RetryPolicy::MAX_ATTEMPTS || $statusCode === RetryPolicy::GONE ? self::FAILED : self::PENDING;
        $written = $this->write(
            'UPDATE 202_outbox SET status = ?, attempts = ?, next_attempt_at = ?, lease_until = 0,
                last_status_code = ?, last_response_body = ?, updated_at = ?, ' . self::FIRST_FAILED . "
             WHERE delivery_id = ? AND user_id = ? AND status = 'pending' AND lease_until = ?",
            'siiisiiiii',
            [$status, $attempt, $now + RetryPolicy::delay($attempt, $retryAfter), $statusCode, self::text($answer),
                $now, $now, $deliveryId, $userId, $lease]
        );

        return $written === 1 ? $status : null;
    }

    /** Not a try: looked at again at $at. */
    public function later(int $userId, int $deliveryId, int $lease, int $at): void
    {
        $this->write(
            "UPDATE 202_outbox SET next_attempt_at = ?, lease_until = 0
             WHERE delivery_id = ? AND user_id = ? AND status = 'pending' AND lease_until = ?",
            'iiii',
            [$at, $deliveryId, $userId, $lease]
        );
    }

    /** Never sent, for a reason of this install's own; not a try. */
    public function stopped(int $userId, int $deliveryId, int $lease, string $reason, int $now): void
    {
        $this->write(
            "UPDATE 202_outbox SET status = 'failed', lease_until = 0, last_status_code = NULL,
                last_response_body = ?, updated_at = ?, " . self::FIRST_FAILED . "
             WHERE delivery_id = ? AND user_id = ? AND status = 'pending' AND lease_until = ?",
            'siiiii',
            [self::text($reason), $now, $now, $deliveryId, $userId, $lease]
        );
    }

    /**
     * Fail, unsent, up to $limit of a channel's rows that were queued (or
     * last replayed) before $before and are still waiting. How many it took.
     */
    public function expire(string $channel, int $before, string $reason, int $limit, int $now): int
    {
        $stmt = $this->conn->prepareWrite(
            "SELECT delivery_id, user_id FROM 202_outbox
             WHERE channel = ? AND status = 'pending' AND next_attempt_at <= ? AND lease_until <= ?
               AND created_at < ? AND replayed_at < ?
             ORDER BY created_at, delivery_id LIMIT ?"
        );
        $this->conn->bind($stmt, 'siiiii', [$channel, $now, $now, $before, $before, $limit]);
        $expired = 0;
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $expired += $this->write(
                "UPDATE 202_outbox SET status = 'failed', last_status_code = NULL, last_response_body = ?, updated_at = ?,
                    " . self::FIRST_FAILED . "
                 WHERE delivery_id = ? AND user_id = ? AND status = 'pending' AND lease_until <= ?",
                'siiiii',
                [self::text($reason), $now, $now, (int) $row['delivery_id'], (int) $row['user_id'], $now]
            );
        }

        return $expired;
    }

    /**
     * Delete up to $limit of a channel's rows that were queued, and last
     * changed, before $before and wait for nothing. How many it took.
     */
    public function prune(string $channel, int $before, int $limit): int
    {
        $stmt = $this->conn->prepareWrite(
            "SELECT delivery_id, user_id FROM 202_outbox
             WHERE channel = ? AND status IN ('delivered', 'failed') AND created_at < ? AND updated_at < ? LIMIT ?"
        );
        $this->conn->bind($stmt, 'siii', [$channel, $before, $before, $limit]);
        $pruned = 0;
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $pruned += $this->write(
                "DELETE FROM 202_outbox WHERE delivery_id = ? AND user_id = ? AND status <> 'pending' AND updated_at < ?",
                'iii',
                [(int) $row['delivery_id'], (int) $row['user_id'], $before]
            );
        }

        return $pruned;
    }

    /**
     * Send one of the account's failed deliveries again: the same message,
     * under the same message_id, with all its tries. False when the account
     * has no such row, or it is not failed.
     */
    public function replay(int $userId, string $channel, int $deliveryId, int $now): bool
    {
        return $this->write(
            "UPDATE 202_outbox SET status = 'pending', attempts = 0, next_attempt_at = ?, lease_until = 0,
                replayed_at = ?, updated_at = ?
             WHERE delivery_id = ? AND user_id = ? AND channel = ? AND status = 'failed'",
            'iiiiis',
            [$now, $now, $now, $deliveryId, $userId, $channel]
        ) === 1;
    }

    /**
     * Delete an account's deliveries on a channel, or those to one of its
     * endpoints, oldest first. In no transaction each batch commits alone. In
     * the caller's the rows stay locked until it ends, but the gaps between
     * them do not; MariaDB locks the end of the table with the newest row, so
     * that one goes last.
     */
    public function deleteOf(int $userId, string $channel, ?int $endpointId = null): void
    {
        $after = 0;
        do {
            $stmt = $this->conn->prepareWrite('SELECT delivery_id FROM 202_outbox WHERE user_id = ? AND channel = ?'
                . ($endpointId === null ? '' : ' AND endpoint_id = ?') . ' AND delivery_id > ? ORDER BY delivery_id LIMIT ' . self::DELETE_ROWS);
            $this->conn->bind($stmt, $endpointId === null ? 'isi' : 'isii', $endpointId === null ? [$userId, $channel, $after] : [$userId, $channel, $endpointId, $after]);
            $ids = array_map('intval', array_column($this->conn->fetchAll($stmt), 'delivery_id'));
            $this->eachByKey('DELETE FROM 202_outbox WHERE delivery_id = ? AND user_id = ?', $userId, $ids);
            $after = $ids === [] ? 0 : max($ids);
        } while (count($ids) === self::DELETE_ROWS);
    }

    /**
     * Run a write of one row of a queue for each of the account's keys,
     * together: a list of keys in one statement may be answered by a range of
     * the account's index.
     *
     * @param string $sql with the key and the account bound, in that order
     * @param list<int> $ids
     */
    public function eachByKey(string $sql, int $userId, array $ids): void
    {
        $run = function () use ($sql, $userId, $ids): void {
            foreach ($ids as $id) {
                $this->write($sql, 'ii', [$id, $userId]);
            }
        };
        $this->conn->inTransaction() ? $run() : $this->conn->transaction($run);
    }

    /**
     * One write, run again up to DEADLOCK_TRIES when it is a deadlock's
     * victim and no transaction of the caller's went with it (CLAUDE.md #34);
     * the rows changed.
     *
     * @param array<int, mixed> $values
     */
    public function write(string $sql, string $types, array $values): int
    {
        for ($try = 1;; $try++) {
            $stmt = $this->conn->prepareWrite($sql);
            $this->conn->bind($stmt, $types, $values);
            try {
                return $this->conn->executeUpdate($stmt);
            } catch (QueryException | \mysqli_sql_exception $e) {
                // STRICT|ERROR reporting throws mysqli's own exception (isMysqlError() reads both).
                if (
                    $try >= self::DEADLOCK_TRIES || $this->conn->inTransaction()
                    || !Connection::isMysqlError($e, 1213, 'Deadlock found')
                ) {
                    throw $e;
                }
            }
        }
    }

    /** A receiver's answer is any bytes: cut and scrubbed, so a strict sql_mode stores the outcome. */
    private static function text(string $answer): string
    {
        return mb_strcut(mb_scrub($answer, 'UTF-8'), 0, self::ANSWER_BYTES, 'UTF-8');
    }
}
