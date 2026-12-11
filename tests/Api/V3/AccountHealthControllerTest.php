<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\AccountHealthController;
use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use Prosper202\AccountHealth\ExportReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeMysqliConnection;

/**
 * POST /reports/account-health refuses what it cannot read, naming the
 * field, before it reads anything (CLAUDE.md #4): an id coerced from "3" or
 * a window dropped would judge the waste on some other traffic source's
 * sales, or on none, and read as an answer.
 */
final class AccountHealthControllerTest extends TestCase
{
    private const string EXPORT = "Keyword report\n\"November 1, 2026 - November 30, 2026\"\nCampaign,Ad group,Keyword,Clicks,Cost (EUR),Conversions\nRoof,Leak,[roof leak],10,50.00,4\n";

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function refusals(): iterable
    {
        yield 'no export' => [[], 'export', 'Required'];
        yield 'export not text' => [['export' => ['a']], 'export', 'must be text'];
        yield 'export too long' => [['export' => str_repeat('a', AccountHealthController::MAX_EXPORT_BYTES + 1)], 'export', 'at most 4194304 bytes'];
        yield 'export not UTF-8' => [['export' => "Campaign,Cost\n\xff,1\n"], 'export', 'is not UTF-8'];
        yield 'export empty' => [['export' => ''], 'export', ''];
        yield 'export with no header' => [['export' => "just some words\nand more\n"], 'export', ''];
        yield 'source as a string' => [['export' => self::EXPORT, 'ppc_network_id' => '3'], 'ppc_network_id', 'a whole number'];
        yield 'source as a float' => [['export' => self::EXPORT, 'ppc_network_id' => 3.0], 'ppc_network_id', 'a whole number'];
        yield 'source zero' => [['export' => self::EXPORT, 'ppc_network_id' => 0], 'ppc_network_id', 'from 1 to 16777215'];
        yield 'source too large' => [['export' => self::EXPORT, 'ppc_network_id' => 16777216], 'ppc_network_id', 'from 1 to 16777215'];
        yield 'source as true' => [['export' => self::EXPORT, 'ppc_network_id' => true], 'ppc_network_id', 'a whole number'];
        yield 'account without a source' => [['export' => self::EXPORT, 'ppc_account_id' => 9], 'ppc_account_id', 'needs ppc_network_id'];
        yield 'account as a string' => [['export' => self::EXPORT, 'ppc_network_id' => 3, 'ppc_account_id' => '9'], 'ppc_account_id', 'a whole number'];
        yield 'dates without a source' => [['export' => self::EXPORT, 'time_from' => '2026-11-01'], 'time_from', 'applies with ppc_network_id only'];
        yield 'period without a source' => [['export' => self::EXPORT, 'period' => 'last30'], 'period', 'applies with ppc_network_id only'];
        yield 'empty date' => [['export' => self::EXPORT, 'ppc_network_id' => 3, 'time_to' => ''], 'time_to', 'YYYY-MM-DD'];
        yield 'date as a number' => [['export' => self::EXPORT, 'ppc_network_id' => 3, 'time_from' => 20261101], 'time_from', 'YYYY-MM-DD'];
        yield 'unknown key' => [['export' => self::EXPORT, 'traffic_source' => 3], 'traffic_source', ''];
        yield 'source with no conversions column' => [['export' => "Keyword report\nCampaign,Keyword,Cost\nRoof,leak,5\n", 'ppc_network_id' => 3], 'export', 'no Conversions column'];
        yield 'source with no clicks column' => [['export' => "Keyword report\nCampaign,Keyword,Cost,Conversions\nRoof,leak,5,1\n", 'ppc_network_id' => 3], 'export', 'no Clicks column'];
        yield 'source with no dates anywhere' => [['export' => "Keyword report\nCampaign,Keyword,Clicks,Cost,Conversions\nRoof,leak,2,5,1\n", 'ppc_network_id' => 3], 'time_from', 'names no date range'];
        yield 'mixed currencies across reports' => [
            ['export' => "Campaign,Cost (EUR)\nRoof,100\n\nCampaign,Cost (USD)\nSiding,100\n"],
            'export',
            'multiple currencies (EUR, USD)',
        ];
        yield 'conflicting currency declarations' => [
            ['export' => "Campaign,Cost (USD),Currency code\nRoof,100,EUR\n"],
            'export',
            'multiple currencies (USD, EUR)',
        ];
        yield 'invalid currency code' => [
            ['export' => "Campaign,Cost,Currency code\nRoof,100,euros\n"],
            'export',
            'invalid Currency code',
        ];
        yield 'cost and rate header currencies disagree' => [
            ['export' => "Campaign,Cost (CAD),Avg. CPC (EUR)\nRoof,100,1.25\n"],
            'export',
            'multiple currencies (CAD, EUR)',
        ];
        yield 'cost and rate header currencies disagree across reports' => [
            ['export' => "Campaign,Cost (CAD)\nRoof,100\n\nCampaign,Cost,Avg. CPC (EUR)\nSiding,50,1.25\n"],
            'export',
            'multiple currencies (CAD, EUR)',
        ];
        yield 'amounts name different currencies' => [
            ['export' => "Campaign,Cost\nRoof,EUR 100\nSiding,110 GBP\n"],
            'export',
            'multiple currencies (EUR, GBP)',
        ];
        yield 'a single amount names different currencies' => [
            ['export' => "Campaign,Cost\nRoof,EUR 100 GBP\n"],
            'export',
            'multiple currencies (EUR, GBP)',
        ];
        yield 'an amount uses an unsupported currency format' => [
            ['export' => "Campaign,Cost\nRoof,100 EUR 15\n"],
            'export',
            'invalid currency amount',
        ];
        foreach (['EUR 12.34.56', 'EUR 17 23', 'EUR 12€34', 'EUR 0.123.456', 'EUR 01.234,56'] as $amount) {
            yield "invalid grouping in $amount" => [
                ['export' => "Campaign\tCost\nRoof\t$amount\n"],
                'export',
                'invalid currency amount',
            ];
        }
        yield 'invalid amount with header currency' => [
            ['export' => "Campaign\tCost (EUR)\nRoof\t01.234,56\n"],
            'export',
            'invalid currency amount',
        ];
        yield 'invalid amount with row currency' => [
            ['export' => "Campaign\tCost\tCurrency code\nRoof\t01.234,56\tEUR\n"],
            'export',
            'invalid currency amount',
        ];
        yield 'a blank rate still declares a contradictory currency' => [
            ['export' => "Campaign,Cost (CAD),Avg. CPC (EUR)\nRoof,100,\n"],
            'export',
            'multiple currencies (CAD, EUR)',
        ];
        yield 'viewable CPM declares a contradictory currency' => [
            ['export' => "Campaign,Cost (CAD),Avg. viewable CPM (EUR)\nRoof,100,0.50\n"],
            'export',
            'multiple currencies (CAD, EUR)',
        ];
        yield 'value per conversion declares a contradictory currency' => [
            ['export' => "Campaign,Cost (CAD),Value / conv. (EUR)\nRoof,100,1.25\n"],
            'export',
            'multiple currencies (CAD, EUR)',
        ];
        yield 'a blank value per all conversions cell still declares currency' => [
            ['export' => "Campaign,Cost (CAD),Value / all conv. (by conv. time) (EUR)\nRoof,100,\n"],
            'export',
            'multiple currencies (CAD, EUR)',
        ];
        yield 'zone that is not one' => [['export' => self::EXPORT, 'ppc_network_id' => 3, 'export_time_zone' => '+05:30'], 'export_time_zone', 'a time zone name'];
        yield 'zone not as text' => [['export' => self::EXPORT, 'ppc_network_id' => 3, 'export_time_zone' => 5], 'export_time_zone', 'a time zone name'];
        yield 'zone without a source' => [['export' => self::EXPORT, 'export_time_zone' => 'America/New_York'], 'export_time_zone', 'applies with ppc_network_id only'];
        yield 'zone with a period' => [['export' => self::EXPORT, 'ppc_network_id' => 3, 'period' => 'last30', 'export_time_zone' => 'America/New_York'], 'export_time_zone', 'not to period'];
        yield 'export in two currencies' => [['export' => "Campaign report\nCampaign,Currency code,Clicks,Cost,Conversions\nRoof,USD,10,50.00,1\nGutters,EUR,10,40.00,1\n"], 'export', 'multiple currencies (USD, EUR)'];
        yield 'export over the row cap' => [['export' => "Campaign,Keyword,Cost\n" . str_repeat("Roof,leak,1\n", ExportReader::MAX_ROWS + 1)], 'export', 'more than 25,000 rows'];
    }

    /**
     * @dataProvider refusals
     * @param array<string, mixed> $payload
     */
    public function testRefusesNamingTheFieldBeforeAnyRead(array $payload, string $field, string $says): void
    {
        $db = new FakeMysqliConnection();
        try {
            (new AccountHealthController($db, 1))->check($payload);
            self::fail('accepted ' . substr((string) json_encode(array_keys($payload)), 0, 200));
        } catch (ValidationException $e) {
            $errors = $e->getFieldErrors();
            self::assertArrayHasKey($field, $errors, $e->getMessage());
            self::assertStringContainsString($says, $errors[$field]);
            self::assertSame(422, $e->getCode());
        }
        self::assertSame([], $db->preparedSql, 'a refused body reads nothing');
    }

    /** With no source and a currency in the export's headers, the check reads nothing from the database. */
    public function testAnExportAloneIsCheckedWithoutAnyRead(): void
    {
        $db = new FakeMysqliConnection();
        $answer = (new AccountHealthController($db, 1))->check(['export' => self::EXPORT])['data'];

        self::assertSame([], $db->preparedSql);
        self::assertSame('EUR', $answer['currency']);
        self::assertSame('export', $answer['currency_from']);
        self::assertNull($answer['tracked']);
        self::assertSame(['from' => '2026-11-01', 'to' => '2026-11-30', 'days' => 30], $answer['range']);
        self::assertSame(55, $answer['total']);
        self::assertSame(1, $answer['read']['keywords']);
        self::assertSame(50.0, $answer['totals']['cost']);
        self::assertIsString($answer['fix_list']);
        foreach ($answer['checks'] as $check) {
            self::assertContains($check['status'], ['pass', 'review', 'fix', 'not_checked', 'not_applicable'], $check['id']);
            self::assertContains($check['judged_on'], [null, 'google'], 'with no source named, a check reads Google\'s count or none');
            self::assertIsBool($check['threshold_is_rule_of_thumb']);
        }
    }

    public function testTheExportCurrencyColumnLabelsMoneyWithoutAnAccountLookup(): void
    {
        $db = new FakeMysqliConnection();
        $answer = (new AccountHealthController($db, 1))->check([
            'export' => "Campaign,Cost,Currency code\nRoof,100,eur\n",
        ])['data'];

        self::assertSame([], $db->preparedSql);
        self::assertSame('EUR', $answer['currency']);
        self::assertSame('export', $answer['currency_from']);
        self::assertSame(100.0, $answer['totals']['cost']);
    }

    public function testAnExportWithoutCurrencyUsesTheAccountCurrency(): void
    {
        $db = new FakeMysqliConnection();
        $db->whenQueryContainsReturnRows('SELECT user_account_currency', [['user_account_currency' => 'GBP']]);
        $answer = (new AccountHealthController($db, 1))->check([
            'export' => "Campaign,Cost\nRoof,100\n",
        ])['data'];

        self::assertCount(1, $db->preparedSql);
        self::assertSame('GBP', $answer['currency']);
        self::assertSame('account', $answer['currency_from']);
        self::assertSame(100.0, $answer['totals']['cost']);
    }

    /** @dataProvider rateAmounts */
    public function testAReportingRateHeaderCanIdentifyTheSpendCurrency(string $header, string $rate): void
    {
        $db = new FakeMysqliConnection();
        $answer = (new AccountHealthController($db, 1))->check([
            'export' => "Campaign,Cost,$header\nRoof,100,$rate\n",
        ])['data'];

        self::assertSame([], $db->preparedSql);
        self::assertSame('EUR', $answer['currency']);
        self::assertSame(100.0, $answer['totals']['cost']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function rateAmounts(): iterable
    {
        yield 'amount provided' => ['Avg. CPC (EUR)', '1.25'];
        yield 'amount omitted' => ['Avg. CPC (EUR)', ''];
        yield 'viewable CPM' => ['Avg. viewable CPM (EUR)', '0.50'];
        yield 'value per conversion' => ['Value / conv. (EUR)', '2.50'];
        yield 'all conversion value' => ['All conv. value (EUR)', '2.50'];
        yield 'cost per all conversions' => ['Cost / all conversions (EUR)', '0.50'];
        yield 'measurable cost' => ['Measurable cost (EUR)', '10'];
        yield 'value per all conversions' => ['Value / all conv. (EUR)', '0.77'];
        yield 'expanded value per all conversions' => ['Value / all conversions (EUR)', '0.77'];
        yield 'conversion value per click' => ['Conv. value / click (EUR)', '0.50'];
        yield 'all conversion value per click' => ['All conv. value / click (EUR)', '0.50'];
        yield 'conversion value by conversion time' => ['Conv. value (by conv. time) (EUR)', '0.50'];
        yield 'value per all conversions by conversion time' => ['Value / all conv. (by conv. time) (EUR)', '0.50'];
        yield 'cross-device conversion value' => ['Cross-device conv. value (EUR)', '10'];
    }

    public function testTheValueToCostRatioDoesNotDeclareCurrency(): void
    {
        $db = new FakeMysqliConnection();
        $answer = (new AccountHealthController($db, 1))->check([
            'export' => "Campaign,Cost (USD),Conv. value / cost (EUR)\nRoof,100,1.25\n",
        ])['data'];

        self::assertSame([], $db->preparedSql);
        self::assertSame('USD', $answer['currency']);
        self::assertSame(100.0, $answer['totals']['cost']);
    }

    public function testACurrencyPrefixPreservesTheSignOfAnAmount(): void
    {
        $db = new FakeMysqliConnection();
        $answer = (new AccountHealthController($db, 1))->check([
            'export' => "Campaign,Cost\nRoof,EUR €100\nSiding,EUR -€25 EUR\n",
        ])['data'];

        self::assertSame([], $db->preparedSql);
        self::assertSame('EUR', $answer['currency']);
        self::assertSame(75.0, $answer['totals']['cost']);
    }

    public function testCodedAmountsSupportLocaleGroupingAndAccountingNegatives(): void
    {
        $db = new FakeMysqliConnection();
        $answer = (new AccountHealthController($db, 1))->check([
            'export' => "Campaign\tCost\nRoof\tEUR 1.234,50\nSiding\t(EUR 1 200,25)\n",
        ])['data'];

        self::assertSame([], $db->preparedSql);
        self::assertSame('EUR', $answer['currency']);
        self::assertSame(34.25, $answer['totals']['cost']);
    }

    public function testAZeroPrefixedDecimalIsNotTreatedAsThousandsGrouping(): void
    {
        $db = new FakeMysqliConnection();
        $answer = (new AccountHealthController($db, 1))->check([
            'export' => "Campaign,Cost\nRoof,EUR 0.123\n",
        ])['data'];

        self::assertSame('EUR', $answer['currency']);
        self::assertSame(0.12, $answer['totals']['cost']);
    }

    /** @dataProvider negativeAmounts */
    public function testDecoratedNegativesInTheSameReportReduceSpend(string $amount): void
    {
        $db = new FakeMysqliConnection();
        $answer = (new AccountHealthController($db, 1))->check([
            'export' => "Campaign,Cost\nRoof,EUR 100\nRoof,$amount\n",
        ])['data'];

        self::assertSame('EUR', $answer['currency']);
        self::assertSame(87.50, $answer['totals']['cost']);
    }

    /** @return iterable<string, array{string}> */
    public static function negativeAmounts(): iterable
    {
        yield 'symbol before sign' => ['€-12.50'];
        yield 'Unicode minus' => ['−12.50'];
    }

    public function testACampaignStartingWithTotalIsKeptButTheFooterIsSkipped(): void
    {
        $db = new FakeMysqliConnection();
        $answer = (new AccountHealthController($db, 1))->check([
            'export' => "Campaign,Cost (EUR)\nRoof,10\nTotal Home Spring,83\nTotal: Kitchen Renovations,17\n"
                . "Grand Total: Home Spring,13\nTotal: Campaigns,123\n",
        ])['data'];

        self::assertSame('EUR', $answer['currency']);
        self::assertSame(123.0, $answer['totals']['cost']);
        self::assertSame(4, $answer['read']['campaigns']);
    }

    public function testCampaignSubtotalLabelsAreRecognizedBeforeCurrencyIsRead(): void
    {
        $answer = (new AccountHealthController(new FakeMysqliConnection(), 1))->check([
            'export' => "Campaign status,Campaign,Campaign type,Campaign ID,Cost,Currency code\n"
                . "Enabled,Pine,Search,101,60,EUR\n"
                . "Enabled,Total: Campaigns,Search,102,23,EUR\n"
                . "Enabled,Total: Ads,Performance Max,103,17,EUR\n"
                . "--,Total: Campaigns,,--,100,GBP\n"
                . "Total: Search,--,Search,--,83,GBP\n"
                . "Total: Performance Max,--,Performance Max,--,17,GBP\n"
                . "Total: Search campaigns,,,,83,GBP\n"
                . "Total: Account,,,,100,GBP\n",
        ])['data'];

        self::assertSame('EUR', $answer['currency']);
        self::assertSame(100.0, $answer['totals']['cost']);
        self::assertSame(3, $answer['read']['campaigns']);
    }

    public function testAnExplicitSubtotalStatusTakesPriorityOverTheCampaignColumn(): void
    {
        $answer = (new AccountHealthController(new FakeMysqliConnection(), 1))->check([
            'export' => "Campaign,Campaign status,Campaign type,Cost,Currency code\n"
                . "Pine,Enabled,Search,51,EUR\n"
                . "Total: Search campaigns,Total: Search campaigns,Search,51,CHF\n",
        ])['data'];

        self::assertSame('EUR', $answer['currency']);
        self::assertSame(51.0, $answer['totals']['cost']);
        self::assertSame(1, $answer['read']['campaigns']);
    }

    public function testOtherSearchTermsSubtotalIsNotAnIndividualSearchTerm(): void
    {
        $export = \Prosper202\AccountHealth\ExportReader::read(
            "Search term,Campaign,Ad group,Clicks,Cost,Currency code\n"
            . "patio umbrella,Maple,Patio,12,23,EUR\n"
            . "Total: Other search terms,Maple,Patio,5,7,EUR\n"
            . "Total: Search terms,,,17,30,EUR\n"
            . "Total: Other search terms,,,11,17,GBP\n"
            . "Total: Account,,,28,47,GBP\n"
        );

        self::assertSame(['EUR'], $export->currencies);
        self::assertSame(['totals row' => 3], $export->skipped);
        self::assertCount(2, $export->terms);
    }

    public function testOnlyTheCurrentReportMaySupplyItsTotalsLabels(): void
    {
        $answer = (new AccountHealthController(new FakeMysqliConnection(), 1))->check([
            'export' => "Avg. CPC,Campaign,Campaign type,Cost (EUR)\n"
                . ",Oak,Search,61\n"
                . ",Total: Ads,Search,15\n"
                . ",Total: Other search terms,Search,10\n"
                . ",Total: Search campaigns,Search,14\n"
                . ",Total: All enabled campaigns in your current view,,100\n"
                . ",Total: All but removed campaigns in your current view,,100\n"
                . ",Total: Account,,100\n"
                . ",Total: Search campaigns,Search,100\n",
        ])['data'];

        self::assertSame('EUR', $answer['currency']);
        self::assertSame(100.0, $answer['totals']['cost']);
    }

    public function testTypeSubtotalDoesNotDiscardCampaignsWithTheSameNameAndBiddingSettings(): void
    {
        $answer = (new AccountHealthController(new FakeMysqliConnection(), 1))->check([
            'export' => "Campaign,Campaign type,Bid strategy type,Budget,Cost (EUR)\n"
                . "Oak,Search,Manual CPC,10,61\nTotal: Search,Search,Manual CPC,12,39\n"
                . "Total: Campaigns,,,,100\nTotal: Search,Search,,,100\n",
        ])['data'];

        self::assertSame(100.0, $answer['totals']['cost']);
        self::assertSame(2, $answer['read']['campaigns']);
    }

    public function testAnAdHeadlineDistinguishesDetailFromAnAccountTotal(): void
    {
        $export = \Prosper202\AccountHealth\ExportReader::read(
            "Campaign,Headline 3,Cost,Currency code\nJade,Brass Lighting,48,EUR\n"
            . "Total: Account,Patio Lighting,12,EUR\nTotal: Ads,,60,GBP\nTotal: Account,,60,GBP\n"
        );

        self::assertCount(2, $export->ads);
        self::assertSame(['totals row' => 2], $export->skipped);
        self::assertSame(['EUR'], $export->currencies);
    }

    /** @dataProvider campaignSummaryLayouts */
    public function testSparseTypeLabelsReconcileAllTheTotals(string $export, float $cost, int $campaigns): void
    {
        $answer = (new AccountHealthController(new FakeMysqliConnection(), 1))->check(['export' => $export])['data'];
        self::assertSame($cost, $answer['totals']['cost']);
        self::assertSame($campaigns, $answer['read']['campaigns']);
    }

    /** @return iterable<string, array{string, float, int}> */
    public static function campaignSummaryLayouts(): iterable
    {
        yield 'subtotals before the account total' => [
            "Campaign,Campaign type,Cost (EUR)\nOak,Search,73\nPine,Shopping,24\n"
            . "Total: Search campaigns,Search,73\nTotal: Shopping campaigns,Shopping,24\nTotal: Account,,97\n",
            97.0,
            2,
        ];
        yield 'detail after the account total' => [
            "Campaign,Campaign type,Cost (EUR)\nOak,Search,61\nTotal: Account,,87\n"
            . "Total: Search campaigns,Search,26\n",
            87.0,
            2,
        ];
        yield 'zero-spend subtotal identified by clicks and conversions' => [
            "Campaign,Campaign type,Cost (EUR),Clicks,Conversions\nOak,Search,0,6,2\nPine,Shopping,26,9,3\n"
            . "Total: Search campaigns,Search,0,6,2\nTotal: Account,,26,15,5\n",
            26.0,
            2,
        ];
    }

    public function testEqualNetSpendDoesNotResolveAmbiguousSignedSubtotals(): void
    {
        $this->expectException(ValidationException::class);
        (new AccountHealthController(new FakeMysqliConnection(), 1))->check([
            'export' => "Campaign,Campaign type,Cost (EUR)\nOak,Search,31\nPine,Shopping,(31)\n"
                . "Total: Search campaigns,Search,31\nTotal: Shopping campaigns,Shopping,(31)\nTotal: Account,,0\n",
        ]);
    }

    public function testAnOverallTotalInAnotherCurrencyCannotProveAnAmbiguousCampaign(): void
    {
        $this->expectException(ValidationException::class);
        (new AccountHealthController(new FakeMysqliConnection(), 1))->check([
            'export' => "Campaign,Campaign type,Cost\nOak,Search,EUR 41\n"
                . "Total: Search campaigns,Search,EUR 17\nTotal: Account,,GBP 58\n",
        ]);
    }

    public function testCurrentViewFooterTakesPrecedenceOverTheAccountTotal(): void
    {
        foreach ([false, true] as $subtotalFirst) {
            $subtotal = "Total: Search campaigns,Search,44,6,3\n";
            $totals = "Total: All enabled campaigns in your current view,,44,6,3\nTotal: Account,,88,12,6\n";
            $answer = (new AccountHealthController(new FakeMysqliConnection(), 1))->check([
                'export' => "Campaign,Campaign type,Cost (EUR),Clicks,Conversions\nOak,Search,44,6,3\n"
                    . ($subtotalFirst ? $subtotal . $totals : $totals . $subtotal),
            ])['data'];

            self::assertSame(44.0, $answer['totals']['cost']);
            self::assertSame(1, $answer['read']['campaigns']);
        }
    }

    public function testValueOnlyCampaignRowsAreIncludedInTheValueBiddingCheck(): void
    {
        foreach (
            [
            "Campaign,Campaign type,Bid strategy type,Cost (EUR),Clicks,Conversions,Conv. value\n"
                . "Oak,Search,Manual CPC,48,2,2,12\nPine,Search,Target ROAS,,,,3\n"
                . "Total: Search campaigns,Search,,19,7,1,3\nTotal: Campaigns,,,48,2,2,15\n",
            "Campaign,Campaign type,Cost (EUR),Clicks,Conversions,Conv. value\n"
                . "Oak,Search,48,2,2,12\nTotal: Search campaigns,Search,,,,3\nTotal: Campaigns,,48,2,2,15\n"
                . "\nCampaign,Bid strategy type\nTotal: Search campaigns,Target ROAS\n",
            ] as $export
        ) {
            $answer = (new AccountHealthController(new FakeMysqliConnection(), 1))->check(['export' => $export])['data'];
            $checks = array_column($answer['checks'], 'status', 'id');
            self::assertSame('pass', $checks['value']);
        }
    }

    public function testCurrencyDoesNotTurnAnIndistinguishableZeroRowIntoATotal(): void
    {
        $this->expectException(ValidationException::class);
        (new AccountHealthController(new FakeMysqliConnection(), 1))->check([
            'export' => "Campaign,Campaign type,Cost,Currency code\nOak,Search,48,EUR\n"
                . "Total: Search campaigns,Search,0,CHF\nTotal: Account,,48,EUR\n",
        ]);
    }

    public function testValueAndCampaignPerformanceSurviveEitherReportOrder(): void
    {
        $reports = [
            "Campaign,Bid strategy type,Conv. value (EUR)\nPine,Target ROAS,5\nPine,Target ROAS,8\n",
            "Campaign,Cost (EUR),Clicks,Conversions\nPine,73,19,8\nOak,29,8,2\n",
        ];
        $selectedReports = [
            "Campaign,Campaign type,Bid strategy type,Conv. value (EUR)\n"
                . "Oak,Search,,9\nTotal: Search campaigns,Search,Target ROAS,13\nTotal: Campaigns,,,22\n",
            "Campaign,Campaign ID,Cost (EUR),Clicks,Conversions\n"
                . "Oak,110,29,8,2\nTotal: Search campaigns,111,73,19,8\n",
        ];
        $overlappingReports = [
            "Campaign,Bid strategy type,Conv. value (EUR),Clicks\nPine,Target ROAS,13,19\n",
            "Campaign,Cost (EUR),Clicks,Conversions\nPine,60,15,6\nPine,13,4,2\nOak,29,8,2\n",
        ];
        $overlappingSelectedReports = [
            "Campaign,Campaign type,Bid strategy type,Conv. value (EUR),Clicks\n"
                . "Oak,Search,,9,8\nTotal: Search campaigns,Search,Target ROAS,13,19\nTotal: Selected campaigns,,,22,27\n",
            $selectedReports[1],
        ];
        $cases = [
            ['Pine', $reports],
            ['Total: Search campaigns', $selectedReports],
            ['Pine', $overlappingReports],
            ['Total: Search campaigns', $overlappingSelectedReports],
        ];
        foreach ($cases as [$name, [$first, $second]]) {
            foreach ([$first . "\n" . $second, $second . "\n" . $first] as $export) {
                $campaigns = array_column(ExportReader::read($export)->campaigns, null, 'name');
                self::assertSame(13.0, $campaigns[$name]->value);
                self::assertSame(19.0, $campaigns[$name]->clicks);
                $answer = (new AccountHealthController(new FakeMysqliConnection(), 1))->check(['export' => $export])['data'];
                self::assertSame(102.0, $answer['totals']['cost']);
                self::assertSame(10.0, $answer['totals']['conversions']);
                self::assertSame('pass', array_column($answer['checks'], 'status', 'id')['value']);
            }
        }
    }

    public function testKeywordFallbackSuppliesSpendAndConversionsWhenNeitherIsReported(): void
    {
        $keywords = "Campaign,Ad group,Keyword,Clicks,Cost (EUR),Conversions\nPine,Trees,pine,19,43,3\n";
        foreach (
            [
            ["Campaign,Bid strategy type,Clicks,Conv. value (EUR)\nPine,Target ROAS,19,13\n", 43.0, 3.0, 'keywords'],
            ["Campaign,Clicks,Cost (EUR),Conversions\nPine,19,0,0\n", 0.0, 0.0, 'campaigns'],
            ["Campaign,Clicks,Conversions\nPine,19,0\n", null, 0.0, 'keywords'],
            ["Campaign,Clicks,Cost (EUR)\nPine,19,0\n", 0.0, null, 'campaigns'],
            ] as [$campaign, $cost, $conversions, $source]
        ) {
            foreach ([$campaign . "\n" . $keywords, $keywords . "\n" . $campaign] as $export) {
                $report = ExportReader::read($export);
                self::assertSame($cost, is_finite($report->campaigns[0]->cost) ? $report->campaigns[0]->cost : null);
                self::assertSame($conversions, is_finite($report->campaigns[0]->conv) ? $report->campaigns[0]->conv : null);
                self::assertSame($source, $report->costFrom);
            }
        }
    }

    public function testRepeatedCampaignReportsDoNotDoubleCountOverlappingMetrics(): void
    {
        $export = "Campaign,Cost (EUR),Clicks,Conversions,Conv. value\nPine,73,19,8,13\n"
            . "\nCampaign,Cost (EUR),Clicks,Conversions,Conv. value\nPine,73,19,8,13\n";
        $report = ExportReader::read($export);
        self::assertSame(73.0, $report->cost);
        self::assertSame(8.0, $report->conv);
        self::assertSame(19.0, $report->campaigns[0]->clicks);
        self::assertSame(13.0, $report->campaigns[0]->value);
    }

    public function testIncompleteCampaignTotalsRequireMatchingKeywordCoverage(): void
    {
        $header = "Campaign,Cost (EUR),Clicks,Conversions\nWillow Tables,18,6,2\n";
        $keywords = "Campaign,Ad group,Keyword,Cost (EUR),Clicks,Conversions\n"
            . "Juniper Lamps,Desk lamps,task lamp,47,20,3\nJuniper Lamps,Floor lamps,reading lamp,35,11,2\n";
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);

        foreach (
            [
            ["Juniper Lamps,,31,5\n", ['cost' => 100.0, 'conversions' => 7.0, 'cost_per_conversion' => 14.29]],
            ["Juniper Lamps,82,31,\n", ['cost' => 100.0, 'conversions' => 7.0, 'cost_per_conversion' => 14.29]],
            ["Juniper Lamps,82,31,0\n", ['cost' => 100.0, 'conversions' => 2.0, 'cost_per_conversion' => 50.0]],
            ] as [$row, $expected]
        ) {
            $campaigns = $header . $row;
            foreach ([$campaigns . "\n" . $keywords, $keywords . "\n" . $campaigns] as $export) {
                $answer = $controller->check(['export' => $export])['data'];
                self::assertEquals($expected, array_intersect_key($answer['totals'], $expected));
            }
        }

        $missingConversions = $header . "Juniper Lamps,82,31,\n";
        $wrongCoverage = str_replace(',35,11,2', ',35,9,2', $keywords);
        foreach ([$missingConversions, $missingConversions . "\n" . $wrongCoverage] as $export) {
            $answer = $controller->check(['export' => $export])['data'];
            self::assertSame(100.0, $answer['totals']['cost']);
            self::assertNull($answer['totals']['conversions']);
            self::assertNull($answer['totals']['cost_per_conversion']);
            self::assertSame('not_checked', array_column($answer['checks'], 'status', 'id')['conv-any']);
        }
        $answer = $controller->check(['export' => $header . "Juniper Lamps,,31,5\n"])['data'];
        self::assertNull($answer['totals']['cost']);
        self::assertSame(7.0, $answer['totals']['conversions']);
        self::assertNull($answer['totals']['cost_per_conversion']);
    }

    /** @dataProvider incompleteCampaignReports */
    public function testCampaignTotalsPreserveMissingMetrics(string $campaigns, string $detail, array $expected): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach ([$campaigns . "\n" . $detail, $detail . "\n" . $campaigns] as $export) {
            $totals = $controller->check(['export' => $export])['data']['totals'];
            self::assertSame($expected, [$totals['cost'], $totals['conversions'], $totals['cost_per_conversion']]);
        }
    }

    public function testKeywordFallbackMustMatchTheCampaignSpendReport(): void
    {
        $activity = "Campaign,Impr.,Clicks\nMaple,70,20\n";
        $spend = "Campaign,Impr.,Clicks,Cost (EUR),Conversions\nMaple,400,100,100,\n";
        $keywords = "Campaign,Ad group,Keyword,Impr.,Clicks,Cost (EUR),Conversions\nMaple,Desks,oak desk,70,20,100,3\n";
        foreach ([[$activity, $spend, $keywords], [$spend, $activity, $keywords], [$keywords, $activity, $spend]] as $reports) {
            $totals = (new AccountHealthController(new FakeMysqliConnection(), 1))
                ->check(['export' => implode("\n", $reports)])['data']['totals'];
            self::assertSame(100.0, $totals['cost']);
            self::assertNull($totals['conversions']);
            self::assertNull($totals['cost_per_conversion']);
        }
    }

    public function testCampaignReportsWithDifferentDatesAreRejectedInEitherOrder(): void
    {
        $spend = "Campaign report\n\"November 1, 2026 - November 30, 2026\"\n"
            . "Campaign,Impr.,Clicks,Cost (EUR)\nMaple,600,100,100\n";
        $conversions = "Campaign report\n\"October 1, 2026 - October 31, 2026\"\n"
            . "Campaign,Impr.,Clicks,Conversions\nMaple,600,100,5\n";
        foreach ([$spend . "\n" . $conversions, $conversions . "\n" . $spend] as $export) {
            try {
                (new AccountHealthController(new FakeMysqliConnection(), 1))->check(['export' => $export]);
                self::fail('accepted campaign reports covering different dates');
            } catch (ValidationException $e) {
                self::assertStringContainsString('cover different dates', $e->getFieldErrors()['export'] ?? '');
            }
        }
        foreach (
            [
            $conversions,
            str_replace(["Campaign,Impr.,Clicks,Conversions", "Maple,600,100,5"], ["Impr.,Campaign,Clicks,Conversions", "600,Maple,100,5"], $conversions),
            str_replace(["Campaign,Impr.,Clicks,Conversions", "Maple,600,100,5"], ["Campaign status,Campaign,Clicks,Conversions", "Enabled,Maple,100,5"], $conversions),
            str_replace(["Campaign,Impr.,Clicks,Conversions", "Maple,600,100,5"], ["Impr.,Campaign  Name,Clicks,Conversions,Video played to 25%", "600,Maple,100,5,10%"], $conversions),
            str_replace(["Campaign,Impr.,Clicks,Conversions", "Maple,600,100,5"], ["Impr.\tCampaign\tClicks\tConversions", "600\tMaple\t100\t5"], $conversions),
            ] as $layout => $second
        ) {
            foreach ([$spend . $second, $second . $spend] as $order => $export) {
                try {
                    (new AccountHealthController(new FakeMysqliConnection(), 1))->check(['export' => $export]);
                    self::fail("accepted campaign reports without a blank separator (layout $layout, order $order)");
                } catch (ValidationException $e) {
                    self::assertStringContainsString('Separate pasted reports', $e->getFieldErrors()['export'] ?? '');
                }
            }
        }
    }

    public function testHeaderOnlyCampaignReportsWithNewLayoutsNeedASeparator(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        $spend = "Campaign,Impr.,Clicks,Cost (EUR)\nMaple,600,100,100\n";
        $layouts = [
            "Impr.,Campaign,Clicks,Conversions,Video played to 25%\n600,Maple,100,5,10%\n",
            "Impr.\tCampaign\tClicks\tConversions\n600\tMaple\t100\t5\n",
            "Impr.;Campaign;Clicks;Conversions;Video played to 25%\n600;Maple;100;5;10%\n",
        ];
        foreach ($layouts as $conversions) {
            foreach ([[$spend, $conversions], [$conversions, $spend]] as [$first, $second]) {
                try {
                    $controller->check(['export' => $first . $second]);
                    self::fail('accepted campaign reports without a blank separator');
                } catch (ValidationException $e) {
                    self::assertStringContainsString('Separate pasted reports', $e->getFieldErrors()['export'] ?? '');
                }

                $data = $controller->check(['export' => $first . "\n" . $second])['data'];
                self::assertSame(100.0, $data['totals']['cost']);
                self::assertSame(5.0, $data['totals']['conversions']);
                self::assertSame(20.0, $data['totals']['cost_per_conversion']);
            }
        }
    }

    public function testASecondSingleMetricReportCannotInheritTheFirstCurrency(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        $eur = "Campaign,Cost (EUR)\nMaple,100\n";
        $usd = "Campaign,Cost (USD)\nCedar,50\n";
        $usdTsv = "Campaign\tCost (USD)\nCedar\t50\n";
        $pairs = [[$eur, $usd], [$usd, $eur], [$eur, $usdTsv], [$usdTsv, $eur]];
        foreach (['', '--', 'N/A'] as $missing) {
            $pairs[] = [$eur, str_replace('Cedar,50', "Cedar,$missing\nBirch,50", $usd)];
            $pairs[] = [$usd, str_replace('Maple,100', "Maple,$missing\nLinden,100", $eur)];
            $pairs[] = [$eur, str_replace("Cedar\t50", "Cedar\t$missing\nBirch\t50", $usdTsv)];
        }
        $usdMultiline = "Campaign;Cost (USD)\n\"Cedar\nBirch\";50\n";
        $pairs[] = [$eur, $usdMultiline];
        $pairs[] = [$usdMultiline, $eur];
        foreach ($pairs as [$first, $second]) {
            foreach (['' => 'Separate pasted reports', "\n" => 'multiple currencies'] as $separator => $message) {
                try {
                    $controller->check(['export' => $first . $separator . $second]);
                    self::fail('accepted reports with different currencies');
                } catch (ValidationException $e) {
                    self::assertStringContainsString($message, $e->getFieldErrors()['export'] ?? '');
                }
            }
        }
    }

    public function testBlankLinesInsideQuotedFieldsAreNotReportSeparators(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        $eur = "Campaign,Cost (EUR)\nMaple,100\n";
        foreach (["\n\n", "\r\n\r\n", "\n ,;\t\n"] as $inside) {
            $usd = "Campaign;Cost (USD)\n\"Cedar" . $inside . "Birch\";50\n";
            $totals = $controller->check(['export' => $usd])['data']['totals'];
            self::assertSame(50.0, $totals['cost']);
            foreach ([[$eur, $usd], [$usd, $eur]] as [$first, $second]) {
                foreach (['' => 'Separate pasted reports', "\n" => 'multiple currencies'] as $separator => $message) {
                    try {
                        $controller->check(['export' => $first . $separator . $second]);
                        self::fail('accepted reports with different currencies');
                    } catch (ValidationException $e) {
                        self::assertStringContainsString($message, $e->getFieldErrors()['export'] ?? '');
                    }
                }
            }
        }
    }

    public function testReorderedCrlfHeadersRetainQuotedReportRows(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach (["\t", ';'] as $delimiter) {
            foreach (['Campaign', 'Campaign-Name'] as $dimension) {
                foreach (["\r\n\r\n", "\r\n ,;\t\r\n"] as $inside) {
                    $export = "Cost (EUR){$delimiter}{$dimension}\r\n"
                        . "117{$delimiter}\"Oak{$inside}West\"\r\n48{$delimiter}Cedar\r\n";
                    $report = $controller->check(['export' => $export])['data'];
                    self::assertSame(165.0, $report['totals']['cost']);
                    self::assertSame(2, $report['read']['campaigns']);
                }
            }
        }
    }

    public function testLiteralQuoteAfterAnInactiveDelimiterDoesNotHideAReportSeparator(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        $examples = [
            ["Campaign\tCost (EUR)", "Oak,\"West\t117", "Campaign\tCost (EUR)", "Cedar\t48"],
            ["Campaign,Cost (EUR)", "Oak;\"West,117", "Campaign,Cost (EUR)", "Cedar,48"],
            ["Campaign;Cost (EUR)", "Oak,\"West;117", "Campaign\tCost (EUR)", "Cedar\t48"],
        ];
        foreach (["\n", "\r\n"] as $newline) {
            foreach ($examples as [$firstHeader, $firstRow, $secondHeader, $secondRow]) {
                $export = implode($newline, [$firstHeader, $firstRow, '', $secondHeader, $secondRow]);
                $totals = $controller->check(['export' => $export])['data']['totals'];
                self::assertSame(165.0, $totals['cost']);
            }
        }
    }

    public function testNormalizedDimensionAliasesCannotHideAnAdjacentReport(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach (["\n", "\r\n"] as $ending) {
            $spend = implode($ending, ['Campaign,Cost (EUR)', 'Maple,117', '']);
            foreach (['Campaign / Name', 'Campaign: Name', 'Campaign–Name'] as $alias) {
                $conversions = implode($ending, ['Conversions;' . $alias, '5;Maple', '']);
                try {
                    $controller->check(['export' => $spend . $conversions]);
                    self::fail('accepted adjacent reports with a normalized header alias');
                } catch (ValidationException $e) {
                    self::assertStringContainsString('Separate pasted reports', $e->getFieldErrors()['export'] ?? '');
                }
                $totals = $controller->check(['export' => $spend . $ending . $conversions])['data']['totals'];
                self::assertSame(117.0, $totals['cost']);
                self::assertSame(5.0, $totals['conversions']);
            }
        }
    }

    public function testActiveRowMayOmitTrailingMetricsWithoutChangingDialect(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach ([["\n", true], ["\r\n", true], ["\n", false], ["\r\n", false]] as [$ending, $hasSpend]) {
            $cost = $hasSpend ? 186.0 : 69.0;
            $report = implode($ending, [
                "Campaign\tCost (EUR)\tConversions",
                $hasSpend ? "Campaign;Clicks;North\t117" : 'Campaign;Clicks;North',
                "Cedar;5;West\t48\t1",
                "Birch;\"Outlet\t21\t2",
            ]);
            $standalone = $controller->check(['export' => $report])['data'];
            self::assertSame($cost, $standalone['totals']['cost']);
            self::assertSame(3, $standalone['read']['campaigns']);
            $combined = $controller->check([
                'export' => $report . $ending . $ending . "Campaign\tCost (EUR)" . $ending . "Maple\t14",
            ])['data'];
            self::assertSame($cost + 14.0, $combined['totals']['cost']);
            self::assertSame(4, $combined['read']['campaigns']);
        }
    }

    public function testActiveDataWithForeignHeaderAliasesKeepsItsDelimiter(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach (["\n", "\r\n"] as $newline) {
            $export = implode($newline, [
                "Campaign\tCost (EUR)",
                "Campaign;Clicks;North\t117",
                "Cedar;\"West\t48",
                '',
                "Campaign\tCost (EUR)",
                "Birch\t21",
            ]);
            $report = $controller->check(['export' => $export])['data'];
            self::assertSame(186.0, $report['totals']['cost']);
            self::assertSame(3, $report['read']['campaigns']);
        }
    }

    public function testAdjacentReportCanStartWithAnEmptyMetricOrAShorterHeader(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach (["\n", "\r\n"] as $ending) {
            $pairs = [
                [
                    ['Campaign,Cost (EUR)', 'Maple,117'],
                    ['Campaign–Name;Cost (USD)', 'Pine', 'Cedar;48'],
                    'multiple currencies',
                ],
                [
                    ['Campaign,Ad group,Headline 1,Headline 2,Cost (EUR)', 'Maple,Office,Work better,Shop desks,117'],
                    ['Campaign / Name,Ad group,Headline 1,Cost (USD)', 'Cedar,Home,Find your new desk,48'],
                    'multiple currencies',
                ],
                [
                    ['Campaign,Ad group,Headline 1,Headline 2,Cost (EUR)', 'Maple,Office,Work better,Shop desks,117'],
                    ['Campaign / Name,Ad group,Headline 1,Conv. value (USD)', 'Cedar,Home,Find your new desk,48'],
                    'multiple currencies',
                ],
                [
                    ['Campaign,Cost (EUR)', 'Maple,117'],
                    ['Campaign;Cost (USD)', 'Pine', 'Ash', 'Birch', 'Spruce', 'Fir', 'Elm', 'Linden', 'Oak', 'Cedar;48'],
                    'multiple currencies',
                ],
                [
                    ['Campaign,Cost (EUR)', 'Maple,117'],
                    ["Campaign\tConversions", 'Pine', "Maple\t5"],
                    null,
                ],
                [
                    ['Campaign,Cost (EUR)', 'Maple,117'],
                    ["Campaign\tConversions", 'Pine', 'Cedar', 'Birch', 'Oak', 'Ash', 'Willow', 'Spruce', 'Elm', "Maple\t5"],
                    null,
                ],
            ];
            foreach ($pairs as [$first, $second, $separatedError]) {
                $base = implode($ending, [...$first, '']);
                $other = implode($ending, $second);
                foreach (['' => 'Separate pasted reports', $ending => $separatedError] as $separator => $expectedError) {
                    try {
                        $result = $controller->check(['export' => $base . $separator . $other])['data'];
                        self::assertNull($expectedError, 'accepted an invalid pair of reports');
                        self::assertSame(5.0, $result['totals']['conversions']);
                    } catch (ValidationException $e) {
                        self::assertNotNull($expectedError);
                        self::assertStringContainsString($expectedError, $e->getFieldErrors()['export'] ?? '');
                    }
                }
            }
        }
    }

    public function testOtherMoneyHeadersCanCorroborateAnAdjacentReport(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach (["\n", "\r\n"] as $ending) {
            $first = implode($ending, [
                'Campaign,Ad group,Headline 1,Headline 2,Cost (EUR)',
                'Maple,Office,Work better,Shop desks,117',
                '',
            ]);
            foreach (['Avg. CPC', 'Budget', 'Target CPA'] as $metric) {
                $second = implode($ending, ["Campaign / Name,Conversions,$metric (USD)", 'Cedar,5,6']);
                foreach (['' => 'Separate pasted reports', $ending => 'multiple currencies'] as $separator => $error) {
                    try {
                        $controller->check(['export' => $first . $separator . $second]);
                        self::fail('accepted an invalid mixed-currency pair');
                    } catch (ValidationException $e) {
                        self::assertStringContainsString($error, $e->getFieldErrors()['export'] ?? '');
                    }
                }
                $compatible = $controller->check([
                    'export' => $first . $ending . str_replace('(USD)', '(EUR)', $second),
                ])['data'];
                self::assertSame(5.0, $compatible['totals']['conversions']);
            }
        }
    }

    public function testAThirdCampaignReportCannotHideTheSecondReportsCurrency(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach ([["\n", ','], ["\n", ';'], ["\r\n", ','], ["\r\n", ';']] as [$ending, $middleDelimiter]) {
            $blocks = [
                implode($ending, ['Campaign,Campaign type,Campaign status,Cost (EUR)', 'Maple,Search,Enabled,117']),
                implode($ending, [
                    implode($middleDelimiter, ['Campaign / Name', 'Campaign type', 'Conv. value (USD)']),
                    'Ash',
                    implode($middleDelimiter, ['Willow', 'Search', '']),
                    implode($middleDelimiter, [$middleDelimiter === ';' ? 'Cedar, West' : 'Cedar', 'Search', '48']),
                ]),
                implode($ending, ['Campaign / Name,Campaign status,Clicks', 'Pine', 'Birch,Enabled,', 'Oak,Enabled,9']),
            ];
            foreach ([$ending => 'Separate pasted reports', $ending . $ending => 'multiple currencies'] as $separator => $error) {
                try {
                    $controller->check(['export' => implode($separator, $blocks)]);
                    self::fail('accepted a mixed-currency paste of three reports');
                } catch (ValidationException $e) {
                    self::assertStringContainsString($error, $e->getFieldErrors()['export'] ?? '');
                }
            }
        }
    }

    public function testAdjacentCurrencyReportsNeedASeparatorWhenBothLayoutsFit(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        $pairs = [
            [
                ['Campaign,Campaign type,Campaign status,Bid strategy type,Cost (EUR)', 'Maple,Search,Enabled,Target ROAS,117'],
                ['Campaign,Conv. value,Currency code,Clicks', 'Maple,48,USD,9'],
            ],
            [
                ['Campaign,Cost (EUR),Campaign status', 'Maple,117,Enabled'],
                ['Campaign;Campaign type;Conv. value (USD)', 'Spring, 2026, US;Search;48'],
            ],
            [
                ['Campaign,Campaign type,Campaign status,Bid strategy type,Cost,Currency code',
                    'Maple,Search,Enabled,Target ROAS,117,EUR'],
                ['Campaign,Conv. value,Currency code,Clicks', 'Maple,48,TRY,9'],
            ],
            [
                ['Campaign,Campaign type,Campaign status,Bid strategy type,Cost,Currency code',
                    'Maple,Search,Enabled,Target ROAS,117,EUR'],
                ['Campaign,Conv. value,Currency code,Clicks', 'Maple,48,USD,9'],
            ],
        ];
        foreach (["\n", "\r\n"] as $newline) {
            foreach ($pairs as [$spend, $value]) {
                $first = implode($newline, $spend);
                $second = implode($newline, $value);
                foreach ([1 => 'Separate pasted reports', 2 => 'multiple currencies'] as $lines => $message) {
                    try {
                        $controller->check(['export' => $first . str_repeat($newline, $lines) . $second]);
                        self::fail('accepted a paste that could drop the second report and its currency');
                    } catch (ValidationException $e) {
                        self::assertStringContainsString($message, $e->getFieldErrors()['export'] ?? '');
                    }
                }
                $compatible = $controller->check([
                    'export' => $first . $newline . $newline . str_replace(['USD', 'TRY'], 'EUR', $second),
                ])['data'];
                self::assertSame(2, $compatible['read']['reports']);
                self::assertSame(117.0, $compatible['totals']['cost']);
            }
        }
    }

    public function testASettingsOnlyReportCannotHideThePrecedingReportsCurrency(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach (["\n", "\r\n"] as $newline) {
            $settings = [
                ['Campaign,Campaign status', 'Maple,Enabled'],
                ['Campaign,Status', 'Maple,Enabled'],
                ['Campaign,Campaign type', 'Maple,Search'],
                ['Campaign,Status,Currency code', 'Maple,Enabled,USD'],
                ['Campaign,Campaign status,Daily budget,Currency code', 'Maple,Enabled,37,EUR'],
                ['Campaign,Status,Budget,Currency', 'Maple,Enabled,8,USD'],
            ];
            foreach ($settings as $lastReport) {
                $blocks = [
                    implode($newline, [
                        'Campaign,Campaign type,Campaign status,Bid strategy type,Cost,Currency code',
                        'Maple,Search,Enabled,Target ROAS,117,EUR',
                    ]),
                    implode($newline, ['Campaign,Conv. value,Currency code,Clicks', 'Maple,48,USD,9']),
                    implode($newline, $lastReport),
                ];
                foreach ([1 => 'Separate pasted reports', 2 => 'multiple currencies'] as $lines => $message) {
                    try {
                        $controller->check(['export' => implode(str_repeat($newline, $lines), $blocks)]);
                        self::fail('accepted a paste that loses the middle report and its currency');
                    } catch (ValidationException $e) {
                        self::assertStringContainsString($message, $e->getFieldErrors()['export'] ?? '');
                    }
                }
            }
        }
    }

    public function testAdjacentMonetaryCampaignSettingsNeedABlankSeparator(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        $settings = [
            ['Campaign,Campaign status,Daily budget,Currency code', 'Maple,Enabled,37,USD'],
            ['Campaign,Campaign type,Target CPA,Currency', 'Maple,Search,27,USD'],
            ['Campaign,Campaign status,Daily budget,Currency code', 'Maple,Enabled,USD 37,'],
            ['Campaign,Campaign type,Target CPA,Currency code', 'Maple,Search,USD 27,'],
        ];
        foreach (["\n", "\r\n"] as $newline) {
            $performance = implode($newline, [
                'Campaign,Campaign type,Campaign status,Bid strategy type,Cost,Currency code',
                'Maple,Search,Enabled,Target ROAS,117,EUR',
            ]);
            foreach ($settings as $report) {
                $second = implode($newline, $report);
                $sameCurrency = str_replace('USD', 'EUR', $second);
                $standalone = $controller->check(['export' => $second])['data'];
                self::assertSame(1, $standalone['read']['reports']);
                self::assertSame('USD', $standalone['currency']);
                $cases = [
                    [$newline . $second, 'Separate pasted reports'],
                    [$newline . $sameCurrency, 'Separate pasted reports'],
                    [$newline . $newline . $second, 'multiple currencies'],
                ];
                foreach ($cases as [$suffix, $message]) {
                    try {
                        $controller->check(['export' => $performance . $suffix]);
                        self::fail('accepted adjacent monetary settings without an explicit separator');
                    } catch (ValidationException $e) {
                        self::assertStringContainsString($message, $e->getFieldErrors()['export'] ?? '');
                    }
                }
                $combined = $controller->check(['export' => $performance . $newline . $newline . $sameCurrency])['data'];
                self::assertSame(2, $combined['read']['reports']);
                self::assertSame(117.0, $combined['totals']['cost']);
            }
        }
    }

    public function testAdjacentSettingsWithAnOptionalBlankCurrencyStillNeedASeparator(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach (["\n", "\r\n"] as $newline) {
            $first = implode($newline, [
                'Campaign,Campaign type,Campaign status,Bid strategy type,Cost,Currency code',
                'Maple,Search,Enabled,Target ROAS,117,EUR',
            ]);
            $second = implode($newline, ['Campaign,Campaign status,Daily budget,Currency code', 'Maple,Enabled,37,']);
            try {
                $controller->check(['export' => $first . $newline . $second]);
                self::fail('accepted adjacent settings with a blank optional currency cell');
            } catch (ValidationException $e) {
                self::assertStringContainsString('Separate pasted reports', $e->getFieldErrors()['export'] ?? '');
            }
            $separated = $controller->check(['export' => $first . $newline . $newline . $second])['data'];
            self::assertSame(2, $separated['read']['reports']);
            self::assertSame(117.0, $separated['totals']['cost']);
        }
    }

    public function testIdenticalSettingsColumnsWithDifferentHeaderCurrenciesNeedASeparator(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach (["\n", "\r\n"] as $newline) {
            $first = implode($newline, ['Campaign,Campaign status,Daily budget (EUR)', 'Cedar,Enabled,117']);
            $second = implode($newline, ['Campaign,Campaign status,Daily budget (USD)', 'Maple,Enabled,37']);
            foreach ([1 => 'Separate pasted reports', 2 => 'multiple currencies'] as $lines => $message) {
                try {
                    $controller->check(['export' => $first . str_repeat($newline, $lines) . $second]);
                    self::fail('accepted adjacent settings with different currency labels');
                } catch (ValidationException $e) {
                    self::assertStringContainsString($message, $e->getFieldErrors()['export'] ?? '');
                }
            }
        }
    }

    public function testMonetaryCampaignSettingsAfterAdsNeedASeparatorEvenWithoutRowCurrency(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        $ads = [
            'Campaign,Ad group,Headline 1,Headline 2,Headline 3,Cost,Currency code',
            'Maple,Home,Desk,Shop,Today,10,EUR',
        ];
        $settings = [
            ['Campaign,Campaign status,Daily budget,Currency code', 'Maple,Enabled,37,'],
            ['Campaign,Campaign status,Daily budget,Currency code', 'Maple,Enabled,USD 37,'],
            ['Campaign,Campaign status,Daily budget,Currency code', 'Maple,Eligible (limited),USD 37,'],
            ['Campaign,Campaign status,Daily budget,Currency code', 'Maple,Not eligible,USD 37,'],
            ['Campaign,Status,Daily budget,Currency code', 'Maple,Limited by budget,USD 37,'],
            ['Campaign,Campaign type,Target CPA', 'Maple,Search,27'],
        ];
        foreach (["\n", "\r\n"] as $newline) {
            $first = implode($newline, $ads);
            foreach ($settings as [$header, $row]) {
                $second = implode($newline, [$header, $row]);
                try {
                    $controller->check(['export' => $first . $newline . $second]);
                    self::fail('accepted adjacent campaign settings as ads');
                } catch (ValidationException $e) {
                    $error = $e->getFieldErrors()['export'] ?? '';
                    self::assertStringContainsString('This export is ambiguous', $error);
                    self::assertStringContainsString('Separate pasted reports', $error);
                }
                $separated = $controller->check([
                    'export' => $first . $newline . $newline . str_replace('USD', 'EUR', $second),
                ])['data'];
                self::assertSame(2, $separated['read']['reports']);
                self::assertSame(1, $separated['read']['ads']);

                $withIds = implode($newline, [
                    'Ad ID,' . $ads[0],
                    '101,' . $ads[1],
                    '102,' . $header,
                    '103,' . $row,
                ]);
                $identified = $controller->check(['export' => $withIds])['data'];
                self::assertSame(1, $identified['read']['reports']);
                self::assertSame(3, $identified['read']['ads']);
            }
        }
    }

    public function testPopulatedAdIdsResolveAdCopyWithADifferentHeaderCurrency(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        $ads = [
            'Ad ID,Campaign,Ad group,Headline 1,Headline 2,Headline 3,Cost (EUR)',
            '101,Maple,Home,Desk,Shop,Today,10',
        ];
        foreach ([["\n", ','], ["\r\n", "\t"]] as [$newline, $delimiter]) {
            $encode = static fn (array $rows): string => str_replace(',', $delimiter, implode($newline, $rows));
            $withIds = $controller->check(['export' => $encode([
                ...$ads,
                '102,Campaign,Campaign status,Daily budget (USD),Good,Now,3',
                '103,Maple,Enabled,37,Good,Now,7',
            ])])['data'];
            self::assertSame(1, $withIds['read']['reports']);
            self::assertSame(3, $withIds['read']['ads']);
            self::assertSame('EUR', $withIds['currency']);

            try {
                $controller->check(['export' => $encode([
                    ...$ads,
                    'Campaign,Campaign status,Daily budget (USD)',
                    'Maple,Enabled,37',
                ])]);
                self::fail('accepted genuine adjacent settings with another currency');
            } catch (ValidationException $e) {
                self::assertStringContainsString('Separate pasted reports', $e->getFieldErrors()['export'] ?? '');
            }
        }
    }

    public function testAdHeadlinesCannotSupplyTheCurrencyOfACandidateReport(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach (["\n", "\r\n"] as $newline) {
            foreach (['Shop desks', 'Buy', 'BUY'] as $headline) {
                $export = implode($newline, [
                    'Campaign,Ad group,Headline 1,Headline 2,Headline 3,Cost,Currency code',
                    'Maple,Home,Desk,Shop,Today,10,EUR',
                    'Campaign,Ad group,Currency code,Cost',
                    'Maple,Home,' . $headline . ',2026',
                ]);
                $result = $controller->check(['export' => $export])['data'];
                self::assertSame(1, $result['read']['reports']);
                self::assertSame(3, $result['read']['ads']);
            }
        }
    }

    public function testAdCopyThatAlsoFitsACurrencyReportGetsAnAmbiguityError(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach (["\n", "\r\n"] as $newline) {
            foreach (['Try,2026', 'TRY,2026', 'EUR,2026', 'CAD,2026', 'jpy,2026', 'Shop,EUR 2026'] as $cells) {
                $report = [
                    'Campaign,Ad group,Headline 1,Headline 2,Headline 3,Cost,Currency code',
                    'Maple,Home,Desk,Shop,Today,10,EUR',
                    'Campaign,Ad group,Currency code,Cost',
                    'Maple,Home,' . $cells,
                ];
                try {
                    $controller->check(['export' => implode($newline, $report)]);
                    self::fail('accepted an ambiguous report');
                } catch (ValidationException $e) {
                    $error = $e->getFieldErrors()['export'] ?? '';
                    self::assertStringContainsString('This export is ambiguous', $error);
                    self::assertStringContainsString('Separate pasted reports', $error);
                    self::assertStringContainsString('Ad ID', $error);
                }
                $withIds = array_map(
                    static fn (string $row, int $index): string => ($index === 0 ? 'Ad ID' : (string) (100 + $index)) . ',' . $row,
                    $report,
                    array_keys($report),
                );
                $identified = $controller->check(['export' => implode($newline, $withIds)])['data'];
                self::assertSame(1, $identified['read']['reports']);
                self::assertSame(3, $identified['read']['ads']);
                $report[] = 'Maple,Home,Order today,Learn more,Ships now,7,EUR';
                $unambiguous = $controller->check(['export' => implode($newline, $report)])['data'];
                self::assertSame(1, $unambiguous['read']['reports']);
                self::assertSame(4, $unambiguous['read']['ads']);
            }
        }
    }

    public function testPopulatedAdIdsResolveAmbiguousAdsWithoutHeadlines(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        $layouts = [
            ['Description 1,Description 2', 'Desk,Shop'],
            ['Ad type,Description 1', 'Responsive search ad,Shop'],
            ['Ad strength,Description 1', 'Good,Shop'],
        ];
        foreach (["\n", "\r\n"] as $newline) {
            foreach ($layouts as [$columns, $cells]) {
                $report = [
                    'Ad ID,Campaign,Ad group,' . $columns . ',Cost,Currency code',
                    '101,Maple,Home,' . $cells . ',10,EUR',
                    '102,Campaign,Ad group,Currency code,Cost',
                    '103,Maple,Home,Try,2026',
                ];
                $result = $controller->check(['export' => implode($newline, $report)])['data'];
                self::assertSame(1, $result['read']['reports']);
                self::assertSame(3, $result['read']['ads']);
            }
        }
    }

    public function testHeaderLikeAdRowsDoNotCorroborateACampaignSettingsBoundary(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach (["\n", "\r\n"] as $newline) {
            $controls = [
                ['Campaign,Campaign status,Headline 1', 'Maple,Enabled,Shop desks', 6],
                ['Campaign,Status', 'Maple,Enabled', 4],
            ];
            foreach ($controls as [$label, $following, $adCount]) {
                $export = implode($newline, [
                    'Campaign,Ad group,Headline 1,Headline 2,Headline 3,Cost,Currency code',
                    'Maple,Home,Desk,Shop,Today,10,EUR',
                    'Campaign,Conv. value,Currency code,Clicks',
                    'Maple,48,USD,9',
                    $label,
                    $following,
                    'Maple,Home,Order today,Learn more,Ships now,7,EUR',
                ]);
                $result = $controller->check(['export' => $export])['data'];
                self::assertSame(1, $result['read']['reports']);
                self::assertSame($adCount, $result['read']['ads']);
            }
        }
    }

    public function testAdjacentNegativeKeywordReportNeedsASeparatorInEveryDialect(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach (["\n", "\r\n"] as $newline) {
            $first = implode($newline, [
                'Campaign,Ad group,Keyword,Match type,Clicks,Cost (EUR),Conversions',
                'Maple,Home,oak desk,Exact,23,28,1',
            ]);
            foreach ([',', ';', "\t"] as $delimiter) {
                $second = implode($newline, [
                    implode($delimiter, ['Campaign', 'Ad group', 'Negative keyword', 'Match type']),
                    implode($delimiter, ['Maple', 'Home', 'oak desk', 'Exact']),
                ]);
                try {
                    $controller->check(['export' => $first . $newline . $second]);
                    self::fail('accepted a paste that drops negative keywords');
                } catch (ValidationException $e) {
                    self::assertStringContainsString('Separate pasted reports', $e->getFieldErrors()['export'] ?? '');
                }
                $separated = $controller->check(['export' => $first . $newline . $newline . $second])['data'];
                self::assertSame(2, $separated['read']['reports']);
                self::assertSame(1, $separated['read']['keywords']);
                self::assertSame(1, $separated['read']['negatives']);
            }
        }
    }

    public function testHeadlinesThatResembleANegativeKeywordReportRemainAds(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        $reports = [
            [
                'Campaign,Ad group,Headline 1,Headline 2,Headline 3,Cost (EUR)',
                'Maple,Home,Desk,Shop,Today,10',
                'Campaign,Ad group,Negative keyword,Match type',
                'Maple,Home,oak desk,Exact',
                'Maple,Home,Oak desk 2,Browse,Today,7',
            ],
            [
                'Campaign,Ad group,Headline 1,Headline 2,Final URL',
                'Maple,Search,Campaign tips,Learn more,https://example.com/tips',
                'Maple,Ad group,Negative keyword,Match type',
                'Maple,Search,Learn Google Ads,Exact match',
                'Maple,Search,PPC training,Learn more,https://example.com/training',
            ],
            [
                'Campaign,Ad group,Headline 1,Headline 2,Final URL',
                'Maple,Search,Campaign tips,Learn more,https://example.com/tips',
                'Maple,Ad group,Negative keyword,Match type',
                'Maple,Search,Learn Google Ads,Find Your Exact Fit',
                'Maple,Search,PPC training,Broad appeal',
            ],
        ];
        foreach (["\n", "\r\n"] as $newline) {
            foreach ($reports as $report) {
                $result = $controller->check(['export' => implode($newline, $report)])['data'];
                self::assertSame(1, $result['read']['reports']);
                self::assertSame(4, $result['read']['ads']);
                self::assertSame(0, $result['read']['negatives']);
            }
        }
    }

    public function testShortAdsWithCurrencyLikeHeadlinesRemainAdRows(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach (["\n", "\r\n"] as $ending) {
            $report = implode($ending, [
                'Campaign,Ad group,Headline 1,Headline 2,Cost (EUR)',
                'Maple,Office,Work better,Shop desks,117',
                'Campaign,Ad group,Headline 1,Cost (USD)',
                'Cedar,Home,Find your new desk,2026',
                'Elm,Office,Shop our desks,Ships today,21',
            ]);
            $result = $controller->check(['export' => $report])['data'];
            self::assertSame(1, $result['read']['reports']);
            self::assertSame(4, $result['read']['ads']);
        }
    }

    public function testNestedHeaderLikeAdsKeepTheirActiveLayout(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        foreach (["\n", "\r\n"] as $ending) {
            $report = implode($ending, [
                'Campaign,Ad group,Headline 1,Headline 2,Cost (EUR)',
                'Maple,Office,Work better,Shop desks,117',
                'Campaign,Ad group,Cost (USD)',
                'Cedar,Home,2026',
                'Campaign,Ad group,Headline 1,Clicks',
                'Pine,Office,Desk',
                'Oak,Office,Shop desks,9',
                'Elm,Office,Shop our desks,Ships today,21',
            ]);
            $result = $controller->check(['export' => $report])['data'];
            self::assertSame(1, $result['read']['reports']);
            self::assertSame(7, $result['read']['ads']);
        }
    }

    public function testADataRowCanUseNamesThatAlsoAppearInHeaders(): void
    {
        $export = "Campaign,Ad group,Keyword,Clicks,Cost (EUR),Conversions\nCampaign,Desk,Clicks,23,28,1\n";
        $data = (new AccountHealthController(new FakeMysqliConnection(), 1))->check(['export' => $export])['data'];
        self::assertSame(28.0, $data['totals']['cost']);
        self::assertSame(1, $data['read']['keywords']);
    }

    public function testFreeTextMatchingColumnNamesWithNoPerformanceDataStillImports(): void
    {
        $controller = new AccountHealthController(new FakeMysqliConnection(), 1);
        $ad = $controller->check([
            'export' => "Campaign,Ad group,Headline 1,Final URL\nMaple,Ad group,Clicks,https://example.com/desk\n",
        ])['data'];
        self::assertSame(1, $ad['read']['ads']);

        $aliasHeadlines = $controller->check([
            'export' => "Campaign,Ad group,Headline 1,Headline 2\nCampaign,Ad group,Clicks,Cost\n",
        ])['data'];
        self::assertSame(1, $aliasHeadlines['read']['ads']);

        $exports = [
            "Campaign,Ad group,Keyword,Match type,Status\nMaple,Ad group,Clicks,Exact,Enabled\n",
            "Campaign,Ad group,Keyword,Match type,Clicks,Cost (EUR),Conversions\nMaple,Ad group,Clicks,Exact,,,\n",
            "Campaign,Ad group,Keyword,Match type\nMaple,Campaign,Clicks,Exact\nMaple,Desk,oak desk,Exact\n",
        ];
        foreach ($exports as $i => $export) {
            $data = $controller->check(['export' => $export])['data'];
            self::assertSame($i === 2 ? 2 : 1, $data['read']['keywords']);
        }
    }

    /** @return iterable<string, array{string, string, list<float|null>}> */
    public static function incompleteCampaignReports(): iterable
    {
        $daily = "Campaign,Day,Clicks,Cost (EUR),Conversions\nMaple,2026-11-01,12,30,2\n";
        $value = "Campaign,Conv. value (EUR)\nMaple,80\n";
        $header = "Campaign,Clicks,Cost (EUR),Conversions\n";
        $keywords = "Campaign,Ad group,Keyword,Clicks,Cost (EUR),Conversions\nMaple,Desks,oak desk,24,60,4\n";

        yield 'daily spend gap' => [$daily . "Maple,2026-11-02,24,,4\n", $value, [null, 6.0, null]];
        yield 'daily conversions gap' => [$daily . "Maple,2026-11-02,24,60,\n", $value, [90.0, null, null]];
        yield 'daily reported zero' => [$daily . "Maple,2026-11-02,24,0,0\n", $value, [30.0, 2.0, 15.0]];
        yield 'gap before first reported value' => [
            "Campaign,Day,Clicks,Cost (EUR),Conversions\nMaple,2026-11-01,12,,2\nMaple,2026-11-02,24,60,4\n",
            $value,
            [null, 6.0, null],
        ];
        yield 'mismatched clicks with two missing fields' => [
            $header . "Cedar,12,30,2\nMaple,29,,\n", $keywords, [null, null, null],
        ];
        yield 'matched clicks with two missing fields' => [
            $header . "Cedar,12,30,2\nMaple,24,,\n", $keywords, [90.0, 6.0, 15.0],
        ];
        yield 'keyword report omits active campaign' => [
            "Campaign,Campaign type,Clicks,Cost (EUR),Conversions\nMaple,Search,24,,4\nCedar,Performance Max,18,,3\n",
            $keywords,
            [null, 7.0, null],
        ];
        yield 'reported conversions without spend or keywords' => [
            $header . "Maple,24,,4\nCedar,18,,3\n", $value, [null, 7.0, null],
        ];
        $campaignImpressions = "Campaign,Impr.,Clicks,Cost (EUR),Conversions\nMaple,125,20,40,4\nCedar,600,0,,\n";
        $keywordImpressions = "Campaign,Ad group,Keyword,Impr.,Clicks,Cost (EUR),Conversions\n";
        yield 'zero clicks and contradictory impressions' => [
            $campaignImpressions, $keywordImpressions . "Cedar,Shelving,oak shelving,100,0,0,0\n", [null, null, null],
        ];
        yield 'zero campaign clicks with impressions only in the keyword report' => [
            "Campaign,Clicks,Cost (EUR),Conversions\nMaple,20,40,4\nCedar,0,,\n",
            $keywordImpressions . "Cedar,Shelving,oak shelving,600,0,30,2\n",
            [null, null, null],
        ];
        yield 'campaign totals from contradictory reports' => [
            "Campaign,Impr.,Clicks,Cost (EUR)\nMaple,600,100,100\n",
            "Campaign,Impr.,Clicks,Conversions\nMaple,60,10,5\n",
            [100.0, 5.0, null],
        ];
        yield 'campaign totals with corroborated cross-report coverage' => [
            "Campaign,Impr.,Clicks,Cost (EUR)\nMaple,600,100,100\n",
            "Campaign,Impr.,Clicks,Conversions\nMaple,600,100,5\n",
            [100.0, 5.0, 20.0],
        ];
        yield 'zero clicks and matching impressions' => [
            $campaignImpressions, $keywordImpressions . "Cedar,Shelving,oak shelving,600,0,30,2\n", [70.0, 6.0, 11.67],
        ];
        yield 'spend and conversions cover different populations' => [
            $keywordImpressions . "Maple,Desks,oak desk,400,100,,20\n",
            "Campaign,Ad group,Search term,Impr.,Clicks,Cost (EUR),Conversions\nMaple,Desks,oak desk,70,20,10,2\n",
            [10.0, 20.0, null],
        ];
        yield 'impressions with blank spend and zero clicks' => [
            "Campaign,Impr.,Clicks,Cost (EUR),Conversions\nMaple,125,20,40,4\nCedar,600,0,,0\n",
            $value,
            [null, 4.0, null],
        ];
        yield 'signed spend adjustment with blank conversions' => [
            $header . "Maple,20,40,4\nCedar,0,-20,\n", $value, [20.0, null, null],
        ];
    }

    public function testUnmatchedConversionOnlyKeywordsRetainTheCampaignCount(): void
    {
        $db = new FakeMysqliConnection();
        $db->whenQueryContainsReturnRows('FROM 202_ppc_networks', [['ppc_network_name' => 'Google Ads']]);
        $db->whenQueryContainsReturnRows('as unidentified_clicks', [['identified_visitors' => 0, 'identified_clicks' => 0, 'unidentified_clicks' => 0]]);
        $db->whenQueryContainsReturnRows('as refund_rate', [[
            'total_conversions' => 0, 'total_refunds' => 0, 'total_refund_amount' => 0, 'refund_rate' => 0,
        ]]);
        $db->whenQueryContainsReturnRows('AS last_hour FROM 202_spend_ledger', [['n' => 0]]);
        $db->whenQueryContainsReturnRows('AND accepted = 0 AND outcome IN', [['n' => 0]]);
        $db->whenQueryContainsReturnRows('MIN(received_at) AS oldest', [['n' => 0, 'oldest' => null]]);
        $campaigns = "Campaign,Clicks,Cost (EUR),Conversions\nCedar,12,30,2\nMaple,24,,\n";
        $keywords = "Campaign,Ad group,Keyword,Clicks,Conversions\nMaple,Desks,oak desk,24,4\n";
        // The click-to-sale delay is read unbuffered, which the fake cannot
        // answer: every sale of these dates is taken as in.
        $reports = new class ($db, 1) extends ReportsController {
            public function salesArrived(array $filters, ?int $from, int $to, int $clicks, ?int $now = null): array
            {
                return ['share' => 1.0, 'basis' => 'preset', 'median_days' => 0.0, 'horizon_days' => 30];
            }
        };
        foreach ([$campaigns . "\n" . $keywords, $keywords . "\n" . $campaigns] as $export) {
            $answer = (new AccountHealthController($db, 1, $reports))->check([
                'export' => $export,
                'ppc_network_id' => 3,
                'time_from' => '2026-11-01',
                'time_to' => '2026-11-30',
            ])['data'];
            self::assertSame(6.0, $answer['totals']['conversions']);
            self::assertSame(6.0, $answer['tracked']['conversions']['google']);
            self::assertSame(6.0, $answer['tracked']['conversions']['used']);
        }
    }

    public function testAnExcludedSubtotalDoesNotSupplyAMissingZero(): void
    {
        $this->expectException(ValidationException::class);
        (new AccountHealthController(new FakeMysqliConnection(), 1))->check([
            'export' => "Campaign,Campaign type,Cost (EUR),Clicks\nOak,Search,48,\n"
                . "Total: Search campaigns,Search,19,7\nTotal: Account,,48,0\n",
        ]);
    }

    public function testReconciledDashZerosAndSignedConversionsCarryThroughToTheReport(): void
    {
        $answer = (new AccountHealthController(new FakeMysqliConnection(), 1))->check([
            'export' => "Campaign,Campaign type,Cost (EUR),Clicks,Conversions\nOak,Search,41,--,−5\n"
                . "Total: Search campaigns,Search,17,0,−2\nTotal: Account,,58,--,−7\n",
        ])['data'];

        self::assertSame(58.0, $answer['totals']['cost']);
        self::assertSame(-7.0, $answer['totals']['conversions']);
        self::assertSame(2, $answer['read']['campaigns']);
    }

    /** @dataProvider unreconciledCampaignClicks */
    public function testUnreliableClickMetricsCannotResolveCampaignTotals(array $clicks): void
    {
        $this->expectException(ValidationException::class);
        (new AccountHealthController(new FakeMysqliConnection(), 1))->check([
            'export' => "Campaign,Campaign type,Cost (EUR),Clicks\nOak,Search,51,{$clicks[0]}\n"
                . "Total: Search campaigns,Search,23,{$clicks[1]}\nTotal: Account,,74,{$clicks[2]}\n",
        ]);
    }

    /** @return iterable<string, array{array{string, string, string}}> */
    public static function unreconciledCampaignClicks(): iterable
    {
        yield 'malformed campaign clicks' => [['9', '2x5', '34']];
        yield 'malformed overall clicks' => [['9', '25', '3x4']];
        yield 'missing campaign clicks' => [['', '', '999']];
    }

    public function testATotalsLabelInAMonetaryColumnIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        (new AccountHealthController(new FakeMysqliConnection(), 1))->check([
            'export' => "Avg. CPC,Campaign,Cost (EUR)\n,Oak,61\nTotal: Account,Total: Campaigns,61\n",
        ]);
    }

    /** @dataProvider spendHeaders */
    public function testPriceAssetCurrencyDoesNotRelabelAccountSpend(string $header, string $source, int $reads): void
    {
        $db = new FakeMysqliConnection();
        $db->whenQueryContainsReturnRows('SELECT user_account_currency', [['user_account_currency' => 'USD']]);
        $answer = (new AccountHealthController($db, 1))->check([
            'export' => "Campaign,$header,Conversions,Currency,Header 1,Price 1\nRoof,100,0,,,\n"
                . "Roof,0,0,EUR,Starter,20\n\nCampaign,Cost,Avg. CPM (EUR),Currency,Header 1,Price 1\n"
                . "Roof,0,,GBP,Standard,30\n",
        ])['data'];

        self::assertCount($reads, $db->preparedSql);
        self::assertSame('USD', $answer['currency']);
        self::assertSame($source, $answer['currency_from']);
        self::assertSame(100.0, $answer['totals']['cost']);
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function spendHeaders(): iterable
    {
        yield 'account fallback' => ['Cost', 'account', 1];
        yield 'explicit spend currency' => ['Cost (USD)', 'export', 0];
    }

    /** A source that is not the account's is refused naming it, after the one lookup. */
    public function testASourceOfAnotherAccountIsRefused(): void
    {
        $db = new FakeMysqliConnection();
        $db->whenQueryContainsReturnRows('FROM 202_ppc_networks', []);
        try {
            (new AccountHealthController($db, 1))->check(['export' => self::EXPORT, 'ppc_network_id' => 3]);
            self::fail('accepted another account\'s traffic source');
        } catch (ValidationException $e) {
            self::assertStringContainsString('No traffic source 3 in this account', $e->getFieldErrors()['ppc_network_id'] ?? '');
        }
        self::assertCount(1, $db->preparedSql);
        self::assertStringContainsString('WHERE user_id = ? AND ppc_network_id = ?', $db->preparedSql[0]);
    }

    /** An account under another source is refused naming both. */
    public function testAnAccountUnderAnotherSourceIsRefused(): void
    {
        $db = new FakeMysqliConnection();
        $db->whenQueryContainsReturnRows('FROM 202_ppc_networks', [['ppc_network_name' => 'Google Ads']]);
        $db->whenQueryContainsReturnRows('FROM 202_ppc_accounts', [['ppc_account_name' => 'Brand', 'ppc_network_id' => 5]]);
        try {
            (new AccountHealthController($db, 1))->check(['export' => self::EXPORT, 'ppc_network_id' => 3, 'ppc_account_id' => 9]);
            self::fail('accepted an account of another source');
        } catch (ValidationException $e) {
            self::assertSame('Traffic source account 9 belongs to traffic source 5, not 3', $e->getFieldErrors()['ppc_account_id'] ?? null);
        }
    }
}
