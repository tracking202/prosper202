<?php

declare(strict_types=1);

namespace Prosper202\Goals;

use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\RetryTransactionException;
use Prosper202\Identity\ConsentRefusal;

/**
 * Goal definitions, their versions, campaign payouts, and the reads of
 * outcomes. The engine's per-subject writes live in GoalEngine; this class
 * owns everything an operator edits.
 *
 * Every read of 202_goal_outcomes goes through liveOutcomes() (plan §5.5:
 * "one repository method"), which never returns a retired row, so no
 * report can count an outcome twice after a replay or a re-evaluation.
 */
final class MysqlGoalRepository
{
    public function __construct(private Connection $conn)
    {
    }

    // ─── Goals and versions ─────────────────────────────────────────

    /**
     * Create a goal and its version 1, effective now.
     */
    public function create(int $userId, GoalScope $scope, int $scopeId, GoalDefinition $definition, int $now): int
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_goals (user_id, scope, scope_id, name, current_version, archived_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, 1, NULL, ?, ?)'
        );
        $this->conn->bind($stmt, 'isisii', [$userId, $scope->value, $scopeId, $definition->name, $now, $now]);
        try {
            $goalId = $this->conn->executeInsert($stmt);
        } catch (\Throwable $e) {
            throw self::nameConflictOr($e, $scope, $definition->name);
        }
        if ($goalId <= 0) {
            throw new GoalEngineException('the goal insert returned no id', GoalEngineException::INTEGRITY);
        }
        $this->insertVersion($goalId, 1, $definition, $now);

        return $goalId;
    }

    /**
     * Add a version when the definition differs from the current one.
     * Locks the goal row, so two concurrent edits get consecutive versions.
     *
     * @return array{version: int, created: bool}
     */
    public function addVersion(int $userId, int $goalId, GoalDefinition $definition, int $now): array
    {
        $goal = $this->lockGoal($userId, $goalId);
        $current = $this->version($goalId, (int) $goal['current_version']);
        if ($current !== null && $current['definition'] === $definition->toJson()) {
            return ['version' => (int) $goal['current_version'], 'created' => false];
        }
        $next = (int) $goal['current_version'] + 1;
        $this->insertVersion($goalId, $next, $definition, $now);
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_goals SET name = ?, current_version = ?, updated_at = ? WHERE goal_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'siiii', [$definition->name, $next, $now, $goalId, $userId]);
        try {
            $updated = $this->conn->executeUpdate($stmt);
        } catch (\Throwable $e) {
            throw self::nameConflictOr($e, GoalScope::fromStored((string) $goal['scope']), $definition->name);
        }
        if ($updated !== 1) {
            throw new GoalEngineException('goal ' . $goalId . ': its current version was not advanced', GoalEngineException::INTEGRITY);
        }

        return ['version' => $next, 'created' => true];
    }

    /**
     * A write that collided with another live goal's name, as the CONFLICT
     * it is; anything else, unchanged.
     *
     * nameTaken() is a plain read, so two concurrent creates (or a create
     * and a rename) of one name both pass it; the `live_name` UNIQUE key is
     * what refuses the second. The key is named in the match so no other
     * duplicate is ever reported as a name clash. 202_goals has no other
     * unique key a write here can hit, but the message is the one fact that
     * says which key it was, so it is read rather than assumed.
     */
    private static function nameConflictOr(\Throwable $e, GoalScope $scope, string $name): \Throwable
    {
        if (!Connection::isMysqlError($e, 1062, 'Duplicate entry')) {
            return $e;
        }
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (preg_match("/for key '(?:[^']*\\.)?live_name'(?: \\[errno 1062\\])?$/", $current->getMessage()) === 1) {
                return new GoalEngineException(
                    'A goal named "' . $name . '" already exists for this ' . $scope->value . '; goal names are unique per owner.',
                    GoalEngineException::CONFLICT,
                    [],
                    $e
                );
            }
        }

        return $e;
    }

    private function insertVersion(int $goalId, int $version, GoalDefinition $definition, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_goal_versions (goal_id, version, definition, effective_at, created_at) VALUES (?, ?, ?, ?, ?)'
        );
        $this->conn->bind($stmt, 'iisii', [$goalId, $version, $definition->toJson(), $now, $now]);
        $this->conn->executeUpdate($stmt);
    }

    /** @return array<string, mixed> the goal row, locked */
    public function lockGoal(int $userId, int $goalId): array
    {
        $stmt = $this->conn->prepareWrite('SELECT * FROM 202_goals WHERE goal_id = ? AND user_id = ? LIMIT 1 FOR UPDATE');
        $this->conn->bind($stmt, 'ii', [$goalId, $userId]);
        $goal = $this->conn->fetchOne($stmt);
        if ($goal === null) {
            throw new GoalEngineException('Goal ' . $goalId . ' not found', GoalEngineException::NOT_FOUND);
        }

        return $goal;
    }

    /** @return array<string, mixed>|null */
    public function find(int $userId, int $goalId): ?array
    {
        $stmt = $this->conn->prepareWrite('SELECT * FROM 202_goals WHERE goal_id = ? AND user_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'ii', [$goalId, $userId]);

        return $this->conn->fetchOne($stmt);
    }

    /** @return array{goal_id: int, version: int, definition: string, effective_at: int, created_at: int}|null */
    public function version(int $goalId, int $version): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT goal_id, version, definition, effective_at, created_at FROM 202_goal_versions WHERE goal_id = ? AND version = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$goalId, $version]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }

        return [
            'goal_id' => (int) $row['goal_id'],
            'version' => (int) $row['version'],
            'definition' => (string) $row['definition'],
            'effective_at' => (int) $row['effective_at'],
            'created_at' => (int) $row['created_at'],
        ];
    }

    /** @return list<array{goal_id: int, version: int, definition: string, effective_at: int, created_at: int}> */
    public function versions(int $goalId): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT goal_id, version, definition, effective_at, created_at FROM 202_goal_versions WHERE goal_id = ? ORDER BY version'
        );
        $this->conn->bind($stmt, 'i', [$goalId]);

        return array_map(static fn (array $r): array => [
            'goal_id' => (int) $r['goal_id'],
            'version' => (int) $r['version'],
            'definition' => (string) $r['definition'],
            'effective_at' => (int) $r['effective_at'],
            'created_at' => (int) $r['created_at'],
        ], $this->conn->fetchAll($stmt));
    }

    /**
     * The current definition of a goal, parsed. A stored definition that no
     * longer parses is an integrity failure named by goal and version.
     */
    public function currentDefinition(int $goalId, int $version): GoalDefinition
    {
        $row = $this->version($goalId, $version);
        if ($row === null) {
            throw new GoalEngineException('goal ' . $goalId . ' has no version ' . $version, GoalEngineException::INTEGRITY);
        }
        try {
            return GoalDefinition::fromJson($row['definition'], $goalId);
        } catch (InvalidGoalDefinition $e) {
            throw new GoalEngineException('goal ' . $goalId . ' version ' . $version . ' is stored invalid: ' . $e->getMessage(), GoalEngineException::INTEGRITY, [], $e);
        }
    }

    /**
     * @param array{scope?: string, scope_id?: int, include_archived?: bool} $filters
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function list(int $userId, array $filters, int $offset, int $limit): array
    {
        $where = ['user_id = ?'];
        $types = 'i';
        $binds = [$userId];
        if (isset($filters['scope'])) {
            $where[] = 'scope = ?';
            $types .= 's';
            $binds[] = $filters['scope'];
        }
        if (isset($filters['scope_id'])) {
            $where[] = 'scope_id = ?';
            $types .= 'i';
            $binds[] = $filters['scope_id'];
        }
        if (empty($filters['include_archived'])) {
            $where[] = 'archived_at IS NULL';
        }
        $clause = implode(' AND ', $where);

        $count = $this->conn->prepareRead('SELECT COUNT(*) AS n FROM 202_goals WHERE ' . $clause);
        $this->conn->bind($count, $types, $binds);
        $total = (int) (($this->conn->fetchOne($count) ?? [])['n'] ?? 0);

        $stmt = $this->conn->prepareRead('SELECT * FROM 202_goals WHERE ' . $clause . ' ORDER BY goal_id LIMIT ? OFFSET ?');
        $this->conn->bind($stmt, $types . 'ii', [...$binds, $limit, $offset]);

        return ['rows' => $this->conn->fetchAll($stmt), 'total' => $total];
    }

    /**
     * Live goals of one scope whose name is taken (case-insensitive, as the
     * column's collation compares), excluding one goal.
     */
    public function nameTaken(int $userId, GoalScope $scope, int $scopeId, string $name, ?int $exceptGoalId): bool
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT goal_id FROM 202_goals WHERE user_id = ? AND scope = ? AND scope_id = ? AND name = ? AND archived_at IS NULL AND goal_id <> ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'isisi', [$userId, $scope->value, $scopeId, $name, $exceptGoalId ?? 0]);

        return $this->conn->fetchOne($stmt) !== null;
    }

    public function archive(int $userId, int $goalId, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_goals SET archived_at = ?, updated_at = ? WHERE goal_id = ? AND user_id = ? AND archived_at IS NULL'
        );
        $this->conn->bind($stmt, 'iiii', [$now, $now, $goalId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Live goals (of the same user) whose CURRENT version names this goal in
     * `after`.
     *
     * @return list<int>
     */
    public function dependents(int $userId, int $goalId): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT g.goal_id, v.definition FROM 202_goals g
             JOIN 202_goal_versions v ON v.goal_id = g.goal_id AND v.version = g.current_version
             WHERE g.user_id = ? AND g.archived_at IS NULL AND g.goal_id <> ?'
        );
        $this->conn->bind($stmt, 'ii', [$userId, $goalId]);
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $after = self::afterOf((string) $row['definition']);
            if (in_array($goalId, $after, true)) {
                $out[] = (int) $row['goal_id'];
            }
        }

        return $out;
    }

    /**
     * The `after` list of a stored definition, read without validating the
     * rest (a stored definition that no longer parses still names its
     * prerequisites for dependency checks).
     *
     * @return list<int>
     */
    public static function afterOf(string $json): array
    {
        $raw = json_decode($json, true);
        if (!is_array($raw) || !isset($raw['after']) || !is_array($raw['after'])) {
            return [];
        }

        return array_values(array_filter($raw['after'], 'is_int'));
    }

    // ─── Campaign payouts ───────────────────────────────────────────

    /**
     * The account's payable goals on a campaign: its rows with `payable` 1.
     * A row with `payable` 0 shares a goal with the campaign as tracked; it
     * is in the campaign's goal set (campaignSet()) and never here, so every
     * reader of a term reads "this campaign pays". $userId is whose terms
     * apply: a click's campaign id came from a tracker, and nothing stopped
     * one naming another account's campaign (the API checks linked ids
     * since 229df10; older clicks remain), so such a click must never be
     * paid by that account's goal payouts.
     *
     * @return array<int, array<string, mixed>> goal id => the campaign_goals row
     */
    public function campaignTerms(int $campaignId, int $userId, bool $forUpdate = false): array
    {
        $stmt = $this->conn->prepareWrite('SELECT * FROM 202_campaign_goals WHERE campaign_id = ? AND user_id = ? AND payable = 1'
            . ($forUpdate ? ' FOR UPDATE' : ''));
        $this->conn->bind($stmt, 'ii', [$campaignId, $userId]);
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $out[(int) $row['goal_id']] = $row;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> the campaigns a goal counts on by row, paid (`payable` 1) or tracked */
    public function campaignsForGoal(int $userId, int $goalId): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT cg.campaign_id, cg.goal_id, cg.payable, cg.payout, cg.notify_traffic_source, cg.created_at, cg.updated_at,
                    ac.aff_campaign_name, ac.payout_mode
             FROM 202_campaign_goals cg
             LEFT JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = cg.campaign_id AND ac.user_id = cg.user_id
             WHERE cg.goal_id = ? AND cg.user_id = ? ORDER BY cg.campaign_id'
        );
        $this->conn->bind($stmt, 'ii', [$goalId, $userId]);

        return $this->conn->fetchAll($stmt);
    }

    /**
     * Attach a goal to a campaign as payable, or as tracked ($payable
     * false: its clicks reach the goal and nothing is paid), or change its
     * terms. A changed row keeps its created_at, the time the goal started
     * to count there, so going from paid to tracked or back moves no
     * event into or out of the goal's span.
     *
     * @param int|null $payoutUnits null = the goal's own value
     */
    public function attach(int $userId, int $campaignId, int $goalId, ?int $payoutUnits, bool $notify, int $now, bool $payable = true): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_campaign_goals (campaign_id, goal_id, user_id, payable, payout, notify_traffic_source, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE payable = VALUES(payable), payout = VALUES(payout), notify_traffic_source = VALUES(notify_traffic_source), updated_at = VALUES(updated_at)'
        );
        $this->conn->bind($stmt, 'iiiisiii', [
            $campaignId, $goalId, $userId, $payable ? 1 : 0,
            $payoutUnits === null ? null : Amount::fromUnits($payoutUnits),
            $notify ? 1 : 0, $now, $now,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Make an account goal count on every campaign of the account from
     * $since, or stop ($since null): from then on it counts only where a
     * campaign_goals row names it. Turning it on again starts a new span
     * at the new time, as a detached and reattached goal does.
     */
    public function setEveryCampaign(int $userId, int $goalId, ?int $since, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            "UPDATE 202_goals SET every_campaign_since = ?, updated_at = ? WHERE goal_id = ? AND user_id = ? AND scope = 'account'"
        );
        $this->conn->bind($stmt, 'iiii', [$since, $now, $goalId, $userId]);
        // The caller holds the goal's lock and has read it as this
        // account's account goal; 0 rows is a write of the values it
        // already had (the same second).
        $this->conn->executeUpdate($stmt);
    }

    public function detach(int $userId, int $campaignId, int $goalId): int
    {
        $stmt = $this->conn->prepareWrite('DELETE FROM 202_campaign_goals WHERE campaign_id = ? AND goal_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'iii', [$campaignId, $goalId, $userId]);

        return $this->conn->executeUpdate($stmt);
    }

    /** @return array<string, mixed>|null the campaign, when it is the user's */
    public function campaign(int $userId, int $campaignId): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT aff_campaign_id, aff_campaign_name, payout_mode FROM 202_aff_campaigns
             WHERE aff_campaign_id = ? AND user_id = ? AND aff_campaign_deleted = 0 LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$campaignId, $userId]);

        return $this->conn->fetchOne($stmt);
    }

    /** @return array<string, mixed>|null the registration, when it is the user's */
    public function registration(int $userId, int $registrationId): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT registration_id, platform, app_name FROM 202_app_registrations WHERE registration_id = ? AND user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$registrationId, $userId]);

        return $this->conn->fetchOne($stmt);
    }

    // ─── The goal set a subject evaluates ───────────────────────────

    /**
     * The goals a click on this campaign evaluates: the campaign's own goals,
     * the goals shared with it (from the moment they were shared; see
     * campaignSet()), and — transitively — the prerequisites those name, which
     * start when the goal that needs them does. Archived goals stay in the
     * set with their archive time as the end of their span, so a replay
     * sees exactly what the incremental evaluation saw.
     *
     * With $optedInOnly, the set the campaign chose for itself: its own
     * goals and the goals it pays for by a row, not a goal that reaches it
     * only as tracked or by counting on every campaign.
     *
     * @return list<GoalSpec>
     */
    public function specsForCampaign(int $userId, int $campaignId, bool $optedInOnly = false, bool $forUpdate = false): array
    {
        $starts = [];
        $ends = [];
        foreach ($this->campaignSet($userId, $campaignId, $optedInOnly, $forUpdate) as $goalId => [$start, $end]) {
            $starts[$goalId] = $start;
            $ends[$goalId] = $end;
        }

        return $this->specsWithPrerequisites($userId, $starts, $ends, $forUpdate);
    }

    /**
     * The goals shared with a campaign, by a row (paid or tracked) or as an
     * account goal that counts on every campaign: its goal set less its own
     * goals and the prerequisites.
     *
     * @return list<int>
     */
    public function sharedGoalIds(int $userId, int $campaignId): array
    {
        $own = [];
        $stmt = $this->conn->prepareWrite("SELECT goal_id FROM 202_goals WHERE user_id = ? AND scope = 'campaign' AND scope_id = ?");
        $this->conn->bind($stmt, 'ii', [$userId, $campaignId]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $own[(int) $row['goal_id']] = true;
        }

        return array_values(array_filter(array_keys($this->campaignSet($userId, $campaignId)), static fn (int $id): bool => !isset($own[$id])));
    }

    /**
     * A campaign's own goal set, without prerequisites: goal id =>
     * [starts_at, ends_at]. Its own goals count from 0; a goal shared with
     * it by a campaign_goals row (paid or tracked, of any scope, another
     * campaign's own goal included) from the row's created_at; an account
     * goal that counts on every campaign from its every_campaign_since. A
     * goal shared both ways keeps the earlier start. With $optedInOnly, only
     * the campaign's own goals and the goals it pays for by a row.
     *
     * @return array<int, array{0: int, 1: int|null}>
     */
    public function campaignSet(int $userId, int $campaignId, bool $optedInOnly = false, bool $forUpdate = false): array
    {
        $stmt = $this->conn->prepareWrite(
            "SELECT g.goal_id, g.scope, g.scope_id, g.archived_at, g.every_campaign_since, cg.created_at AS attached_at, cg.payable AS row_payable
             FROM 202_goals g
             LEFT JOIN 202_campaign_goals cg ON cg.goal_id = g.goal_id AND cg.campaign_id = ? AND cg.user_id = g.user_id
             WHERE g.user_id = ? AND ((g.scope = 'campaign' AND g.scope_id = ?) OR cg.campaign_id IS NOT NULL
                OR (g.scope = 'account' AND g.every_campaign_since IS NOT NULL))" . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $this->conn->bind($stmt, 'iii', [$campaignId, $userId, $campaignId]);

        $set = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $goalId = (int) $row['goal_id'];
            $own = (string) $row['scope'] === GoalScope::CAMPAIGN->value && (int) $row['scope_id'] === $campaignId;
            if ($optedInOnly && !$own && (int) ($row['row_payable'] ?? 0) !== 1) {
                continue;
            }
            if ($own) {
                $start = 0;
            } else {
                $from = [];
                if ($row['attached_at'] !== null) {
                    $from[] = (int) $row['attached_at'];
                }
                if ($row['every_campaign_since'] !== null && (string) $row['scope'] === GoalScope::ACCOUNT->value) {
                    $from[] = (int) $row['every_campaign_since'];
                }
                if ($from === []) {
                    throw new GoalEngineException('goal ' . $goalId . ' was read into campaign ' . $campaignId . "'s set with no start", GoalEngineException::INTEGRITY);
                }
                $start = min($from);
            }
            $set[$goalId] = [$start, $row['archived_at'] !== null ? (int) $row['archived_at'] : null];
        }

        return $set;
    }

    /**
     * The goals an install evaluates (plan §2.2): its registration's default
     * set (the built-in install goal among them) and the account's goals,
     * from the start; and, when the install is attributed, its click's
     * campaign's goal set as a click on that campaign sees it. A goal that is
     * in both keeps the earlier start.
     *
     * @return list<GoalSpec>
     */
    public function specsForInstall(int $userId, int $registrationId, ?int $campaignId): array
    {
        $stmt = $this->conn->prepareWrite(
            "SELECT goal_id, archived_at FROM 202_goals
             WHERE user_id = ? AND ((scope = 'registration' AND scope_id = ?) OR scope = 'account')"
        );
        $this->conn->bind($stmt, 'ii', [$userId, $registrationId]);
        $starts = [];
        $ends = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $starts[(int) $row['goal_id']] = 0;
            $ends[(int) $row['goal_id']] = $row['archived_at'] !== null ? (int) $row['archived_at'] : null;
        }
        if ($campaignId !== null) {
            foreach ($this->campaignSet($userId, $campaignId) as $goalId => [$start, $end]) {
                $starts[$goalId] = isset($starts[$goalId]) ? min($starts[$goalId], $start) : $start;
                $ends[$goalId] = $end;
            }
        }

        return $this->specsWithPrerequisites($userId, $starts, $ends);
    }

    /**
     * The registration's built-in install goal (plan §5.5: `install` is a
     * built-in goal every registration has), created on first use. Its
     * definition is fixed — triggered by the install, reached once, with no
     * value of its own: what an install pays is the campaign's decision
     * (GoalEngine::installPayability()).
     *
     * Idempotent under concurrency: UNIQUE (user_id, scope, scope_id,
     * builtin) lets exactly one INSERT land (ON DUPLICATE KEY, never IGNORE,
     * which would also swallow a value the column refuses), and every caller
     * reads back the one that did.
     */
    public function ensureBuiltinInstallGoal(int $userId, int $registrationId, int $now): int
    {
        $find = function () use ($userId, $registrationId): ?int {
            $stmt = $this->conn->prepareWrite(
                "SELECT goal_id FROM 202_goals WHERE user_id = ? AND scope = 'registration' AND scope_id = ? AND builtin = 'install' LIMIT 1"
            );
            $this->conn->bind($stmt, 'ii', [$userId, $registrationId]);
            $row = $this->conn->fetchOne($stmt);

            return $row !== null ? (int) $row['goal_id'] : null;
        };
        $definition = GoalDefinition::parse(self::BUILTIN_INSTALL_DEFINITION);
        $existing = $find();
        if ($existing !== null) {
            $this->ensureBuiltinInstallVersion($existing, $definition, $now);

            return $existing;
        }
        $stmt = $this->conn->prepareWrite(
            "INSERT INTO 202_goals (user_id, scope, scope_id, name, current_version, builtin, archived_at, created_at, updated_at)
             VALUES (?, 'registration', ?, ?, 1, 'install', NULL, ?, ?)
             ON DUPLICATE KEY UPDATE goal_id = goal_id"
        );
        $this->conn->bind($stmt, 'iisii', [$userId, $registrationId, $definition->name, $now, $now]);
        // Read back, not the insert id: an INSERT that hit the key reports
        // no id of its own, and the connection-level fallback would hand
        // back whatever this connection inserted last.
        $inserted = $this->conn->executeUpdate($stmt) === 1;
        $goalId = $find();
        if ($goalId === null && !$inserted) {
            // Committed after this transaction's snapshot, so what evaluates
            // the install could not read it either: seen when it runs again.
            throw new RetryTransactionException('The install goal of registration ' . $registrationId . ' was created by another install at the same moment. Send it again.');
        }
        if ($goalId === null) {
            throw new GoalEngineException('the built-in install goal of registration ' . $registrationId . ' could not be created', GoalEngineException::INTEGRITY);
        }
        $this->ensureBuiltinInstallVersion($goalId, $definition, $now);

        return $goalId;
    }

    /**
     * The install goal's one version, written when it is missing — on
     * every call, not only by the call that inserted the goal. The two
     * INSERTs are not always one transaction (registration create runs
     * this in autocommit), so a goal row can commit without its version;
     * such a goal evaluates nothing, and every attributed install of the
     * registration would then fail its "an attributed install names its
     * conversion" check, retry after retry. Found missing here, it is
     * repaired by whichever caller comes next. The PRIMARY KEY (goal_id,
     * version) settles two repairers.
     */
    private function ensureBuiltinInstallVersion(int $goalId, GoalDefinition $definition, int $now): void
    {
        $has = $this->conn->prepareWrite('SELECT 1 AS present FROM 202_goal_versions WHERE goal_id = ? AND version = 1 LIMIT 1');
        $this->conn->bind($has, 'i', [$goalId]);
        if ($this->conn->fetchOne($has) !== null) {
            return;
        }
        // Effective from the epoch: the install goal applies to every
        // install of the registration, including one received in the same
        // second the goal was made.
        $version = $this->conn->prepareWrite(
            'INSERT INTO 202_goal_versions (goal_id, version, definition, effective_at, created_at) VALUES (?, 1, ?, 0, ?)
             ON DUPLICATE KEY UPDATE goal_id = goal_id'
        );
        $this->conn->bind($version, 'isi', [$goalId, $definition->toJson(), $now]);
        $this->conn->executeUpdate($version);
    }

    /** 202_goals.builtin of the built-in install goal. */
    public const BUILTIN_INSTALL = 'install';

    /** The built-in install goal's one definition. */
    public const BUILTIN_INSTALL_DEFINITION = [
        'name' => 'install',
        'trigger' => ['install' => true],
        'threshold' => ['count' => 1],
        'repeat' => ['mode' => 'once'],
        'value' => ['type' => 'none'],
    ];

    /**
     * Build specs for a set of goals, pulling in every prerequisite the
     * versions name (same user, same scope by construction), each starting
     * when the earliest goal that needs it starts.
     *
     * @param array<int, int> $starts goal id => starts_at
     * @param array<int, int|null> $ends goal id => ends_at
     * @return list<GoalSpec>
     */
    public function specsWithPrerequisites(int $userId, array $starts, array $ends, bool $forUpdate = false): array
    {
        // Load the goals and, breadth first, every goal their versions name.
        $versions = [];
        $pending = array_keys($starts);
        while ($pending !== []) {
            $load = array_values(array_unique(array_diff($pending, array_keys($versions))));
            $pending = [];
            if ($load === []) {
                break;
            }
            $loaded = $this->versionsOf($userId, $load, $forUpdate);
            foreach ($load as $goalId) {
                // A named prerequisite that does not exist (or is another
                // user's) has no versions and stays out of the set; a goal
                // naming it is disabled as prerequisite_missing.
                $versions[$goalId] = $loaded[$goalId] ?? [];
                foreach ($versions[$goalId] as $row) {
                    foreach (self::afterOf($row['json']) as $prereq) {
                        $pending[] = $prereq;
                    }
                }
            }
        }

        // A prerequisite starts when the earliest goal needing it starts.
        for ($pass = 0, $changed = true; $changed && $pass <= count($versions); $pass++) {
            $changed = false;
            foreach ($versions as $goalId => $rows) {
                if (!isset($starts[$goalId])) {
                    continue;
                }
                foreach ($rows as $row) {
                    foreach (self::afterOf($row['json']) as $prereq) {
                        if (!isset($starts[$prereq]) || $starts[$prereq] > $starts[$goalId]) {
                            $starts[$prereq] = $starts[$goalId];
                            $changed = true;
                        }
                    }
                }
            }
        }

        $specs = [];
        ksort($versions);
        foreach ($versions as $goalId => $rows) {
            if ($rows === []) {
                continue; // absent from the set; a goal naming it is disabled (prerequisite_missing)
            }
            $specs[] = new GoalSpec(
                $goalId,
                array_map(static fn (array $r): array => [
                    'version' => $r['version'],
                    'effective_at' => $r['effective_at'],
                    'definition' => $r['decoded'],
                ], $rows),
                $starts[$goalId] ?? 0,
                $ends[$goalId] ?? $rows[0]['archived_at'],
                $rows[0]['builtin'],
            );
        }

        return $specs;
    }

    /**
     * @param list<int> $goalIds
     * @return array<int, list<array{version: int, effective_at: int, json: string, decoded: mixed, archived_at: int|null, builtin: string|null}>>
     */
    private function versionsOf(int $userId, array $goalIds, bool $forUpdate = false): array
    {
        if ($goalIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($goalIds), '?'));
        $stmt = $this->conn->prepareWrite(
            'SELECT v.goal_id, v.version, v.definition, v.effective_at, g.archived_at, g.builtin
             FROM 202_goal_versions v JOIN 202_goals g ON g.goal_id = v.goal_id
             WHERE g.user_id = ? AND v.goal_id IN (' . $marks . ') ORDER BY v.goal_id, v.version'
             . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $this->conn->bind($stmt, 'i' . str_repeat('i', count($goalIds)), [$userId, ...$goalIds]);
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $json = (string) $row['definition'];
            // Undecodable JSON is handed to the evaluator as-is (a string),
            // which disables that version as invalid_definition instead of
            // failing every goal of the subject.
            $decoded = json_decode($json, true);
            $out[(int) $row['goal_id']][] = [
                'version' => (int) $row['version'],
                'effective_at' => (int) $row['effective_at'],
                'json' => $json,
                'decoded' => $decoded === null && json_last_error() !== JSON_ERROR_NONE ? $json : $decoded,
                'archived_at' => $row['archived_at'] !== null ? (int) $row['archived_at'] : null,
                'builtin' => $row['builtin'] !== null ? (string) $row['builtin'] : null,
            ];
        }

        return $out;
    }

    // ─── Outcomes ───────────────────────────────────────────────────

    /**
     * THE read of 202_goal_outcomes: live rows only (superseded_at IS NULL).
     * The funnel, the report, the per-subject breakdown, the API and the
     * engine's own reconciliation all read through here. Offer attribution
     * needs event details from the same read and only consenting clicks.
     *
     * @param array{goal_id?: int, subject_type?: string, subject_id?: int, goal_ids?: list<int>, offer_window?: array{customer:int, campaign:int, start:int, end:int}} $filters
     * @return list<array<string, mixed>>
     */
    public function liveOutcomes(int $userId, array $filters, int $limit = 1000, int $offset = 0, bool $forUpdate = false): array
    {
        [$clause, $types, $binds] = self::outcomeFilter($userId, $filters);
        $sql = 'SELECT * FROM 202_goal_outcomes WHERE ' . $clause;
        if (isset($filters['offer_window'])) {
            $window = $filters['offer_window'];
            $consent = ConsentRefusal::standsSql('o.subject_id');
            $sql = "SELECT o.outcome_id, o.goal_id, o.goal_version, o.reached_at, o.conversion_id,
                        e.transaction_id, e.name, e.properties, e.revenue, e.revenue_trusted
                    FROM ($sql) o
                    JOIN 202_goal_events e ON e.user_id = o.user_id AND e.subject_type = o.subject_type
                        AND e.subject_id = o.subject_id AND e.event_id = o.event_id
                    JOIN 202_clicks_tracking ct ON ct.click_id = o.subject_id
                    WHERE ct.customer_id = ? AND o.campaign_id = ? AND o.subject_type = 'click'
                        AND o.superseded_by IS NULL AND o.superseded_reason IS NULL
                        AND o.ineligible_reason IS NULL AND e.consent_withheld = 0 AND NOT {$consent}
                        AND o.reached_at BETWEEN ? AND ?";
            $types .= 'iiii';
            array_push($binds, $window['customer'], $window['campaign'], $window['start'], $window['end']);
        }
        $stmt = $this->conn->prepareWrite($sql . ' ORDER BY outcome_id LIMIT ? OFFSET ?' . ($forUpdate ? ' FOR UPDATE' : ''));
        $this->conn->bind($stmt, $types . 'ii', [...$binds, $limit, $offset]);

        return $this->conn->fetchAll($stmt);
    }

    /** @param array{goal_id?: int, subject_type?: string, subject_id?: int, goal_ids?: list<int>} $filters */
    public function countLiveOutcomes(int $userId, array $filters): int
    {
        [$clause, $types, $binds] = self::outcomeFilter($userId, $filters);
        $stmt = $this->conn->prepareWrite('SELECT COUNT(*) AS n FROM 202_goal_outcomes WHERE ' . $clause);
        $this->conn->bind($stmt, $types, $binds);

        return (int) (($this->conn->fetchOne($stmt) ?? [])['n'] ?? 0);
    }

    /**
     * @param array{goal_id?: int, subject_type?: string, subject_id?: int, goal_ids?: list<int>} $filters
     * @return array{0: string, 1: string, 2: list<mixed>}
     */
    private static function outcomeFilter(int $userId, array $filters): array
    {
        $where = ['user_id = ?', 'superseded_at IS NULL'];
        $types = 'i';
        $binds = [$userId];
        if (isset($filters['goal_id'])) {
            $where[] = 'goal_id = ?';
            $types .= 'i';
            $binds[] = $filters['goal_id'];
        }
        if (isset($filters['goal_ids']) && $filters['goal_ids'] !== []) {
            $where[] = 'goal_id IN (' . implode(',', array_fill(0, count($filters['goal_ids']), '?')) . ')';
            $types .= str_repeat('i', count($filters['goal_ids']));
            array_push($binds, ...$filters['goal_ids']);
        }
        if (isset($filters['subject_type'])) {
            $where[] = 'subject_type = ?';
            $types .= 's';
            $binds[] = $filters['subject_type'];
        }
        if (isset($filters['subject_id'])) {
            $where[] = 'subject_id = ?';
            $types .= 'i';
            $binds[] = $filters['subject_id'];
        }

        return [implode(' AND ', $where), $types, $binds];
    }
}
