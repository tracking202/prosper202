<?php

declare(strict_types=1);

namespace Prosper202\Audit;

/**
 * What an INSERT, REPLACE, UPDATE or DELETE writes: its tables, the columns
 * it names, and the values that say which row. Reads nothing it is not sure
 * of: a part it cannot read is left out of the answer, never guessed, and
 * the write itself is always answered.
 */
final class WriteStatement
{
    /**
     * @param array<string, list<string>> $targets each table written => its columns, lower-cased
     * @param array<string, int|string|null> $placed column => the value it is given or held to; an int is a
     *        placeholder's position, a string is the literal, null is NULL
     */
    private function __construct(
        public readonly string $action,
        public readonly array $targets,
        public readonly array $placed,
        public readonly bool $oneRow
    ) {
    }

    /** @return self|null null when the statement writes no rows */
    public static function read(string $sql): ?self
    {
        if (preg_match('~\A(?:\s+|\(|/\*.*?\*/|(?:--\s|#)[^\n]*(?:\n|\z))*(INSERT|REPLACE|UPDATE|DELETE|WITH|TRUNCATE)\b~is', $sql, $m) !== 1) {
            return null;
        }
        $verb = strtoupper($m[1]);
        $tokens = self::tokens($sql, $verb === 'INSERT' || $verb === 'REPLACE');
        $at = 0;
        if ($verb === 'WITH') {
            // The statement after its common tables: the first write word outside parentheses.
            $depth = 0;
            for ($i = 0, $n = count($tokens); $i < $n; $i++) {
                $depth += self::nesting($tokens[$i]);
                if ($depth === 0 && in_array(self::word($tokens[$i]), ['INSERT', 'REPLACE', 'UPDATE', 'DELETE'], true)) {
                    $verb = self::word($tokens[$i]);
                    $at = $i;
                    break;
                }
            }
            if ($verb === 'WITH') {
                return null;
            }
        } else {
            while (isset($tokens[$at]) && self::word($tokens[$at]) !== $verb) {
                $at++;
            }
        }
        $tokens = array_slice($tokens, $at + 1);

        return match ($verb) {
            'UPDATE' => self::update($tokens),
            'DELETE' => self::delete($tokens),
            'TRUNCATE' => new self(AuditRecord::DELETE, self::tablesIn($tokens), [], false),
            default => self::insert($tokens),
        };
    }

    /**
     * @param list<array{string, string|int}> $tokens
     */
    private static function insert(array $tokens): self
    {
        $i = 0;
        while (in_array(self::word($tokens[$i] ?? null), ['LOW_PRIORITY', 'DELAYED', 'HIGH_PRIORITY', 'IGNORE', 'INTO'], true)) {
            $i++;
        }
        [$table, $i] = self::name($tokens, $i);
        $columns = [];
        $placed = [];
        $oneRow = false;
        if (self::is($tokens, $i, '(') && self::word($tokens[$i + 1] ?? null) !== 'SELECT') {
            for ($i++; isset($tokens[$i]) && !self::is($tokens, $i, ')'); $i++) {
                $column = self::column($tokens[$i]);
                if ($column !== null) {
                    $columns[] = $column;
                }
            }
            $i++;
        }
        if (in_array(self::word($tokens[$i] ?? null), ['VALUES', 'VALUE'], true)) {
            $values = self::group($tokens, $i + 1, $after);
            $oneRow = !self::is($tokens, $after, ',');
            if (count($values) === count($columns)) {
                foreach ($values as $k => $value) {
                    if (count($value) === 1 && self::isValue($value[0])) {
                        $placed[$columns[$k]] = self::value($value[0]);
                    }
                }
            }
        } elseif (self::word($tokens[$i] ?? null) === 'SET') {
            $oneRow = true;
            foreach (self::assignments($tokens, $i + 1) as [, $column, $value]) {
                $columns[] = $column;
                if ($value !== null) {
                    $placed[$column] = self::value($value);
                }
            }
        }

        return new self(
            AuditRecord::CREATE,
            $table === null ? ['' => $columns] : [$table => array_values(array_unique($columns))],
            $placed,
            $oneRow
        );
    }

    /** @param list<array{string, string|int}> $tokens */
    private static function update(array $tokens): self
    {
        $set = self::find($tokens, 'SET', 0);
        $names = self::tablesBefore($tokens, $set ?? count($tokens));
        $first = array_key_first($names) === null ? '' : $names[array_key_first($names)];
        $targets = [];
        if ($set !== null) {
            foreach (self::assignments($tokens, $set + 1) as [$qualifier, $column]) {
                $table = $qualifier === null ? $first : ($names[$qualifier] ?? $first);
                $targets[$table][] = $column;
            }
        }
        $targets = $targets === [] ? [$first => []] : array_map(
            static fn (array $columns): array => array_values(array_unique($columns)),
            $targets
        );

        return new self(AuditRecord::UPDATE, $targets, self::heldTo($tokens, $set ?? 0), false);
    }

    /** @param list<array{string, string|int}> $tokens */
    private static function delete(array $tokens): self
    {
        $from = self::find($tokens, 'FROM', 0) ?? 0;
        $using = self::find($tokens, 'USING', $from);
        $where = self::find($tokens, 'WHERE', $from) ?? count($tokens);
        $named = array_filter(
            array_slice($tokens, 0, $from),
            static fn (array $t): bool => !in_array(self::word($t), ['LOW_PRIORITY', 'QUICK', 'IGNORE', 'HISTORY'], true)
        );
        if ($using !== null) {
            $named = array_slice($tokens, $from + 1, $using - $from - 1);
        }
        $names = self::tablesBefore(array_slice($tokens, ($using ?? $from) + 1), $where - ($using ?? $from) - 1);
        $targets = [];
        foreach ($named as $token) {
            $name = self::column($token);
            if ($name !== null && isset($names[$name])) {
                $targets[$names[$name]] = [];
            }
        }
        if ($targets === []) {
            $targets[$names[array_key_first($names) ?? ''] ?? ''] = [];
        }

        return new self(AuditRecord::DELETE, $targets, self::heldTo($tokens, $from), false);
    }

    /**
     * The columns a WHERE holds to one value: `column = value` joined by AND
     * and nothing else, at the top level.
     *
     * @param list<array{string, string|int}> $tokens
     * @return array<string, int|string|null>
     */
    private static function heldTo(array $tokens, int $after): array
    {
        $where = self::find($tokens, 'WHERE', $after);
        if ($where === null) {
            return [];
        }
        $held = [];
        $depth = 0;
        $starts = true;
        for ($i = $where + 1, $n = count($tokens); $i < $n; $i++) {
            $word = self::word($tokens[$i]);
            if ($depth === 0 && in_array($word, ['ORDER', 'LIMIT', 'RETURNING'], true)) {
                break;
            }
            if ($depth === 0 && in_array($word, ['OR', 'XOR', '|'], true)) {
                return [];
            }
            $depth += self::nesting($tokens[$i]);
            if ($starts && $depth === 0) {
                [, $column, $next] = self::reference($tokens, $i);
                if (
                    $column !== null && self::is($tokens, $next, '=') && isset($tokens[$next + 1])
                    && self::isValue($tokens[$next + 1])
                    && in_array(self::word($tokens[$next + 2] ?? null), ['AND', 'ORDER', 'LIMIT', 'RETURNING', '', ';'], true)
                ) {
                    $held[$column] ??= self::value($tokens[$next + 1]);
                }
            }
            $starts = $depth === 0 && $word === 'AND';
        }

        return $held;
    }

    /**
     * `[t.]column = value` pairs, separated by commas, up to the WHERE.
     *
     * @param list<array{string, string|int}> $tokens
     * @return list<array{string|null, string, array{string, string|int}|null}>
     */
    private static function assignments(array $tokens, int $i): array
    {
        $found = [];
        $depth = 0;
        $starts = true;
        for ($n = count($tokens); $i < $n; $i++) {
            $word = self::word($tokens[$i]);
            if ($depth === 0 && in_array($word, ['WHERE', 'ORDER', 'LIMIT', 'ON', 'RETURNING'], true)) {
                break;
            }
            if ($starts) {
                [$qualifier, $column, $next] = self::reference($tokens, $i);
                if ($column !== null && self::is($tokens, $next, '=')) {
                    $value = $tokens[$next + 1] ?? null;
                    $alone = !isset($tokens[$next + 2]) || self::is($tokens, $next + 2, ',')
                        || in_array(self::word($tokens[$next + 2]), ['WHERE', 'ORDER', 'LIMIT', 'ON', ';'], true);
                    $found[] = [$qualifier, $column, $value !== null && $alone && self::isValue($value) ? $value : null];
                    $i = $next;
                }
            }
            $depth += self::nesting($tokens[$i]);
            $starts = $depth === 0 && self::is($tokens, $i, ',');
        }

        return $found;
    }

    /**
     * The tables named before $end: alias (or name) => table.
     *
     * @param list<array{string, string|int}> $tokens
     * @return array<string, string>
     */
    private static function tablesBefore(array $tokens, int $end): array
    {
        $names = [];
        $expects = true;
        for ($i = 0; $i < $end && isset($tokens[$i]); $i++) {
            $word = self::word($tokens[$i]);
            if (in_array($word, ['LOW_PRIORITY', 'IGNORE', '('], true)) {
                continue;
            }
            if ($word === 'JOIN' || self::is($tokens, $i, ',')) {
                $expects = true;
                continue;
            }
            if (!$expects) {
                continue;
            }
            [$table, $next] = self::name($tokens, $i);
            if ($table === null) {
                $expects = false;
                continue;
            }
            if (self::word($tokens[$next] ?? null) === 'AS') {
                $next++;
            }
            $alias = $next < $end && isset($tokens[$next]) && !in_array(
                self::word($tokens[$next]),
                ['SET', 'WHERE', 'JOIN', 'INNER', 'LEFT', 'RIGHT', 'CROSS', 'STRAIGHT_JOIN', 'NATURAL', 'USE', 'FORCE', 'IGNORE', 'ON', 'USING', 'ORDER', 'LIMIT', ';', 'PARTITION'],
                true
            ) ? self::column($tokens[$next]) : null;
            $names[$alias ?? $table] = $table;
            $names += [$table => $table];
            $i = $alias === null ? $next - 1 : $next;
            $expects = false;
        }

        return $names;
    }

    /**
     * @param list<array{string, string|int}> $tokens
     * @return array<string, list<string>>
     */
    private static function tablesIn(array $tokens): array
    {
        $i = self::word($tokens[0] ?? null) === 'TABLE' ? 1 : 0;

        return [self::name($tokens, $i)[0] ?? '' => []];
    }

    /**
     * One parenthesized list from $i, its items as token lists.
     *
     * @param list<array{string, string|int}> $tokens
     * @return list<list<array{string, string|int}>>
     */
    private static function group(array $tokens, int $i, ?int &$after): array
    {
        $after = $i;
        if (!self::is($tokens, $i, '(')) {
            return [];
        }
        $items = [[]];
        $depth = 1;
        for ($i++; isset($tokens[$i]); $i++) {
            $depth += self::nesting($tokens[$i]);
            if ($depth === 0) {
                break;
            }
            if ($depth === 1 && self::is($tokens, $i, ',')) {
                $items[] = [];
                continue;
            }
            $items[count($items) - 1][] = $tokens[$i];
        }
        $after = $i + 1;

        return $items;
    }

    /**
     * A table name at $i, without its schema, and the place after it.
     *
     * @param list<array{string, string|int}> $tokens
     * @return array{string|null, int}
     */
    private static function name(array $tokens, int $i): array
    {
        [, $name, $next] = self::reference($tokens, $i);

        return [$name, $next];
    }

    /**
     * `name` or `qualifier.name` at $i, and the place after it.
     *
     * @param list<array{string, string|int}> $tokens
     * @return array{string|null, string|null, int}
     */
    private static function reference(array $tokens, int $i): array
    {
        $name = isset($tokens[$i]) ? self::column($tokens[$i]) : null;
        if ($name === null) {
            return [null, null, $i];
        }
        $qualifier = null;
        while (self::is($tokens, $i + 1, '.') && isset($tokens[$i + 2]) && self::column($tokens[$i + 2]) !== null) {
            $qualifier = $name;
            $name = self::column($tokens[$i + 2]);
            $i += 2;
        }

        return [$qualifier, $name, $i + 1];
    }

    /**
     * @param list<array{string, string|int}> $tokens
     */
    private static function find(array $tokens, string $word, int $from): ?int
    {
        $depth = 0;
        for ($i = $from, $n = count($tokens); $i < $n; $i++) {
            if ($depth === 0 && self::word($tokens[$i]) === $word) {
                return $i;
            }
            $depth += self::nesting($tokens[$i]);
        }

        return null;
    }

    /**
     * Kinds: w a bare word, q a quoted name, s a string, n a number, ? a
     * placeholder (its position), p punctuation. For an INSERT only the start
     * is read, up to the end of its first row of values.
     *
     * @return list<array{string, string|int}>
     */
    private static function tokens(string $sql, bool $insert): array
    {
        $pattern = '~\G(?:(?<space>\s+|/\*.*?\*/|(?:--(?=\s)|\#)[^\n]*)|(?<s>\'(?:[^\'\\\\]|\\\\.|\'\')*+\'|"(?:[^"\\\\]|\\\\.|"")*+")'
            . '|`(?<q>(?:[^`]|``)++)`|(?<n>-?\d+(?:\.\d+)?(?![\w$]))|(?<w>[\w$@]+)|(?<p>.))~sA';
        $tokens = [];
        $placeholders = 0;
        $depth = 0;
        $values = false;
        for ($at = 0, $length = strlen($sql); $at < $length; $at += strlen($m[0])) {
            if (preg_match($pattern, $sql, $m, PREG_UNMATCHED_AS_NULL, $at) !== 1 || $m[0] === '') {
                break;
            }
            if ($m['space'] !== null) {
                continue;
            }
            if ($m['p'] === '?') {
                $tokens[] = ['?', $placeholders++];
                continue;
            }
            foreach (['s', 'q', 'n', 'w', 'p'] as $kind) {
                if ($m[$kind] !== null) {
                    $tokens[] = [$kind, $m[$kind]];
                    break;
                }
            }
            if ($insert && $m['p'] === '(') {
                $depth++;
            } elseif ($insert && $m['p'] === ')') {
                $depth--;
                if ($depth === 0 && $values) {
                    // The character after the first row says whether another follows.
                    $rest = ltrim(substr($sql, $at + 1, 200));
                    if (str_starts_with($rest, ',')) {
                        $tokens[] = ['p', ','];
                    }
                    break;
                }
            } elseif ($insert && $depth === 0 && $m['w'] !== null && in_array(strtoupper($m['w']), ['VALUES', 'VALUE'], true)) {
                $values = true;
            }
        }

        return $tokens;
    }

    /** @param array{string, string|int}|null $token */
    private static function word(?array $token): string
    {
        return $token !== null && ($token[0] === 'w' || $token[0] === 'p') ? strtoupper((string) $token[1]) : ($token === null ? '' : ' ');
    }

    /** @param array{string, string|int} $token */
    private static function column(array $token): ?string
    {
        return ($token[0] === 'w' || $token[0] === 'q') ? strtolower((string) $token[1]) : null;
    }

    /** @param list<array{string, string|int}> $tokens */
    private static function is(array $tokens, int $i, string $character): bool
    {
        return isset($tokens[$i]) && $tokens[$i][0] === 'p' && $tokens[$i][1] === $character;
    }

    /** @param array{string, string|int} $token */
    private static function nesting(array $token): int
    {
        return $token[0] !== 'p' ? 0 : match ($token[1]) {
            '(' => 1,
            ')' => -1,
            default => 0,
        };
    }

    /** @param array{string, string|int} $token */
    private static function isValue(array $token): bool
    {
        return in_array($token[0], ['?', 's', 'n'], true) || self::word($token) === 'NULL';
    }

    /** @param array{string, string|int} $token */
    private static function value(array $token): int|string|null
    {
        return match ($token[0]) {
            '?' => (int) $token[1],
            's' => stripslashes(substr((string) $token[1], 1, -1)),
            'n' => (string) $token[1],
            default => null,
        };
    }
}
