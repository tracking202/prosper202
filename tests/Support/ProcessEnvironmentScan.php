<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Which proc_open() calls hand their child an environment that is not the
 * run's (OfflineRun). A call with no environment inherits it. One that names
 * an environment is read back to where it was built, and has to add
 * `getenv()` or `OfflineRun::variables()` whole: as an operand of `+` or an
 * argument of array_merge(). What it cannot follow (a parameter, a
 * property never assigned here, an unpacked argument list) is reported.
 *
 * Not read: PHP inside a string, whose process inherits from the one that
 * runs it, a proc_open called through a variable, and a name unset from the
 * environment afterwards (OfflineRunTest refuses those names by file).
 */
final class ProcessEnvironmentScan
{
    private const CLOSERS = [')' => '(', ']' => '[', '}' => '{'];

    /** @var list<string> each significant token's text */
    private array $text = [];
    /** @var list<int> */
    private array $kind = [];
    /** @var list<int> */
    private array $line = [];
    /** @var list<array{int, int}> each function's body, as token indexes */
    private array $bodies = [];

    private function __construct(string $source)
    {
        $line = 1;
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                $line = $token[2];
                if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_INLINE_HTML], true)) {
                    continue;
                }
            }
            // A bracket in a string's text closes nothing.
            $this->text[] = is_array($token) ? ($token[0] === T_ENCAPSED_AND_WHITESPACE ? '"text"' : $token[1]) : $token;
            $this->kind[] = is_array($token) ? $token[0] : 0;
            $this->line[] = $line;
        }
        foreach ($this->kind as $i => $kind) {
            if ($kind !== T_FUNCTION) {
                continue;
            }
            for ($j = $i + 1; isset($this->text[$j]) && !in_array($this->text[$j], ['{', ';'], true); $j++) {
                if ($this->text[$j] === '(') {
                    $j = $this->close($j);
                }
            }
            if (($this->text[$j] ?? '') === '{') {
                $this->bodies[] = [$i, $this->close($j)];
            }
        }
    }

    /**
     * @return array{calls: int, refused: list<int>} how many calls were read, and the lines of the refused ones
     */
    public static function read(string $source): array
    {
        $scan = new self($source);
        $calls = 0;
        $refused = [];
        foreach ($scan->kind as $i => $kind) {
            $name = SourceScan::callableName($kind, $scan->text[$i]);
            $before = $scan->kind[$i - 1] ?? 0;
            if (!in_array($name, ['proc_open', 'pcntl_exec'], true) || ($scan->text[$i + 1] ?? '') !== '('
                || in_array($before, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                continue;
            }
            $calls++;
            if (!$scan->callInherits($i + 1, $name === 'proc_open' ? 4 : 2)) {
                $refused[] = $scan->line[$i];
            }
        }

        return ['calls' => $calls, 'refused' => $refused];
    }

    /** Whether the call whose "(" is at $open passes no environment at $position, or the run's. */
    private function callInherits(int $open, int $position): bool
    {
        $environment = null;
        foreach ($this->split($open + 1, $this->close($open), ',') as $n => [$from, $to]) {
            if ($this->kind[$from] === T_ELLIPSIS) {
                return false;
            }
            $named = ($this->text[$from + 1] ?? '') === ':' && $this->kind[$from] === T_STRING;
            if ($named ? $this->text[$from] === 'env_vars' : $n === $position) {
                $environment = [$named ? $from + 2 : $from, $to];
            }
        }

        return $environment === null || strtolower($this->join(...$environment)) === 'null' || $this->isTheRuns(...$environment);
    }

    /** Whether the expression [$from, $to) holds the run's environment whole. */
    private function isTheRuns(int $from, int $to, int $depth = 0): bool
    {
        if ($depth > 8) {
            return false;
        }
        $operands = $this->split($from, $to, '+');
        if (count($operands) > 1) {
            foreach ($operands as [$a, $b]) {
                if ($this->isTheRuns($a, $b, $depth + 1)) {
                    return true;
                }
            }

            return false;
        }
        $whole = ltrim($this->join($from, $to), '\\');
        if ($whole === 'getenv()' || preg_match('/^(?:Tests\\\\Support\\\\)?OfflineRun::variables\(\)$/D', $whole) === 1) {
            return true;
        }
        if (ltrim($this->text[$from], '\\') === 'array_merge' && $this->text[$from + 1] === '(' && $this->close($from + 1) === $to - 1) {
            foreach ($this->split($from + 2, $to - 1, ',') as [$a, $b]) {
                if ($this->isTheRuns($a, $b, $depth + 1)) {
                    return true;
                }
            }

            return false;
        }
        if ($this->kind[$from] === T_VARIABLE && $to === $from + 1) {
            return $this->variableIsTheRuns($from, $depth);
        }
        if ($this->kind[$from] === T_VARIABLE && $to === $from + 3 && $this->kind[$from + 1] === T_OBJECT_OPERATOR) {
            return $this->assignmentsAreTheRuns(0, count($this->text), ['->', $this->text[$from + 2]], $from, $depth) === true;
        }

        return false;
    }

    /** The variable at $at, as the nearest enclosing function that assigns it did. */
    private function variableIsTheRuns(int $at, int $depth): bool
    {
        $around = array_values(array_filter($this->bodies, static fn (array $body): bool => $body[0] < $at && $at < $body[1]));
        foreach ([...array_reverse($around), [0, count($this->text)]] as [$from, $to]) {
            $answer = $this->assignmentsAreTheRuns($from, $to, [$this->text[$at]], $at, $depth);
            if ($answer !== null) {
                return $answer;
            }
        }

        return false;
    }

    /**
     * Whether every plain assignment to $name in the range holds the run's
     * environment; null when there is none. One that reads the variable it
     * writes (`$env = $env + [...]`) counts only what it adds.
     *
     * @param list<string> $name the target's last tokens
     */
    private function assignmentsAreTheRuns(int $from, int $to, array $name, int $use, int $depth): ?bool
    {
        $found = null;
        $size = count($name);
        for ($i = $from; $i + $size < $to; $i++) {
            if (array_slice($this->text, $i, $size) !== $name || $this->text[$i + $size] !== '=') {
                continue;
            }
            $start = $i + $size + 1;
            for ($end = $start; $end < $to && $this->text[$end] !== ';'; $end++) {
                if (in_array($this->text[$end], self::CLOSERS, true)) {
                    $end = $this->close($end);
                }
            }
            // Its own use, in a range that is still being read.
            if ($start <= $use && $use < $end) {
                continue;
            }
            $found = ($found ?? true) && $this->isTheRuns($start, $end, $depth + 1);
        }

        return $found;
    }

    /**
     * [$from, $to) cut at each $separator outside brackets; an empty piece (a trailing comma) is left out.
     *
     * @return list<array{int, int}>
     */
    private function split(int $from, int $to, string $separator): array
    {
        $pieces = [];
        for ($i = $start = $from; $i <= $to; $i++) {
            if ($i === $to || $this->text[$i] === $separator) {
                if ($i > $start) {
                    $pieces[] = [$start, $i];
                }
                $start = $i + 1;
            } elseif (in_array($this->text[$i], self::CLOSERS, true)) {
                $i = $this->close($i);
            }
        }

        return $pieces;
    }

    private function join(int $from, int $to): string
    {
        return implode('', array_slice($this->text, $from, $to - $from));
    }

    /** The index of the bracket that closes the one at $open. */
    private function close(int $open): int
    {
        $depth = 0;
        for ($i = $open, $n = count($this->text); $i < $n; $i++) {
            if (in_array($this->text[$i], self::CLOSERS, true) || in_array($this->kind[$i], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $depth++;
            } elseif (isset(self::CLOSERS[$this->text[$i]]) && --$depth === 0) {
                return $i;
            }
        }

        throw new \RuntimeException('unbalanced brackets from line ' . $this->line[$open]);
    }
}
