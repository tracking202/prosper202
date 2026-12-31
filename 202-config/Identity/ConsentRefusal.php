<?php

declare(strict_types=1);

namespace Prosper202\Identity;

use Prosper202\Click\StoredAddressIds;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * A request of a click whose visitor refused consent holds the click back
 * for good: 202_click_consent_refusals keeps one row per refused click. The
 * request is a visit of the click (ClickIdentity::$refused) or a conversion
 * or goal event credited to it whose own request refused (consent_withheld:
 * MysqlConversionRepository, GoalEngine). No destination or offline file is
 * sent any conversion of that click (standsSql(), DestinationQueue::deliver(),
 * OfflineExport::query()), whatever a later request of it carries: one that
 * names no p202_consent, or a later visit (a re-click) or conversion that
 * consents, does not give back what an earlier one refused. Only another
 * click starts fresh. A campaign's identity capture switched off is no
 * refusal and stores none.
 *
 * refused_at, the latest time a request refused at, decides one thing: how
 * long the click's address is guessed no click for (standsAtAddress()).
 *
 * The row is written with the request that withheld, in its transaction
 * where there is one, and only for such a request: a consenting click costs
 * no statement. Nothing lowers or removes it but the click's deletion
 * (ClickRetention).
 *
 * The caller has shown the click is the account's.
 */
final class ConsentRefusal
{
    private const TABLE = TableRegistry::CLICK_CONSENT_REFUSALS;

    private function __construct()
    {
    }

    /**
     * Click $clickId refused, by a request that stores no conversion of it:
     * its own write failed and rolled back with the refusal (an amount out of
     * range, an event id reused with other content), or it is a pixel only a
     * cookie matched to the click, whose sale is not credited there
     * (RefusedSales). The visitor's answer stands all the same, so it is
     * stored on its own, under the click's lock and only for a click of
     * $userId's. A failure here is logged, never put in place of the caller's.
     */
    public static function recordOnItsOwn(Connection $conn, int $clickId, int $userId, int $at): void
    {
        try {
            (new \Prosper202\Conversion\Ledger\MysqlConversionLedger($conn))->clickTransaction(
                $clickId,
                $userId,
                static function (?array $click) use ($conn, $clickId, $at): void {
                    if ($click !== null) {
                        self::record($conn, $clickId, $at);
                    }
                }
            );
        } catch (\Throwable $e) {
            error_log('p202 consent: click ' . $clickId . '\'s refusal, on a request that stored no conversion, could not be stored: '
                . $e->getMessage());
        }
    }

    /**
     * Serialize a refusal write with the final dispatch decision for the same click.
     *
     * @template T
     * @param callable(): T $work
     * @param (callable(): T)|null $afterTimeout durable withdrawal only, never dispatch
     * @return T
     */
    public static function whileLocked(Connection $conn, int $clickId, callable $work, ?callable $afterTimeout = null): mixed
    {
        $db = $conn->fetchOne($conn->prepareWrite('SELECT DATABASE() AS name'));
        $lock = 'p202_consent_' . sha1((string) ($db['name'] ?? '') . ':' . $clickId);
        $stmt = $conn->prepareWrite('SELECT GET_LOCK(?, 15) AS acquired');
        $conn->bind($stmt, 's', [$lock]);
        $acquired = $conn->fetchOne($stmt)['acquired'] ?? null;
        if ((string) $acquired === '0' && $afterTimeout !== null) {
            return $afterTimeout();
        }
        if ((string) $acquired !== '1') {
            throw new \RuntimeException('Could not lock consent for dispatch or withdrawal');
        }
        try {
            return $work();
        } finally {
            $stmt = $conn->prepareWrite('SELECT RELEASE_LOCK(?) AS released');
            $conn->bind($stmt, 's', [$lock]);
            $conn->fetchOne($stmt);
        }
    }

    /**
     * Read the latest refusal inside the dispatch transaction. A locking
     * read waits for a refusal written in a transaction that has yet to commit.
     */
    public static function hasRefusalForDispatch(Connection $conn, int $clickId): bool
    {
        $stmt = $conn->prepareWrite('SELECT click_id FROM `' . self::TABLE . '` WHERE click_id = ? FOR UPDATE');
        $conn->bind($stmt, 'i', [$clickId]);

        return $conn->fetchOne($stmt) !== null;
    }

    /** Click $clickId refused, by a request at $at (a visit, or a conversion's own request). */
    public static function record(Connection $conn, int $clickId, int $at): void
    {
        try {
            $write = static function () use ($conn, $clickId, $at): void {
                $stmt = $conn->prepareWrite(
                    'INSERT INTO `' . self::TABLE . '` (click_id, refused_at) VALUES (?, ?)'
                        . ' ON DUPLICATE KEY UPDATE refused_at = GREATEST(refused_at, VALUES(refused_at))'
                );
                $conn->bind($stmt, 'ii', [$clickId, max(0, $at)]);
                $conn->executeUpdate($stmt);
            };
            // A lock holder may be stalled. Preserve the refusal in the
            // database so later dispatches see it even after a lock timeout.
            self::whileLocked($conn, $clickId, $write, afterTimeout: $write);
        } catch (\Throwable $e) {
            if (!self::tableMissing($e)) {
                throw $e;
            }
            // Code deployed before the 1.9.80 upgrade has made the table:
            // the visitor goes on. No destination exists until that upgrade.
            error_log('p202 consent: click ' . $clickId . ' withheld consent before the 1.9.80 upgrade created '
                . self::TABLE . ', so that was not stored with it. Run the upgrade.');
        }
    }

    /**
     * The SQL that is 1 when any request of click $click (an SQL
     * expression) refused, else 0: the one reading of the table, for every
     * reader that hands a conversion to an ad platform
     * (Ledger\ConsentWithheld::refusedSql()). A read that fails is the
     * statement's failure, never "no refusal" (CLAUDE.md #11).
     */
    public static function standsSql(string $click): string
    {
        // The table by its name, so the account-scope scan reads it
        // (AccountScopedJoinTest): it has no user_id, a row is keyed by the
        // account's own click, and the caller names that click.
        return "EXISTS (SELECT 1 FROM 202_click_consent_refusals AS cr WHERE cr.click_id = $click)";
    }

    /** Whether any request of click $clickId refused; none did before the upgrade that makes the table. */
    public static function stands(Connection $conn, int $clickId): bool
    {
        // On the write handle: a refusal stored moments ago may not be on a replica yet.
        try {
            $stmt = $conn->prepareWrite('SELECT ' . self::standsSql('?') . ' AS refused');
            $conn->bind($stmt, 'i', [$clickId]);
            $row = $conn->fetchOne($stmt);
        } catch (\Throwable $e) {
            if (self::tableMissing($e)) {
                return false;
            }
            throw $e;
        }

        return $row === null || (int) $row['refused'] !== 0;
    }

    /**
     * Whether a click of $userId's from $address refused since $since, by the
     * click's own time or the refusal's. Any of them, not the latest: a pixel
     * or link that names no click cannot say which visitor there it is, so
     * it may be the one who refused, and a guess would credit them or give
     * their sale to a neighbour. A read that fails is one, logged; none
     * refused before the upgrade that makes the table.
     *
     * @param string $address as the click path stores it (p202StoredVisitorIp())
     */
    public static function standsAtAddress(Connection $conn, string $address, int $userId, int $since): bool
    {
        try {
            $ipIds = StoredAddressIds::of($conn, $address);
            if ($ipIds === []) {
                return false;
            }
            // On the write handle, as stands(). STRAIGHT_JOIN: MariaDB otherwise
            // reads every refusal of the install for a busy address.
            $stmt = $conn->prepareWrite(
                'SELECT EXISTS (SELECT 1 FROM 202_clicks_advance AS a'
                . ' STRAIGHT_JOIN 202_click_consent_refusals AS cr ON (cr.click_id = a.click_id)'
                . ' STRAIGHT_JOIN 202_clicks AS c ON (c.click_id = a.click_id)'
                . ' WHERE a.ip_id IN (' . implode(',', array_fill(0, count($ipIds), '?')) . ') AND c.user_id = ?'
                . ' AND (c.click_time >= ? OR cr.refused_at >= ?)) AS refused'
            );
            $conn->bind($stmt, str_repeat('i', count($ipIds)) . 'iii', [...$ipIds, $userId, $since, $since]);

            $row = $conn->fetchOne($stmt);

            return $row === null || (int) $row['refused'] !== 0;
        } catch (\Throwable $e) {
            if (self::tableMissing($e)) {
                return false;
            }
            error_log('p202 consent: whether a click of user ' . $userId . '\'s from the visitor\'s address refused'
                . ' could not be read (' . $e->getMessage() . '); no click is guessed from the address');

            return true;
        }
    }

    /** Whether $e, or one it wraps, is the server's 1146 for the table. */
    private static function tableMissing(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (
                Connection::isMysqlError($current, 1146, '')
                && preg_match('/\b' . self::TABLE . '\b/', $current->getMessage()) === 1
            ) {
                return true;
            }
        }

        return false;
    }
}
