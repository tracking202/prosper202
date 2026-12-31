<?php

declare(strict_types=1);

namespace Tests\Spend;

use Api\V3\Controllers\ClicksController;
use Api\V3\Controllers\ConversionsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Spend\ClickAds;

/**
 * A conversion says which ad its click carried and which category pays its
 * campaign (GET /conversions, GET /conversions/{id}, GET
 * /clicks/{id}/conversions), and never by another account's records.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*); it
 * installs the schema there and writes users 6311 and 6312's rows.
 *
 * @group integration
 */
final class ConversionAdsIntegrationTest extends TestCase
{
    private const USER = 6311;
    private const OTHER = 6312;
    private const TIME = 1764590400;

    /** click id => its variable sets (one per visit) */
    private const CLICKS = [
        631101 => [631101],
        631102 => [631102],
        631103 => [631103],
        631104 => [631104],
        631105 => [],
        631106 => [631101, 631106],
        631107 => [631107],
        631108 => [631101, 631101],
    ];

    private static ?\mysqli $db = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) {'
                . ' return $sql === null ? null : $dbOrSql->query($sql); }');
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
        self::cleanUp();
        self::seed();
    }

    private static function q(string $sql): void
    {
        if (self::$db->query($sql) === false) {
            throw new \RuntimeException(self::$db->error . ' in ' . $sql);
        }
    }

    private static function cleanUp(): void
    {
        foreach (['202_conversion_logs', '202_clicks', '202_users_pref', '202_users', '202_ppc_networks', '202_aff_campaigns', '202_aff_networks'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
        self::q('DELETE FROM 202_clicks_variable WHERE click_id BETWEEN 631101 AND 631199');
        self::q('DELETE FROM 202_ppc_network_variables WHERE ppc_network_id IN (' . self::USER . ', ' . self::OTHER . ')');
        self::q('DELETE FROM 202_custom_variables WHERE custom_variable_id BETWEEN 631100 AND 631199');
        self::q('DELETE FROM 202_variable_sets2 WHERE variable_set_id BETWEEN 631100 AND 631199');
    }

    private static function seed(): void
    {
        foreach ([self::USER, self::OTHER] as $u) {
            self::q("INSERT INTO 202_users SET user_id = $u, user_name = 'ca$u', user_email = 'ca$u@example.com', user_timezone = 'UTC'");
            self::q("INSERT INTO 202_users_pref SET user_id = $u, user_account_currency = 'USD'");
            self::q("INSERT INTO 202_ppc_networks SET ppc_network_id = $u, user_id = $u, ppc_network_name = 'Ads'");
            self::q("INSERT INTO 202_ppc_network_variables SET ppc_variable_id = $u, ppc_network_id = $u,"
                . " name = 'ad', parameter = 'ad_id', placeholder = '{ad_id}'");
            self::q("INSERT INTO 202_aff_networks SET aff_network_id = $u, user_id = $u, aff_network_name = 'Net $u'");
            self::q("INSERT INTO 202_aff_campaigns SET aff_campaign_id = $u, user_id = $u, aff_network_id = $u, aff_campaign_name = 'Offer $u'");
        }
        // Another parameter of ours, and one that only looks like ad_id.
        self::q('INSERT INTO 202_ppc_network_variables SET ppc_variable_id = 6313, ppc_network_id = ' . self::USER
            . ", name = 'AD', parameter = 'AD_ID', placeholder = '{x}'");
        foreach (
            [
            631101 => [self::USER, 'ad_501'],
            631102 => [self::OTHER, 'ad_theirs'],
            631103 => [6313, 'ad_other_parameter'],
            631104 => [self::USER, "ad\u{202E}501"],
            631106 => [self::USER, 'ad_502'],
            631107 => [self::USER, str_repeat('a', 129)],
            ] as $id => [$variable, $value]
        ) {
            self::q("INSERT INTO 202_custom_variables SET custom_variable_id = $id, ppc_variable_id = $variable, variable = '$value'");
            self::q("INSERT INTO 202_variable_sets2 SET variable_set_id = $id, variables = '$id'");
        }
        foreach (self::CLICKS as $click => $sets) {
            // 631103's campaign is the other account's.
            $campaign = $click === 631103 ? self::OTHER : self::USER;
            self::q("INSERT INTO 202_clicks SET click_id = $click, user_id = " . self::USER . ", aff_campaign_id = $campaign,"
                . ' ppc_account_id = 1, click_time = ' . self::TIME . ', click_lead = 1, click_payout = 5');
            self::q("INSERT INTO 202_conversion_logs SET click_id = $click, transaction_id = 'T$click', campaign_id = $campaign,"
                . ' click_payout = 5, user_id = ' . self::USER . ', click_time = ' . self::TIME . ', conv_time = ' . (self::TIME + 60) . ','
                . " time_difference = '', ip = '', pixel_type = 2, user_agent = '', deleted = 0, source = 'postback', dedupe_key = 'tx:T$click'");
            foreach ($sets as $set) {
                self::q("INSERT INTO 202_clicks_variable SET click_id = $click, variable_set_id = $set");
            }
        }
    }

    public function testEveryConversionNamesItsClicksAd(): void
    {
        $answer = (new ConversionsController(self::$db, self::USER))->list(['limit' => '500']);
        $ads = array_column($answer['data'], 'click_ad_id', 'click_id');
        ksort($ads);

        self::assertSame([
            631101 => 'ad_501',
            631102 => null,
            631103 => null,
            631104 => null,
            631105 => null,
            631106 => null,
            631107 => null,
            631108 => 'ad_501',
        ], $ads);
    }

    public function testEveryConversionNamesItsCampaignsCategoryUnlessItIsAnotherAccounts(): void
    {
        $answer = (new ConversionsController(self::$db, self::USER))->list(['limit' => '500']);
        $categories = array_column($answer['data'], 'aff_network_id', 'click_id');

        self::assertSame(self::USER, (int) $categories[631101]);
        self::assertNull($categories[631103]);
    }

    public function testOneConversionAndAClicksConversionsSayTheSame(): void
    {
        $conversions = new ConversionsController(self::$db, self::USER);
        foreach ([631101 => 'ad_501', 631105 => null] as $click => $ad) {
            $row = $conversions->list(['click_id' => (string) $click])['data'][0];
            self::assertSame($row, $conversions->get((int) $row['conv_id'])['data']);

            $asked = (new ClicksController(self::$db, self::USER))->conversions($click)['click'];
            self::assertSame([$ad, self::TIME], [$asked['ad_id'], $asked['click_time']]);
        }
    }

    public function testAnotherAccountsSetsAreNotReadForItsClicks(): void
    {
        $conn = new Connection(self::$db);

        self::assertSame([631102 => 'ad_theirs'], ClickAds::of($conn, self::OTHER, array_keys(self::CLICKS)));
        self::assertSame([], ClickAds::of($conn, self::USER, [0, -5]));
    }

    public function testMoreClicksThanOneReadTakesAreAllAnswered(): void
    {
        $many = [...range(1, 700), 631101, 631108];

        self::assertSame([631101 => 'ad_501', 631108 => 'ad_501'], ClickAds::of(new Connection(self::$db), self::USER, $many));
    }
}
