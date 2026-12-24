<?php

declare(strict_types=1);

namespace Prosper202\Consent;

use Prosper202\Database\Connection;

/**
 * Whether the visitor of a click said yes, as recorded: a choice of
 * `granted` in the account's 202_consent_records for that click, and no
 * other choice there. What Google is sent about a visitor who may be in
 * Europe rests on it (DestinationQueue, OfflineConversion\FileLines): not on
 * what the operator states, which stands for everyone else.
 *
 * A yes read from Google Consent Mode's ad_storage alone (STORAGE_ONLY) does
 * not cover ad_user_data, the signal Google is sent: it is no yes here, and
 * one beside another yes says the page's tool did not grant that signal, so
 * the click has none.
 *
 * Only a yes recorded for the click itself counts. None recorded, a refusal
 * or a withdrawal beside it, a choice this code does not know, or another
 * account's record is no yes, and a read that fails throws (CLAUDE.md #11).
 * A refusal that is not a record here (202_click_consent_refusals) is
 * ConsentRefusal's, asked before this.
 */
final class RecordedYes
{
    /** The source of a Consent Mode yes that did not grant ad_user_data. */
    public const STORAGE_ONLY = 'consent_mode';

    private function __construct()
    {
    }

    /** The SQL that is 1 when the click of the 202_conversion_logs row aliased `cl` has one, else 0. */
    public static function sql(): string
    {
        // Written out, so the account-scope scan reads each tie (AccountScopedJoinTest).
        return "(EXISTS (SELECT 1 FROM 202_consent_records AS cy WHERE cy.click_id = cl.click_id"
            . " AND cy.user_id = cl.user_id AND cy.choice = 'granted'"
            . " AND cy.source IN ('banner', 'page', 'tcf', 'consent_mode_ads'))"
            . " AND NOT EXISTS (SELECT 1 FROM 202_consent_records AS cn WHERE cn.click_id = cl.click_id"
            . " AND cn.user_id = cl.user_id AND (cn.choice <> 'granted'"
            . " OR cn.source = '" . self::STORAGE_ONLY . "')))";
    }

    /** Whether conversion $convId's click has one. On the primary: the choice may be a moment old. */
    public static function ofConversion(Connection $conn, int $userId, int $convId): bool
    {
        $stmt = $conn->prepareWrite('SELECT ' . self::sql() . ' AS yes FROM 202_conversion_logs AS cl WHERE cl.conv_id = ? AND cl.user_id = ?');
        $conn->bind($stmt, 'ii', [$convId, $userId]);

        return self::isYes($conn->fetchOne($stmt)['yes'] ?? null);
    }

    /** Whether a value sql() selected is the yes: anything but its 1 is not. */
    public static function isYes(mixed $value): bool
    {
        return (string) $value === '1';
    }

    /**
     * Google's consent signals for a visitor with a recorded yes, or null
     * when what the operator states holds the visitor back all the same.
     *
     * The yes is to measuring the ad (the banner's wording, TCF purposes 1
     * and 7, Consent Mode's ad_storage with ad_user_data), so it is ad_user_data granted and
     * nothing about ad_personalization, which is left unstated: a `granted`
     * the operator states is not the visitor's. A `denied` they state only
     * narrows, so it stands: for ad_user_data it holds the visitor back.
     *
     * @param mixed $stated the destination's `consent` setting, or the file's two columns: signal => granted or denied
     * @return array<string, string>|null
     */
    public static function signals(mixed $stated): ?array
    {
        if (!is_array($stated ?? [])) {
            return null;
        }
        $signals = [];
        foreach (['ad_user_data', 'ad_personalization'] as $signal) {
            $value = $stated[$signal] ?? null;
            if (!in_array($value, [null, 'granted', 'denied'], true)) {
                return null;
            }
            $signals[$signal] = $value;
        }
        if ($signals['ad_user_data'] === 'denied') {
            return null;
        }

        return ['ad_user_data' => 'granted'] + ($signals['ad_personalization'] === 'denied' ? ['ad_personalization' => 'denied'] : []);
    }

    /**
     * Google's consent signals as they are sent, GRANTED or DENIED: those of
     * $recorded (signals()) when there is one, else what the destination
     * states. A signal neither names is not in it.
     *
     * @param array<string, string>|null $recorded
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    public static function sent(?array $recorded, array $settings): array
    {
        $signals = [];
        foreach (['ad_user_data', 'ad_personalization'] as $signal) {
            $value = $recorded !== null ? ($recorded[$signal] ?? null) : ($settings['consent'][$signal] ?? null);
            if (is_string($value)) {
                $signals[$signal] = strtoupper($value);
            }
        }

        return $signals;
    }
}
