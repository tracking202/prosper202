<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * No served file writes a URL of this install from the root of the domain:
 * the install may be served under a path (TrackingBaseUrl::configuredPath()),
 * where `/202-account/…` is the brand's own site.
 *
 * Read: every PHP string, HTML and interpolated text, and the app's own .js,
 * .css and .htaccess files. Reported: a path naming a top-level entry of the
 * install at the start of a string, after `location:` or `url=`, or straight
 * after a quote, `=`, `(` or `,`. In PHP the right-hand side of a `.` passes
 * only when what is joined in front is a base this test knows (FRONT_*).
 *
 * Not seen: a path put together at run time ('/' . $dir), one a variable of
 * a known name carries from somewhere else, and prose ("at /202-config/…").
 */
final class RootAbsoluteUrlTest extends TestCase
{
    /** Functions whose result is a base URL, a base path or a directory. */
    private const FRONT_CALLS = ['dirname', 'substr', 'rtrim', 'realpath', 'saasBaseUrl', 'siteUrl'];

    /** Variables that hold one, by the names the tree uses. */
    private const FRONT_VARIABLES = [
        '$base', '$origin', '$root', '$rootPath', '$installDir', '$installRoot', '$p202EventRoot', '$p202LegacyFeedRoot', '$p202PostbackRoot', '$p202ReferralRoot',
    ];

    /** Path => [the text, why it is not a URL written from the root]. */
    private const EXCEPTIONS = [
        '202-account/administration.php' => ['/202-config/geo', 'names a directory of the install in a message'],
        '202-config/Fraud/IpqsClient.php' => ['/api/json/ip/', 'a path of the IPQS service'],
        '202-config/License/Entitlement/CurlLicencePortal.php' => ['/api/v2/entitlements/', 'a path of the licence portal'],
        '202-config/Links/TrackerLinkCheck.php' => ['/tracking202/redirect/', 'looked for anywhere in a pasted link\'s path'],
        '202-config/Lpo/MaxxClient.php' => ['/api/', 'a path of the hosted service'],
        '202-config/Lpo/PairingClient.php' => ['/api/', 'a path of the hosted service'],
        'api/legacy/functions.php' => ['/api/', 'the path an audit log entry records'],
        'api/v3/Controllers/AppSchemaController.php' => ['/api/v3/apps/installs', 'the SDK contract: appended to the server URL, base path included'],
        'api/v3/Support/AiWatchers.php' => ['/api/watchers', 'a path of the hosted service'],
        'api/v3/Support/RemoteApiClient.php' => ['/api/v3', 'looked for in, and appended to, another install\'s URL'],
        'api/v3/index.php' => ['/api', 'stripped from TrackingBaseUrl::pathInInstall()'],
        'tracking202/analyze/templates/mobile_apps.php' => ['/tracking202/', 'looked for in the page\'s own URL'],
        'tracking202/update/reports/.htaccess' => ['/202-404.php', 'a RewriteRule target: the server resolves it on its own document root'],
    ];

    private const SKIPPED = ['tests/', 'go-cli/', 'build/', 'scripts/', 'sdk/', 'docs/', 'documentation/', 'dist/', 'vendor/', 'node_modules/', '.claude/', '.github/'];

    private static function entries(): string
    {
        $names = [];
        foreach ((array) scandir(SourceScan::repoRoot()) as $name) {
            if (is_string($name) && $name !== '' && $name[0] !== '.') {
                $names[] = preg_quote($name, '#');
            }
        }
        self::assertContains('tracking202', $names);

        return implode('|', $names);
    }

    /** @return list<array{int, string}> offset, path */
    private static function inText(string $text, bool $fromStart): array
    {
        static $entries = null;
        $entries ??= self::entries();
        $pattern = '#(?:' . ($fromStart ? '^|' : '') . 'location:\s*|url=|["\'=(,`]\s*)(/(?:' . $entries
            . ')(?=[/?\#"\'\s>)`\\\\]|$)[^"\'\s>)`\\\\]*)#i';
        $n = preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE);
        self::assertNotFalse($n);

        return array_map(static fn (array $hit): array => [(int) $hit[1], (string) $hit[0]], $m[1]);
    }

    /**
     * Whether what stands in front of the `.` at $dot is a known base.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function knownFront(array $tokens, int $dot): bool
    {
        $front = $tokens[$dot - 1] ?? null;
        if (is_array($front)) {
            $of = $tokens[$dot - 3] ?? null;
            if ($front[1] === 'root' && is_array($of) && $of[1] === '$this' && ($tokens[$dot - 2][0] ?? null) === T_OBJECT_OPERATOR) {
                return true; // the install's directory
            }

            return $front[0] === T_DIR
                || $front[1] === 'ROOT_PATH'
                || ($front[0] === T_VARIABLE && in_array($front[1], self::FRONT_VARIABLES, true));
        }
        if ($front === ']') {
            $key = $tokens[$dot - 2] ?? null;
            $name = $tokens[$dot - 4] ?? null;

            return is_array($key) && is_array($name) && $name[1] === '$_SERVER' && trim($key[1], '\'"') === 'DOCUMENT_ROOT';
        }
        if ($front !== ')') {
            return false;
        }
        $depth = 0;
        for ($i = $dot - 1; $i >= 0; $i--) {
            if ($tokens[$i] === ')') {
                $depth++;
            } elseif ($tokens[$i] === '(' && --$depth === 0) {
                $name = $tokens[$i - 1] ?? null;

                return is_array($name) && in_array(ltrim($name[1], '\\'), self::FRONT_CALLS, true);
            }
        }

        return false;
    }

    /** @return list<array{int, string}> line, path */
    private static function inPhp(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $found = [];
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || !in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_INLINE_HTML, T_ENCAPSED_AND_WHITESPACE], true)) {
                continue;
            }
            $literal = $token[0] === T_CONSTANT_ENCAPSED_STRING;
            $text = $literal ? substr($token[1], 1, -1) : $token[1];
            // The start of a piece is the start of a URL only where a string starts.
            $before = $tokens[$i - 1] ?? null;
            $starts = $literal
                ? !($before === '.' && self::knownFront($tokens, $i - 1))
                : ($token[0] === T_ENCAPSED_AND_WHITESPACE && ($before === '"' || (is_array($before) && $before[0] === T_START_HEREDOC)));
            foreach (self::inText($text, $starts) as [$offset, $path]) {
                $found[] = [$token[2] + substr_count(substr($text, 0, $offset), "\n"), $path];
            }
        }

        return $found;
    }

    /** @return list<array{int, string}> line, path */
    private static function inAsset(string $path, string $source): array
    {
        // Block comments go, their lines stay.
        $code = (string) preg_replace_callback('#/\*.*?\*/#s', static fn (array $m): string => str_repeat("\n", substr_count($m[0], "\n")), $source);
        $found = [];
        foreach (explode("\n", $code) as $i => $line) {
            $text = str_ends_with($path, '.htaccess')
                ? (string) preg_replace('/^\s*(?:RewriteRule|ErrorDocument|Redirect\w*)\s+\S+\s+/i', '=', (string) preg_replace('/^\s*#.*/', '', $line))
                : (string) preg_replace('#^\s*//.*#', '', $line);
            foreach (self::inText($text, false) as [, $url]) {
                $found[] = [$i + 1, $url];
            }
        }

        return $found;
    }

    /** @return iterable<string, string> the app's own scripts, styles and Apache files */
    private static function assets(): iterable
    {
        $root = SourceScan::repoRoot();
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            SourceScan::tree($root),
            static fn (\SplFileInfo $f): bool => !($f->isDir() && (in_array($f->getFilename(), ['.git', 'vendor', 'node_modules'], true)
                || self::skipped(substr($f->getPathname(), strlen($root) + 1) . '/')))
        ));
        foreach ($files as $file) {
            $path = substr((string) $file->getPathname(), strlen($root) + 1);
            if (preg_match('/(?:\.js|\.css|\.html|(?:^|\/)\.htaccess)$/', $path) === 1 && !str_contains($path, '.min.')) {
                yield $path => (string) file_get_contents((string) $file->getPathname());
            }
        }
    }

    private static function skipped(string $path): bool
    {
        foreach (self::SKIPPED as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public function testNoServedFileWritesAUrlFromTheRootOfTheDomain(): void
    {
        $hits = [];
        $php = 0;
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (!self::skipped($path)) {
                $php++;
                $hits[$path] = self::inPhp($source);
            }
        }
        $assets = 0;
        foreach (self::assets() as $path => $source) {
            $assets++;
            $hits[$path] = self::inAsset($path, $source);
        }
        $found = [];
        $used = [];
        foreach ($hits as $path => $inFile) {
            foreach ($inFile as [$line, $text]) {
                if (isset(self::EXCEPTIONS[$path]) && str_starts_with($text, self::EXCEPTIONS[$path][0])) {
                    $used[$path] = true;
                } else {
                    $found[] = "$path:$line  $text";
                }
            }
        }

        self::assertGreaterThan(500, $php, 'the scan reads the app');
        self::assertGreaterThan(10, $assets);
        self::assertSame([], $found, "A URL of this install is written from the root of the domain:\n  " . implode("\n  ", $found)
            . "\nServed under a path it is the brand's page. Start it with get_absolute_url(), p202InstallPath() or TrackingBaseUrl.");
        self::assertSame([], array_values(array_diff(array_keys(self::EXCEPTIONS), array_keys($used))), 'an exception nothing needs');
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function shapes(): iterable
    {
        yield 'HTML' => ['<a href="/202-account/">', ['/202-account/']];
        yield 'HTML, unquoted' => ['<form action=/tracking202/x.php>', ['/tracking202/x.php']];
        yield 'a header' => ["<?php header('Location: /202-login.php');", ['/202-login.php']];
        yield 'a string' => ["<?php \$u = '/api/v3/x';", ['/api/v3/x']];
        yield 'an argument' => ["<?php f(1, '/tracking202/setup/x.php');", ['/tracking202/setup/x.php']];
        yield 'markup in a string' => ["<?php echo '<img src=\"/202-img/a.gif\">';", ['/202-img/a.gif']];
        yield 'escaped quotes' => ['<?php echo "<img src=\"/202-img/a.gif\">";', ['/202-img/a.gif']];
        yield 'interpolated' => ['<?php $u = "/api/v3/x?id=$id";', ['/api/v3/x?id=']];
        yield 'a heredoc' => ["<?php \$h = <<<H\n<a href=\"/202-account/x.php\">\nH;", ['/202-account/x.php']];
        yield 'script in the page' => ["<script>fetch('/api/v3/clicks')</script>", ['/api/v3/clicks']];
        yield 'a style in the page' => ['<style>a{background:url(/202-img/x.png)}</style>', ['/202-img/x.png']];
        yield 'joined to markup' => ["<?php echo '<a href=\"' . '/202-account/x.php';", ['/202-account/x.php']];
        yield 'joined to a host' => ["<?php \$u = 'https://' . \$host . '/tracking202/x.php';", ['/tracking202/x.php']];
        yield 'joined to an unknown call' => ["<?php \$u = host() . '/tracking202/x.php';", ['/tracking202/x.php']];
        yield 'an include' => ["<?php require dirname(__DIR__, 2) . '/202-config/connect.php';", []];
        yield 'an include by __DIR__' => ["<?php require __DIR__ . '/202-config/connect.php';", []];
        yield 'the base in front' => ["<?php \$u = rtrim(get_absolute_url(), '/') . '/202-account/';", []];
        yield 'a base in a variable' => ["<?php \$u = \$base . '/202-account/';", []];
        yield 'interpolated after a base' => ['<?php $u = "{$base}/202-account/";', []];
        yield 'another site' => ['<a href="https://example.com/api/x">', []];
        yield 'no entry of the install' => ['<a href="/nowhere">', []];
        yield 'a comment' => ["<?php // '/202-login.php'\n", []];
    }

    /**
     * @dataProvider shapes
     * @param list<string> $expected
     */
    public function testTheShapesItReads(string $source, array $expected): void
    {
        self::assertSame($expected, array_column(self::inPhp($source), 1));
    }

    public function testTheShapesItReadsOutsidePhp(): void
    {
        self::assertSame([[2, '/api/v3/x']], self::inAsset('a.js', "// '/202-js/x.js'\nfetch('/api/v3/x');"));
        self::assertSame([[4, '/202-img/x.png']], self::inAsset('a.css', "/*\nurl(/202-img/y.png)\n*/\na{background:url( /202-img/x.png)}"));
        self::assertSame([[1, '/202-404.php']], self::inAsset('x/.htaccess', "ErrorDocument 404 /202-404.php\n# RewriteRule .* /202-404.php"));
    }
}
