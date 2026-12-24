<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Conversion\FacebookPixelId;
use Prosper202\Conversion\Ledger\LedgerReportSql;
use Prosper202\Conversion\Ledger\RowCurrency;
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
 * the last seven days.
 *
 * The click is already recorded when this runs, so a failed read is logged
 * and answers nothing rather than failing the page's script.
 */
final class FacebookPixelAssistantScript
{
    /** The days dynamic EPV looks back over, as in paid 1.9.56. */
    public const EPV_DAYS = 7;

    private function __construct()
    {
    }

    /**
     * @param \Closure(string, \Closure(): mixed): mixed|null $cache reads the
     *        EPV through a cache: called with a key and the read, answers the
     *        read's value (record_simple.php passes memcache). Null reads it.
     */
    public static function forClick(
        Connection $conn,
        int $userId,
        int $landingPageId,
        int $ppcAccountId,
        int $clickId,
        bool $mayTrack,
        ?\Closure $cache = null,
        ?int $now = null
    ): string {
        if (!$mayTrack || $userId <= 0 || $landingPageId <= 0 || $ppcAccountId <= 0) {
            return '';
        }
        try {
            $settings = self::config($conn, $userId, $landingPageId, $ppcAccountId, $clickId, $cache, $now ?? time());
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
     * The click path's memcache (getCache()/setCache()) as forClick()'s
     * $cache, for an hour, under the install and version's namespace.
     *
     * @return \Closure(string, \Closure(): mixed): mixed
     */
    public static function bootstrapCache(): \Closure
    {
        return static function (string $key, \Closure $read): mixed {
            $key = md5(\Prosper202\Repository\LookupRepositoryFactory::cacheNamespace() . "\0" . $key);
            $hit = \getCache($key);
            if (is_string($hit)) {
                return $hit;
            }
            $value = $read();
            \setCache($key, $value, 3600);

            return $value;
        };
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
        ?\Closure $cache,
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
                $config += self::dynamicEpv($conn, $userId, $ppcAccountId, $cache, $now);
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
     * The value and currency an outbound click carries: income over outbound
     * clicks for the source since the start of the hour seven days ago (whole
     * hours, so a cached answer is shared within the hour). None when there
     * is nothing to divide, when the account's currency is not a currency
     * code, or when some of that income is in another: nothing converts it,
     * and the value is one amount in one currency.
     *
     * @return array{value?: float, currency?: string}
     */
    private static function dynamicEpv(Connection $conn, int $userId, int $ppcAccountId, ?\Closure $cache, int $now): array
    {
        $stmt = $conn->prepareRead('SELECT user_account_currency FROM 202_users_pref WHERE user_id = ?');
        $conn->bind($stmt, 'i', [$userId]);
        // No preferences row is no known currency: no value, rather than a guessed USD.
        $currency = self::text($conn->fetchOne($stmt)['user_account_currency'] ?? null);
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            error_log('p202 Bot202 Facebook Pixel Assistant: user ' . $userId . '\'s currency is unknown or not a currency code; no value sent');

            return [];
        }

        $since = (intdiv($now, 3600) - self::EPV_DAYS * 24) * 3600;
        $read = static fn (): string => $conn->atOneMoment(static function () use ($conn, $userId, $ppcAccountId, $since, $currency): string {
            [$elsewhere, $types, $values] = self::earnedInAnother($conn, $userId, $currency, $since);
            $stmt = $conn->prepareRead(
                "SELECT SUM(de.income) AS income, SUM(de.click_out) AS click_out, SUM($elsewhere) AS elsewhere
                   FROM 202_dataengine de
                  WHERE de.user_id = ? AND de.click_time >= ? AND de.ppc_account_id = ?"
            );
            $conn->bind($stmt, $types . 'iii', [...$values, $userId, $since, $ppcAccountId]);
            $row = $conn->fetchOne($stmt) ?? [];
            if (self::number($row['elsewhere'] ?? null) > 0) {
                return '0.00';
            }
            $out = is_numeric($row['click_out'] ?? null) ? (float) $row['click_out'] : 0.0;
            $income = is_numeric($row['income'] ?? null) ? (float) $row['income'] : 0.0;

            return $out > 0 ? number_format($income / $out, 2, '.', '') : '0.00';
        });
        $epv = $cache === null ? $read() : $cache('p202-fbpa-epv-' . $userId . '-' . $ppcAccountId . '-' . $since . '-' . $currency, $read);
        if (!is_string($epv) || !is_numeric($epv) || (float) $epv <= 0) {
            return [];
        }

        return ['value' => (float) $epv, 'currency' => $currency];
    }

    /**
     * SQL that is 1 for a click (`de`) with money in another currency than
     * $currency, by the rules a report splits its income by (ClickCurrencies,
     * CarriedValues), with its bind types and values. The path has no room for
     * a report's own reads: this asks, inside the week's one sum, for the
     * ledger rows of each click that has income.
     *
     * @return array{0: string, 1: string, 2: list<int|string>}
     */
    private static function earnedInAnother(Connection $conn, int $userId, string $currency, int $since): array
    {
        // Before the upgrade adds the column every amount is the account's.
        if (!RowCurrency::columnsPresent($conn)) {
            return ['0', '', []];
        }
        $recorded = RowCurrency::recorded($conn, $userId);
        $others = array_values(array_filter($recorded, static fn (string $stored): bool => RowCurrency::read($stored) !== $currency));
        $any = [];
        $types = '';
        $values = [];
        if ($others !== []) {
            $in = implode(', ', array_fill(0, count($others), '?'));
            $any[] = 'EXISTS (SELECT 1 FROM 202_conversion_logs cl WHERE cl.click_id = de.click_id AND cl.user_id = de.user_id'
                . " AND cl.currency IN ($in) AND " . LedgerReportSql::countedPredicate('cl') . ' GROUP BY cl.currency HAVING SUM(cl.click_payout) <> 0)';
            // A value from before the ledger is in its newest pre_ledger row's.
            $any[] = 'de.income <> 0 AND EXISTS (SELECT 1 FROM 202_conversion_logs p LEFT JOIN 202_conversion_logs n'
                . " ON n.click_id = p.click_id AND n.user_id = p.user_id AND (n.superseded_reason IS NULL OR n.superseded_reason <> 'pre_ledger' OR n.conv_id > p.conv_id)"
                . " WHERE p.click_id = de.click_id AND p.user_id = de.user_id AND p.superseded_reason = 'pre_ledger' AND p.currency IN ($in) AND n.conv_id IS NULL)";
            $types = str_repeat('s', 2 * count($others));
            $values = [...$others, ...$others];
        }
        // With no ledger row at all it is in the currency of the click's time, or in none known.
        $times = [];
        $spans = in_array(RowCurrency::UNKNOWN, $recorded, true)
            ? [['from' => null, 'to' => null, 'currency' => RowCurrency::UNKNOWN]]
            : RowCurrency::inForceDuring($conn, $userId, $since, null);
        foreach ($spans as $span) {
            if ($span['currency'] === $currency) {
                continue;
            }
            $at = [];
            foreach (['>=' => $span['from'], '<=' => $span['to']] as $sign => $time) {
                if ($time !== null) {
                    $at[] = "de.click_time $sign ?";
                    $types .= 'i';
                    $values[] = $time;
                }
            }
            $times[] = $at === [] ? '1 = 1' : '(' . implode(' AND ', $at) . ')';
        }
        if ($times !== []) {
            $any[] = 'de.income <> 0 AND (' . implode(' OR ', $times) . ')'
                . ' AND NOT EXISTS (SELECT 1 FROM 202_conversion_logs m WHERE m.click_id = de.click_id AND m.user_id = de.user_id)';
        }
        if ($any === []) {
            return ['0', '', []];
        }

        return ['IF(de.leads = 0 AND de.income = 0, 0, ' . implode(' OR ', $any) . ')', $types, $values];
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
