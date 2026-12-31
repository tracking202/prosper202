<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\ReportDimension;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;

/**
 * GET /reports/waste judges real clicks unless `show` says otherwise. A
 * filtered click (the owner's own address, a listed one, a crawler, a
 * repeat visit) carries its tracker's CPC as cost, so an owner who tested
 * their own brand term was told to block it. And a row whose sale is among
 * the clicks left out, a repeat visit that bought, is not cut: neither the
 * row itself nor an exact twin only the left-out clicks hold.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes user 6041's rows.
 *
 * @group integration
 */
final class WasteFilteredClicksIntegrationTest extends TestCase
{
    private const USER = 6041;

    private static ?\mysqli $db = null;

    private static int $clickId = 7400000;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) '
                . '{ return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = @mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        if (!$db) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        self::$db = $db;
        self::cleanUp();
        self::seed();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
        }
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
    }

    private static function cleanUp(): void
    {
        self::q('DELETE FROM 202_dataengine WHERE user_id = ' . self::USER);
        self::q("DELETE FROM 202_keywords WHERE keyword LIKE 'wfc %' OR keyword LIKE '[wfc %'");
    }

    private static function q(string $sql): void
    {
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);
    }

    private static function seed(): void
    {
        // name => list of [cost, leads, filtered], one click each.
        $rows = [
            // Only the owner's own test clicks: $200 and no sale.
            'wfc acme brand' => array_fill(0, 8, [25.0, 0, 1]),
            // A genuine loser.
            'wfc cheap junk' => [[300.0, 0, 0]],
            // $400 of real clicks with no sale, and a repeat visit that bought.
            'wfc repeat buyer' => [[400.0, 0, 0], [0.0, 1, 1]],
            // A real loser whose exact twin sold, on a repeat visit only.
            '[wfc gizmo]' => [[400.0, 0, 0]],
            'wfc gizmo' => [[0.0, 1, 1]],
            // The account's real sales, so the totals are an ordinary account's.
            'wfc winner' => [[100.0, 10, 0]],
        ];
        // Older than the click-to-sale horizon, so every row's spend counts whole.
        $time = time() - 40 * 86400;
        $values = [];
        foreach ($rows as $name => $clicks) {
            self::q("INSERT INTO 202_keywords SET keyword = '" . self::$db->real_escape_string($name) . "'");
            $keywordId = (int) self::$db->insert_id;
            foreach ($clicks as [$cost, $leads, $filtered]) {
                self::$clickId++;
                $values[] = '(' . self::USER . ', ' . self::$clickId . ", $time, $keywordId, 1, $leads, " . ($leads * 40) . ", $cost, $filtered)";
            }
        }
        self::q('INSERT INTO 202_dataengine'
            . ' (user_id, click_id, click_time, keyword_id, clicks, leads, income, cost, click_filtered)'
            . ' VALUES ' . implode(', ', $values));
    }

    /** @param array<string, string> $extra */
    private static function waste(array $extra = []): array
    {
        return (new ReportsController(self::$db, self::USER))->waste(
            [
                'time_from' => (string) (time() - 45 * 86400),
                'time_to' => (string) (time() - 35 * 86400),
                'target_cpa' => '20',
                'platform' => 'google',
            ] + $extra
        );
    }

    /** @return array<string, string> the Google lists' text by title */
    private static function lists(array $answer): array
    {
        return array_column($answer['fixes']['google']['lists'], 'text', 'title');
    }

    /** @return array<string, array<string, mixed>> the judged rows by name */
    private static function rows(array $answer): array
    {
        return array_column($answer['data'], null, 'name');
    }

    public function testOnlyRealClicksAreJudgedByDefault(): void
    {
        $answer = self::waste();
        self::assertSame('real', $answer['show']);
        $all = implode("\n", self::lists($answer));
        self::assertStringNotContainsString('acme brand', $all, 'the owner\'s own clicks make no negative');
        self::assertArrayNotHasKey('wfc acme brand', self::rows($answer));
        self::assertSame('[wfc cheap junk]', self::lists($answer)['Negative keywords, exact match'] ?? null);

        // Asked for every click, the same row is judged on them: the control that the seed would be listed.
        $every = self::waste(['show' => 'all']);
        self::assertSame('all', $every['show']);
        self::assertStringContainsString('[wfc acme brand]', self::lists($every)['Negative keywords, exact match'] ?? '');
    }

    public function testARowWhoseLeftOutClicksSoldIsNotCut(): void
    {
        $answer = self::waste();
        $rows = self::rows($answer);
        self::assertSame(0, $rows['wfc repeat buyer']['total_leads'], 'its real clicks have no sale');
        self::assertSame(1, $rows['wfc repeat buyer']['converted_elsewhere']);
        self::assertSame('bid_down', $rows['wfc repeat buyer']['action']);
        $lists = self::lists($answer);
        self::assertStringNotContainsString('repeat buyer', $lists['Negative keywords, exact match'] ?? '');
        self::assertStringContainsString("wfc repeat buyer\tBid -90%", $lists['Keywords to pause or bid down'] ?? '');
    }

    public function testATwinThatSoldOnlyAmongTheLeftOutClicksBlocksTheExactNegative(): void
    {
        $answer = self::waste();
        $rows = self::rows($answer);
        self::assertSame('cut', $rows['[wfc gizmo]']['action'], 'the bracketed row itself never sold');
        self::assertArrayNotHasKey('wfc gizmo', $rows, 'its twin has no real click');
        self::assertStringNotContainsString('gizmo', self::lists($answer)['Negative keywords, exact match'] ?? '');

        // Without the twin's sale the bracketed row is a negative: the control.
        self::q("UPDATE 202_dataengine de INNER JOIN 202_keywords k ON k.keyword_id = de.keyword_id SET de.leads = 0, de.income = 0"
            . ' WHERE de.user_id = ' . self::USER . " AND k.keyword = 'wfc gizmo' COLLATE utf8mb4_bin");
        try {
            self::assertStringContainsString('[wfc gizmo]', self::lists(self::waste())['Negative keywords, exact match'] ?? '');
        } finally {
            self::q("UPDATE 202_dataengine de INNER JOIN 202_keywords k ON k.keyword_id = de.keyword_id SET de.leads = 1, de.income = 40"
                . ' WHERE de.user_id = ' . self::USER . " AND k.keyword = 'wfc gizmo' COLLATE utf8mb4_bin");
        }
    }

    /**
     * The conversion check runs for every breakdown, not only the search
     * ones the exact-negative check reads: each one's SQL has to run on a
     * real server, under show=real and an explicit show alike. The ones read
     * from the conversions are refused by name: a goal's row is the clicks
     * that reached it, so none of them is waste.
     */
    public function testEveryBreakdownIsJudgedOnRealClicks(): void
    {
        $breakdowns = (new ReportsController(self::$db, self::USER))->breakdown(['period' => 'last7', 'limit' => '1'])['available_breakdowns'];
        self::assertContains('keyword', $breakdowns);
        $conversions = array_keys(ReportDimension::CONVERSIONS);
        self::assertSame($conversions, array_values(array_intersect($breakdowns, $conversions)));
        foreach ($conversions as $breakdown) {
            try {
                self::waste(['breakdown' => $breakdown]);
                self::fail("the waste report judged $breakdown");
            } catch (ValidationException $e) {
                self::assertStringStartsWith('Valid values: campaign, ', $e->getFieldErrors()['breakdown'] ?? '', $breakdown);
                self::assertStringNotContainsString($breakdown, $e->getFieldErrors()['breakdown']);
            }
        }
        foreach (array_diff($breakdowns, $conversions) as $breakdown) {
            foreach ([[], ['show' => 'filtered']] as $extra) {
                $answer = self::waste(['breakdown' => $breakdown] + $extra);
                self::assertSame($extra['show'] ?? 'real', $answer['show'], $breakdown);
                self::assertIsArray($answer['fixes']['google'], $breakdown);
            }
        }
    }
}
