<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Delivery\Outbox;

/**
 * 202_ltv_webhook_deliveries, the webhooks' own queue until 1.9.82, emptied
 * into the delivery queue (Delivery\Outbox): the rows an upgrade found there,
 * and those code from before it, or running before the upgrade made the new
 * table, still writes. A row keeps its delivery id and its message id, so a
 * receiver that has seen it knows it again.
 *
 * A waiting row is taken only once it is due. The old dispatcher claims a row
 * by moving its due time on, so one it is sending is left to it: its result
 * is recorded there, and the row is taken as delivered.
 */
final class OldWebhookQueue
{
    public const ROWS = 200;

    private const COLUMNS = 'delivery_id, webhook_id, user_id, event_name, payload, status, attempts, next_attempt_at,'
        . ' last_status_code, last_response_body, created_at, updated_at';

    public function __construct(private readonly Connection $conn)
    {
    }

    /** Queue rows here, for code whose upgrade has not made the new table. @param list<array<string, mixed>> $rows Outbox::add()'s */
    public function add(array $rows, int $now): void
    {
        foreach (array_chunk($rows, Outbox::INSERT_ROWS) as $chunk) {
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_ltv_webhook_deliveries
                    (webhook_id, user_id, event_name, payload, status, attempts, next_attempt_at, created_at, updated_at)
                 VALUES ' . implode(', ', array_fill(0, count($chunk), "(?, ?, ?, ?, 'pending', 0, ?, ?, ?)"))
            );
            $values = [];
            foreach ($chunk as $row) {
                array_push($values, $row['endpoint_id'], $row['user_id'], $row['event_name'], $row['payload'], $now, $now, $now);
            }
            $this->conn->bind($stmt, str_repeat('iissiii', count($chunk)), $values);
            $written = $this->conn->executeUpdate($stmt);
            if ($written !== count($chunk)) {
                throw new QueryException('Queued ' . $written . ' of ' . count($chunk) . ' webhook deliveries');
            }
        }
    }

    /**
     * Take up to ROWS waiting rows that are due and not too old to be sent,
     * oldest due first. How many it took.
     */
    public function takeDue(int $now): int
    {
        return $this->take(
            "SELECT delivery_id FROM 202_ltv_webhook_deliveries
             WHERE status = 'pending' AND next_attempt_at BETWEEN ? AND ? AND created_at >= ?
             ORDER BY next_attempt_at, delivery_id LIMIT " . self::ROWS,
            // None is due before it was queued, so the stale ones are not even read.
            [$now - WebhookDispatcher::MAX_AGE_SECONDS, $now, $now - WebhookDispatcher::MAX_AGE_SECONDS],
            $now,
            $now
        );
    }

    /** Take up to ROWS waiting rows that are due and too old to be sent: they arrive expired. How many it took. */
    public function takeStale(int $now): int
    {
        return $this->take(
            "SELECT delivery_id FROM 202_ltv_webhook_deliveries
             WHERE status = 'pending' AND next_attempt_at <= ? AND created_at < ? LIMIT " . self::ROWS,
            [$now, $now - WebhookDispatcher::MAX_AGE_SECONDS],
            $now,
            $now
        );
    }

    /** Take up to ROWS rows whose outcome is known, the newest first: the log of before the upgrade. How many it took. */
    public function takeSettled(int $now): int
    {
        return $this->take(
            "SELECT delivery_id FROM 202_ltv_webhook_deliveries
             WHERE status IN ('delivered', 'failed') ORDER BY delivery_id DESC LIMIT " . self::ROWS,
            [],
            $now,
            $now
        );
    }

    /**
     * Take every row of one webhook, for a revival, which holds the
     * dispatchers' lock and so knows that none is being sent.
     */
    public function takeAllOf(int $userId, int $webhookId, int $now): void
    {
        do {
            $taken = $this->take(
                'SELECT delivery_id FROM 202_ltv_webhook_deliveries WHERE webhook_id = ? AND user_id = ?
                 ORDER BY delivery_id LIMIT ' . self::ROWS,
                [$webhookId, $userId],
                PHP_INT_MAX,
                $now
            );
        } while ($taken === self::ROWS);
    }

    /** Delete the rows of a webhook that is gone, by key as Outbox::deleteOf() does. */
    public function deleteOf(int $userId, int $webhookId): void
    {
        do {
            $stmt = $this->conn->prepareWrite('SELECT delivery_id FROM 202_ltv_webhook_deliveries WHERE webhook_id = ? AND user_id = ? LIMIT ' . self::ROWS);
            $this->conn->bind($stmt, 'ii', [$webhookId, $userId]);
            $ids = array_map('intval', array_column($this->conn->fetchAll($stmt), 'delivery_id'));
            (new Outbox($this->conn))->eachByKey('DELETE FROM 202_ltv_webhook_deliveries WHERE delivery_id = ? AND user_id = ?', $userId, $ids);
        } while (count($ids) === self::ROWS);
    }

    /**
     * Move the rows a select names, each checked again under its lock: a
     * waiting row not due by $dueBy was claimed since, and stays.
     *
     * @param list<int> $binds
     */
    private function take(string $select, array $binds, int $dueBy, int $now): int
    {
        $stmt = $this->conn->prepareWrite($select);
        if ($binds !== []) {
            $this->conn->bind($stmt, str_repeat('i', count($binds)), $binds);
        }
        $ids = array_map('intval', array_column($this->conn->fetchAll($stmt), 'delivery_id'));
        if ($ids === []) {
            return 0;
        }

        return $this->conn->transaction(function () use ($ids, $dueBy, $now): int {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $types = str_repeat('i', count($ids));
            $stmt = $this->conn->prepareWrite('SELECT ' . self::COLUMNS . " FROM 202_ltv_webhook_deliveries
                WHERE delivery_id IN ($marks) AND (status <> 'pending' OR next_attempt_at <= ?) ORDER BY delivery_id FOR UPDATE");
            $this->conn->bind($stmt, $types . 'i', [...$ids, $dueBy]);
            $rows = $this->conn->fetchAll($stmt);
            foreach ($rows as $row) {
                if ($row['status'] === 'pending' && (int) $row['created_at'] < $now - WebhookDispatcher::MAX_AGE_SECONDS) {
                    $row = ['status' => Outbox::FAILED, 'last_status_code' => null,
                        'last_response_body' => WebhookDispatcher::EXPIRED_REASON, 'updated_at' => $now] + $row;
                }
                $this->move($row);
                $stmt = $this->conn->prepareWrite(
                    'DELETE FROM 202_ltv_webhook_deliveries WHERE delivery_id = ? AND user_id = ?'
                );
                $this->conn->bind($stmt, 'ii', [(int) $row['delivery_id'], (int) $row['user_id']]);
                if ($this->conn->executeUpdate($stmt) !== 1) {
                    throw new QueryException('Webhook delivery ' . (int) $row['delivery_id'] . ' did not leave the old queue');
                }
            }

            return count($rows);
        });
    }

    /** @param array<string, mixed> $row */
    private function move(array $row): void
    {
        $id = (int) $row['delivery_id'];
        $message = MysqlWebhookRepository::messageId($row);
        // Its number, or its message id, may be another delivery's by now: a
        // row that cannot be moved would hold back every one behind it.
        foreach ([[$id, $message], [null, $message]] as [$as, $messageId]) {
            try {
                $this->conn->withSavepoint(fn () => $this->insert($row, $as, $messageId));

                return;
            } catch (\Throwable $e) {
                if (!Connection::isMysqlError($e, 1062, 'Duplicate entry')) {
                    throw $e;
                }
            }
        }
        $this->insert($row, null, 'msg_ltv_' . $id . '_' . bin2hex(random_bytes(8)));
    }

    /** @param array<string, mixed> $row */
    private function insert(array $row, ?int $id, string $messageId): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_outbox (delivery_id, channel, endpoint_id, user_id, event_name, message_id, payload, status,
                attempts, next_attempt_at, last_status_code, last_response_body, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        // A NULL id is the next number.
        $this->conn->bind($stmt, 'isiissssiiisii', [$id, Outbox::WEBHOOK, (int) $row['webhook_id'], (int) $row['user_id'],
            (string) $row['event_name'], $messageId, (string) $row['payload'], (string) $row['status'], (int) $row['attempts'],
            (int) $row['next_attempt_at'], $row['last_status_code'] === null ? null : (int) $row['last_status_code'],
            $row['last_response_body'], (int) $row['created_at'], (int) $row['updated_at']]);
        if ($this->conn->executeUpdate($stmt) !== 1) {
            throw new QueryException('Webhook delivery ' . (int) $row['delivery_id'] . ' was not taken into the new queue');
        }
    }
}
