<?php

declare(strict_types=1);

namespace Prosper202\Identity;

use Prosper202\Database\Connection;

/**
 * A visitor who refuses consent, or withdraws it, for one account. When
 * their browser sent its own p202vid cookie, that id is marked withdrawn, so
 * a copy that comes back links nothing; every click of the account it was
 * seen on counts as refused (ConsentRefusal), so no ad platform is told of
 * its sales; and those clicks' rows in the identity graph are deleted.
 *
 * A refusal that brings no cookie reaches the click it names and no other:
 * a click id can be guessed, and a landing page's p202lpid travels in any
 * link copied from it, so neither shows whose earlier visits they are.
 *
 * Another account of the install keeps what it holds: it is another
 * business, which the visitor did not answer.
 *
 * The mark comes first and on its own. What a failure or a long history
 * leaves is finished by the hourly cron (run()), which also takes the
 * refusals a conversion's own request made, click by click.
 *
 * A signed customer id is the account's own record of its customer and
 * stays; the clicks' link to it goes.
 */
final class VisitorWithdrawal
{
    private const BROWSER_SIGNALS = "('vid', 'lpid')";
    /** Clicks of one visitor erased in one transaction. */
    private const BATCH = 200;
    /** Batches a request does itself; the cron does the rest. */
    private const REQUEST_BATCHES = 2;
    private const ATTEMPTS = 3;
    /** How far back the cron looks for refusals: far longer than it can be down unnoticed. */
    public const LOOKBACK = 7 * 86400;
    /** A mark outlives every cookie it could refuse (VisitorCookieLifetime::MAX_DAYS, and 400 days before 1.9.83). */
    public const KEPT = 410 * 86400;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * Click $clickId's visitor refused. $visitorId is the p202vid cookie the
     * request itself carried, if any. Returns false when some is left for the cron.
     */
    public function ofClick(int $userId, int $clickId, #[\SensitiveParameter] ?string $visitorId, int $now): bool
    {
        $this->again(fn () => $this->conn->transaction(fn (): array => (new IdentityGraph($this->conn))->forgetClicks($userId, [$clickId])));

        return $visitorId === null || $this->ofBrowser($userId, $visitorId, $now);
    }

    /** The browser holding this p202vid refused, or opted out. */
    public function ofBrowser(int $userId, #[\SensitiveParameter] string $visitorId, int $now): bool
    {
        $hashes = $this->again(fn () => $this->conn->transaction(function () use ($userId, $visitorId, $now): array {
            $hashes = $this->hashes($userId, $visitorId);
            sort($hashes);
            $this->mark($userId, $hashes, $now);

            return $hashes;
        }));
        foreach ($hashes as $hash) {
            if (!$this->erase($userId, $hash, $now, self::REQUEST_BATCHES)) {
                return false;
            }
        }

        return true;
    }

    /** Whether the visitor behind this p202vid withdrew from the account. */
    public function isWithdrawn(int $userId, #[\SensitiveParameter] string $visitorId): bool
    {
        foreach ($this->hashes($userId, $visitorId) as $hash) {
            // Every column, so one is answered before the 1.9.83 upgrade has added withdrawn_at: nobody has withdrawn.
            $stmt = $this->conn->prepareWrite(
                "SELECT * FROM 202_identity_signals WHERE user_id = ? AND signal_type = 'vid' AND signal_hash = ?"
            );
            $this->conn->bind($stmt, 'is', [$userId, $hash]);
            if (($this->conn->fetchOne($stmt)['withdrawn_at'] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /** @return non-empty-list<string> */
    private function hashes(int $userId, #[\SensitiveParameter] string $visitorId): array
    {
        return (new IdentityKeys($this->conn))->hashes($userId, new IdentitySignal(SignalType::VISITOR_COOKIE, $visitorId));
    }

    /**
     * The hourly pass: recent refusals whose click still carries a browser
     * signal, then marks whose rows are still there, then marks old enough
     * to go. Stops at $deadline; what is left is still selected next time.
     *
     * @return array{refusals: int, erased: int, pruned: int, failed: int}
     */
    public function run(int $now, float $deadline): array
    {
        $report = ['refusals' => 0, 'erased' => 0, 'pruned' => 0, 'failed' => 0];
        $after = 0;
        while (microtime(true) < $deadline) {
            $stmt = $this->conn->prepareWrite(
                'SELECT r.click_id, cv.user_id FROM 202_click_consent_refusals AS r'
                . ' JOIN 202_clicks_visitor AS cv ON cv.click_id = r.click_id'
                . ' WHERE r.refused_at >= ? AND r.click_id > ? AND EXISTS (SELECT 1 FROM 202_identity_observations AS o'
                . ' WHERE o.click_id = r.click_id AND o.signal_type IN ' . self::BROWSER_SIGNALS . ')'
                . ' ORDER BY r.click_id LIMIT ' . self::BATCH
            );
            $this->conn->bind($stmt, 'ii', [$now - self::LOOKBACK, $after]);
            $rows = $this->conn->fetchAll($stmt);
            foreach ($rows as $row) {
                if (microtime(true) >= $deadline) {
                    break 2;
                }
                $after = (int) $row['click_id'];
                $this->counted($report, 'refusals', fn () => $this->ofClick((int) $row['user_id'], $after, null, $now), "click $after");
            }
            if (count($rows) < self::BATCH) {
                break;
            }
        }
        $stmt = $this->conn->prepareWrite(
            "SELECT user_id, signal_hash, withdrawn_at FROM 202_identity_signals WHERE signal_type = 'vid'"
            . ' AND withdrawn_at IS NOT NULL AND visitor_key <> 0 ORDER BY withdrawn_at LIMIT 5000'
        );
        foreach ($this->conn->fetchAll($stmt) as $row) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $this->counted($report, 'erased', fn () => $this->erase(
                (int) $row['user_id'],
                (string) $row['signal_hash'],
                (int) $row['withdrawn_at'],
                PHP_INT_MAX,
                $deadline
            ), 'a mark of account ' . $row['user_id']);
        }
        $stmt = $this->conn->prepareWrite(
            'DELETE FROM 202_identity_signals WHERE withdrawn_at < ? AND visitor_key = 0 LIMIT 10000'
        );
        $this->conn->bind($stmt, 'i', [$now - self::KEPT]);
        $report['pruned'] = $this->conn->executeUpdate($stmt);

        return $report;
    }

    /** @param array<string, int> $report */
    private function counted(array &$report, string $as, \Closure $work, string $what): void
    {
        try {
            $work();
            $report[$as]++;
        } catch (\Throwable $e) {
            $report['failed']++;
            error_log('p202 consent: ' . $what . ' could not be withdrawn from the identity graph; the next hour tries again: '
                . $e->getMessage());
        }
    }

    /** @param list<string> $hashes sorted: the graph's lock order */
    private function mark(int $userId, array $hashes, int $now): void
    {
        // The current key's number, so a mark outlives the key it was hashed with.
        $keyNo = (new IdentityKeys($this->conn))->forUser($userId)['no'];
        foreach ($hashes as $hash) {
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_identity_signals (user_id, signal_type, signal_hash, visitor_key, merges, created_at, withdrawn_at, key_no)'
                . " VALUES (?, 'vid', ?, 0, 0, ?, ?, ?) ON DUPLICATE KEY UPDATE withdrawn_at = COALESCE(withdrawn_at, VALUES(withdrawn_at))"
            );
            $this->conn->bind($stmt, 'isiii', [$userId, $hash, $now, $now, $keyNo]);
            $this->conn->executeUpdate($stmt);
        }
    }

    /** Erase what one marked cookie named, a batch of clicks at a time. False when some is left. */
    private function erase(int $userId, string $hash, int $refusedAt, int $batches, float $deadline = INF): bool
    {
        for ($batch = 0; $batch < $batches && microtime(true) < $deadline; $batch++) {
            $more = $this->again(fn () => $this->conn->transaction(
                fn (): bool => $this->eraseBatch($userId, $hash, $refusedAt)
            ));
            if (!$more) {
                return true;
            }
        }

        return false;
    }

    /** One batch; whether clicks are left. The signal's row is locked first, as attachClick() locks it. */
    private function eraseBatch(int $userId, string $hash, int $refusedAt): bool
    {
        $stmt = $this->conn->prepareWrite(
            "SELECT visitor_key FROM 202_identity_signals WHERE user_id = ? AND signal_type = 'vid' AND signal_hash = ? FOR UPDATE"
        );
        $this->conn->bind($stmt, 'is', [$userId, $hash]);
        $signal = $this->conn->fetchOne($stmt);
        if ($signal === null) {
            return false;
        }
        // The hash is keyed by the account, so its clicks are the account's.
        $stmt = $this->conn->prepareWrite(
            "SELECT click_id FROM 202_identity_observations WHERE signal_type = 'vid' AND signal_hash = ? ORDER BY click_id LIMIT "
            . self::BATCH
        );
        $this->conn->bind($stmt, 's', [$hash]);
        $clicks = array_map(static fn (array $row): int => (int) $row['click_id'], $this->conn->fetchAll($stmt));
        foreach ($clicks as $clickId) {
            ConsentRefusal::record($this->conn, $clickId, $refusedAt);
        }
        $keys = [(int) $signal['visitor_key'], ...(new IdentityGraph($this->conn))->forgetClicks($userId, $clicks)];
        $more = count($clicks) === self::BATCH;
        if (!$more) {
            $stmt = $this->conn->prepareWrite(
                "UPDATE 202_identity_signals SET visitor_key = 0 WHERE user_id = ? AND signal_type = 'vid' AND signal_hash = ?"
            );
            $this->conn->bind($stmt, 'is', [$userId, $hash]);
            $this->conn->executeUpdate($stmt);
        }
        (new IdentityGraph($this->conn))->deleteUnusedVisitors($userId, $keys);

        return $more;
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function again(\Closure $work): mixed
    {
        for ($attempt = 1; true; $attempt++) {
            try {
                return $work();
            } catch (\Throwable $e) {
                if ($attempt >= self::ATTEMPTS || !Connection::isRetryableLockError($e)) {
                    throw $e;
                }
            }
        }
    }
}
