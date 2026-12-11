<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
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
 * it installs the schema there and writes users 6031 and 6032's rows.
 *
 * @group integration
 */
final class WasteExactNegativesIntegrationTest extends TestCase
{
    private const USER = 6031;
    private const OTHER = 6032;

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
        foreach ([self::USER, self::OTHER] as $u) {
            self::q("DELETE FROM 202_dataengine WHERE user_id = $u");
        }
        self::q("DELETE FROM 202_keywords WHERE keyword LIKE 'wxn %'");
    }

    private static function q(string $sql): void
    {
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);
    }

    /**
     * One keyword per row: name => [user, cost, leads].
     *
     * @param array<string, array{int, float, int}> $rows
     */
    private static function seed(array $rows): void
    {
        $values = [];
        $time = time() - 3600;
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
        ]);
        try {
            $answer = (new ReportsController(self::$db, self::USER))->waste(
                ['period' => 'last7', 'target_cpa' => '10', 'platform' => 'google']
            );
            [$exact, $phrases] = $answer['fixes']['google']['lists'];
            self::assertStringContainsString('[wxn running gloves]', $exact['text']);
            self::assertDoesNotMatchRegularExpression('/[!,@]|site:|blue\+car/', $exact['text']);
            self::assertSame([4, 196.0], [$exact['count'], $exact['saves']]);
            self::assertStringContainsString('"flowers delivery"', $phrases['text']);
            self::assertDoesNotMatchRegularExpression('/\b(?:site|wwwexamplecom|wrappedexamplecom|quotedexamplecom|negatedexamplecom|operand(?:bracket|quote|curly|paren)examplenet|blue|car)\b/', $phrases['text']);
            self::assertDoesNotMatchRegularExpression('/attached(?:bracket|paren|quote)examplenet/', $phrases['text']);
            self::assertStringContainsString('"dark chocolate"', $phrases['text']);
            $drains = array_column($answer['word_drains'], null, 'phrase');
            self::assertArrayNotHasKey('flowers', $drains);
            self::assertArrayNotHasKey('delivery', $drains);
            self::assertSame([3, 96.0], [$drains['flowers delivery']['rows'], $drains['flowers delivery']['overspend']]);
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
}
