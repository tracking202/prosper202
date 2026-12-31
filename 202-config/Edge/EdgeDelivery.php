<?php

declare(strict_types=1);

namespace Prosper202\Edge;

use Prosper202\Database\Connection;

/**
 * A postback or payment notification an edge answered for the network and
 * then passed on: the network was told it was accepted, so what became of it
 * here is only in this install's inbound log. The edge says so with its key
 * in X-P202-Edge-Key, its own id for the request (the same each time it is
 * sent) in X-P202-Edge-Delivery and when it accepted it, in Unix seconds, in
 * X-P202-Edge-Accepted-At. Without a key that works the headers say nothing.
 */
final class EdgeDelivery
{
    private const ID = '/\A[A-Za-z0-9_-]{1,64}\z/';

    private function __construct(public readonly string $id, public readonly int $acceptedAt)
    {
    }

    /**
     * @param array<array-key, mixed> $server
     * @throws \Throwable when the key could not be looked up
     */
    public static function ofRequest(array $server, Connection $conn, int $now): ?self
    {
        $key = $server['HTTP_X_P202_EDGE_KEY'] ?? null;
        if (!is_string($key) || (new EdgeKeys($conn))->authenticate($key, $now) === null) {
            return null;
        }
        $id = $server['HTTP_X_P202_EDGE_DELIVERY'] ?? null;
        $at = $server['HTTP_X_P202_EDGE_ACCEPTED_AT'] ?? null;
        if (!is_string($id) || preg_match(self::ID, $id) !== 1) {
            error_log('Prosper202 edge: a request it passed on names no delivery (X-P202-Edge-Delivery), so it is logged as any other');

            return null;
        }
        // The edge's clock is a claim: what cannot be one is the time it came.
        $read = is_string($at) && preg_match('/\A[1-9][0-9]{0,9}\z/', $at) === 1 ? (int) $at : $now;

        return new self($id, min($read, $now));
    }

    /**
     * Notes the inbound log's row for this delivery. One sent again moves the
     * note to its latest answer, unless it is recorded by now (an answer that
     * recorded it, or "Record it now"): what a later one says, a duplicate
     * mostly, is then no news. MySQL assigns left to right, so the note stays
     * where it is once settled is 1.
     */
    public function note(Connection $conn, int $inboundId, bool $settled): void
    {
        $stmt = $conn->prepareWrite(
            'INSERT INTO 202_edge_deliveries (delivery_id, inbound_id, accepted_at, settled) VALUES (?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE settled = GREATEST(settled, VALUES(settled), EXISTS ('
                . 'SELECT 1 FROM 202_inbound_log AS l WHERE l.inbound_id = 202_edge_deliveries.inbound_id'
                . ' AND l.replay_done = 1)), inbound_id = IF(settled = 1, inbound_id, VALUES(inbound_id))'
        );
        $conn->bind($stmt, 'siii', [$this->id, $inboundId, $this->acceptedAt, $settled ? 1 : 0]);
        $conn->executeUpdate($stmt);
    }

    /** Drops the notes of rows the inbound log has pruned. */
    public static function prune(Connection $conn): int
    {
        return $conn->executeUpdate($conn->prepareWrite(
            'DELETE FROM 202_edge_deliveries WHERE inbound_id NOT IN (SELECT inbound_id FROM 202_inbound_log)'
        ));
    }
}
