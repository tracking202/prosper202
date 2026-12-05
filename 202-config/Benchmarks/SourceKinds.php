<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

use Prosper202\Benchmarks\Definitions\SourceType;
use Prosper202\Database\Connection;

/**
 * The kind of traffic (SourceType) of each of an account's traffic sources,
 * as the account picked it on the sharing page. Nothing works a kind out
 * from a source's name: a source without a pick has no kind, and a tool's
 * source_type is told only when the picks decide it (largest()).
 */
final class SourceKinds
{
    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * The account's traffic sources, removed ones included (their customers
     * still count), each with its kind or null.
     *
     * @return array<int, array{name: string, removed: bool, kind: ?string}> ppc_network_id => source
     */
    public function of(int $userId): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT pn.ppc_network_id, pn.ppc_network_name, pn.ppc_network_deleted, k.kind
             FROM 202_ppc_networks pn
             LEFT JOIN 202_benchmark_source_kinds k ON k.ppc_network_id = pn.ppc_network_id AND k.user_id = pn.user_id
             WHERE pn.user_id = ?
             ORDER BY pn.ppc_network_deleted, pn.ppc_network_name, pn.ppc_network_id'
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $kind = $row['kind'] === null ? null : (string) $row['kind'];
            if ($kind !== null && !in_array($kind, SourceType::ALL, true)) {
                // A stored kind this version does not know is no kind (never another one).
                $kind = null;
            }
            $out[(int) $row['ppc_network_id']] = [
                'name' => (string) $row['ppc_network_name'],
                'removed' => (int) $row['ppc_network_deleted'] !== 0,
                'kind' => $kind,
            ];
        }

        return $out;
    }

    /**
     * Sets the kinds posted for the account's own traffic sources: a kind,
     * or '' to clear one. An id that is not one of the account's sources, or
     * a kind not in SourceType::ALL, is refused naming it and nothing changes.
     *
     * @param array<int, string> $kinds ppc_network_id => kind or ''
     * @throws ValueRefused
     */
    public function save(int $userId, array $kinds, int $now): void
    {
        foreach ($kinds as $id => $kind) {
            if ($kind !== '' && !in_array($kind, SourceType::ALL, true)) {
                throw new ValueRefused('kinds.' . $id, 'must be one of ' . implode(', ', SourceType::ALL) . ', or empty');
            }
        }
        $this->conn->transaction(function () use ($userId, $kinds, $now): void {
            $own = [];
            $stmt = $this->conn->prepareWrite('SELECT ppc_network_id FROM 202_ppc_networks WHERE user_id = ? FOR UPDATE');
            $this->conn->bind($stmt, 'i', [$userId]);
            foreach ($this->conn->fetchAll($stmt) as $row) {
                $own[(int) $row['ppc_network_id']] = true;
            }
            foreach (array_keys($kinds) as $id) {
                if (!isset($own[$id])) {
                    throw new ValueRefused('kinds.' . $id, 'is not one of this account\'s traffic sources');
                }
            }
            foreach ($kinds as $id => $kind) {
                if ($kind === '') {
                    $stmt = $this->conn->prepareWrite('DELETE FROM 202_benchmark_source_kinds WHERE user_id = ? AND ppc_network_id = ?');
                    $this->conn->bind($stmt, 'ii', [$userId, $id]);
                    $this->conn->executeUpdate($stmt);
                    continue;
                }
                $stmt = $this->conn->prepareWrite(
                    'INSERT INTO 202_benchmark_source_kinds (user_id, ppc_network_id, kind, updated_at) VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE kind = VALUES(kind), updated_at = VALUES(updated_at)'
                );
                $this->conn->bind($stmt, 'iisi', [$userId, $id, $kind, $now]);
                $this->conn->executeUpdate($stmt);
            }
        });
    }

    /**
     * The kind with the most of $counts (traffic source id => customers or
     * spend; 0 is no source), when the picks decide it: with sources left
     * without a pick, the leading kind's total must beat the next kind's by
     * more than all of theirs, which could otherwise change the answer. A tie
     * among picked kinds goes to the kind listed first in SourceType::ALL.
     *
     * @param array<int, int|float> $counts
     * @param array<int, array{name: string, removed: bool, kind: ?string}> $sources of()
     * @return array{kind: ?string, why: ?string} the kind, or null and why it cannot be told
     */
    public static function largest(array $counts, array $sources, string $what): array
    {
        $byKind = array_fill_keys(SourceType::ALL, 0.0);
        $unpicked = 0.0;
        $biggestUnpicked = null;
        foreach ($counts as $id => $count) {
            if ($id === 0 || !($count > 0)) {
                continue;
            }
            $kind = $sources[$id]['kind'] ?? null;
            if ($kind === null) {
                $unpicked += $count;
                if ($biggestUnpicked === null || $count > $counts[$biggestUnpicked]) {
                    $biggestUnpicked = $id;
                }
                continue;
            }
            $byKind[$kind] += $count;
        }
        if (array_sum($byKind) + $unpicked <= 0) {
            return ['kind' => null, 'why' => 'none of the ' . $what . ' in the last 12 months came from a traffic source'];
        }
        $ordered = $byKind;
        arsort($ordered);
        $leader = (string) array_key_first($ordered);
        $leading = $byKind[$leader];
        $next = 0.0;
        foreach ($byKind as $kind => $total) {
            if ($kind !== $leader) {
                $next = max($next, $total);
            }
        }
        // A tie goes to the kind first in SourceType::ALL (arsort keeps no order among equals).
        foreach (SourceType::ALL as $kind) {
            if ($byKind[$kind] === $leading) {
                $leader = $kind;
                break;
            }
        }
        if ($leading > 0 && ($unpicked <= 0 || $leading - $next > $unpicked)) {
            return ['kind' => $leader, 'why' => null];
        }
        $name = $biggestUnpicked === null ? 'a traffic source' : '"' . ($sources[$biggestUnpicked]['name'] ?? ('#' . $biggestUnpicked)) . '"';

        return ['kind' => null, 'why' => 'the kind of traffic of ' . $name . ' is not picked, and it could change which kind most of the '
            . $what . ' came from: pick it under Kinds of traffic'];
    }
}
