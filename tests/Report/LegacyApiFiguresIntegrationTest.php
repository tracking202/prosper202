<?php

declare(strict_types=1);

namespace Tests\Report;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\LatestVisit;
use Prosper202\Database\Connection;

/**
 * The legacy report API's figures (reportQuery(), api/legacy/functions.php),
 * read for every row of a report in one statement. Each row's own statement
 * read the whole window again, and compared the click's id with the row's:
 * a row that names nothing counted the clicks with id 0, not those whose
 * record is gone or was never written.
 *
 * @group integration
 */
final class LegacyApiFiguresIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 991711;
    private const OTHER = 991712;
    private const CLICK = 99171100;
    /** Records of the shared tables: a pair of one name, a WordPress keyword, and one never written. */
    private const NAMED = 99171101;
    private const TWIN = 99171102;
    private const WORDPRESS = 99171103;
    private const GONE = 99171199;
    private const NOW = 1750000000;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        self::seed();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    private static function cleanUp(): void
    {
        foreach (['202_clicks', '202_text_ads', '202_landing_pages'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
        $clicks = self::CLICK . ' AND ' . (self::CLICK + 20);
        foreach (
            ['202_clicks_advance', '202_clicks_record', '202_clicks_site', '202_clicks_tracking',
                '202_click_latest_visits'] as $table
        ) {
            self::q("DELETE FROM $table WHERE click_id BETWEEN $clicks");
        }
        $named = [
            '202_keywords' => 'keyword_id', '202_ips' => 'ip_id', '202_locations_country' => 'country_id',
            '202_locations_isp' => 'isp_id', '202_site_domains' => 'site_domain_id', '202_site_urls' => 'site_url_id',
            '202_tracking_c1' => 'c1_id',
        ];
        foreach ($named as $table => $id) {
            self::q("DELETE FROM $table WHERE $id BETWEEN " . self::NAMED . ' AND ' . self::GONE);
        }
    }

    private static function seed(): void
    {
        foreach ([[self::USER, 'My'], [self::OTHER, 'Their']] as [$user, $who]) {
            self::row('202_text_ads', ['text_ad_id' => $user, 'user_id' => $user, 'aff_campaign_id' => 1,
                'landing_page_id' => 0, 'text_ad_name' => "$who Ad", 'text_ad_headline' => 'h',
                'text_ad_description' => 'd', 'text_ad_display_url' => 'u', 'text_ad_time' => self::NOW]);
            self::row('202_landing_pages', ['landing_page_id' => $user, 'user_id' => $user, 'aff_campaign_id' => 1,
                'landing_page_nickname' => "$who Page", 'landing_page_url' => 'https://page.example/',
                'landing_page_time' => self::NOW]);
        }
        foreach ([self::NAMED => 'one word', self::TWIN => 'one word', self::WORDPRESS => 'WT word'] as $id => $word) {
            self::row('202_keywords', ['keyword_id' => $id, 'keyword' => $word]);
        }
        $named = self::NAMED;
        self::row('202_ips', ['ip_id' => $named, 'ip_address' => '198.51.100.7', 'location_id' => 0]);
        self::row('202_locations_country', ['country_id' => $named, 'country_code' => 'ZZ', 'country_name' => 'Here']);
        self::row('202_locations_isp', ['isp_id' => $named, 'isp_name' => 'Here ISP']);
        self::row('202_site_domains', ['site_domain_id' => $named, 'site_domain_host' => 'ref.example']);
        self::row('202_site_urls', ['site_url_id' => $named, 'site_domain_id' => $named, 'site_url_address' => '/']);
        self::row('202_tracking_c1', ['c1_id' => $named, 'c1' => 'red']);

        $mine = self::USER;
        // click => [campaign, page, cpc, payout, lead], [keyword, ad, place], out, referer, c1
        self::click(1, [1, $mine, 0.1, 10, 1], [$named, $mine, $named], 1, $named, $named);
        self::click(2, [2, $mine, 0.25, 4, 1], [$named, $mine, $named], 0, $named, 0);
        self::click(3, [1, self::OTHER, 0.5, 3, 0], [self::TWIN, self::OTHER, 0], 1, 0, $named);
        self::click(4, [1, 0, 0.01, 3, 0], [0, 0, 0], 1, 0, 0);
        self::click(5, [1, 0, 0.02, 7, 1], [self::GONE, 991719, self::GONE], 1, self::GONE, 0);
        // No rows beside the click's own; and one with no 202_clicks_record.
        self::click(6, [1, 0, 0.04, 3, 0], null, null, null, 0);
        self::click(7, [1, $mine, 0.3, 3, 0], [self::WORDPRESS, 0, 0], null, 0, 0);
        // Clicked again: its earlier visit is not counted.
        self::visit(8, self::USER, [2, 0, 0.9, 50, 1], self::NOW - 300);
        self::click(8, [1, $mine, 0.25, 3, 0], [$named, $mine, $named], 1, $named, 0);
        LatestVisit::refresh(new Connection(self::$db), self::CLICK + 8);
        // Another account's click, and one from before the window.
        self::click(9, [1, $mine, 0.7, 9, 1], [$named, $mine, $named], 1, $named, $named, self::OTHER);
        self::click(10, [1, $mine, 0.7, 9, 1], [$named, $mine, $named], 1, $named, $named, at: self::NOW - 7200);
    }

    /**
     * @param array{int, int, float, int, int} $click campaign, landing page, cpc, payout, lead
     * @param array{int, int, int}|null $names keyword, text ad, and one id for the address, country and carrier
     */
    private static function click(
        int $n,
        array $click,
        ?array $names,
        ?int $out,
        ?int $referer,
        int $c1,
        int $user = self::USER,
        int $at = self::NOW
    ): void {
        self::visit($n, $user, $click, $at);
        $id = self::CLICK + $n;
        if ($names !== null) {
            [$keyword, $ad, $place] = $names;
            self::row('202_clicks_advance', ['click_id' => $id, 'keyword_id' => $keyword, 'text_ad_id' => $ad,
                'ip_id' => $place, 'country_id' => $place, 'isp_id' => $place, 'region_id' => 0, 'city_id' => 0,
                'platform_id' => 0, 'browser_id' => 0, 'device_id' => 0]);
        }
        if ($out !== null) {
            self::row('202_clicks_record', ['click_id' => $id, 'click_id_public' => $id, 'click_out' => $out]);
        }
        if ($referer !== null) {
            self::row('202_clicks_site', ['click_id' => $id, 'click_referer_site_url_id' => $referer,
                'click_landing_site_url_id' => 0, 'click_outbound_site_url_id' => 0,
                'click_cloaking_site_url_id' => 0, 'click_redirect_site_url_id' => 0]);
        }
        if ($c1 !== 0) {
            self::row('202_clicks_tracking', ['click_id' => $id, 'c1_id' => $c1, 'c2_id' => 0, 'c3_id' => 0,
                'c4_id' => 0]);
        }
    }

    /** @param array{int, int, float, int, int} $click */
    private static function visit(int $n, int $user, array $click, int $at): void
    {
        [$campaign, $page, $cpc, $payout, $lead] = $click;
        self::row('202_clicks', ['click_id' => self::CLICK + $n, 'user_id' => $user, 'aff_campaign_id' => $campaign,
            'landing_page_id' => $page, 'ppc_account_id' => 0, 'click_cpc' => $cpc, 'click_payout' => $payout,
            'click_lead' => $lead, 'click_time' => $at]);
    }

    /** @return iterable<string, array{list<string>, list<list<string|null>>, 2?: int}> */
    public static function reports(): iterable
    {
        // name, clicks, click-throughs, leads, average cpc, income
        yield 'keywords, two of one name' => [['keywords', 'keyword_id', 'keyword'], [
            ['WT word', '1', null, '0', '$0.300000000', '$0.00'],
            ['[no keyword]', '1', '1', '0', '$0.010000000', '$0.00'],
            ['one word', '1', '1', '0', '$0.500000000', '$0.00'],
            ['one word', '3', '2', '2', '$0.200000000', '$14.00'],
        ], 6];
        yield 'the WordPress keywords' => [['wtkeywords', 'keyword_id', 'keyword'], [
            ['WT word', '1', null, '0', '$0.300000000', '$0.00'],
        ], 1];
        yield 'text ads, every click with none of the account\'s' => [['text_ads', 'text_ad_id', 'text_ad_name'], [
            ['My Ad', '3', '2', '2', '$0.200000000', '$14.00'],
            ['[no text ad]', '5', '3', '1', '$0.174000000', '$7.00'],
        ], 8];
        yield 'referers' => [['referers', 'site_domain_id', 'referer'], [
            ['[no referer]', '0', null, null, '$', '$0.00'],
            ['ref.example', '3', '2', '2', '$0.200000000', '$14.00'],
        ], 3];
        yield 'addresses' => [['ips', 'ip_id', 'ip_address'], [
            [null, '3', '2', '0', '$0.270000000', '$0.00'],
            ['198.51.100.7', '3', '2', '2', '$0.200000000', '$14.00'],
        ], 6];
        yield 'countries' => [['locations_country', 'country_id', 'country_name'], [
            [null, '3', '2', '0', '$0.270000000', '$0.00'],
            ['Here', '3', '2', '2', '$0.200000000', '$14.00'],
        ], 6];
        yield 'carriers, one of them gone' => [['locations_isp', 'isp_id', 'isp_name'], [
            [null, '3', '2', '0', '$0.270000000', '$0.00'],
            ['Here ISP', '3', '2', '2', '$0.200000000', '$14.00'],
        ], 6];
        yield 'landing pages, one not the account\'s' => [['landing_pages', 'landing_page_id', 'landing_page'], [
            ['My Page', '4', '2', '2', '$0.225000000', '$14.00'],
            ['[direct link]', '3', '2', '1', '$0.023333333', '$7.00'],
            ['[direct link]', '3', '2', '1', '$0.023333333', '$7.00'],
        ], 10];
        yield 'one campaign\'s' => [['keywords', 'keyword_id', 'keyword', '1'], [
            ['WT word', '1', null, '0', '$0.300000000', '$0.00'],
            ['[no keyword]', '1', '1', '0', '$0.010000000', '$0.00'],
            ['one word', '1', '1', '0', '$0.500000000', '$0.00'],
            ['one word', '2', '2', '1', '$0.175000000', '$10.00'],
        ], 5];
        yield 'one c1\'s' => [['keywords', 'keyword_id', 'keyword', '', 'red'], [
            ['one word', '1', '1', '0', '$0.500000000', '$0.00'],
            ['one word', '1', '1', '1', '$0.100000000', '$10.00'],
        ], 2];
    }

    /**
     * @dataProvider reports
     * @param list<string> $report type, id column, name column, then the campaign and c1 filtered by
     * @param list<list<string|null>> $rows
     */
    public function testEveryRowsFiguresAreReadInOneStatement(array $report, array $rows, int $total): void
    {
        self::requireScratch();
        [$type, $id, $name] = $report;
        $window = [(string) self::USER, (string) (self::NOW - 3600), (string) (self::NOW + 3600)];
        $args = [$type, $id, $name, ...$window, ...array_slice($report, 3)];
        $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr '
            . escapeshellarg(__DIR__ . '/fixtures/legacy-report-runner.php') . ' '
            . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1');
        $answer = json_decode($out, true);
        self::assertIsArray($answer, $out);
        self::assertArrayNotHasKey('error', $answer, $out);

        $listed = array_values(array_filter($answer, static fn (mixed $v): bool => is_array($v) && array_is_list($v)));
        $found = array_map(static fn (array $r): array => [$r[$name], $r['clicks'], $r['click_throughs'], $r['leads'],
            $r['avg_cpc'], $r['income']], $listed[0] ?? []);
        sort($found);
        self::assertSame($rows, $found, $out);
        self::assertSame($total, $answer['totals']['clicks'] ?? null, $out);
        self::assertSame(2, $answer['selects'] ?? null, 'the rows, and their figures');
    }
}
