<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Database\Connection;
use Prosper202\Goals\WebEvents;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Identity\RequestSignals;

/**
 * The click a landing page's redirect link (go.php?lpip=) leaves on, for a
 * visitor whose cookie names none: the one the page's own visitor id
 * (p202lpid, which landing.php adds to links into the tracker) was last seen
 * on, as p202.track() finds it (WebEvents::clickForVisitor()).
 *
 * A visitor held back by the privacy setting is set no click cookie, before
 * or after a yes, so the redirect link sent every such visitor to the offer
 * with an empty subid and the sale could not be credited (measured under
 * 'eu'). Nothing new is stored: the id was already observed on the click by
 * its pageview, or linked to it by the visitor's yes (ConsentIntake).
 *
 * The id is 128 random bits in the page's own storage: a request can name
 * only the clicks of a browser it controls. It names one only when:
 * - the request does not refuse (p202_consent other than 1, or Global
 *   Privacy Control on the request: mayName()) and the campaign captures
 *   identity;
 * - for a visitor held back, the request carries their yes (p202_consent=1),
 *   as linking the id does;
 * - the click is the newest the id names on this page's campaign and
 *   account, and no request of it refused (ConsentRefusal). A newest click
 *   that was refused names none: an older one is not handed on in its place.
 */
final class LandingPageVisitorClick
{
    private function __construct()
    {
    }

    /**
     * Whether the redirect request may name a click by the visitor id at
     * all: no Global Privacy Control or opt-out, and a held-back visitor's yes on it.
     *
     * @param array<string, mixed> $request the redirect link's own query
     * @param array<string, mixed> $server
     */
    public static function mayName(array $request, array $server, bool $heldBack): bool
    {
        if (RequestSignals::browserRefuses($server)) {
            return false;
        }

        return !$heldBack || RequestSignals::consentSaidYes($request);
    }

    /**
     * @param array<string, mixed> $request the redirect link's own query (not the referer's)
     * @param array<string, mixed> $page    ClickPathReads::landingPageOffer()'s row
     */
    public static function find(
        Connection $conn,
        string $landingPagePublicId,
        array $request,
        array $page,
        int $now
    ): ?int {
        $campaignAllows = RequestSignals::campaignAllows(
            array_key_exists('identity_signals', $page) ? $page['identity_signals'] : null
        );
        if (!RequestSignals::consentGiven($request, $campaignAllows)) {
            return null;
        }
        $lpid = RequestSignals::landingPageId($request);
        if ($lpid === null) {
            return null;
        }
        $click = (new WebEvents($conn))->clickForVisitor($landingPagePublicId, $lpid, $now);
        if (
            $click === null
            || $click['user_id'] !== (int) $page['user_id']
            || $click['campaign_id'] !== (int) $page['aff_campaign_id']
        ) {
            return null;
        }
        // On the write handle: a refusal posted moments ago may not be on a replica yet.
        $stmt = $conn->prepareWrite('SELECT ' . ConsentRefusal::standsSql('?') . ' AS refused');
        $conn->bind($stmt, 'i', [$click['click_id']]);
        $refusal = $conn->fetchOne($stmt);
        if ($refusal === null || (int) $refusal['refused'] !== 0) {
            return null;
        }

        return $click['click_id'];
    }
}
