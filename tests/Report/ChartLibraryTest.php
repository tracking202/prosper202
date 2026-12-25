<?php

declare(strict_types=1);

namespace Tests\Report;

use PHPUnit\Framework\TestCase;

/**
 * Highcharts comes from its vendor's host, and every page of the tracking
 * section loaded it before its own scripts: they waited for that host, and a
 * host that did not answer left the page without menus or reports. The first
 * chart asks for it now. The page's two scripts are run whole, with the tag
 * the shell prints.
 */
final class ChartLibraryTest extends TestCase
{
    private const URL = 'https://code.highcharts.com/11.4.8/highcharts.js';

    public function testAPageWithoutAChartNeverAsksForTheLibrary(): void
    {
        self::assertSame(['page ready'], $this->play([], chart: false)['said']);
    }

    public function testTheFirstChartAsksOnceAndIsDrawnThemed(): void
    {
        $page = $this->play(['arrives', 'range']);

        self::assertSame(
            ['asked', 'page ready', 'themed', 'watches the theme', 'drew first', 'drew second'],
            $page['said']
        );
        self::assertSame(
            [['src' => self::URL, 'referrerPolicy' => 'strict-origin-when-cross-origin']],
            $page['asked']
        );
    }

    public function testChartsWaitingForTheLibraryAreDrawnInTurn(): void
    {
        self::assertSame(
            ['asked', 'page ready', 'themed', 'watches the theme', 'drew first', 'drew second'],
            $this->play(['range', 'arrives'])['said']
        );
    }

    /** @return iterable<string, array{string}> */
    public static function failures(): iterable
    {
        yield 'the host refuses or cannot be reached' => ['fails'];
        yield 'something else answers for it' => ['arrivesEmpty'];
    }

    /** @dataProvider failures */
    public function testALibraryThatDoesNotLoadIsSaidAndAskedForAgain(string $failure): void
    {
        $page = $this->play([$failure]);
        self::assertSame(['asked', 'page ready'], $page['said']);
        self::assertStringContainsString('its library, Highcharts, did not load', $page['html']);
        self::assertStringContainsString('role="alert"', $page['html']);

        self::assertSame(
            ['asked', 'page ready', 'asked', 'themed', 'watches the theme', 'drew second'],
            $this->play([$failure, 'range', 'arrives'])['said']
        );
    }

    public function testAChartDrawnOverWhileTheLibraryCameIsLeft(): void
    {
        self::assertSame(
            ['asked', 'page ready', 'themed', 'watches the theme'],
            $this->play(['replaced', 'arrives'])['said']
        );
    }

    /**
     * @param list<string> $steps
     * @return array{said: list<string>, html: string, asked: list<array{src: string, referrerPolicy: string}>}
     */
    private function play(array $steps, bool $chart = true): array
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('Node is required to run the report page scripts.');
        }
        $root = dirname(__DIR__, 2);
        require_once $root . '/202-config/functions-ui.php';
        $tags = [];
        foreach (p202_shell_assets(['section' => 'tracking202', 'logged_in' => true])['js_page'] as $item) {
            if (($item['path'] ?? '') === '202-js/chart.theme.js') {
                $tags[] = p202_shell_asset_tag($item, 'https://x.test/', true);
            }
        }
        self::assertCount(1, $tags, 'the shell prints the chart script once');
        self::assertNotFalse(preg_match_all('~ ([a-z-]+)="([^"]*)"~', $tags[0], $attributes));
        $args = [
            'tag' => array_map(htmlspecialchars_decode(...), array_combine($attributes[1], $attributes[2])),
            'chart' => $chart,
            'steps' => $steps,
        ];
        $command = implode(' ', array_map(escapeshellarg(...), [
            $node,
            __DIR__ . '/chart-library-harness.js',
            $root . '/202-js/chart.theme.js',
            $root . '/202-js/p202-overview.js',
            json_encode($args, JSON_THROW_ON_ERROR),
        ]));
        exec($command . ' 2>&1', $lines, $exitCode);
        $output = implode("\n", $lines);
        self::assertSame(0, $exitCode, $output);

        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }
}
