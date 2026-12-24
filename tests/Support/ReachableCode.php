<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The code a set of entry files can run, worked out from the source: which
 * files they include, which functions and methods those call, and so on.
 *
 * The unit is a function, a method, or a file's own statements (closures and
 * arrow functions belong to the unit they are written in). From each reached
 * unit:
 *
 * - include/require of a path the scan can work out (__DIR__, dirname(),
 *   substr(__DIR__, 0, -n), ROOT_PATH, CONFIG_PATH, literals) reaches the
 *   file; a path ending in a variable reaches every file a string of the
 *   same unit completes it to;
 * - `name(...)`, and a string that is exactly the name of a function of the
 *   tree (a callback), reach the function;
 * - `Class::method()` reaches that method, up the class's parents and traits;
 *   `new Class` its constructor, and makes the class live, as naming an enum
 *   does; `parent::`, `self::`, `static::` are read in their class;
 * - `->method()` reaches the method of that name of every live class: the
 *   object's type is not worked out, so more is reached than runs, never
 *   less. A live class's __toString, __invoke, __get, __destruct and the
 *   other methods PHP calls itself are reached with it.
 *
 * What it cannot follow it reports in unread(): an include of a path it
 * cannot work out. A call whose target is a value (`$f()`, `new $class`) is
 * for the caller to find in the units (RedirectPathScan lists them all).
 */
final class ReachableCode
{
    private const SKIP = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_OPEN_TAG, T_CLOSE_TAG];
    private const NAMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];
    private const INCLUDES = [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE];

    /** Functions given a name to ask about it, not to call it. */
    private const ASKS = ['function_exists', '\\function_exists', 'defined', 'error_log'];

    /** @var array<string, array{file: string, class: ?string, name: string, line: int, end: int, tokens: list<\PhpToken>}> */
    private array $units = [];
    /** @var array<string, string> lowercase function => unit id */
    private array $functions = [];
    /** @var array<string, array{name: string, file: string, parents: list<string>, methods: array<string, string>, enum: bool, types: array<string, ?string>}> by lowercase name, or `name in file` for a name's second definition */
    private array $classes = [];
    /** @var array<string, list<string>> lowercase class name => its keys in $classes */
    private array $definitions = [];
    /** @var array<string, list<string>> key in $classes => the keys of the classes that extend, implement or use it */
    private array $children = [];
    /** @var array<string, ?string> unit id => the type its return type names */
    private array $returns = [];
    /** @var array<string, array<string, ?string>> unit id => parameter => the type it is declared as */
    private array $types = [];
    /** @var array<string, array{namespace: string, uses: array<string, string>}> by file */
    private array $scopes = [];

    /** @var array<string, string> reached unit id => the unit that reached it ('' for an entry) */
    private array $reached = [];
    /** @var array<string, true> */
    private array $live = [];
    /** @var array<string, array<string, string>> method => class the receiver is declared as ('' for unknown) => first caller */
    private array $called = [];
    /** @var list<string> */
    private array $queue = [];
    /** @var list<string> */
    private array $unread = [];
    /** @var array<string, array{class: string, line: int, unit: string}> class names used that the tree does not define, once a unit */
    private array $foreign = [];

    /**
     * @param array<string, string> $files repo-relative path => source, the tree
     * @param list<string> $entries paths of $files the request starts in
     * @param ?string $always a function that answers true wherever these entries run: the block of an
     *        `if (!that())`, or of an `if (!$x)` on a variable the unit only ever assigns it, is not read
     */
    public function __construct(private readonly array $files, array $entries, private readonly ?string $always = null)
    {
        foreach ($files as $path => $source) {
            $this->index($path, $source);
        }
        if ($always !== null) {
            foreach ($this->units as $id => $unit) {
                $this->units[$id]['tokens'] = $this->withoutBlocksThatNeverRun($unit['tokens']);
            }
        }
        foreach ($this->classes as $class => $definition) {
            foreach ($definition['parents'] as $parent) {
                foreach ($this->definitions[strtolower($parent)] ?? [] as $of) {
                    $this->children[$of][] = $class;
                }
            }
        }
        foreach ($entries as $entry) {
            if (!isset($files[$entry])) {
                throw new \RuntimeException("$entry is not in the tree");
            }
            $this->reach($entry, '');
        }
        while ($this->queue !== []) {
            $this->follow(array_shift($this->queue));
        }
    }

    /** @return array<string, array{file: string, class: ?string, name: string, line: int, end: int, tokens: list<\PhpToken>}> the reached units */
    public function units(): array
    {
        return array_intersect_key($this->units, $this->reached);
    }

    /** @return list<string> the files with a reached unit */
    public function files(): array
    {
        $files = array_values(array_unique(array_column($this->units(), 'file')));
        sort($files);

        return $files;
    }

    /** @return list<string> includes whose file could not be worked out, as path:line */
    public function unread(): array
    {
        return array_values(array_unique($this->unread));
    }

    /** @return list<array{class: string, line: int, unit: string}> classes used that the tree does not define, once a unit */
    public function foreignClasses(): array
    {
        return array_values($this->foreign);
    }

    public function definesFunction(string $name): bool
    {
        return isset($this->functions[strtolower($name)]);
    }

    /** How a unit is reached, entry first. */
    public function way(string $unit): string
    {
        $way = [];
        for ($at = $unit; $at !== '' && count($way) < 40; $at = $this->reached[$at] ?? '') {
            array_unshift($way, $at);
        }

        return implode(' > ', $way);
    }

    /**
     * @param list<\PhpToken> $tokens
     * @return list<\PhpToken>
     */
    private function withoutBlocksThatNeverRun(array $tokens): array
    {
        $kept = [];
        for ($i = 0; $i < count($tokens); $i++) {
            $texts = array_map(static fn (\PhpToken $t): string => $t->text, array_slice($tokens, $i, 7));
            $never = $tokens[$i]->is(T_IF) && !($tokens[$i - 1] ?? null)?->is(T_ELSE) && (
                array_slice($texts, 1) === ['(', '!', $this->always, '(', ')', ')']
                || (array_slice($texts, 1, 2) === ['(', '!'] && ($texts[4] ?? '') === ')'
                    && $tokens[$i + 3]->is(T_VARIABLE) && $this->onlyEver($tokens, $texts[3]))
            );
            if ($never) {
                while ($tokens[$i]->text !== ')' || ($tokens[$i + 1] ?? null)?->text === ')') {
                    $i++;
                }
                if (($tokens[$i + 1] ?? null)?->text === '{') {
                    $i = self::closing($tokens, $i + 1);
                }
                continue;
            }
            $kept[] = $tokens[$i];
        }

        return $kept;
    }

    /** @param list<\PhpToken> $tokens whether the unit assigns $variable, and only `$variable = always();` */
    private function onlyEver(array $tokens, string $variable): bool
    {
        $assigned = false;
        foreach ($tokens as $i => $token) {
            if (!$token->is(T_VARIABLE) || $token->text !== $variable) {
                continue;
            }
            $next = $tokens[$i + 1] ?? null;
            if ($next?->text === '=') {
                $value = array_map(static fn (\PhpToken $t): string => $t->text, array_slice($tokens, $i + 2, 4));
                if ($value !== [$this->always, '(', ')', ';']) {
                    return false;
                }
                $assigned = true;
            } elseif (($tokens[$i - 1] ?? null)?->text === '&' || str_ends_with($next?->text ?? '', '=') && !in_array($next->text, ['==', '===', '!=', '!==', '<=', '>='], true)) {
                return false;
            }
        }

        return $assigned;
    }

    private function index(string $path, string $source): void
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $t): bool => !$t->is(self::SKIP)
        ));
        $scope = ['namespace' => '', 'uses' => []];
        $own = [];
        $class = null;
        $classEnd = -1;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $previous = $tokens[$i - 1] ?? null;
            if ($class !== null && $i > $classEnd) {
                $class = null;
            }
            if ($token->is(T_NAMESPACE) && ($tokens[$i + 1] ?? null)?->is(self::NAMES)) {
                $scope['namespace'] = $tokens[$i + 1]->text;
                $i++;
                continue;
            }
            if ($token->is(T_USE) && $class === null && !($previous?->text === ')')) {
                $i = self::readUse($tokens, $i, $scope['uses']);
                continue;
            }
            if (
                $class === null && $token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])
                && !($previous?->is([T_DOUBLE_COLON, T_NEW])) && ($tokens[$i + 1] ?? null)?->is(T_STRING)
            ) {
                $this->scopes[$path] = $scope;
                $name = ltrim($scope['namespace'] . '\\' . $tokens[$i + 1]->text, '\\');
                $parents = [];
                for ($j = $i + 2; $j < $count && $tokens[$j]->text !== '{'; $j++) {
                    if ($tokens[$j]->is(self::NAMES)) {
                        $parents[] = $this->className($tokens[$j]->text, $path);
                    }
                }
                $classEnd = self::closing($tokens, $j);
                $class = strtolower($name);
                if (isset($this->classes[$class])) {
                    $class .= ' in ' . $path;
                }
                $this->definitions[strtolower($name)][] = $class;
                $this->classes[$class] = [
                    'name' => $name, 'file' => $path, 'parents' => $parents, 'methods' => [],
                    'enum' => $token->is(T_ENUM), 'types' => [],
                ];
                $i = $j;
                continue;
            }
            if ($class !== null && $token->is(T_USE)) {
                for ($i++; $i < $count && !in_array($tokens[$i]->text, [';', '{'], true); $i++) {
                    if ($tokens[$i]->is(self::NAMES)) {
                        $this->classes[$class]['parents'][] = $this->className($tokens[$i]->text, $path);
                    }
                }
                if (($tokens[$i] ?? null)?->text === '{') {
                    $i = self::closing($tokens, $i);
                }
                continue;
            }
            if ($token->is(T_FUNCTION)) {
                $at = ($tokens[$i + 1] ?? null)?->text === '&' ? $i + 2 : $i + 1;
                if (($tokens[$at] ?? null) !== null && $tokens[$at]->text !== '(' && ($tokens[$at + 1] ?? null)?->text === '(') {
                    $end = self::bodyEnd($tokens, $at);
                    $name = $tokens[$at]->text;
                    $body = array_slice($tokens, $at + 1, $end - $at);
                    [$signature, $returned] = $this->signature($body, $path);
                    if ($class !== null) {
                        $id = $this->classes[$class]['name'] . '::' . $name;
                        if (isset($this->units[$id])) {
                            $id .= ' in ' . $path;
                        }
                        $this->classes[$class]['methods'][strtolower($name)] = $id;
                    } else {
                        $id = ltrim($scope['namespace'] . '\\' . $name, '\\') . '()';
                        // The same name twice (connect.php and connect2.php) are two units; the caller's includes say
                        // which one runs, and both are read when neither is in a reached file (function()).
                        if (isset($this->units[$id])) {
                            $id .= ' in ' . $path;
                        }
                        $this->functions[strtolower(ltrim($scope['namespace'] . '\\' . $name, '\\'))][] = $id;
                    }
                    $this->units[$id] = [
                        'file' => $path, 'class' => $class, 'name' => $name,
                        'line' => $token->line, 'end' => $tokens[$end]->line, 'tokens' => $body,
                    ];
                    $this->types[$id] = $signature;
                    $this->returns[$id] = $returned;
                    if ($class !== null && strtolower($name) === '__construct') {
                        $this->classes[$class]['types'] = $this->promoted($body, $path) + $this->classes[$class]['types'];
                    }
                    $i = $end;
                    continue;
                }
            }
            if ($class !== null && $token->is(T_VARIABLE)) {
                $this->classes[$class]['types'] += [substr($token->text, 1) => $this->typeBefore($tokens, $i, $path)];
            }
            if ($class === null) {
                $own[] = $token;
            } else {
                // Constants, property defaults and attributes of a class run when it is used.
                $this->classes[$class]['body'][] = $token;
            }
        }
        $this->scopes[$path] = $scope;
        $this->units[$path] = [
            'file' => $path, 'class' => null, 'name' => '{main}', 'line' => 1, 'end' => PHP_INT_MAX, 'tokens' => $own,
        ];
    }

    /**
     * The declared type right before the variable at $i: a class name, a name
     * no class has ('int', 'array'), or null when there is none, or several.
     *
     * @param list<\PhpToken> $tokens
     */
    private function typeBefore(array $tokens, int $i, string $path): ?string
    {
        for ($i--; $i >= 0 && ($tokens[$i]->is(T_ELLIPSIS) || in_array($tokens[$i]->text, ['&'], true)); $i--) {
        }

        return $this->typeEndingAt($tokens, $i, $path);
    }

    /** @param list<\PhpToken> $tokens */
    private function typeEndingAt(array $tokens, int $i, string $path): ?string
    {
        $names = [];
        for (; $i >= 0; $i--) {
            if ($tokens[$i]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_ARRAY, T_CALLABLE, T_STATIC])) {
                if ($tokens[$i]->is(T_STATIC) && $names !== []) {
                    break;
                }
                $names[] = $tokens[$i]->text;
            } elseif (!in_array($tokens[$i]->text, ['|', '?'], true)) {
                break;
            }
        }
        $names = array_values(array_filter($names, static fn (string $n): bool => !in_array(strtolower($n), ['null', 'false'], true)));

        return count($names) === 1 && !in_array(strtolower($names[0]), ['object', 'mixed', 'iterable'], true)
            ? (in_array(strtolower($names[0]), ['self', 'static'], true) ? strtolower($names[0]) : $this->className($names[0], $path))
            : null;
    }

    /**
     * @param list<\PhpToken> $body from the parameter list's opening parenthesis
     * @return array{array<string, ?string>, ?string}
     */
    private function signature(array $body, string $path): array
    {
        $types = [];
        $depth = 0;
        for ($i = 0; $i < count($body); $i++) {
            $depth += $body[$i]->text === '(' ? 1 : ($body[$i]->text === ')' ? -1 : 0);
            if ($body[$i]->is(T_VARIABLE) && $depth === 1) {
                $types[substr($body[$i]->text, 1)] = $this->typeBefore($body, $i, $path);
            }
            if ($depth === 0) {
                break;
            }
        }
        if (($body[$i + 1] ?? null)?->text !== ':') {
            return [$types, null];
        }
        for ($i += 2; $i < count($body) && !in_array($body[$i]->text, ['{', ';'], true); $i++) {
        }

        return [$types, $this->typeEndingAt($body, $i - 1, $path)];
    }

    /**
     * @param list<\PhpToken> $body
     * @return array<string, ?string> a constructor's promoted properties
     */
    private function promoted(array $body, string $path): array
    {
        $types = [];
        $promoted = false;
        $depth = 0;
        foreach ($body as $i => $token) {
            $depth += $token->text === '(' ? 1 : ($token->text === ')' ? -1 : 0);
            if ($depth === 0) {
                break;
            }
            if ($token->is([T_PUBLIC, T_PRIVATE, T_PROTECTED, T_READONLY])) {
                $promoted = true;
            } elseif ($token->is(T_VARIABLE) && $promoted) {
                $types[substr($token->text, 1)] = $this->typeBefore($body, $i, $path);
                $promoted = false;
            }
        }

        return $types;
    }

    /** @param array<string, string> $uses */
    private static function readUse(array $tokens, int $i, array &$uses): int
    {
        $prefix = '';
        $name = null;
        $kind = '';
        for ($i++; $i < count($tokens); $i++) {
            $t = $tokens[$i];
            if ($t->is([T_FUNCTION, T_CONST])) {
                $kind = $t->text . ' ';
            } elseif ($t->is(self::NAMES)) {
                if (($tokens[$i - 1] ?? null)?->is(T_AS)) {
                    $uses[strtolower($kind . $t->text)] = $prefix . $name;
                    $name = null;
                } else {
                    $name = $t->text;
                }
            } elseif ($t->text === '{') {
                $prefix = rtrim((string) $name, '\\') . '\\';
                $name = null;
            } elseif (in_array($t->text, [',', ';', '}'], true)) {
                if ($name !== null) {
                    $parts = explode('\\', $name);
                    $uses[strtolower($kind . end($parts))] = $prefix . $name;
                    $name = null;
                }
                if ($t->text === ';') {
                    break;
                }
            }
        }

        return $i;
    }

    /** @param list<\PhpToken> $tokens the index of the brace that closes the one at $open */
    private static function closing(array $tokens, int $open): int
    {
        $depth = 0;
        for ($i = $open; $i < count($tokens); $i++) {
            if ($tokens[$i]->text === '{' || $tokens[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($tokens[$i]->text === '}' && --$depth === 0) {
                return $i;
            }
        }

        return count($tokens) - 1;
    }

    /** @param list<\PhpToken> $tokens the last token of the function whose name is at $at */
    private static function bodyEnd(array $tokens, int $at): int
    {
        $depth = 0;
        for ($i = $at + 1; $i < count($tokens); $i++) {
            $text = $tokens[$i]->text;
            $depth += $text === '(' ? 1 : ($text === ')' ? -1 : 0);
            if ($depth === 0 && $text === ';') {
                return $i;
            }
            if ($depth === 0 && $text === '{') {
                return self::closing($tokens, $i);
            }
        }

        return count($tokens) - 1;
    }

    private function className(string $name, string $path): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        $scope = $this->scopes[$path] ?? ['namespace' => '', 'uses' => []];
        if (stripos($name, 'namespace\\') === 0) {
            return ltrim($scope['namespace'] . substr($name, 9), '\\');
        }
        $parts = explode('\\', $name, 2);
        $use = $scope['uses'][strtolower($parts[0])] ?? null;
        if ($use !== null) {
            return ltrim($use, '\\') . (isset($parts[1]) ? '\\' . $parts[1] : '');
        }

        return ltrim($scope['namespace'] . '\\' . $name, '\\');
    }

    private function reach(string $unit, string $by): void
    {
        if (!isset($this->reached[$unit])) {
            $this->reached[$unit] = $by;
            $this->queue[] = $unit;
        }
    }

    private function follow(string $id): void
    {
        $unit = $this->units[$id];
        $this->read($id, $unit['tokens'], $unit['file'], $unit['class']);
        if ($unit['class'] !== null) {
            $this->uses($unit['class'], $id);
        }
    }

    /** The class is used: its constants and defaults run, once. */
    private function uses(string $class, string $by): void
    {
        if (!isset($this->classes[$class]) || isset($this->classes[$class]['used'])) {
            return;
        }
        $this->classes[$class]['used'] = true;
        $this->read($by, $this->classes[$class]['body'] ?? [], $this->classes[$class]['file'], $class);
        foreach ($this->classes[$class]['parents'] as $parent) {
            foreach ($this->defined($parent) as $of) {
                $this->uses($of, $by);
            }
        }
    }

    /**
     * The definitions a class name can mean: the ones in a file already
     * reached, as two bootstraps define some names, or else all of them.
     *
     * @return list<string> keys in $classes
     */
    private function defined(string $name): array
    {
        $all = $this->definitions[strtolower(ltrim($name, '\\'))] ?? [];
        $here = array_values(array_filter($all, fn (string $c): bool => isset($this->reached[$this->classes[$c]['file']])));

        return $here !== [] ? $here : $all;
    }

    /** The class has an object: methods already called on some object may be its own. */
    private function live(string $class, string $by): void
    {
        if (isset($this->live[$class]) || !isset($this->classes[$class])) {
            return;
        }
        $this->live[$class] = true;
        $this->uses($class, $by);
        foreach ($this->methods($class) as $method => $unit) {
            if (str_starts_with($method, '__') && $method !== '__construct') {
                $this->reach($unit, $by);
            }
            foreach ($this->called[$method] ?? [] as $on => $caller) {
                if ($on === '' || $this->isA($class, $on)) {
                    $this->reach($unit, $caller);
                }
            }
        }
    }

    /** Whether $class is $on, extends, implements or uses it, or is extended by it (a method $on inherits). */
    private function isA(string $class, string $on, int $depth = 0): bool
    {
        if ($class === $on) {
            return true;
        }
        if ($depth < 12) {
            foreach ($this->classes[$class]['parents'] ?? [] as $parent) {
                foreach ($this->definitions[strtolower($parent)] ?? [] as $of) {
                    if ($this->isA($of, $on, $depth + 1)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** @return array<string, string> lowercase method => unit id, a class's own and what it inherits */
    private function methods(string $class, int $depth = 0): array
    {
        $methods = $this->classes[$class]['methods'] ?? [];
        if ($depth < 12) {
            foreach ($this->classes[$class]['parents'] ?? [] as $parent) {
                foreach ($this->defined($parent) as $of) {
                    $methods += $this->methods($of, $depth + 1);
                }
            }
        }

        return $methods;
    }

    /** @param ?string $type the receiver's declared type; null when the source does not say */
    private function callOnObject(string $method, ?string $type, string $by): void
    {
        $on = [''];
        if ($type !== null) {
            $on = $this->defined($type);
            foreach ($on as $class) {
                $unit = $this->methods($class)[$method] ?? null;
                if ($unit !== null) {
                    $this->reach($unit, $by);
                }
            }
        }
        foreach ($on as $class) {
            if (isset($this->called[$method][$class])) {
                continue;
            }
            $this->called[$method][$class] = $by;
            foreach (array_keys($this->live) as $live) {
                $unit = $class === '' || $this->isA($live, $class) ? $this->methods($live)[$method] ?? null : null;
                if ($unit !== null) {
                    $this->reach($unit, $by);
                }
            }
        }
    }

    private function callFunction(string $name, string $file, string $by): void
    {
        $name = ltrim($name, '\\');
        $use = $this->scopes[$file]['uses']['function ' . strtolower($name)] ?? null;
        $namespace = $this->scopes[$file]['namespace'];
        foreach (array_filter([$use, $namespace !== '' ? $namespace . '\\' . $name : null, $name]) as $candidate) {
            $units = $this->functions[strtolower($candidate)] ?? [];
            if ($units !== []) {
                // Two bootstraps define some names; the click path's is connect2.php's.
                $here = array_filter($units, fn (string $u): bool => isset($this->reached[$this->units[$u]['file']]));
                foreach ($here !== [] ? $here : $units as $unit) {
                    $this->reach($unit, $by);
                }

                return;
            }
        }
    }

    /** @param list<\PhpToken> $tokens */
    private function read(string $id, array $tokens, string $file, ?string $class): void
    {
        $count = count($tokens);
        $open = [];
        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            $next = $tokens[$i + 1] ?? null;
            $previous = $tokens[$i - 1] ?? null;
            if (in_array($t->text, ['(', '[', '{'], true) || $t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $open[] = $t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) ? '{' : $t->text;
            } elseif (in_array($t->text, [')', ']', '}'], true)) {
                array_pop($open);
            }
            if ($t->is(self::INCLUDES)) {
                $this->includes($id, $tokens, $i, $file);
                continue;
            }
            if ($t->is(T_CONSTANT_ENCAPSED_STRING)) {
                $name = stripslashes(substr($t->text, 1, -1));
                $asked = $previous?->text === '(' && in_array(strtolower(($tokens[$i - 2] ?? null)?->text ?? ''), self::ASKS, true);
                // In a list or as a key it is a word; `[$object, 'method']` and `[Name::class, 'method']` are callbacks.
                $listed = end($open) === '[' || end($open) === '{' || $next?->text === '=>';
                if ($listed && $previous?->text === ',' && $next?->text === ']' && preg_match('/^\w+$/', $name) === 1) {
                    $on = $tokens[$i - 2] ?? null;
                    if ($on?->is(T_VARIABLE) && ($tokens[$i - 3] ?? null)?->text === '[') {
                        $this->callOnObject(strtolower($name), $on->text === '$this' && $class !== null ? $this->classes[$class]['name'] : null, $id);
                    } elseif ($on?->is(T_CLASS) && ($tokens[$i - 4] ?? null) !== null) {
                        $this->callStatic($this->resolve($tokens[$i - 4]->text, $file, $class), strtolower($name), $id);
                    }
                } elseif (isset($this->functions[strtolower($name)]) && !$asked && !$listed) {
                    $this->callFunction($name, $file, $id);
                } elseif (preg_match('/^\\\\?([\w\\\\]+)::(\w+)$/', $name, $m) === 1 && isset($this->definitions[strtolower($m[1])])) {
                    $this->callStatic($m[1], strtolower($m[2]), $id);
                }
                continue;
            }
            if ($t->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                if ($next?->is(T_STRING) || ($next !== null && preg_match('/^\w+$/', $next->text) === 1)) {
                    if (($tokens[$i + 2] ?? null)?->text === '(') {
                        $this->callOnObject(strtolower($next->text), $this->receiver($id, $tokens, $i, $file, $class), $id);
                    }
                    $i++;
                }
                continue;
            }
            if ($t->is(T_NEW)) {
                if ($next?->is(self::NAMES) || $next?->is(T_STATIC)) {
                    $name = $this->resolve($next->text, $file, $class);
                    $this->foreign($name, $next->line, $id);
                    foreach ($this->defined($name) as $of) {
                        $this->live($of, $id);
                        $constructor = $this->methods($of)['__construct'] ?? null;
                        if ($constructor !== null) {
                            $this->reach($constructor, $id);
                        }
                    }
                }
                continue;
            }
            if ($t->is(self::NAMES) || $t->is(T_STATIC)) {
                if ($next?->is(T_DOUBLE_COLON)) {
                    $name = $this->resolve($t->text, $file, $class);
                    $this->foreign($name, $t->line, $id);
                    foreach ($this->defined($name) as $of) {
                        $this->uses($of, $id);
                        if ($this->classes[$of]['enum']) {
                            $this->live($of, $id);
                        }
                    }
                    $member = $tokens[$i + 2] ?? null;
                    if ($member !== null && ($tokens[$i + 3] ?? null)?->text === '(') {
                        $this->callStatic($name, strtolower($member->text), $id);
                    }
                    $i += 2;
                    continue;
                }
                if ($next?->text === '(' && !$previous?->is([T_FUNCTION, T_DOUBLE_COLON]) && !$t->is(T_STATIC)) {
                    $this->callFunction($t->text, $file, $id);
                }
            }
        }
    }

    private function callStatic(string $class, string $method, string $by): void
    {
        foreach ($this->defined($class) as $of) {
            $unit = $this->methods($of)[$method] ?? null;
            if ($unit !== null) {
                $this->reach($unit, $by);
            }
        }
    }

    /**
     * The declared type of what the `->` at $i follows: $this, a typed
     * property of it, a typed parameter the unit never assigns, a variable
     * the unit only ever assigns `new Class`, or a call whose return type is
     * declared. Null for anything else.
     *
     * @param list<\PhpToken> $tokens
     */
    private function receiver(string $id, array $tokens, int $i, string $file, ?string $class): ?string
    {
        $at = $tokens[$i - 1] ?? null;
        if ($at === null) {
            return null;
        }
        if ($at->is(T_VARIABLE)) {
            return $at->text === '$this' ? ($class !== null ? $this->classes[$class]['name'] : null)
                : $this->variable($id, substr($at->text, 1), $tokens, $file, $class);
        }
        if ($at->is(T_STRING) && ($tokens[$i - 2] ?? null)?->is(T_OBJECT_OPERATOR) && ($tokens[$i - 3] ?? null)?->text === '$this' && $class !== null) {
            return $this->property($class, $at->text);
        }
        if ($at->text !== ')') {
            return null;
        }
        $depth = 0;
        for ($open = $i - 1; $open >= 0; $open--) {
            $depth += $tokens[$open]->text === ')' ? 1 : ($tokens[$open]->text === '(' ? -1 : 0);
            if ($depth === 0) {
                break;
            }
        }
        if (($tokens[$open + 1] ?? null)?->is(T_NEW)) {
            return ($tokens[$open + 2] ?? null)?->is(self::NAMES) ? $this->resolve($tokens[$open + 2]->text, $file, $class) : null;
        }
        $name = $tokens[$open - 1] ?? null;
        $before = $tokens[$open - 2] ?? null;
        if ($name === null) {
            return null;
        }
        $units = [];
        if ($before?->is(T_DOUBLE_COLON) && ($tokens[$open - 3] ?? null) !== null) {
            $on = $this->resolve($tokens[$open - 3]->text, $file, $class);
        } elseif ($before?->is(T_OBJECT_OPERATOR)) {
            $on = $this->receiver($id, $tokens, $open - 2, $file, $class);
        } elseif ($name->is(self::NAMES)) {
            $on = null;
            foreach ($this->functions[strtolower(ltrim($name->text, '\\'))] ?? [] as $unit) {
                $units[] = $unit;
            }
        } else {
            return null;
        }
        if ($on !== null) {
            foreach ($this->defined($on) as $of) {
                $units[] = $this->methods($of)[strtolower($name->text)] ?? '';
            }
        }
        $types = array_unique(array_map(function (string $unit) use ($on): ?string {
            $type = $this->returns[$unit] ?? null;
            if ($type === 'self' || $type === 'static') {
                $of = $this->units[$unit]['class'];

                return $type === 'self' && $of !== null ? $this->classes[$of]['name'] : $on;
            }

            return $type;
        }, $units));

        return count($types) === 1 ? reset($types) : null;
    }

    private function property(string $class, string $name): ?string
    {
        if (array_key_exists($name, $this->classes[$class]['types'])) {
            return $this->classes[$class]['types'][$name];
        }
        foreach ($this->classes[$class]['parents'] as $parent) {
            foreach ($this->defined($parent) as $of) {
                $type = $this->property($of, $name);
                if ($type !== null) {
                    return $type;
                }
            }
        }

        return null;
    }

    /** @param list<\PhpToken> $tokens */
    private function variable(string $id, string $name, array $tokens, string $file, ?string $class): ?string
    {
        $types = array_key_exists($name, $this->types[$id] ?? []) ? [$this->types[$id][$name]] : [];
        foreach ($tokens as $i => $token) {
            if (!$token->is(T_VARIABLE) || $token->text !== '$' . $name) {
                continue;
            }
            $next = $tokens[$i + 1] ?? null;
            $previous = $tokens[$i - 1] ?? null;
            if ($next?->text === '=') {
                $new = $tokens[$i + 2] ?? null;
                $of = $tokens[$i + 3] ?? null;
                $types[] = $new?->is(T_NEW) && $of?->is(self::NAMES) && self::isWholeNew($tokens, $i + 4)
                    ? $this->resolve($of->text, $file, $class) : null;
            } elseif (
                $previous?->is([T_AS, T_DOUBLE_ARROW, T_GLOBAL, T_STATIC]) || $previous?->text === '&'
                || $next?->is([T_COALESCE_EQUAL]) || ($previous?->text === ',' && $next?->text === ']')
                || ($previous?->text === '[' && in_array($next?->text, [',', ']'], true))
            ) {
                $types[] = null;
            }
        }
        $types = array_unique($types);

        return count($types) === 1 ? reset($types) : null;
    }

    /** Whether the `new Class` whose arguments start at $i is the whole of its statement. */
    private static function isWholeNew(array $tokens, int $i): bool
    {
        if (($tokens[$i] ?? null)?->text === '(') {
            for ($depth = 0; $i < count($tokens); $i++) {
                $depth += $tokens[$i]->text === '(' ? 1 : ($tokens[$i]->text === ')' ? -1 : 0);
                if ($depth === 0) {
                    $i++;
                    break;
                }
            }
        }

        return ($tokens[$i] ?? null)?->text === ';';
    }

    private function resolve(string $name, string $file, ?string $class): string
    {
        $own = $class !== null ? $this->classes[$class] : null;

        return match (strtolower($name)) {
            'self', 'static' => $own['name'] ?? $name,
            'parent' => $own['parents'][0] ?? $name,
            default => $this->className($name, $file),
        };
    }

    private function foreign(string $name, int $line, string $unit): void
    {
        if (!isset($this->definitions[strtolower($name)]) && !isset($this->foreign[$name . ' ' . $unit])) {
            $this->foreign[$name . ' ' . $unit] = ['class' => $name, 'line' => $line, 'unit' => $unit];
        }
    }

    /** @param list<\PhpToken> $tokens */
    private function includes(string $id, array $tokens, int $i, string $file): void
    {
        $line = $tokens[$i]->line;
        $expression = '';
        $depth = 0;
        for ($i++; $i < count($tokens); $i++) {
            $text = $tokens[$i]->text;
            if ($text === ';' || ($depth === 0 && in_array($text, [')', ',', '?', ':'], true))) {
                break;
            }
            $depth += $text === '(' ? 1 : ($text === ')' ? -1 : 0);
            $expression .= $text;
        }
        while (str_starts_with($expression, '(') && str_ends_with($expression, ')')) {
            $expression = substr($expression, 1, -1);
        }
        $directory = dirname($file) === '.' ? '' : dirname($file);
        $path = '';
        $variable = false;
        foreach (preg_split('/\.(?=[^.\'"]*(?:[\'"$A-Z_a-z]))(?=(?:[^\'"]*[\'"][^\'"]*[\'"])*[^\'"]*$)/', $expression) ?: [] as $operand) {
            if ($operand === '__DIR__') {
                $path .= $directory;
            } elseif (preg_match('/^dirname\(__DIR__(?:,(\d+))?\)$/', $operand, $m) === 1) {
                $path .= self::up($directory, (int) ($m[1] ?? 1));
            } elseif (preg_match('/^dirname\(__FILE__\)$/', $operand) === 1) {
                $path .= $directory;
            } elseif (preg_match('/^substr\((?:__DIR__|dirname\(__FILE__\)),0,-(\d+)\)$/', $operand, $m) === 1) {
                $kept = substr('/root/' . $directory, 0, -(int) $m[1]);
                $path .= ltrim(substr($kept, strlen('/root')), '/');
                if (!str_starts_with($kept, '/root')) {
                    $variable = true;
                }
            } elseif (preg_match('/^\\\\?ROOT_PATH$/', $operand) === 1) {
                $path .= '';
            } elseif (preg_match('/^\\\\?CONFIG_PATH$/', $operand) === 1) {
                $path .= '202-config';
            } elseif (preg_match('/^([\'"])([^\'"$]*)\1$/', $operand, $m) === 1) {
                $path .= $m[2];
            } else {
                $variable = true;
                break;
            }
        }
        $path = self::normal($path);
        if (!$variable) {
            if (isset($this->files[$path])) {
                $this->reach($path, $id);
            } else {
                $this->unread[] = "$file:$line $path";
            }

            return;
        }
        // Every file of the tree a literal beside it could make it is followed, and the include is still said:
        // a literal nearby is not what the variable holds.
        foreach ($tokens as $token) {
            if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $candidate = self::normal($path . '/' . substr($token->text, 1, -1));
                if (str_ends_with($candidate, '.php') && isset($this->files[$candidate])) {
                    $this->reach($candidate, $id);
                }
            }
        }
        $this->unread[] = "$file:$line $expression";
    }

    private static function up(string $directory, int $levels): string
    {
        $parts = $directory === '' ? [] : explode('/', $directory);

        return implode('/', array_slice($parts, 0, max(0, count($parts) - $levels)));
    }

    private static function normal(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }
}
