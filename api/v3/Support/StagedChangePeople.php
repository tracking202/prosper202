<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Prosper202\Conversion\Ledger\SourceRef;
use Prosper202\Database\Connection;
use Prosper202\User\ApiKeyStore;

/**
 * Who a staged change's record names: the user it was proposed for and the
 * key that proposed it, and who decided it.
 *
 * A key's label is its owner's words (an AI connection's, the app's own
 * name for itself), so it is shown as text and vouches for nothing.
 */
final class StagedChangePeople
{
    public function __construct(private readonly \mysqli $db)
    {
    }

    /**
     * @param array<string, mixed> $change the stored change
     * @return array{user_id: int, user_name: ?string, by: 'api_key'|'ai_connection'|'removed_key'|'session', key_label: ?string, key: ?string}
     */
    public function proposer(array $change): array
    {
        $userId = (int) ($change['created_by'] ?? 0);
        $who = ['user_id' => $userId, 'user_name' => $this->userName($userId), 'by' => 'session', 'key_label' => null, 'key' => null];
        $ref = SourceRef::parse((string) ($change['staged_by_key_ref'] ?? ''));
        if ($ref === null) {
            return $who;
        }
        foreach ($this->keysOf($userId) as $row) {
            if (($ref['digest'] ?? null) === SourceRef::hashDigest(ApiKeyStore::ref($row))) {
                $label = isset($row['label']) && $row['label'] !== '' ? (string) $row['label'] : null;

                return [
                    'by' => AiConnect::isConnectionLabel($label) ? 'ai_connection' : 'api_key',
                    'key_label' => $label,
                    'key' => ApiKeyStore::masked(ApiKeyStore::prefixOf($row)),
                ] + $who;
            }
        }

        return ['by' => 'removed_key'] + $who;
    }

    /**
     * @param array<string, mixed> $change the stored change
     * @return array{user_id: int, user_name: ?string}|null
     */
    public function decider(array $change): ?array
    {
        $userId = (int) ($change['applied_by'] ?? $change['discarded_by'] ?? 0);

        return $userId < 1 ? null : ['user_id' => $userId, 'user_name' => $this->userName($userId)];
    }

    private function userName(int $userId): ?string
    {
        $conn = new Connection($this->db);
        $stmt = $conn->prepareRead('SELECT user_name FROM 202_users WHERE user_id = ? LIMIT 1');
        $conn->bind($stmt, 'i', [$userId]);
        $row = $conn->fetchOne($stmt);

        return $row === null ? null : (string) $row['user_name'];
    }

    /** @return list<array<string, mixed>> */
    private function keysOf(int $userId): array
    {
        $conn = new Connection($this->db);
        $label = \Api\V3\Auth::apiKeyLabelColumnExists($this->db) ? ', label' : '';
        $stmt = $conn->prepareRead('SELECT ' . ApiKeyStore::columns($this->db) . $label . ' FROM 202_api_keys WHERE user_id = ?');
        $conn->bind($stmt, 'i', [$userId]);

        return $conn->fetchAll($stmt);
    }
}
