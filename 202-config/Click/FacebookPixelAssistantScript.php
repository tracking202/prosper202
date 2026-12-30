<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Conversion\FacebookPixelId;
use Prosper202\Database\Connection;
use Prosper202\Identity\RequestSignals;
use Prosper202\Setup\FacebookPixelAssistantSettings;

/**
 * The Bot202 Facebook Pixel Assistant's part of a simple landing page's
 * record.php answer (record_simple.php): a call of landing.php's
 * window.p202FbPixelAssistant() with what the page's Meta Pixel events
 * carry, which 202-js/p202-fb-pixel-assistant.js then fires. Paid 1.9.56
 * did this in record_simple.php, bot202_fb_pixel.php and fbpx.js.
 *
 * Nothing is answered unless the visitor may be sent a third-party pixel,
 * which sets cookies (mayTrack(): the privacy setting in force, the page's
 * consent and the campaign's identity capture), no request of the click
 * refused consent where that is kept (ConsentRefusal: the tracking
 * template's hit a parallel-tracking page takes its click from, an earlier
 * visit), the page's assistant is
 * on, and the click's traffic source (the account's own) has a "Bot202
 * Facebook Pixel Assistant" pixel holding a Meta Pixel ID. With dynamic EPV on, the
 * outbound click carries the source's earnings per outbound click over
 * the last seven days, which the cron job works out (FacebookPixelValues).
 *
 * The click is already recorded when this runs, so a failed read is logged
 * and answers nothing rather than failing the page's script.
 */
final class FacebookPixelAssistantScript
{
    /**
     * How old, in seconds, a value the cron job stored may be and still be
     * sent: by then it misses a day of the seven it speaks for.
     */
    public const VALUE_KEPT = 86400;

    private function __construct()
    {
    }

    public static function forClick(
        Connection $conn,
        int $userId,
        int $landingPageId,
        int $ppcAccountId,
        int $clickId,
        bool $mayTrack,
        ?int $now = null
    ): string {
        if (!$mayTrack || $userId <= 0 || $landingPageId <= 0 || $ppcAccountId <= 0) {
            return '';
        }
        try {
            $settings = self::config($conn, $userId, $landingPageId, $ppcAccountId, $clickId, $now ?? time());
            if ($settings === null || self::clickRefused($conn, $clickId)) {
                return '';
            }
            $json = json_encode(
                $settings,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
            );
        } catch (\Throwable $e) {
            error_log('p202 Bot202 Facebook Pixel Assistant: landing page ' . $landingPageId
                . ' could not be read; its Meta Pixel events are not sent for click ' . $clickId . ': ' . $e->getMessage());

            return '';
        }

        return "\nif (typeof window.p202FbPixelAssistant === 'function') { window.p202FbPixelAssistant(" . $json . "); }\n";
    }

    /**
     * Whether the visitor may be sent a third-party pixel: the privacy
     * setting in force tracks them in full, the page's consent was not
     * refused (p202_consent), and the campaign's identity capture is on, as
     * for the click's own identity signals (p202ClickIdentity()).
     *
     * @param array<string, mixed> $get
     */
    public static function mayTrack(bool $trackingEnabled, array $get, mixed $identitySignals): bool
    {
        return $trackingEnabled && RequestSignals::consentGiven($get, RequestSignals::campaignAllows($identitySignals));
    }

    /**
     * Whether a request of the click refused consent (ConsentRefusal), read
     * only for a page that would send events. On the write connection: the
     * refusal may be this request's own write, and a lagging replica would
     * answer "none". Before the 1.9.80 upgrade adds the table no refusal
     * could be kept, and the page's own consent (mayTrack()) is all there
     * is. Any other failure is the caller's, which answers nothing
     * (OpenAiPixelScript asks the same).
     */
    public static function clickRefused(Connection $conn, int $clickId): bool
    {
        try {
            $stmt = $conn->prepareWrite('SELECT ' . \Prosper202\Identity\ConsentRefusal::standsSql('?') . ' AS refused');
            $conn->bind($stmt, 'i', [$clickId]);
            $row = $conn->fetchOne($stmt);
        } catch (\Throwable $e) {
            if (\Prosper202\Conversion\Ledger\ConsentWithheld::storageMissing($e)) {
                return false;
            }
            throw $e;
        }

        // Anything but a 0 is a refusal (CLAUDE.md #11).
        return (string) ($row['refused'] ?? '1') !== '0';
    }

    /** @return array<string, string|float>|null */
    private static function config(
        Connection $conn,
        int $userId,
        int $landingPageId,
        int $ppcAccountId,
        int $clickId,
        int $now
    ): ?array {
        // A simple page of the user's, with its campaign when that is the user's.
        $stmt = $conn->prepareRead(
            'SELECT fb.b202_fbpa_dynamic_epv, fb.b202_fbpa_content_name, fb.b202_fbpa_content_type,
                    fb.b202_fbpa_outbound_clicks, ac.aff_campaign_id_public
               FROM 202_bot202_facebook_pixel_assistant AS fb
               JOIN 202_landing_pages AS lp
                 ON lp.landing_page_id = fb.landing_page_id AND lp.user_id = ? AND lp.landing_page_type = 0
               LEFT JOIN 202_aff_campaigns AS ac
                 ON ac.aff_campaign_id = lp.aff_campaign_id AND ac.user_id = lp.user_id
              WHERE fb.landing_page_id = ? AND fb.b202_fbpa_status = 1
              LIMIT 1'
        );
        $conn->bind($stmt, 'ii', [$userId, $landingPageId]);
        $page = $conn->fetchOne($stmt);
        if ($page === null) {
            return null;
        }

        $pixelId = self::pixelId($conn, $userId, $ppcAccountId);
        if ($pixelId === null) {
            return null;
        }

        $config = ['pixelId' => $pixelId, 'eventId' => 'p202-' . $clickId];
        $name = self::text($page['b202_fbpa_content_name'] ?? null);
        if ($name !== '') {
            $config['contentName'] = $name;
        }
        $type = FacebookPixelAssistantSettings::CONTENT_TYPES[self::number($page['b202_fbpa_content_type'] ?? null)] ?? null;
        if ($type !== null) {
            $config['contentType'] = $type[0];
        }
        $offer = self::number($page['aff_campaign_id_public'] ?? null);
        if ($offer > 0) {
            $config['contentId'] = 't202id' . $offer;
        }
        $event = FacebookPixelAssistantSettings::CLICK_EVENTS[self::number($page['b202_fbpa_outbound_clicks'] ?? null)] ?? null;
        if ($event !== null) {
            $config['clickEvent'] = $event[0];
            if (self::number($page['b202_fbpa_dynamic_epv'] ?? null) === 1) {
                $config += self::storedValue($conn, $userId, $ppcAccountId, $now);
            }
        }

        return $config;
    }

    /** The source's first pixel of the assistant's type that holds a Pixel ID. */
    private static function pixelId(Connection $conn, int $userId, int $ppcAccountId): ?string
    {
        $stmt = $conn->prepareRead(
            'SELECT p.pixel_id, p.pixel_code
               FROM 202_ppc_account_pixels AS p
               JOIN 202_ppc_accounts AS a ON a.ppc_account_id = p.ppc_account_id AND a.user_id = ?
              WHERE p.ppc_account_id = ? AND p.pixel_type_id = ?
              ORDER BY p.pixel_id'
        );
        $conn->bind($stmt, 'iii', [$userId, $ppcAccountId, FacebookPixelId::PIXEL_TYPE]);
        foreach ($conn->fetchAll($stmt) as $row) {
            $id = FacebookPixelId::fromCode($row['pixel_code'] ?? null);
            if ($id !== null) {
                return $id;
            }
            error_log('p202 Bot202 Facebook Pixel Assistant: pixel ' . self::number($row['pixel_id'] ?? null)
                . ' of ppc account ' . $ppcAccountId . ' holds no Meta Pixel ID; skipped');
        }

        return null;
    }

    /**
     * The value and currency an outbound click carries: the source's row of
     * FacebookPixelValues, which the cron job works out each hour. None when
     * there is no row yet, when the job found no one amount to send, when
     * the row is older than VALUE_KEPT, or when the account's currency has
     * changed since.
     *
     * @return array{value?: float, currency?: string}
     */
    private static function storedValue(Connection $conn, int $userId, int $ppcAccountId, int $now): array
    {
        try {
            $stmt = $conn->prepareRead(
                'SELECT v.epv, v.currency, v.worked_out_at, up.user_account_currency
                   FROM 202_bot202_facebook_pixel_values AS v
                   JOIN 202_users_pref AS up ON up.user_id = v.user_id
                  WHERE v.ppc_account_id = ? AND v.user_id = ?
                  LIMIT 1'
            );
            $conn->bind($stmt, 'ii', [$ppcAccountId, $userId]);
            $row = $conn->fetchOne($stmt);
        } catch (\Throwable $e) {
            // Before the 1.9.83 upgrade adds the table: the page's events go out without a value.
            $missing = Connection::isMysqlError($e, 1146, '');
            if ($missing && str_contains($e->getMessage(), '202_bot202_facebook_pixel_values')) {
                return [];
            }
            throw $e;
        }
        $epv = $row['epv'] ?? null;
        $currency = self::text($row['currency'] ?? null);
        if (
            $row === null || !is_numeric($epv) || (float) $epv <= 0 || $currency === ''
            || $currency !== self::text($row['user_account_currency'] ?? null)
            || self::number($row['worked_out_at'] ?? null) < $now - self::VALUE_KEPT
        ) {
            return [];
        }

        return ['value' => (float) $epv, 'currency' => $currency];
    }

    /** A column read as text ('' for NULL or anything but a scalar). */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** A column read as an integer (0 for NULL or anything not numeric). */
    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
