<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Tests\Support\AssembledStrings;
use Tests\Support\SourceScan;

/**
 * A statement that sums many clicks reads one row of each
 * (LatestVisit::rowEach() or rowEachSecond()), not 202_clicks with
 * isLatest(): two rows of a click in its latest second (written before
 * 1.9.79) are both latest, and a sum over them counts the click, its cost
 * and every credit on it twice (documentation/invariants/rollup.md,
 * ROLLUP-17).
 *
 * Read as ClickRowCountsTakeTheLatestVisitTest reads it: a statement that
 * calls SUM, COUNT or AVG, reads a bare 202_clicks and is not a read of one
 * click. None may name isLatest(); a COUNT(DISTINCT …) alone is not a sum.
 * A condition held in a variable is not read here: those statements are
 * the ones ClickRowCountsTakeTheLatestVisitTest lists.
 */
final class ClickSumsReadOneRowEachTest extends TestCase
{
    /**
     * file::function => statements it makes that sum with isLatest(), with
     * why each counts a click once anyway. Held exactly; it only shrinks,
     * and is empty.
     *
     * @var array<string, array{int, string}>
     */
    private const TWICE_FOR_TIED_ROWS = [];

    private const COUNTS = '/(?<![\w\x00`.])(?:SUM|COUNT|AVG)\s*\(/i';

    public function testEverySumOverClicksReadsOneRowOfEach(): void
    {
        $made = [];
        $unlisted = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            foreach (self::sumsWithIsLatest($source) as $sum) {
                $site = $path . '::' . $sum['function'];
                $made[$site] = ($made[$site] ?? 0) + 1;
                if (!isset(self::TWICE_FOR_TIED_ROWS[$site])) {
                    $unlisted[] = $path . ':' . $sum['line'] . ' (' . $sum['function'] . ')';
                }
            }
        }
        self::assertSame([], $unlisted, "These sum 202_clicks with LatestVisit::isLatest(), which keeps both rows of a"
            . " click in one second: read LatestVisit::rowEach() (rowEachSecond() for a range of time) instead:\n"
            . implode("\n", $unlisted));

        $wrong = [];
        foreach (self::TWICE_FOR_TIED_ROWS as $site => [$listed]) {
            if (($made[$site] ?? 0) !== $listed) {
                $wrong[] = $site . ': listed ' . $listed . ', makes ' . ($made[$site] ?? 0);
            }
        }
        self::assertSame([], $wrong, "A listed function that makes fewer comes off the list or down:\n" . implode("\n", $wrong));
    }

    public function testTheScanSeesTheShape(): void
    {
        $use = "<?php\nuse Prosper202\\Click\\LatestVisit;\n";
        $seen = static fn (string $code): int => count(self::sumsWithIsLatest($use . $code));

        self::assertSame(1, $seen("\$s = 'SELECT SUM(c.click_cpc) FROM 202_clicks c WHERE c.user_id = ? AND ' . LatestVisit::isLatest('c');"));
        self::assertSame(1, $seen("\$s = 'SELECT COUNT(*) FROM 202_attribution_credits cr JOIN 202_clicks c ON c.click_id = cr.click_id WHERE '"
            . " . LatestVisit::isLatest('c');"));
        self::assertSame(0, $seen("\$s = 'SELECT SUM(c.click_cpc) FROM ' . LatestVisit::rowEach('v.user_id = 1') . ' c';"));
        self::assertSame(0, $seen("\$s = 'SELECT c.click_id FROM 202_clicks c WHERE ' . LatestVisit::isLatest('c');"));
        self::assertSame(0, $seen("\$s = 'SELECT COUNT(DISTINCT c.click_id) FROM 202_clicks c WHERE ' . LatestVisit::isLatest('c');"));
        self::assertSame(1, $seen("\$s = 'SELECT COUNT(DISTINCT c.click_id), SUM(c.click_cpc) FROM 202_clicks c WHERE ' . LatestVisit::isLatest('c');"));
        self::assertSame(0, $seen("\$s = 'SELECT COUNT(*) FROM 202_clicks c WHERE c.click_id = ? AND ' . LatestVisit::isLatest('c');"));
    }

    /** @return list<array{line: int, function: string}> */
    private static function sumsWithIsLatest(string $source): array
    {
        $found = [];
        $functions = null;
        foreach (AssembledStrings::of($source) as ['line' => $line, 'text' => $text, 'calls' => $calls]) {
            // COUNT(DISTINCT …) counts a value once however many rows carry it: not a sum over rows
            // (TrafficSourceOwners::withCounts() counts clicks and conversions so).
            if (preg_match(self::COUNTS, (string) preg_replace('/\bCOUNT\s*\(\s*DISTINCT\b[^()]*\)/i', '', $text)) !== 1) {
                continue;
            }
            if (SingleClickReadsNameTheirVisitTest::tablesRead($text)['clicks'] === []
                || SingleClickReadsNameTheirVisitTest::readsOneClick($text, $calls)) {
                continue;
            }
            foreach ($calls as $call) {
                if (strtolower($call['class']) === 'prosper202\click\latestvisit' && strtolower($call['method']) === 'islatest') {
                    $functions ??= SingleClickReadsNameTheirVisitTest::functionRanges($source);
                    $found[] = ['line' => $line, 'function' => SingleClickReadsNameTheirVisitTest::functionAt($functions, $line)];
                    break;
                }
            }
        }

        return $found;
    }
}
