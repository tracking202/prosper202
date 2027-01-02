<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

/** One column, from a definition or from a server, in one form. */
final readonly class Column
{
    public function __construct(
        public string $name,
        public string $type,
        public bool $nullable,
        /** '=value', 'expression', or null for none; a nullable column's DEFAULT NULL is none. */
        public ?string $default,
        public bool $autoIncrement,
        public bool $onUpdateNow,
        /** Null for a column that holds no text; `utf8mb4_*` where the definition leaves it to the server. */
        public ?string $collation,
        /** Computed from other columns: its expression is not compared, since each server prints its own form of it. */
        public bool $generated = false,
    ) {
    }

    /**
     * From a column of a CREATE TABLE, as SchemaReconciler::requiredColumns() gives it.
     *
     * @throws UnreadableDefinition when it is not in a form this reads to its end
     */
    public static function declared(string $sql, string $tableCollation): self
    {
        $rest = $sql;
        $take = static function (string $pattern) use (&$rest): ?array {
            if (preg_match('/\A' . $pattern . '(?=\s|\z)\s*/is', $rest, $m) !== 1) {
                return null;
            }
            $rest = substr($rest, strlen($m[0]));

            return $m;
        };
        $name = $take('`([^`]+)`');
        $type = $take('([a-z]+(?:\s*\((?:\'(?:[^\']|\'\')*\'|[^\')])*\))?(?:\s+(?:unsigned|signed|zerofill))*)');
        if ($name === null || $type === null) {
            throw new UnreadableDefinition('could not read the column ' . $sql);
        }
        $parsed = ColumnType::parse($type[1]);
        $nullable = true;
        $default = null;
        $increments = $onUpdate = $generated = false;
        $collation = $charset = null;
        $now = '(?:current_timestamp|now)(?:\s*\(\s*\d*\s*\))?';
        while ($rest !== '') {
            if ($take('not\s+null') !== null) {
                $nullable = false;
            } elseif ($take('null') !== null) {
                $nullable = true;
            } elseif ($take('auto_increment') !== null) {
                $increments = true;
            } elseif ($take('on\s+update\s+' . $now) !== null) {
                $onUpdate = true;
            } elseif ($take('comment\s+\'(?:[^\']|\'\')*\'') !== null) {
                continue;
            } elseif (($m = $take('character\s+set\s+([a-z0-9_]+)')) !== null) {
                $charset = strtolower($m[1]);
            } elseif (($m = $take('collate\s+([a-z0-9_]+)')) !== null) {
                $collation = strtolower($m[1]);
            } elseif ($take('default\s+null') !== null) {
                $default = null;
            } elseif (($m = $take('default\s+\'((?:[^\']|\'\')*)\'')) !== null) {
                $default = self::value(str_replace("''", "'", $m[1]), $parsed);
            } elseif (($m = $take('default\s+b\'([01]+)\'')) !== null) {
                $default = '=' . bindec($m[1]);
            } elseif ($take('generated\s+always\s+as\s+(\((?:[^()]|(?1))*\))\s+(?:stored|virtual)') !== null) {
                $generated = true;
            } elseif (($m = $take('default\s+(-?\d+(?:\.\d+)?)')) !== null) {
                $default = self::value($m[1], $parsed);
            } elseif ($take('default\s+' . $now) !== null) {
                $default = 'now';
            } else {
                throw new UnreadableDefinition('could not read "' . $rest . '" in the column ' . $sql);
            }
        }
        if ($collation === null && $charset !== null) {
            $collation = $charset . '_*';
        }

        return new self(
            $name[1],
            $parsed->normal(),
            $nullable,
            $default,
            $increments,
            $onUpdate,
            self::holdsText($parsed) ? $collation ?? $tableCollation : null,
            $generated
        );
    }

    /**
     * From a row of information_schema.COLUMNS. MariaDB quotes a default's
     * text there and writes NULL for none; MySQL gives the text as it is.
     *
     * @param array<string, string|null> $row
     */
    public static function reported(array $row, bool $mariadb): self
    {
        $type = ColumnType::parse((string) $row['COLUMN_TYPE']);
        $extra = strtolower((string) $row['EXTRA']);
        $default = $row['COLUMN_DEFAULT'];
        if ($default !== null) {
            if ($mariadb && $default === 'NULL') {
                $default = null;
            } elseif (preg_match('/\A(?:current_timestamp|now)(?:\(\d*\))?\z/i', $default) === 1) {
                $default = 'now';
            } elseif ($mariadb && preg_match("/\\A'(.*)'\\z/s", $default, $m) === 1) {
                $default = self::value(str_replace("''", "'", $m[1]), $type);
            } elseif (preg_match("/\\Ab'([01]+)'\\z/", $default, $m) === 1) {
                $default = '=' . bindec($m[1]);
            } elseif (($mariadb && !is_numeric($default)) || str_contains($extra, 'default_generated')) {
                // An expression; no definition of ours has one.
                $default = 'expression ' . $default;
            } else {
                $default = self::value($default, $type);
            }
        }

        return new self(
            (string) $row['COLUMN_NAME'],
            $type->normal(),
            $row['IS_NULLABLE'] === 'YES',
            $default,
            str_contains($extra, 'auto_increment'),
            str_contains($extra, 'on update'),
            $row['COLLATION_NAME'] === null || !self::holdsText($type) ? null : strtolower($row['COLLATION_NAME']),
            str_contains($extra, 'stored generated') || str_contains($extra, 'virtual generated')
        );
    }

    /** '0', '0.00' and 0 are one default of a number. */
    private static function value(string $text, ColumnType $type): string
    {
        $isNumber = preg_match('/\A(?:(?:tiny|small|medium|big)?int|decimal|float|double)\z/', $type->name) === 1;

        return '=' . ($isNumber && is_numeric($text) ? (string) (+$text == 0 ? 0 : +$text) : $text);
    }

    private static function holdsText(ColumnType $type): bool
    {
        return preg_match('/\A(?:char|varchar|enum|set|(?:tiny|medium|long)?text)\z/', $type->name) === 1;
    }

    public static function sameCollation(?string $live, ?string $wanted): bool
    {
        return $live === $wanted || ($live !== null && $wanted !== null && str_ends_with($wanted, '_*')
            && str_starts_with($live, substr($wanted, 0, -1)));
    }

    /** @return array<mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param array<mixed> $data
     * @throws \UnexpectedValueException
     */
    public static function fromArray(array $data): self
    {
        return self::fromSaved(new Saved($data));
    }

    /** @throws \UnexpectedValueException */
    public static function fromSaved(Saved $data): self
    {
        return new self(
            $data->string('name'),
            $data->string('type'),
            $data->bool('nullable'),
            $data->stringOrNull('default'),
            $data->bool('autoIncrement'),
            $data->bool('onUpdateNow'),
            $data->stringOrNull('collation'),
            $data->bool('generated')
        );
    }
}
