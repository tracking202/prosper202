<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Database\Connection;
use Prosper202\Identity\ConsentRefusal;

/**
 * "This visitor's last click": the fallback a pixel or redirect uses when the
 * request names no click (no subid, no cookie), found by the address the
 * click was stored under.
 *
 * Callers pass p202StoredVisitorIp(): the address the click path stores
 * (VisitorIp, masked under privacy), so the lookup compares like with like.
 * The five copies of this query (off.php, px.php, gpx.php, upx.php, rtr.php's
 * ?lpr=) each matched `202_ips.ip_address` against REMOTE_ADDR — or, in
 * rtr.php, the unmasked visitor address — so behind a CDN or load balancer
 * the pixel looked for the proxy's address, which no click is stored under,
 * and never found the click it fired for; under privacy it looked for an
 * unmasked address among masked rows. And 202_ips.ip_address holds an IPv6
 * click's 202_ips_v6 row id, not its address, so no IPv6 visitor ever
 * matched. The address is resolved the way findOrCreateIp() stores it.
 *
 * A masked address names a /24 (a /48 for IPv6), not a visitor: an office,
 * a carrier's block. Under privacy the click path sets no cookie, so every
 * pixel there reaches this fallback, and "the latest click from the /24"
 * credited a sale, its campaign and its keyword to whichever neighbour
 * clicked last. Before the lookup compared like with like it found nothing
 * under privacy at all. Now a masked address answers only when one click in
 * the window matches it, which no neighbour can share; two or more are
 * nobody's to choose between, and the miss is logged (CLAUDE.md #17, #30).
 * The conversion pixels no longer ask for a visitor held back
 * (p202SameIpFallbackClick()); off.php and rtr.php still do.
 *
 * Nor is one answered at an address the account's visitor refused from since
 * $since (ConsentRefusal::standsAtAddress()): whoever asks may be that visitor.
 *
 * A pixel that names a campaign ($campaignId) is answered only with a click
 * whose latest visit, which the conversion credits, is on that campaign: a
 * sale of one campaign is not another's, at the other's payout.
 */
final class LastClickFromAddress
{
    private function __construct()
    {
    }

    /**
     * The visitor's most recent click for $userId since $since (a unix time),
     * or null when there is none or a visitor there refused: the one visited
     * last, whatever its id (an edge click's is above every id the install
     * allocates). $masked says
     * $address is a masked one (p202StoredVisitorIp() under privacy: pass
     * p202AddressMasked()); then a click is answered only when it is the one click in the window. Its
     * ppc_account_id is its first visit's (FirstVisit), the traffic source a
     * re-click keeps (rows written before it did carry the link's), even when
     * that visit is before $since.
     *
     * @return array{click_id: int, ppc_account_id: int, click_id_public: string, keyword_id: int}|null
     */
    public static function find(Connection $conn, string $address, int $userId, int $since, bool $masked, ?int $campaignId = null): ?array
    {
        $ipIds = StoredAddressIds::of($conn, $address);
        if ($ipIds === []) {
            return null;
        }

        $rows = self::latest($conn, $ipIds, $userId, $since, $campaignId);
        // Asked after the click is chosen, so a refusal stored meanwhile is seen.
        if ($rows === [] || ConsentRefusal::standsAtAddress($conn, $address, $userId, $since)) {
            return null;
        }
        if ($masked && count($rows) > 1) {
            error_log('p202 last click by address: more than one of account ' . $userId
                . '\'s clicks since ' . $since . ' is from the masked address ' . $address
                . '; it names a block, not a visitor, so no click is credited');

            return null;
        }
        $row = $rows[0];
        $clickId = (int) $row['click_id'];
        $first = $conn->prepareRead(
            'SELECT fv.ppc_account_id FROM ' . FirstVisit::of('?') . ' AS fv WHERE fv.user_id = ?'
        );
        $conn->bind($first, 'ii', [$clickId, $userId]);
        $firstVisit = $conn->fetchOne($first);
        if ($firstVisit === null) {
            // Gone since the read above, or its first row is another account's.
            return null;
        }

        return [
            'click_id' => $clickId,
            'ppc_account_id' => (int) ($firstVisit['ppc_account_id'] ?? 0),
            'click_id_public' => (string) ($row['click_id_public'] ?? ''),
            'keyword_id' => (int) ($row['keyword_id'] ?? 0),
        ];
    }

    /**
     * The two latest clicks from the addresses, at most.
     *
     * @param non-empty-list<int> $ipIds
     * @return list<array<string, mixed>>
     */
    private static function latest(Connection $conn, array $ipIds, int $userId, int $since, ?int $campaignId): array
    {
        $read = static function (string $ofCampaign) use ($conn, $ipIds, $userId, $since, $campaignId): array {
            $values = [$userId, ...$ipIds, $since, ...($campaignId !== null ? [$campaignId] : [])];
            $stmt = $conn->prepareRead(
                // A re-click gives a click another 202_clicks row: one click, not two.
                'SELECT c.click_id, MAX(a.keyword_id) AS keyword_id, MAX(r.click_id_public) AS click_id_public'
                . ' FROM 202_clicks_advance AS a'
                . ' INNER JOIN 202_clicks AS c ON (c.click_id = a.click_id AND c.user_id = ?)'
                . ' LEFT JOIN 202_clicks_record AS r ON (r.click_id = c.click_id)'
                . ' WHERE a.ip_id IN (' . implode(',', array_fill(0, count($ipIds), '?')) . ')'
                . ' AND c.click_time >= ?' . $ofCampaign
                . ' GROUP BY c.click_id ORDER BY MAX(c.click_time) DESC, c.click_id DESC LIMIT 2'
            );
            $conn->bind($stmt, str_repeat('i', count($values)), $values);

            return $conn->fetchAll($stmt);
        };
        if ($campaignId === null) {
            return $read('');
        }
        try {
            return $read(' AND c.aff_campaign_id = ? AND ' . LatestVisit::isLatest('c'));
        } catch (\Throwable $e) {
            if (!LatestVisit::tableMissing($e)) {
                throw $e;
            }

            return $read(' AND c.aff_campaign_id = ?');
        }
    }
}
