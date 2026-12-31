<?php

declare(strict_types=1);

namespace Prosper202\Conversion;

use Prosper202\Click\Filter\ClickFilterVerdict;
use Prosper202\Click\FirstVisit;
use Prosper202\Conversion\Ledger\ConfirmedBy;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * The one rule for a conversion on a click that looks like a bot: it goes
 * to no destination and no offline file unless something confirmed it
 * (ConfirmedBy::authenticated()). A confirmed one is sent: a real sale is
 * the evidence that the verdict was wrong.
 *
 * The verdict is what recorded it: 202_clicks.click_bot for the bot
 * detector, 202_clicks_filter_reason for a crawler's address range and
 * IPQualityScore's fraud score. 202_clicks.click_filtered is not it: that
 * says whether reports count the click, and a conversion clears it, so its
 * revenue is counted. Every other reason (a repeat visit, the account's
 * own address or list) is not a bot and holds nothing.
 *
 * A filtered click with neither (filtered before 1.9.79, or its reason was
 * never written) may be either, so it is held too, under its own sentence:
 * an inflated conversion cannot be taken back from a platform's bidding,
 * and a held one can still be sent.
 */
final class BotHold
{
    /** How every sentence of this hold begins; what releases held deliveries finds them by it. */
    public const HELD = 'withheld: bot check: ';

    /** The recorded reasons that are a bot or fraud verdict. */
    private const VERDICTS = [
        ClickFilterVerdict::CRAWLER_RANGE => 'its click came from a known crawler\'s address range',
        ClickFilterVerdict::FRAUD_SCORE => 'IPQualityScore scored its click\'s address as fraud',
    ];

    private function __construct()
    {
    }

    /**
     * Why the account's conversion on this click is held back, or null when
     * it is not. A click that is no longer stored cannot be judged, so its
     * conversion is held too.
     */
    public static function reasonFor(Connection $conn, int $userId, int $clickId, ConfirmedBy $confirmedBy): ?string
    {
        if ($confirmedBy->authenticated()) {
            return null;
        }
        // The first visit decides a click's flags; a later one copies them.
        $stmt = $conn->prepareWrite('SELECT c.click_bot, c.click_filtered, fr.filter_reason FROM ' . FirstVisit::of('?') . ' AS c'
            . ' LEFT JOIN 202_clicks_filter_reason AS fr ON fr.click_id = c.click_id WHERE c.user_id = ?');
        $conn->bind($stmt, 'ii', [$clickId, $userId]);
        $click = $conn->fetchOne($stmt);
        $verdict = $click === null ? 'its click is no longer stored, so nothing says whether it was a bot\'s' : self::verdict($click);

        return $verdict === null ? null : self::HELD . $verdict . ', and ' . ($confirmedBy === ConfirmedBy::NOT_RECORDED
            ? 'nothing on record shows its conversion was confirmed'
            : 'its conversion came from a pixel, a page, an app, or a postback with no valid token or signature');
    }

    /**
     * The verdict on a click, in words, or null when it is not one of a bot
     * or fraud.
     *
     * @param array<string, mixed> $click click_bot, click_filtered and filter_reason as stored
     */
    public static function verdict(array $click): ?string
    {
        if ((string) ($click['click_bot'] ?? '0') !== '0') {
            return 'its click is recorded as a bot\'s';
        }
        $reason = $click['filter_reason'] ?? null;
        if ($reason === null) {
            return (string) ($click['click_filtered'] ?? '0') !== '0' ? self::unread() : null;
        }

        return match (true) {
            isset(self::VERDICTS[$reason]) => self::VERDICTS[$reason],
            in_array($reason, ClickFilterVerdict::STORED_REASONS, true) => null,
            default => self::unread(),
        };
    }

    /**
     * SQL that is 1 when the conversion aliased `cl` is held, 0 when it is
     * not: reasonFor() over many rows. The click is read by its time between
     * two bound values, since 202_clicks is partitioned by it. $recorded:
     * whether the upgrade has added confirmed_by (ConfirmedBy::columnPresent()).
     */
    public static function heldSql(bool $recorded): string
    {
        $by = $recorded ? 'cl.confirmed_by' : "''";
        $quoted = static fn (array $values): string => "'" . implode("', '", $values) . "'";
        $confirming = $quoted(array_map(static fn (ConfirmedBy $by): string => $by->value, ConfirmedBy::confirming()));
        $harmless = $quoted(array_values(array_diff(ClickFilterVerdict::STORED_REASONS, array_keys(self::VERDICTS))));

        // Both by key: with statistics behind a big load, MariaDB read the account's every click per row.
        return "CASE WHEN $by IN ($confirming) THEN 0 ELSE EXISTS (SELECT 1 FROM 202_clicks AS hc FORCE INDEX (click_id)"
            . ' WHERE hc.click_id = cl.click_id AND hc.user_id = cl.user_id AND hc.click_time BETWEEN ? AND ?'
            . ' AND (hc.click_bot <> 0 OR COALESCE((SELECT hr.filter_reason FROM 202_clicks_filter_reason AS hr WHERE hr.click_id = cl.click_id),'
            . " IF(hc.click_filtered <> 0, 'none', 'counted')) NOT IN ('counted', $harmless))) END";
    }

    /**
     * Record that $by confirmed the account's conversion, when nothing had,
     * and queue what this hold kept back of it. $stated is the amount the
     * confirming report states, and $currency the code it states it in: one
     * that states another amount or currency confirms another sale, not
     * this one; null states none. Returns whether it did. Needs the click's
     * lock, as every change to a ledger row does.
     */
    public static function confirm(
        Connection $conn,
        int $userId,
        int $convId,
        ConfirmedBy $by,
        ?string $stated,
        int $now,
        ?string $currency = null
    ): bool
    {
        if (!$by->authenticated() || !ConfirmedBy::columnPresent($conn)) {
            return false;
        }
        $stmt = $conn->prepareWrite('UPDATE 202_conversion_logs SET confirmed_by = ? WHERE conv_id = ? AND user_id = ?'
            . " AND confirmed_by IN ('', 'none') AND (? IS NULL"
            . ' OR (ABS(click_payout) = ABS(CAST(? AS DECIMAL(11,5))) AND COALESCE(?, currency) = currency)'
            . ' OR (ABS(stated_amount) = ABS(CAST(? AS DECIMAL(11,5))) AND COALESCE(?, stated_currency) = stated_currency))');
        $conn->bind($stmt, 'siisssss', [$by->value, $convId, $userId, $stated, $stated, $currency, $stated, $currency]);
        if ($conn->executeUpdate($stmt) !== 1) {
            return false;
        }
        self::requeue($conn, $userId, [$convId], $now);

        return true;
    }

    /**
     * The operator says the account's conversion is a real sale: every
     * destination and offline file takes it from now on. Only what $destinationId
     * held goes back in its queue; another destination's is sent from there.
     * False, writing nothing, when this hold does not keep that delivery.
     */
    public static function callReal(Connection $conn, int $userId, int $destinationId, int $deliveryId, int $now): bool
    {
        $find = $conn->prepareWrite('SELECT q.conv_id, cl.click_id FROM `' . TableRegistry::DESTINATION_DELIVERIES . '` AS q'
            . ' JOIN 202_conversion_logs AS cl ON cl.conv_id = q.conv_id AND cl.user_id = q.user_id'
            . " WHERE q.delivery_id = ? AND q.user_id = ? AND q.destination_id = ? AND q.kind = 'conversion'");
        $conn->bind($find, 'iii', [$deliveryId, $userId, $destinationId]);
        $row = $conn->fetchOne($find);
        if ($row === null) {
            return false;
        }

        return (new MysqlConversionLedger($conn))->clickTransaction((int) $row['click_id'], $userId, static function (?array $click) use ($conn, $userId, $deliveryId, $row, $now): bool {
            if ($click === null) {
                return false;
            }
            $again = $conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES . "` SET status = 'pending', attempts = 0,"
                . ' next_attempt_at = ?, last_status_code = NULL, last_error = NULL, sent_at = NULL'
                . " WHERE delivery_id = ? AND user_id = ? AND status = 'withheld' AND last_error LIKE ?");
            $conn->bind($again, 'iiis', [$now, $deliveryId, $userId, self::HELD . '%']);
            if ($conn->executeUpdate($again) !== 1) {
                return false;
            }
            $stmt = $conn->prepareWrite("UPDATE 202_conversion_logs SET confirmed_by = 'operator' WHERE conv_id = ? AND user_id = ?"
                . " AND confirmed_by IN ('', 'none')");
            $conn->bind($stmt, 'ii', [(int) $row['conv_id'], $userId]);
            $conn->executeUpdate($stmt);

            return true;
        });
    }

    /** Queue again what this hold kept back of the click's conversions, once its verdict is gone; each is checked again. */
    public static function verdictLifted(Connection $conn, int $userId, int $clickId, int $now): void
    {
        $stmt = $conn->prepareWrite('SELECT conv_id FROM 202_conversion_logs WHERE click_id = ? AND user_id = ? AND deleted = 0');
        $conn->bind($stmt, 'ii', [$clickId, $userId]);
        self::requeue($conn, $userId, array_map(static fn (array $row): int => (int) $row['conv_id'], $conn->fetchAll($stmt)), $now);
    }

    /**
     * The worker has just written that it held this conversion back. What
     * confirmed it, or lifted its click's verdict, after the worker's check
     * found no held delivery to queue again, so the worker asks once more.
     */
    public static function releasedMeanwhile(Connection $conn, int $userId, int $convId, int $now): void
    {
        $stmt = $conn->prepareWrite('SELECT click_id, ' . (ConfirmedBy::columnPresent($conn) ? 'confirmed_by' : "''") . ' AS confirmed_by'
            . ' FROM 202_conversion_logs WHERE conv_id = ? AND user_id = ?');
        $conn->bind($stmt, 'ii', [$convId, $userId]);
        $row = $conn->fetchOne($stmt);
        if ($row !== null && self::reasonFor($conn, $userId, (int) $row['click_id'], ConfirmedBy::fromStored($row['confirmed_by'])) === null) {
            self::requeue($conn, $userId, [$convId], $now);
        }
    }

    /** @param list<int> $convIds */
    private static function requeue(Connection $conn, int $userId, array $convIds, int $now): void
    {
        if ($convIds === []) {
            return;
        }
        // By destination and conversion, the log's unique key: by account alone the UPDATE would lock its whole log.
        $stmt = $conn->prepareWrite('SELECT destination_id FROM `' . TableRegistry::DESTINATIONS . '` WHERE user_id = ? AND deleted_at IS NULL');
        $conn->bind($stmt, 'i', [$userId]);
        $destinations = array_map(static fn (array $row): int => (int) $row['destination_id'], $conn->fetchAll($stmt));
        if ($destinations === []) {
            return;
        }
        $marks = static fn (array $ids): string => implode(',', array_fill(0, count($ids), '?'));
        $stmt = $conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES . "` SET status = 'pending', attempts = 0,"
            . ' next_attempt_at = ?, last_status_code = NULL, last_error = NULL, sent_at = NULL'
            . ' WHERE destination_id IN (' . $marks($destinations) . ') AND conv_id IN (' . $marks($convIds) . ")"
            . " AND kind = 'conversion' AND user_id = ? AND status = 'withheld' AND last_error LIKE ?");
        $conn->bind(
            $stmt,
            'i' . str_repeat('i', count($destinations) + count($convIds)) . 'is',
            [$now, ...$destinations, ...$convIds, $userId, self::HELD . '%']
        );
        $conn->executeUpdate($stmt);
    }

    private static function unread(): string
    {
        return 'its click was filtered and nothing on record says why, so it may be a bot\'s';
    }
}
