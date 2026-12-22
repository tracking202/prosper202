<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * Each operator's address list as the cron job last read it
 * (202_assistant_ranges, MiscTables::assistantRanges()), one row per
 * operator, written only by AssistantRangeRefresh. A failed read or write
 * throws (Connection), and a row that does not read throws too: an unread
 * list must not read as an empty one.
 *
 * @phpstan-type Row array{list: ?AssistantRangeList, fetched_at: int, attempted_at: int, failure: ?string}
 */
final class AssistantRangeStore
{
    public const FAILURE_CHARACTERS = 255;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * The operator's row: its list (null when no fetch has succeeded), when
     * that list was fetched, and when the last attempt was made and what it
     * failed with. Null when the operator has no row.
     *
     * @return Row|null
     */
    public function read(string $operator): ?array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT prefixes, creation_time, fetched_at, attempted_at, failure FROM ' . TableRegistry::ASSISTANT_RANGES
            . ' WHERE operator = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 's', [$operator]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }

        $list = null;
        if ($row['prefixes'] !== null) {
            $where = TableRegistry::ASSISTANT_RANGES . ' row "' . $operator . '"';
            try {
                $prefixes = json_decode(self::text($row['prefixes'], 'prefixes') ?? '', true, 4, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new \UnexpectedValueException("$where: prefixes is not JSON: " . $e->getMessage());
            }
            if (!is_array($prefixes) || !array_is_list($prefixes)) {
                throw new \UnexpectedValueException("$where: prefixes is not a list");
            }
            try {
                $list = AssistantRangeList::fromPrefixes($prefixes, self::text($row['creation_time'], 'creation_time'));
            } catch (\UnexpectedValueException $e) {
                throw new \UnexpectedValueException("$where: " . $e->getMessage());
            }
        }

        return [
            'list' => $list,
            'fetched_at' => self::number($row['fetched_at'], 'fetched_at'),
            'attempted_at' => self::number($row['attempted_at'], 'attempted_at'),
            'failure' => self::text($row['failure'], 'failure'),
        ];
    }

    /**
     * Whether the operator's stored list holds $address, and when the list
     * was fetched; null when there is none. read()'s list gives the same
     * answer, but it checks every entry again: 4 ms for a list of a thousand,
     * where a click may add 5 in all. The entries were checked when stored.
     *
     * @return array{holds: bool, fetched_at: int}|null
     */
    public function holds(string $operator, string $address): ?array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT prefixes, fetched_at FROM ' . TableRegistry::ASSISTANT_RANGES . ' WHERE operator = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 's', [$operator]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null || $row['prefixes'] === null) {
            return null;
        }
        $prefixes = json_decode((string) self::text($row['prefixes'], 'prefixes'), true, 2);
        if (!is_array($prefixes)) {
            throw new \UnexpectedValueException(TableRegistry::ASSISTANT_RANGES . ' row "' . $operator
                . '": prefixes is not a list of prefixes: ' . json_last_error_msg());
        }

        return [
            'holds' => array_intersect(AssistantRangeList::networksHolding($address), $prefixes) !== [],
            'fetched_at' => self::number($row['fetched_at'], 'fetched_at'),
        ];
    }

    public function recordSuccess(string $operator, AssistantRangeList $list, int $at): void
    {
        $prefixes = json_encode($list->prefixes(), JSON_UNESCAPED_SLASHES);
        if (!is_string($prefixes)) {
            throw new \RuntimeException('the ' . $operator . ' list could not be encoded: ' . json_last_error_msg());
        }
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO ' . TableRegistry::ASSISTANT_RANGES
            . ' (operator, prefixes, creation_time, fetched_at, attempted_at, failure) VALUES (?, ?, ?, ?, ?, NULL)'
            . ' ON DUPLICATE KEY UPDATE prefixes = VALUES(prefixes), creation_time = VALUES(creation_time),'
            . ' fetched_at = VALUES(fetched_at), attempted_at = VALUES(attempted_at), failure = NULL'
        );
        $this->conn->bind($stmt, 'sssii', [$operator, $prefixes, $list->creationTime, $at, $at]);
        $this->conn->executeUpdate($stmt);
    }

    /** A failed fetch: the list kept is left as it is. */
    public function recordFailure(string $operator, int $at, string $failure): void
    {
        $failure = mb_substr($failure, 0, self::FAILURE_CHARACTERS);
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO ' . TableRegistry::ASSISTANT_RANGES
            . ' (operator, prefixes, creation_time, fetched_at, attempted_at, failure) VALUES (?, NULL, NULL, 0, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE attempted_at = VALUES(attempted_at), failure = VALUES(failure)'
        );
        $this->conn->bind($stmt, 'sis', [$operator, $at, $failure]);
        $this->conn->executeUpdate($stmt);
    }

    private static function text(mixed $value, string $column): ?string
    {
        if ($value === null || is_string($value)) {
            return $value;
        }
        throw new \UnexpectedValueException(TableRegistry::ASSISTANT_RANGES . '.' . $column . ' was read as '
            . get_debug_type($value) . ', not text');
    }

    private static function number(mixed $value, string $column): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]{1,10}$/D', $value) === 1) {
            return (int) $value;
        }
        throw new \UnexpectedValueException(TableRegistry::ASSISTANT_RANGES . '.' . $column . ' was read as '
            . get_debug_type($value) . ', not a number');
    }
}
