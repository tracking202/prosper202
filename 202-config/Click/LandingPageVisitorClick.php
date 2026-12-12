<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Database\Connection;
use Prosper202\Goals\WebEvents;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Identity\RequestSignals;

/**
 * The click a simple landing page's visitor leaves on, when the tracker's
 * click cookie names none: found by the page's own visitor id (p202lpid),
 * which landing.php adds to links into the tracker.
 *
 * A visitor the privacy setting holds back is set no click cookie, before
 * or after a yes (setClickIdCookie()); their yes links the page's visitor
 * id to the pageview's click (ConsentIntake). lp.php found the click by the
 * cookie alone, so a visitor who accepted reached the offer with no click
 * id, and the sale credited nothing.
 *
 * The id is 128 random bits in the page's own storage: a request can name
 * only the clicks of a browser it controls (WebEvents::clickForVisitor()).
 * It names one only when:
 * - the request does not refuse (p202_consent other than 1, or Global
 *   Privacy Control) and the campaign captures identity;
 * - for a visitor held back, the request carries their yes (p202_consent=1),
 *   as linking it does (p202ClickIdentity());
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
     * @param array<string, mixed> $landing landingPageOffer()'s row:
     *     user_id, aff_campaign_id, landing_page_id_public, identity_signals
     * @param array<string, mixed> $get the redirect request's own query
     * @param array<string, mixed> $server
     */
    public static function find(Connection $conn, array $landing, array $get, array $server, bool $heldBack, int $now): ?int
    {
        $lpid = RequestSignals::landingPageId($get);
        if ($lpid === null) {
            return null;
        }
        $asks = RequestSignals::withGlobalPrivacyControl($get, $server);
        if (!RequestSignals::consentGiven($asks, RequestSignals::campaignAllows($landing['identity_signals'] ?? null))) {
            return null;
        }
        if ($heldBack && !RequestSignals::consentSaidYes($asks)) {
            return null;
        }
        $userId = (int) ($landing['user_id'] ?? 0);
        $campaignId = (int) ($landing['aff_campaign_id'] ?? 0);
        if ($userId < 1 || $campaignId < 1) {
            return null;
        }
        $click = (new WebEvents($conn))->clickForVisitor((string) ($landing['landing_page_id_public'] ?? ''), $lpid, $now);
        if ($click === null || $click['user_id'] !== $userId || $click['campaign_id'] !== $campaignId) {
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

    /**
     * The visitor id and the yes a cloaked page's second hop (lpc.php) needs
     * to find the same click, as a query to add to its URL: '' when the
     * request carries no visitor id.
     *
     * @param array<string, mixed> $get
     */
    public static function handOn(array $get): string
    {
        $lpid = RequestSignals::landingPageId($get);
        if ($lpid === null) {
            return '';
        }
        $query = '&' . RequestSignals::LANDING_PAGE_PARAM . '=' . $lpid;
        if (RequestSignals::consentSaidYes($get)) {
            $query .= '&' . RequestSignals::CONSENT_PARAM . '=1';
        }

        return $query;
    }
}
