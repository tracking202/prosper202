<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Database\Connection;
use Prosper202\Identity\IdentityGraph;
use Prosper202\Identity\IdentityKeys;
use Prosper202\Identity\IdentitySignal;
use Prosper202\Identity\SignalType;

/**
 * The click a pixel credits when its request names none but carries the
 * visitor cookie (p202vid): the latest click, in the account, of the person
 * the identity graph says that cookie belongs to. Recorded as
 * MatchMethod::VISITOR_COOKIE, an inference: the person may have bought
 * through another click than their last.
 */
final class LastClickOfVisitor
{
    /** How far back it looks: 30 days, as the same-IP fallback does. */
    public const LOOKBACK = 2592000;

    private function __construct()
    {
    }

    /**
     * Null when the cookie is unknown to the account, was withdrawn
     * (VisitorWithdrawal), joins too many people to say whose it is
     * (quarantined), or its person has no click since $since (a unix time).
     * A click whose latest visit refused consent is
     * not matched: IdentityGraph::withdrawBrowserSignals() marks its browser
     * signals observed_at 0.
     *
     * @param string $visitorId RequestSignals::visitorCookie()'s value
     * @param int|null $campaignId only clicks of this campaign: a sale of one
     *        campaign is not another's, at the other's payout
     */
    public static function find(Connection $conn, #[\SensitiveParameter] string $visitorId, int $userId, int $since, ?int $campaignId = null): ?int
    {
        $signal = null;
        foreach ((new IdentityKeys($conn))->hashesIfAny($userId, new IdentitySignal(SignalType::VISITOR_COOKIE, $visitorId)) as $hash) {
            // Every column, so one is answered before the 1.9.83 upgrade has added withdrawn_at.
            $stmt = $conn->prepareRead('SELECT * FROM 202_identity_signals WHERE user_id = ? AND signal_type = ? AND signal_hash = ?');
            $conn->bind($stmt, 'iss', [$userId, SignalType::VISITOR_COOKIE->value, $hash]);
            $row = $conn->fetchOne($stmt);
            if ($row !== null && ($row['quarantined_at'] !== null || ($row['withdrawn_at'] ?? null) !== null)) {
                return null;
            }
            // The current key's row, when the cookie came back since the key was replaced.
            $signal ??= $row;
        }
        if ($signal === null) {
            return null;
        }
        $keys = (new IdentityGraph($conn))->keysOfPerson($userId, (int) $signal['visitor_key']);
        if ($keys === []) {
            return null;
        }

        $in = implode(',', array_fill(0, count($keys), '?'));
        $stmt = $conn->prepareRead(
            'SELECT c.click_id FROM 202_clicks_visitor AS cv'
            . ' INNER JOIN 202_clicks AS c ON c.click_id = cv.click_id AND c.user_id = cv.user_id'
            . ' WHERE cv.user_id = ? AND cv.visitor_key IN (' . $in . ') AND c.click_time >= ?'
            . ($campaignId !== null ? ' AND c.aff_campaign_id = ?' : '')
            . ' AND ' . LatestVisit::isLatest('c')
            . ' AND NOT EXISTS (SELECT 1 FROM 202_identity_observations AS o WHERE o.click_id = c.click_id'
            . ' AND o.signal_type IN (?, ?) AND o.observed_at = 0)'
            . ' ORDER BY c.click_time DESC, c.click_id DESC LIMIT 1'
        );
        $campaign = $campaignId !== null ? [$campaignId] : [];
        $conn->bind($stmt, 'i' . str_repeat('i', count($keys)) . 'i' . str_repeat('i', count($campaign)) . 'ss', [
            $userId, ...$keys, $since, ...$campaign, SignalType::VISITOR_COOKIE->value, SignalType::LANDING_PAGE->value,
        ]);
        $click = $conn->fetchOne($stmt);

        return $click === null ? null : (int) $click['click_id'];
    }
}
