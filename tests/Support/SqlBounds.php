<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Whether what a statement reads is bounded by what it asks for: a LIMIT with
 * nothing to group or sum before it; or conditions every row has to meet (no
 * OR, no outer join's ON) that give a value to every column of a PRIMARY or
 * UNIQUE key of one of its tables, as the installer declares them, or to its
 * click_id, whose rows are one click's visits. Each SELECT of the statement
 * is asked on its own.
 *
 * It does not see the plan: a LIMIT behind a sort, a join that multiplies the
 * one row, a value no index serves. ANALYZE on a full table shows those.
 */
final class SqlBounds
{
    /** A derived table that holds one row. */
    private const ONE_ROW = '`one row`';

    /** @param array<string, list<list<string>>> $keys table => its PRIMARY and UNIQUE keys' columns */
    public function __construct(private readonly array $keys)
    {
    }

    /** @param array<string, string> $files the tree: its CREATE TABLEs in 202-config/Database/Tables */
    public static function ofSchema(array $files): self
    {
        $keys = [];
        foreach ($files as $path => $source) {
            if (!str_starts_with($path, '202-config/Database/Tables/')) {
                continue;
            }
            foreach (AssembledStrings::of($source) as $string) {
                if (preg_match('/CREATE TABLE IF NOT EXISTS\s+`?(\w+)`?\s*\((.*)/is', $string['text'], $table) !== 1) {
                    continue;
                }
                preg_match_all('/(?:PRIMARY KEY|UNIQUE (?:KEY|INDEX)\s+`?\w+`?)\s*\(((?:[^()]|\([^()]*\))*)\)/i', $table[2], $found);
                foreach ($found[1] as $columns) {
                    preg_match_all('/`?(\w+)`?\s*(?:\(\d+\))?\s*(?:ASC|DESC)?\s*(?:,|$)/i', $columns, $names);
                    $keys[strtolower($table[1])][] = array_map('strtolower', $names[1]);
                }
            }
        }

        return new self($keys);
    }

    /** @return array<string, list<list<string>>> */
    public function keys(): array
    {
        return $this->keys;
    }

    /**
     * @param array{text: string, calls: list<array{class: string, method: string, offset: int}>} $string from AssembledStrings
     * @return list<string> each SELECT, UPDATE or DELETE of it that nothing bounds, subqueries on their own
     */
    public function unbounded(array $string): array
    {
        $sql = $string['text'];
        // One click's visit, read as a derived table of one row.
        foreach (array_reverse($string['calls']) as $call) {
            if (in_array($call['class'], ['Prosper202\\Click\\LatestVisit', 'Prosper202\\Click\\FirstVisit'], true) && $call['method'] === 'of') {
                $sql = substr_replace($sql, self::ONE_ROW, $call['offset'], 1);
            }
        }
        $found = [];
        foreach (self::blocks($sql) as $block) {
            if (!$this->bounded($block)) {
                $found[] = trim(self::replace('/\s+/', ' ', str_replace(AssembledStrings::UNREAD, '…', $block)));
            }
        }

        return $found;
    }

    /** @return list<string> the statement and each subquery, a subquery cut out of what holds it as `(…)` */
    private static function blocks(string $sql): array
    {
        $blocks = [];
        while (self::has('/\(\s*SELECT\b/i', $sql)) {
            self::read(preg_match_all('/\(\s*SELECT\b/i', $sql, $m, PREG_OFFSET_CAPTURE));
            $open = end($m[0])[1];
            $depth = 0;
            for ($i = $open; $i < strlen($sql); $i++) {
                $depth += $sql[$i] === '(' ? 1 : ($sql[$i] === ')' ? -1 : 0);
                if ($depth === 0) {
                    break;
                }
            }
            $blocks[] = substr($sql, $open + 1, $i - $open - 1);
            $sql = substr($sql, 0, $open) . AssembledStrings::UNREAD . substr($sql, $i + 1);
        }
        foreach (self::read(preg_split('/\bUNION(?:\s+ALL)?\b/i', $sql)) as $part) {
            $blocks[] = $part;
        }

        return $blocks;
    }

    private function bounded(string $block): bool
    {
        if (!self::has('/\b(?:SELECT|DELETE|UPDATE)\b/i', $block) || self::has('/\A\s*INSERT\b(?!.*\bSELECT\b)/is', $block)) {
            return true;
        }
        // A LIMIT stops a read that answers row by row, not one that groups or sums first.
        $folds = self::has('/\b(?:GROUP\s+BY|DISTINCT)\b|\b(?:COUNT|SUM|AVG|MIN|MAX|GROUP_CONCAT|STD\w*|VAR\w*|BIT_\w+)\s*\(/i', $block);
        if (!$folds && self::has('/\bLIMIT\s+(?:\d+|\?|\x00|:\w+)/i', $block)) {
            return true;
        }
        if (self::has('/\bFROM\s+' . self::ONE_ROW . '/i', $block)) {
            return true;
        }
        if (!self::has('/\bFROM\b|\A\s*UPDATE\s/i', $block)) {
            return true;
        }
        // The tables: from FROM (or UPDATE) to the conditions, joined by JOIN or a comma.
        $from = self::part('/\b(?:FROM|UPDATE)\s.*?(?=\bWHERE\b|\bSET\b|\bGROUP BY\b|\bORDER BY\b|\z)/is', $block);
        $tables = self::each('/(?:\b(?:FROM|JOIN|UPDATE)|,)\s+(`?\w+`?|\x00)(?:\s+(?:AS\s+)?(?!(?:LEFT|INNER|CROSS|STRAIGHT_JOIN|JOIN|ON|USING|FORCE|USE|IGNORE)\b)`?(\w+)`?)?/i', $from);
        $named = [];
        foreach ($tables as $table) {
            $name = strtolower(trim($table[1], '`'));
            $named[strtolower($table[2] ?? '') ?: $name] = $name;
        }
        // What every row read has to meet: the WHERE and the ON of inner joins. An outer join's ON keeps the row.
        $conditions = self::part('/\bWHERE\b.*?(?=\bGROUP BY\b|\bORDER BY\b|\bHAVING\b|\z)/is', $block);
        foreach (self::each('/(\b(?:LEFT|RIGHT)\s+(?:OUTER\s+)?)?\bJOIN\b(.*?)(?=\b(?:LEFT|RIGHT|INNER|CROSS)\b|\bJOIN\b|\z)/is', $from) as $join) {
            if ($join[1] === '') {
                $conditions .= ' AND ' . self::part('/\bON\b.*/is', $join[2]);
            }
        }
        $conditions = self::withoutEither($conditions);
        $column = '(?:(`?\w+`?|\x00)\s*\.\s*)?`?(\w+)`?';
        $value = '(?:\?|\x00|:\w+|[\'"]|\d|CAST\b|UNHEX\b|' . $column . ')';
        $equal = [];
        foreach (self::each('/' . $column . '\s*(?:=|<=>|IN\s*\()\s*(' . $value . ')/is', $conditions) as $c) {
            // Two columns of tables of this statement are a join, not a value.
            $other = strtolower(trim((string) ($c[4] ?? ''), '`'));
            if ($other === '' || !isset($named[$other])) {
                $equal[strtolower(trim($c[1], '`'))][] = strtolower($c[2]);
            }
        }
        foreach ($named as $alias => $name) {
            $columns = array_merge($equal[$alias] ?? [], $equal[''] ?? [], $equal[AssembledStrings::UNREAD] ?? []);
            foreach ([...($this->keys[$name] ?? []), ['click_id']] as $key) {
                if (array_diff($key, $columns) === []) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The conditions every row has to meet: a group that holds an OR is cut out, and an OR outside every group leaves none. */
    private static function withoutEither(string $conditions): string
    {
        // An IN's list keeps its parenthesis (as \x01), a group without an OR loses it, innermost first.
        do {
            $before = $conditions;
            $conditions = self::replace('/\bIN\s*\(([^()]*)\)/i', "IN \x01\$1 ", $conditions);
            $conditions = self::replace('/\([^()]*(?:\b(?:OR|XOR)\b|\|\|)[^()]*\)/i', ' ', $conditions);
            $conditions = self::replace('/\bNOT\s*\([^()]*\)/i', ' ', $conditions);
            $conditions = self::replace('/\(([^()]*)\)/', ' $1 ', $conditions);
        } while ($conditions !== $before);

        return self::has('/\b(?:OR|XOR)\b|\|\|/i', $conditions) ? '' : strtr($conditions, "\x01", '(');
    }

    private static function has(string $pattern, string $text): bool
    {
        return self::read(preg_match($pattern, $text)) === 1;
    }

    private static function part(string $pattern, string $text): string
    {
        return self::read(preg_match($pattern, $text, $m)) === 1 ? $m[0] : '';
    }

    /** @return list<array<int, string>> */
    private static function each(string $pattern, string $text): array
    {
        self::read(preg_match_all($pattern, $text, $m, PREG_SET_ORDER));

        return $m;
    }

    private static function replace(string $pattern, string $by, string $text): string
    {
        return self::read(preg_replace($pattern, $by, $text));
    }

    /** A pattern that failed (a backtrack limit) is not one that did not match. */
    private static function read(mixed $answer): mixed
    {
        if ($answer === false || $answer === null) {
            throw new \RuntimeException('SqlBounds could not read a statement: ' . preg_last_error_msg());
        }

        return $answer;
    }
}
