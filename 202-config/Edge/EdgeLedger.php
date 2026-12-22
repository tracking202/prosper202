<?php

declare(strict_types=1);

namespace Prosper202\Edge;

use Prosper202\Click\ClickId;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * Which edge clicks the install holds: a receipt a visit, the running totals,
 * and the clicks refused.
 *
 * A receipt (click id, first visit or re-click, fingerprint of what was sent)
 * is written in the transaction of the visit's rows, so a batch sent again is
 * known by it whatever became of the answer to the first, and what a request
 * that died left undone is done (finish()). The totals are one
 * row, counted up in the same transaction; they count every click ever
 * stored, so deleting old clicks does not lower them.
 */
final class EdgeLedger
{
    public const CLICK = 0;
    public const RECLICK = 1;

    /** The refusals kept, newest first. */
    public const REFUSALS_KEPT = 10_000;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * @param list<int> $clickIds
     * @return array<int, array{click: ?string, finished: bool, reclicks: array<string, bool>}> fingerprints by click
     *         id, a re-click's with whether it is finished
     */
    public function held(array $clickIds): array
    {
        $held = [];
        foreach (array_chunk(array_values(array_unique($clickIds)), 1000) as $ids) {
            $stmt = $this->conn->prepareWrite(
                'SELECT click_id, kind, HEX(fingerprint) AS fingerprint, finished FROM `' . TableRegistry::EDGE_CLICKS . '`'
                    . ' WHERE click_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')'
            );
            $this->conn->bind($stmt, str_repeat('i', count($ids)), $ids);
            foreach ($this->conn->fetchAll($stmt) as $row) {
                $id = (int) $row['click_id'];
                $held[$id] ??= ['click' => null, 'finished' => false, 'reclicks' => []];
                $fingerprint = strtolower((string) $row['fingerprint']);
                if ((int) $row['kind'] === self::CLICK) {
                    $held[$id]['click'] = $fingerprint;
                    $held[$id]['finished'] = (int) $row['finished'] === 1;
                } else {
                    $held[$id]['reclicks'][$fingerprint] = (int) $row['finished'] === 1;
                }
            }
        }

        return $held;
    }

    /** @param non-empty-list<EdgeClick> $clicks written in the caller's transaction */
    public function receive(array $clicks, int $now): void
    {
        $values = [];
        foreach ($clicks as $click) {
            array_push($values, $click->id, $click->reclick ? self::RECLICK : self::CLICK, $click->fingerprint(), $click->at, $now);
        }
        $this->write(
            'INSERT INTO `' . TableRegistry::EDGE_CLICKS . '` (click_id, kind, fingerprint, click_time, stored_at) VALUES '
                . implode(', ', array_fill(0, count($clicks), '(?, ?, UNHEX(?), ?, ?)')),
            str_repeat('iisii', count($clicks)),
            $values
        );
    }

    /**
     * Everything written after a visit's own transaction (report rows, the
     * visitor's link) has been: until then the visit sent again is finished again.
     *
     * @param non-empty-list<EdgeClick> $clicks
     */
    public function finish(array $clicks): void
    {
        $values = [];
        foreach ($clicks as $click) {
            array_push($values, $click->id, $click->reclick ? self::RECLICK : self::CLICK, $click->fingerprint());
        }
        $this->write(
            'UPDATE `' . TableRegistry::EDGE_CLICKS . '` SET finished = 1 WHERE (click_id, kind, fingerprint) IN ('
                . implode(', ', array_fill(0, count($clicks), '(?, ?, UNHEX(?))')) . ')',
            str_repeat('iis', count($clicks)),
            $values
        );
    }

    /** @param non-empty-list<int> $clickIds new clicks, in the caller's transaction */
    public function count(array $clickIds, int $now): void
    {
        $highest = 0;
        $highestFallback = 0;
        foreach ($clickIds as $id) {
            if ($id >= ClickId::EDGE_FALLBACK_FIRST) {
                $highestFallback = max($highestFallback, $id);
            } else {
                $highest = max($highest, $id);
            }
        }
        $this->write(
            'INSERT INTO `' . TableRegistry::EDGE_STATE . '`'
                . ' (state_id, clicks_stored, highest_click_id, highest_fallback_click_id, updated_at) VALUES (1, ?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE clicks_stored = clicks_stored + VALUES(clicks_stored),'
                . ' highest_click_id = GREATEST(highest_click_id, VALUES(highest_click_id)),'
                . ' highest_fallback_click_id = GREATEST(highest_fallback_click_id, VALUES(highest_fallback_click_id)),'
                . ' updated_at = VALUES(updated_at)',
            'iiii',
            [count($clickIds), $highest, $highestFallback, $now]
        );
    }

    /**
     * updated_at is when a click was last stored.
     *
     * @return array{clicks_stored: int, highest_click_id: ?int, highest_fallback_click_id: ?int,
     *     clicks_deleted_before: ?int, updated_at: ?int}
     */
    public function totals(): array
    {
        $row = $this->conn->fetchOne($this->conn->prepareWrite(
            'SELECT clicks_stored, highest_click_id, highest_fallback_click_id, clicks_deleted_before, updated_at FROM `'
                . TableRegistry::EDGE_STATE . '` WHERE state_id = 1'
        ));
        $id = static fn (string $column): ?int => (int) ($row[$column] ?? 0) === 0 ? null : (int) $row[$column];

        return [
            'clicks_stored' => (int) ($row['clicks_stored'] ?? 0),
            'highest_click_id' => $id('highest_click_id'),
            'highest_fallback_click_id' => $id('highest_fallback_click_id'),
            'clicks_deleted_before' => $id('clicks_deleted_before'),
            'updated_at' => $id('updated_at'),
        ];
    }

    /**
     * How many clicks and re-clicks from $from up to $to are held, by the
     * hour (UTC) they were made in; an hour with none is not in it.
     *
     * @return list<array{hour: int, clicks: int, reclicks: int}>
     */
    public function heldByHour(int $from, int $to): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT click_time DIV 3600 AS h, COUNT(*) AS n, COUNT(IF(kind = ' . self::RECLICK . ', 1, NULL)) AS again'
                . ' FROM `' . TableRegistry::EDGE_CLICKS . '` WHERE click_time >= ? AND click_time < ? GROUP BY h ORDER BY h'
        );
        $this->conn->bind($stmt, 'ii', [$from, $to]);

        return array_map(static fn (array $row): array => [
            'hour' => (int) $row['h'] * 3600,
            'clicks' => (int) $row['n'] - (int) $row['again'],
            'reclicks' => (int) $row['again'],
        ], $this->conn->fetchAll($stmt));
    }

    /**
     * The install is deleting its clicks from before $cutoff: one sent again
     * from before then is not stored a second time (EdgeIngest). Noted before
     * the first is deleted, and where no edge click was stored yet: one may
     * still be sent late, or be under way.
     */
    public function clicksDeleted(int $cutoff): void
    {
        try {
            $this->write(
                'INSERT INTO `' . TableRegistry::EDGE_STATE . '` (state_id, clicks_deleted_before) VALUES (1, ?)'
                    . ' ON DUPLICATE KEY UPDATE clicks_deleted_before = GREATEST(clicks_deleted_before, VALUES(clicks_deleted_before))',
                'i',
                [$cutoff]
            );
        } catch (\Throwable $e) {
            // A database waiting for the upgrade that makes the table holds no edge click.
            if (!Connection::isMysqlError($e, 1146, "doesn't exist")) {
                throw $e;
            }
        }
    }

    /**
     * Clicks deleted by name, in the caller's transaction: their receipts
     * stay, with nothing left to finish, so one sent again is answered as
     * held and is not stored a second time, and the edge's count of their
     * hour stays its own. dropReceipts() ends them.
     *
     * @param non-empty-list<int> $clickIds
     */
    public function keepReceipts(array $clickIds): void
    {
        $this->write(
            'UPDATE `' . TableRegistry::EDGE_CLICKS . '` SET finished = 1 WHERE click_id IN ('
                . implode(', ', array_fill(0, count($clickIds), '?')) . ')',
            str_repeat('i', count($clickIds)),
            $clickIds
        );
    }

    /**
     * Drops the receipts from before $cutoff whose click was deleted, of
     * $limit clicks at a time. The cutoff is noted first (clicksDeleted()).
     *
     * @return int how many; 0 when none is left
     */
    public function dropReceipts(int $cutoff, int $limit): int
    {
        try {
            $stmt = $this->conn->prepareWrite(
                'SELECT DISTINCT r.click_id FROM `' . TableRegistry::EDGE_CLICKS . '` AS r'
                    . ' LEFT JOIN 202_clicks AS c ON c.click_id = r.click_id'
                    . ' WHERE r.click_time < ? AND c.click_id IS NULL LIMIT ?'
            );
        } catch (\Throwable $e) {
            // A database waiting for the upgrade that makes the table.
            if (!Connection::isMysqlError($e, 1146, "doesn't exist")) {
                throw $e;
            }

            return 0;
        }
        $this->conn->bind($stmt, 'ii', [$cutoff, $limit]);
        $ids = array_map(static fn (array $row): int => (int) $row['click_id'], $this->conn->fetchAll($stmt));
        if ($ids === []) {
            return 0;
        }
        $this->clicksDeleted($cutoff);
        $delete = $this->conn->prepareWrite(
            'DELETE FROM `' . TableRegistry::EDGE_CLICKS . '` WHERE click_time < ? AND click_id IN ('
                . implode(', ', array_fill(0, count($ids), '?')) . ')'
        );
        $this->conn->bind($delete, 'i' . str_repeat('i', count($ids)), [$cutoff, ...$ids]);

        return $this->conn->executeUpdate($delete);
    }

    /** Notes a click refused; one refused again for the same reason is the same row. */
    public function refuse(int $clickId, ?int $clickTime, EdgeClickRefused $why, int $now): void
    {
        $this->write(
            'INSERT INTO `' . TableRegistry::EDGE_REFUSALS . '`'
                . ' (click_id, reason, message, click_time, first_at, last_at) VALUES (?, ?, ?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE message = VALUES(message), last_at = VALUES(last_at), times = times + 1',
            'issiii',
            [
                $clickId, $why->reason, substr($why->getMessage(), 0, 255),
                // A time the column cannot hold (milliseconds, say) is in the message.
                $clickTime === null || $clickTime > 0xFFFFFFFF ? 0 : $clickTime, $now, $now,
            ]
        );
    }

    public function pruneRefusals(): void
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT refusal_id FROM `' . TableRegistry::EDGE_REFUSALS . '` ORDER BY refusal_id DESC LIMIT 1 OFFSET '
                . self::REFUSALS_KEPT
        );
        $row = $this->conn->fetchOne($stmt);
        if ($row !== null) {
            $this->write(
                'DELETE FROM `' . TableRegistry::EDGE_REFUSALS . '` WHERE refusal_id <= ?',
                'i',
                [(int) $row['refusal_id']]
            );
        }
    }

    /** @return list<array<string, mixed>> the latest first */
    public function refusals(int $limit, int $offset): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT click_id, reason, message, click_time, first_at, last_at, times FROM `' . TableRegistry::EDGE_REFUSALS . '`'
                . ' ORDER BY last_at DESC, refusal_id DESC LIMIT ? OFFSET ?'
        );
        $this->conn->bind($stmt, 'ii', [$limit, $offset]);

        return array_map(static fn (array $row): array => [
            'click_id' => (int) $row['click_id'],
            'reason' => (string) $row['reason'],
            'message' => (string) $row['message'],
            'click_time' => (int) $row['click_time'] === 0 ? null : (int) $row['click_time'],
            'first_at' => (int) $row['first_at'],
            'last_at' => (int) $row['last_at'],
            'times' => (int) $row['times'],
        ], $this->conn->fetchAll($stmt));
    }

    public function refusalCount(): int
    {
        $row = $this->conn->fetchOne($this->conn->prepareRead(
            'SELECT COUNT(*) AS n FROM `' . TableRegistry::EDGE_REFUSALS . '`'
        ));

        return (int) ($row['n'] ?? 0);
    }

    /** @param list<int|string> $values */
    private function write(string $sql, string $types, array $values): void
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, $types, $values);
        $this->conn->executeUpdate($stmt);
    }
}
