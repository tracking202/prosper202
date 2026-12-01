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
 * click. One that ANDs isLatest() into it is listed in TWICE_FOR_TIED_ROWS
 * with how many such statements its function makes; the list only shrinks.
 * A condition held in a variable is not read here: those statements are
 * the ones ClickRowCountsTakeTheLatestVisitTest lists, and the ones it lists
 * as holding isLatest() in a variable count tied rows twice as well
 * (MysqlLtvRepository::breakdown, api/legacy reportQuery, InstallReport).
 */
final class ClickSumsReadOneRowEachTest extends TestCase
{
    private const OPEN = 'Counts two rows of a click in one second twice; outside the attribution reports, not moved yet.';

    /** file::function => statements it makes that sum with isLatest(). Held exactly. */
    private const TWICE_FOR_TIED_ROWS = [
        '202-config/AdPlatforms/OpenAiAds/ChatGptCampaignsOfCampaign.php::since' => [1, self::OPEN],
        '202-config/Fraud/FraudVerdictUndo.php::lastDay' => [1, self::OPEN],
        '202-config/Ltv/MysqlEngagementRepository.php::customerEngagement' => [1, self::OPEN],
        '202-config/Ltv/MysqlEngagementRepository.php::abmBreakdown' => [1, self::OPEN],
        '202-config/Ltv/MysqlEngagementRepository.php::customerEngagementAggregates' => [1, self::OPEN],
        '202-config/Ltv/MysqlEngagementRepository.php::abmCompanyDetail' => [1, self::OPEN],
        '202-config/Setup/TrafficSourceOwners.php::withCounts' => [2, 'Counts how many clicks name a traffic source,'
            . ' for an admin\'s repair: a click twice in one second is counted twice. ' . self::OPEN],
        'tracking202/Report/RotatorBreakdown.php::rotators' => [1, self::OPEN],
    ];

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
        self::assertSame(0, $seen("\$s = 'SELECT COUNT(*) FROM 202_clicks c WHERE c.click_id = ? AND ' . LatestVisit::isLatest('c');"));
    }

    /** @return list<array{line: int, function: string}> */
    private static function sumsWithIsLatest(string $source): array
    {
        $found = [];
        $functions = null;
        foreach (AssembledStrings::of($source) as ['line' => $line, 'text' => $text, 'calls' => $calls]) {
            if (preg_match(self::COUNTS, $text) !== 1) {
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
