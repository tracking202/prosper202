<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * What a unit of code (ReachableCode) does that the redirect path may not:
 * see documentation/features/redirect-path.md for the rule, and
 * RedirectPathTest for what this does not see.
 *
 * - 'waits': talks to another machine or process, or sleeps: curl, sockets,
 *   DNS, mail, a shell, the stream functions on a URL or on a path they are
 *   handed in a variable, a client class of an extension;
 * - 'calls a value': runs code the source does not name: `$f()`, `$o->$m()`,
 *   `new $class`, `$class::m()`, call_user_func(), a function that takes a
 *   callback given a variable, eval(), an include the path of which is a
 *   variable;
 * - 'unbounded': a SELECT, UPDATE or DELETE with nothing that bounds the
 *   rows it reads (unbounded()).
 */
final class RedirectPathScan
{
    /** Always a wait: the function has no local use. */
    private const WAITS = '/^(?:curl_(?:exec|multi_exec|multi_select)|p?fsockopen|stream_socket_client|stream_select|socket_connect'
        . '|gethostby(?:name|namel|addr)|dns_get_record|dns_check_record|dns_get_mx|checkdnsrr|getmxrr|get_headers'
        . '|mail|mb_send_mail|imap_open|ftp_(?:ssl_)?connect|ssh2_connect|ldap_connect|snmp\w*get|http_(?:get|post\w*|request)'
        . '|exec|shell_exec|system|passthru|popen|proc_open|pcntl_exec|sleep|usleep|time_nanosleep|time_sleep_until'
        . '|msg_receive|sem_acquire)$/';

    /** A wait when what it opens is not a local path written in the source. */
    private const OPENS = ['file_get_contents', 'fopen', 'readfile', 'file', 'copy', 'file_put_contents',
        'simplexml_load_file', 'getimagesize', 'parse_ini_file', 'hash_file', 'md5_file', 'sha1_file'];

    private const CLIENTS = ['soapclient', 'mongodb\driver\manager', 'redis', 'pdo', 'imagick'];

    /** Functions an extension or a SAPI of PHP's defines, which the PHP that runs the tests may not have. */
    private const EXTENSIONS = '/^(?:fastcgi_finish_request|geoip_\w+|apcu_\w+)$/';

    /** Function => the positions of its callbacks. */
    private const TAKES_CALLBACK = [
        'call_user_func' => [0], 'call_user_func_array' => [0], 'forward_static_call' => [0],
        'forward_static_call_array' => [0], 'array_map' => [0], 'array_filter' => [1], 'array_walk' => [1],
        'array_walk_recursive' => [1], 'array_reduce' => [1], 'usort' => [1], 'uasort' => [1], 'uksort' => [1],
        'preg_replace_callback' => [1], 'iterator_apply' => [1], 'register_shutdown_function' => [0],
        'set_error_handler' => [0], 'set_exception_handler' => [0], 'spl_autoload_register' => [0],
        'ob_start' => [0], 'header_register_callback' => [0], 'register_tick_function' => [0],
        'func_overload' => [0],
    ];

    /** Not the path's code: PHPStan's stubs, build scripts with a DB class of their own, and an operator's settings. */
    private const NOT_SERVED = '~^(?:phpstan-legacy-stubs\.php$|build/|202-config\.php$)~';

    /** @return array{files: list<string>, found: list<array{at: string, line: int, how: string, text: string, way: string}>} path() of this tree */
    public static function ofTheTree(): array
    {
        return self::path(self::tree(), self::entries());
    }

    /** @return list<string> every file of the redirect directory */
    public static function entries(): array
    {
        return array_values(array_filter(
            array_keys(self::tree()),
            static fn (string $path): bool => str_starts_with($path, 'tracking202/redirect/')
        ));
    }

    /** @return array<string, string> */
    private static function tree(): array
    {
        return array_filter(
            SourceScan::phpFiles(),
            static fn (string $path): bool => preg_match(self::NOT_SERVED, $path) !== 1,
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Everything the code reached from $entries does that the rule is about:
     * the three kinds above, and 'foreign' (a class or function neither the
     * tree nor PHP defines), 'unread' (an include the scan cannot follow).
     *
     * @param array<string, string> $files repo-relative path => source, the tree
     * @param list<string> $entries
     * @return array{files: list<string>, found: list<array{at: string, line: int, how: string, text: string, way: string}>}
     *         `at` is file::function, or file::{main} for a file's own statements
     */
    public static function path(array $files, array $entries): array
    {
        $code = new ReachableCode($files, $entries, 'p202OnTheClickPath');
        $units = $code->units();
        $found = [];
        $add = static function (string $id, int $line, string $how, string $text) use ($units, $code, &$found): void {
            $found[] = ['at' => $units[$id]['file'] . '::' . $units[$id]['name'], 'line' => $line, 'how' => $how,
                'text' => $text, 'way' => $code->way($id)];
        };
        $byFile = [];
        foreach ($units as $id => $unit) {
            $byFile[$unit['file']][$id] = $unit;
            foreach (self::of($unit) as $does) {
                $add($id, $does['line'], $does['how'], $does['text']);
            }
            foreach (self::unknownFunctions($unit['tokens'], $code) as [$line, $name]) {
                $add($id, $line, 'foreign', $name . '()');
            }
        }
        foreach ($code->foreignClasses() as $use) {
            if (!self::isPhps($use['class'])) {
                $add($use['unit'], $use['line'], 'foreign', $use['class']);
            }
        }
        foreach ($code->unread() as $include) {
            [$at, $path] = explode(' ', $include, 2);
            [$file, $line] = explode(':', $at);
            $found[] = ['at' => $file . '::include', 'line' => (int) $line, 'how' => 'unread', 'text' => $path, 'way' => $file];
        }
        $bounds = SqlBounds::ofSchema($files);
        foreach ($byFile as $file => $own) {
            foreach (AssembledStrings::of($files[$file]) as $string) {
                $id = self::unitAt($own, $string['line']);
                if ($id !== null) {
                    foreach ($bounds->unbounded($string) as $statement) {
                        $add($id, $string['line'], 'unbounded', $statement);
                    }
                }
            }
        }

        return ['files' => $code->files(), 'found' => $found];
    }

    /** The reached unit that line $line of the file is in, the innermost; null when it is in one that is not reached. */
    private static function unitAt(array $units, int $line): ?string
    {
        $at = null;
        foreach ($units as $id => $unit) {
            if ($line < $unit['line'] || $line > $unit['end'] || ($at !== null && $units[$at]['line'] > $unit['line'])) {
                continue;
            }
            if ($unit['name'] === '{main}' && !in_array($line, array_map(static fn (\PhpToken $t): int => $t->line, $unit['tokens']), true)) {
                continue;
            }
            $at = $id;
        }

        return $at;
    }

    /** @return list<array{int, string}> calls by name of a function neither the tree nor PHP defines */
    private static function unknownFunctions(array $tokens, ReachableCode $code): array
    {
        $unknown = [];
        foreach ($tokens as $i => $t) {
            $previous = $tokens[$i - 1] ?? null;
            if (
                ($tokens[$i + 1] ?? null)?->text !== '('
                || $previous?->is([T_FUNCTION, T_NEW, T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_ATTRIBUTE])
            ) {
                continue;
            }
            $name = SourceScan::callableName($t->id, $t->text);
            if ($name !== null && !function_exists($name) && preg_match(self::EXTENSIONS, $name) !== 1 && !$code->definesFunction($name)) {
                $unknown[] = [$t->line, $t->text];
            }
        }

        return $unknown;
    }

    private static function isPhps(string $class): bool
    {
        if (in_array(strtolower($class), self::CLIENTS, true)) {
            return true; // reported as a wait, whether or not this PHP has it
        }

        return (class_exists($class, false) || interface_exists($class, false) || enum_exists($class, false))
            && (new \ReflectionClass($class))->isInternal();
    }

    /**
     * @param array{file: string, line: int, tokens: list<\PhpToken>} $unit
     * @return list<array{line: int, how: string, text: string}>
     */
    public static function of(array $unit): array
    {
        $tokens = $unit['tokens'];
        $found = [];
        $add = static function (int $i, string $how, int $length = 8) use ($tokens, &$found): void {
            $text = '';
            foreach (array_slice($tokens, $i, $length) as $token) {
                $text .= $token->is([T_NEW, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE]) ? $token->text . ' ' : $token->text;
            }
            $found[] = ['line' => $tokens[$i]->line, 'how' => $how, 'text' => $text];
        };
        foreach ($tokens as $i => $t) {
            $previous = $tokens[$i - 1] ?? null;
            $next = $tokens[$i + 1] ?? null;
            $called = $next?->text === '(';
            if ($t->is([T_EVAL])) {
                $add($i, 'calls a value');
            } elseif ($t->text === '`') {
                $add($i, 'waits');
            } elseif ($t->is(T_VARIABLE) && $called && !$previous?->is([T_NEW, T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_FUNCTION])) {
                if (!self::isWrittenHere($tokens, $t->text)) {
                    $add($i, 'calls a value', 4);
                }
            } elseif ($t->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && ($next?->is(T_VARIABLE) || $next?->text === '{')) {
                if (($tokens[$i + 2] ?? null)?->text === '(' || $next->text === '{') {
                    $add($i - 1, 'calls a value', 5);
                }
            } elseif ($t->is(T_DOUBLE_COLON) && $previous?->is(T_VARIABLE) && ($tokens[$i + 2] ?? null)?->text === '(') {
                $add($i - 1, 'calls a value', 5);
            } elseif ($t->is(T_DOUBLE_COLON) && $next?->is(T_VARIABLE) && ($tokens[$i + 2] ?? null)?->text === '(') {
                $add($i - 1, 'calls a value', 5);
            } elseif ($t->is(T_NEW) && ($next?->is(T_VARIABLE) || $next?->text === '(')) {
                $add($i, 'calls a value', 4);
            } elseif (in_array($t->text, [')', ']', '}'], true) && $called && !self::isDeclaration($tokens, $i)) {
                $add(max(0, $i - 5), 'calls a value', 8);
            } elseif ($t->is([T_NEW]) && in_array(strtolower(ltrim($next?->text ?? '', '\\')), self::CLIENTS, true)) {
                $add($i, 'waits', 3);
            } elseif ($called && !$previous?->is([T_FUNCTION, T_NEW, T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                $name = SourceScan::callableName($t->id, $t->text);
                if ($name === null) {
                    continue;
                }
                if (preg_match(self::WAITS, $name) === 1) {
                    $add($i, 'waits');
                } elseif (in_array($name, self::OPENS, true)) {
                    $first = self::argument($tokens, $i + 1, 0);
                    if (!self::isLocalPath($first)) {
                        $add($i, 'waits', 3 + count($first));
                    }
                } else {
                    foreach (self::TAKES_CALLBACK[$name] ?? [] as $position) {
                        $argument = self::argument($tokens, $i + 1, $position);
                        if ($argument !== [] && $argument[0]->is(T_VARIABLE)) {
                            $add($i, 'calls a value', 6);
                        } elseif ($argument !== [] && $argument[0]->is(T_CONSTANT_ENCAPSED_STRING)) {
                            $callback = strtolower(ltrim(substr($argument[0]->text, 1, -1), '\\'));
                            if (preg_match(self::WAITS, $callback) === 1 || in_array($callback, self::OPENS, true)) {
                                $add($i, 'waits', 6);
                            }
                        }
                    }
                }
            }
        }

        return $found;
    }

    /** Whether the unit only ever assigns $variable a closure it writes out, or a function or method it names (`f(...)`). */
    private static function isWrittenHere(array $tokens, string $variable): bool
    {
        $written = false;
        foreach ($tokens as $i => $token) {
            if (!$token->is(T_VARIABLE) || $token->text !== $variable) {
                continue;
            }
            $next = $tokens[$i + 1] ?? null;
            $previous = $tokens[$i - 1] ?? null;
            if ($next?->text === '=') {
                $j = $i + 2;
                if (($tokens[$j] ?? null)?->is(T_STATIC)) {
                    $j++;
                }
                if (!($tokens[$j] ?? null)?->is([T_FUNCTION, T_FN]) && !self::isFirstClass($tokens, $j)) {
                    return false;
                }
                $written = true;
            } elseif (
                $previous?->is([T_AS, T_GLOBAL, T_STATIC, T_CALLABLE]) || $previous?->text === '&'
                || ($previous?->is(T_DOUBLE_ARROW) && $next?->text === ')')
                || in_array(strtolower(ltrim($previous?->text ?? '', '\\')), ['closure', 'mixed'], true) || $next?->is(T_COALESCE_EQUAL)
            ) {
                return false;
            }
        }

        return $written;
    }

    /** `name(...)`, `Class::name(...)`, `$this->name(...)`, whole. */
    private static function isFirstClass(array $tokens, int $i): bool
    {
        for (; $i < count($tokens) && $tokens[$i]->text !== '('; $i++) {
            if (!$tokens[$i]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_DOUBLE_COLON, T_OBJECT_OPERATOR]) && $tokens[$i]->text !== '$this') {
                return false;
            }
        }

        return ($tokens[$i + 1] ?? null)?->is(T_ELLIPSIS) && ($tokens[$i + 2] ?? null)?->text === ')';
    }

    /** `function (...)`, `fn (...)`, `match (...)`, `if (...)` and the like: a `)` before a `(` that calls nothing. */
    private static function isDeclaration(array $tokens, int $i): bool
    {
        // `} (` and `) (`: only a call when what closes is an expression.
        if ($tokens[$i]->text === '}') {
            return true;
        }
        if ($tokens[$i]->text === ']') {
            return false;
        }
        $depth = 0;
        for ($open = $i; $open >= 0; $open--) {
            $depth += $tokens[$open]->text === ')' ? 1 : ($tokens[$open]->text === '(' ? -1 : 0);
            if ($depth === 0) {
                break;
            }
        }

        return ($tokens[$open - 1] ?? null)?->is([T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_DECLARE, T_CATCH]) ?? false;
    }

    /**
     * @param list<\PhpToken> $tokens
     * @return list<\PhpToken> the call's argument at $position, its `(` at $open
     */
    private static function argument(array $tokens, int $open, int $position): array
    {
        $argument = [];
        $depth = 0;
        for ($i = $open; $i < count($tokens); $i++) {
            $text = $tokens[$i]->text;
            if (in_array($text, ['(', '[', '{'], true)) {
                if ($depth++ === 0) {
                    continue;
                }
            } elseif (in_array($text, [')', ']', '}'], true) && --$depth === 0) {
                break;
            } elseif ($depth === 1 && $text === ',') {
                if ($position-- === 0) {
                    break;
                }
                continue;
            }
            if ($position === 0) {
                $argument[] = $tokens[$i];
            }
        }

        return $argument;
    }

    /** Whether the argument starts in the source as a path of this machine: a directory constant, or a literal that is no URL. */
    private static function isLocalPath(array $argument): bool
    {
        $first = $argument[0] ?? null;
        if ($first === null) {
            return false;
        }
        if ($first->is(T_CONSTANT_ENCAPSED_STRING)) {
            $text = substr($first->text, 1, -1);

            return str_starts_with($text, 'php://') || (str_starts_with($text, '/') && !str_starts_with($text, '//'));
        }

        return $first->is(T_DIR) || $first->is(T_FILE) || in_array($first->text, ['ROOT_PATH', 'CONFIG_PATH'], true)
            || (strtolower($first->text) === 'dirname' && ($argument[2] ?? null)?->is([T_DIR, T_FILE]));
    }
}
