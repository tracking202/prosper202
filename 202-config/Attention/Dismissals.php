<?php

declare(strict_types=1);

namespace Prosper202\Attention;

use Prosper202\Database\Connection;

/**
 * What an account has dismissed from its attention list, kept in
 * 202_alert_state beside the alerts' own records: one row per campaign (0
 * for the account) and kind, under KIND_PREFIX so no alert run reads it as
 * an incident sent.
 *
 * An alert's row holds the 202_alert_log row dismissed, and hides that alert
 * and the campaign's earlier ones of the kind; the next incident is a new
 * row and is shown. Any other problem has no log row: its dismissal holds
 * the incident it was shown for and lasts STANDING_DAYS, after which it is
 * shown again if it is still there.
 */
final class Dismissals
{
    public const KIND_PREFIX = 'dismissed.';
    public const STANDING_DAYS = 7;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * The items with whether each is dismissed at $now.
     *
     * @param list<AttentionItem> $items of signals other than the alerts, whose own read says
     *        (MysqlAlertStore::recent())
     * @return list<AttentionItem>
     */
    public function mark(array $items, int $userId, int $now): array
    {
        if ($items === []) {
            return [];
        }
        $stmt = $this->conn->prepareRead(
            'SELECT aff_campaign_id, alert_kind, incident_key, alerted_at FROM 202_alert_state'
            . ' WHERE user_id = ? AND alert_kind LIKE ?'
        );
        $this->conn->bind($stmt, 'is', [$userId, self::KIND_PREFIX . '%']);
        $held = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $held[$row['alert_kind'] . ':' . (int) $row['aff_campaign_id']] = [
                (int) $row['incident_key'],
                (int) $row['alerted_at'],
            ];
        }

        return array_map(static function (AttentionItem $item) use ($held, $now): AttentionItem {
            [$incident, $at] = $held[self::KIND_PREFIX . $item->kind . ':' . $item->campaignId] ?? [null, 0];
            $until = $at + self::STANDING_DAYS * 86400;

            return $incident === $item->incident && $now < $until ? $item->dismissed($at, $until) : $item;
        }, $items);
    }

    /**
     * Whether a page leaves the item out. When the dismissals cannot be read
     * the page shows it, logged under $logAs: a problem is not hidden on a
     * failed read.
     */
    public function hidesOnPage(AttentionItem $item, int $userId, int $now, string $logAs): bool
    {
        try {
            return $this->mark([$item], $userId, $now)[0]->dismissedAt !== null;
        } catch (\Throwable $e) {
            error_log($logAs . ': what was dismissed could not be read: ' . get_class($e) . ': ' . $e->getMessage());

            return false;
        }
    }

    /** Dismisses the item as shown; again, a standing problem's days start over. */
    public function dismiss(AttentionItem $item, int $userId, int $now): AttentionItem
    {
        $alert = $item->signal === AttentionSignals::ALERTS;
        // An earlier alert dismissed after a later one does not bring the later one back.
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_alert_state (user_id, aff_campaign_id, alert_kind, incident_key, alerted_at)'
            . ' VALUES (?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE incident_key = '
            . ($alert ? 'GREATEST(incident_key, VALUES(incident_key))' : 'VALUES(incident_key)')
            . ', alerted_at = VALUES(alerted_at)'
        );
        $this->conn->bind($stmt, 'iisii', [$userId, $item->campaignId, self::KIND_PREFIX . $item->kind, $item->incident, $now]);
        $this->conn->executeUpdate($stmt);

        return $item->dismissed($now, $alert ? null : $now + self::STANDING_DAYS * 86400);
    }

    /** Shows the item again; for an alert, with the campaign's other dismissed ones of the kind. */
    public function restore(AttentionItem $item, int $userId): AttentionItem
    {
        $stmt = $this->conn->prepareWrite(
            'DELETE FROM 202_alert_state WHERE user_id = ? AND aff_campaign_id = ? AND alert_kind = ?'
        );
        $this->conn->bind($stmt, 'iis', [$userId, $item->campaignId, self::KIND_PREFIX . $item->kind]);
        $this->conn->executeUpdate($stmt);

        return $item->dismissed(null, null);
    }
}
