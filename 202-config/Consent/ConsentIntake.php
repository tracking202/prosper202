<?php

declare(strict_types=1);

namespace Prosper202\Consent;

use Prosper202\Click\LatestVisit;
use Prosper202\Click\PurLinkProof;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Identity\ClickIdentity;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Identity\RequestSignals;

/**
 * A consent choice a visitor made on a landing page after its pageview was
 * recorded (tracking202/static/consent.php): the built-in banner's Accept or
 * Reject, the page's own p202.consent() call, or the answer of the page's
 * IAB TCF or Google Consent Mode tool.
 *
 * The click is the one the pageview's record request allocated, named by a
 * proof that request issued (PurLinkProof::CONSENT, given to the page's
 * script and never put in a URL or a cookie), so a choice can be sent only
 * for a click the visitor's own pageview made (CLAUDE.md #16).
 *
 * - granted: the page's visitor id (p202lpid) and a signed customer id link
 *   the click, as they would have had the pageview carried the yes; not
 *   when the click's campaign has identity capture off, and not when a
 *   request of the click already refused (a later yes does not give back
 *   what was refused: ConsentRefusal). Conversions of the click held back
 *   from Google for want of a yes go back in the destinations' queue.
 * - refused, withdrawn: the click is held back for good (ConsentRefusal) and
 *   the browser marks its requests left are taken back.
 *
 * A Google Consent Mode yes says which of Google's signals it gave: source
 * `consent_mode` is ad_storage alone, `consent_mode_ads` ad_user_data too.
 * Only the second is a yes Google is told of (RecordedYes).
 *
 * Each choice is recorded (202_consent_records) with, for the banner, the
 * wording it was made under: the account's record that consent was given.
 *
 * @phpstan-type Parsed array{
 *     proof: string,
 *     choice: string,
 *     source: string,
 *     notice: ?string,
 *     signals: array<string, string>
 * }
 */
final class ConsentIntake
{
    public const BODY_LIMIT = 2048;
    public const CHOICES = ['granted', 'refused', 'withdrawn'];
    public const SOURCES = ['banner', 'page', 'tcf', 'consent_mode', 'consent_mode_ads'];
    private const SIGNAL_FIELDS = [RequestSignals::LANDING_PAGE_PARAM, 'cust', 'cust_type', 'cust_sig'];
    public const FIELDS = ['proof', 'choice', 'source', 'notice', ...self::SIGNAL_FIELDS];

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * The request's fields, each read strictly, or the reason it is refused.
     * A field the script does not send, one sent twice, or a choice or source
     * that is not one of the listed is refused by name (CLAUDE.md #4).
     *
     * @param array<array-key, mixed> $fields
     * @return Parsed|string
     */
    public static function parse(array $fields): array|string
    {
        $unknown = array_diff(array_map('strval', array_keys($fields)), self::FIELDS);
        if ($unknown !== []) {
            return 'fields a page does not send: ' . implode(', ', array_map(
                static fn (string $name): string => preg_match('/\A[a-z0-9_]{1,40}\z/', $name) === 1 ? $name : '?',
                array_slice(array_values($unknown), 0, 5)
            ));
        }
        foreach ($fields as $value) {
            if (!is_string($value)) {
                return 'a field was sent as a list';
            }
        }
        $proof = $fields['proof'] ?? '';
        if ($proof === '') {
            return 'no proof';
        }
        $choice = $fields['choice'] ?? null;
        if (!in_array($choice, self::CHOICES, true)) {
            return 'choice is not one of ' . implode(', ', self::CHOICES);
        }
        $source = $fields['source'] ?? null;
        if (!in_array($source, self::SOURCES, true)) {
            return 'source is not one of ' . implode(', ', self::SOURCES);
        }
        $notice = $fields['notice'] ?? null;
        if ($notice !== null && preg_match('/\A[0-9a-f]{64}\z/D', $notice) !== 1) {
            return 'notice is not a notice hash';
        }
        $signals = [];
        foreach (self::SIGNAL_FIELDS as $name) {
            if (isset($fields[$name]) && $fields[$name] !== '') {
                $signals[$name] = $fields[$name];
            }
        }

        return [
            'proof' => $proof,
            'choice' => $choice,
            'source' => $source,
            'notice' => $notice,
            'signals' => $signals,
        ];
    }

    /**
     * Apply a parsed choice. 'refused' when the proof is invalid or expired,
     * or no longer names a click of its account on its page.
     *
     * @param Parsed $parsed
     * @return 'applied'|'refused'
     */
    public function apply(array $parsed, int $now, string $key): string
    {
        $claims = PurLinkProof::verify($parsed['proof'], PurLinkProof::CONSENT, $now, $key);
        if ($claims === null) {
            return 'refused';
        }
        $visit = $this->visit($claims['click_id']);
        if (
            $visit === null
            || (int) $visit['user_id'] !== $claims['user_id']
            || (int) $visit['landing_page_id'] !== $claims['landing_page_id']
        ) {
            return 'refused';
        }
        $clickId = $claims['click_id'];
        $userId = $claims['user_id'];
        if ($parsed['choice'] === 'granted') {
            if ((int) $visit['refused'] === 0) {
                (new MysqlConversionLedger($this->conn))->clickTransaction(
                    $clickId,
                    $userId,
                    fn (?array $click) => $click === null
                        ? null
                        : ConsentState::record($this->conn, $clickId, ConsentState::GRANTED, $now)
                );
                // Linking is an enrichment, logged when it fails (ClickIdentity::attach()).
                ClickIdentity::fromRequest(
                    $parsed['signals'] + [RequestSignals::CONSENT_PARAM => '1'],
                    [],
                    RequestSignals::campaignAllows($visit['identity_signals']),
                    false,
                    true
                )->attach($this->conn, $userId, $clickId, (int) $visit['click_time']);
            }
        } else {
            // A refusal not stored would send the conversions of a visitor
            // who refused: a failure here is the request's (ClickIdentity::withdrawIfWithheld()).
            ClickIdentity::fromRequest([RequestSignals::CONSENT_PARAM => '0'], [], true, false)
                ->withdrawIfWithheld($this->conn, $userId, $clickId, $now);
        }
        $recorded = (new ConsentRecords($this->conn))->record(
            $userId,
            $clickId,
            $claims['landing_page_id'],
            $parsed['choice'],
            $parsed['source'],
            $parsed['source'] === 'banner' ? $parsed['notice'] : null,
            $now
        );
        if ($recorded && $parsed['choice'] === 'granted' && $parsed['source'] !== RecordedYes::STORAGE_ONLY) {
            // The choice is recorded and stands: a release that fails is logged, not answered as a choice not applied.
            try {
                (new DestinationQueue($this->conn))->releaseHeldForYes($userId, $clickId, $now);
            } catch (\Throwable $e) {
                error_log('p202 consent: click ' . $clickId . ' said yes, and its conversions held back for want of one could not'
                    . ' be put back in the queue (send them again from Setup > Destinations): ' . $e->getMessage());
            }
        }

        return $recorded ? 'applied' : 'refused';
    }

    /**
     * The click's latest visit, with its campaign's capture and whether it
     * was refused.
     *
     * @return array<string, mixed>|null
     */
    private function visit(int $clickId): ?array
    {
        // The campaign only when it is the click's account's (CLAUDE.md #27):
        // another account's setting does not govern this click, which then
        // reads as having no campaign, as attachToStoredClick() reads it.
        // On the write handle: the click was recorded moments ago, and a
        // replica may not have it yet.
        $stmt = $this->conn->prepareWrite(
            'SELECT c.user_id, c.landing_page_id, c.click_time, ac.identity_signals, '
            . ConsentRefusal::standsSql('c.click_id') . ' AS refused'
            . ' FROM ' . LatestVisit::of('?') . ' AS c'
            . ' LEFT JOIN 202_aff_campaigns AS ac ON ac.aff_campaign_id = c.aff_campaign_id AND ac.user_id = c.user_id'
        );
        $this->conn->bind($stmt, 'i', [$clickId]);

        return $this->conn->fetchOne($stmt);
    }
}
