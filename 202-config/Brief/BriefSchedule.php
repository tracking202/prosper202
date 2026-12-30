<?php

declare(strict_types=1);

namespace Prosper202\Brief;

use Prosper202\Database\Connection;
use Prosper202\Report\ReviewPlan\Cadence;

/**
 * Who gets the weekly brief and when the next one is due (202_weekly_briefs).
 * Off until turned on: no row is off. A brief is due Mondays at 06:00 in the
 * account's zone, the hour the review plans run at.
 *
 * @phpstan-type Status array{enabled: bool, next_at: ?int, sent_at: ?int, problem: ?string}
 * @phpstan-type Due array{user_id: int, next_at: int, tries: int, sent_at: int}
 */
final class BriefSchedule
{
    private const PROBLEM_CHARS = 255;

    public function __construct(private readonly Connection $conn)
    {
    }

    /** @return Status */
    public function status(int $userId): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT enabled, next_at, sent_at, problem FROM 202_weekly_briefs WHERE user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return ['enabled' => false, 'next_at' => null, 'sent_at' => null, 'problem' => null];
        }
        $enabled = (string) $row['enabled'] === '1';

        return [
            'enabled' => $enabled,
            'next_at' => $enabled ? (int) $row['next_at'] : null,
            'sent_at' => (int) $row['sent_at'] === 0 ? null : (int) $row['sent_at'],
            'problem' => $enabled && $row['problem'] !== '' ? (string) $row['problem'] : null,
        ];
    }

    /** Turning on what is on already keeps its next brief as it is. */
    public function save(int $userId, bool $enabled, \DateTimeZone $zone, int $now): void
    {
        // Assigned left to right: `enabled` still holds the old value until it is written, last.
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_weekly_briefs (user_id, enabled, next_at) VALUES (?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE next_at = IF(enabled = VALUES(enabled), next_at, VALUES(next_at)),'
            . " problem = IF(enabled = VALUES(enabled), problem, ''),"
            . ' tries = IF(enabled = VALUES(enabled), tries, 0), enabled = VALUES(enabled)'
        );
        $this->conn->bind($stmt, 'iii', [$userId, $enabled ? 1 : 0, $enabled ? self::nextAfter($now, $zone) : 0]);
        $this->conn->executeUpdate($stmt);
    }

    public static function nextAfter(int $now, \DateTimeZone $zone): int
    {
        return Cadence::nextRunAt('weekly', $now, $zone)
            ?? throw new \LogicException('A weekly cadence has a next run');
    }

    /** @return list<Due> the briefs due by $now, the longest waiting first */
    public function due(int $now, int $limit): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT b.user_id, b.next_at, b.tries, b.sent_at FROM 202_weekly_briefs AS b'
            . ' INNER JOIN 202_users AS u ON u.user_id = b.user_id AND u.user_active = 1 AND u.user_deleted = 0'
            . ' WHERE b.enabled = 1 AND b.next_at <= ? ORDER BY b.next_at, b.user_id LIMIT ?'
        );
        $this->conn->bind($stmt, 'ii', [$now, $limit]);

        return array_map(static fn (array $row): array => [
            'user_id' => (int) $row['user_id'],
            'next_at' => (int) $row['next_at'],
            'tries' => (int) $row['tries'],
            'sent_at' => (int) $row['sent_at'],
        ], $this->conn->fetchAll($stmt));
    }

    /**
     * Takes a due brief: the next is due at $nextAt. False when another run
     * has it, or it was turned off since it was read.
     *
     * @param Due $due
     * @param string $problem why nothing went out, '' when it did
     */
    public function take(array $due, int $nextAt, int $now, string $problem = ''): bool
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_weekly_briefs SET next_at = ?, tries = 0, sent_at = IF(? = 1, ?, sent_at), problem = ?'
            . ' WHERE user_id = ? AND enabled = 1 AND next_at = ? AND tries = ?'
        );
        $this->conn->bind($stmt, 'iiisiii', [
            $nextAt, $problem === '' ? 1 : 0, $now, self::cut($problem),
            $due['user_id'], $due['next_at'], $due['tries'],
        ]);

        return $this->conn->executeUpdate($stmt) === 1;
    }

    /**
     * A brief that did not go out: due again at $nextAt, after $tries tries,
     * and not counted as sent. $standsAt is where its row stands: the due
     * time as read, or the next one when it was taken before it failed.
     *
     * @param Due $due
     */
    public function putBack(array $due, int $standsAt, int $nextAt, int $tries, string $problem): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_weekly_briefs SET next_at = ?, tries = ?, sent_at = ?, problem = ?'
            . ' WHERE user_id = ? AND enabled = 1 AND next_at = ?'
        );
        $this->conn->bind($stmt, 'iiisii', [
            $nextAt, $tries, $due['sent_at'], self::cut($problem), $due['user_id'], $standsAt,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Notes the change an API key proposed for the user that expires last.
     * Like ProposalNotices::noteStaged(), it never fails the request.
     */
    public static function noteProposed(\mysqli $db, int $userId, string $changeId, int $expiresAt): void
    {
        try {
            $conn = new Connection($db);
            // Assigned left to right: proposed_until still holds the old value until it is written, last.
            $stmt = $conn->prepareWrite(
                'INSERT INTO 202_weekly_briefs (user_id, proposed_id, proposed_until) VALUES (?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE'
                . ' proposed_id = IF(VALUES(proposed_until) >= proposed_until, VALUES(proposed_id), proposed_id),'
                . ' proposed_until = GREATEST(proposed_until, VALUES(proposed_until))'
            );
            $conn->bind($stmt, 'isi', [$userId, $changeId, $expiresAt]);
            $conn->executeUpdate($stmt);
        } catch (\Throwable $e) {
            error_log('Proposed change ' . $changeId . ': the weekly brief was not told of it: ' . $e->getMessage());
        }
    }

    /** The noted change's id while it has not expired, or null: no change an API key proposed can wait. */
    public function proposed(int $userId, int $now): ?string
    {
        $stmt = $this->conn->prepareRead(
            'SELECT proposed_id FROM 202_weekly_briefs WHERE user_id = ? AND proposed_until > ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$userId, $now]);

        return $this->conn->fetchOne($stmt)['proposed_id'] ?? null;
    }

    private static function cut(string $problem): string
    {
        return mb_substr($problem, 0, self::PROBLEM_CHARS, 'UTF-8');
    }
}
