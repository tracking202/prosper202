<?php

declare(strict_types=1);

namespace Tests\Report\ClientReport;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\ClientReport\ClientReport;
use Prosper202\Report\ClientReport\ClientReportHtml;
use Prosper202\Report\ClientReport\ClientReportText;

/** The report written out as text to paste and as an HTML document to send, with every value escaped. */
final class ClientReportRenderTest extends TestCase
{
    private static function report(): array
    {
        $t = static fn (float $cost, float $clicks, float $conv): array => ['cost' => $cost, 'clicks' => $clicks, 'conv' => $conv, 'value' => 0.0];

        return ClientReport::build($t(3000, 12000, 210), $t(3000, 12000, 150), [
            ['name' => '<script>alert(1)</script>', 'id' => 1, 'c' => $t(2000, 8000, 200), 'p' => $t(2000, 8000, 140)],
            ['name' => 'Display "wide"', 'id' => 2, 'c' => $t(1000, 4000, 10), 'p' => $t(1000, 4000, 10)],
        ], [], [
            'currency' => 'USD', 'current' => ['from' => '2026-11-01', 'to' => '2026-11-30'],
            'previous' => ['from' => '2026-10-01', 'to' => '2026-10-31'], 'conversion_word' => 'lead',
        ]);
    }

    public function testTheTextHasEverySectionInOrder(): void
    {
        $text = ClientReportText::render(self::report(), ['client' => 'Acme', 'prepared_by' => 'Sam']);

        self::assertStringStartsWith("Acme: Ad performance report, November 2026\nCompared with October 2026.\n"
            . "Counts every click recorded, filtered ones and their cost included.\nPrepared by Sam.\n\nLeads up 40%", $text);
        $at = static fn (string $heading): int|false => strpos($text, "\n" . $heading . "\n");
        $order = array_map($at, ['What happened', 'Why', 'Key figures', 'By campaign', 'What to do next']);
        self::assertNotContains(false, $order);
        $sorted = $order;
        sort($sorted);
        self::assertSame($sorted, $order);
        self::assertStringContainsString("\nLeads: 210 (150 before, up 40%)\n", $text);
        self::assertStringContainsString("\n1. Cut the budget for Display \"wide\" by about a third.", $text);
        self::assertStringEndsWith("\n", $text);
    }

    public function testAWindowWithNothingInItHasNoEmptySections(): void
    {
        $none = ['cost' => 0, 'clicks' => 0, 'conv' => 0, 'value' => 0];
        $report = ClientReport::build($none, null, [], [], ['currency' => 'USD',
            'current' => ['from' => '2026-11-01', 'to' => '2026-11-30'], 'previous' => null]);

        $text = ClientReportText::render($report);
        self::assertStringStartsWith("Ad performance report, November 2026\nCounts every click recorded, filtered ones and their cost included.\n\n"
            . "No ad spend was recorded in this period.\n\nKey figures\n", $text);
        self::assertStringNotContainsString('What happened', $text);
        self::assertStringNotContainsString('<h2>What happened</h2>', ClientReportHtml::body($report));
    }

    public function testTheDocumentEscapesEveryValueAndStylesNothingInline(): void
    {
        $html = ClientReportHtml::document(self::report(), ['client' => 'Acme <b>&</b>', 'prepared_by' => "O'Neil"]);

        self::assertStringStartsWith("<!doctype html>\n", $html);
        self::assertStringContainsString('<title>Acme &lt;b&gt;&amp;&lt;/b&gt;: Ad performance report, November 2026</title>', $html);
        self::assertStringContainsString('Prepared by O&#039;Neil.', $html);
        self::assertStringContainsString('<td>&lt;script&gt;alert(1)&lt;/script&gt;</td>', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<b>', $html);
        self::assertSame(0, preg_match('/\sstyle\s*=/i', $html), 'styles come from the document\'s own stylesheet');
        self::assertSame(1, preg_match('/<td data-tone="good">up 40%<\/td>/', $html), 'leads rose for real');
        self::assertStringContainsString('<th scope="col">Cost per lead</th>', $html);
    }

    public function testTheBodyIsTheDocumentsMarkup(): void
    {
        $report = self::report();
        $body = ClientReportHtml::body($report);

        self::assertStringStartsWith('<main><h1>Ad performance report, November 2026</h1>', $body);
        self::assertStringEndsWith('</ol></main>', $body);
        self::assertStringContainsString($body, ClientReportHtml::document($report));
    }

    public function testInvalidUtf8InANameCannotBreakTheDocument(): void
    {
        $html = ClientReportHtml::document(self::report(), ['client' => "Acme \xC3\x28"]);
        self::assertTrue(mb_check_encoding($html, 'UTF-8'));
    }
}
