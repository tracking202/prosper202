<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\TextAdsController;
use Api\V3\Exception\ValidationException;
use Api\V3\RequestContext;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;

/**
 * POST /text-ads/check-copy over saved text ads, on the real controller
 * against a real database: only the account's live ads are read (CLAUDE.md
 * #27), another account's or a removed ad's id is refused by number, and a
 * check of every ad counts those past the first 300 instead of dropping them.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_*); it
 * installs the schema there and writes users 5301 and 5302's rows.
 *
 * @group integration
 */
final class TextAdCopyCheckIntegrationTest extends TestCase
{
    private const USER = 5301;
    private const OTHER = 5302;

    private static ?\mysqli $db = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        try {
            $db = mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        $db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
        RequestContext::reset();
        self::$db->query('DELETE FROM 202_text_ads WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ')');
        self::$db->query('DELETE FROM 202_aff_campaigns WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ')');
    }

    protected function tearDown(): void
    {
        RequestContext::reset();
    }

    private function ad(int $user, string $name, string $headline, string $description): int
    {
        // A campaign's ad names its campaign.
        self::$db->query("INSERT INTO 202_aff_campaigns SET user_id = $user, aff_network_id = 0, aff_campaign_name = 'c',"
            . " aff_campaign_url = 'https://shop.example', aff_campaign_payout = 1, aff_campaign_foreign_payout = 1, aff_campaign_time = 0");

        return (int) (new TextAdsController(self::$db, $user))->create([
            'text_ad_name' => $name, 'text_ad_headline' => $headline, 'text_ad_description' => $description, 'text_ad_display_url' => 'shop.example',
            'aff_campaign_id' => (int) self::$db->insert_id,
        ])['data']['text_ad_id'];
    }

    public function testSavedAdsAreCheckedByIdAsHeadlineAndDescription(): void
    {
        $long = $this->ad(self::USER, 'Spring sale', 'Running Shoes For Every Distance You Plan', 'FREE SHIPPING!!! Best shoes.');
        $fine = $this->ad(self::USER, 'Plain', 'Trail Running Shoes', 'Grip that holds on wet rock.');

        $answer = (new TextAdsController(self::$db, self::USER))->checkCopy(['text_ad_ids' => [$fine, $long], 'platforms' => ['google']])['data'];

        self::assertSame('text_ads', $answer['format']);
        self::assertSame([$long, $fine], array_column($answer['ads'], 'text_ad_id'), 'in id order');
        self::assertSame(['Spring sale', 'Plain'], array_column($answer['ads'], 'label'));
        $lines = $answer['ads'][0]['lines'];
        self::assertSame(['headline', 'description'], array_column($lines, 'role'));
        self::assertSame('len', $lines[0]['issues'][0]['code']);
        self::assertContains('rep', array_column($lines[1]['issues'], 'code'));
        self::assertSame([], $answer['ads'][0]['issues'], 'a saved ad is one headline: no responsive search ad counts');
        self::assertSame('fits', $answer['ads'][1]['lines'][0]['status']);
    }

    public function testAnotherAccountsOrARemovedAdIsRefusedByNumber(): void
    {
        $mine = $this->ad(self::USER, 'Mine', 'Trail Running Shoes', 'Grip that holds.');
        $theirs = $this->ad(self::OTHER, 'Theirs', 'Their Shoes', 'Theirs.');
        $removed = $this->ad(self::USER, 'Gone', 'Old Shoes', 'Old.');
        (new TextAdsController(self::$db, self::USER))->delete($removed);

        foreach ([$theirs, $removed] as $id) {
            try {
                (new TextAdsController(self::$db, self::USER))->checkCopy(['text_ad_ids' => [$mine, $id]]);
                self::fail("text ad $id was checked");
            } catch (ValidationException $e) {
                self::assertSame(['text_ad_ids'], array_keys($e->getFieldErrors()));
                self::assertStringContainsString("text ad $id is not one of yours", $e->getFieldErrors()['text_ad_ids']);
            }
        }
    }

    public function testEveryAdIsTheAccountsOwnAndThoseOverTheCapAreCounted(): void
    {
        $this->ad(self::OTHER, 'Theirs', 'Their Shoes', 'Theirs.');
        $removed = $this->ad(self::USER, 'Gone', 'Old Shoes', 'Old.');
        (new TextAdsController(self::$db, self::USER))->delete($removed);
        $values = [];
        for ($i = 1; $i <= 302; $i++) {
            $values[] = '(' . self::USER . ", 0, 0, 'Ad $i', 'Headline $i', 'Description $i.', 'shop.example', " . time() . ')';
        }
        self::$db->query('INSERT INTO 202_text_ads (user_id, aff_campaign_id, landing_page_id, text_ad_name, text_ad_headline, text_ad_description, text_ad_display_url, text_ad_time) VALUES ' . implode(',', $values));

        $answer = (new TextAdsController(self::$db, self::USER))->checkCopy(['all_text_ads' => true])['data'];

        self::assertSame(300, $answer['summary']['ads']);
        self::assertSame(2, $answer['ads_not_checked']);
        self::assertNotContains('Gone', array_column($answer['ads'], 'label'));
        self::assertNotContains('Theirs', array_column($answer['ads'], 'label'));
    }

    public function testAnAccountWithNoAdsGetsAnEmptyAnswer(): void
    {
        $answer = (new TextAdsController(self::$db, self::USER))->checkCopy(['all_text_ads' => true])['data'];

        self::assertSame(0, $answer['summary']['ads']);
        self::assertSame(0, $answer['ads_not_checked']);
    }
}
