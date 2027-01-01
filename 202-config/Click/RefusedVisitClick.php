<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Database\Connection;
use Prosper202\Http\ClickCookie;
use Prosper202\Identity\ConsentRefusal;

/**
 * The click a request that refuses leaves on: one its browser's cookies name
 * and whose own refusal is stored (the refused pageview's), so that a sale
 * credited to it is withheld. A click no request of refused is an earlier
 * visit's, and is not used: its sale would be sent on with nothing withheld.
 */
final class RefusedVisitClick
{
    private function __construct()
    {
    }

    /**
     * The first click of $userId's, on $campaignId where one is given, that
     * refused: by the outbound cookie $page set, the pci cookie, the
     * campaign's click cookie, then the last click's. The page's own cookies
     * go first: the click cookies are the ones an earlier visit leaves.
     * $landingPageId's click by its outbound cookie counts on any campaign:
     * the page's may have been changed since the view.
     * Unlike ConsentRefusal::stands(), a read that fails is no refusal here,
     * logged: the click is then not used.
     *
     * @param array<string, mixed> $cookies normally $_COOKIE
     * @param string|null $page the landing page's public id, as the link sent it
     * @return array{click_id: int, public_id: int|null}|null public_id when a cookie named the click by it
     */
    public static function find(
        Connection $conn,
        array $cookies,
        int $userId,
        ?int $campaignId = null,
        ?string $page = null,
        ?int $landingPageId = null
    ): ?array {
        try {
            $publicIds = [
                [$page === null ? null : self::outboundPublicId(ClickCookie::outboundOf($cookies, $page)), $landingPageId],
                [PublicId::parse(ClickCookie::value($cookies, 'tracking202pci')), null],
            ];
            foreach ($publicIds as [$publicId, $ofPage]) {
                if ($publicId === null) {
                    continue;
                }
                // On the write handle: the page's click may be seconds old.
                $stmt = $conn->prepareWrite('SELECT click_id FROM 202_clicks_record WHERE click_id_public = ? LIMIT 1');
                $conn->bind($stmt, 'i', [$publicId]);
                $clickId = (int) ($conn->fetchOne($stmt)['click_id'] ?? 0);
                if (self::refusedClick($conn, $clickId, $userId, $campaignId, $ofPage)) {
                    return ['click_id' => $clickId, 'public_id' => $publicId];
                }
            }
            foreach ([$campaignId === null ? null : 'tracking202subid_a_' . $campaignId, 'tracking202subid'] as $name) {
                $clickId = $name === null ? null : ClickId::parse(ClickCookie::value($cookies, $name));
                if ($clickId !== null && self::refusedClick($conn, $clickId, $userId, $campaignId)) {
                    return ['click_id' => $clickId, 'public_id' => null];
                }
            }
        } catch (\Throwable $e) {
            error_log('p202 consent: whether the click a refusing visitor\'s cookie names was refused could not be read ('
                . $e->getMessage() . '); it is not used');
        }

        return null;
    }

    /** The click's public id in an outbound cookie's URL (pci.php?pci=), null for any other URL. */
    public static function outboundPublicId(?string $url): ?int
    {
        if ($url === null || preg_match('~/tracking202/redirect/pci\.php\?([^#]*)$~D', $url, $m) !== 1) {
            return null;
        }
        parse_str($m[1], $query);

        return PublicId::parse($query['pci'] ?? null);
    }

    private static function refusedClick(
        Connection $conn,
        int $clickId,
        int $userId,
        ?int $campaignId,
        ?int $landingPageId = null
    ): bool {
        if ($clickId <= 0) {
            return false;
        }
        $stmt = $conn->prepareWrite(
            'SELECT c.aff_campaign_id, c.landing_page_id FROM ' . LatestVisit::of('?') . ' AS c WHERE c.user_id = ? AND '
            . ConsentRefusal::standsSql('c.click_id')
        );
        $conn->bind($stmt, 'ii', [$clickId, $userId]);
        $click = $conn->fetchOne($stmt);

        return $click !== null && ($campaignId === null || (int) $click['aff_campaign_id'] === $campaignId
            || ($landingPageId !== null && (int) $click['landing_page_id'] === $landingPageId));
    }
}
