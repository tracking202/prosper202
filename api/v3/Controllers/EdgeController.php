<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ValidationException;
use Api\V3\Support\PageRows;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\QueryInt;
use Prosper202\Database\Connection;
use Prosper202\Edge\EdgeKeys;
use Prosper202\Edge\EdgeLedger;

/**
 * An admin's side of the edge: its key, and what it has sent
 * (/system/edge...). The edge itself calls Api\V3\Edge\EdgeEndpoints.
 */
final class EdgeController
{
    private readonly Connection $conn;

    public function __construct(\mysqli $db, private readonly int $userId)
    {
        $this->conn = new Connection($db);
    }

    /** @return array{data: array<string, mixed>} */
    public function status(): array
    {
        $keys = (new EdgeKeys($this->conn))->working(time());
        $ledger = new EdgeLedger($this->conn);

        return ['data' => [
            'enabled' => $keys !== [],
            'keys' => $keys,
            ...$ledger->totals(),
            'clicks_refused' => $ledger->refusalCount(),
        ]];
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function issueKey(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, [], 'an edge key');
        $now = time();
        $keys = new EdgeKeys($this->conn);
        $key = $keys->issue($this->userId, $now);

        return ['data' => ['key' => $key, 'keys' => $keys->working($now)]];
    }

    /** @return array{data: array{revoked: int}} */
    public function revokeKeys(): array
    {
        return ['data' => ['revoked' => (new EdgeKeys($this->conn))->revokeAll(time())]];
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array{data: list<array<string, mixed>>, truncated: bool, pagination: array{total: int, limit: int, offset: int}}
     */
    public function refusals(array $params): array
    {
        $unknown = array_diff(array_map(strval(...), array_keys($params)), ['limit', 'offset']);
        if ($unknown !== []) {
            throw new ValidationException('Unknown parameter', [
                (string) reset($unknown) => 'is not one of limit, offset',
            ]);
        }
        $limit = QueryInt::param($params, 'limit', 50, 1, 500, 'refusals a page');
        $offset = QueryInt::param($params, 'offset', 0, 0, EdgeLedger::REFUSALS_KEPT, 'refusals to skip');
        $ledger = new EdgeLedger($this->conn);
        [$rows, $truncated] = PageRows::cut($ledger->refusals(PageRows::fetchLimit($limit), $offset), $limit);

        return [
            'data' => $rows,
            'truncated' => $truncated,
            'pagination' => ['total' => $ledger->refusalCount(), 'limit' => $limit, 'offset' => $offset],
        ];
    }
}
