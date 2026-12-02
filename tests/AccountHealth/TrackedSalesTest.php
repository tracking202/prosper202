<?php

declare(strict_types=1);

namespace Tests\AccountHealth;

use PHPUnit\Framework\TestCase;
use Prosper202\AccountHealth\AccountExport;
use Prosper202\AccountHealth\ExportReader;
use Prosper202\AccountHealth\TrackedSales;

/**
 * What TrackedSales puts in place of Google's conversion count, and what it
 * leaves: a keyword text in two places, a keyword Prosper202 saw no click
 * on, and a campaign some of whose spending keywords were not matched all
 * keep Google's count, and the answer says how much of each was matched.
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
        ['name' => 'gutter cleaning', 'clicks' => 3, 'conversions' => 1, 'revenue' => 50.0],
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

    public function testKeywordsTakeTrackedSalesOnlyWhereTheMatchIsOneRow(): void
    {
        $d = self::export();
        self::assertSame(10.0, $d->conv, 'Google counted 10');

        $m = TrackedSales::apply($d, self::KEYWORDS, [], self::same(...));

        self::assertSame([
            'matched' => 2,
            'in_several_places' => 2,
            'not_found' => 1,
            'matched_spend_share' => 0.5,
            'not_found_by_spend' => [],
        ], $m['keywords']);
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
    }

    public function testCampaignsSumTheirKeywordsOnlyWhenEverySpendingOneWasMatched(): void
    {
        $d = self::export();
        $m = TrackedSales::apply($d, self::KEYWORDS, [['name' => 'Brand', 'clicks' => 4, 'conversions' => 6, 'revenue' => 10.0]], self::same(...));

        self::assertSame(['matched_by_utm_campaign' => 0, 'matched_by_keywords' => 1, 'not_matched' => 1], $m['campaigns']);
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
        self::assertSame(['account' => 'mixed', 'campaigns' => 'mixed', 'keywords' => 'mixed', 'search_terms' => 'google'], $m['judged_on']);
    }

    public function testAUtmCampaignOfTheSameNameGivesTheCampaignItsSales(): void
    {
        $d = self::export();
        $m = TrackedSales::apply($d, self::KEYWORDS, [['name' => '  ROOF ', 'clicks' => 2, 'conversions' => 5, 'revenue' => 500.0]], self::same(...));

        self::assertSame(['matched_by_utm_campaign' => 1, 'matched_by_keywords' => 1, 'not_matched' => 0], $m['campaigns']);
        self::assertSame(5.0, $d->campaigns[0]->conv);
        self::assertSame('prosper202', $m['judged_on']['campaigns']);
        self::assertSame('mixed', $m['judged_on']['keywords']);
    }

    public function testAKeywordWithNoTrackedClickKeepsGooglesCountAndIsListedBySpend(): void
    {
        $d = self::export();
        $m = TrackedSales::apply($d, [], [], self::same(...));

        self::assertSame(0, $m['keywords']['matched']);
        self::assertSame(['[roof leak]', 'gutter cleaning'], $m['keywords']['not_found_by_spend']);
        self::assertSame(10.0, $d->conv);
        self::assertSame(['account' => 'google', 'campaigns' => 'google', 'keywords' => 'google', 'search_terms' => 'google'], $m['judged_on']);
    }

    public function testTheTextIsCleanedAsProsper202CleanedItsKeywords(): void
    {
        $d = self::export();
        $clean = static fn (string $s): string => str_replace('roof leak', 'roof leek', $s);
        $m = TrackedSales::apply($d, [['name' => 'roof leek', 'clicks' => 1, 'conversions' => 3, 'revenue' => 0.0]], [], $clean);

        self::assertSame(1, $m['keywords']['matched']);
        self::assertSame(3.0, $d->keywords[0]->conv);
    }

    public function testWhichLevelEachCheckIsJudgedOn(): void
    {
        $levels = ['account' => 'prosper202', 'campaigns' => 'mixed', 'keywords' => 'prosper202', 'search_terms' => 'google'];

        self::assertSame('prosper202', TrackedSales::judgedOn('conv-any', $levels));
        self::assertSame('mixed', TrackedSales::judgedOn('camp-zero', $levels));
        self::assertSame('mixed', TrackedSales::judgedOn('value', $levels));
        self::assertSame('prosper202', TrackedSales::judgedOn('kw-waste', $levels));
        self::assertSame('mixed', TrackedSales::judgedOn('st-waste', $levels));
        self::assertSame('google', TrackedSales::judgedOn('st-share', $levels));
        self::assertNull(TrackedSales::judgedOn('rsa-count', $levels), 'a check that reads no conversions');
        self::assertSame('google', TrackedSales::judgedOn('kw-waste', null), 'with no source named, Google\'s count');
    }
}
