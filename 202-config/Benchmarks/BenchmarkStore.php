<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

use Prosper202\Database\Connection;

/**
 * The shared benchmarks' rows: each account's group, contributor id and
 * per-tool switches, and the sent log. Every read and write names the
 * account in its own WHERE (CLAUDE.md #27); sends() with no account is the
 * admin's view of every account's log.
 */
final class BenchmarkStore
{
    public const QUEUED = 'queued';
    public const REFUSED = 'refused';
    public const DELETED = 'deleted';
    /** The service's answers that mean it has the month. */
    public const ACKNOWLEDGED = ['stored', 'already_stored', 'replaced'];

    public const KIND_CONTRIBUTE = 'contribute';
    public const KIND_DELETE = 'delete';
    /** A delete's tool when it is every tool. */
    public const EVERY_TOOL = '*';

    public function __construct(private readonly Connection $conn, private readonly Registry $registry)
    {
    }

    /** @return array{contributor_id: ?string, business_type: ?string, region: ?string} */
    public function settings(int $userId): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT contributor_id, business_type, region FROM 202_benchmark_settings WHERE user_id = ?'
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $row = $this->conn->fetchOne($stmt);

        return [
            'contributor_id' => $row !== null && $row['contributor_id'] !== null ? (string) $row['contributor_id'] : null,
            'business_type' => $row !== null && $row['business_type'] !== null ? (string) $row['business_type'] : null,
            'region' => $row !== null && $row['region'] !== null ? (string) $row['region'] : null,
        ];
    }

    /** The account's group, or null until both parts are picked. */
    public function group(int $userId): ?Group
    {
        $settings = $this->settings($userId);
        if ($settings['business_type'] === null || $settings['region'] === null) {
            return null;
        }

        return Group::of($settings['business_type'], $settings['region']);
    }

    /**
     * Every registered tool's switch; a tool with no row is off, which is
     * every tool of a new account and of one just upgraded.
     *
     * @return array<string, bool>
     */
    public function switches(int $userId): array
    {
        $switches = array_fill_keys($this->registry->tools(), false);
        $stmt = $this->conn->prepareRead('SELECT tool, enabled FROM 202_benchmark_tools WHERE user_id = ?');
        $this->conn->bind($stmt, 'i', [$userId]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            if (array_key_exists((string) $row['tool'], $switches)) {
                $switches[(string) $row['tool']] = (int) $row['enabled'] === 1;
            }
        }

        return $switches;
    }

    /**
     * What the settings form shows, for its version (ShownSettings).
     *
     * @return array<string, mixed>
     */
    public function shown(int $userId): array
    {
        $settings = $this->settings($userId);

        return [
            'business_type' => $settings['business_type'],
            'region' => $settings['region'],
            'switches' => $this->switches($userId),
        ];
    }

    /**
     * Save the account's group and switches. A switch on needs both parts of
     * the group; the first switch on makes the account's contributor id.
     * $switches names registered tools only, each true or false; a tool not
     * named keeps its switch.
     *
     * @param array<string, bool> $switches
     * @throws ValueRefused naming the field
     */
    public function save(int $userId, ?string $businessType, ?string $region, array $switches, int $now): void
    {
        if ($businessType !== null && !array_key_exists($businessType, Group::BUSINESS_TYPES)) {
            throw new ValueRefused('business_type', 'must be one of ' . implode(', ', array_keys(Group::BUSINESS_TYPES)));
        }
        if ($region !== null && !array_key_exists($region, Group::REGIONS)) {
            throw new ValueRefused('region', 'must be one of ' . implode(', ', array_keys(Group::REGIONS)));
        }
        $anyOn = false;
        foreach ($switches as $tool => $on) {
            if (!$this->registry->has((string) $tool)) {
                throw new ValueRefused('tools.' . $tool, 'is not a shared benchmark tool; the tools are ' . implode(', ', $this->registry->tools()));
            }
            if (!is_bool($on)) {
                throw new ValueRefused('tools.' . $tool, 'must be on or off');
            }
            $anyOn = $anyOn || $on;
        }
        $this->conn->transaction(function () use ($userId, $businessType, $region, $switches, $now, $anyOn): void {
            $current = $this->settingsForUpdate($userId);
            $stillOn = false;
            foreach ($this->switches($userId) as $tool => $on) {
                $stillOn = $stillOn || ($switches[$tool] ?? $on);
            }
            if ($stillOn && ($businessType === null || $region === null)) {
                throw new ValueRefused(
                    $businessType === null ? 'business_type' : 'region',
                    'pick your business type and region before switching a tool on'
                );
            }
            $contributorId = $current['contributor_id'] ?? null;
            if ($contributorId === null && $anyOn) {
                $contributorId = ContributorId::make();
            }
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_benchmark_settings (user_id, contributor_id, business_type, region, updated_at)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE contributor_id = VALUES(contributor_id), business_type = VALUES(business_type),
                     region = VALUES(region), updated_at = VALUES(updated_at)'
            );
            $this->conn->bind($stmt, 'isssi', [$userId, $contributorId, $businessType, $region, $now]);
            $this->conn->execute($stmt);
            $stmt->close();
            foreach ($switches as $tool => $on) {
                $this->setSwitch($userId, (string) $tool, $on, $now);
            }
        });
    }

    /** Switch one tool, or every tool ('*'), off for the account. */
    public function switchOff(int $userId, string $tool, int $now): void
    {
        $tools = $tool === self::EVERY_TOOL ? $this->registry->tools() : [$tool];
        foreach ($tools as $each) {
            $this->setSwitch($userId, $each, false, $now);
        }
    }

    private function setSwitch(int $userId, string $tool, bool $on, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_benchmark_tools (user_id, tool, enabled, changed_at) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE changed_at = IF(enabled = VALUES(enabled), changed_at, VALUES(changed_at)),
                 enabled = VALUES(enabled)'
        );
        $this->conn->bind($stmt, 'isii', [$userId, $tool, $on ? 1 : 0, $now]);
        $this->conn->execute($stmt);
        $stmt->close();
    }

    /** @return array{contributor_id: ?string} */
    private function settingsForUpdate(int $userId): array
    {
        $stmt = $this->conn->prepareWrite('SELECT contributor_id FROM 202_benchmark_settings WHERE user_id = ? FOR UPDATE');
        $this->conn->bind($stmt, 'i', [$userId]);
        $row = $this->conn->fetchOne($stmt);

        return ['contributor_id' => $row !== null && $row['contributor_id'] !== null ? (string) $row['contributor_id'] : null];
    }

    /**
     * Every active account with a tool switched on, its group picked and a
     * contributor id: who the sender sends for.
     *
     * @return list<array{user_id: int, tool: string}>
     */
    public function switchedOn(): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT t.user_id, t.tool
               FROM 202_benchmark_tools t
               JOIN 202_benchmark_settings s ON s.user_id = t.user_id
               JOIN 202_users u ON u.user_id = t.user_id
              WHERE t.enabled = 1 AND s.contributor_id IS NOT NULL
                AND s.business_type IS NOT NULL AND s.region IS NOT NULL
                AND u.user_deleted = 0 AND u.user_active = 1
              ORDER BY t.user_id, t.tool'
        );
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            if ($this->registry->has((string) $row['tool'])) {
                $out[] = ['user_id' => (int) $row['user_id'], 'tool' => (string) $row['tool']];
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null the account's row for that month's contribution */
    public function contribution(int $userId, string $tool, int $version, string $month): ?array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT * FROM 202_benchmark_sends
              WHERE user_id = ? AND kind = ? AND tool = ? AND tool_version = ? AND month = ?'
        );
        $this->conn->bind($stmt, 'issis', [$userId, self::KIND_CONTRIBUTE, $tool, $version, $month]);

        return $this->conn->fetchOne($stmt);
    }

    /** The account's newest contribution row for a tool, any month. */
    public function latestContribution(int $userId, string $tool): ?array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT * FROM 202_benchmark_sends WHERE user_id = ? AND kind = ? AND tool = ?
              ORDER BY month DESC, send_id DESC LIMIT 1'
        );
        $this->conn->bind($stmt, 'iss', [$userId, self::KIND_CONTRIBUTE, $tool]);

        return $this->conn->fetchOne($stmt);
    }

    /** Record a contribution as queued, before it is posted: the log shows it whatever happens next. */
    public function queueContribution(int $userId, ContributionPayload $payload, int $now): int
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_benchmark_sends (user_id, kind, tool, tool_version, month, payload, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $this->conn->bind($stmt, 'ississsi', [
            $userId, self::KIND_CONTRIBUTE, $payload->tool, $payload->version, $payload->month, $payload->json, self::QUEUED, $now,
        ]);

        return $this->conn->executeInsert($stmt);
    }

    /** Record a request to delete, queued until the service confirms it. */
    public function queueDelete(int $userId, string $tool, string $payloadJson, int $now): int
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_benchmark_sends (user_id, kind, tool, payload, status, created_at) VALUES (?, ?, ?, ?, ?, ?)'
        );
        $this->conn->bind($stmt, 'issssi', [$userId, self::KIND_DELETE, $tool, $payloadJson, self::QUEUED, $now]);

        return $this->conn->executeInsert($stmt);
    }

    /**
     * Record what happened to one attempt at a row of the account's.
     * $status stays queued when the service could not be reached.
     */
    public function recordAttempt(
        int $userId,
        int $sendId,
        string $status,
        ?string $receiptId,
        ?string $answer,
        ?string $error,
        int $now
    ): void {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_benchmark_sends
                SET status = ?, receipt_id = ?, answer = ?, error = ?, attempts = attempts + 1,
                    sent_at = ?, answered_at = IF(? = 1, ?, answered_at)
              WHERE send_id = ? AND user_id = ?'
        );
        $answered = $status === self::QUEUED ? 0 : 1;
        $this->conn->bind($stmt, 'ssssiiiii', [
            $status, $receiptId === null ? null : mb_substr($receiptId, 0, 64), $answer,
            $error === null ? null : mb_substr($error, 0, 255), $now, $answered, $now, $sendId, $userId,
        ]);
        if ($this->conn->executeUpdate($stmt) !== 1) {
            throw new \RuntimeException('The sent log row ' . $sendId . ' of account ' . $userId . ' was not updated.');
        }
    }

    /**
     * Rows still waiting for the service: every account's queued deletes,
     * or queued contributions.
     *
     * @return list<array<string, mixed>>
     */
    public function queued(string $kind): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT * FROM 202_benchmark_sends WHERE status = ? AND kind = ? ORDER BY send_id'
        );
        $this->conn->bind($stmt, 'ss', [self::QUEUED, $kind]);

        return $this->conn->fetchAll($stmt);
    }

    /** @return list<array<string, mixed>> the account's queued deletes */
    public function queuedDeletes(int $userId): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT * FROM 202_benchmark_sends WHERE user_id = ? AND status = ? AND kind = ? ORDER BY send_id'
        );
        $this->conn->bind($stmt, 'iss', [$userId, self::QUEUED, self::KIND_DELETE]);

        return $this->conn->fetchAll($stmt);
    }

    /**
     * The sent log, newest first: one account's, or every account's for an
     * admin ($userId null).
     *
     * @return list<array<string, mixed>>
     */
    public function sends(?int $userId, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        if ($userId === null) {
            $stmt = $this->conn->prepareRead(
                'SELECT * FROM 202_benchmark_sends ORDER BY created_at DESC, send_id DESC LIMIT ' . $limit
            );
        } else {
            $stmt = $this->conn->prepareRead(
                'SELECT * FROM 202_benchmark_sends WHERE user_id = ? ORDER BY created_at DESC, send_id DESC LIMIT ' . $limit
            );
            $this->conn->bind($stmt, 'i', [$userId]);
        }

        return $this->conn->fetchAll($stmt);
    }

    /**
     * After the service confirmed a delete: the account's contributions of
     * that tool (or every tool) leave the log, and so do the reads kept for
     * it. Delete receipts stay.
     */
    public function clearAfterDelete(int $userId, string $tool): void
    {
        if ($tool === self::EVERY_TOOL) {
            $stmt = $this->conn->prepareWrite('DELETE FROM 202_benchmark_sends WHERE user_id = ? AND kind = ?');
            $this->conn->bind($stmt, 'is', [$userId, self::KIND_CONTRIBUTE]);
            $this->conn->executeUpdate($stmt);
            $stmt = $this->conn->prepareWrite('DELETE FROM 202_benchmark_reads WHERE user_id = ?');
            $this->conn->bind($stmt, 'i', [$userId]);
            $this->conn->executeUpdate($stmt);

            return;
        }
        $stmt = $this->conn->prepareWrite('DELETE FROM 202_benchmark_sends WHERE user_id = ? AND kind = ? AND tool = ?');
        $this->conn->bind($stmt, 'iss', [$userId, self::KIND_CONTRIBUTE, $tool]);
        $this->conn->executeUpdate($stmt);
        $this->clearReads($userId, $tool);
    }

    public function clearReads(int $userId, string $tool): void
    {
        $stmt = $this->conn->prepareWrite('DELETE FROM 202_benchmark_reads WHERE user_id = ? AND tool = ?');
        $this->conn->bind($stmt, 'is', [$userId, $tool]);
        $this->conn->executeUpdate($stmt);
    }

    /** @return array{answer: string, fetched_at: int}|null */
    public function keptRead(int $userId, string $tool, int $version, Group $group): ?array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT answer, fetched_at FROM 202_benchmark_reads
              WHERE user_id = ? AND tool = ? AND tool_version = ? AND business_type = ? AND region = ?'
        );
        $this->conn->bind($stmt, 'isiss', [$userId, $tool, $version, $group->businessType, $group->region]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : ['answer' => (string) $row['answer'], 'fetched_at' => (int) $row['fetched_at']];
    }

    public function keepRead(int $userId, string $tool, int $version, Group $group, string $answer, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_benchmark_reads (user_id, tool, tool_version, business_type, region, answer, fetched_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE answer = VALUES(answer), fetched_at = VALUES(fetched_at)'
        );
        $this->conn->bind($stmt, 'isisssi', [$userId, $tool, $version, $group->businessType, $group->region, $answer, $now]);
        $this->conn->execute($stmt);
        $stmt->close();
    }
}
