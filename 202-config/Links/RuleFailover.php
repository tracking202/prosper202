<?php

declare(strict_types=1);

namespace Prosper202\Links;

use Prosper202\Database\Connection;

/**
 * For an account that asked for it: a redirector's rule is switched off while
 * every link it sends to is down, so its visitors go to the next rule that
 * matches or to the default, and on again once one of them answers. The
 * default has to answer first: with it down too, there is nowhere better.
 *
 * It writes the rule's own on/off switch, which the redirects, the edge and
 * Setup › Redirectors already read, and remembers which rules it switched. A
 * rule its owner switches back on is left on until its links have answered
 * again: they know something this check does not.
 */
final class RuleFailover
{
    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * @param list<WatchedRule> $rules
     * @param array<string, string> $statuses LinkState's by WatchedLink::key(), of the links checked
     * @return array{off: int, on: int}
     */
    public function apply(int $userId, array $rules, array $statuses, int $now): array
    {
        $is = static fn (array $keys, string $status): bool => $keys !== []
            && array_filter($keys, static fn (string $key): bool => ($statuses[$key] ?? null) !== $status) === [];
        $switched = $this->switched($userId);
        $done = ['off' => 0, 'on' => 0];
        // A rule that was removed has nothing to switch back.
        $there = array_fill_keys(array_map(static fn (WatchedRule $rule): int => $rule->id, $rules), true);
        foreach (array_keys(array_diff_key($switched, $there)) as $gone) {
            $this->switchOn($userId, $gone);
        }
        foreach ($rules as $rule) {
            $dead = array_filter($rule->destinations, static fn (array $keys): bool => $is($keys, LinkState::DOWN));
            $answers = array_filter($rule->destinations, static fn (array $keys): bool => $keys === [] || array_filter(
                $keys,
                static fn (string $key): bool => !in_array(
                    $statuses[$key] ?? null,
                    [LinkState::OK, LinkState::UNKNOWN],
                    true
                )
            ) === []);
            if (isset($switched[$rule->id])) {
                if ($answers !== [] || $rule->destinations === []) {
                    $done['on'] += $this->switchOn($userId, $rule->id) ? 1 : 0;
                }
            } elseif (
                $rule->active && $rule->destinations !== [] && count($dead) === count($rule->destinations)
                && $is($rule->default, LinkState::OK)
            ) {
                $done['off'] += $this->switchOff($userId, $rule, $now) ? 1 : 0;
            }
        }

        return $done;
    }

    /**
     * Switch every rule back on for the accounts not in $asked: one that
     * turned this off, or its alerts, keeps no rule switched off by it.
     *
     * @param list<int> $asked
     */
    public function restoreOthers(array $asked): int
    {
        $rows = $this->conn->fetchAll($this->conn->prepareRead('SELECT user_id, rule_id FROM 202_link_rule_switches'));
        $on = 0;
        foreach ($rows as $row) {
            if (!in_array((int) $row['user_id'], $asked, true)) {
                $on += $this->switchOn((int) $row['user_id'], (int) $row['rule_id']) ? 1 : 0;
            }
        }

        return $on;
    }

    private function switchOff(int $userId, WatchedRule $rule, int $now): bool
    {
        return $this->conn->transaction(function () use ($userId, $rule, $now): bool {
            $stmt = $this->conn->prepareWrite('UPDATE 202_rotator_rules AS ru'
                . ' JOIN 202_rotators AS ro ON ro.id = ru.rotator_id AND ro.user_id = ?'
                . ' SET ru.status = 0 WHERE ru.id = ? AND ru.rotator_id = ? AND ru.status = 1');
            $this->conn->bind($stmt, 'iii', [$userId, $rule->id, $rule->redirectorId]);
            if ($this->conn->executeUpdate($stmt) !== 1) {
                return false;
            }
            $stmt = $this->conn->prepareWrite('INSERT INTO 202_link_rule_switches'
                . ' (rule_id, user_id, rotator_id, switched_at) VALUES (?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE switched_at = VALUES(switched_at)');
            $this->conn->bind($stmt, 'iiii', [$rule->id, $userId, $rule->redirectorId, $now]);
            $this->conn->executeUpdate($stmt);

            return true;
        });
    }

    /** Whether the rule was off: its owner may have switched it on already, or removed it. */
    private function switchOn(int $userId, int $ruleId): bool
    {
        return $this->conn->transaction(function () use ($userId, $ruleId): bool {
            $stmt = $this->conn->prepareWrite('UPDATE 202_rotator_rules AS ru'
                . ' JOIN 202_rotators AS ro ON ro.id = ru.rotator_id AND ro.user_id = ?'
                . ' SET ru.status = 1 WHERE ru.id = ? AND ru.status = 0');
            $this->conn->bind($stmt, 'ii', [$userId, $ruleId]);
            $wasOff = $this->conn->executeUpdate($stmt) === 1;
            $stmt = $this->conn->prepareWrite('DELETE FROM 202_link_rule_switches WHERE rule_id = ? AND user_id = ?');
            $this->conn->bind($stmt, 'ii', [$ruleId, $userId]);
            $this->conn->executeUpdate($stmt);

            return $wasOff;
        });
    }

    /** @return array<int, true> by rule id */
    private function switched(int $userId): array
    {
        $stmt = $this->conn->prepareRead('SELECT rule_id FROM 202_link_rule_switches WHERE user_id = ?');
        $this->conn->bind($stmt, 'i', [$userId]);

        return array_fill_keys(
            array_map(static fn (array $row): int => (int) $row['rule_id'], $this->conn->fetchAll($stmt)),
            true
        );
    }
}
