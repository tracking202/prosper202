<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\FacebookPixelAssistantScript;
use Prosper202\Click\FacebookPixelValues;
use Prosper202\Conversion\TrafficSourcePixels;
use Prosper202\Database\Connection;
use Prosper202\Database\DataSeeder;
use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\DataEngine\ShowRows;
use Prosper202\Setup\FacebookPixelAssistantSettings;
use Tests\Api\V3\SetupScratchDatabase;

/**
 * The Bot202 Facebook Pixel Assistant against a real database: a page's
 * settings saved and read only by its account (as paid 1.9.56 left them in
 * 202_bot202_facebook_pixel_assistant), the landing page script built from
 * them and the click's traffic source pixel, the conversion's Purchase from
 * a type-6 pixel, and the lookup rows a fresh install seeds.
 *
 * Skips without a scratch database (SetupScratchDatabase); writes users
 * 5341 and 5342's rows.
 *
 * @group integration
 */
final class FacebookPixelAssistantIntegrationTest extends TestCase
{
    use SetupScratchDatabase;

    private const USER = 5341;
    private const OTHER = 5342;

    /** @var array<string, int> */
    private array $ids = [];

    public static function setUpBeforeClass(): void
    {
        self::connectScratchDatabase();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::restoreScratchDatabase();
            self::$db->close();
        }
        self::$db = null;
    }

    private static function cleanUp(): void
    {
        foreach ([self::USER, self::OTHER] as $u) {
            self::$db->query("DELETE fb FROM 202_bot202_facebook_pixel_assistant fb JOIN 202_landing_pages lp ON lp.landing_page_id = fb.landing_page_id WHERE lp.user_id = $u");
            self::$db->query("DELETE p FROM 202_ppc_account_pixels p JOIN 202_ppc_accounts a ON a.ppc_account_id = p.ppc_account_id WHERE a.user_id = $u");
            foreach (['202_clicks', '202_dataengine', '202_conversion_logs', '202_landing_pages', '202_aff_campaigns', '202_ppc_accounts', '202_ppc_networks', '202_users_pref', '202_users', '202_currency_changes', '202_bot202_facebook_pixel_values'] as $table) {
                self::$db->query("DELETE FROM $table WHERE user_id = $u");
            }
        }
    }

    protected function setUp(): void
    {
        self::requireScratchDatabase();
        self::cleanUp();
        foreach ([self::USER => 'mine', self::OTHER => 'theirs'] as $user => $tag) {
            $campaign = self::exec("INSERT INTO 202_aff_campaigns SET user_id = $user, aff_network_id = 1, aff_campaign_name = 'offer $tag',"
                . " aff_campaign_url = 'https://shop.example/', aff_campaign_payout = 10, aff_campaign_time = 0, aff_campaign_foreign_payout = 0");
            self::exec("UPDATE 202_aff_campaigns SET aff_campaign_id_public = " . ($campaign + 70000) . " WHERE aff_campaign_id = $campaign");
            $this->ids["page $tag"] = self::exec("INSERT INTO 202_landing_pages SET user_id = $user, aff_campaign_id = $campaign,"
                . " landing_page_nickname = 'page $tag', landing_page_url = 'https://lander.example/', landing_page_time = 0, landing_page_type = 0");
            $this->ids["offer $tag"] = $campaign + 70000;
            $network = self::exec("INSERT INTO 202_ppc_networks SET user_id = $user, ppc_network_name = 'source $tag', ppc_network_time = 0");
            $this->ids["account $tag"] = self::exec("INSERT INTO 202_ppc_accounts SET user_id = $user, ppc_network_id = $network, ppc_account_name = 'account $tag', ppc_account_time = 0");
            self::exec("INSERT INTO 202_users_pref SET user_id = $user, user_account_currency = 'EUR'");
            self::exec("INSERT INTO 202_users SET user_id = $user, user_name = 'fbpa$user', user_pass = '', user_email = '', user_dash_email = '', install_hash = '', user_timezone = 'UTC', user_time_register = 0, user_hash = ''");
        }
    }

    private function settings(): FacebookPixelAssistantSettings
    {
        return new FacebookPixelAssistantSettings(new Connection(self::$db));
    }

    /** The page's script for the source, the cron job having run just before. */
    private static function script(int $page, int $source, int $now): string
    {
        $conn = new Connection(self::$db);
        self::exec('DELETE FROM 202_bot202_facebook_pixel_values WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ')');
        (new FacebookPixelValues($conn))->workOutDue($now);

        return FacebookPixelAssistantScript::forClick($conn, self::USER, $page, $source, 4242, true, $now);
    }

    private const ON = ['status' => 1, 'dynamic_epv' => 1, 'content_name' => 'Spring sale', 'content_type' => 1, 'outbound_clicks' => 2];

    public function testAPagesSettingsAreSavedAndReadOnlyByItsAccount(): void
    {
        $mine = $this->ids['page mine'];
        $theirs = $this->ids['page theirs'];

        $this->settings()->save(self::USER, $mine, self::ON);
        // Another account's page id writes nothing and reads nothing.
        $this->settings()->save(self::USER, $theirs, self::ON);
        self::assertSame(self::ON, $this->settings()->load(self::USER, $mine));
        self::assertNull($this->settings()->load(self::USER, $theirs));
        self::assertNull($this->settings()->load(self::OTHER, $mine));
        self::assertSame('0', self::row("SELECT COUNT(*) AS n FROM 202_bot202_facebook_pixel_assistant WHERE landing_page_id = $theirs")['n']);

        // Saving again updates the one row; switching off keeps the rest.
        $this->settings()->save(self::USER, $mine, ['content_name' => 'Summer'] + self::ON);
        $this->settings()->switchOff(self::OTHER, $mine);
        self::assertSame(1, $this->settings()->load(self::USER, $mine)['status'], 'another account cannot switch it off');
        $this->settings()->switchOff(self::USER, $mine);
        self::assertSame(array_merge(self::ON, ['status' => 0, 'content_name' => 'Summer']), $this->settings()->load(self::USER, $mine));
        self::assertSame('1', self::row("SELECT COUNT(*) AS n FROM 202_bot202_facebook_pixel_assistant WHERE landing_page_id = $mine")['n']);
    }

    /** A row as paid 1.9.56 left it is read as it is: no migration. */
    public function testAPaidInstallsRowIsReadAsItIs(): void
    {
        $mine = $this->ids['page mine'];
        self::exec("INSERT INTO 202_bot202_facebook_pixel_assistant SET landing_page_id = $mine, b202_fbpa_status = 1,"
            . " b202_fbpa_dynamic_epv = 0, b202_fbpa_content_name = 'Old name', b202_fbpa_content_type = 5, b202_fbpa_outbound_clicks = 1");

        self::assertSame(
            ['status' => 1, 'dynamic_epv' => 0, 'content_name' => 'Old name', 'content_type' => 5, 'outbound_clicks' => 1],
            $this->settings()->load(self::USER, $mine)
        );
    }

    public function testTheLandingPageScriptUsesTheAccountsOwnPixelAndEarnings(): void
    {
        $mine = $this->ids['page mine'];
        $account = $this->ids['account mine'];
        $this->settings()->save(self::USER, $mine, self::ON);
        self::exec("INSERT INTO 202_ppc_account_pixels SET ppc_account_id = $account, pixel_type_id = 6, pixel_code = '123456789012345'");
        $now = time();
        foreach ([[30.0, 4], [10.0, 4]] as $i => [$income, $out]) {
            self::exec('INSERT INTO 202_dataengine SET user_id = ' . self::USER . ', click_id = ' . (990000 + $i) . ", click_time = $now,"
                . " ppc_account_id = $account, landing_page_id = $mine, payout = 0, income = $income, click_out = $out");
        }
        // Older than seven days: not counted.
        self::exec('INSERT INTO 202_dataengine SET user_id = ' . self::USER . ", click_id = 990009, click_time = " . ($now - 9 * 86400)
            . ", ppc_account_id = $account, landing_page_id = $mine, payout = 0, income = 900, click_out = 1");

        $answer = self::script($mine, $account, $now);
        self::assertSame(1, preg_match('/p202FbPixelAssistant\((\{.*\})\)/', $answer, $m), $answer);
        // 40 income over 8 outbound clicks in the last seven days; JSON writes 5.0 as 5.
        self::assertEquals([
            'pixelId' => '123456789012345', 'eventId' => 'p202-4242', 'contentName' => 'Spring sale', 'contentType' => 'product',
            'contentId' => 't202id' . $this->ids['offer mine'], 'clickEvent' => 'AddToCart', 'value' => 5.0, 'currency' => 'EUR',
        ], json_decode($m[1], true));

        // One of those clicks earned in dollars: no one amount, so no value.
        self::exec('INSERT INTO 202_conversion_logs SET user_id = ' . self::USER . ", click_id = 990001, campaign_id = 0, click_payout = 10, click_time = $now,"
            . " conv_time = $now, time_difference = '', pixel_type = 0, user_agent = '', source = 'postback', payable = 1, currency = 'USD', dedupe_key = 'fbpa'");
        $answer = self::script($mine, $account, $now);
        self::assertSame(1, preg_match('/p202FbPixelAssistant\((\{.*\})\)/', $answer, $m), $answer);
        self::assertSame(['AddToCart', false, false], [json_decode($m[1], true)['clickEvent'], str_contains($m[1], '"value"'), str_contains($m[1], '"currency"')]);
        // All of it in dollars is not a value in euros either.
        self::exec('DELETE FROM 202_dataengine WHERE click_id = 990000');
        self::assertStringNotContainsString('"value"', self::script($mine, $account, $now));
        // In the account's own currency it is.
        self::exec("UPDATE 202_conversion_logs SET currency = 'EUR' WHERE user_id = " . self::USER);
        self::assertStringContainsString('"value":2.5,"currency":"EUR"', self::script($mine, $account, $now));

        // Another account's traffic source: its pixel is not this page's.
        $other = $this->ids['account theirs'];
        self::exec("INSERT INTO 202_ppc_account_pixels SET ppc_account_id = $other, pixel_type_id = 6, pixel_code = '555555555555555'");
        self::assertSame('', FacebookPixelAssistantScript::forClick(new Connection(self::$db), self::USER, $mine, $other, 4242, true));
        // Another account's page, and a visitor held back: nothing.
        self::assertSame('', FacebookPixelAssistantScript::forClick(new Connection(self::$db), self::OTHER, $mine, $other, 4242, true));
        self::assertSame('', FacebookPixelAssistantScript::forClick(new Connection(self::$db), self::USER, $mine, $account, 4242, false));

        // A request of the click refused consent and it was kept (the tracking template's hit, an earlier visit):
        // this page's request names no p202_consent, and is sent nothing either.
        self::exec('DELETE FROM 202_click_consent_refusals WHERE click_id = 4242');
        try {
            \Prosper202\Identity\ConsentRefusal::record(new Connection(self::$db), 4242, $now);
            self::assertSame('', self::script($mine, $account, $now));
            self::assertNotSame('', FacebookPixelAssistantScript::forClick(new Connection(self::$db), self::USER, $mine, $account, 4243, true), 'another click is not held back');
        } finally {
            self::exec('DELETE FROM 202_click_consent_refusals WHERE click_id = 4242');
        }
    }

    /**
     * Click 990001 of the source earned 10 beside 990000's 30 euros, eight
     * outbound clicks in all: 5.00 a click where all of it is in euros.
     *
     * @return iterable<string, array{list<array<string, int|string|float|null>>, bool, 2?: array<string, int>}>
     */
    public static function earnings(): iterable
    {
        $usd = ['currency' => 'USD'];
        $older = ['superseded_reason' => 'pre_ledger'];
        yield 'a sale in dollars' => [[$usd], false];
        yield 'a sale in euros' => [[[]], true];
        yield 'dollars an upload in euros replaced' => [[$usd + ['superseded_reason' => 'replaced'], []], true];
        yield 'dollars refunded in full beside a sale in euros' => [[[], $usd, $usd + ['reverses_conv_id' => 'last', 'click_payout' => -10]], true];
        yield 'dollars refunded in part' => [[[], $usd, $usd + ['reverses_conv_id' => 'last', 'click_payout' => -4]], false];
        yield 'dollars and as many pounds taken back' => [[[], $usd, ['currency' => 'GBP', 'click_payout' => -10]], false];
        yield 'a value from before the ledger, in dollars' => [[$older + $usd], false];
        yield 'the same, its newest row in euros' => [[$older + $usd, $older], true];
        yield 'the same, carried into the ledger in euros' => [[$older + $usd, ['source' => 'legacy_baseline']], true];
        yield 'dollars on a click made last month and again today' => [[$usd + ['click_time' => -30 * 86400]], false];
        yield 'dollars on another source' => [[[], $usd + ['click_id' => 990005]], true];
        yield 'dollars on a click made last month only' => [[[], $usd + ['click_id' => 990006, 'click_time' => -30 * 86400]], true];
        yield 'no ledger row, the account in dollars at the click' => [[], false, ['changed' => -3600]];
        yield 'no ledger row, the account in dollars until before it' => [[], true, ['changed' => -3 * 86400]];
        yield 'a sale in euros before the account changed to them' => [[[]], true, ['changed' => -3600]];
        yield 'no ledger row, and the ledger holds rows with no currency' => [[['click_id' => 990006, 'currency' => '', 'click_time' => -30 * 86400]], false];
    }

    /**
     * @dataProvider earnings
     * @param list<array<string, int|string|float|null>> $rows of the ledger; click_time from now
     * @param array<string, int> $account `changed`: when it went from dollars to euros, from now
     */
    public function testTheValueIsLeftOutWhereAReportNamesAnotherCurrency(array $rows, bool $sent, array $account = []): void
    {
        $page = $this->ids['page mine'];
        $source = $this->ids['account mine'];
        $this->settings()->save(self::USER, $page, self::ON);
        self::exec("INSERT INTO 202_ppc_account_pixels SET ppc_account_id = $source, pixel_type_id = 6, pixel_code = '123456789012345'");
        $now = time();
        foreach ([[990000, 0, $source, 30], [990001, -2 * 86400, $source, 10], [990005, 0, $source + 1, 10], [990006, -30 * 86400, $source, 10]] as [$click, $at, $of, $income]) {
            self::exec('INSERT INTO 202_dataengine SET user_id = ' . self::USER . ", click_id = $click, click_time = " . ($now + $at)
                . ", ppc_account_id = $of, landing_page_id = $page, payout = 0, leads = 1, income = $income, click_out = 4");
        }
        array_unshift($rows, ['click_id' => 990000, 'click_payout' => 30, 'click_time' => 0]);
        $last = 0;
        foreach ($rows as $n => $row) {
            if (($row['reverses_conv_id'] ?? null) === 'last') {
                $row['reverses_conv_id'] = $last;
            }
            $row['click_time'] = $now + ($row['click_time'] ?? -2 * 86400);
            $row += ['user_id' => self::USER, 'click_id' => 990001, 'campaign_id' => 0, 'click_payout' => 10, 'conv_time' => $now, 'time_difference' => '',
                'pixel_type' => 0, 'user_agent' => '', 'source' => 'postback', 'payable' => 1, 'currency' => 'EUR', 'dedupe_key' => "fbpa$n"];
            $last = self::exec('INSERT INTO 202_conversion_logs SET ' . implode(', ', array_map(
                static fn (string $column, int|string|float $value): string => "$column = '$value'",
                array_keys($row),
                $row
            )));
        }
        self::exec('DELETE FROM 202_click_latest_visits WHERE click_id IN (990000, 990001, 990005, 990006)');
        self::exec('INSERT INTO 202_click_latest_visits (click_id, click_time) VALUES (990001, ' . ($now - 2 * 86400) . ')');
        if (isset($account['changed'])) {
            self::exec('INSERT INTO 202_currency_changes SET user_id = ' . self::USER . ', changed_at = ' . ($now + $account['changed'])
                . ", from_currency = 'USD', to_currency = 'EUR'");
        }

        try {
            $conn = new Connection(self::$db);
            $answer = self::script($page, $source, $now);
            self::assertStringContainsString('"clickEvent":"AddToCart"', $answer);
            self::assertSame($sent, str_contains($answer, '"value":5,"currency":"EUR"'), $answer);
            self::assertSame($sent, str_contains($answer, '"value"'), $answer);

            // A report of the source over the same week says the same.
            $since = (intdiv($now, 3600) - FacebookPixelValues::DAYS * 24) * 3600;
            $others = ClickCurrencies::forReport($conn, self::USER, 'EUR', $since, null, ShowRows::plain());
            $stmt = $conn->prepareRead('SELECT SUM(de.income) AS income' . $others?->columns() . ' FROM 202_dataengine de ' . ($others->join ?? '')
                . ' WHERE de.user_id = ? AND de.click_time >= ? AND de.ppc_account_id = ?');
            $conn->bind($stmt, ($others->types ?? '') . 'iii', [...($others->binds ?? []), self::USER, $since, $source]);
            self::assertSame($sent, !ClickCurrencies::hasMoney(ClickCurrencies::others($conn->fetchOne($stmt) ?? [])), 'the report');
        } finally {
            self::exec('DELETE FROM 202_click_latest_visits WHERE click_id IN (990000, 990001, 990005, 990006)');
        }
    }

    /** Worked out every hour for every source: old sales in another currency are not read for it. */
    public function testTheValueReadsNoSalesOfBeforeTheWeek(): void
    {
        $source = $this->ids['account mine'];
        $now = time();
        self::exec('INSERT INTO 202_dataengine SET user_id = ' . self::USER . ", click_id = 990000, click_time = $now, ppc_account_id = $source,"
            . ' landing_page_id = 0, payout = 0, leads = 1, income = 30, click_out = 4');
        $sale = static fn (int $click, int $at, string $currency): string => "($click, 0, 5, " . self::USER . ", $at, $at, '', 0, '', 'postback', 'old$click', '$currency')";
        $insert = 'INSERT INTO 202_conversion_logs (click_id, campaign_id, click_payout, user_id, click_time, conv_time, time_difference, pixel_type, user_agent, source, dedupe_key, currency) VALUES ';
        self::exec($insert . $sale(990000, $now, 'EUR'));
        $reads = static function () use ($source, $now): int {
            $conn = new Connection(self::$db);
            $read = static fn (): int => array_sum(array_map(intval(...), array_column(
                self::$db->query("SHOW SESSION STATUS LIKE 'Handler_read%'")->fetch_all(MYSQLI_ASSOC),
                'Value'
            )));
            $before = $read();
            self::assertSame(['EUR', [$source => '7.50']], (new FacebookPixelValues($conn))->values(self::USER, [$source], $now));

            return $read() - $before;
        };
        // Each on a click that came back a day later, still weeks ago.
        $old = static function (int $from, int $sales) use ($insert, $sale, $now): void {
            $clicks = range($from, $from + $sales - 1);
            $at = $now - 40 * 86400;
            self::exec($insert . implode(', ', array_map(static fn (int $click): string => $sale($click, $at, 'USD'), $clicks)));
            self::exec('INSERT INTO 202_click_latest_visits (click_id, click_time) VALUES '
                . implode(', ', array_map(static fn (int $click): string => "($click, " . ($at + 86400) . ')', $clicks)));
            self::$db->query('ANALYZE TABLE 202_conversion_logs, 202_click_latest_visits')->fetch_all();
        };
        $forget = static fn (): int => self::exec('DELETE FROM 202_click_latest_visits WHERE click_id BETWEEN 991000 AND 991999');
        $forget();
        try {
            $old(991000, 20);
            $reads();
            $few = $reads();
            $old(991100, 600);
            $reads();

            self::assertLessThan($few + 60, $reads(), "with 20 old sales in dollars it read $few rows");
        } finally {
            $forget();
        }
    }

    public function testATypeSixPixelFiresAPurchaseOnTheConversion(): void
    {
        $account = $this->ids['account mine'];
        self::exec("INSERT INTO 202_ppc_account_pixels SET ppc_account_id = $account, pixel_type_id = 6, pixel_code = '123456789012345'");

        $out = TrafficSourcePixels::fire(new Connection(self::$db), $account, ['payout' => '12', 'transactionid' => 'T1', TrafficSourcePixels::EVENT_ID => 'T1'], static fn (): bool => true, true, true, static fn (): bool => true, \Prosper202\Conversion\AdPlatformConsent::given());

        self::assertStringContainsString('https://www.facebook.com/tr?id=123456789012345&amp;ev=Purchase&amp;noscript=1&amp;cd%5Bvalue%5D=12.00&amp;cd%5Bcurrency%5D=EUR&amp;eid=T1', $out['markup']);
        self::assertSame([6], $out['types']);
    }

    /** The conversion's Purchase asks the click's own campaign, as the landing page events do. */
    public function testTheConversionsVisitorCheckReadsTheClicksCampaign(): void
    {
        $campaign = $this->ids['offer mine'] - 70000;
        self::exec('INSERT INTO 202_clicks SET click_id = 5341001, user_id = ' . self::USER . ", aff_campaign_id = $campaign,"
            . " ppc_account_id = {$this->ids['account mine']}, click_cpc = 0, click_time = 0");
        $ask = static fn (array $get = [], bool $tracking = true): bool
            => TrafficSourcePixels::visitorMayBeTracked(new Connection(self::$db), 5341001, $tracking, $get);

        self::assertTrue($ask());
        self::assertFalse($ask(['p202_consent' => '0']), 'refused consent');
        self::assertFalse($ask([], false), 'held back by the privacy setting');
        self::assertFalse(TrafficSourcePixels::visitorMayBeTracked(new Connection(self::$db), 5341999, true, []), 'no such click');
        self::exec("UPDATE 202_aff_campaigns SET identity_signals = 0 WHERE aff_campaign_id = $campaign");
        self::assertFalse($ask(), 'identity capture off');
    }

    /** A fresh install seeds the lookup rows; seeding again keeps them. */
    public function testTheLookupRowsAreSeeded(): void
    {
        $seeder = new DataSeeder(self::$db);
        $seeder->seedBot202FacebookPixelLookups();
        $seeder->seedBot202FacebookPixelLookups();

        $types = [];
        foreach (self::$db->query('SELECT content_type_id, content_type, content_type_description FROM 202_bot202_facebook_pixel_content_type ORDER BY content_type_id')->fetch_all(MYSQLI_NUM) as [$id, $type, $description]) {
            $types[(int) $id] = [$type, $description];
        }
        $events = [];
        foreach (self::$db->query('SELECT event_type_id, event_type, event_type_description FROM 202_bot202_facebook_pixel_click_events ORDER BY event_type_id')->fetch_all(MYSQLI_NUM) as [$id, $type, $description]) {
            $events[(int) $id] = [$type, $description];
        }
        self::assertSame(FacebookPixelAssistantSettings::CONTENT_TYPES, $types);
        self::assertSame(FacebookPixelAssistantSettings::CLICK_EVENTS, $events);
    }

    /** The API stores a type-6 pixel as its Pixel ID, as the form does, and refuses a code with none. */
    public function testTheApiStoresTheFacebookPixelIdAndRefusesACodeWithout(): void
    {
        $account = $this->ids['account mine'];
        $api = new \Api\V3\Controllers\PpcAccountPixelsController(self::$db, self::USER);

        $created = $api->create($account, ['pixel_type_id' => 6, 'pixel_code' => "<script>fbq('init', '123456789012345');</script>"]);
        self::assertSame('123456789012345', (string) $created['data']['pixel_code']);

        try {
            $api->create($account, ['pixel_type_id' => 6, 'pixel_code' => 'https://example.com/pixel']);
            self::fail('a type-6 code without a Pixel ID is refused');
        } catch (\Api\V3\Exception\ValidationException $e) {
            self::assertArrayHasKey('pixel_code', $e->getFieldErrors());
        }
        self::assertSame('1', self::row("SELECT COUNT(*) AS n FROM 202_ppc_account_pixels WHERE ppc_account_id = $account")['n']);
    }
}
