<?php

declare(strict_types=1);

namespace Tests\Report\Waste;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Waste\WasteFixes;
use Prosper202\Report\Waste\WasteModel;
use Prosper202\Report\Waste\WasteScorer;

final class WasteFixesTest extends TestCase
{
    /** Scored rows as WasteScorer::score() gives them; only the fields the lists read. */
    private static function scored(): array
    {
        return [
            self::cut('free stuff', 300.0),
            ['name' => 'cheap flights', 'verdict' => 'waste', 'action' => 'bid_down', 'bid_adjust' => -40, 'overspend' => 120.5],
            ['name' => 'maybe', 'verdict' => 'watch', 'action' => 'cut', 'bid_adjust' => -100, 'overspend' => 30.0],
            ['name' => 'great', 'verdict' => 'winner', 'action' => 'bid_down', 'bid_adjust' => -10, 'overspend' => 0.0],
        ];
    }

    /** @return array<string, mixed> a waste row to cut */
    private static function cut(string $name, float $overspend): array
    {
        return [
            'name' => $name, 'verdict' => 'waste', 'action' => 'cut', 'bid_adjust' => -100, 'overspend' => $overspend,
        ];
    }

    /**
     * A row that converted is never on a list that stops its traffic, on any
     * platform, whatever the breakdown's rows are: it costs many times its
     * target, and it is bid down or cut back, never excluded or paused.
     * Scored by the real scorer, so the rule is held from verdict to line.
     */
    public function testARowThatConvertedIsOnNoListThatStopsItsTraffic(): void
    {
        $row = static fn (string $name, float $cost, float $leads, float $elsewhere = 0.0): array => [
            'id' => crc32($name), 'name' => $name, 'total_clicks' => 10, 'total_cost' => $cost,
            'total_leads' => $leads, 'total_income' => 0.0, 'converted_elsewhere' => $elsewhere,
        ];
        $rows = [
            $row('junk', 1000.0, 0.0),
            $row('sold at a loss', 1000.0, 1.0),
            $row('sold unjudged', 1000.0, 0.0, 1.0),
        ];
        $scored = WasteScorer::fitted(WasteModel::settle(50.0, null, null, 10000.0, 200.0, 0.0), $rows)->score($rows);
        foreach ($scored as $r) {
            self::assertSame('waste', $r['verdict'], $r['name']);
        }
        foreach (['keyword', 'utm_term', 'c1', 'referer', 'country', 'city', 'device_type', 'browser', 'text_ad', 'utm_campaign', 'ip', 'ppc_account', 'landing_page'] as $dimension) {
            $listed = false;
            foreach (WasteFixes::forPlatforms($dimension, $scored, []) as $platform => $fix) {
                foreach ($fix['lists'] as $list) {
                    foreach (explode("\n", $list['text']) as $line) {
                        $listed = $listed || str_contains($line, 'junk');
                        if (!str_contains($line, 'sold')) {
                            continue;
                        }
                        $where = "$dimension, $platform, {$list['title']}: $line";
                        self::assertMatchesRegularExpression('/\t(Bid -[1-9]0?%|Bid -[1-9]5%|Cut budget [1-9][05]?%)$/', $line, $where);
                    }
                }
            }
            self::assertTrue($listed, "$dimension: the row with no sale is still listed");
        }
    }

    public function testNoCutIsListedWhenTheLeftOutClicksWereNotAllChecked(): void
    {
        $scored = [self::cut('free stuff', 300.0), ['name' => 'cheap flights', 'verdict' => 'waste', 'action' => 'bid_down', 'bid_adjust' => -40, 'overspend' => 120.5]];
        $fixes = WasteFixes::forPlatforms('keyword', $scored, [['phrase' => 'free', 'overspend' => 300.0]], null, [], false, true);
        self::assertSame(['Keywords to pause or bid down'], array_column($fixes['google']['lists'], 'title'));
        self::assertSame("cheap flights\tBid -40%", $fixes['google']['lists'][0]['text']);
        self::assertStringContainsString('too many to check for conversions', (string) $fixes['google']['note']);
        self::assertStringContainsString('no keyword targeting', (string) $fixes['meta']['note'], 'the platform\'s own note stands');

        $ips = WasteFixes::forPlatforms('ip', [self::cut('192.0.2.9', 50.0)], [], ['google'], [], false, true);
        self::assertSame([], $ips['google']['lists']);
        self::assertStringContainsString('too many to check for conversions', (string) $ips['google']['note']);
    }

    public function testKinds(): void
    {
        self::assertSame('search', WasteFixes::kindOf('keyword'));
        self::assertSame('placement', WasteFixes::kindOf('c2'));
        self::assertSame('geo', WasteFixes::kindOf('country'));
        self::assertSame('device', WasteFixes::kindOf('browser'));
        self::assertSame('ip', WasteFixes::kindOf('ip'));
        self::assertSame('source', WasteFixes::kindOf('utm_source'));
        self::assertSame('other', WasteFixes::kindOf('landing_page'));
    }

    public function testSearchTermsBecomeNegativesOnSearchPlatformsOnly(): void
    {
        $drains = [['phrase' => 'free', 'overspend' => 310.0]];
        $fixes = WasteFixes::forPlatforms('keyword', self::scored(), $drains);
        self::assertSame(WasteFixes::PLATFORMS, array_keys($fixes));

        $google = $fixes['google'];
        self::assertSame('Google Ads', $google['name']);
        self::assertNull($google['note']);
        self::assertSame(
            ['Negative keywords, exact match', 'Negative keywords, phrase match (words that drain spend)', 'Keywords to pause or bid down'],
            array_column($google['lists'], 'title')
        );
        // Only the cuts become negatives: a keyword worth bidding down still sells.
        self::assertSame('[free stuff]', $google['lists'][0]['text']);
        self::assertSame(300.0, $google['lists'][0]['saves']);
        self::assertSame('"free"', $google['lists'][1]['text']);
        self::assertTrue($google['lists'][1]['overlaps']);
        self::assertSame("free stuff\tPause\ncheap flights\tBid -40%", $google['lists'][2]['text']);
        self::assertSame(420.5, $google['lists'][2]['saves']);
        self::assertSame(2, $google['lists'][2]['count']);

        self::assertStringStartsWith('Microsoft Advertising', $fixes['microsoft']['lists'][0]['where']);
        foreach (['meta', 'tiktok'] as $p) {
            self::assertSame([], $fixes[$p]['lists']);
            self::assertStringContainsString('no keyword targeting', (string) $fixes[$p]['note']);
        }
    }

    /**
     * "[free shoes]" and "\"free shoes\"" are other rows than "free shoes"
     * (a keyword passed with its match type), and all three are one exact
     * negative: listing it would block the row that sells.
     */
    public function testAnExactNegativeNeverBlocksARowThatIsNotCut(): void
    {
        $rows = [
            self::cut('[free shoes]', 200.0),
            self::cut('"free shoes"', 100.0),
            ['name' => 'Free  Shoes', 'verdict' => 'ok', 'action' => null, 'bid_adjust' => null, 'overspend' => 0.0],
            self::cut('free stuff', 300.0),
        ];
        $exact = WasteFixes::forPlatforms('keyword', $rows, [], ['google'])['google']['lists'][0];
        self::assertSame('Negative keywords, exact match', $exact['title']);
        self::assertSame('[free stuff]', $exact['text']);
        self::assertSame([1, 300.0], [$exact['count'], $exact['saves']]);

        // A waste row bid down still sells, and a row never judged is not ours to block.
        $bid = [
            self::cut('[cheap flights]', 50.0),
            ['name' => 'cheap flights', 'verdict' => 'waste', 'action' => 'bid_down', 'bid_adjust' => -40,
                'overspend' => 20.0],
            self::cut('[free trial]', 40.0),
            self::cut('free stuff', 300.0),
        ];
        $unjudged = [['name' => 'FREE TRIAL', 'total_cost' => 0, 'total_leads' => 0]];
        $fixes = WasteFixes::forPlatforms('keyword', $bid, [], ['google'], $unjudged);
        $exact = $fixes['google']['lists'][0];
        self::assertSame('[free stuff]', $exact['text']);
    }

    /**
     * A breakdown cut at its costliest rows has rows nobody judged: a
     * negative that might block one of them is not offered. The keys the
     * caller checks the unread rows against are the exact list's own.
     */
    public function testNoExactNegativesWhenTheRowsPastTheCutWereNotChecked(): void
    {
        $rows = [self::cut('[free shoes]', 200.0), self::cut('free stuff', 300.0)];
        $google = WasteFixes::forPlatforms('keyword', $rows, [], ['google'], [], true)['google']['lists'];
        self::assertNotContains('Negative keywords, exact match', array_column($google, 'title'));
        self::assertContains('Keywords to pause or bid down', array_column($google, 'title'), 'rows still listed');

        $bid = ['name' => 'cheap', 'verdict' => 'waste', 'action' => 'bid_down', 'bid_adjust' => -40,
            'overspend' => 1.0];
        self::assertSame(
            ['free shoes' => true, 'free stuff' => true],
            WasteFixes::exactKeys([...$rows, self::cut('"Free  Shoes"', 1.0), $bid])
        );
        self::assertSame('free shoes', WasteFixes::exactKeyOf("[Free\tShoes]"));
    }

    public function testPeriodsCannotHideAnExactNegativeConflict(): void
    {
        $rows = [self::cut('free shoes.', 200.0), self::cut('free hats', 100.0)];
        $converting = ['name' => 'free shoes', 'verdict' => 'ok', 'action' => null, 'overspend' => 0.0];
        $exact = WasteFixes::forPlatforms('keyword', [...$rows, $converting], [], ['google'])['google']['lists'][0];
        self::assertSame('[free hats]', $exact['text']);
        $exact = WasteFixes::forPlatforms(
            'keyword', $rows, [], ['google'], keptKeys: [WasteFixes::exactKeyOf('free shoes') => true]
        )['google']['lists'][0];
        self::assertSame('[free hats]', $exact['text']);
        self::assertSame(WasteFixes::exactKeyOf('Fifth Ave'), WasteFixes::exactKeyOf('Fifth Ave.'));
    }

    public function testGoogleOperatorTermsAreWithheldFromTheExactPasteList(): void
    {
        $rows = [
            self::cut('site:www.example.com dark chocolate', 300.0),
            self::cut('dark -chocolate', 280.0),
            self::cut('free hats', 100.0),
        ];
        $drains = [['phrase' => 'dark -chocolate', 'overspend' => 280.0], ['phrase' => 'free hats', 'overspend' => 100.0]];
        $fixes = WasteFixes::forPlatforms('keyword', $rows, $drains, ['google']);
        self::assertSame('[free hats]', $fixes['google']['lists'][0]['text']);
        self::assertSame(100.0, $fixes['google']['lists'][0]['saves']);
        self::assertSame('"free hats"', $fixes['google']['lists'][1]['text']);
    }

    public function testGoogleNegativeListsRespectSharedKeywordLimits(): void
    {
        $tenWords = 'one two three four five six seven eight nine ten';
        $eightyChars = str_repeat('é', 80);
        $limits = [
            [$tenWords . ' eleven', 90.0],
            [str_repeat('x', 81), 80.0],
            [$tenWords, 40.0],
            [$eightyChars, 30.0],
        ];
        $rows = array_map(static fn (array $entry): array => self::cut($entry[0], $entry[1]), $limits);
        $drains = array_map(
            static fn (array $entry): array => ['phrase' => $entry[0], 'overspend' => $entry[1]],
            $limits
        );
        [$exact, $phrase] = WasteFixes::forPlatforms('keyword', $rows, $drains, ['google'])['google']['lists'];
        self::assertSame("[{$tenWords}]\n[{$eightyChars}]", $exact['text']);
        self::assertSame([2, 70.0], [$exact['count'], $exact['saves']]);
        self::assertSame("\"{$tenWords}\"\n\"{$eightyChars}\"", $phrase['text']);
        self::assertSame([2, 70.0], [$phrase['count'], $phrase['saves']]);
    }

    public function testGoogleEquivalentTermsUseAnEligibleFormAndCountEveryCoveredRow(): void
    {
        $term = str_repeat('a', 70) . ' fifth ave';
        $valid = self::cut($term, 40.0);
        $covered = self::cut($term . '.', 90.0);
        $unlisted = self::cut(str_repeat('b', 81), 100.0);
        foreach ([[$valid, $covered, $unlisted], [$covered, $unlisted, $valid]] as $rows) {
            $exact = WasteFixes::forPlatforms('keyword', $rows, [], ['google'])['google']['lists'][0];
            self::assertSame("[{$term}]", $exact['text']);
            self::assertSame([1, 130.0], [$exact['count'], $exact['saves']]);
            $vetoed = WasteFixes::forPlatforms(
                'keyword', $rows, [], ['google'], keptKeys: [WasteFixes::exactKeyOf($term) => true]
            )['google']['lists'];
            self::assertNotContains('Negative keywords, exact match', array_column($vetoed, 'title'));
        }
    }

    public function testExactNegativesAreListedOnceWithEveryRowTheyCover(): void
    {
        $rows = [
            self::cut('[free shoes]', 200.0),
            self::cut('"free shoes"', 100.0),
            self::cut('Free Shoes', 50.0),
            self::cut('free stuff', 300.0),
        ];
        $exact = WasteFixes::forPlatforms('keyword', $rows, [], ['google'])['google']['lists'][0];
        self::assertSame("[free shoes]\n[free stuff]", $exact['text']);
        self::assertSame([2, 650.0], [$exact['count'], $exact['saves']]);
    }

    public function testPlacements(): void
    {
        $fixes = WasteFixes::forPlatforms('c1', self::scored(), []);
        self::assertSame('Placement exclusion list', $fixes['google']['lists'][0]['title']);
        self::assertSame('free stuff', $fixes['google']['lists'][0]['text']);
        self::assertSame("cheap flights\tBid -40%", $fixes['google']['lists'][1]['text']);
        self::assertSame('Placements to turn off', $fixes['meta']['lists'][0]['title']);
        self::assertStringStartsWith('Ads Manager', $fixes['meta']['lists'][0]['where']);
    }

    public function testTargetingLinesNameWhatTheyTarget(): void
    {
        $rows = self::scored();
        self::assertSame(
            "Country: free stuff\tExclude\nCountry: cheap flights\tBid -40%",
            WasteFixes::forPlatforms('country', $rows, [], ['google'])['google']['lists'][0]['text']
        );
        self::assertSame(
            "Device: free stuff\t-100%\nDevice: cheap flights\tBid -40%",
            WasteFixes::forPlatforms('device_type', $rows, [], ['microsoft'])['microsoft']['lists'][0]['text']
        );
    }

    public function testIpExclusionsAreForSearchPlatforms(): void
    {
        $fixes = WasteFixes::forPlatforms('ip', self::scored(), []);
        self::assertSame('IP exclusions', $fixes['google']['lists'][0]['title']);
        self::assertSame([], $fixes['tiktok']['lists']);
        self::assertStringContainsString('no IP exclusions', (string) $fixes['tiktok']['note']);
    }

    public function testSourcesAndAdsArePausedOrCutBack(): void
    {
        self::assertSame(
            "free stuff\tPause\ncheap flights\tCut budget 40%",
            WasteFixes::forPlatforms('utm_source', self::scored(), [], ['meta'])['meta']['lists'][0]['text']
        );
        self::assertSame('Campaigns to pause or cut back', WasteFixes::forPlatforms('utm_campaign', self::scored(), [], ['tiktok'])['tiktok']['lists'][0]['title']);
        self::assertSame('Rows to cut or bid down', WasteFixes::forPlatforms('landing_page', self::scored(), [], ['google'])['google']['lists'][0]['title']);
    }

    public function testOnlyTheAskedPlatforms(): void
    {
        self::assertSame(['tiktok', 'google'], array_keys(WasteFixes::forPlatforms('keyword', self::scored(), [], ['tiktok', 'google'])));
    }

    public function testNothingSureEnoughSaysSo(): void
    {
        $rows = array_values(array_filter(self::scored(), static fn (array $r): bool => $r['verdict'] !== 'waste'));
        $fixes = WasteFixes::forPlatforms('c1', $rows, []);
        self::assertSame([], $fixes['google']['lists']);
        self::assertSame('Nothing here is sure enough yet to be called wasting money.', $fixes['google']['note']);
    }

    public function testWasteWithNoNameToPasteSaysSo(): void
    {
        $rows = [self::cut('', 142.0)];
        $fixes = WasteFixes::forPlatforms('country', $rows, [], ['google']);
        self::assertSame([], $fixes['google']['lists']);
        self::assertStringContainsString('no name to paste', (string) $fixes['google']['note']);
    }

    public function testANameCannotRunIntoTheNextLine(): void
    {
        $rows = [
            ['name' => "evil\nterm\t[x]", 'verdict' => 'waste', 'action' => 'cut', 'bid_adjust' => -100, 'overspend' => 5.0],
            ['name' => "\r\n", 'verdict' => 'waste', 'action' => 'cut', 'bid_adjust' => -100, 'overspend' => 5.0],
            self::cut('[]', 5.0),
            ['name' => null, 'verdict' => 'waste', 'action' => 'cut', 'bid_adjust' => -100, 'overspend' => 5.0],
        ];
        $exact = WasteFixes::forPlatforms('keyword', $rows, [['phrase' => "a\"b\u{2028}c", 'overspend' => 1.0]], ['google'])['google']['lists'];
        self::assertSame('[evil term x]', $exact[0]['text']);
        self::assertSame(1, $exact[0]['count']);
        self::assertSame('"ab c"', $exact[1]['text']);
        self::assertSame("evil term [x]\tPause\n[]\tPause", $exact[2]['text']);
    }

    /** A two-column list is pasted into a spreadsheet too: a visitor's formula is written as text, a bid as a number. */
    public function testAFormulaInATwoColumnListIsWrittenAsText(): void
    {
        $rows = [
            self::cut('=HYPERLINK("http://x")', 5.0),
            ['name' => '@SUM(A1)', 'verdict' => 'waste', 'action' => 'bid_down', 'bid_adjust' => -40, 'overspend' => 2.0],
        ];
        $google = array_column(WasteFixes::forPlatforms('keyword', $rows, [], ['google'])['google']['lists'], 'text', 'title');
        self::assertArrayNotHasKey('Negative keywords, exact match', $google);
        self::assertSame("'=HYPERLINK(\"http://x\")\tPause\n'@SUM(A1)\tBid -40%", $google['Keywords to pause or bid down']);
        $device = WasteFixes::forPlatforms('device_type', $rows, [], ['google'])['google']['lists'];
        self::assertStringContainsString("\t-100%", $device[0]['text']);
    }

    public function testOneLine(): void
    {
        self::assertSame('a b c', WasteFixes::oneLine(" a\t\tb\x00\u{2029}c "));
        self::assertSame('ok ok', WasteFixes::oneLine("ok\xffok"));
    }
}
