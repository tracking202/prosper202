<?php

declare(strict_types=1);

namespace Tests\Consent;

use Tests\Support\AssembledStrings;
use Tests\Support\CallArgs;
use Tests\Support\SourceScan;
use Tests\TestCase;

/**
 * documentation/features/privacy-policy.md lists every cookie and stored item
 * the code sets, and nothing it does not: operators copy that list into a
 * privacy policy.
 *
 * Read from the shipped PHP and JavaScript: setcookie()/setrawcookie(), the
 * landing page's createCookie(), p202Store('set', ...) and
 * p202ClickCookieJs(), and localStorage, sessionStorage and document.cookie.
 * A use of any of these the scan cannot read is a failure, not a pass; the
 * few whose name is only known at run time are in BY_HAND.
 *
 * Not held: how long each is kept, when consent holds it back, what a
 * third party's script or Maxx's loader sets, and a cookie set by code that
 * names none of the above (one written by the web server, say).
 */
final class PrivacyPolicyGuideTest extends TestCase
{
    private const PAGE = 'documentation/features/privacy-policy.md';

    private const SERVER = 'cookie from the server: ';
    private const SCRIPT = 'cookie from a script: ';
    private const STORAGE = 'browser storage: ';

    /** The page's sections the code answers for, and how what each lists is set ('' as its row says). */
    private const SECTIONS = [
        '## Cookies on your tracking domain' => self::SERVER,
        '## Cookies on your landing pages' => self::SCRIPT,
        "## Kept in the browser's storage" => self::STORAGE,
        '## Cookies for you and your team' => '',
    ];

    /**
     * Sites whose name only the running code knows: file, the name as
     * written, how many such sites the file has, and what they set. An empty
     * list is a wrapper, whose callers are read instead.
     */
    private const BY_HAND = [
        ['tracking202/static/landing.php', 'name', 1, []],            // createCookie()'s own document.cookie
        ['tracking202/static/landing.php', 'key', 1, []],             // p202Store()'s own setItem
        ['202-config/connect2.php', "' . substr(\$arguments, 1, -1) . '", 1, []], // p202ClickCookieJs()'s own createCookie
        ['tracking202/static/landing.php', 'p202SubidOrigName(offer)', 1, ['_t202SubidOrig_*', '_t202SubidOrig_p*']],
        ['202-js/p202-ui.js', 'key', 1, ['p202-disclosure:*']],
    ];

    /** @var list<string> */
    private array $unread = [];

    /** @var array<string, int> "file name-as-written" => sites */
    private array $byHand = [];

    public function testThePageListsWhatTheCodeSetsAndNothingElse(): void
    {
        $set = [self::SERVER . 'PHPSESSID' => 'the PHP session'];
        $files = 0;
        foreach (self::sources() as $file => $source) {
            $files++;
            foreach ($this->namesSetIn($file, $source) as $name) {
                $set[$name] ??= $file;
            }
        }
        self::assertGreaterThan(500, $files, 'the scan read the tree');
        self::assertSame([], $this->unread, "a cookie or stored item is set in a way this test cannot read.\n"
            . 'Name it with a literal or a constant, or add the site to BY_HAND with what it sets');
        foreach (self::BY_HAND as [$file, $written, $sites]) {
            self::assertSame($sites, $this->byHand[$file . ' ' . $written] ?? 0, "$file: sites that set a name written as $written");
        }

        $listed = self::listed(array_keys($set));
        $missing = [];
        foreach ($set as $name => $where) {
            if (!in_array($name, $listed, true)) {
                $missing[] = "$name (set in $where)";
            }
        }
        self::assertSame([], $missing, 'set by the code and not listed in ' . self::PAGE);
        self::assertSame([], array_values(array_diff($listed, array_keys($set))), 'listed in ' . self::PAGE . ' and set by nothing');
    }

    public function testEveryListedItemSaysWhatItIsForAndHowLongItIsKept(): void
    {
        foreach (array_merge(...array_values(self::rows())) as $row) {
            self::assertGreaterThanOrEqual(4, count($row), implode(' | ', $row));
            foreach ($row as $cell) {
                self::assertNotSame('', $cell, 'an empty cell beside ' . $row[0]);
            }
        }
    }

    public function testTheSampleWordingIsMarkedAsNotLegalAdvice(): void
    {
        $page = self::page();
        $sample = strstr($page, '## Sample wording');
        self::assertIsString($sample);
        self::assertStringContainsString('**Sample only, not legal advice.**', $sample);
        self::assertStringContainsString('**This is not legal advice.**', (string) strstr($page, '## ', true));
    }

    /**
     * Each spelling the scan must read, or refuse.
     *
     * @dataProvider spellings
     * @param list<string> $names
     */
    public function testTheScanReadsOrRefusesEverySpelling(string $file, string $source, array $names, bool $refused): void
    {
        $kinds = [self::SERVER, self::SCRIPT, self::STORAGE];
        self::assertSame($names, str_replace($kinds, '', $this->namesSetIn($file, $source)));
        self::assertSame($refused, $this->unread !== [], implode("\n", $this->unread));
    }

    /** @return iterable<string, array{string, string, list<string>, bool}> */
    public static function spellings(): iterable
    {
        yield 'php literal' => ['a.php', '<?php setcookie("one", $v);', ['one'], false];
        yield 'php upper case, qualified' => ['a.php', '<?php \SetCookie("one", $v);', ['one'], false];
        yield 'php raw' => ['a.php', '<?php setrawcookie("one", $v);', ['one'], false];
        yield 'php named argument' => ['a.php', '<?php setcookie(value: $v, name: "one");', ['one'], false];
        yield 'php joined' => ['a.php', '<?php setcookie("one_" . $id . "-x", $v);', ['one_*-x'], false];
        yield 'php interpolated' => ['a.php', '<?php setcookie("one_$id", $v);', ['one_*'], false];
        yield 'php constant' => [
            'a.php', '<?php setcookie(\Prosper202\Identity\RequestSignals::VISITOR_COOKIE, $v);', ['p202vid'], false,
        ];
        yield 'php variable' => ['a.php', '<?php $n = "one"; setcookie($n . "_a_" . $id, $v);', ['one_a_*'], false];
        yield 'php variable set twice' => ['a.php', '<?php $n = "one"; $n = f(); setcookie($n, $v);', [], true];
        yield 'php variable never set' => ['a.php', '<?php function f($n) { setcookie($n, 1); }', [], true];
        yield 'php spread' => ['a.php', '<?php setcookie(...$all);', [], true];
        yield 'php callable string' => ['a.php', '<?php call_user_func("setcookie", "one", 1);', [], true];
        yield 'php imported under another name' => ['a.php', '<?php use function setcookie as c; c("one", 1);', [], true];
        yield 'php header' => ['a.php', '<?php header("set-cookie: one=1");', [], true];
        yield 'php named session' => ['a.php', '<?php session_name("one");', [], true];
        yield 'php comment' => ['a.php', '<?php // setcookie("one", 1); localStorage.setItem("two", 1)', [], false];
        yield 'php click cookies' => ['a.php', '<?php echo p202ClickCookieJs(["one" => $v, "two" => $w], $_GET);', ['one', 'two'], false];
        yield 'php click cookies from a variable' => ['a.php', '<?php echo p202ClickCookieJs($all, $_GET);', [], true];
        yield 'php click cookies, one unnamed' => ['a.php', '<?php echo p202ClickCookieJs(["one" => $v, ...$all], $_GET);', ['one'], true];
        yield 'php click cookies joined' => ['a.php', '<?php echo p202ClickCookieJs(["one" => $v] + $all);', [], true];
        yield 'php click cookies, two lists' => ['a.php', '<?php echo p202ClickCookieJs(["one" => $v] + ["two" => $w]);', [], true];
        yield 'page script in php' => ['a.php', '<p></p><script>localStorage.setItem("one", 1)</script>', ['one'], false];
        yield 'script in a php string' => ['a.php', '<?php return \'createCookie(\\\'one\\\',\' . $v . \',30);\';', ['one'], false];
        yield 'js literal' => ['a.js', 'window.localStorage.setItem("one", v);', ['one'], false];
        yield 'js session storage, spaced' => ['a.js', "sessionStorage . setItem ( 'one', v);", ['one'], false];
        yield 'js variable' => ['a.js', "var K = 'one';\nlocalStorage.setItem(K, v);", ['one'], false];
        yield 'js name put in by php' => ['a.php', '<?php echo "createCookie(\'" . $n . "\',1);";', [], true];
        yield 'js joined' => ['a.js', "const K = 'one-' + id;\nlocalStorage.setItem(K, v);", ['one-*'], false];
        yield 'js variable set again' => ['a.js', "var K = 'one'; K = f(); localStorage.setItem(K, v);", [], true];
        yield 'js unknown variable' => ['a.js', 'localStorage.setItem(k, v);', [], true];
        yield 'js property' => ['a.js', 'localStorage.one = v;', [], true];
        yield 'js index' => ['a.js', 'localStorage["one"] = v;', [], true];
        yield 'js alias' => ['a.js', 'var s = localStorage; s.setItem("one", v);', [], true];
        yield 'js storage by name' => ['a.js', 'window["localStorage"].setItem("one", v);', [], true];
        yield 'js cookie' => ['a.js', "document.cookie = 'one=' + v;", ['one'], false];
        yield 'js cookie, template' => ['a.js', 'document.cookie = `one=${v}`;', [], true];
        yield 'js cookie by index' => ['a.js', "document['cookie'] = 'one=1';", [], true];
        yield 'js cookie of another document' => ['a.js', "parent.doc.cookie = 'one=1';", ['one'], false];
        yield 'js cookie store' => ['a.js', "cookieStore.set('one', v);", [], true];
        yield 'js indexed db' => ['a.js', "indexedDB.open('one');", [], true];
        yield 'js cookie read' => ['a.js', "var c = document.cookie.split(';'); if (document.cookie === '') {}", [], false];
        yield 'js helper' => ['a.js', "createCookie('one', v, 3); eraseCookie('two'); createCookie('three', '', -1);", ['one'], false];
        yield 'js helper alias' => ['a.js', "var c = createCookie; c('one', v);", [], true];
        yield 'js store helper' => ['a.js', "p202Store('get', 'one'); p202Store('set', 'two', v);", ['two'], false];
        yield 'js store helper, unknown act' => ['a.js', "p202Store(op, 'two', v);", [], true];
        yield 'js reads' => ['a.js', "localStorage.getItem('one'); localStorage.removeItem('one');", [], false];
        yield 'js comment line' => ['a.js', "// localStorage.setItem('one')\n/* document.cookie = 'two=' */\nf();", [], false];
        yield 'js after a glob in a string' => ['a.js', "f('*/*'); localStorage.setItem('one', v); g('/**/');", ['one'], false];
    }

    /** @return list<string> */
    private function namesSetIn(string $file, string $source): array
    {
        $names = [];
        if (str_ends_with($file, '.php')) {
            $names = $this->namesSetByPhp($file, $source);
            $script = '';
            foreach (token_get_all($source) as $token) {
                $script .= is_array($token)
                    ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1])
                    : $token;
            }
            $source = $script;
        }

        return array_values(array_unique([...$names, ...$this->namesSetByScript($file, $source)]));
    }

    /** @return list<string> */
    private function namesSetByPhp(string $file, string $source): array
    {
        $names = [];
        $calls = CallArgs::calls($source, ['setcookie', 'setrawcookie']);
        $called = 0;
        foreach ($calls as $call) {
            if ($call['operator'] !== '') {
                continue;
            }
            $called++;
            $name = $this->phpName($source, self::nameArgument($call['args']));
            if ($name === null) {
                $this->unread[] = "$file:{$call['line']}: {$call['name']}() with a name this test cannot read";
            } else {
                $names[] = self::SERVER . $name;
            }
        }
        foreach (CallArgs::calls($source, ['p202ClickCookieJs']) as $call) {
            $keys = self::arrayKeys($call['args'][0] ?? []);
            $read = array_map(fn (array $key): ?string => $this->phpName($source, $key), $keys);
            if ($keys === [] || in_array(null, $read, true)) {
                $this->unread[] = "$file:{$call['line']}: p202ClickCookieJs() with names this test cannot read";
            }
            foreach (array_filter($read, 'is_string') as $name) {
                $names[] = self::SCRIPT . $name;
            }
        }
        // Every other mention: a callable by name, an import, a raw header.
        $mentions = 0;
        $tokens = token_get_all($source);
        foreach ($tokens as $i => $token) {
            if (!is_array($token)) {
                continue;
            }
            $callee = SourceScan::callableName($token[0], $token[1]);
            if (in_array($callee, ['setcookie', 'setrawcookie'], true)) {
                $before = self::beside($tokens, $i, -1);
                if (!in_array($before, ['->', '?->', '::', 'function'], true) || self::beside($tokens, $i, 1) !== '(') {
                    $mentions++;
                }
            }
            if ($callee === 'session_name' && self::beside($tokens, $i, 1) === '('
                && self::beside($tokens, self::next($tokens, $i), 1) !== ')') {
                $this->unread[] = "$file:{$token[2]}: session_name() gives the session cookie another name";
            }
            $isText = in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true);
            if ($isText && preg_match('/set-cookie|^.\\\\*set(raw)?cookie.$/i', $token[1]) === 1) {
                $this->unread[] = "$file:{$token[2]}: a cookie set through a header or a callable's name";
            }
        }
        if ($mentions !== $called) {
            $this->unread[] = "$file: setcookie() named $mentions times and called $called";
        }

        return $names;
    }

    /** @return list<string> */
    private function namesSetByScript(string $file, string $source): array
    {
        // Comments that begin a line. One further in is read as code, which can only refuse too much.
        $source = (string) preg_replace('~^[ \t]*(?://[^\n]*|/\*.*?\*/)~ms', '', $source);
        $source = str_replace(["\\'", '\\"'], ["'", '"'], $source);
        $names = [];

        $sites = [];
        preg_match_all('/\b(?:localStorage|sessionStorage|indexedDB|cookieStore)\b\s*(\.\s*\w+\s*\(?|)/', $source, $uses, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($uses as $use) {
            $member = (string) preg_replace('/\s+/', '', $use[1][0]);
            if ($member === '.setItem(' && preg_match('/^(local|session)Storage/', $use[0][0]) === 1) {
                $sites[] = [self::STORAGE, self::argument($source, $use[0][1] + strlen($use[0][0]))];
            } elseif (!in_array($member, ['.getItem(', '.removeItem(', '.key(', '.length'], true)) {
                $this->unread[] = "$file: browser storage used as " . trim(substr($source, $use[0][1], 60));
            }
        }
        preg_match_all('/(?:\.\s*cookie\b|\[\s*[\'"`]cookie[\'"`]\s*\])\s*([-+*\/%&|^?<>]*=(?![=>])\s*)?/', $source, $cookies, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($cookies as $use) {
            $at = $use[0][1] + strlen($use[0][0]);
            if (str_starts_with($use[0][0], '[')) {
                $this->unread[] = "$file: a cookie reached as " . trim(substr($source, $use[0][1], 60));
            } elseif (isset($use[1])) {
                $sites[] = [self::SCRIPT, preg_match('/\G([\'"])([^\'"=;]+)=/', $source, $literal, 0, $at) === 1
                    ? "'" . $literal[2] . "'"
                    : (preg_match('/\G(\w+)\s*\+\s*([\'"])=\2/', $source, $variable, 0, $at) === 1 ? $variable[1] : trim(substr($source, $at, 40)))];
            }
        }
        preg_match_all('/(function\s+|window\.)?\bcreateCookie\b\s*(\(|=\s*createCookie\s*;)?/', $source, $helpers, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($helpers as $use) {
            if (($use[1][0] ?? '') !== '' && ($use[2][0] ?? '') !== '') {
                continue; // its declaration, and its one published name
            }
            if (($use[2][0] ?? '') !== '(') {
                $this->unread[] = "$file: createCookie used as " . trim(substr($source, $use[0][1], 60));
                continue;
            }
            $at = $use[0][1] + strlen($use[0][0]);
            $name = self::argument($source, $at);
            // An empty value that expired a day ago removes the cookie.
            if (preg_match('/\G\s*,\s*([\'"])\1\s*,\s*-1\s*\)/', $source, $erases, 0, $at + strlen($name)) !== 1) {
                $sites[] = [self::SCRIPT, $name];
            }
        }
        preg_match_all('/(function\s+)?\bp202Store\b\s*(\(\s*)?(?:([\'"])(get|set|del)\3\s*,)?/', $source, $stores, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($stores as $use) {
            if (($use[1][0] ?? '') !== '') {
                continue;
            }
            if (($use[4][0] ?? '') === '') {
                $this->unread[] = "$file: p202Store used as " . trim(substr($source, $use[0][1], 60));
            } elseif ($use[4][0] === 'set') {
                $sites[] = [self::STORAGE, self::argument($source, $use[0][1] + strlen($use[0][0]))];
            }
        }

        foreach ($sites as [$kind, $written]) {
            $written = trim($written);
            $name = self::scriptName($source, $written);
            if ($name !== null) {
                $names[] = $kind . $name;
                continue;
            }
            foreach (self::BY_HAND as [$handFile, $handWritten, , $handNames]) {
                if ($handFile === $file && $handWritten === $written) {
                    $key = "$file $written";
                    $this->byHand[$key] = ($this->byHand[$key] ?? 0) + 1;
                    foreach ($handNames as $handName) {
                        $names[] = $kind . $handName;
                    }
                    continue 2;
                }
            }
            $this->unread[] = "$file: a cookie or stored item named $written";
        }

        return $names;
    }

    /** The first argument written at $at, up to its comma or closing bracket. */
    private static function argument(string $source, int $at): string
    {
        $depth = 0;
        $quote = '';
        for ($i = $at, $n = strlen($source); $i < $n; $i++) {
            $c = $source[$i];
            if ($quote !== '') {
                $quote = $c === $quote ? '' : $quote;
            } elseif ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
            } elseif (($c === ',' || $c === ')') && $depth === 0) {
                break;
            } else {
                $depth += (int) in_array($c, ['(', '[', '{'], true) - (int) in_array($c, [')', ']', '}'], true);
            }
        }

        return substr($source, $at, $i - $at);
    }

    /** A script's expression as a name, `*` for each part only known at run time; null when no part is. */
    private static function scriptName(string $source, string $written, int $depth = 0): ?string
    {
        if (preg_match('/^[A-Za-z_$][\w$]*$/', $written) === 1) {
            $quoted = preg_quote($written, '/');
            // Written once, where it is declared.
            if ($depth > 3 || preg_match_all('/(?<![\w$.])' . $quoted . '\s*=(?![=>])/', $source) !== 1
                || preg_match('/\b(?:var|let|const)\s+' . $quoted . '\s*=\s*([^;,\n]+)[;,]/', $source, $declared) !== 1) {
                return null;
            }

            return self::scriptName($source, trim($declared[1]), $depth + 1);
        }
        $name = '';
        $known = false;
        foreach (preg_split('/\s*\+\s*/', $written) ?: [] as $part) {
            if (preg_match('/^([\'"])([\w:.-]*)\1$/', $part, $literal) === 1) {
                $name .= $literal[2];
                $known = true;
            } else {
                $name .= '*';
            }
        }

        return $known ? $name : null;
    }

    /**
     * @param list<list<mixed>> $args
     * @return list<mixed>
     */
    private static function nameArgument(array $args): array
    {
        foreach ($args as $arg) {
            if (is_array($arg[0] ?? null) && strtolower($arg[0][1]) === 'name' && ($arg[1] ?? null) === ':') {
                return array_slice($arg, 2);
            }
        }

        return ($args[0][1] ?? null) === ':' ? [] : $args[0] ?? [];
    }

    /**
     * A PHP expression as a name, `*` for each part only known at run time;
     * null when it is not strings, constants and once-set variables joined.
     *
     * @param list<mixed> $tokens
     */
    private function phpName(string $source, array $tokens, int $depth = 0): ?string
    {
        $name = '';
        $known = false;
        foreach (self::joined($tokens) as $part) {
            $text = trim(CallArgs::text($part));
            if ($text === '') {
                return null;
            }
            $value = null;
            if (count($part) === 1 && is_array($part[0]) && $part[0][0] === T_CONSTANT_ENCAPSED_STRING) {
                $value = stripslashes(substr($text, 1, -1));
            } elseif (preg_match('/^"([^"\\\\]*)"$/', $text, $assembled) === 1) {
                $value = (string) preg_replace('/\{\$[^}]*\}|\$\w+(?:->\w+|\[\w+\])?/', '*', $assembled[1]);
            } elseif (preg_match('/^\\\\?[\w\\\\]+::\w+$/', $text) === 1) {
                $constant = $this->constant($source, $text);
                if ($constant === null) {
                    return null;
                }
                $value = $constant;
            } elseif (preg_match('/^\$\w+$/', $text) === 1 && $depth < 3) {
                $value = $this->phpVariable($source, $text, $depth);
            } elseif (str_starts_with($text, '...')) {
                return null;
            }
            $known = $known || ($value !== null && trim($value, '*') !== '');
            $name .= $value ?? '*';
        }

        return $known ? $name : null;
    }

    private function phpVariable(string $source, string $variable, int $depth): ?string
    {
        $tokens = self::tokens(substr($source, (int) strpos($source, '<?php') + 5));
        $value = null;
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || $token[1] !== $variable || ($tokens[$i + 1] ?? null) !== '=') {
                continue;
            }
            if ($value !== null) {
                return null; // set in two places
            }
            $value = [];
            for ($j = $i + 2; isset($tokens[$j]) && $tokens[$j] !== ';'; $j++) {
                $value[] = $tokens[$j];
            }
        }

        return $value === null ? null : $this->phpName($source, $value, $depth + 1);
    }

    private function constant(string $source, string $expression): ?string
    {
        foreach (\PhpToken::tokenize($source) as $at => $token) {
            if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                && $token->text === strstr($expression, '::', true)) {
                $value = AssembledStrings::constantAt($source, $expression, $at);
                if (is_string($value)) {
                    return $value;
                }
            }
        }

        return null;
    }

    /**
     * The keys of an array literal, each as its tokens: an element with none
     * (`...$more` is one) as []. [] when it is not a literal.
     *
     * @param list<mixed> $arg
     * @return list<list<mixed>>
     */
    private static function arrayKeys(array $arg): array
    {
        $depth = 0;
        foreach ($arg as $i => $token) {
            $depth += (int) in_array($token, ['(', '['], true) - (int) in_array($token, [')', ']'], true);
            if ($depth === 0 && ($arg[0] !== '[' || $i < count($arg) - 1)) {
                return []; // not one literal and nothing else
            }
        }
        $keys = [];
        foreach (self::joined(array_slice($arg, 1, -1), ',') as $element) {
            if ($element === []) {
                continue; // a trailing comma
            }
            $arrow = array_search(T_DOUBLE_ARROW, array_map(static fn ($t) => is_array($t) ? $t[0] : $t, $element), true);
            $keys[] = $arrow === false ? [] : array_slice($element, 0, $arrow);
        }

        return $keys;
    }

    /**
     * @param list<mixed> $tokens
     * @return list<list<mixed>> the operands of $operator at the expression's own level
     */
    private static function joined(array $tokens, string $operator = '.'): array
    {
        $parts = [[]];
        $depth = 0;
        foreach ($tokens as $token) {
            if ($token === $operator && $depth === 0) {
                $parts[] = [];
                continue;
            }
            $depth += (int) in_array($token, ['(', '['], true) - (int) in_array($token, [')', ']'], true);
            $parts[count($parts) - 1][] = $token;
        }

        return $parts;
    }

    /** @return list<mixed> */
    private static function tokens(string $code): array
    {
        return array_values(array_filter(
            array_slice(token_get_all('<?php ' . $code), 1),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
    }

    /** @param list<mixed> $tokens */
    private static function next(array $tokens, int $at, int $step = 1): int
    {
        do {
            $at += $step;
        } while (is_array($tokens[$at] ?? null) && in_array($tokens[$at][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true));

        return $at;
    }

    /** @param list<mixed> $tokens */
    private static function beside(array $tokens, int $at, int $step): string
    {
        $token = $tokens[self::next($tokens, $at, $step)] ?? '';

        return strtolower(is_array($token) ? $token[1] : $token);
    }

    /** @return iterable<string, string> the PHP and JavaScript an install serves, third-party libraries aside */
    private static function sources(): iterable
    {
        yield from SourceScan::phpFiles();
        $root = SourceScan::repoRoot();
        foreach (['202-account', '202-charts', '202-config', '202-js', '202-Mobile', 'api', 'tracking202'] as $dir) {
            if (!is_dir("$root/$dir")) {
                continue;
            }
            $tree = new \RecursiveIteratorIterator(SourceScan::tree("$root/$dir"));
            foreach ($tree as $entry) {
                $file = substr($entry->getPathname(), strlen($root) + 1);
                if (preg_match('/\.(?:js|jsx|mjs|html?)$/', $file) !== 1 || str_starts_with($file, '202-js/vendor/')) {
                    continue;
                }
                $source = file_get_contents($entry->getPathname());
                self::assertIsString($source, "$file could not be read");
                yield $file => $source;
            }
        }
    }

    private static function page(): string
    {
        $page = file_get_contents(SourceScan::repoRoot() . '/' . self::PAGE);
        self::assertIsString($page);

        return $page;
    }

    /** @return array<string, list<list<string>>> the rows of each section's table */
    private static function rows(): array
    {
        $rows = [];
        foreach (array_keys(self::SECTIONS) as $heading) {
            $section = strstr(self::page(), "\n$heading\n");
            self::assertIsString($section, self::PAGE . " has no section $heading");
            $section = explode("\n## ", substr($section, strlen($heading) + 2))[0];
            preg_match_all('/^\|(.+)\|$/m', $section, $lines);
            self::assertGreaterThan(2, count($lines[1]), "$heading has a table");
            foreach (array_slice($lines[1], 2) as $line) {
                $rows[$heading][] = array_map('trim', explode('|', $line));
            }
        }

        return $rows;
    }

    /**
     * @param list<string> $set what the code sets
     * @return list<string>
     */
    private static function listed(array $set): array
    {
        $names = [];
        foreach (self::rows() as $heading => $rows) {
            foreach ($rows as $row) {
                self::assertGreaterThan(0, preg_match_all('/`([^`]+)`/', $row[0], $spans), 'a row names no cookie: ' . $row[0]);
                foreach ($spans[1] as $name) {
                    $name = (string) preg_replace('/<[^>]+>/', '*', $name);
                    $kind = self::SECTIONS[$heading];
                    if ($kind === '') {
                        self::assertContains($row[1], ['Cookie', 'Storage'], $row[0]);
                        $kind = $row[1] === 'Storage' ? self::STORAGE
                            : (in_array(self::SCRIPT . $name, $set, true) ? self::SCRIPT : self::SERVER);
                    }
                    $names[] = $kind . $name;
                }
            }
        }

        return array_values(array_unique($names));
    }
}
