<?php

declare(strict_types=1);

namespace Tests\Standalone;

use PHPUnit\Framework\TestCase;

/**
 * The wallpaper behind the sign-in page, the 404 and every other standalone
 * page is named by another host. The page asked it before sending a byte, so
 * each view took that host's time, and up to 5 seconds when it did not answer.
 */
final class StandaloneWallpaperTest extends TestCase
{
    private const DEFAULT_IMAGE = 'https://tracking202-static.s3.amazonaws.com/wallpaper202.jpg';

    private const DEFAULT_LINK = 'https://prosper202.com/apps/?utm_source=p202profb';

    /** getWallpaper() is not defined where the page is drawn here: a page that asks ends in a fatal error. */
    public function testThePageIsDrawnWithoutAsking(): void
    {
        $html = $this->page();
        self::assertStringContainsString(' data-p202-wallpaper="/t202/202-account/ajax/wallpaper.php"', $html);
        self::assertStringNotContainsString('background-image', $html, 'nothing is drawn before the answer');
        self::assertStringEndsWith("</html>\n", $html);
    }

    /** It is asked for by pages shown before an install, before a sign-in and with the database down. */
    public function testTheEndpointNeedsNoSessionAndNoDatabase(): void
    {
        // Its proxy is a closed port, so nothing leaves and the default wallpaper is the answer.
        $closed = 'http://127.0.0.1:9';
        $output = $this->outputOf(
            [PHP_BINARY, '-r', 'register_shutdown_function(static function (): void {'
                . ' echo "\n", json_encode([session_status(), array_map(basename(...), get_included_files())]); });'
                . ' require $argv[1];', $this->root() . '/202-account/ajax/wallpaper.php'],
            ['HTTPS_PROXY' => $closed, 'https_proxy' => $closed, 'NO_PROXY' => '', 'no_proxy' => '']
        );
        [$answer, $state] = explode("\n", $output, 2);

        self::assertSame(
            ['wallpaper' => ['img' => self::DEFAULT_IMAGE, 'url' => self::DEFAULT_LINK], 'ad' => ''],
            json_decode($answer, true, 4, JSON_THROW_ON_ERROR)
        );
        [$session, $files] = json_decode($state, true, 4, JSON_THROW_ON_ERROR);
        self::assertSame(PHP_SESSION_NONE, $session);
        self::assertNotContains('connect.php', $files);
        self::assertNotContains('202-config.php', $files);
    }

    /** @return iterable<string, array{string, bool, array{string, string, string}}> the answer, whether the page has a place for the ad, and what is drawn */
    public static function answers(): iterable
    {
        $wallpaper = ['img' => 'https://a.test/x.jpg', 'url' => 'https://b.test/'];
        $json = static fn (?array $wallpaper, string $ad): string => json_encode(['wallpaper' => $wallpaper, 'ad' => $ad], JSON_THROW_ON_ERROR);
        $drawn = ['https://b.test/', 'url("https://a.test/x.jpg")'];
        yield 'a wallpaper' => [$json($wallpaper, ''), true, [...$drawn, 'its place']];
        yield 'a wallpaper and an ad' => [$json($wallpaper, '<div>Ad</div>'), true, [...$drawn, '<div>Ad</div>']];
        yield 'an ad on a page without its place' => [$json($wallpaper, '<div>Ad</div>'), false, [...$drawn, 'its place']];
        yield 'none a page may use' => [$json(null, ''), true, ['', '', 'its place']];
        yield 'not an answer' => ['<h1>Error</h1>', true, ['', '', 'its place']];
        yield 'no answer' => ['', true, ['', '', 'its place']];
    }

    /**
     * @dataProvider answers
     * @param array{string, string, string} $drawn
     */
    public function testThePagesScriptDrawsTheAnswer(string $answer, bool $adPlace, array $drawn): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('Node is required to run the page script.');
        }
        self::assertSame(1, preg_match('~<script>([^<]*data-p202-wallpaper.*?)</script>~s', $this->page(), $script));
        $harness = <<<'JS'
            const [script, answer, adPlace] = process.argv.slice(1);
            const link = { href: '', style: { backgroundImage: '' }, getAttribute: () => '/endpoint' };
            const ad = { outerHTML: 'its place' };
            let ready, asked;
            const document = { addEventListener: (type, run) => { ready = [type, run]; }, querySelector: (what) => what === '[data-p202-wallpaper]' ? link : (adPlace === '1' ? ad : null) };
            const fetch = (url, options) => {
                asked = [url, options.headers['X-Requested-With']];
                return answer === '' ? Promise.reject(new Error('no answer')) : Promise.resolve(new Response(answer));
            };
            new Function('document', 'fetch', script)(document, fetch);
            const early = asked;
            ready[1]();
            const seen = () => [ready[0], early ?? null, asked, link.href, link.style.backgroundImage, ad.outerHTML];
            setTimeout(() => console.log(JSON.stringify(seen())), 20);
            JS;

        self::assertSame(
            ['DOMContentLoaded', null, ['/endpoint', 'XMLHttpRequest'], ...$drawn],
            json_decode($this->outputOf([$node, '-e', $harness, $script[1], $answer, $adPlace ? '1' : '0']), true, 4, JSON_THROW_ON_ERROR)
        );
    }

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/functions-standalone-ui.php';
    }

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private function page(): string
    {
        $draw = 'function get_absolute_url(): string { return "/t202/"; }'
            . ' require $argv[1]; info_top(); info_bottom();';

        return $this->outputOf([PHP_BINARY, '-r', $draw, $this->root() . '/202-config/functions-standalone-ui.php']);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     */
    private function outputOf(array $command, array $env = []): string
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $env + getenv());
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process), $output);

        return $output;
    }
}
