<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * A page names each of the app's own scripts and stylesheets by its bytes
 * (p202_own_asset_url()), so an upgraded page never runs the script a browser
 * kept from the last version, and a server may let the browser keep it.
 *
 * The server's half is configuration, which nothing here runs: the patterns
 * in the image's Apache configuration and the README's examples are read out and matched against
 * the URLs the shell emits, and against ones that must not be kept.
 */
final class OwnAssetUrlsTest extends TestCase
{
    /** A name of an own file that does not go through p202_own_asset_url(): why. */
    private const OTHERWISE = [
        '202-config/functions-ui-overview.php' => [
            '202-js/p202-overview.js' => 'versioned by its bytes there (p202_overview_script_version())',
        ],
        'tracking202/setup/_includes/setup_ui.php' => [
            '202-js/p202-link-assistant.js' => 'versioned by its bytes there, and left out when unreadable',
        ],
        'tracking202/static/landing.php' => [
            '202-js/p202-purlink.js' => 'asked for by an advertiser\'s landing page, on the click path',
            '202-js/p202-fb-pixel-assistant.js' => 'asked for by an advertiser\'s landing page, by the release',
        ],
        '202-account/ui-kit.php' => [
            '202-css/p202-theme.css' => 'a sentence about the file',
        ],
    ];

    /** What no server may tell a browser to keep. */
    private const NEVER_KEPT = [
        '/202-js/p202-ui.js',
        '/202-js/p202-ui.js?v=3',
        '/202-js/p202-ui.js?v=0123456789abc',
        '/202-js/p202-ui.php?v=0123456789ab',
        '/202-css/vendor/none.php?v=5.3.8',
        '/tracking202/redirect/dl.php?v=0123456789ab',
        '/202-config/temp/export.css?v=0123456789ab',
        '/',
    ];

    protected function setUp(): void
    {
        require_once SourceScan::repoRoot() . '/202-config/functions-ui.php';
    }

    public function testTheUrlNamesTheBytes(): void
    {
        $file = SourceScan::repoRoot() . '/202-js/p202-ui.js';
        $hash = substr(hash('xxh128', (string) file_get_contents($file)), 0, 12);
        self::assertSame(
            'https://x.test/p202/202-js/p202-ui.js?v=' . $hash,
            p202_own_asset_url('202-js/p202-ui.js', 'https://x.test/p202/')
        );
    }

    public function testEveryPageNamesItsOwnFilesThatWay(): void
    {
        $offences = [];
        $used = [];
        $through = 0;
        foreach (SourceScan::phpFiles() as $file => $source) {
            if (!str_contains($source, '202-js/') && !str_contains($source, '202-css/')) {
                continue;
            }
            $code = '';
            foreach (\PhpToken::tokenize($source) as $token) {
                $code .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? "\n" : $token->text;
            }
            $code = (string) preg_replace('~<!--.*?-->~s', '', $code);
            $named = '~(p202_own_asset_url\(\'|p202_shell_asset_tag\(\[\'path\' => \')?'
                . '(202-(?:js|css)/[\w.-]+\.(?:js|css))\b~';
            self::assertNotFalse(preg_match_all($named, $code, $found, PREG_SET_ORDER));
            foreach ($found as [, $call, $path]) {
                if ($call !== '' || ($file === '202-config/functions-ui.php' && self::theShellLoads($path))) {
                    $through++;
                } elseif (isset(self::OTHERWISE[$file][$path])) {
                    $used["$file $path"] = true;
                } else {
                    $offences[] = "$file names $path";
                }
            }
        }

        self::assertGreaterThan(8, $through, 'the scan read the shell\'s list and the pages\' calls');
        self::assertSame([], $offences, 'name it with p202_own_asset_url(), or list it with why not');
        $listed = [];
        foreach (self::OTHERWISE as $file => $paths) {
            foreach (array_keys($paths) as $path) {
                $listed[] = "$file $path";
            }
        }
        self::assertSame([], array_diff($listed, array_keys($used)), 'listed, and named by its file no more');
    }

    public function testTheServersKeepWhatTheShellNamesAndNothingElse(): void
    {
        // The icons' font as their stylesheet names it, then every file the shell names.
        $icons = p202_asset('bootstrap-icons.css')['path'];
        self::assertSame(1, preg_match('~url\("(fonts/[^"]+\.woff2[^"]*)"\)~', self::read($icons), $font));
        $emitted = ['/' . dirname($icons) . '/' . $font[1]];
        foreach ([['logged_in' => false], ['section' => 'tracking202', 'logged_in' => true]] as $context) {
            foreach (p202_shell_assets($context) as $items) {
                foreach ($items as $item) {
                    preg_match('~(?:src|href)="(/[^"]+)"~', p202_shell_asset_tag($item, '/'), $url);
                    if (isset($url[1])) {
                        $emitted[] = $url[1];
                    }
                }
            }
        }
        self::assertGreaterThan(15, count($emitted));

        $servers = [
            'build/docker/apache-common.conf' => self::apache('build/docker/apache-common.conf'),
            'README.md, Apache' => self::apache('README.md'),
            'README.md, nginx' => self::nginx(),
        ];
        foreach ($servers as $server => $keeps) {
            foreach ($emitted as $url) {
                self::assertTrue($keeps($url), "$server: $url is kept");
            }
            foreach (self::NEVER_KEPT as $url) {
                self::assertFalse($keeps($url), "$server: $url is not kept");
            }
        }
    }

    private static function theShellLoads(string $path): bool
    {
        foreach ([['logged_in' => false], ['section' => 'tracking202', 'logged_in' => true]] as $context) {
            foreach (p202_shell_assets($context) as $items) {
                if (in_array($path, array_column($items, 'path'), true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** The one Header line, read as Apache reads it: a path, and (a path or a query). */
    private static function apache(string $file): \Closure
    {
        $line = '~^\s*(?:echo \')?Header set Cache-Control "public, max-age=\d+, immutable" "expr='
            . '%\{REQUEST_URI\} =\~ m(#[^#]+#) && \(%\{REQUEST_URI\} =\~ m(#[^#]+#)'
            . ' \|\| %\{QUERY_STRING\} =\~ m(#[^#]+#)\)"~m';
        self::assertSame(1, preg_match_all($line, self::read($file), $m), "$file has the one line this test reads");
        [[$path], [$vendor], [$query]] = [$m[1], $m[2], $m[3]];

        return static function (string $url) use ($path, $vendor, $query): bool {
            [$uri, $string] = explode('?', $url, 2) + [1 => ''];

            return preg_match($path, $uri) === 1
                && (preg_match($vendor, $uri) === 1 || preg_match($query, $string) === 1);
        };
    }

    /** The README's map, on "$uri?$arg_v". */
    private static function nginx(): \Closure
    {
        $readme = self::read('README.md');
        self::assertSame(1, preg_match('~map "\$uri\?\$arg_v" \$p202_asset_cache \{(.*?)\n   \}~s', $readme, $map));
        self::assertStringContainsString('default "";', $map[1]);
        self::assertStringContainsString('add_header Cache-Control $p202_asset_cache;', $readme);
        self::assertSame(2, preg_match_all('~^\s+"\~([^"]+)"\s+"public, max-age=\d+, immutable";$~m', $map[1], $keys));

        return static function (string $url) use ($keys): bool {
            [$uri, $string] = explode('?', $url, 2) + [1 => ''];
            // $arg_v is the first v= of the query string.
            $v = preg_match('~(?:^|&)v=([^&]*)~', $string, $first) === 1 ? $first[1] : '';
            foreach ($keys[1] as $key) {
                if (preg_match('~' . $key . '~', "$uri?$v") === 1) {
                    return true;
                }
            }
            return false;
        };
    }

    private static function read(string $file): string
    {
        $source = file_get_contents(SourceScan::repoRoot() . '/' . $file);
        self::assertIsString($source);

        return $source;
    }
}
