<?php

declare(strict_types=1);

namespace Prosper202\Conversion\Ledger;

use Api\V3\Controllers\UsersController;
use Prosper202\Database\Connection;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Report\RollupDirty;

/**
 * The currency a ledger row's amount is in (202_conversion_logs.currency).
 *
 * Every row is stamped when it is written, so a later change of the
 * account's currency does not relabel it. The one "none" is '' (UNKNOWN):
 * a row written while the 1.9.80 upgrade had not added the column, or one
 * whose account had no preferences row to read when the upgrade backfilled
 * it. Every reader takes a stored value through read(), which answers a
 * three-letter code or UNKNOWN and nothing else.
 *
 * currency_basis says how the currency is known: written with the row
 * (BASIS_WRITTEN), labelled by the 1.9.80 upgrade with the account's
 * currency at the time (BASIS_UPGRADE), said by the owner (BASIS_OWNER), or
 * taken from the click's time where the account's currency history does not
 * reach back that far (BASIS_BY_CLICK: an amount the click carried, such as
 * its payout, is in the currency of its click). Only rows that are not
 * BASIS_WRITTEN, and unrecorded ones, are the owner's to correct
 * (recordBefore()), a BASIS_BY_CLICK row by its click's time.
 */
final class RowCurrency
{
    public const UNKNOWN = '';

    public const BASIS_WRITTEN = 0;
    public const BASIS_UPGRADE = 1;
    public const BASIS_OWNER = 2;
    public const BASIS_BY_CLICK = 3;

    /** The ledger's currency columns, as a SELECT list names them. */
    public const COLUMNS = 'currency, stated_amount, stated_currency, currency_basis';

    /** Rows one statement of recordBefore() changes. */
    private const BATCH = 20000;

    /** @var \WeakMap<\mysqli, true>|null handles whose table was seen to have the columns */
    private static ?\WeakMap $present = null;

    private function __construct()
    {
    }

    /** A stored currency: its code, or UNKNOWN for anything that is not one. */
    public static function read(mixed $stored): string
    {
        $code = is_string($stored) ? strtoupper(trim($stored)) : '';

        return preg_match('/\A[A-Z]{3}\z/', $code) === 1 ? $code : self::UNKNOWN;
    }

    /** The same for an API answer: the code, or null when unknown. */
    public static function forAnswer(mixed $stored): ?string
    {
        $code = self::read($stored);

        return $code === self::UNKNOWN ? null : $code;
    }

    /**
     * How a row's currency is known, by the name an API answer gives it, or
     * null for a row with none, or with a basis this version does not know:
     * one row never fails the list it is in.
     */
    public static function basisForAnswer(mixed $stored, mixed $basis): ?string
    {
        if (self::read($stored) === self::UNKNOWN) {
            return null;
        }

        return match ((int) $basis) {
            self::BASIS_WRITTEN => 'written',
            self::BASIS_UPGRADE => 'upgrade',
            self::BASIS_OWNER => 'owner',
            self::BASIS_BY_CLICK => 'by_click',
            default => null,
        };
    }

    /**
     * The account's currency now, as every page and report reads it
     * (UsersController::normalizeCurrency()), or UNKNOWN for an account with
     * no preferences row, whose rows the upgrade also leaves unrecorded. Read
     * on the write connection: a ledger writer calls it inside its
     * transaction, after the click's lock. Every reader of the account's
     * currency asks here (or knownOf()), so all read one value.
     */
    public static function ofAccount(Connection $conn, int $userId): string
    {
        $stmt = $conn->prepareWrite('SELECT user_account_currency FROM 202_users_pref WHERE user_id = ? LIMIT 1');
        $conn->bind($stmt, 'i', [$userId]);
        $row = $conn->fetchOne($stmt);

        return $row === null ? self::UNKNOWN : UsersController::normalizeCurrency($row['user_account_currency'] ?? null);
    }

    /**
     * ofAccount() for a caller that has to compare with it: an account with
     * no preferences row throws, never reads as some currency.
     */
    public static function knownOf(Connection $conn, int $userId): string
    {
        $currency = self::ofAccount($conn, $userId);
        if ($currency === self::UNKNOWN) {
            throw new \RuntimeException('account ' . $userId . ' has no preferences row to read its currency from');
        }

        return $currency;
    }

    /** How many of the account's ledger rows have no currency recorded. */
    public static function unrecorded(Connection $conn, int $userId): int
    {
        $stmt = $conn->prepareWrite("SELECT COUNT(*) AS n FROM 202_conversion_logs WHERE user_id = ? AND currency = ''");
        $conn->bind($stmt, 'i', [$userId]);

        return (int) ($conn->fetchOne($stmt)['n'] ?? 0);
    }

    /**
     * Record, on the owner's word, that the account's conversions recorded
     * before $before (and from $since, when given) were in $currency.
     *
     * Only rows whose currency nothing wrote with them change: those the
     * upgrade labelled with the account's currency at the time, those it
     * could not label, and those the owner said before (so a mistake can be
     * said again). A row written with its currency is never touched, though
     * its conversion time is in the range: an import of old conversions
     * says its own. Each changed row is marked BASIS_OWNER.
     *
     * A reversal is in its sale's currency, so it is never chosen by its own
     * time: the reversals of every row the owner has said follow it,
     * whenever they were recorded.
     *
     * In batches, each leaving the selection (the rows it changed now hold
     * $currency on the owner's word), so no write to a conversion waits long;
     * returns how many rows were changed and how many are still to do (above
     * 0 only when $maxBatches ran out: ask again).
     *
     * @return array{stamped: int, left: int}
     */
    public static function recordBefore(
        Connection $conn,
        int $userId,
        string $currency,
        int $before,
        ?int $since = null,
        int $maxBatches = 200
    ): array {
        if (self::read($currency) !== $currency || $currency === self::UNKNOWN) {
            throw new \InvalidArgumentException('"' . $currency . '" is not a currency code');
        }
        if ($since !== null && $since >= $before) {
            throw new \InvalidArgumentException('the range is empty: it starts at or after its end');
        }
        // The owner speaks for the time the history does not know: up to its
        // first recorded entry (a change, or where it begins at the upgrade),
        // never over a known currency. A range wholly past that says nothing.
        $first = $conn->prepareWrite(
            "SELECT MIN(changed_at) AS at FROM 202_currency_changes WHERE user_id = ? AND kind IN ('change', 'upgrade')"
        );
        $conn->bind($first, 'i', [$userId]);
        $known = $conn->fetchOne($first)['at'] ?? null;
        $until = $known !== null ? min($before, (int) $known) : $before;
        if ($since !== null && $since >= $until) {
            return ['stamped' => 0, 'left' => 0];
        }

        // A reversal is never chosen by its own time: it follows its sale, below.
        // Chosen by the time its amount is from: a row's own, or for an
        // amount the click carried (BASIS_BY_CLICK) the click's, which stays
        // its basis so a statement made again chooses it the same way.
        $range = static fn (string $column): string => $column . ' < ?' . ($since !== null ? ' AND ' . $column . ' >= ?' : '');
        $where = ' WHERE user_id = ? AND reverses_conv_id IS NULL'
            . ' AND NOT (currency = ? AND currency_basis IN (' . self::BASIS_OWNER . ', ' . self::BASIS_BY_CLICK . '))'
            . " AND (((currency = '' OR currency_basis IN (" . self::BASIS_UPGRADE . ', ' . self::BASIS_OWNER . '))'
            . ' AND ' . $range('conv_time') . ')'
            . ' OR (currency_basis = ' . self::BASIS_BY_CLICK . ' AND ' . $range('click_time') . '))';
        $bounds = [$until, ...($since !== null ? [$since] : [])];
        $types = 'is' . str_repeat('i', 2 * count($bounds));
        $values = [$userId, $currency, ...$bounds, ...$bounds];

        // The statement joins the account's currency history as the range
        // [$since, $until) it covers, so a conversion recorded later on a
        // click from then takes it too (inForceAt()): every owner entry from
        // $since to its end goes (a later word replaces an earlier one, a
        // wider range a narrower one), its end says $currency, and an entry
        // at $since keeps what was in force just before it.
        $conn->transaction(static function () use ($conn, $userId, $currency, $until, $since): void {
            $earlier = $since !== null ? self::inForceAt($conn, $userId, $since - 1, true)[0] : null;
            $clear = $conn->prepareWrite(
                "DELETE FROM 202_currency_changes WHERE user_id = ? AND kind = 'owner' AND changed_at <= ?"
                . ($since !== null ? ' AND changed_at >= ?' : '')
            );
            $conn->bind($clear, $since !== null ? 'iii' : 'ii', [$userId, $until, ...($since !== null ? [$since] : [])]);
            $conn->executeUpdate($clear);
            $entries = [[$until, $currency]];
            if ($since !== null && $earlier !== null) {
                $entries[] = [$since, $earlier];
            }
            foreach ($entries as [$at, $from]) {
                $stmt = $conn->prepareWrite(
                    'INSERT INTO 202_currency_changes (user_id, changed_at, from_currency, to_currency, kind) VALUES (?, ?, ?, ?, ?)'
                );
                $conn->bind($stmt, 'iisss', [$userId, $at, $from, $currency, 'owner']);
                $conn->executeInsert($stmt);
            }
        });

        // Each batch locks its rows first: a row the ledger gives a currency
        // of its own meanwhile is not written over.
        $stamped = 0;
        for ($batch = 0; $batch < $maxBatches; $batch++) {
            $changed = Connection::retryLockErrors(static fn (): int => $conn->transaction(static function () use (
                $conn,
                $userId,
                $currency,
                $where,
                $types,
                $values
            ): int {
                $rows = $conn->prepareWrite('SELECT conv_id, conv_time FROM 202_conversion_logs' . $where . ' LIMIT ' . self::BATCH . ' FOR UPDATE');
                $conn->bind($rows, $types, $values);
                $times = array_map(static fn (array $r): int => (int) $r['conv_time'], array_column($conn->fetchAll($rows), null, 'conv_id'));
                if ($times === []) {
                    return 0;
                }
                RollupDirty::conversionCurrencies($conn, $userId, $times);
                // By their primary key: any other plan also asks for rows a
                // sale is inserting, which waits for the gaps read above, and
                // one of the two ends in a deadlock.
                // 3 stays 3 (BASIS_BY_CLICK), every other row becomes 2 (BASIS_OWNER).
                $stmt = $conn->prepareWrite('UPDATE 202_conversion_logs FORCE INDEX (PRIMARY) SET currency = ?, currency_basis = IF(currency_basis = 3, 3, 2)'
                    . ' WHERE user_id = ? AND conv_id IN (' . implode(',', array_keys($times)) . ')');
                $conn->bind($stmt, 'si', [$currency, $userId]);
                $changed = $conn->executeUpdate($stmt);
                // The same sales' customer revenue is in the same currency.
                (new MysqlCustomerRepository($conn))->relabelConversionEvents(
                    $userId,
                    array_keys($times),
                    $currency,
                    time()
                );

                return $changed;
            }));
            $stamped += $changed;
            if ($changed < self::BATCH) {
                break;
            }
        }

        $stamped += Connection::retryLockErrors(static fn (): int => $conn->transaction(static function () use (
            $conn,
            $userId
        ): int {
            $pairs = ' FROM 202_conversion_logs r JOIN 202_conversion_logs s'
                . ' ON s.conv_id = r.reverses_conv_id AND s.user_id = r.user_id'
                . ' WHERE r.user_id = ? AND s.currency_basis IN (' . self::BASIS_OWNER . ', ' . self::BASIS_BY_CLICK . ')'
                . ' AND r.currency <> s.currency';
            $rows = $conn->prepareWrite('SELECT r.conv_id, r.conv_time, s.currency' . $pairs . ' FOR UPDATE');
            $conn->bind($rows, 'i', [$userId]);
            $refunds = $conn->fetchAll($rows);
            $times = array_map(
                static fn (array $r): int => (int) $r['conv_time'],
                array_column($refunds, null, 'conv_id')
            );
            if ($times === []) {
                return 0;
            }
            RollupDirty::conversionCurrencies($conn, $userId, $times);
            $follow = $conn->prepareWrite(
                'UPDATE 202_conversion_logs r JOIN 202_conversion_logs s'
                . ' ON s.conv_id = r.reverses_conv_id AND s.user_id = r.user_id'
                . ' SET r.currency = s.currency'
                . ' WHERE r.user_id = ? AND r.conv_id IN (' . implode(',', array_keys($times)) . ')'
            );
            $conn->bind($follow, 'i', [$userId]);
            $changed = $conn->executeUpdate($follow);
            $in = [];
            foreach ($refunds as $refund) {
                $in[(string) $refund['currency']][] = (int) $refund['conv_id'];
            }
            foreach ($in as $code => $ids) {
                (new MysqlCustomerRepository($conn))->relabelConversionEvents($userId, $ids, $code, time());
            }

            return $changed;
        }));

        $left = $conn->prepareWrite('SELECT COUNT(*) AS n FROM 202_conversion_logs' . $where);
        $conn->bind($left, $types, $values);

        return ['stamped' => $stamped, 'left' => (int) ($conn->fetchOne($left)['n'] ?? 0)];
    }

    /**
     * The currency the account counted in at $at, with how that is known:
     * the first entry of its currency history after $at says what it was
     * until then (a change: known; an owner's statement or the start of the
     * history on an upgraded install: correctable, BASIS_BY_CLICK for an
     * amount the click carried and BASIS_UPGRADE for one stated at the
     * conversion). With none after $at it is the account's now.
     *
     * @return array{0: string, 1: int}
     */
    public static function inForceAt(Connection $conn, int $userId, int $at, bool $byClick): array
    {
        try {
            $stmt = $conn->prepareWrite(
                // At one time a recorded change is known, the owner's word
                // comes before where the history begins, and so on in order.
                'SELECT from_currency, kind FROM 202_currency_changes WHERE user_id = ? AND changed_at > ?'
                . " ORDER BY changed_at, CASE kind WHEN 'change' THEN 0 WHEN 'owner' THEN 1 ELSE 2 END, change_id LIMIT 1"
            );
        } catch (\RuntimeException $e) {
            if (!self::historyMissing($e)) {
                throw $e;
            }
            // An install climbing the upgrade ladder has the ledger's
            // columns (1.9.78's rung) before this table (1.9.80's): nothing
            // is known of the history yet, so the account's currency now,
            // marked for the owner to correct, as the upgrade marks it (#35).
            return [self::ofAccount($conn, $userId), $byClick ? self::BASIS_BY_CLICK : self::BASIS_UPGRADE];
        }
        $conn->bind($stmt, 'ii', [$userId, $at]);
        $row = $conn->fetchOne($stmt);
        if ($row === null) {
            return [self::ofAccount($conn, $userId), self::BASIS_WRITTEN];
        }
        $currency = UsersController::normalizeCurrency($row['from_currency'] ?? null);

        return [$currency, (string) $row['kind'] === 'change'
            ? self::BASIS_WRITTEN
            : ($byClick ? self::BASIS_BY_CLICK : self::BASIS_UPGRADE)];
    }

    /**
     * inForceAt() over [$from, $to] (inclusive, null for no bound), as spans
     * in order. What is after the last entry of the account's history is in
     * its currency now, and is left out.
     *
     * @return list<array{from: ?int, to: ?int, currency: string}>
     */
    public static function inForceDuring(Connection $conn, int $userId, ?int $from, ?int $to): array
    {
        try {
            $stmt = $conn->prepareRead(
                'SELECT changed_at, from_currency FROM 202_currency_changes WHERE user_id = ? AND changed_at > ?'
                . " ORDER BY changed_at, CASE kind WHEN 'change' THEN 0 WHEN 'owner' THEN 1 ELSE 2 END, change_id"
            );
        } catch (\RuntimeException $e) {
            if (!self::historyMissing($e)) {
                throw $e;
            }

            return [];
        }
        $conn->bind($stmt, 'ii', [$userId, $from ?? -1]);
        $spans = [];
        $start = $from;
        $last = null;
        foreach ($conn->fetchAll($stmt) as $row) {
            $until = (int) $row['changed_at'];
            if ($until === $last) {
                continue;
            }
            $last = $until;
            $spans[] = ['from' => $start, 'to' => $to === null ? $until - 1 : min($to, $until - 1),
                'currency' => UsersController::normalizeCurrency($row['from_currency'] ?? null)];
            if ($to !== null && $until > $to) {
                break;
            }
            $start = $until;
        }

        return $spans;
    }

    /**
     * Every value the account's ledger rows hold in `currency`, '' for none
     * recorded among them.
     *
     * @return list<string>
     */
    public static function recorded(Connection $conn, int $userId): array
    {
        // Grouped by the key's own columns, so it reads one index entry a currency.
        $stmt = $conn->prepareRead('SELECT currency FROM 202_conversion_logs WHERE user_id = ? GROUP BY user_id, currency');
        $conn->bind($stmt, 'i', [$userId]);

        return array_map(static fn (array $row): string => (string) ($row['currency'] ?? ''), $conn->fetchAll($stmt));
    }

    /**
     * Whether 202_conversion_logs has the currency columns yet. The pixels
     * and postbacks do not wait for the upgrade, so a writer can run before
     * it: then the row is written as before 1.9.80, without a currency, and
     * the upgrade's backfill stamps it. Asked by preparing a statement that
     * names the columns and is never executed, so it reads nothing (and
     * takes no snapshot). Yes is remembered for the handle; no is asked
     * again, since the upgrade can run at any moment. Any failure but the
     * server's "unknown column" is the caller's.
     */
    public static function columnsPresent(Connection $conn): bool
    {
        $handle = $conn->writeConnection();
        if (isset(self::$present[$handle])) {
            return true;
        }
        try {
            $stmt = $conn->prepareWrite('SELECT ' . self::COLUMNS . ' FROM 202_conversion_logs LIMIT 0');
        } catch (\RuntimeException $e) {
            if (!self::columnMissing($e)) {
                throw $e;
            }
            error_log('p202 conversions: the 1.9.80 upgrade has not added the ledger\'s currency columns yet, so'
                . ' conversions are written and read without their currency until it does, and it records them then.'
                . ' Run the upgrade.');

            return false;
        }
        if ($stmt instanceof \mysqli_stmt) {
            $stmt->close();
        }
        self::$present ??= new \WeakMap();
        self::$present[$handle] = true;

        return true;
    }

    /** Whether $e, or one it wraps, is the server's 1146 for the currency history. */
    private static function historyMissing(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (Connection::isMysqlError($current, 1146, '') && str_contains($current->getMessage(), '202_currency_changes')) {
                return true;
            }
        }

        return false;
    }

    /** Whether $e, or one it wraps, is the server's 1054 for one of the currency columns. */
    public static function columnMissing(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (!Connection::isMysqlError($current, 1054, '')) {
                continue;
            }
            foreach (["'currency'", "'stated_amount'", "'stated_currency'", "'currency_basis'"] as $column) {
                if (str_contains($current->getMessage(), $column)) {
                    return true;
                }
            }
        }

        return false;
    }
}
