<?php

declare(strict_types=1);

namespace Prosper202\Notifications;

use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Delivery\Outbox;

/**
 * 202_slack_notices, the Slack notices' own queue in early builds of 1.9.80, emptied into the
 * delivery queue (Delivery\Outbox): the notices an upgrade found waiting, and
 * those such a build, or a page before the upgrade made the new table, still
 * writes.
 *
 * A notice is taken only once it is due. The old sender claims one by moving
 * its due time a minute or more on and gives up on Slack after ten seconds,
 * so one it is sending is left to it.
 */
final class OldSlackNotices
{
    public const ROWS = 200;

    /** The width of `notice`, in characters. */
    private const NOTICE_CHARS = 64;

    public function __construct(private readonly Connection $conn)
    {
    }

    /** Queue a notice here, for code whose upgrade has not made the new table. */
    public function add(int $accountId, string $notice, string $body, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_slack_notices (user_id, notice, body, attempts, next_attempt_at, created_at)
             VALUES (?, ?, ?, 0, ?, ?)'
        );
        $this->conn->bind($stmt, 'issii', [$accountId, mb_substr($notice, 0, self::NOTICE_CHARS, 'UTF-8'), $body, $now, $now]);
        if ($this->conn->executeUpdate($stmt) !== 1) {
            throw new QueryException('The Slack notice was not queued');
        }
    }

    /** Take up to ROWS notices that are due, oldest first. How many it took. */
    public function takeDue(int $now): int
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT notice_id FROM 202_slack_notices WHERE next_attempt_at <= ? ORDER BY next_attempt_at, notice_id LIMIT ' . self::ROWS
        );
        $this->conn->bind($stmt, 'i', [$now]);
        $ids = array_map('intval', array_column($this->conn->fetchAll($stmt), 'notice_id'));
        if ($ids === []) {
            return 0;
        }

        return $this->conn->transaction(function () use ($ids, $now): int {
            // Asked again under the lock: one not due now was claimed since.
            $stmt = $this->conn->prepareWrite(
                'SELECT notice_id, user_id, notice, body, attempts, next_attempt_at, last_error, created_at FROM 202_slack_notices
                 WHERE notice_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND next_attempt_at <= ? ORDER BY notice_id FOR UPDATE'
            );
            $this->conn->bind($stmt, str_repeat('i', count($ids)) . 'i', [...$ids, $now]);
            $rows = $this->conn->fetchAll($stmt);
            $outbox = new Outbox($this->conn);
            foreach ($rows as $row) {
                $created = (int) $row['created_at'];
                $outbox->bring(Outbox::SLACK, [
                    'endpoint_id' => (int) $row['user_id'], 'user_id' => (int) $row['user_id'],
                    'event_name' => (string) $row['notice'], 'message_id' => SlackNoticeQueue::messageId(),
                    'payload' => (string) $row['body'], 'status' => Outbox::PENDING, 'attempts' => (int) $row['attempts'],
                    'next_attempt_at' => (int) $row['next_attempt_at'],
                    // Its first try was within the minute it was queued.
                    'first_failed_at' => $row['last_error'] === null ? 0 : $created,
                    'last_status_code' => null, 'last_response_body' => $row['last_error'] === null ? null : SlackWebhook::answered((string) $row['last_error']),
                    'created_at' => $created, 'updated_at' => $now,
                ]);
                $stmt = $this->conn->prepareWrite('DELETE FROM 202_slack_notices WHERE notice_id = ? AND user_id = ?');
                $this->conn->bind($stmt, 'ii', [(int) $row['notice_id'], (int) $row['user_id']]);
                if ($this->conn->executeUpdate($stmt) !== 1) {
                    throw new QueryException('Slack notice ' . (int) $row['notice_id'] . ' did not leave the old queue');
                }
            }

            return count($rows);
        });
    }
}
