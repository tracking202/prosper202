<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PayloadKeys;
use Prosper202\Conversion\Ledger\PayoutMode;
use Prosper202\Database\Connection;
use Prosper202\Goals\GoalDefinition;
use Prosper202\Goals\GoalEngineException;
use Prosper202\Goals\GoalScope;
use Prosper202\Goals\InvalidGoalDefinition;
use Prosper202\Goals\MysqlGoalRepository;
use Prosper202\Goals\TrackingJourney;
use Prosper202\Goals\WebEvents;
use Prosper202\Identity\RequestSignals;

/** A campaign's web goals, in dependency order. Preview never allocates a real ID. */
final class TrackingPlanController
{
    private readonly Connection $conn;
    private readonly MysqlGoalRepository $repo;

    public function __construct(\mysqli $db, private readonly int $userId)
    {
        $this->conn = new Connection($db);
        $this->repo = new MysqlGoalRepository($this->conn);
    }

    public function run(array $body, bool $apply): array
    {
        PayloadKeys::refuseUnknown($body, $apply ? ['plan', 'approval'] : ['plan'], 'a tracking plan request');
        $plan = $body['plan'] ?? null;
        if (!is_array($plan) || ($plan['version'] ?? null) !== 1 || !is_int($plan['campaign_id'] ?? null)
            || $plan['campaign_id'] < 1 || !is_array($plan['steps'] ?? null) || !array_is_list($plan['steps'])
            || !$plan['steps'] || count($plan['steps']) > 50) {
            throw new ValidationException('Give version 1, a campaign_id and a list of 1 to 50 named steps.');
        }
        PayloadKeys::refuseUnknown($plan, ['version', 'campaign_id', 'steps', 'journeys'], 'a website plan');
        // json_decode accepts exponents outside PHP's floating-point range.
        // Refuse those before compiling definitions or hashing an approval.
        array_walk_recursive($plan, static function (mixed $value): void {
            if (is_float($value) && !is_finite($value)) {
                throw new ValidationException('Use finite numbers in the tracking plan, including samples and test events.');
            }
        });
        $approval = $body['approval'] ?? null;
        if ($apply && (!is_string($approval) || !preg_match('/^[a-f0-9]{64}$/D', $approval))) {
            throw new ValidationException('Apply needs the approval from a preview of the same plan.');
        }
        try {
            $steps = self::order($plan['steps']);
            return ['data' => $this->conn->transaction(function () use ($plan, $steps, $approval, $apply): array {
                $campaign = $plan['campaign_id'];
                $lock = $apply ? ' FOR UPDATE' : '';
                $stmt = $this->conn->prepareWrite('SELECT aff_campaign_id, aff_campaign_payout, identity_signals, payout_mode FROM 202_aff_campaigns
                    WHERE user_id = ? AND aff_campaign_id = ? AND aff_campaign_deleted = 0' . $lock);
                $this->conn->bind($stmt, 'ii', [$this->userId, $campaign]);
                $campaignRow = $this->conn->fetchOne($stmt);
                if ($campaignRow === null) {
                    throw new ValidationException('Choose a campaign in this account.');
                }
                $mode = PayoutMode::fromStored($campaignRow['payout_mode']);
                $capture = RequestSignals::campaignAllows($campaignRow['identity_signals'] ?? '0');
                $this->assertDistinctNames(array_keys($steps));
                $current = $this->current($campaign, $steps, $lock);
                $retained = $this->retained($campaign, $current, $steps, $apply);
                $draft = $this->compile($steps, $current, $retained);
                $installs = $this->installPayout(
                    $campaign, (string) $campaignRow['aff_campaign_payout'], $draft['goals'], $lock
                );
                // Adding even a tracked goal switches event-bearing pixels
                // and postbacks from the legacy conversion path to goals.
                $chosen = (new WebEvents($this->conn))->campaignChoseGoals($this->userId, $campaign, time());
                $routing = [
                    'changes' => !$chosen,
                    'warning' => $chosen ? null : 'After the first goal, unmatched pixel and postback events '
                        . 'stop recording plain conversions. Include goals for every event that should still pay.',
                ];
                // Match event fingerprints, which distinguish 3 from 3.0.
                $digest = hash('sha256', json_encode(
                    [$this->userId, self::canonical($plan), $current, $retained, $installs, $routing, $capture, $mode->value],
                    JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION
                ));
                $this->checkAttachments($campaign, $draft['goals'], $lock);
                if ($apply && $draft['changes'] && !hash_equals($digest, $approval)) {
                    throw new ConflictException('The plan or saved goals changed. Review a fresh preview.');
                }
                $test = TrackingJourney::evaluate($draft['goals'], $plan['journeys'] ?? [], $retained, $capture, $mode);
                if ($apply && !$test['passed']) {
                    throw new ConflictException('A test journey failed. Check event IDs, payout limits and expected conversion counts in the preview.');
                }
                if ($apply && $draft['changes']) {
                    $this->save($campaign, $steps, $draft['goals']);
                    $resolved = $this->compile($steps, $this->current($campaign, $steps, $lock), $retained);
                    if ($resolved['changes']) {
                        throw new ConflictException('Could not verify all applied goals.');
                    }
                    foreach ($draft['goals'] as $name => &$goal) {
                        $goal['goal_id'] = $resolved['goals'][$name]['goal_id'];
                    }
                    unset($goal);
                    $test = TrackingJourney::evaluate($resolved['goals'], $plan['journeys'] ?? [], $retained, $capture, $mode);
                    if (!$test['passed']) {
                        throw new ConflictException('The saved goals failed the journey. Review a fresh preview.');
                    }
                }
                return [
                    'version' => 1, 'campaign_id' => $campaign, 'applied' => $apply, 'changes' => $draft['changes'],
                    'payout_mode' => $mode->value,
                    'legacy_event_routing' => $routing,
                    'unlisted_install_payout' => $installs,
                    'approval' => $apply ? null : $digest, 'steps' => array_values(array_map(
                        static function (array $row): array {
                            unset($row['definition'], $row['sample'], $row['sample_revenue'], $row['evaluation_id']);
                            return $row;
                        },
                        $draft['goals']
                    )),
                ] + $test;
            })];
        } catch (InvalidGoalDefinition $e) {
            throw new ValidationException($e->getMessage(), $e->errors());
        } catch (GoalEngineException $e) {
            if ($e->reason === GoalEngineException::CONFLICT) {
                throw new ConflictException('Goal names changed or collide. Preview again with distinct names.');
            }
            throw $e;
        }
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        return array_map(self::canonical(...), $value);
    }

    private static function order(array $steps): array
    {
        $pending = $ordered = [];
        foreach ($steps as $step) {
            if (!is_array($step) || in_array(null, array_intersect_key($step, array_flip(['conversion', 'after', 'sample', 'sample_revenue'])), true)
                || !is_string($step['name'] ?? null) || !is_array($step['trigger'] ?? null)
                || !isset($step['trigger']['event']) || !is_bool($step['conversion'] ?? false)
                || !is_array($step['after'] ?? []) || !array_is_list($step['after'] ?? [])) {
                throw new ValidationException('Each step needs a name, an event trigger and optional named prerequisites.');
            }
            $name = $step['name'];
            if ($name === '' || trim($name) !== $name || is_numeric($name) || isset($pending[$name])) {
                throw new ValidationException('Use unique step names, without surrounding whitespace or numeric-only names.');
            }
            $pending[$name] = $step;
        }
        while ($pending) {
            $count = count($pending);
            foreach ($pending as $name => $step) {
                foreach ($step['after'] ?? [] as $dep) {
                    if (!is_string($dep) || !isset($ordered[$dep])) {
                        continue 2;
                    }
                }
                $ordered[$name] = $step;
                unset($pending[$name]);
            }
            if (count($pending) === $count) {
                throw new ValidationException('Missing or circular prerequisites for ' . implode(', ', array_keys($pending)));
            }
        }
        return $ordered;
    }

    /** Compare names with the same collation as the 202_goals live_name unique index. */
    private function assertDistinctNames(array $names): void
    {
        $select = 'SELECT CONVERT(? USING utf8mb4) COLLATE utf8mb4_general_ci AS name';
        $rows = implode(' UNION ALL ', array_fill(0, count($names), $select));
        $stmt = $this->conn->prepareWrite("SELECT COUNT(DISTINCT name) AS names FROM ($rows) requested");
        $this->conn->bind($stmt, str_repeat('s', count($names)), $names);
        $count = $this->conn->fetchOne($stmt)['names'] ?? 0;
        if ((int) $count !== count($names)) {
            throw new ValidationException('Use unique step names. The database treats some spellings as the same name.');
        }
    }

    private function current(int $campaign, array $steps, string $lock): array
    {
        $rows = [];
        foreach ($steps as $name => $_) {
            $stmt = $this->conn->prepareWrite("SELECT g.goal_id, g.name, g.current_version, v.definition,
                t.payable, t.payout, t.notify_traffic_source FROM 202_goals g
                JOIN 202_goal_versions v ON v.goal_id = g.goal_id AND v.version = g.current_version
                LEFT JOIN 202_campaign_goals t ON t.goal_id = g.goal_id AND t.user_id = g.user_id AND t.campaign_id = g.scope_id
                WHERE g.user_id = ? AND g.scope = 'campaign' AND g.scope_id = ? AND g.live_name = ?" . $lock);
            $this->conn->bind($stmt, 'iis', [$this->userId, $campaign, $name]);
            $row = $this->conn->fetchOne($stmt);
            if ($row !== null) {
                if ($name !== $row['name']) {
                    throw new ConflictException('Match the exact spelling of existing goal ' . $row['name']);
                }
                $rows[$name] = $row;
            }
        }
        return $rows;
    }

    /**
     * A new version also applies to every other campaign using this goal.
     * Only the owning campaign is covered by the plan. On apply the goal
     * rows are already locked, and we must read the latest attachments.
     */
    private function checkAttachments(int $campaign, array $goals, string $lock): void
    {
        $edits = [];
        foreach ($goals as $goal) {
            if ($goal['action'] === 'update') {
                $edits[$goal['goal_id']] = $goal['name'];
            }
        }
        if ($edits === []) {
            return;
        }

        // Prerequisites have the same owner. Start at every attached goal
        // owned by this campaign, including tracking-only attachments.
        $stmt = $this->conn->prepareWrite(
            "SELECT g.goal_id FROM 202_goals g
             JOIN 202_campaign_goals t ON t.user_id = g.user_id AND t.goal_id = g.goal_id
             WHERE g.user_id = ? AND g.scope = 'campaign' AND g.scope_id = ? AND t.campaign_id <> ?" . $lock
        );
        $this->conn->bind($stmt, 'iii', [$this->userId, $campaign, $campaign]);
        $pending = array_column($this->conn->fetchAll($stmt), 'goal_id');
        $seen = [];
        while ($pending !== []) {
            $ids = array_values(array_unique(array_diff($pending, array_keys($seen))));
            if ($ids === []) {
                break;
            }
            foreach ($ids as $id) {
                if (isset($edits[$id])) {
                    throw new ConflictException(
                        $edits[$id] . ' is used by another campaign. Use a new goal name for this plan.'
                    );
                }
                $seen[$id] = true;
            }
            // Follow all versions like specsWithPrerequisites(), with current
            // locking reads on apply, even if an earlier preview saw no link.
            $pending = [];
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->conn->prepareWrite(
                "SELECT v.definition FROM 202_goals g JOIN 202_goal_versions v ON v.goal_id = g.goal_id
                 WHERE g.user_id = ? AND g.goal_id IN ($marks)" . $lock
            );
            $this->conn->bind($stmt, 'i' . str_repeat('i', count($ids)), [$this->userId, ...$ids]);
            foreach ($this->conn->fetchAll($stmt) as $row) {
                foreach (MysqlGoalRepository::afterOf($row['definition']) as $parent) {
                    $pending[$parent] = $parent;
                }
            }
        }
    }

    /** Unlisted built-in install goals receive the default only while the campaign has no payable goals. */
    private function installPayout(int $campaign, string $default, array $goals, string $lock): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT goal_id FROM 202_campaign_goals WHERE user_id = ? AND campaign_id = ? AND payable = 1' . $lock
        );
        $this->conn->bind($stmt, 'ii', [$this->userId, $campaign]);
        $paying = array_fill_keys(array_column($this->conn->fetchAll($stmt), 'goal_id'), true);
        $before = $paying === [];
        foreach ($goals as $goal) {
            if ($goal['conversion']) {
                $paying[$goal['goal_id'] ?? 'new'] = true;
            } elseif ($goal['goal_id'] !== null) {
                unset($paying[$goal['goal_id']]);
            }
        }
        $after = $paying === [];
        return [
            'before' => $before, 'after' => $after, 'campaign_default' => $default,
            'warning' => $before === $after ? null : ($before
                ? 'App installs without their own payable goal will stop earning the campaign default.'
                : 'App installs without their own payable goal will start earning the campaign default.'),
        ];
    }

    private static function definition(array $step, array $ids): GoalDefinition
    {
        $conversion = $step['conversion'] ?? false;
        unset($step['conversion'], $step['sample'], $step['sample_revenue']);
        $step['after'] = array_map(static fn(string $name): int => $ids[$name], $step['after'] ?? []);
        if ($conversion) {
            $step['trigger']['server_only'] = true;
            $step['value'] ??= ['type' => 'fixed', 'amount' => 0];
        }
        $def = GoalDefinition::parse($step);
        if ($def->withinFrom === 'install') {
            throw new InvalidGoalDefinition([$def->name . '.within.from' => 'use click for a website goal, which has no install time']);
        }
        if (strlen($def->toJson()) > GoalDefinition::MAX_JSON_BYTES || ($conversion && $def->valueType === 'none')) {
            throw new ValidationException('Check the definition size and conversion value for ' . $def->name);
        }
        return $def;
    }

    /**
     * Model a new visit after publication. Pin the effective definitions and terms of
     * all untouched goals, including shared goals and their transitive prerequisites.
     * The journey clock is relative, so the active version starts at simulated time zero.
     */
    private function retained(int $campaign, array $current, array $steps, bool $apply): array
    {
        $named = array_column($current, 'name', 'goal_id');
        $specs = $this->repo->specsForCampaign($this->userId, $campaign, false, $apply);
        $terms = $this->repo->campaignTerms($campaign, $this->userId, $apply);
        $now = time();
        $retained = [];
        foreach ($specs as $spec) {
            $id = $spec->goalId;
            if (isset($named[$id])) {
                // Payout terms are keyed by goal, not version. A late event
                // can still unlock a browser outcome from any earlier version.
                $name = $named[$id];
                $changesPayout = !isset($terms[$id]) || $terms[$id]['payout'] !== null;
                if ($changesPayout && ($steps[$name]['conversion'] ?? false)) {
                    foreach ($spec->versions as $version) {
                        if (($version['definition']['trigger']['server_only'] ?? false) !== true) {
                            throw new ConflictException(
                                $name . ' has a browser-capable version. Use a new goal name for the paid step '
                                . 'so a late event cannot make an old browser action payable.'
                            );
                        }
                    }
                }
                continue;
            }
            $active = $spec->startsAt <= $now && ($spec->endsAt === null || $spec->endsAt > $now);
            $versions = [];
            foreach ($spec->versions as $version) {
                if ($active && $version['effective_at'] <= $now) {
                    $version['effective_at'] = 0;
                    $versions = [$version];
                }
            }
            // Keep inactive prerequisites present but unable to produce outcomes.
            $retained[$id] = ['versions' => $versions, 'term' => $terms[$id] ?? null];
        }
        return $retained;
    }

    private function compile(array $steps, array $current, array $retained): array
    {
        $ids = $goals = [];
        $changes = 0;
        $next = max([0, ...array_keys($retained), ...array_map('intval', array_values(array_column($current, 'goal_id')))]);
        foreach ($steps as $name => $step) {
            $row = $current[$name] ?? null;
            $id = $row === null ? null : (int) $row['goal_id'];
            $ids[$name] = $id ?? ++$next;
            $def = self::definition($step, $ids);
            $conversion = $step['conversion'] ?? false;
            $version = (int) ($row['current_version'] ?? 0);
            $changed = $row === null || $row['definition'] !== $def->toJson();
            $terms = $row !== null && ((bool) $row['payable'] !== $conversion
                || ($conversion && ($row['payout'] !== null || (bool) $row['notify_traffic_source'])));
            $action = $row === null ? 'create' : ($changed || $terms ? 'update' : 'unchanged');
            $changes += (int) ($action !== 'unchanged');
            $goals[$name] = [
                'name' => $name, 'goal_id' => $id, 'action' => $action, 'version' => $version + (int) $changed,
                'conversion' => $conversion, 'after' => $step['after'] ?? [], 'definition' => $def,
                'sample' => $step['sample'] ?? [], 'sample_revenue' => $step['sample_revenue'] ?? null,
                'evaluation_id' => $ids[$name],
                'changes_terms' => $terms, 'previous' => $action === 'update' ? [
                    'definition' => json_decode($row['definition'], true, 512, JSON_THROW_ON_ERROR),
                    'conversion' => (bool) $row['payable'], 'payout' => $row['payout'], 'notify' => (bool) $row['notify_traffic_source'],
                ] : null,
            ];
        }
        return ['goals' => $goals, 'changes' => $changes];
    }

    private function save(int $campaign, array $steps, array $goals): void
    {
        $ids = [];
        $now = time();
        foreach ($goals as $name => $goal) {
            $def = self::definition($steps[$name], $ids);
            $id = $goal['goal_id'];
            if ($id === null) {
                $id = $this->repo->create($this->userId, GoalScope::CAMPAIGN, $campaign, $def, $now);
            } elseif ($goal['action'] === 'update') {
                $this->repo->addVersion($this->userId, $id, $def, $now);
            }
            $ids[$name] = $id;
            if ($goal['changes_terms'] || ($goal['action'] === 'create' && $goal['conversion'])) {
                $this->repo->attach($this->userId, $campaign, $id, null, false, $now, $goal['conversion']);
            }
        }
    }
}
