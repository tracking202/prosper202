<?php

declare(strict_types=1);

namespace Prosper202\Database;

/**
 * A signed-in page's statements: each one prepared, its values bound, its
 * failure thrown (a QueryException no page catches is the database error
 * page, recorded: p202PageUncaught()).
 *
 * The rows hold text, as mysqli's query() gives them: a prepared read gives
 * numbers as numbers, and the pages compare a column with '1' and hand it to
 * htmlentities() under strict_types. (A DOUBLE is written as PHP writes one;
 * no table these pages read has such a column.)
 */
final class PageQueries
{
    public readonly Connection $connection;

    public function __construct(\mysqli $db)
    {
        $this->connection = new Connection($db);
    }

    /**
     * @param list<mixed> $values
     * @return list<array<string, ?string>>
     */
    public function rows(string $sql, string $types = '', array $values = []): array
    {
        return array_map(self::text(...), $this->connection->fetchAll($this->bound($sql, $types, $values)));
    }

    /**
     * @param list<mixed> $values
     * @return array<string, ?string>|null
     */
    public function row(string $sql, string $types = '', array $values = []): ?array
    {
        $row = $this->connection->fetchOne($this->bound($sql, $types, $values));

        return $row === null ? null : self::text($row);
    }

    /**
     * Runs a write and answers how many rows it changed.
     *
     * @param list<mixed> $values
     */
    public function write(string $sql, string $types = '', array $values = []): int
    {
        return $this->connection->executeUpdate($this->bound($sql, $types, $values));
    }

    /**
     * Runs an INSERT and answers the row's id.
     *
     * @param list<mixed> $values
     */
    public function insert(string $sql, string $types = '', array $values = []): int
    {
        return $this->connection->executeInsert($this->bound($sql, $types, $values));
    }

    /**
     * On the primary, reads as well: a page shows what it has just written.
     *
     * @param list<mixed> $values
     * @return \mysqli_stmt
     */
    private function bound(string $sql, string $types, array $values)
    {
        $stmt = $this->connection->prepareWrite($sql);
        $this->connection->bind($stmt, $types, $values);

        return $stmt;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, ?string>
     */
    private static function text(array $row): array
    {
        return array_map(static fn (mixed $value): ?string => $value === null ? null : (string) $value, $row);
    }
}
