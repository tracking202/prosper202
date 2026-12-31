<?php

declare(strict_types=1);

namespace Prosper202\AgentGuard;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * An account's spend guard (202_agent_guard) and its decisions
 * (202_agent_guard_log). A stored policy that does not read as one throws:
 * a guard that cannot read its policy refuses, never lets a write through
 * (CLAUDE.md #11).
 */
final class GuardStore
{
    public const APPLIES_TO = ['ai_connections', 'api_keys'];
    /** The kinds whose executed writes count as changes to what spends. */
    public const COUNTED_KINDS = ['budget', 'bid', 'pause', 'enable', 'create'];
    public const KEEP_DAYS = 90;
    /** The width of the log's campaign column, in characters. */
    public const CAMPAIGN_WIDTH = 128;
    private const PRUNE_BATCH = 200;
    /**
     * The note of a write that made an ad group: its id and the one it copies, or, until OpenAI's answer names it, the
     * one it copies alone. The limits count and look up new ad groups by it, so no other note starts with `made `.
     */
    private const MADE = 'made ad group ';
    private const MADE_NO_ID = 'made an ad group, id not known, like ';
    /** The version whose upgrade makes the guard's tables. */
    public const FIRST_VERSION = '1.9.81';

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * @return array{enabled: bool, applies_to: string, policy: array<string, mixed>, killed: bool, killed_at: ?int, killed_by: ?string, updated_at: int, updated_by: string}|null
     */
    public function load(int $userId): ?array
    {
        try {
            $stmt = $this->conn->prepareWrite('SELECT enabled, applies_to, policy, killed, killed_at, killed_by, updated_at, updated_by FROM '
                . TableRegistry::AGENT_GUARD . ' WHERE user_id = ? LIMIT 1');
            $this->conn->bind($stmt, 'i', [$userId]);
            $row = $this->conn->fetchOne($stmt);
        } catch (\Throwable $e) {
            // Before 1.9.81's upgrade the table is not there, and no guard can
            // have been set. After it, a missing table is not "no limits".
            if (self::tableMissing($e) && $this->storedVersionBefore(self::FIRST_VERSION)) {
                return null;
            }
            throw $e;
        }
        if ($row === null) {
            return null;
        }
        $policy = json_decode((string) $row['policy'], true);
        if (!is_array($policy) || Policy::errors($policy) !== []) {
            throw new UnreadableGuardException('The spend guard\'s stored policy for account ' . $userId . ' does not read as a policy; start over from the starting limits on Account › AI agent limits, signed in.');
        }
        $appliesTo = (string) $row['applies_to'];
        if (!in_array($appliesTo, self::APPLIES_TO, true)) {
            throw new UnreadableGuardException('The spend guard for account ' . $userId . ' holds an unknown set of keys (' . $appliesTo . '); start over from the starting limits on Account › AI agent limits, signed in.');
        }

        return [
            'enabled' => (int) $row['enabled'] === 1,
            'applies_to' => $appliesTo,
            'policy' => $policy,
            'killed' => (int) $row['killed'] === 1,
            'killed_at' => $row['killed_at'] === null ? null : (int) $row['killed_at'],
            'killed_by' => $row['killed_by'] === null ? null : (string) $row['killed_by'],
            'updated_at' => (int) $row['updated_at'],
            'updated_by' => (string) $row['updated_by'],
        ];
    }

    /** @param array<string, mixed> $policy a normalized policy */
    public function save(int $userId, bool $enabled, string $appliesTo, array $policy, string $by, int $now): void
    {
        if (!in_array($appliesTo, self::APPLIES_TO, true)) {
            throw new \InvalidArgumentException('applies_to must be one of ' . implode(', ', self::APPLIES_TO));
        }
        $json = json_encode($policy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if (!is_string($json)) {
            throw new \RuntimeException('The spend guard\'s policy could not be written as JSON: ' . json_last_error_msg());
        }
        $stmt = $this->conn->prepareWrite('INSERT INTO ' . TableRegistry::AGENT_GUARD
            . ' (user_id, enabled, applies_to, policy, killed, updated_at, updated_by) VALUES (?, ?, ?, ?, 0, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), applies_to = VALUES(applies_to), policy = VALUES(policy),'
            . ' updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)');
        $this->conn->bind($stmt, 'iissis', [$userId, $enabled ? 1 : 0, $appliesTo, $json, $now, mb_substr($by, 0, 64)]);
        $this->conn->executeUpdate($stmt);
    }

    /** Turns the kill switch on or off; false when the account has no guard to switch. */
    public function setKilled(int $userId, bool $killed, string $by, int $now, bool $automatic = false): bool
    {
        // The saved policy can change between evaluation and the write.
        $stmt = $this->conn->prepareWrite('UPDATE ' . TableRegistry::AGENT_GUARD
            . ' SET killed = ?, killed_at = ?, killed_by = ?, updated_at = ?, updated_by = ?'
            . ' WHERE user_id = ? AND CASE'
            . ' WHEN ? = 0 THEN 1'
            . ' WHEN enabled = 1 AND killed = 0 AND JSON_VALID(policy)'
            . " THEN JSON_UNQUOTE(JSON_EXTRACT(policy, ?)) = 'enforce'"
            . ' ELSE 0 END');
        $by = mb_substr($by, 0, 64);
        $this->conn->bind($stmt, 'iisisiis', [
            $killed ? 1 : 0, $killed ? $now : null, $killed ? $by : null, $now, $by, $userId, $automatic ? 1 : 0, '$' . '.mode',
        ]);
        $this->conn->executeUpdate($stmt);

        // Whether the row is there, not whether its policy reads: the switch
        // is written either way, and is what holds while the policy does not.
        $stmt = $this->conn->prepareWrite('SELECT 1 AS present FROM ' . TableRegistry::AGENT_GUARD . ' WHERE user_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'i', [$userId]);

        return $this->conn->fetchOne($stmt) !== null;
    }

    /**
     * Records one decision and answers its id. Older entries than KEEP_DAYS
     * are removed a batch at a time as new ones are written.
     *
     * A field the policy's audit list leaves out is not stored, except the
     * ones the limits count changes by (time, tool, kind, campaign, the
     * amounts from and to, decision, whether it ran, mode, policy version);
     * entries() leaves those out of what it answers.
     *
     * @param array<string, mixed> $res GuardEngine::evaluate()'s answer
     * @param array<string, mixed> $args the arguments the tool was checked with, secrets already left out
     * @param array<string, mixed> $policy the normalized policy the decision was made under
     */
    public function recordDecision(int $userId, int $nowMs, string $agent, string $source, string $method, string $path, array $res, array $args, bool $executed, array $policy, ?string $note = null): int
    {
        $keep = GuardEngine::auditKept($policy);
        $kept = static fn (string $field): bool => in_array($field, $keep, true);
        $reasonList = $kept('reasons') ? array_map(static fn (array $r): array => ['code' => $r['code'], 'text' => $r['text']], $res['reasons']) : [];
        $reasons = json_encode($reasonList, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $argsJson = json_encode($args === [] || !$kept('args') ? new \stdClass() : $args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if (!is_string($reasons) || !is_string($argsJson)) {
            throw new \RuntimeException('A spend guard decision could not be written as JSON: ' . json_last_error_msg());
        }
        if (strlen($argsJson) > 60000) {
            $argsJson = '{"_left_out":"the arguments were over 60 KB"}';
        }
        $campaign = $res['campaign'] ?? null;
        $stmt = $this->conn->prepareWrite('INSERT INTO ' . TableRegistry::AGENT_GUARD_LOG
            . ' (user_id, created_ms, agent, source, method, path, tool, kind, campaign, from_value, to_value, change_pct, decision, executed, mode, reasons, args, policy_version, note)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $this->conn->bind($stmt, 'iisssssssdddsisssis', [
            $userId,
            $nowMs,
            $kept('agent') ? mb_substr($agent, 0, 64) : '',
            $source,
            $method,
            mb_substr($path, 0, 255),
            mb_substr((string) $res['tool'], 0, 64),
            (string) $res['kind'],
            $campaign === null ? null : mb_substr((string) $campaign, 0, self::CAMPAIGN_WIDTH),
            self::finiteOrNull($res['from'] ?? null),
            self::finiteOrNull($res['to'] ?? null),
            $kept('change_pct') ? self::finiteOrNull($res['change_pct'] ?? null) : null,
            (string) $res['decision'],
            $executed ? 1 : 0,
            (string) $res['mode'],
            $reasons,
            $argsJson,
            (int) $policy['version'],
            $note === null ? null : mb_substr($note, 0, 255),
        ]);
        $id = $this->conn->executeInsert($stmt);
        $this->prune($userId, $nowMs);

        return $id;
    }

    /** A write the guard let through did not run: it no longer counts as a change. */
    public function markNotRun(int $userId, int $logId, string $note): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE ' . TableRegistry::AGENT_GUARD_LOG . ' SET executed = 0, note = ? WHERE log_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'sii', [mb_substr($note, 0, 255), $logId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    /** The note of a write that makes an ad group like $like, before its id is known. */
    public static function madeNote(string $like): string
    {
        return self::MADE_NO_ID . $like;
    }

    /** Names the ad group a logged write made, which counts as changed when it was made. */
    public function nameMadeAdGroup(int $userId, int $logId, string $adGroupId, string $like): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE ' . TableRegistry::AGENT_GUARD_LOG . ' SET note = ? WHERE log_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'sii', [self::MADE . $adGroupId . ' like ' . $like, $logId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    /** The ad group that $adGroupId was copied from when a guarded key made it; null when the log has no such write. */
    public function adGroupMadeFrom(int $userId, string $adGroupId): ?string
    {
        $made = self::MADE . $adGroupId . ' like ';
        $stmt = $this->conn->prepareWrite('SELECT note FROM ' . TableRegistry::AGENT_GUARD_LOG
            . ' WHERE user_id = ? AND executed = 1 AND LEFT(note, CHAR_LENGTH(?)) = ? ORDER BY log_id DESC LIMIT 1');
        $this->conn->bind($stmt, 'iss', [$userId, $made, $made]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : substr((string) $row['note'], strlen($made));
    }

    /** Whether a guarded key made an ad group since $sinceMs that may be $adGroupId: its id was never answered, and it is not a copy of $adGroupId. */
    public function madeUnnamedSince(int $userId, int $sinceMs, string $adGroupId): bool
    {
        $stmt = $this->conn->prepareWrite('SELECT 1 AS present FROM ' . TableRegistry::AGENT_GUARD_LOG
            . ' WHERE user_id = ? AND executed = 1 AND created_ms > ? AND LEFT(note, CHAR_LENGTH(?)) = ? AND note <> ? LIMIT 1');
        $this->conn->bind($stmt, 'iisss', [$userId, $sinceMs, self::MADE_NO_ID, self::MADE_NO_ID, self::madeNote($adGroupId)]);

        return $this->conn->fetchOne($stmt) !== null;
    }

    /**
     * The changes to what spends that guarded keys made, as the engine reads
     * them: the newest of the last 24 hours, one more than any policy may
     * allow so the count still trips, and each campaign's latest change in
     * $windowMs for its cooldown, however many changes came after it. An ad
     * group a guarded key made is one change, and for a call about that ad
     * group ($about) it is that ad group's.
     *
     * @return list<array{ts: int, campaign?: string, tool: string}>
     */
    public function changesSince(int $userId, int $nowMs, int $windowMs, ?string $about = null): array
    {
        $kinds = implode(',', array_fill(0, count(self::COUNTED_KINDS), '?'));
        $types = 'ii' . str_repeat('s', count(self::COUNTED_KINDS));
        $madeAbout = self::MADE . $about . ' like ';
        $stmt = $this->conn->prepareWrite('SELECT created_ms, campaign, tool, LEFT(note, CHAR_LENGTH(?)) = ? AS made_about FROM ' . TableRegistry::AGENT_GUARD_LOG
            . ' WHERE user_id = ? AND executed = 1 AND created_ms >= ? AND (kind IN (' . $kinds . ") OR LEFT(note, 5) = 'made ') ORDER BY created_ms DESC, log_id DESC LIMIT ?");
        $this->conn->bind($stmt, 'ss' . $types . 'i', [$madeAbout, $madeAbout, $userId, $nowMs - 86400000, ...self::COUNTED_KINDS, Policy::MAX_CHANGES_PER_24H + 1]);
        $out = [];
        $seen = [];
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $change = ['ts' => (int) $r['created_ms'], 'tool' => (string) $r['tool']];
            if ($r['campaign'] !== null) {
                $change['campaign'] = (string) $r['campaign'];
                $seen[$change['campaign']] = true;
            }
            if ($about !== null && (int) $r['made_about'] === 1) {
                $change['campaign'] = $about;
                $seen[$about] = true;
            }
            $out[] = $change;
        }
        if ($about !== null && !isset($seen[$about])) {
            $stmt = $this->conn->prepareWrite('SELECT MAX(created_ms) AS created_ms FROM ' . TableRegistry::AGENT_GUARD_LOG
                . ' WHERE user_id = ? AND executed = 1 AND created_ms >= ? AND LEFT(note, CHAR_LENGTH(?)) = ?');
            $this->conn->bind($stmt, 'iiss', [$userId, $nowMs - max($windowMs, 86400000), $madeAbout, $madeAbout]);
            $made = $this->conn->fetchOne($stmt)['created_ms'] ?? null;
            if ($made !== null) {
                $out[] = ['ts' => (int) $made, 'tool' => '', 'campaign' => $about];
            }
        }
        // A campaign with a row above has its latest there: those rows are the newest.
        $stmt = $this->conn->prepareWrite('SELECT MAX(campaign COLLATE utf8mb4_bin) AS campaign, MAX(created_ms) AS created_ms FROM ' . TableRegistry::AGENT_GUARD_LOG
            . ' WHERE user_id = ? AND executed = 1 AND created_ms >= ? AND kind IN (' . $kinds . ') AND campaign IS NOT NULL'
            . ' GROUP BY campaign COLLATE utf8mb4_bin');
        $this->conn->bind($stmt, $types, [$userId, $nowMs - max($windowMs, 86400000), ...self::COUNTED_KINDS]);
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $campaign = (string) $r['campaign'];
            if (!isset($seen[$campaign])) {
                $out[] = ['ts' => (int) $r['created_ms'], 'tool' => '', 'campaign' => $campaign];
            }
        }

        return $out;
    }

    /**
     * The changes to budgets and to what runs that were logged as run in
     * the 24 hours before $nowMs, oldest first, for the caps to lay over the
     * budgets a call read (GuardState::countedBudgets()).
     *
     * @return list<array{kind: string, campaign: ?string, to: ?float, log_id: int}>
     */
    public function budgetChangesSince(int $userId, int $nowMs): array
    {
        $stmt = $this->conn->prepareWrite('SELECT log_id, kind, campaign, to_value FROM ' . TableRegistry::AGENT_GUARD_LOG
            . " WHERE user_id = ? AND executed = 1 AND created_ms >= ? AND created_ms <= ? AND kind IN ('budget', 'enable', 'create')"
            . ' ORDER BY created_ms DESC, log_id DESC LIMIT ?');
        $this->conn->bind($stmt, 'iiii', [$userId, $nowMs - 86400000, $nowMs, Policy::MAX_CHANGES_PER_24H * 2]);

        // The newest are kept when there are more; laid over oldest first.
        return array_reverse(array_map(static fn (array $r): array => [
            'kind' => (string) $r['kind'],
            'campaign' => $r['campaign'] === null ? null : (string) $r['campaign'],
            'to' => $r['to_value'] === null ? null : (float) $r['to_value'],
            'log_id' => (int) $r['log_id'],
        ], $this->conn->fetchAll($stmt)));
    }

    /**
     * The newest decisions, before $beforeId when given, with only the
     * fields $keep names of the policy's audit fields.
     *
     * @param list<string> $keep GuardEngine::auditKept() of the policy now saved
     * @return list<array<string, mixed>>
     */
    public function entries(int $userId, int $limit, ?int $beforeId, array $keep): array
    {
        $drop = array_flip(array_diff(GuardEngine::AUDIT_FIELDS, $keep));
        $sql = 'SELECT log_id, created_ms, agent, source, method, path, tool, kind, campaign, from_value, to_value, change_pct, decision, executed, mode, reasons, args, policy_version, note FROM '
            . TableRegistry::AGENT_GUARD_LOG . ' WHERE user_id = ?' . ($beforeId !== null ? ' AND log_id < ?' : '') . ' ORDER BY log_id DESC LIMIT ?';
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, $beforeId !== null ? 'iii' : 'ii', $beforeId !== null ? [$userId, $beforeId, $limit] : [$userId, $limit]);
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $reasons = json_decode((string) $r['reasons'], true);
            $args = json_decode((string) $r['args'], true);
            // One entry that does not read is shown as such, not left out and
            // not allowed to hide the rest of the log (CLAUDE.md #24).
            $unread = !is_array($reasons) || !is_array($args);
            if ($unread) {
                error_log('p202: spend guard: log entry ' . (int) $r['log_id'] . ' does not read as JSON.');
                $reasons = [['code' => 'entry_unreadable', 'text' => 'This entry\'s reasons and arguments could not be read.']];
                $args = null;
            }
            $ms = (int) $r['created_ms'];
            $out[] = array_diff_key([
                'id' => (int) $r['log_id'],
                'ts' => gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . '.' . sprintf('%03d', $ms % 1000) . 'Z',
                'agent' => (string) $r['agent'],
                'source' => (string) $r['source'],
                'method' => (string) $r['method'],
                'path' => (string) $r['path'],
                'tool' => (string) $r['tool'],
                'kind' => (string) $r['kind'],
                'campaign' => $r['campaign'] === null ? null : (string) $r['campaign'],
                'from' => $r['from_value'] === null ? null : (float) $r['from_value'],
                'to' => $r['to_value'] === null ? null : (float) $r['to_value'],
                'change_pct' => $r['change_pct'] === null ? null : (float) $r['change_pct'],
                'decision' => (string) $r['decision'],
                'executed' => (int) $r['executed'] === 1,
                'mode' => (string) $r['mode'],
                'reasons' => $reasons,
                'args' => $args,
                'policy_version' => (int) $r['policy_version'],
                'note' => $r['note'] === null ? null : (string) $r['note'],
            ], $drop);
        }

        return $out;
    }

    private function prune(int $userId, int $nowMs): void
    {
        $stmt = $this->conn->prepareWrite('DELETE FROM ' . TableRegistry::AGENT_GUARD_LOG . ' WHERE user_id = ? AND created_ms < ? ORDER BY created_ms LIMIT ' . self::PRUNE_BATCH);
        $this->conn->bind($stmt, 'ii', [$userId, $nowMs - self::KEEP_DAYS * 86400000]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Whether 202_version names a version before $version. False when it
     * cannot be read or is not a version: the caller then refuses.
     */
    private function storedVersionBefore(string $version): bool
    {
        try {
            $stmt = $this->conn->prepareWrite('SELECT version FROM 202_version LIMIT 1');
            $row = $this->conn->fetchOne($stmt);
        } catch (\Throwable) {
            return false;
        }
        $stored = is_array($row) ? (string) ($row['version'] ?? '') : '';

        return preg_match('/\A\d+(\.\d+)*[a-z]?\z/', $stored) === 1 && version_compare($stored, $version, '<');
    }

    /** Whether $e, or one it wraps, is the server's 1146 for the guard's own table. */
    public static function tableMissing(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (Connection::isMysqlError($current, 1146, '') && preg_match('/\b' . TableRegistry::AGENT_GUARD . '\b/', $current->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function finiteOrNull(mixed $v): ?float
    {
        return (is_int($v) || is_float($v)) && is_finite((float) $v) ? (float) $v : null;
    }
}
