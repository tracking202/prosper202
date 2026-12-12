<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Report\LateSales\LagCurve;
use Prosper202\Database\SchemaInstaller;

/**
 * GET /reports/waste judges the costliest WASTE_MAX_ROWS rows of a
 * breakdown, and a cheap converting twin of a costly waste row ("free
 * shoes", $1 and a sale, beside "[free shoes]") sorts past that cut. The
 * exact negative "[free shoes]" would block it, so the answer must not
 * offer it; with the twin gone it does, and another account's converting
 * "free shoes" spares nothing here.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes users 6031, 6032 and 6033's rows.
 *
 * @group integration
 */
final class WasteExactNegativesIntegrationTest extends TestCase
{
    private const USER = 6031;
    private const OTHER = 6032;
    /** The account whose recent spend is still collecting sales. */
    private const RECENT = 6033;

    private static ?\mysqli $db = null;

    private static int $clickId = 7300000;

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
        foreach ([self::USER, self::OTHER, self::RECENT] as $u) {
            self::q("DELETE FROM 202_dataengine WHERE user_id = $u");
            self::q("DELETE FROM 202_conversion_logs WHERE user_id = $u");
        }
        self::q("DELETE FROM 202_keywords WHERE keyword LIKE 'wxn %'");
    }

    private static function q(string $sql): void
    {
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);
    }

    /**
     * One keyword per row: name => [user, cost, leads], clicked at $time
     * (an hour ago by default).
     *
     * @param array<string, array{int, float, int}> $rows
     */
    private static function seed(array $rows, ?int $time = null): void
    {
        $values = [];
        $time ??= time() - 3600;
        foreach ($rows as $name => [$user, $cost, $leads]) {
            self::q("INSERT INTO 202_keywords SET keyword = '" . self::$db->real_escape_string($name) . "'");
            $keywordId = (int) self::$db->insert_id;
            self::$clickId++;
            $values[] = "($user, " . self::$clickId . ", $time, $keywordId, 5, $leads, " . ($leads * 300) . ", $cost)";
        }
        foreach (array_chunk($values, 1000) as $chunk) {
            self::q('INSERT INTO 202_dataengine'
                . ' (user_id, click_id, click_time, keyword_id, clicks, leads, income, cost)'
                . ' VALUES ' . implode(', ', $chunk));
        }
    }

    /** @return array<string, string> the Google lists' text by title */
    private static function googleLists(): array
    {
        $answer = (new ReportsController(self::$db, self::USER))->waste(
            ['period' => 'last7', 'target_cpa' => '20', 'platform' => 'google']
        );
        self::assertTrue($answer['truncated'], 'the converting twin sorts past the cut');

        return array_column($answer['fixes']['google']['lists'], 'text', 'title');
    }

    public function testGoogleListsOmitInvalidTermsAndDoNotAttributeSearchOperatorArguments(): void
    {
        self::seed([
            'wxn free hats!' => [self::USER, 300.0, 0],
            'wxn red, sneakers' => [self::USER, 280.0, 0],
            'wxn phone @ home' => [self::USER, 200.0, 0],
            'wxn running gloves' => [self::USER, 100.0, 0],
            'wxn site:www.example.com dark chocolate east' => [self::USER, 30.0, 0],
            'wxn site:www.example.com dark chocolate west' => [self::USER, 31.0, 0],
            'wxn site:www.example.com dark chocolate north' => [self::USER, 32.0, 0],
            'wxn [site:wrapped.example.com] dark chocolate east' => [self::USER, 30.0, 0],
            'wxn [site:wrapped.example.com] dark chocolate west' => [self::USER, 31.0, 0],
            'wxn [site:wrapped.example.com] dark chocolate north' => [self::USER, 32.0, 0],
            'wxn "site:quoted.example.com" dark chocolate east' => [self::USER, 30.0, 0],
            'wxn "site:quoted.example.com" dark chocolate west' => [self::USER, 31.0, 0],
            'wxn "site:quoted.example.com" dark chocolate north' => [self::USER, 32.0, 0],
            'wxn -site:negated.example.com dark chocolate east' => [self::USER, 30.0, 0],
            'wxn -site:negated.example.com dark chocolate west' => [self::USER, 31.0, 0],
            'wxn -site:negated.example.com dark chocolate north' => [self::USER, 32.0, 0],
            'wxn site:[operandbracket.example.net] dark chocolate east' => [self::USER, 30.0, 0],
            'wxn site:[operandbracket.example.net] dark chocolate west' => [self::USER, 31.0, 0],
            'wxn site:[operandbracket.example.net] dark chocolate north' => [self::USER, 32.0, 0],
            'wxn site:"operandquote.example.net" dark chocolate east' => [self::USER, 30.0, 0],
            'wxn site:"operandquote.example.net" dark chocolate west' => [self::USER, 31.0, 0],
            'wxn site:"operandquote.example.net" dark chocolate north' => [self::USER, 32.0, 0],
            'wxn site:“operandcurly.example.net” dark chocolate east' => [self::USER, 30.0, 0],
            'wxn site:“operandcurly.example.net” dark chocolate west' => [self::USER, 31.0, 0],
            'wxn site:“operandcurly.example.net” dark chocolate north' => [self::USER, 32.0, 0],
            'wxn site:(operandparen.example.net) dark chocolate east' => [self::USER, 30.0, 0],
            'wxn site:(operandparen.example.net) dark chocolate west' => [self::USER, 31.0, 0],
            'wxn site:(operandparen.example.net) dark chocolate north' => [self::USER, 32.0, 0],
            'wxn [curtains]site:attachedbracket.example.net dark chocolate east' => [self::USER, 30.0, 0],
            'wxn [curtains]site:attachedbracket.example.net dark chocolate west' => [self::USER, 31.0, 0],
            'wxn [curtains]site:attachedbracket.example.net dark chocolate north' => [self::USER, 32.0, 0],
            'wxn (curtains)site:[attachedparen.example.net] dark chocolate east' => [self::USER, 30.0, 0],
            'wxn (curtains)site:[attachedparen.example.net] dark chocolate west' => [self::USER, 31.0, 0],
            'wxn (curtains)site:[attachedparen.example.net] dark chocolate north' => [self::USER, 32.0, 0],
            'wxn “curtains”site:"attachedquote.example.net" dark chocolate east' => [self::USER, 30.0, 0],
            'wxn “curtains”site:"attachedquote.example.net" dark chocolate west' => [self::USER, 31.0, 0],
            'wxn “curtains”site:"attachedquote.example.net" dark chocolate north' => [self::USER, 32.0, 0],
            'wxn curtains site service' => [self::USER, 6.0, 1],
            'wxn blue+car today' => [self::USER, 30.0, 0],
            'wxn blue+car tomorrow' => [self::USER, 31.0, 0],
            'wxn blue+car later' => [self::USER, 32.0, 0],
            'wxn flowers delivery east' => [self::USER, 31.0, 0],
            'wxn flowers delivery west' => [self::USER, 32.0, 0],
            'wxn flowers delivery north' => [self::USER, 33.0, 0],
            'wxn chocolate dark' => [self::USER, 6.0, 1],
            'wxn flowers&weed+care today' => [self::USER, 6.0, 1],
            'wxn delivery*weed+care today' => [self::USER, 6.0, 1],
        ], time() - 40 * 86400);
        try {
            // Clicks older than the delay's horizon: their spend counts whole.
            $answer = (new ReportsController(self::$db, self::USER))->waste([
                'time_from' => (string) (time() - 45 * 86400),
                'time_to' => (string) (time() - 35 * 86400),
                'target_cpa' => '10',
                'platform' => 'google',
            ]);
            self::assertNull($answer['delay']);
            [$exact, $phrases] = $answer['fixes']['google']['lists'];
            self::assertStringContainsString('[wxn running gloves]', $exact['text']);
            self::assertDoesNotMatchRegularExpression('/[!,@]|site:|blue\+car/', $exact['text']);
            // Overspend is expected, not observed: a row with no sale is
            // worth a little, so it sits just under the $196 spent past target.
            self::assertSame(4, $exact['count']);
            self::assertGreaterThan(0.95 * 196.0, $exact['saves']);
            self::assertLessThanOrEqual(196.0, $exact['saves']);
            self::assertStringContainsString('"flowers delivery"', $phrases['text']);
            self::assertDoesNotMatchRegularExpression('/\b(?:site|wwwexamplecom|wrappedexamplecom|quotedexamplecom|negatedexamplecom|operand(?:bracket|quote|curly|paren)examplenet|blue|car)\b/', $phrases['text']);
            self::assertDoesNotMatchRegularExpression('/attached(?:bracket|paren|quote)examplenet/', $phrases['text']);
            self::assertStringContainsString('"dark chocolate"', $phrases['text']);
            $drains = array_column($answer['word_drains'], null, 'phrase');
            self::assertArrayNotHasKey('flowers', $drains);
            self::assertArrayNotHasKey('delivery', $drains);
            self::assertSame(3, $drains['flowers delivery']['rows']);
            self::assertGreaterThan(0.95 * 96.0, $drains['flowers delivery']['overspend']);
            self::assertLessThanOrEqual(96.0, $drains['flowers delivery']['overspend']);
        } finally {
            self::cleanUp();
        }
    }

    public function testAnExactNegativeSparesAConvertingRowPastTheCut(): void
    {
        $rows = [
            'wxn [free shoes]' => [self::USER, 30000.0, 0],
            'wxn [free boots]' => [self::USER, 20000.0, 0],
            'wxn boots sale' => [self::USER, 5.0, 1],
            'wxn free shoes' => [self::USER, 1.0, 1],
            // Another account's twin is not this account's to spare.
            'wxn  Free Shoes' => [self::OTHER, 1.0, 1],
        ];
        for ($i = 0; $i < ReportsController::WASTE_MAX_ROWS; $i++) {
            $rows["wxn filler $i"] = [self::USER, 10.0, 0];
        }
        self::seed($rows);

        self::assertSame('[wxn free boots]', self::googleLists()['Negative keywords, exact match'] ?? null);

        self::q("DELETE de FROM 202_dataengine de INNER JOIN 202_keywords k ON k.keyword_id = de.keyword_id"
            . " WHERE de.user_id = " . self::USER . " AND k.keyword = 'wxn free shoes' COLLATE utf8mb4_bin");
        self::assertSame(
            "[wxn free shoes]\n[wxn free boots]",
            self::googleLists()['Negative keywords, exact match'] ?? null
        );
    }

    /**
     * The matured spend is computed in SQL from the account's delay curve,
     * click by click: run on a real server, each row's matured_cost is its
     * clicks' cost times the curve's share at the middle of each click's
     * hour or day, a click a horizon old counting whole; and the delay is
     * measured on the converted clicks 30 to 120 days old.
     */
    public function testRecentSpendCountsForTheShareOfItsSalesIn(): void
    {
        $u = self::RECENT;
        $now = time();
        $hour = 3600;
        $day = 86400;
        $keyword = static function (string $name): int {
            self::q("INSERT INTO 202_keywords SET keyword = '$name'");

            return (int) self::$db->insert_id;
        };
        $click = static function (
            int $keywordId,
            int $at,
            float $cost,
            ?int $saleAfter = null,
            int $u = self::RECENT
        ): int {
            self::$clickId++;
            $id = self::$clickId;
            $lead = $saleAfter === null ? 0 : 1;
            self::q("INSERT INTO 202_dataengine"
                . " (user_id, click_id, click_time, keyword_id, clicks, leads, income, cost)"
                . " VALUES ($u, $id, $at, $keywordId, 1, $lead, " . ($lead * 100) . ", $cost)");
            if ($saleAfter !== null) {
                self::q("INSERT INTO 202_conversion_logs SET click_id = $id, campaign_id = 0, click_payout = 100,"
                    . " user_id = $u, click_time = $at, conv_time = " . ($at + $saleAfter) . ","
                    . " time_difference = '', pixel_type = 0,"
                    . " user_agent = '', dedupe_key = 'wxn-$id'");
            }

            return $id;
        };
        $today = $keyword('wxn today');
        $old = $keyword('wxn last quarter');
        $click($today, $now - 6 * $hour - 600, 100.0);
        $click($today, $now - 3 * $day - 7200, 50.0);
        $click($old, $now - 40 * $day, 80.0);
        // The delay is measured on these: three sales two hours after their click, one 40 days after.
        $history = $keyword('wxn history');
        foreach ([31, 50, 70] as $age) {
            $click($history, $now - $age * $day, 10.0, 2 * $hour + 60);
        }
        $late = $click($history, $now - 80 * $day, 10.0, 40 * $day);
        // Another account's sales are not this account's delay: its own
        // converted clicks, and a sale it recorded on this account's click id.
        foreach ([35, 60] as $age) {
            $click($history, $now - $age * $day, 10.0, 5 * $day, self::OTHER);
        }
        self::q("INSERT INTO 202_conversion_logs SET click_id = $late, campaign_id = 0, click_payout = 100,"
            . " user_id = " . self::OTHER . ", click_time = " . ($now - 80 * $day) . ","
            . " conv_time = " . ($now - 80 * $day + 60) . ", time_difference = '', pixel_type = 0,"
            . " user_agent = '', dedupe_key = 'wxn-other-$late'");

        $answer = (new ReportsController(self::$db, $u))->waste(['target_cpa' => '20'], $now);
        $delay = $answer['delay'];
        self::assertSame([3, 1], [$delay['sales_measured'], $delay['sales_after_horizon']], json_encode($delay));
        self::assertSame(round(3 / 23, 4), $delay['measured_weight']);

        $preset = LagCurve::preset(ReportsController::WASTE_FALLBACK_CURVE, 30);
        $measured = LagCurve::measured([LagCurve::bucketOf(2 * $hour + 60, 30) => 3], 30);
        $curve = $measured->blend(3 / 23, $preset);
        $byName = array_column($answer['data'], null, 'name');
        self::assertEqualsWithDelta(
            100.0 * $curve->at(6.5 / 24) + 50.0 * $curve->at(3.5),
            $byName['wxn today']['matured_cost'],
            0.011
        );
        self::assertSame(80.0, $byName['wxn last quarter']['matured_cost']);
        self::assertSame(40.0, $byName['wxn history']['matured_cost']);
    }
}
