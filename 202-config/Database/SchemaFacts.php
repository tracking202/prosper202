<?php

declare(strict_types=1);

namespace Prosper202\Database;

/**
 * Which table or column a failure is about, asked of the schema and never
 * of the server's words (CLAUDE.md #34): they follow its lc_messages, and
 * a message can repeat a name the statement merely mentions. A reader that
 * answers for the window between a deploy and its upgrade (a table or
 * column the upgrade makes) asks here, on the errno that says "missing",
 * whether the thing it needs is in this database.
 *
 * A schema that cannot be read answers false: the caller then passes the
 * failure on, as for any other.
 */
final class SchemaFacts
{
    /** Whether $e is the server's 1146 and $table is not in this database. */
    public static function tableMissing(Connection|\mysqli $db, \Throwable $e, string $table): bool
    {
        if (!Connection::isMysqlError($e, 1146)) {
            return false;
        }

        return self::ask($db, 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]) === 0;
    }

    /** Whether $e is the server's 1054 and one of $columns is not on $table. */
    public static function columnMissing(Connection|\mysqli $db, \Throwable $e, string $table, string ...$columns): bool
    {
        if ($columns === [] || !Connection::isMysqlError($e, 1054)) {
            return false;
        }
        $marks = implode(', ', array_fill(0, count($columns), '?'));
        $found = self::ask(
            $db,
            "SELECT COUNT(DISTINCT COLUMN_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN ($marks)",
            [$table, ...$columns]
        );

        return $found !== null && $found < count(array_unique($columns));
    }

    /** @param list<string> $values */
    private static function ask(Connection|\mysqli $db, string $sql, array $values): ?int
    {
        $conn = $db instanceof Connection ? $db : new Connection($db);
        try {
            $stmt = $conn->prepareWrite($sql);
            $conn->bind($stmt, str_repeat('s', count($values)), $values);
            $row = $conn->fetchOne($stmt);
        } catch (\Throwable) {
            return null;
        }
        $count = $row === null ? null : array_values($row)[0] ?? null;

        return is_numeric($count) ? (int) $count : null;
    }
}
