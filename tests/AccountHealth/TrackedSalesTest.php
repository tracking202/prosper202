<?php

declare(strict_types=1);

namespace Tests\AccountHealth;

use PHPUnit\Framework\TestCase;
use Prosper202\AccountHealth\AccountExport;
use Prosper202\AccountHealth\ExportReader;
use Prosper202\AccountHealth\HealthCheck;
use Prosper202\AccountHealth\TrackedSales;

/**
 * What TrackedSales matches, and which checks read it. A keyword text in
 * two places, a keyword Prosper202 saw no click on, a keyword Prosper202 saw
 * too few of Google's clicks on, and a campaign some of whose spending
 * keywords were not matched all keep Google's count. Only the waste checks
 * read the tracked sales; the checks about what Google does with its own
 * count read Google's, and tracked sales far below Google's are a finding
 * of their own.
 */
final class TrackedSalesTest extends TestCase
{
    private const string EXPORT = <<<'CSV'
        Keyword report
        "November 1, 2026 - November 30, 2026"
        Campaign,Ad group,Keyword,Match type,Status,Impr.,Clicks,Cost,Conversions
        Roof,Leak,[roof leak],Exact match,Enabled,100,10,50.00,4
        Roof,Leak,"""roof repair""",Phrase match,Enabled,100,10,40.00,2
        Roof,Repair,roof repair,Broad match,Enabled,100,10,30.00,1
        Gutters,Clean,gutter cleaning,Broad match,Enabled,100,10,20.00,3
        Gutters,Clean,gutter guards,Broad match,Enabled,100,0,0.00,0
        CSV;

    /** @var list<array{name: string, clicks: int, conversions: int, revenue: float}> */
    private const array KEYWORDS = [
        ['name' => 'ROOF LEAK', 'clicks' => 9, 'conversions' => 0, 'revenue' => 0.0],
        ['name' => 'roof repair', 'clicks' => 5, 'conversions' => 9, 'revenue' => 900.0],
        ['name' => 'gutter cleaning', 'clicks' => 6, 'conversions' => 1, 'revenue' => 50.0],
        ['name' => 'gutter guards', 'clicks' => 0, 'conversions' => 2, 'revenue' => 80.0],
    ];

    private static function export(): AccountExport
    {
        return ExportReader::read(self::EXPORT);
    }

    private static function same(string $s): string
    {
        return $s;
    }

    /** @return array<string, array<string, mixed>> */
    private static function checks(array $answer): array
    {
        return array_column($answer['checks'], null, 'id');
    }

    public function testKeywordsTakeTrackedSalesOnlyWhereTheMatchIsOneRow(): void
    {
        $d = self::export();
        self::assertSame(10.0, $d->conv, 'Google counted 10');

        $m = TrackedSales::apply($d, self::KEYWORDS, [], self::same(...));

        self::assertSame([
            'matched' => 2,
            'in_several_places' => 2,
            'too_few_clicks' => 0,
            'not_found' => 1,
            'matched_spend_share' => 0.5,
            'not_found_by_spend' => [],
        ], $m['keywords']);
        self::assertSame(10.0, $d->conv, 'the export is left on Google\'s counts');
        TrackedSales::counts($d, true);
        $conv = [];
        foreach ($d->keywords as $k) {
            $conv[$k->campaign . ' > ' . $k->adgroup . ' > ' . $k->raw] = [$k->conv, $k->tracked];
        }
        self::assertSame([
            'Roof > Leak > [roof leak]' => [0.0, true],
            'Roof > Leak > "roof repair"' => [2.0, false],
            'Roof > Repair > roof repair' => [1.0, false],
            'Gutters > Clean > gutter cleaning' => [1.0, true],
            'Gutters > Clean > gutter guards' => [0.0, false],
        ], $conv);
        TrackedSales::counts($d, false);
        self::assertSame([4.0, 2.0, 1.0, 3.0, 0.0], array_map(static fn (\stdClass $k): float => $k->conv, $d->keywords));
    }

    /**
     * Prosper202 saw 1 of the 400 clicks Google counted on a keyword with 6
     * conversions: its 0 sales say nothing about the keyword's, so the
     * keyword keeps Google's 6 and is not flagged as spending with none.
     */
    public function testAKeywordProsper202SawFewOfTheClicksOfKeepsGooglesCount(): void
    {
        $export = "Keyword report\n\"November 1, 2026 - November 30, 2026\"\n"
            . "Campaign,Ad group,Keyword,Match type,Status,Impr.,Clicks,Cost,Conversions\n"
            . "Roof,Leak,partial,Exact match,Enabled,1000,400,200.00,6\n"
            . "Roof,Leak,roof leak,Exact match,Enabled,1000,40,100.00,4\n";
        $tracked = [
            ['name' => 'partial', 'clicks' => 1, 'conversions' => 0, 'revenue' => 0.0],
            ['name' => 'roof leak', 'clicks' => 40, 'conversions' => 4, 'revenue' => 0.0],
        ];
        $d = ExportReader::read($export);
        $m = TrackedSales::apply($d, $tracked, [], self::same(...));

        self::assertSame(1, $m['keywords']['too_few_clicks']);
        self::assertSame(1, $m['keywords']['matched']);
        self::assertSame(0.3333, $m['keywords']['matched_spend_share']);
        $checks = self::checks(HealthCheck::answer($d, 'USD', 'account', $m, TrackedSales::gapCheck($m, false, 'Google Ads')));
        self::assertSame('pass', $checks['kw-waste']['status'], (string) $checks['kw-waste']['evidence']);
        self::assertSame('mixed', $checks['kw-waste']['judged_on']);

        // One more of Google's clicks and Prosper202's 1 click is under half.
        self::assertSame(0, TrackedSales::apply(ExportReader::read(str_replace(',400,', ',2,', $export)), $tracked, [], self::same(...))['keywords']['too_few_clicks']);
        self::assertSame(1, TrackedSales::apply(ExportReader::read(str_replace(',400,', ',3,', $export)), $tracked, [], self::same(...))['keywords']['too_few_clicks']);
    }

    public function testCampaignsSumTheirKeywordsOnlyWhenEverySpendingOneWasMatched(): void
    {
        $d = self::export();
        $m = TrackedSales::apply($d, self::KEYWORDS, [['name' => 'Brand', 'clicks' => 4, 'conversions' => 6, 'revenue' => 10.0]], self::same(...));

        self::assertSame(['matched_by_utm_campaign' => 0, 'matched_by_keywords' => 1, 'not_matched' => 1], $m['campaigns']);
        TrackedSales::counts($d, true);
        $byName = [];
        foreach ($d->campaigns as $c) {
            $byName[$c->name] = [$c->conv, $c->tracked];
        }
        // Roof keeps its keywords' mix (one tracked, two Google's); Gutters is all tracked.
        self::assertSame(['Roof' => [3.0, false], 'Gutters' => [1.0, true]], $byName);
        self::assertSame('keywords', $d->costFrom);
        self::assertSame(4.0, $d->conv);
        self::assertSame(140.0 / 4, $d->cpa);
        self::assertSame(10.0, $m['google_conversions']);
        self::assertSame(4.0, $m['conversions_used']);
        self::assertSame(['rows' => 2, 'level' => 'keywords', 'google_conversions' => 7.0, 'tracked_conversions' => 1.0], $m['matched']);
        self::assertSame(['account' => 'mixed', 'campaigns' => 'mixed', 'keywords' => 'mixed', 'search_terms' => 'google'], $m['judged_on']);
    }

    public function testCampaignTotalsDoNotUseTrackedSalesFromANarrowerKeywordExport(): void
    {
        $campaign = "Campaign,Impr.,Clicks,Cost,Conversions\nMaple,400,100,100,20\n";
        $keyword = "Campaign,Ad group,Keyword,Impr.,Clicks,Cost,Conversions\nMaple,Desks,oak desk,70,20,10,2\n";
        $tracked = [['name' => 'oak desk', 'clicks' => 20, 'conversions' => 3, 'revenue' => 50.0]];
        foreach ([$campaign . "\n" . $keyword, $keyword . "\n" . $campaign] as $csv) {
            $d = ExportReader::read($csv);
            $out = TrackedSales::apply($d, $tracked, [], self::same(...));
            self::assertSame(20.0, $out['google_conversions']);
            self::assertSame(20.0, $out['conversions_used']);
            self::assertSame(0, $out['campaigns']['matched_by_keywords']);
            self::assertSame('google', $out['judged_on']['campaigns']);
            self::assertSame('prosper202', $out['judged_on']['keywords']);
        }
    }

    public function testAUtmMatchCannotUseClicksFromANarrowerKeywordReport(): void
    {
        $campaign = "Campaign,Impr.,Cost,Conversions\nMaple,400,100,20\n";
        $keywords = "Campaign,Ad group,Keyword,Impr.,Clicks,Cost,Conversions\nMaple,Desks,oak desk,70,20,10,2\n";
        $tracked = [['name' => 'Maple', 'clicks' => 20, 'conversions' => 3, 'revenue' => 0.0]];
        foreach ([$campaign . "\n" . $keywords, $keywords . "\n" . $campaign] as $export) {
            $d = ExportReader::read($export);
            $result = TrackedSales::apply($d, [], $tracked, self::same(...));
            self::assertSame(0, $result['campaigns']['matched_by_utm_campaign']);
            TrackedSales::counts($d, true);
            self::assertSame(20.0, $d->conv);
        }
    }

    public function testACampaignUtmMatchUsesClicksFromTheReportWithItsTotals(): void
    {
        $activity = "Campaign,Impr.,Clicks\nMaple,70,20\n";
        $keywords = "Campaign,Ad group,Keyword,Impr.,Clicks,Cost,Conversions\nMaple,Desks,oak desk,70,20,10,2\n";
        foreach (
            [
            "Campaign,Impr.,Clicks,Cost,Conversions\nMaple,400,100,100,20\n",
            "Campaign,Impr.,Cost,Conversions\nMaple,400,100,20\n",
            ] as $money
        ) {
            foreach ([$activity . "\n" . $money, $money . "\n" . $activity] as $campaigns) {
                foreach ([$campaigns, $campaigns . "\n" . $keywords] as $export) {
                    $d = ExportReader::read($export);
                    $tracked = [['name' => 'Maple', 'clicks' => 20, 'conversions' => 3, 'revenue' => 0.0]];
                    $result = TrackedSales::apply($d, [], $tracked, self::same(...));
                    self::assertSame(0, $result['campaigns']['matched_by_utm_campaign']);
                    TrackedSales::counts($d, true);
                    self::assertSame(20.0, $d->conv);
                }
            }
        }
        $money = "Campaign,Impr.,Clicks,Cost,Conversions\nMaple,400,100,100,20\n";
        $d = ExportReader::read($activity . "\n" . $money);
        $tracked = [['name' => 'Maple', 'clicks' => 100, 'conversions' => 3, 'revenue' => 0.0]];
        $result = TrackedSales::apply($d, [], $tracked, self::same(...));
        self::assertSame(1, $result['campaigns']['matched_by_utm_campaign']);
        TrackedSales::counts($d, true);
        self::assertSame(3.0, $d->conv);
    }

    public function testAUtmCampaignOfTheSameNameGivesTheCampaignItsSales(): void
    {
        $d = self::export();
        $m = TrackedSales::apply($d, self::KEYWORDS, [['name' => '  ROOF ', 'clicks' => 20, 'conversions' => 5, 'revenue' => 500.0]], self::same(...));

        self::assertSame(['matched_by_utm_campaign' => 1, 'matched_by_keywords' => 1, 'not_matched' => 0], $m['campaigns']);
        TrackedSales::counts($d, true);
        self::assertSame(5.0, $d->campaigns[0]->conv);
        self::assertSame('prosper202', $m['judged_on']['campaigns']);
        self::assertSame('mixed', $m['judged_on']['keywords']);

        // Roof's keywords had 30 of Google's clicks; 14 is under half.
        $d = self::export();
        $m = TrackedSales::apply($d, self::KEYWORDS, [['name' => 'Roof', 'clicks' => 14, 'conversions' => 5, 'revenue' => 500.0]], self::same(...));
        self::assertSame(0, $m['campaigns']['matched_by_utm_campaign']);
    }

    public function testAKeywordWithNoTrackedClickKeepsGooglesCountAndIsListedBySpend(): void
    {
        $d = self::export();
        $m = TrackedSales::apply($d, [], [], self::same(...));

        self::assertSame(0, $m['keywords']['matched']);
        self::assertSame(['[roof leak]', 'gutter cleaning'], $m['keywords']['not_found_by_spend']);
        self::assertSame(10.0, $d->conv);
        self::assertSame(['account' => 'google', 'campaigns' => 'google', 'keywords' => 'google', 'search_terms' => 'google'], $m['judged_on']);
        self::assertSame('na', TrackedSales::gapCheck($m, false, 'Google Ads')['s']);
    }

    public function testTheTextIsCleanedAsProsper202CleanedItsKeywords(): void
    {
        $d = self::export();
        $clean = static fn (string $s): string => str_replace('roof leak', 'roof leek', $s);
        $m = TrackedSales::apply($d, [['name' => 'roof leek', 'clicks' => 10, 'conversions' => 3, 'revenue' => 0.0]], [], $clean);

        self::assertSame(1, $m['keywords']['matched']);
        TrackedSales::counts($d, true);
        self::assertSame(3.0, $d->keywords[0]->conv);
    }

    public function testOnlyTheWasteChecksAreJudgedOnTrackedSales(): void
    {
        $levels = ['account' => 'prosper202', 'campaigns' => 'mixed', 'keywords' => 'prosper202', 'search_terms' => 'google'];

        self::assertSame(['kw-waste', 'camp-zero', 'cpa-outlier'], TrackedSales::TRACKED_CHECKS);
        self::assertSame('prosper202', TrackedSales::judgedOn('kw-waste', $levels));
        self::assertSame('mixed', TrackedSales::judgedOn('camp-zero', $levels));
        self::assertSame('mixed', TrackedSales::judgedOn('cpa-outlier', $levels));
        foreach (['conv-any', 'value', 'smart-volume', 'manual-volume', 'tcpa-tight', 'budget-good', 'budget-bad', 'st-waste', 'st-share', 'st-words', 'st-winners'] as $check) {
            self::assertSame('google', TrackedSales::judgedOn($check, $levels), $check);
        }
        self::assertNull(TrackedSales::judgedOn('rsa-count', $levels), 'a check that reads no conversions');
        self::assertSame('google', TrackedSales::judgedOn('kw-waste', null), 'with no source named, Google\'s count');
    }

    /**
     * Two Target CPA campaigns Google counts 90 and 120 conversions on, a
     * Target ROAS one with $24,000 of conversion value, and Prosper202's
     * utm_campaigns tracking 10, 12 and none of them, with $0 of revenue.
     * Smart Bidding learns from Google's count, so the bidding and value
     * checks read Google's; the gap between the two counts is its own check.
     */
    public function testTheChecksAboutGooglesOwnCountReadGooglesCount(): void
    {
        $export = "Campaign report\n\"November 1, 2026 - November 30, 2026\"\n"
            . "Campaign,Campaign type,Bid strategy type,Target CPA,Campaign status,Impr.,Clicks,Cost,Conversions,Conv. value\n"
            . "Alpha,Search,Target CPA,30.00,Enabled,10000,900,2700.00,90,0\n"
            . "Beta,Search,Target CPA,30.00,Enabled,10000,1200,3600.00,120,0\n"
            . "Gamma,Search,Target ROAS,,Enabled,10000,1000,3000.00,62,24000.00\n";
        $tracked = [
            ['name' => 'Alpha', 'clicks' => 880, 'conversions' => 10, 'revenue' => 0.0],
            ['name' => 'Beta', 'clicks' => 1190, 'conversions' => 12, 'revenue' => 0.0],
            ['name' => 'Gamma', 'clicks' => 990, 'conversions' => 0, 'revenue' => 0.0],
        ];
        $google = self::checks(HealthCheck::answer(ExportReader::read($export), 'USD', 'account', null));
        $d = ExportReader::read($export);
        $m = TrackedSales::apply($d, [], $tracked, self::same(...));
        self::assertSame(3, $m['campaigns']['matched_by_utm_campaign']);
        $answer = HealthCheck::answer($d, 'USD', 'account', $m, TrackedSales::gapCheck($m, false, 'Google Ads'));
        $checks = self::checks($answer);

        foreach (['smart-volume', 'tcpa-tight', 'value', 'conv-any'] as $id) {
            self::assertSame('google', $checks[$id]['judged_on'], $id);
            self::assertSame($google[$id]['status'], $checks[$id]['status'], $id);
            self::assertSame($google[$id]['evidence'], $checks[$id]['evidence'], $id);
        }
        self::assertSame('pass', $checks['smart-volume']['status']);
        self::assertSame('pass', $checks['value']['status']);
        self::assertSame('pass', $checks['conv-any']['status']);
        self::assertSame(272.0, (float) $answer['totals']['conversions'], 'the totals answered are the export\'s');

        self::assertSame('fix', $checks[TrackedSales::GAP_CHECK]['status']);
        self::assertStringStartsWith('22 sales tracked against Google\'s 272 conversions on the 3 campaigns matched.', (string) $checks[TrackedSales::GAP_CHECK]['evidence']);
        // Gamma has no sales tracked and 62 of Google's: with the tracked
        // count this far short, it is to review, not to pause.
        self::assertSame('review', $checks['camp-zero']['status']);
        self::assertSame(['Gamma: $3,000 (review first: 0 tracked; Google counted 62)'], $checks['camp-zero']['items']);
        self::assertSame('spend_affected', $checks['camp-zero']['money_kind']);
        self::assertStringContainsString('Prosper202 tracked under half of the conversions Google counted on the rows matched.', (string) $checks['camp-zero']['fix']);
        self::assertContains(TrackedSales::GAP_CHECK, $answer['issues']);
        self::assertSame(56, $answer['total']);
    }

    /**
     * Every keyword matched, and Prosper202 saw 1 sale against Google's 62
     * on $3,100: the waste checks, judged on 1 sale, see a $3,100 average
     * and flag nothing, so the gap fails and the score falls with it.
     */
    public function testTrackedSalesFarBelowGooglesFailTheirOwnCheck(): void
    {
        $rows = '';
        $tracked = [];
        for ($i = 1; $i <= 31; $i++) {
            $rows .= "Shop,Main,keyword $i,Exact match,Enabled,1000,50,100.00," . ($i <= 31 ? 2 : 0) . "\n";
            $tracked[] = ['name' => "keyword $i", 'clicks' => 48, 'conversions' => $i === 1 ? 1 : 0, 'revenue' => 0.0];
        }
        $export = "Keyword report\n\"November 1, 2026 - November 30, 2026\"\nCampaign,Ad group,Keyword,Match type,Status,Impr.,Clicks,Cost,Conversions\n" . $rows;
        $d = ExportReader::read($export);
        $m = TrackedSales::apply($d, $tracked, [], self::same(...));
        self::assertSame(['rows' => 31, 'level' => 'keywords', 'google_conversions' => 62.0, 'tracked_conversions' => 1.0], $m['matched']);
        $gap = TrackedSales::gapCheck($m, false, 'Google Ads');
        $answer = HealthCheck::answer($d, 'USD', 'account', $m, $gap);
        $checks = self::checks($answer);

        self::assertSame('pass', $checks['kw-waste']['status'], 'every keyword is at the $3,100 average');
        self::assertSame('fix', $checks[TrackedSales::GAP_CHECK]['status']);
        self::assertStringContainsString('Goals > Conversions', (string) $checks[TrackedSales::GAP_CHECK]['fix']);
        self::assertSame(TrackedSales::GAP_CHECK, $answer['issues'][0]);

        $withoutGap = HealthCheck::answer(ExportReader::read($export), 'USD', 'account', null);
        self::assertLessThan($withoutGap['score'], $answer['score']);

        // Late sales: the same counts on dates that end this week.
        self::assertStringContainsString('may still arrive', (string) TrackedSales::gapCheck($m, true, 'Google Ads')['ev']);
    }

    /**
     * "lagging": $400 on 300 of Google's clicks (Prosper202 saw 290), Google
     * 4 conversions, none tracked. "dud": $300, none on either count. While
     * Prosper202's count is in doubt (the dates end this week, or it tracked
     * under half of Google's) the waste check says to review lagging, not to
     * pause it, and names both counts; dud is still to pause.
     *
     * @return array{AccountExport, array<string, mixed>}
     */
    private static function lagging(int $winnerTracked, bool $withDud = true): array
    {
        $export = "Keyword report\n\"November 1, 2026 - November 30, 2026\"\n"
            . "Campaign,Ad group,Keyword,Match type,Status,Impr.,Clicks,Cost,Conversions\n"
            . "Shop,Main,lagging,Exact match,Enabled,1000,300,400.00,4\n"
            . "Shop,Main,winner,Exact match,Enabled,1000,300,100.00,20\n"
            . ($withDud ? "Shop,Main,dud,Exact match,Enabled,1000,100,300.00,0\n" : '');
        $tracked = [
            ['name' => 'lagging', 'clicks' => 290, 'conversions' => 0, 'revenue' => 0.0],
            ['name' => 'winner', 'clicks' => 290, 'conversions' => $winnerTracked, 'revenue' => 0.0],
            ['name' => 'dud', 'clicks' => 100, 'conversions' => 0, 'revenue' => 0.0],
        ];
        $d = ExportReader::read($export);

        return [$d, TrackedSales::apply($d, $tracked, [], self::same(...))];
    }

    /** @return array<string, array<string, mixed>> */
    private static function laggingChecks(int $winnerTracked, bool $late, bool $withDud = true): array
    {
        [$d, $m] = self::lagging($winnerTracked, $withDud);

        return self::checks(HealthCheck::answer($d, 'USD', 'account', $m, TrackedSales::gapCheck($m, $late, 'Google Ads'), $late));
    }

    public function testAKeywordGoogleCreditsIsToPauseWhenTheTrackedCountIsSure(): void
    {
        // The dates ended long ago and Prosper202 tracked 20 of Google's 24.
        $checks = self::laggingChecks(20, false);
        self::assertSame('pass', $checks[TrackedSales::GAP_CHECK]['status']);
        $kw = $checks['kw-waste'];
        self::assertSame('fix', $kw['status']);
        self::assertSame(['lagging (exact): $400, Shop > Main', 'dud (exact): $300, Shop > Main'], $kw['items']);
        self::assertSame("Shop\tMain\tlagging\texact\nShop\tMain\tdud\texact", $kw['copy']);
        self::assertSame(700.0, $kw['money']);
        self::assertSame('no_conversions', $kw['money_kind']);
        self::assertStringStartsWith('Pause them', (string) $kw['fix']);
        self::assertStringNotContainsString('review first', (string) $kw['fix']);
    }

    public function testAKeywordGoogleCreditsIsToReviewWhileSalesMayStillArrive(): void
    {
        $checks = self::laggingChecks(20, true);
        self::assertSame('review', $checks[TrackedSales::GAP_CHECK]['status'], 'the gap passes; only the dates are recent');
        $kw = $checks['kw-waste'];
        self::assertSame('fix', $kw['status'], 'dud, with no conversions on either count, is still to pause');
        self::assertSame([
            'dud (exact): $300, Shop > Main',
            'lagging (exact): $400, Shop > Main (review first: 0 tracked; Google counted 4)',
        ], $kw['items']);
        self::assertSame("Shop\tMain\tdud\texact", $kw['copy'], 'only what is to pause goes to the paste list');
        self::assertSame(300.0, $kw['money']);
        self::assertStringContainsString('Google counted conversions on 1 more keyword with none tracked; it is to review first.', (string) $kw['evidence']);
        self::assertStringContainsString('the dates end within the last 7 days, so sales from those days may still arrive.', (string) $kw['fix']);
        self::assertStringNotContainsString('under half', (string) $kw['fix']);

        $only = self::laggingChecks(20, true, false)['kw-waste'];
        self::assertSame('review', $only['status']);
        self::assertSame(['lagging (exact): $400, Shop > Main (review first: 0 tracked; Google counted 4)'], $only['items']);
        self::assertNull($only['copy']);
        self::assertSame(400.0, $only['money']);
        self::assertSame('spend_affected', $only['money_kind']);
        self::assertStringStartsWith('Don’t pause it yet: Google counted conversions on it that Prosper202 has not tracked, and the dates end within the last 7 days', (string) $only['fix']);
    }

    public function testAKeywordGoogleCreditsIsToReviewWhenTheTrackedSalesFallFarShort(): void
    {
        // The dates ended long ago; Prosper202 tracked 9 of Google's 24.
        $checks = self::laggingChecks(9, false);
        self::assertSame('fix', $checks[TrackedSales::GAP_CHECK]['status']);
        $kw = $checks['kw-waste'];
        self::assertSame('fix', $kw['status']);
        self::assertSame([
            'dud (exact): $300, Shop > Main',
            'lagging (exact): $400, Shop > Main (review first: 0 tracked; Google counted 4)',
        ], $kw['items']);
        self::assertSame("Shop\tMain\tdud\texact", $kw['copy']);
        self::assertStringContainsString('Prosper202 tracked under half of the conversions Google counted on the rows matched.', (string) $kw['fix']);
        self::assertStringNotContainsString('may still arrive', (string) $kw['fix']);

        self::assertSame('review', self::laggingChecks(9, false, false)['kw-waste']['status']);
    }

    public function testDatesEndingThisWeekAskForAReviewBeforeAnythingIsPaused(): void
    {
        $d = self::export();
        $m = TrackedSales::apply($d, self::KEYWORDS, [], self::same(...));
        // 1 of Google's 7 on the matched keywords, but under 5 of Google's is a handful: not a gap.
        self::assertSame('pass', TrackedSales::gapCheck(['matched' => ['rows' => 2, 'level' => 'keywords', 'google_conversions' => 4.0, 'tracked_conversions' => 0.0]] + $m, false, 'Google Ads')['s']);
        $late = TrackedSales::gapCheck(['matched' => ['rows' => 2, 'level' => 'keywords', 'google_conversions' => 4.0, 'tracked_conversions' => 0.0]] + $m, true, 'Google Ads');
        self::assertSame('warn', $late['s']);
        self::assertStringContainsString('The dates end within the last 7 days, so sales from those days may still arrive.', (string) $late['ev']);
    }
}
