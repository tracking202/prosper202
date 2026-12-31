<?php

declare(strict_types=1);

namespace Prosper202\AgentGuard;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * What the kill switch pauses: the ads, experiments and offer tests an agent
 * changed within the look-back before the switch went on, as the log has them
 * (202_agent_guard_pauses), and the changes to other ad platforms it asked
 * about, which a person pauses there. The list is written once for each time
 * the switch goes on (`pauses_due`), so the cron job makes the one a stopped
 * request did not.
 */
final class TouchedStore
{
    /** object_id's width in the table, in characters. */
    public const OBJECT_WIDTH = 128;

    /** The platforms Prosper202 can pause on; anything else is paused by hand. */
    public const CHATGPT_ADS = 'chatgpt_ads';
    public const MAXX = 'maxx';
    public const PROSPER202 = 'prosper202';
    private const PAUSABLE = [self::CHATGPT_ADS, self::MAXX, self::PROSPER202];

    public const PENDING = 'pending';
    public const PAUSED = 'paused';
    /** Tried, and it cannot be paused from here: `detail` says why. */
    public const NOT_PAUSED = 'not_paused';
    /** Changed on a platform Prosper202 does not write to. */
    public const BY_HAND = 'by_hand';
    /** Left alone: the switch was reset before its turn came, or a person turned it on with the switch on, paused by then or not. */
    public const CANCELLED = 'cancelled';
    /** In the order a person acts on them. */
    public const STATUSES = [self::NOT_PAUSED, self::BY_HAND, self::PENDING, self::PAUSED, self::CANCELLED];

    private const AD = '#^/ad-connections/([1-9][0-9]{0,9})/(campaigns|ad-groups|ads)/([^/]+)/(?:activate|template|event-settings|hints|target)$#D';
    private const AD_GROUP_MADE = '#^/ad-connections/([1-9][0-9]{0,9})/campaigns/([^/]+)/ad-groups$#D';
    private const EXPERIMENT = '#^/maxx/experiments/([^/]+)(?:/(?:sections|goal|publish))?$#D';
    private const LOCATION_BIDS = '#^/destinations/([^/]+)/google-ads/geo-bids$#D';
    /** Of the writes objectOf() reads, those that set something running. */
    private const TURNS_ON = '#^(?:/ad-connections/[^/]+/(?:campaigns|ad-groups|ads)/[^/]+/activate|/maxx/experiments/[^/]+/publish|/ltv/offer-tests/publish)$#D';
    /** In place of the id of an ad group that OpenAI's answer did not name, with its campaign after it. */
    private const UNNAMED = 'new ad group in ';
    /** A checked call of these kinds leaves nothing running that was not. */
    private const HARMLESS = ['read', 'pause', 'delete'];
    /** The arguments that name a campaign, for a tool whose rule names none. */
    private const CAMPAIGN_ARGS = ['campaign_id', 'campaignId', 'campaign'];
    /** A campaign stops everything under it, so it goes first. */
    private const LEVEL_ORDER = "FIELD(level, 'campaigns', 'ad-groups', 'ads', 'experiment', 'offer-test')";

    private readonly GuardStore $store;

    public function __construct(private readonly Connection $conn)
    {
        $this->store = new GuardStore($conn);
    }

    /**
     * The thing one logged change was made to, or null when there is nothing
     * about it to pause: a change to the setup, or a pause.
     *
     * @param ?string $args the logged arguments as JSON, read for a check's campaign when the log names none
     * @param mixed $rule the policy's rule for the tool, which may name the argument
     * @param ?string $note the log's note, which names the ad group a write made
     * @return array{platform: string, connection_id: int, level: string, object_id: string}|null
     */
    public static function objectOf(string $source, string $path, string $tool, string $kind, ?string $campaign, ?string $args = null, mixed $rule = null, ?string $note = null): ?array
    {
        if ($source === 'check') {
            if (in_array($kind, self::HARMLESS, true) || $tool === Policy::SETUP_TOOL || in_array($tool, Policy::PAUSE_TOOLS, true)) {
                return null;
            }
            // Asked before a call to another platform's own tool, whose name may say which (google_ads.set_budget).
            $parts = explode('.', $tool, 2);
            [$level, $id] = self::checkedObject($campaign, $args, $rule);

            return ['platform' => count($parts) === 2 && !in_array($parts[0], self::PAUSABLE, true) ? $parts[0] : 'another', 'connection_id' => 0, 'level' => $level, 'object_id' => $id];
        }
        if (preg_match(self::AD, $path, $m) === 1) {
            return ['platform' => self::CHATGPT_ADS, 'connection_id' => (int) $m[1], 'level' => $m[2], 'object_id' => rawurldecode($m[3])];
        }
        if (preg_match(self::AD_GROUP_MADE, $path, $m) === 1) {
            // One made paused runs only once something else turns it on, which is a change of its own.
            return $tool !== 'ad_group_activate' ? null : ['platform' => self::CHATGPT_ADS, 'connection_id' => (int) $m[1], 'level' => 'ad-groups',
                'object_id' => GuardStore::madeIn((string) $note) ?? self::UNNAMED . rawurldecode($m[2])];
        }
        if (preg_match(self::EXPERIMENT, $path, $m) === 1) {
            return ['platform' => self::MAXX, 'connection_id' => 0, 'level' => 'experiment', 'object_id' => rawurldecode($m[1])];
        }
        if ($path === RouteTool::OFFER_TEST_PUBLISH && $campaign !== null) {
            return ['platform' => self::PROSPER202, 'connection_id' => 0, 'level' => 'offer-test', 'object_id' => $campaign];
        }
        if (preg_match(self::LOCATION_BIDS, $path, $m) === 1) {
            return ['platform' => 'google_ads', 'connection_id' => 0, 'level' => 'location-bids', 'object_id' => rawurldecode($m[1])];
        }

        return null;
    }

    /** Whether the write at $path turns on an ad, an experiment or an offer test. */
    public static function turnsOn(string $path): bool
    {
        return preg_match(self::TURNS_ON, $path) === 1;
    }

    /**
     * A person turned on what the write at $path names, with the switch that
     * went on at $killedAt on: that one does not pause it any more.
     *
     * @param ?string $campaign what it is, where the path does not say (RouteTool::objectOf())
     */
    public function letRun(int $userId, int $killedAt, string $path, ?string $campaign, int $now): void
    {
        $object = self::objectOf('direct', $path, '', '', $campaign);
        if ($object === null) {
            return;
        }
        $stmt = $this->conn->prepareWrite('UPDATE ' . TableRegistry::AGENT_GUARD_PAUSES
            . ' SET status = ?, next_try_at = NULL, detail = ?, updated_at = ?'
            . ' WHERE user_id = ? AND killed_at = ? AND platform = ? AND connection_id = ? AND level = ? AND object_id = ? AND status IN (?, ?, ?)');
        $this->conn->bind($stmt, 'ssiiisisssss', [
            self::CANCELLED, 'A person turned it on after the kill switch went on, so it is left running.', $now,
            $userId, $killedAt, $object['platform'], $object['connection_id'], $object['level'], self::fitted($object['object_id']),
            self::PENDING, self::PAUSED, self::NOT_PAUSED,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * The write at $path was under way when the switch that went on at
     * $killedAt did, and turned its thing on: it is due again when it was
     * paused meanwhile. A pause still under way may have come first, so the
     * row's stamp (changed_ms) moves on by a millisecond, and tried() does
     * not write that one down. A switch reset since pauses nothing more: its
     * row is locked first, so a reset comes wholly before this or after it.
     */
    public function pauseAgain(int $userId, int $killedAt, string $path, ?string $campaign, int $now): void
    {
        $object = self::objectOf('direct', $path, '', '', $campaign);
        if ($object === null) {
            return;
        }
        $this->conn->transaction(function () use ($userId, $killedAt, $object, $now): void {
            $stmt = $this->conn->prepareWrite('SELECT 1 AS still_on FROM ' . TableRegistry::AGENT_GUARD . ' WHERE user_id = ? AND killed = 1 AND killed_at = ? FOR UPDATE');
            $this->conn->bind($stmt, 'ii', [$userId, $killedAt]);
            if ($this->conn->fetchOne($stmt) === null) {
                return;
            }
            $stmt = $this->conn->prepareWrite('UPDATE ' . TableRegistry::AGENT_GUARD_PAUSES
                . ' SET status = ?, next_try_at = ?, detail = NULL, changed_ms = changed_ms + 1, updated_at = ?'
                . ' WHERE user_id = ? AND killed_at = ? AND platform = ? AND connection_id = ? AND level = ? AND object_id = ? AND status IN (?, ?)');
            $this->conn->bind($stmt, 'siiiisissss', [
                self::PENDING, $now, $now,
                $userId, $killedAt, $object['platform'], $object['connection_id'], $object['level'], self::fitted($object['object_id']),
                self::PENDING, self::PAUSED,
            ]);
            $this->conn->executeUpdate($stmt);
        });
    }

    /**
     * What a checked call changes: its campaign, or, for a tool the policy
     * says too little about, the arguments a person can find it by.
     *
     * @return array{0: string, 1: string} the level and the id
     */
    private static function checkedObject(?string $campaign, ?string $args, mixed $rule): array
    {
        if ($campaign !== null && $campaign !== '') {
            return ['campaign', $campaign];
        }
        $read = json_decode((string) $args, true);
        if (!is_array($read) || $read === [] || array_key_exists('_left_out', $read)) {
            return ['campaign', ''];
        }
        $named = is_array($rule) && is_string($rule['campaign_arg'] ?? null) ? [$rule['campaign_arg']] : [];
        foreach ([...$named, ...self::CAMPAIGN_ARGS] as $arg) {
            $id = $read[$arg] ?? null;
            if ((is_string($id) && $id !== '') || is_int($id)) {
                return ['campaign', (string) $id];
            }
        }

        return ['call', (string) $args];
    }

    /**
     * Lists what agents changed in the look-back before the switch ($switch,
     * GuardStore::killSwitch()) went on. The caller holds the guard's lock,
     * so every write let through before the switch has run and is logged.
     *
     * @param array{killed_at: int, pause_hours: float, automatic: bool, tools: array<string, mixed>} $switch
     */
    public function begin(int $userId, array $switch, int $now): void
    {
        $killedAt = $switch['killed_at'];
        $this->conn->transaction(function () use ($userId, $switch, $killedAt, $now): void {
            // Reset while this waited for the lock: nothing is listed. The row's lock comes before the first plain read.
            $stmt = $this->conn->prepareWrite('SELECT 1 AS waiting FROM ' . TableRegistry::AGENT_GUARD
                . ' WHERE user_id = ? AND killed = 1 AND killed_at = ? AND pauses_due IN ' . GuardStore::PAUSES_WAITING . ' FOR UPDATE');
            $this->conn->bind($stmt, 'ii', [$userId, $killedAt]);
            if ($this->conn->fetchOne($stmt) === null) {
                return;
            }
            $found = $switch['pause_hours'] > 0 ? $this->changed($userId, $switch) : [];
            foreach ($found as $o) {
                $here = in_array($o['platform'], self::PAUSABLE, true) && !str_starts_with($o['object_id'], self::UNNAMED);
                $stmt = $this->conn->prepareWrite('INSERT INTO ' . TableRegistry::AGENT_GUARD_PAUSES
                    . ' (user_id, killed_at, platform, connection_id, level, object_id, agent, tool, changed_ms, status, detail, next_try_at, updated_at)'
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE'
                    // Reset and turned on again in one second: what the reset left running is due again. Status last, since the others read it.
                    . " next_try_at = IF(status = '" . self::CANCELLED . "', VALUES(next_try_at), next_try_at),"
                    . " detail = IF(status = '" . self::CANCELLED . "', VALUES(detail), detail),"
                    . " status = IF(status = '" . self::CANCELLED . "', VALUES(status), status)");
                $this->conn->bind($stmt, 'iisissssissii', [$userId, $killedAt, $o['platform'], $o['connection_id'], $o['level'], $o['object_id'], $o['agent'], $o['tool'],
                    $o['changed_ms'], $here ? self::PENDING : self::BY_HAND, $o['detail'], $here ? $now : null, $now]);
                $this->conn->executeUpdate($stmt);
            }
            $stmt = $this->conn->prepareWrite('UPDATE ' . TableRegistry::AGENT_GUARD . ' SET pauses_due = ' . GuardStore::PAUSES_LISTED . ' WHERE user_id = ? AND killed_at = ? AND pauses_due IN ' . GuardStore::PAUSES_WAITING);
            $this->conn->bind($stmt, 'ii', [$userId, $killedAt]);
            $this->conn->executeUpdate($stmt);
            $stmt = $this->conn->prepareWrite('DELETE FROM ' . TableRegistry::AGENT_GUARD_PAUSES . ' WHERE user_id = ? AND killed_at < ? ORDER BY killed_at, pause_id LIMIT 500');
            $this->conn->bind($stmt, 'ii', [$userId, $now - GuardStore::KEEP_DAYS * 86400]);
            $this->conn->executeUpdate($stmt);
        });
    }

    /**
     * The log is read to its end rather than to killed_at: a write let
     * through just before the switch may carry a later time, and what a key
     * sends once the switch is on is logged as not run.
     *
     * What a person applied with the switch on is no agent's change: with
     * this one on, or, when the figures turned this one on, an earlier one.
     *
     * @param array{killed_at: int, pause_hours: float, automatic: bool, tools: array<string, mixed>} $switch
     * @return array<string, array{platform: string, connection_id: int, level: string, object_id: string, agent: string, tool: string, changed_ms: int, detail: ?string}>
     */
    private function changed(int $userId, array $switch): array
    {
        $since = (int) ($switch['killed_at'] * 1000 + 999 - $switch['pause_hours'] * 3600000);
        // After a person's reset the figures alone pause nothing twice: only what an agent changed since.
        $before = $switch['automatic'] ? $this->listedBefore($userId) : [];
        $stmt = $this->conn->prepareWrite('SELECT created_ms, agent, source, method, path, tool, kind, campaign, executed, note, '
            . "IF(source = 'check' AND COALESCE(campaign, '') = '', args, NULL) AS args FROM " . TableRegistry::AGENT_GUARD_LOG
            . " WHERE user_id = ? AND created_ms >= ? AND (executed = 1 OR (source = 'check' AND decision = 'ask') OR note LIKE ?)"
            . " AND (source = 'check' OR path LIKE '/ad-connections/%' OR path LIKE '/maxx/experiments/%' OR path LIKE '/destinations/%' OR path = ?)"
            . ' ORDER BY created_ms DESC, log_id DESC');
        $this->conn->bind($stmt, 'iiss', [$userId, $since, GuardStore::APPLIED_WHILE_KILLED . '%', RouteTool::OFFER_TEST_PUBLISH]);
        $found = [];
        $done = [];
        $tools = $switch['tools'];
        $personsSince = $switch['automatic'] ? 0 : $switch['killed_at'] * 1000;
        $this->conn->eachRow($stmt, static function (array $r) use (&$found, &$done, $before, $tools, $personsSince): void {
            $object = self::objectOf(
                (string) $r['source'],
                (string) $r['path'],
                (string) $r['tool'],
                (string) $r['kind'],
                $r['campaign'] === null ? null : (string) $r['campaign'],
                $r['args'] === null ? null : (string) $r['args'],
                $tools[(string) $r['tool']] ?? null,
                (string) $r['note']
            );
            if ($object === null) {
                return;
            }
            $object['object_id'] = self::fitted($object['object_id']);
            $key = self::keyOf($object);
            $made = (int) $r['executed'] === 1;
            $note = (string) $r['note'];
            // Newest first: what was deleted last is not there to pause, and what a person turned on last is to run.
            if ((string) $r['method'] === 'DELETE' && !str_contains($note, GuardStore::UNSURE)) {
                $done[$key] = true;
            }
            if (str_starts_with($note, GuardStore::APPLIED_WHILE_KILLED)) {
                if ((int) $r['created_ms'] >= $personsSince) {
                    if (self::turnsOn((string) $r['path'])) {
                        $done[$key] = true;
                    }

                    return;
                }
                if (!$made) {
                    return;
                }
            }
            if (isset($done[$key]) || (int) $r['created_ms'] <= ($before[$key] ?? 0) || (isset($found[$key]) && ($found[$key]['detail'] === null || !$made))) {
                return;
            }
            // The newest time stands: a later list goes by it.
            $found[$key] = $object + ['agent' => (string) $r['agent'], 'tool' => (string) $r['tool'], 'changed_ms' => $found[$key]['changed_ms'] ?? (int) $r['created_ms'],
                'detail' => match (true) {
                    !$made => 'The agent asked about this change first; whether it was then made shows on the platform.',
                    str_starts_with($object['object_id'], self::UNNAMED) => 'OpenAI did not confirm this ad group or give its id. Look for it in ChatGPT Ads Manager and pause it there.',
                    default => null,
                }];
        });

        return $found;
    }

    /**
     * An id as the column holds it, so one no platform gave, or a long call,
     * does not keep the rest from being listed. A cut one ends in its hash:
     * two that start alike stay two.
     */
    private static function fitted(string $id): string
    {
        $id = mb_scrub($id, 'UTF-8');

        return mb_strlen($id, 'UTF-8') <= self::OBJECT_WIDTH
            ? $id
            : mb_substr($id, 0, self::OBJECT_WIDTH - 17, 'UTF-8') . '…' . substr(hash('sha256', $id), 0, 16);
    }

    /** @param array{platform: string, connection_id: int, level: string, object_id: string} $object */
    private static function keyOf(array $object): string
    {
        return (string) json_encode([$object['platform'], $object['connection_id'], $object['level'], $object['object_id']]);
    }

    /**
     * What earlier lists hold, by keyOf(), with when an agent last changed it.
     *
     * @return array<string, int>
     */
    private function listedBefore(int $userId): array
    {
        $stmt = $this->conn->prepareWrite('SELECT platform, connection_id, level, object_id, MAX(changed_ms) AS changed_ms FROM ' . TableRegistry::AGENT_GUARD_PAUSES
            . ' WHERE user_id = ? GROUP BY platform, connection_id, level, object_id');
        $this->conn->bind($stmt, 'i', [$userId]);
        $listed = [];
        $this->conn->eachRow($stmt, static function (array $r) use (&$listed): void {
            $listed[self::keyOf(['platform' => (string) $r['platform'], 'connection_id' => (int) $r['connection_id'], 'level' => (string) $r['level'], 'object_id' => (string) $r['object_id']])] = (int) $r['changed_ms'];
        });

        return $listed;
    }

    /**
     * The next thing to pause whose turn has come.
     *
     * @return array<string, mixed>|null
     */
    public function nextDue(int $userId, int $now): ?array
    {
        $stmt = $this->conn->prepareWrite('SELECT pause_id, platform, connection_id, level, object_id, attempts, changed_ms FROM ' . TableRegistry::AGENT_GUARD_PAUSES
            . ' WHERE user_id = ? AND status = ? AND next_try_at <= ? ORDER BY ' . self::LEVEL_ORDER . ', changed_ms DESC, pause_id LIMIT 1');
        $this->conn->bind($stmt, 'isi', [$userId, self::PENDING, $now]);

        return $this->conn->fetchOne($stmt);
    }

    /**
     * What came of one try. A thing whose switch was reset meanwhile stays
     * cancelled unless it was in fact paused; one turned on since $changedMs
     * was read stays due (pauseAgain()).
     */
    public function tried(int $userId, int $pauseId, int $changedMs, string $status, ?int $nextTryAt, ?string $detail, int $now): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE ' . TableRegistry::AGENT_GUARD_PAUSES
            . ' SET status = ?, next_try_at = ?, detail = ?, attempts = attempts + 1, updated_at = ?'
            . ' WHERE pause_id = ? AND user_id = ? AND changed_ms = ? AND (status = ? OR ? = ?)');
        $this->conn->bind($stmt, 'sisiiiisss', [$status, $nextTryAt, $detail === null ? null : mb_substr($detail, 0, 255), $now, $pauseId, $userId, $changedMs, self::PENDING, $status, self::PAUSED]);
        $this->conn->executeUpdate($stmt);
    }

    /** The switch was reset: what is not paused yet is left alone. */
    public function cancel(int $userId, int $now): void
    {
        try {
            $stmt = $this->conn->prepareWrite('UPDATE ' . TableRegistry::AGENT_GUARD_PAUSES
                . ' SET status = ?, next_try_at = NULL, detail = ?, updated_at = ? WHERE user_id = ? AND status = ?');
            $this->conn->bind($stmt, 'ssiis', [self::CANCELLED, 'The kill switch was reset before this was paused.', $now, $userId, self::PENDING]);
            $this->conn->executeUpdate($stmt);
        } catch (\Throwable $e) {
            if (!$this->store->beforePauses($e)) {
                throw $e;
            }
        }
    }

    /**
     * What came of the switch: the time it is on for ($switch,
     * GuardStore::killSwitch()), else the last time it went on, the things a
     * person has to see to first. Null when it never listed anything and is off.
     *
     * @param array{killed_at: int, listed: bool}|null $switch
     * @return array{killed_at: string, listed: bool, counts: array<string, int>, items: list<array<string, mixed>>, has_more: bool}|null
     */
    public function latest(int $userId, ?array $switch, int $limit = 200): ?array
    {
        $at = $switch['killed_at'] ?? null;
        if ($at === null) {
            try {
                $stmt = $this->conn->prepareWrite('SELECT MAX(killed_at) AS killed_at FROM ' . TableRegistry::AGENT_GUARD_PAUSES . ' WHERE user_id = ?');
                $this->conn->bind($stmt, 'i', [$userId]);
                $at = $this->conn->fetchOne($stmt)['killed_at'] ?? null;
            } catch (\Throwable $e) {
                if (!$this->store->beforePauses($e)) {
                    throw $e;
                }
            }
            if ($at === null) {
                return null;
            }
        }
        $counts = array_fill_keys(self::STATUSES, 0);
        $stmt = $this->conn->prepareWrite('SELECT status, COUNT(*) AS n FROM ' . TableRegistry::AGENT_GUARD_PAUSES . ' WHERE user_id = ? AND killed_at = ? GROUP BY status');
        $this->conn->bind($stmt, 'ii', [$userId, (int) $at]);
        foreach ($this->conn->fetchAll($stmt) as $r) {
            $counts[(string) $r['status']] = (int) $r['n'];
        }
        $stmt = $this->conn->prepareWrite('SELECT platform, connection_id, level, object_id, agent, tool, changed_ms, status, detail, updated_at FROM '
            . TableRegistry::AGENT_GUARD_PAUSES . " WHERE user_id = ? AND killed_at = ? ORDER BY FIELD(status, '" . implode("', '", self::STATUSES) . "'), "
            . self::LEVEL_ORDER . ', changed_ms DESC, pause_id LIMIT ?');
        $this->conn->bind($stmt, 'iii', [$userId, (int) $at, $limit]);

        return [
            'killed_at' => gmdate('c', (int) $at),
            'listed' => $switch['listed'] ?? true,
            'counts' => $counts,
            'items' => array_map(static fn (array $r): array => [
                'platform' => (string) $r['platform'],
                'connection_id' => (int) $r['connection_id'] === 0 ? null : (int) $r['connection_id'],
                'level' => (string) $r['level'],
                'object_id' => (string) $r['object_id'] === '' ? null : (string) $r['object_id'],
                'agent' => (string) $r['agent'],
                'tool' => (string) $r['tool'],
                'changed_at' => gmdate('c', intdiv((int) $r['changed_ms'], 1000)),
                'status' => (string) $r['status'],
                'detail' => $r['detail'] === null ? null : (string) $r['detail'],
                'updated_at' => gmdate('c', (int) $r['updated_at']),
            ], $this->conn->fetchAll($stmt)),
            'has_more' => array_sum($counts) > $limit,
        ];
    }

    /**
     * The accounts with something to do now: a list to write, or a pause
     * whose turn has come.
     *
     * @return list<int>
     */
    public function due(int $now): array
    {
        try {
            $stmt = $this->conn->prepareWrite('SELECT user_id FROM ' . TableRegistry::AGENT_GUARD . ' WHERE killed = 1 AND pauses_due IN ' . GuardStore::PAUSES_WAITING
                . ' UNION SELECT user_id FROM ' . TableRegistry::AGENT_GUARD_PAUSES . ' WHERE status = ? AND next_try_at <= ? ORDER BY user_id');
            $this->conn->bind($stmt, 'si', [self::PENDING, $now]);

            return array_map(static fn (array $r): int => (int) $r['user_id'], $this->conn->fetchAll($stmt));
        } catch (\Throwable $e) {
            if (!$this->store->beforePauses($e)) {
                throw $e;
            }

            return [];
        }
    }
}
