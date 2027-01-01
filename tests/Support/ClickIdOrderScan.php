<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\Click\SingleClickReadsNameTheirVisitTest;

/**
 * Where a PHP file puts click ids in order, for ClickIdOrderIsDecidedTest,
 * which says what is and is not seen.
 *
 * SQL is read as PHP assembles it (AssembledStrings); PHP is read as tokens.
 */
final class ClickIdOrderScan
{
    /** click_id, click_id_public or a column named for one (first_click_id, through_click_id), qualified or not. */
    private const COLUMN = '(?:`?\w+`?\s*\.\s*)?`?(?:\w+_)?click_id(?:_public)?`?(?![\w`])';

    /** A comparison that is an order: not <=> and not <>. */
    private const ORDERED = '(?:<=(?!>)|>=|<(?![=>])|(?<![<=])>(?!=))';

    /** Functions whose answer is one of their rows or arguments by order. */
    private const EXTREME = '/\b(?:MAX|MIN|GREATEST|LEAST|FIRST_VALUE|LAST_VALUE|NTH_VALUE|LAG|LEAD)\s*\(/i';

    /** @var array<string, string> what a statement does with a click id => the pattern that finds it */
    private const SQL = [
        'range' => '/(?<![\w.`])' . self::COLUMN . '\s*(?:' . self::ORDERED . '|(?:NOT\s+)?BETWEEN\b)(?!\s*0\b(?!\.))'
            . '|(?<!<=)(?<!<)' . self::ORDERED . '\s*' . self::COLUMN
            // A row of columns: (click_time, click_id) > (?, ?)
            . '|(?<![\w.`])' . self::COLUMN . '(?:\s*,[^()]*)?\)\s*' . self::ORDERED . '\s*(?:\(|ROW\b)/i',
        'order' => '/\bORDER\s+BY\b(?:(?!\b(?:SELECT|FROM|WHERE|LIMIT|JOIN|UNION)\b).)*?(?<![\w.`])' . self::COLUMN . '/is',
    ];

    /** PHP functions that order what they are given. */
    private const ORDERING = [
        'max', 'min', 'sort', 'rsort', 'usort', 'uasort', 'uksort', 'ksort', 'krsort', 'asort', 'arsort',
        'array_multisort', 'bccomp', 'version_compare', 'strcmp', 'strnatcmp',
    ];

    /** Tokens an operand is made of, read outwards from the operator. */
    private const OPERAND = [
        T_VARIABLE, T_STRING, T_LNUMBER, T_CONSTANT_ENCAPSED_STRING, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR,
        T_DOUBLE_COLON, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_INT_CAST, T_STRING_CAST, T_STATIC,
        T_ENCAPSED_AND_WHITESPACE,
    ];

    /**
     * Each place $source orders click ids: its line, the named function it
     * is in, how, and its text.
     *
     * @return list<array{line: int, function: string, how: string, text: string}>
     */
    public static function of(string $source): array
    {
        if (preg_match('/click_?id/i', $source) !== 1) {
            return [];
        }
        $found = [];
        foreach (AssembledStrings::of($source) as ['line' => $line, 'text' => $text]) {
            foreach (self::sql($text) as $how) {
                $found[] = ['line' => $line, 'how' => $how, 'text' => self::folded($text)];
            }
        }
        foreach (self::php($source) as $site) {
            $found[] = $site;
        }
        usort($found, static fn (array $a, array $b): int => [$a['line'], $a['how']] <=> [$b['line'], $b['how']]);
        $functions = SingleClickReadsNameTheirVisitTest::functionRanges($source);

        return array_map(
            static fn (array $site): array => [
                'line' => $site['line'],
                'function' => SingleClickReadsNameTheirVisitTest::functionAt($functions, $site['line']),
                'how' => $site['how'],
                'text' => $site['text'],
            ],
            $found
        );
    }

    /** @return list<string> how $text orders click ids, once for each kind */
    private static function sql(string $text): array
    {
        $how = [];
        foreach (self::SQL as $kind => $pattern) {
            $matched = preg_match($pattern, $text);
            if ($matched === false) {
                throw new \RuntimeException('Reading a statement failed: ' . preg_last_error_msg());
            }
            if ($matched === 1) {
                $how[] = $kind;
            }
        }
        if (self::extreme($text)) {
            $how[] = 'greatest or least';
        }
        // A column and its direction handed to a builder ('click_id DESC'), or a statement's tail.
        if ($how === [] && preg_match('/\A\s*,?\s*' . self::COLUMN . '\s+(?:ASC|DESC)\b/i', $text) === 1) {
            $how[] = 'order';
        }

        return $how;
    }

    /** Whether a MAX(), MIN() or the like in $text is given a click id, at any depth of its arguments. */
    private static function extreme(string $text): bool
    {
        if (preg_match_all(self::EXTREME, $text, $calls, PREG_OFFSET_CAPTURE) === false) {
            throw new \RuntimeException('Reading a statement failed: ' . preg_last_error_msg());
        }
        foreach ($calls[0] as [$name, $at]) {
            $open = $at + strlen($name);
            $depth = 1;
            for ($i = $open; $i < strlen($text) && $depth > 0; $i++) {
                $depth += $text[$i] === '(' ? 1 : ($text[$i] === ')' ? -1 : 0);
            }
            $arguments = self::withoutSubqueryBodies(substr($text, $open, $i - $open));
            if (preg_match('/(?<![\w.`])' . self::COLUMN . '/i', $arguments) === 1) {
                return true;
            }
        }

        return false;
    }

    /** $text with each subquery cut after its select list: what it selects is the value, what it reads by is not. */
    private static function withoutSubqueryBodies(string $text): string
    {
        while (preg_match('/\(\s*SELECT\b/i', $text, $m, PREG_OFFSET_CAPTURE) === 1) {
            $open = $m[0][1];
            $depth = 0;
            $from = null;
            for ($i = $open; $i < strlen($text); $i++) {
                $depth += $text[$i] === '(' ? 1 : ($text[$i] === ')' ? -1 : 0);
                if ($depth === 0) {
                    break;
                }
                if ($from === null && $depth === 1 && preg_match('/\G(?:FROM|WHERE|GROUP)\b/i', $text, $_, 0, $i) === 1) {
                    $from = $i;
                }
            }
            $selected = substr($text, $open + strlen($m[0][0]), ($from ?? $i) - $open - strlen($m[0][0]));
            $text = substr($text, 0, $open) . '(' . $selected . ')' . substr($text, $i + 1);
        }

        return $text;
    }

    /** @return list<array{line: int, how: string, text: string}> */
    private static function php(string $source): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $t): bool => !$t->isIgnorable()
        ));
        $found = [];
        foreach ($tokens as $i => $token) {
            if ($token->is(['<', '>', T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL, T_SPACESHIP])) {
                $left = self::operand($tokens, $i, -1);
                $right = self::operand($tokens, $i, 1);
                // Against 0 or 1 is "is there an id", not an order of ids.
                if (
                    (self::isClickId($left) && !in_array($right, ['0', '1'], true))
                    || (self::isClickId($right) && !in_array($left, ['0', '1'], true))
                ) {
                    $found[] = ['line' => $token->line, 'how' => 'compared', 'text' => "$left {$token->text} $right"];
                }
            } elseif (
                $token->is([T_STRING, T_NAME_FULLY_QUALIFIED])
                && in_array(strtolower(ltrim($token->text, '\\')), self::ORDERING, true)
                && ($tokens[$i + 1] ?? null)?->text === '('
                && !($tokens[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION])
            ) {
                $args = self::arguments($tokens, $i + 1);
                foreach ($args as $arg) {
                    if (self::isClickId($arg)) {
                        $found[] = ['line' => $token->line, 'how' => 'sorted', 'text' => $token->text . '(' . $arg . ')'];
                        break;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * The operand beside the operator at $at: its tokens, a bracketed index
     * or call read whole, casts dropped.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function operand(array $tokens, int $at, int $step): string
    {
        $text = [];
        $depth = 0;
        for ($i = $at + $step; isset($tokens[$i]); $i += $step) {
            $token = $tokens[$i];
            $opens = $step === 1 ? ['(', '['] : [')', ']'];
            $closes = $step === 1 ? [')', ']'] : ['(', '['];
            if (in_array($token->text, $opens, true)) {
                $depth++;
            } elseif (in_array($token->text, $closes, true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($depth === 0 && !$token->is(self::OPERAND)) {
                break;
            }
            if (!$token->is([T_INT_CAST, T_STRING_CAST])) {
                $text[] = $token->text;
            }
        }
        $read = implode('', $step === 1 ? $text : array_reverse($text));
        while (preg_match('/\A\((.*)\)\z/s', $read, $m) === 1 && self::balanced($m[1])) {
            $read = $m[1];
        }

        return $read;
    }

    private static function balanced(string $text): bool
    {
        $depth = 0;
        foreach (str_split($text) as $char) {
            $depth += $char === '(' ? 1 : ($char === ')' ? -1 : 0);
            if ($depth < 0) {
                return false;
            }
        }

        return $depth === 0;
    }

    /**
     * The text of each top-level argument of the call opened at $open.
     *
     * @param list<\PhpToken> $tokens
     * @return list<string>
     */
    private static function arguments(array $tokens, int $open): array
    {
        $args = [''];
        $depth = 0;
        for ($i = $open; isset($tokens[$i]); $i++) {
            $text = $tokens[$i]->text;
            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
                if ($i === $open) {
                    continue;
                }
            } elseif (in_array($text, [')', ']', '}'], true) && --$depth === 0) {
                break;
            } elseif ($text === ',' && $depth === 1) {
                $args[] = '';
                continue;
            }
            if (!$tokens[$i]->is([T_INT_CAST, T_STRING_CAST])) {
                $args[array_key_last($args)] .= $text;
            }
        }

        return $args;
    }

    /**
     * Whether $expression is a click id, or a list of them, by the name it
     * ends in: $clickId, $this->clickId, $row['click_id'], $clickIds, or a
     * call over one (array_column($rows, 'click_id'), count() apart).
     */
    private static function isClickId(string $expression): bool
    {
        // How many there are, or whether there is one, is no id.
        $expression = (string) preg_replace('/\b(?:count|strlen|isset|empty)\([^()]*\)/i', 'n', $expression);

        return preg_match('/(?:[$>]\w*?click_?ids?(?:_?public)?|\[[\'"](?:\w+_)?click_id(?:_public)?[\'"]\])(?:\[[^\]]*\])?\z/i', $expression) === 1
            || preg_match('/\A\\\\?\w+\(.*(?:\$\w*?click_?ids?\b|[\'"](?:\w+_)?click_id(?:_public)?[\'"]).*\)\z/is', $expression) === 1;
    }

    private static function folded(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', str_replace(AssembledStrings::UNREAD, '…', $text)));
    }
}
