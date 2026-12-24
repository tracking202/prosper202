<?php

declare(strict_types=1);

namespace Prosper202\Conversion\PostbackAuth;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\InboundLog\InboundLog;

/**
 * Whether the dated switch from `off` to `token` must wait: for the account's
 * setting, which only URLs naming no saved postback follow, or for one saved
 * postback, by the requests that named it.
 */
final class PostbackSwitchEvidence
{
    private function __construct()
    {
    }

    /**
     * Hold when a postback or pixel of the window lacked verified credentials,
     * or the log cannot show every one of them (InboundLog::
     * completeForAuthSwitch()). A row whose credentials could not be read has
     * an empty classification, and postback_id 0 when that left the postback
     * unread too: it may have been this one, so it holds.
     *
     * @param int|null $postbackId null for the account's setting
     * @param int|null $evidenceFrom since when the log has kept what this reads
     */
    public static function mustHold(Connection $conn, int $userId, ?int $postbackId, int $since, int $now, ?int $evidenceFrom): bool
    {
        if ($evidenceFrom === null) {
            return true;
        }
        $theirs = $postbackId === null
            ? "postback_id IS NULL AND auth NOT IN ('token', 'signed')"
            : "((postback_id = ? AND auth NOT IN ('token', 'signed')) OR (postback_id = 0 AND auth = ''))";
        $stmt = $conn->prepareWrite(
            'SELECT 1 FROM `' . TableRegistry::INBOUND_LOG . '` WHERE user_id = ? AND received_at >= ? AND received_at <= ?'
            . " AND endpoint IN ('" . implode("', '", InboundLog::POSTBACK_ENDPOINTS) . "') AND " . $theirs
            . ' LIMIT 1 LOCK IN SHARE MODE'
        );
        $conn->bind($stmt, $postbackId === null ? 'iii' : 'iiii', [$userId, $since, $now, ...($postbackId === null ? [] : [$postbackId])]);
        if ($conn->fetchOne($stmt) !== null) {
            return true;
        }

        return !InboundLog::completeForAuthSwitch($conn, $userId, $since, $now, $evidenceFrom);
    }
}
