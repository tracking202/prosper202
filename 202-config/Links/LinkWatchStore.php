<?php

declare(strict_types=1);

namespace Prosper202\Links;

use Prosper202\Database\Connection;

/** What the last check of each watched link found (202_link_checks), and the rules RuleFailover switched off (202_link_rule_switches). */
final class LinkWatchStore
{
    private const COLUMNS = 'link_kind, link_id, slot, campaign_id, label, checked_url, link_status, detail,'
        . ' failures, down_since,'
        . ' http_status, routes, new_route, changed_at, change_detail, checked_at, opened_at';

    public function __construct(private readonly Connection $conn)
    {
    }

    /** Whether the upgrade has made the tables, so there is somewhere to record a check. */
    public function isThere(): bool
    {
        return $this->ifThere(function (): array {
            $this->conn->fetchAll($this->conn->prepareRead('SELECT user_id FROM 202_link_checks LIMIT 0'));
            $this->conn->fetchAll($this->conn->prepareRead('SELECT user_id FROM 202_link_rule_switches LIMIT 0'));

            return [['there' => true]];
        }) !== [];
    }

    /**
     * The account's watched links by WatchedLink::key(), as last checked.
     * None before the upgrade has made the table.
     *
     * @return array<string, array{link: WatchedLink, state: LinkState}>
     */
    public function rows(int $userId): array
    {
        $rows = $this->ifThere(function () use ($userId): array {
            $stmt = $this->conn->prepareRead('SELECT ' . self::COLUMNS . ' FROM 202_link_checks WHERE user_id = ?'
                . ' ORDER BY link_kind, link_id, slot');
            $this->conn->bind($stmt, 'i', [$userId]);

            return $this->conn->fetchAll($stmt);
        });
        $found = [];
        foreach ($rows as $row) {
            $link = new WatchedLink(
                (string) $row['link_kind'],
                (int) $row['link_id'],
                (int) $row['slot'],
                (string) $row['checked_url'],
                (string) $row['label'],
                (int) $row['campaign_id']
            );
            $found[$link->key()] = ['link' => $link, 'state' => self::stateOf($row)];
        }

        return $found;
    }

    public function save(int $userId, WatchedLink $link, LinkState $state): void
    {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_link_checks (user_id, ' . self::COLUMNS . ')'
            . ' VALUES (' . implode(', ', array_fill(0, 18, '?')) . ')'
            . ' ON DUPLICATE KEY UPDATE campaign_id = VALUES(campaign_id), label = VALUES(label),'
            . ' checked_url = VALUES(checked_url), link_status = VALUES(link_status), detail = VALUES(detail),'
            . ' failures = VALUES(failures), down_since = VALUES(down_since), http_status = VALUES(http_status),'
            . ' routes = VALUES(routes), new_route = VALUES(new_route), changed_at = VALUES(changed_at),'
            . ' change_detail = VALUES(change_detail), checked_at = VALUES(checked_at), opened_at = VALUES(opened_at)'
        );
        $json = static fn (array $value): string => json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        $this->conn->bind($stmt, 'isiiissssiiissisii', [
            $userId, $link->kind, $link->id, $link->slot, $link->campaignId,
            mb_substr($link->label, 0, 500), $state->url,
            $state->status, $state->detail, $state->failures, $state->downSince, $state->httpStatus,
            $json($state->routes),
            $state->newRoute === null
                ? null
                : $json($state->newRoute), $state->changedAt, $state->change, $state->checkedAt,
            $state->openedAt,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Forget the account's links that are not in $keep: no visitor is sent there now.
     *
     * @param array<string, mixed> $keep by WatchedLink::key()
     */
    public function keepOnly(int $userId, array $keep): void
    {
        foreach (array_diff_key($this->rows($userId), $keep) as $gone) {
            $stmt = $this->conn->prepareWrite(
                'DELETE FROM 202_link_checks WHERE user_id = ? AND link_kind = ? AND link_id = ? AND slot = ?'
            );
            $this->conn->bind($stmt, 'isii', [$userId, $gone['link']->kind, $gone['link']->id, $gone['link']->slot]);
            $this->conn->executeUpdate($stmt);
        }
    }

    /**
     * The account's rules RuleFailover switched off, by rule id.
     *
     * @return array<int, array{rule: string, redirector: string, redirector_id: int, since: int}>
     */
    public function switchedOff(int $userId): array
    {
        $rows = $this->ifThere(function () use ($userId): array {
            $stmt = $this->conn->prepareRead(
                'SELECT sw.rule_id, sw.rotator_id, sw.switched_at, ru.rule_name, ro.name'
                . ' FROM 202_link_rule_switches AS sw'
                . ' JOIN 202_rotators AS ro ON ro.id = sw.rotator_id AND ro.user_id = sw.user_id'
                . ' JOIN 202_rotator_rules AS ru ON ru.id = sw.rule_id AND ru.rotator_id = ro.id'
                . ' WHERE sw.user_id = ? AND COALESCE(ru.status, 0) <> 1 ORDER BY sw.rule_id'
            );
            $this->conn->bind($stmt, 'i', [$userId]);

            return $this->conn->fetchAll($stmt);
        });
        $rules = [];
        foreach ($rows as $row) {
            $rules[(int) $row['rule_id']] = [
                'rule' => (string) $row['rule_name'],
                'redirector' => (string) $row['name'],
                'redirector_id' => (int) $row['rotator_id'],
                'since' => (int) $row['switched_at'],
            ];
        }

        return $rules;
    }

    /** @param array<string, mixed> $row */
    private static function stateOf(array $row): LinkState
    {
        $int = static fn (string $column): ?int => $row[$column] === null ? null : (int) $row[$column];
        $routes = [];
        foreach (self::decoded($row['routes']) as $route) {
            $route = self::routeOf($route);
            if ($route !== null) {
                $routes[] = $route;
            }
        }

        return new LinkState(
            (string) $row['checked_url'],
            (string) $row['link_status'],
            (string) $row['detail'],
            (int) $row['failures'],
            $int('down_since'),
            $int('http_status'),
            $routes,
            self::routeOf(self::decoded($row['new_route'])),
            $int('changed_at'),
            (string) $row['change_detail'],
            (int) $row['checked_at'],
            (int) $row['opened_at']
        );
    }

    /** @return array<array-key, mixed> a stored list; none when it cannot be read, which starts the link's routes over */
    private static function decoded(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }
        $value = json_decode($json, true, 8);
        if (!is_array($value)) {
            error_log('Link checks: a link\'s stored route could not be read, so it is learned again');

            return [];
        }

        return $value;
    }

    /** @return ?array{hosts: list<string>, kept: ?bool} */
    private static function routeOf(mixed $value): ?array
    {
        if (!is_array($value) || !is_array($value['hosts'] ?? null)) {
            return null;
        }

        return [
            'hosts' => array_values(array_filter($value['hosts'], is_string(...))),
            'kept' => is_bool($value['kept'] ?? null) ? $value['kept'] : null,
        ];
    }

    /**
     * @param callable(): list<array<string, mixed>> $read
     * @return list<array<string, mixed>>
     */
    private function ifThere(callable $read): array
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            if (Connection::isMysqlError($e, 1146, 'doesn\'t exist')) {
                return [];
            }
            throw $e;
        }
    }
}
