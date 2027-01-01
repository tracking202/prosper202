<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * A script's request to a signed-in page says it is one (X-Requested-With),
 * so connect.php reads its session and lets it go. jQuery adds the header and
 * fetch() does not: a request without it holds the browser's session for as
 * long as it runs, and four that wait for another service kept every other
 * page and report of the session waiting with them.
 *
 * Read as text: a header is found between the function a fetch() is in (or
 * the call before it) and the call's end. A request sent another way, or by
 * a helper in another file, is not seen. sendBeacon() cannot carry a header;
 * the one page it asks, 202-cronjobs/, closes the session itself.
 */
final class ScriptRequestsReleaseTheSessionTest extends TestCase
{
    private const HEADER = "/'X-Requested-With': *'XMLHttpRequest'/";

    /** The calls without the header, by the start of their arguments: why each needs none. */
    private const WITHOUT = [
        '202-js/p202-setup.js' => [
            'window.location.href, {' => 'the page itself, read again: it shows and clears the session\'s flashes',
        ],
        '202-js/p202-chat.js' => [
            'state.pass.chat_url + path, options' => 'the chat service, which has no session here',
        ],
        '202-js/p202-purlink.js' => [
            'url.toString(), {' => 'asked by a landing page of the tracking path, which opens no session',
        ],
        'tracking202/static/landing.php' => [
            'p202EventUrl, {' => 'asked by a landing page of the tracking path, which opens no session',
            'updateUrl, {' => 'asked by a landing page of the tracking path, which opens no session',
            'refUrl, {' => 'asked by a landing page of the tracking path, which opens no session',
            'url, {' => 'the visitor\'s consent, asked by a landing page of the tracking path, which opens no session',
        ],
        'tracking202/setup/templates/mobile_apps.php' => [
            'url, init' => 'another tab\'s app is asked with credentials: omit, so it has no session',
        ],
    ];

    public function testEveryFetchSaysItIsAScriptsOrIsListed(): void
    {
        $asked = 0;
        $unmarked = [];
        $used = [];
        foreach (self::sources() as $file => $source) {
            foreach (self::fetches($source) as [$line, $arguments, $marked]) {
                $asked++;
                if ($marked) {
                    continue;
                }
                foreach (array_keys(self::WITHOUT[$file] ?? []) as $start) {
                    if (str_starts_with($arguments, (string) $start)) {
                        $used["$file: $start"] = true;
                        continue 2;
                    }
                }
                $unmarked[] = "$file:$line fetch(" . substr($arguments, 0, 60);
            }
        }

        self::assertGreaterThanOrEqual(15, $asked, 'the scan still finds the calls');
        self::assertSame([], $unmarked, "headers: { 'X-Requested-With': 'XMLHttpRequest' }, or a reason in WITHOUT");
        $listed = [];
        foreach (self::WITHOUT as $file => $calls) {
            foreach (array_keys($calls) as $start) {
                $listed[] = "$file: $start";
            }
        }
        self::assertSame([], array_values(array_diff($listed, array_keys($used))), 'listed, and no longer there');
    }

    /** @dataProvider spellings */
    public function testTheScanReadsACall(string $source, array $marked): void
    {
        self::assertSame($marked, array_column(self::fetches($source), 2));
    }

    /** @return iterable<string, array{string, list<bool>}> */
    public static function spellings(): iterable
    {
        $header = "headers: { 'X-Requested-With': 'XMLHttpRequest' }";
        yield 'in the call' => ["function a() { fetch(u, { $header }); }", [true]];
        yield 'on window, over lines' => ["window.fetch(\n  u(')'),\n  { $header }\n)", [true]];
        yield 'built above it' => ["var f = function () { var o = { $header }; return window.fetch(u, o); }", [true]];
        yield 'none' => ["function a() { fetch(u, { credentials: 'same-origin' }); }", [false]];
        yield 'in the function before' => ["function a() { var o = { $header }; } function b() { fetch(u); }", [false]];
        yield 'in the call before' => ["function a() { fetch(u, { $header }); fetch(v, {}); }", [true, false]];
        yield 'after the call' => ["function a() { fetch(u); send({ $header }); }", [false]];
        yield 'PHP\'s own' => ['$r = $s->fetch($q); S::fetch($q); function fetch($q) {} $fetch($u);', []];
        yield 'a sentence' => ['// fetch() sends no header', []];
    }

    /** @return array<string, string> */
    private static function sources(): array
    {
        $sources = SourceScan::phpFiles();
        foreach (glob(SourceScan::repoRoot() . '/202-js/*.js') ?: [] as $path) {
            $sources['202-js/' . basename($path)] = (string) file_get_contents($path);
        }

        return $sources;
    }

    /** @return list<array{int, string, bool}> line, arguments, whether the header goes with it */
    private static function fetches(string $source): array
    {
        $found = [];
        $end = 0;
        self::assertNotFalse(
            preg_match_all('/(?<![\w$>:]|function )fetch\((?!\))/', $source, $calls, PREG_OFFSET_CAPTURE),
            preg_last_error_msg()
        );
        foreach ($calls[0] as [$call, $at]) {
            $open = $at + strlen($call);
            $arguments = self::upToClose($source, $open);
            $from = max($end, (int) strrpos(substr($source, 0, $at), 'function'));
            $end = $open + strlen($arguments);
            $marked = preg_match(self::HEADER, substr($source, $from, $end - $from)) === 1;
            $found[] = [substr_count($source, "\n", 0, $at) + 1, $arguments, $marked];
        }

        return $found;
    }

    /** The text from $open to the parenthesis that closes the one before it. */
    private static function upToClose(string $source, int $open): string
    {
        $depth = 1;
        $quote = '';
        for ($i = $open, $n = strlen($source); $i < $n; $i++) {
            $c = $source[$i];
            if ($quote !== '') {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = '';
                }
            } elseif ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')' && --$depth === 0) {
                return substr($source, $open, $i - $open);
            }
        }
        self::fail('a fetch( call that does not end');
    }
}
