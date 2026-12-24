<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\UnsavedClickRedirects;

/**
 * The real dl.php, lp.php and off.php, run in a child PHP against a stand-in for
 * connect2.php (tests/fixtures/fallback-harness/), to see what each writes to
 * its MySQL-down fallback key. connect2.php itself needs a database and
 * memcached, so it cannot be loaded here.
 */
final class FallbackRedirectScriptsTest extends TestCase
{
    private const NEW_URL = 'https://offer.example/new?o=1';
    private const OLD_FALLBACK = 'https://retired.example/old&subid=p202';
    private const ACIP = '777';
    private const LPIP = '555';
    private const T202ID = '42';

    private static string $tree = '';

    public static function setUpBeforeClass(): void
    {
        $repo = dirname(__DIR__, 2);
        self::$tree = sys_get_temp_dir() . '/p202-fallback-' . bin2hex(random_bytes(4));
        mkdir(self::$tree . '/tracking202/redirect', 0777, true);
        mkdir(self::$tree . '/202-config/Http', 0777, true);
        mkdir(self::$tree . '/202-config/temp', 0777, true);
        foreach (['dl.php', 'lp.php', 'off.php'] as $script) {
            copy(self::script($repo, $script), self::$tree . '/tracking202/redirect/' . $script);
        }
        foreach (['connect2.php', 'harness-functions.php'] as $stub) {
            copy($repo . '/tests/fixtures/fallback-harness/' . $stub, self::$tree . '/202-config/' . $stub);
        }
        file_put_contents(self::$tree . '/202-config/class-dataengine-slim.php', "<?php\n");
        // off.php loads it by hand, before the bootstrap (and its autoloader).
        copy($repo . '/202-config/Http/ClickCookie.php', self::$tree . '/202-config/Http/ClickCookie.php');
    }

    public static function tearDownAfterClass(): void
    {
        $files = [
            'tracking202/redirect/dl.php', 'tracking202/redirect/lp.php', 'tracking202/redirect/off.php',
            '202-config/connect2.php', '202-config/harness-functions.php', '202-config/class-dataengine-slim.php',
            '202-config/Http/ClickCookie.php',
        ];
        foreach ($files as $file) {
            @unlink(self::$tree . '/' . $file);
        }
        foreach (['', '.lock', '.tmp'] as $suffix) {
            @unlink(UnsavedClickRedirects::path(self::$tree) . $suffix);
        }
        foreach (['tracking202/redirect', 'tracking202', '202-config/Http', '202-config/temp', '202-config', ''] as $dir) {
            @rmdir(self::$tree . '/' . $dir);
        }
    }

    /** A click with no public id: the branch that used to redirect and exit without refreshing. */
    public function testOffWithoutAPublicClickIdRefreshesTheFallback(): void
    {
        $run = self::off(pci: false, url: self::NEW_URL, cached: self::OLD_FALLBACK);

        self::assertSame([self::offKey() => self::NEW_URL . '&subid=p202'], $run['writes']);
    }

    public function testOffWithoutAPublicClickIdAndNoUrlDisablesTheFallback(): void
    {
        $run = self::off(pci: false, url: '', cached: self::OLD_FALLBACK);

        self::assertSame(
            [self::offKey() => ''],
            $run['writes'],
            'the suffix alone is truthy and would be redirected to'
        );
    }

    public function testOffWithoutAPublicClickIdLeavesACurrentFallbackAlone(): void
    {
        $run = self::off(pci: false, url: self::NEW_URL, cached: self::NEW_URL . '&subid=p202');

        self::assertContains(self::offKey(), $run['reads'], 'the run never reached the refresh');
        self::assertSame([], $run['writes']);
    }

    public function testOffWithAPublicClickIdRefreshesTheFallback(): void
    {
        $run = self::off(pci: true, url: self::NEW_URL, cached: self::OLD_FALLBACK);

        self::assertSame([self::offKey() => self::NEW_URL . '&subid=p202'], $run['writes']);
    }

    public function testOffWithAPublicClickIdAndNoUrlDisablesTheFallback(): void
    {
        $run = self::off(pci: true, url: '', cached: self::OLD_FALLBACK);

        self::assertSame([self::offKey() => ''], $run['writes']);
    }

    public function testLpRefreshesTheFallback(): void
    {
        $run = self::lp(url: self::NEW_URL, cached: self::OLD_FALLBACK);

        self::assertSame([self::lpKey() => self::NEW_URL . '&subid=p202'], $run['writes']);
    }

    public function testLpWithNoUrlDisablesTheFallback(): void
    {
        $run = self::lp(url: '', cached: self::OLD_FALLBACK);

        self::assertSame([self::lpKey() => ''], $run['writes']);
    }

    public function testDlRefreshesTheFallback(): void
    {
        $run = self::dl(url: self::NEW_URL, cached: 'https://retired.example/old');

        self::assertSame([self::dlKey() => self::NEW_URL], $run['writes']);
    }

    public function testDlLeavesACurrentFallbackAlone(): void
    {
        $run = self::dl(url: self::NEW_URL, cached: self::NEW_URL);

        self::assertContains(self::dlKey(), $run['reads'], 'the run never reached the refresh');
        self::assertSame([], $run['writes']);
    }

    public function testDlWithNoUrlDisablesTheFallback(): void
    {
        foreach (['', null] as $url) {
            $run = self::dl(url: $url, cached: 'https://retired.example/old');

            self::assertSame([self::dlKey() => ''], $run['writes'], var_export($url, true));
        }
    }

    public function testDlStoresTheFallbackOnACacheMiss(): void
    {
        $run = self::dl(url: self::NEW_URL, cached: null);

        self::assertSame([self::dlKey() => self::NEW_URL], $run['writes']);
    }

    private static function dlKey(): string
    {
        return md5('url_' . self::T202ID . 'h');
    }

    private static function offKey(): string
    {
        return md5('ac_' . self::ACIP . 'h');
    }

    private static function lpKey(): string
    {
        return md5('lp_' . self::LPIP . 'h');
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function outageRedirects(): iterable
    {
        yield 'dl.php' => ['dl.php', [
            'get' => ['t202id' => self::T202ID], 'cookie' => [], 'row' => [],
            'cache' => [self::dlKey() => self::NEW_URL . '&subid=[[subid]]'],
        ]];
        yield 'lp.php' => ['lp.php', [
            'get' => ['lpip' => self::LPIP], 'cookie' => [], 'row' => [],
            'cache' => [self::lpKey() => self::NEW_URL . '&subid=[[subid]]'],
        ]];
        yield 'off.php' => ['off.php', [
            'get' => ['acip' => self::ACIP], 'cookie' => [], 'row' => [],
            'cache' => [self::offKey() => self::NEW_URL . '&subid=[[subid]]'],
        ]];
    }

    /**
     * With the database refusing the connection, each script sends the
     * visitor to the URL it keeps for an outage, and counts the click it did
     * not save where Settings and the health check read it.
     *
     * @dataProvider outageRedirects
     * @param array<string, mixed> $request
     */
    public function testAnOutageRedirectIsCounted(string $script, array $request): void
    {
        @unlink(UnsavedClickRedirects::path(self::$tree));
        $request['down'] = true;
        $key = (string) array_key_first($request['cache']);

        $first = self::runScript($script, $request);
        self::assertContains($key, $first['reads'], 'the run never reached the outage redirect');
        self::assertSame(302, $first['status'], 'the visitor is redirected');
        self::assertIsString($first['url']);
        self::assertStringStartsWith(self::NEW_URL . '&subid=', $first['url']);
        self::assertStringNotContainsString('[[', $first['url']);
        self::assertSame('', $first['output'], 'nothing is printed before the redirect');
        self::runScript($script, $request);

        $counted = UnsavedClickRedirects::read(self::$tree);
        self::assertSame('counted', $counted['state']);
        self::assertSame(2, $counted['count']);
    }

    /**
     * A visitor who refuses is asked for by the redirects kept in memcache
     * too: the request alone says it, as no click is recorded or read.
     *
     * @dataProvider outageRedirects
     * @param array<string, mixed> $request
     */
    public function testAnOutageRedirectRemovesARefusedVisitorsClickCookies(string $script, array $request): void
    {
        $request['down'] = true;
        $request['get']['p202_consent'] = '0';
        $run = self::runScript($script, $request);

        self::assertSame(302, $run['status']);
        self::assertSame([[0, $request['get']]], $run['forgot']);
    }

    /** off.php naming a click the offer's account does not have goes to the kept URL. */
    public function testOffToAnUnknownClickRemovesARefusedVisitorsClickCookies(): void
    {
        $get = ['acip' => self::ACIP, 'pci' => '9', 'p202_consent' => '0'];
        $run = self::runScript('off.php', [
            'get' => $get, 'cookie' => [], 'row' => ['aff_campaign_id' => '3'], 'cache' => [self::offKey() => self::NEW_URL],
        ]);

        self::assertSame([302, self::NEW_URL], [$run['status'], $run['url']]);
        self::assertSame([[0, $get]], $run['forgot']);
    }

    /** No URL kept: the visitor is answered 503, and no redirect is counted. */
    public function testAnOutageWithNoUrlKeptCountsNoRedirect(): void
    {
        @unlink(UnsavedClickRedirects::path(self::$tree));
        $run = self::runScript('dl.php', [
            'get' => ['t202id' => self::T202ID], 'cookie' => [], 'row' => [], 'cache' => [], 'down' => true,
        ]);

        self::assertContains(self::dlKey(), $run['reads'], 'the run never reached the outage branch');
        self::assertSame('none', UnsavedClickRedirects::read(self::$tree)['state']);
    }

    /**
     * 202-config/temp/ not writable: the count is lost and said to be, and
     * the visitor is redirected all the same, with nothing printed.
     */
    public function testAnOutageRedirectThatCannotBeCountedStillRedirects(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root writes into a read-only directory');
        }
        @unlink(UnsavedClickRedirects::path(self::$tree));
        @unlink(UnsavedClickRedirects::path(self::$tree) . '.lock');
        chmod(self::$tree . '/202-config/temp', 0555);
        try {
            $run = self::runScript('dl.php', [
                'get' => ['t202id' => self::T202ID], 'cookie' => [], 'row' => [], 'down' => true,
                'cache' => [self::dlKey() => self::NEW_URL . '&subid=[[subid]]'],
            ]);
            $read = UnsavedClickRedirects::read(self::$tree);
        } finally {
            chmod(self::$tree . '/202-config/temp', 0777);
        }

        self::assertSame(302, $run['status']);
        self::assertStringStartsWith(self::NEW_URL . '&subid=', (string) $run['url']);
        self::assertSame('', $run['output']);
        self::assertSame('unrecordable', $read['state']);
    }

    /** @return array{reads: list<string>, writes: array<string, string>} */
    private static function dl(?string $url, ?string $cached): array
    {
        return self::runScript('dl.php', [
            'get' => ['t202id' => self::T202ID],
            'cookie' => [],
            // dl.php's next step escapes user_id; the harness ends the run there.
            'row' => ['user_id' => 'p202-harness-stop', 'aff_campaign_id' => '3', 'aff_campaign_url' => $url],
            'cache' => $cached === null ? [] : [self::dlKey() => $cached],
        ]);
    }

    /** @return array{reads: list<string>, writes: array<string, string>} */
    private static function off(bool $pci, string $url, string $cached): array
    {
        $row = [
            'click_id' => '5', 'user_id' => '1', 'click_filtered' => '0',
            'landing_page_id' => '0', 'click_cloaking' => '0', 'aff_campaign_id' => '3', 'aff_campaign_rotate' => '0',
            'aff_campaign_url' => $url, 'aff_campaign_name' => 'Offer', 'aff_campaign_cloaking' => '0',
            'aff_campaign_payout' => '1.00',
        ];

        return self::runScript('off.php', [
            'get' => ['acip' => self::ACIP] + ($pci ? ['pci' => '9'] : []),
            // With a click cookie, off.php keeps the request's pci instead of looking one up by IP.
            'cookie' => $pci ? ['tracking202subid' => '5'] : [],
            'row' => $row,
            'cache' => [self::offKey() => $cached],
        ]);
    }

    /** @return array{reads: list<string>, writes: array<string, string>} */
    private static function lp(string $url, string $cached): array
    {
        $row = [
            'user_id' => '1', 'landing_page_id' => '4', 'landing_page_id_public' => self::LPIP,
            'aff_campaign_id' => '3',
            'aff_campaign_rotate' => '0', 'aff_campaign_url' => $url, 'aff_campaign_payout' => '1.00',
            'aff_campaign_cloaking' => '0', 'ppc_account_id' => '0', 'click_cpc' => '0', 'text_ad_id' => '0',
            'click_cloaking' => '0',
        ];

        return self::runScript('lp.php', [
            'get' => ['lpip' => self::LPIP],
            'cookie' => ['tracking202subid_a_3' => '5'],
            'row' => $row,
            'cache' => [self::lpKey() => $cached],
        ]);
    }

    /**
     * @param array<string, mixed> $request
     * @return array{reads: list<string>, writes: array<string, string>}
     */
    private static function runScript(string $script, array $request): array
    {
        $out = self::$tree . '/run-' . bin2hex(random_bytes(4)) . '.json';
        $env = json_encode($request + [
            'repo' => dirname(__DIR__, 2),
            'out' => $out,
            'server' => [
                'REMOTE_ADDR' => '203.0.113.9', 'SERVER_NAME' => 'track.example', 'HTTP_HOST' => 'track.example',
            ],
        ], JSON_THROW_ON_ERROR);
        $command = [
            PHP_BINARY, '-d', 'auto_prepend_file=' . dirname(__DIR__) . '/fixtures/fallback-harness/prepend.php',
            self::$tree . '/tracking202/redirect/' . $script,
        ];
        $pipesSpec = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($command, $pipesSpec, $pipes, null, ['P202_HARNESS' => $env] + getenv());
        self::assertIsResource($proc);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        proc_close($proc);

        self::assertFileExists($out, "$script did not finish: $stdout $stderr");
        $result = json_decode((string) file_get_contents($out), true, 512, JSON_THROW_ON_ERROR);
        unlink($out);
        self::assertStringNotContainsString('Fatal error', $stdout . $stderr);

        return [
            'reads' => $result['reads'], 'writes' => $result['writes'],
            'forgot' => $result['forgot'] ?? null,
            'status' => $result['status'] ?? null, 'url' => $result['url'] ?? null, 'output' => $stdout,
        ];
    }

    private static function script(string $repo, string $name): string
    {
        foreach (['/tracking202/redirect/', '/tracking202/Redirect/'] as $dir) {
            if (is_file($repo . $dir . $name)) {
                return $repo . $dir . $name;
            }
        }
        self::fail("$name not found");
    }
}
