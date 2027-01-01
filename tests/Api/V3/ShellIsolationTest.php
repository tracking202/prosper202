<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Tests\TestCase;

/** Check that each shell context loads existing, pinned assets and rejects unknown options. */
final class ShellIsolationTest extends TestCase
{
    /**
     * The only files the shell may load by bare path. Everything else is
     * third-party and goes through the manifest, which records its version
     * and hash. Add a first-party file here when the shell gains one.
     */
    private const FIRST_PARTY = [
        '202-css/p202-chrome.css',
        '202-css/p202-theme.css',
        '202-css/p202-components.css',
        '202-css/p202-chat.css',
        '202-js/p202-chrome.js',
        '202-js/p202-chat.js',
        '202-js/p202-ui.js',
        '202-js/chart.theme.js',
    ];

    /**
     * External script or stylesheet URLs that may appear anywhere in the
     * tree besides the manifest's pinned Highcharts build. Each is a hosted
     * service's loader, which is the service itself rather than a library
     * with a version to pin; nothing else qualifies.
     *
     * A font, an icon set or a charting library is never a service loader:
     * vendor it and pin it in the manifest. This sweep covers scripts and
     * stylesheets, including the ones a script injects at runtime; images the
     * page fetches from an ad or wallpaper service are content, not code, and
     * are out of its scope.
     */
    private const EXTERNAL_SERVICE_LOADERS = [
        'https://connect.facebook.net/en_US/fbevents.js' => 'Meta Pixel base code, loaded on an advertiser\'s landing page by the Bot202 Facebook Pixel Assistant (202-js/p202-fb-pixel-assistant.js), never by the app shell',
        'https://bzrcdn.openai.com/sdk/oaiq.min.js' => 'OpenAI\'s ChatGPT Ads pixel, loaded on an advertiser\'s simple landing page with its switch on (tracking202/static/landing.php, Click\\OpenAiPixelScript), never by the app shell',
    ];

    private const SKIP_DIRS = ['vendor', 'node_modules', 'tests', 'wordpress/tests', '.git', 'go-cli', 'docs', 'documentation', '202-js/vendor', '202-css/vendor', '202-config/temp', '202-config/data', '202-config/geo'];

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 3) . '/202-config/functions-ui.php';
    }

    public function testEveryLocalAssetExistsInEveryContext(): void
    {
        $root = dirname(__DIR__, 3);
        foreach ($this->contexts() as $label => $context) {
            $loaded = $this->filesLoaded($context);
            self::assertNotEmpty($loaded, "$label loads something");
            foreach ($loaded as $file) {
                if (!str_starts_with($file, 'https://')) {
                    self::assertFileExists($root . '/' . $file, "$label loads $file, which is not in the repository");
                }
            }
        }
    }

    public function testEveryManifestEntryIsLoaded(): void
    {
        $root = dirname(__DIR__, 3);
        $loaded = [];
        foreach ($this->contexts() as $context) {
            foreach (['css', 'js_head', 'js_page'] as $list) {
                foreach (p202_shell_assets($context)[$list] as $item) {
                    foreach (['asset', 'library'] as $key) {
                        if (isset($item[$key])) {
                            $loaded[$item[$key]] = true;
                        }
                    }
                }
            }
        }
        // A font is loaded by the stylesheet that names it, not by a tag.
        $stylesheets = '';
        foreach (array_keys($loaded) as $id) {
            $asset = p202_asset($id);
            if (isset($asset['path']) && str_ends_with($asset['path'], '.css')) {
                $stylesheets .= (string) file_get_contents($root . '/' . $asset['path']);
            }
        }

        foreach (p202_asset_manifest() as $id => $asset) {
            $location = $asset['path'] ?? $asset['url'];
            if (isset($loaded[$id])) {
                continue;
            }
            $isFont = preg_match('~\.(?:woff2?|ttf|otf|eot)$~', $location) === 1;
            self::assertTrue($isFont && str_contains($stylesheets, basename($location)), "$id is in the manifest but nothing loads it; delete it (an asset nobody loads is not kept)");
        }
    }

    public function testTheChromeLoadsFirstAndEverywhere(): void
    {
        foreach ($this->contexts() as $label => $context) {
            $assets = p202_shell_assets($context);
            self::assertSame('202-css/p202-chrome.css', $assets['css'][0]['path'] ?? '', "$label: the chrome sheet loads first");
            self::assertContains('202-js/p202-chrome.js', $this->filesLoaded($context), "$label loads the chrome script");
        }
    }

    public function testEveryBarePathTheShellLoadsIsFirstPartyAndEveryFirstPartyFileIsLoaded(): void
    {
        $root = dirname(__DIR__, 3);
        $used = [];
        foreach (self::FIRST_PARTY as $file) {
            self::assertFileExists($root . '/' . $file, "$file is in the repository");
            self::assertStringNotContainsString('/vendor/', $file, "$file is not a vendored library");
        }
        foreach ($this->contexts() as $label => $context) {
            $assets = p202_shell_assets($context);
            foreach (['css', 'js_head', 'js_page'] as $list) {
                foreach ($assets[$list] as $item) {
                    if (isset($item['asset'])) {
                        continue;
                    }
                    self::assertContains($item['path'] ?? '', self::FIRST_PARTY, "$label loads {$item['path']} by bare path; a third-party file goes through 202-config/assets.php, a first-party one is listed in this test");
                    $used[$item['path']] = true;
                }
            }
        }
        self::assertSame([], array_values(array_diff(self::FIRST_PARTY, array_keys($used))), 'every listed first-party file is loaded in some context; drop the ones that are not');
    }

    public function testChartsLoadOnlyInTheTrackingSection(): void
    {
        $highcharts = $this->toFile('highcharts.js');
        self::assertContains($highcharts, $this->filesLoaded(['section' => 'tracking202', 'logged_in' => true]));
        self::assertNotContains($highcharts, $this->filesLoaded(['section' => '202-account', 'logged_in' => true]));
        self::assertNotContains($highcharts, $this->filesLoaded(['logged_in' => false]));
    }

    /**
     * A script or stylesheet tag for another host holds up every script
     * deferred after it, for as long as that host takes: a library from one
     * is loaded by the script that needs it.
     */
    public function testNoPageWaitsForAnotherHost(): void
    {
        foreach ($this->contexts() as $label => $context) {
            foreach (p202_shell_assets($context) as $list => $items) {
                foreach ($items as $item) {
                    $tag = p202_shell_asset_tag($item, '/', $list === 'js_page');
                    self::assertMatchesRegularExpression('~ (?:src|href)="/[^/"]~', $tag, "$label: $tag");
                }
            }
        }
    }

    public function testNothingLoadsAScriptOrStylesheetFromAnUnpinnedExternalHost(): void
    {
        $root = dirname(__DIR__, 3);
        $highcharts = p202_asset('highcharts.js')['url'];
        self::assertStringContainsString('/' . p202_asset('highcharts.js')['version'] . '/', $highcharts, 'the Highcharts URL pins its version');
        $allowed = self::EXTERNAL_SERVICE_LOADERS + [$highcharts => 'pinned in the manifest'];

        $offences = [];
        $scanned = 0;
        foreach ($this->sourceFiles($root) as $file) {
            $source = (string) file_get_contents($root . '/' . $file);
            $source = (string) preg_replace('~<!--.*?-->~s', '', $source);
            $scanned++;
            $urls = [];
            preg_match_all('~<script\b[^>]*\ssrc\s*=\s*["\']?([^"\'\s>]+)~i', $source, $matches);
            $urls = array_merge($urls, $matches[1]);
            preg_match_all('~<link\b[^>]*\bstylesheet\b[^>]*>~i', $source, $links);
            foreach ($links[0] as $tag) {
                if (preg_match('~\shref\s*=\s*["\']?([^"\'\s>]+)~i', $tag, $href) === 1) {
                    $urls[] = $href[1];
                }
            }
            preg_match_all('~["\']((?:https?:)?//[^"\'\s]+\.(?:js|css))["\']~i', $source, $matches);
            $urls = array_merge($urls, $matches[1]);
            // Injected at runtime: Highcharts' stock theme built a <link> whose
            // href had no .css extension (a Google Fonts query string), so the
            // extension rules above never saw it. These forms are JavaScript —
            // `href:` is object syntax, never an <a href="…"> in markup.
            // `location.href = …` is navigation, not an asset load.
            preg_match_all('~(?:\bhref\s*:|(?<!location)\.(?:href|src)\s*=|setAttribute\s*\(\s*["\'](?:href|src)["\']\s*,)\s*["\']((?:https?:)?//[^"\'\s]+)["\']~i', $source, $matches);
            $urls = array_merge($urls, $matches[1]);
            foreach (array_unique($urls) as $url) {
                if (preg_match('~^(?:https?:)?//~i', $url) !== 1) {
                    continue; // relative: served by this install
                }
                if (str_contains($url, '<?')) {
                    continue; // built from this install's own domain at runtime
                }
                if (isset($allowed[$url])) {
                    continue;
                }
                $offences[] = "$file: $url";
            }
        }
        self::assertGreaterThan(100, $scanned, 'the sweep walked the tree');
        self::assertSame([], $offences, "External script or stylesheet loads that are neither the pinned Highcharts build nor a listed service loader (pin the file in 202-config/assets.php, or add the loader to EXTERNAL_SERVICE_LOADERS with its reason):\n" . implode("\n", $offences));
    }

    /**
     * The refusal, executed: template_top() with a leftover 'ui' (either
     * value the old option took, and one it never took) and with an option
     * nobody defined throws before a byte of the page is written, and a
     * page's usual options still render. In a process of its own, because
     * template.php opens an output buffer when it is loaded.
     */
    public function testTemplateTopRefusesAUiOption(): void
    {
        $root = dirname(__DIR__, 3);
        $script = <<<'PHP'
            $_SERVER['HTTP_HOST'] = 'example.test';
            $_SERVER['REQUEST_URI'] = '/202-account/';
            $_SERVER['SCRIPT_NAME'] = '/202-account/index.php';
            if (!function_exists('get_absolute_url')) { function get_absolute_url() { return '/'; } }
            if (!function_exists('getTrackingDomain')) { function getTrackingDomain() { return 'example.test'; } }
            require $argv[1] . '/202-config/template.php';
            $navigation = ['', '202-account'];
            $said = [];
            foreach ([['ui' => 'v2'], ['ui' => 'classic'], ['ui' => 'bootstrap5'], ['meta_description' => 'x', 'ui' => 'v2'], ['shell' => 'v2']] as $options) {
                $before = ob_get_length();
                try {
                    template_top('T', $options);
                    $said[] = 'ACCEPTED ' . json_encode($options);
                } catch (InvalidArgumentException $e) {
                    $said[] = 'REFUSED ' . json_encode($options) . ' wrote=' . (ob_get_length() - $before) . ' ' . $e->getMessage();
                }
            }
            template_top('Plain', ['meta_description' => 'd', 'body_class' => 'x']);
            $page = ob_get_clean();
            $said[] = 'RENDERED ' . (str_contains((string) $page, '<body class="' . P202_SHELL_BODY_CLASS . ' ') ? 'shell' : 'no-shell');
            preg_match_all('~<script src="[^"]*/(p202-ui|p202-chrome|jquery-3[^"/]*|bootstrap-5[^"/]*)\.js[^"]*"( defer)?></script>~', (string) $page, $tags, PREG_SET_ORDER);
            foreach ($tags as $tag) {
                $said[] = 'SCRIPT ' . $tag[1] . (($tag[2] ?? '') !== '' ? ' deferred' : ' blocking');
            }
            echo implode("\n", $said), "\n";
            PHP;
        $file = tempnam(sys_get_temp_dir(), 'p202-tt');
        self::assertIsString($file);
        file_put_contents($file, "<?php\n" . $script);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($root) . ' 2>&1', $out, $code);
        unlink($file);
        $output = implode("\n", $out);

        self::assertSame(0, $code, "the probe ran:\n$output");
        self::assertStringNotContainsString('ACCEPTED', $output, "an option template_top() does not take was accepted:\n$output");
        self::assertSame(4, substr_count($output, "wrote=0 template_top() no longer takes a 'ui' option"), "each leftover 'ui' is refused by name, before any output:\n$output");
        self::assertStringContainsString("REFUSED {\"shell\":\"v2\"} wrote=0 template_top() has no option 'shell'", $output, "an unknown option is refused by name:\n$output");
        self::assertStringContainsString('RENDERED shell', $output, "a page's usual options still render the shell:\n$output");
        foreach (['p202-ui deferred', 'p202-chrome deferred', 'jquery-3.7.1.min blocking', 'bootstrap-5.3.8.bundle.min blocking'] as $script) {
            self::assertStringContainsString("SCRIPT $script", $output, "the rendered page loads $script:\n$output");
        }
    }

    /** A manifest id resolves to its file (path or URL); a path is itself. */
    private function toFile(string $idOrPath): string
    {
        $manifest = p202_asset_manifest();
        if (isset($manifest[$idOrPath])) {
            return $manifest[$idOrPath]['path'] ?? $manifest[$idOrPath]['url'];
        }
        return $idOrPath;
    }

    /**
     * @param array<string, mixed> $context
     * @return list<string> files (manifest ids resolved), in load order
     */
    private function filesLoaded(array $context): array
    {
        $assets = p202_shell_assets($context);
        $loaded = [];
        foreach (['css', 'js_head', 'js_page'] as $list) {
            foreach ($assets[$list] as $item) {
                $loaded[] = isset($item['asset']) ? $this->toFile($item['asset']) : $item['path'];
                if (isset($item['library'])) {
                    $loaded[] = $this->toFile($item['library']);
                }
            }
        }
        return $loaded;
    }

    /**
     * Every context a page can put the shell in: signed out (the standalone
     * pages), and each section a signed-in page belongs to.
     *
     * @return array<string, array<string, mixed>>
     */
    private function contexts(): array
    {
        return [
            'signed out' => ['logged_in' => false],
            'account home' => ['section' => '202-account', 'logged_in' => true],
            'attribution dashboard' => ['section' => '202-account', 'logged_in' => true],
            'campaigns setup' => ['section' => 'tracking202', 'logged_in' => true],
            'analyze' => ['section' => 'tracking202', 'logged_in' => true],
            'tv202' => ['section' => '202-tv', 'logged_in' => true],
        ];
    }

    /**
     * Every PHP, JavaScript and HTML file that could emit or inject a tag.
     *
     * @return list<string> repo-relative paths
     */
    private function sourceFiles(string $root): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                \Tests\Support\SourceScan::tree($root),
                function (\SplFileInfo $file) use ($root): bool {
                    $relative = ltrim(str_replace($root, '', $file->getPathname()), '/');
                    foreach (self::SKIP_DIRS as $skip) {
                        if ($relative === $skip || str_starts_with($relative, $skip . '/')) {
                            return false;
                        }
                    }
                    return $file->isDir() || preg_match('/\.(php|js|html)$/', $file->getFilename()) === 1;
                }
            )
        );
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            // A directory whose children the filter all rejected has no
            // children left, so the iterator yields the directory itself as a
            // leaf. Only files are readable.
            if (!$file->isFile()) {
                continue;
            }
            $files[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
        }
        sort($files);
        return $files;
    }
}
