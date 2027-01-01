<?php

declare(strict_types=1);

namespace Prosper202\Conversion;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * The hashed email addresses and phone numbers a sender stated with a sale
 * (POST /conversions), which the destinations match the buyer by. Kept as
 * SHA-256 digests, never the address or number, on the conversion's own rows:
 * a hash names no LTV customer, so nothing is linked by it.
 *
 * The digest is the sender's: each platform normalises an address its own way
 * before it hashes (Destinations\PiiHash), so a sender may state one per rule
 * and all of them go in the order sent; a platform matches the one it computes
 * and ignores the rest. TikTok is sent the first alone. They are kept for
 * KEEP_DAYS, the longest any destination takes a conversion for, and go sooner
 * with the conversion, its customer or its visitor's consent.
 */
final class ContactHashes
{
    /** The body's fields, and what each is stored as. */
    public const FIELDS = ['hashed_email' => 'email', 'hashed_phone' => 'phone'];

    /** The longest DestinationType::backfillDays(); ContactHashesTest holds the two together. */
    public const KEEP_DAYS = 90;

    /** One per normalisation a platform documents, for a buyer with one address and one number. */
    public const MAX_PER_KIND = 2;

    private const PRUNE_BATCH = 5000;

    private function __construct()
    {
    }

    /**
     * The body's hashes by kind, lower-case hex, as ordered and without repeats.
     * Each field is a string or a list of them; anything but a SHA-256 in hex
     * is an error naming the field, an address in the clear above all.
     *
     * @param array<array-key, mixed> $payload
     * @return array{0: array<string, list<string>>, 1: array<string, string>} the hashes, and the errors by field
     */
    public static function read(array $payload): array
    {
        $hashes = $errors = [];
        foreach (self::FIELDS as $field => $kind) {
            $sent = $payload[$field] ?? null;
            if ($sent === null) {
                continue;
            }
            $list = is_array($sent) && array_is_list($sent) ? $sent : [$sent];
            if ($list === [] || count($list) > self::MAX_PER_KIND) {
                $errors[$field] = 'must be one SHA-256 in hex, or a list of 1 to ' . self::MAX_PER_KIND;
                continue;
            }
            foreach ($list as $value) {
                if (!is_string($value) || preg_match('/\A[0-9a-fA-F]{64}\z/D', $value) !== 1) {
                    $errors[$field] = 'must be a SHA-256 written as 64 hex characters'
                        . (is_string($value) && preg_match('/@|\A\+?[0-9 ().-]{7,20}\z/', $value) === 1
                            ? ': hash the ' . ($kind === 'email' ? 'address' : 'number') . ' before you send it' : '');
                    unset($hashes[$kind]);
                    continue 2;
                }
                $hashes[$kind][] = strtolower($value);
            }
            $hashes[$kind] = array_values(array_unique($hashes[$kind]));
        }

        return [$hashes, $errors];
    }

    /**
     * Store them with the conversion just inserted, in its transaction.
     *
     * @param array<string, list<string>> $hashes read()'s
     */
    public static function store(Connection $conn, int $userId, int $convId, array $hashes, int $now): void
    {
        foreach ($hashes as $kind => $digests) {
            foreach ($digests as $position => $digest) {
                $stmt = $conn->prepareWrite('INSERT INTO 202_conversion_contact_hashes'
                    . ' (conv_id, kind, digest, position, user_id, stored_at)'
                    . ' VALUES (?, ?, ?, ?, ?, ?)');
                $conn->bind($stmt, 'issiii', [$convId, $kind, (string) hex2bin($digest), $position, $userId, $now]);
                $conn->executeUpdate($stmt);
            }
        }
    }

    /**
     * A conversion's hashes by kind, in the order sent; none before the 1.9.80 upgrade. $current
     * reads them locked, for the check made as a delivery is handed over.
     *
     * @return array{email: list<string>, phone: list<string>}
     */
    public static function of(Connection $conn, int $userId, int $convId, bool $current = false): array
    {
        $found = ['email' => [], 'phone' => []];
        $rows = self::ifThere(static function () use ($conn, $userId, $convId, $current): array {
            $stmt = $conn->prepareWrite('SELECT kind, LOWER(HEX(digest)) AS hash FROM 202_conversion_contact_hashes'
                . ' WHERE conv_id = ? AND user_id = ? ORDER BY kind, position'
                    . ($current ? ' LOCK IN SHARE MODE' : ''));
            $conn->bind($stmt, 'ii', [$convId, $userId]);

            return $conn->fetchAll($stmt);
        }, []);
        foreach ($rows as $row) {
            $found[(string) $row['kind']][] = (string) $row['hash'];
        }

        return $found;
    }

    /** The account's conversions one of these digests was stated with, as clicks. @return list<int> */
    public static function clicksOf(Connection $conn, int $userId, string $digest): array
    {
        return array_map(
            static fn (array $row): int => (int) $row['click_id'],
            self::ifThere(static function () use ($conn, $userId, $digest): array {
                $stmt = $conn->prepareWrite('SELECT DISTINCT cl.click_id FROM 202_conversion_contact_hashes AS h'
                    . ' JOIN 202_conversion_logs AS cl ON cl.conv_id = h.conv_id AND cl.user_id = h.user_id'
                    . ' WHERE h.user_id = ? AND h.digest = ?');
                $conn->bind($stmt, 'is', [$userId, (string) hex2bin($digest)]);

                return $conn->fetchAll($stmt);
            }, [])
        );
    }

    /**
     * Take the hashes off every conversion of the account whose $column
     * (conv_id, click_id or customer_id) is one of $ids, in the caller's
     * transaction: the sale was deleted, the visitor withdrew or the customer
     * was erased.
     *
     * @param 'conv_id'|'click_id'|'customer_id' $column
     * @param list<int> $ids
     */
    public static function forget(Connection $conn, int $userId, string $column, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        if (!in_array($column, ['conv_id', 'click_id', 'customer_id'], true)) {
            throw new \InvalidArgumentException('conversions are not chosen by ' . $column);
        }
        // Found without a lock: a locking read of a click with no conversions would hold the gap its next one goes in.
        self::ifThere(static function () use ($conn, $userId, $column, $ids): void {
            if ($column !== 'conv_id') {
                $stmt = $conn->prepareWrite('SELECT DISTINCT cl.conv_id FROM 202_conversion_logs AS cl'
                    . ' JOIN 202_conversion_contact_hashes AS h ON h.conv_id = cl.conv_id AND h.user_id = cl.user_id'
                    . ' WHERE cl.user_id = ? AND cl.' . $column . ' IN (' . implode(
                        ',',
                        array_map('intval', $ids)
                    ) . ')');
                $conn->bind($stmt, 'i', [$userId]);
                $ids = array_column($conn->fetchAll($stmt), 'conv_id');
            }
            foreach ($ids as $convId) {
                $stmt = $conn->prepareWrite('DELETE FROM 202_conversion_contact_hashes'
                    . ' WHERE user_id = ? AND conv_id = ?');
                $conn->bind($stmt, 'ii', [$userId, (int) $convId]);
                $conn->executeUpdate($stmt);
            }
        }, null);
    }

    /** Delete those older than KEEP_DAYS, an account at a time; how many went. */
    public static function prune(Connection $conn, int $now): int
    {
        $before = $now - self::KEEP_DAYS * 86400;

        return self::ifThere(static function () use ($conn, $before): int {
            $stmt = $conn->prepareWrite('SELECT DISTINCT user_id FROM 202_conversion_contact_hashes'
                . ' WHERE stored_at < ?');
            $conn->bind($stmt, 'i', [$before]);
            $gone = 0;
            foreach ($conn->fetchAll($stmt) as $row) {
                do {
                    $stmt = $conn->prepareWrite('DELETE FROM 202_conversion_contact_hashes'
                        . ' WHERE user_id = ? AND stored_at < ? ORDER BY stored_at LIMIT ' . self::PRUNE_BATCH);
                    $conn->bind($stmt, 'ii', [(int) $row['user_id'], $before]);
                    $gone += $n = $conn->executeUpdate($stmt);
                } while ($n === self::PRUNE_BATCH);
            }

            return $gone;
        }, 0);
    }

    /**
     * $work's answer, or $none while the 1.9.80 upgrade has not made the table.
     *
     * @template T
     * @param callable(): T $work
     * @param T $none
     * @return T
     */
    private static function ifThere(callable $work, mixed $none): mixed
    {
        try {
            return $work();
        } catch (\RuntimeException $e) {
            for ($current = $e; $current !== null; $current = $current->getPrevious()) {
                if (
                    Connection::isMysqlError($current, 1146, '')
                    && str_contains($current->getMessage(), TableRegistry::CONVERSION_CONTACT_HASHES)
                ) {
                    return $none;
                }
            }
            throw $e;
        }
    }
}
