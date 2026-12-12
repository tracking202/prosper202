<?php

declare(strict_types=1);

namespace Tests\AccountHealth;

use PHPUnit\Framework\TestCase;
use Prosper202\AccountHealth\AccountAudit;
use Prosper202\AccountHealth\ExportReader;
use Prosper202\AccountHealth\HealthCheck;
use Prosper202\AccountHealth\TrackedSales;
use Prosper202\AccountHealth\ZeroSales;

/**
 * Which rows spent with no sales by more than chance (ZeroSales), measured
 * by seeded simulation: keywords that all sell alike are flagged in at most
 * about the false discovery rate of exports, a keyword that does not sell
 * at all is still found, and a keyword Prosper202 saw part of the clicks of
 * is expected that part of the sales. The reference rule (twice the average
 * cost per conversion with none) is run beside it on the same exports.
 */
final class ZeroSalesTest extends TestCase
{
    /** A Poisson draw from mt_rand (Knuth), for rates up to about 30. */
    private static function poisson(float $lambda): int
    {
        $limit = exp(-$lambda);
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= mt_rand() / mt_getrandmax();
        } while ($p > $limit);

        return $k - 1;
    }

    /**
     * A keyword report: one row per [cost, conversions, clicks].
     *
     * @param list<array{float, int, int}> $rows
     */
    private static function keywordReport(array $rows): string
    {
        $out = "Keyword report\n\"November 1, 2026 - November 30, 2026\"\nCampaign,Ad group,Keyword,Match type,Status,Impr.,Clicks,Cost,Conversions\n";
        foreach ($rows as $i => [$cost, $conv, $clicks]) {
            $out .= 'Shop,Main,keyword ' . ($i + 1) . ',Exact match,Enabled,1000,' . $clicks . ',' . number_format($cost, 2, '.', '') . ",$conv\n";
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> the audit's results by id */
    private static function audit(string $export, bool $reference): array
    {
        return array_column((new AccountAudit('$', referenceRules: $reference))->audit(ExportReader::read($export))['results'], null, 'id');
    }

    private static function flagged(array $result): int
    {
        return $result['s'] === 'fail' ? count(explode("\n", (string) $result['copy'])) : 0;
    }

    /**
     * 200 keywords at $250 each, every one selling at 2.5 per $250 (a $100
     * cost per sale). Twice the average with none flags the ones chance left
     * at 0: about 200 e^-2.5 = 16 of them, $4,000 called waste, in every
     * export. Held to chance across the 200, none is flagged in nearly all.
     */
    public function testTwoHundredKeywordsThatSellAlikeAreNotCalledWaste(): void
    {
        mt_srand(618);
        $exports = 20;
        $oldFlags = $oldMoney = 0.0;
        $newFlagged = 0;
        for ($e = 0; $e < $exports; $e++) {
            $rows = [];
            for ($i = 0; $i < 200; $i++) {
                $rows[] = [250.0, self::poisson(2.5), 100];
            }
            $export = self::keywordReport($rows);
            $old = self::audit($export, true)['kw-waste'];
            $oldFlags += self::flagged($old);
            $oldMoney += (float) ($old['money'] ?? 0);
            $new = self::audit($export, false)['kw-waste'];
            $newFlagged += self::flagged($new) > 0 ? 1 : 0;
        }

        self::assertGreaterThan(12.0, $oldFlags / $exports, 'the reference rule flags about 16 a time');
        self::assertGreaterThan(3000.0, $oldMoney / $exports, 'and calls about $4,000 waste');
        self::assertLessThanOrEqual(1, $newFlagged, "keywords that sell alike flagged in $newFlagged of $exports exports");
    }

    /**
     * The false alarm rate across many exports, on ZeroSales itself: the
     * share of exports with any row flagged when every row sells alike stays
     * at or under the false discovery rate (with room for 400 draws' error).
     */
    public function testExportsWithAnyFalseFlagStayAtTheFalseDiscoveryRate(): void
    {
        mt_srand(4618);
        // At 4 a row (e^-4, about 2%, of none each) unadjusted p-values under
        // 5% would flag one in nearly every export of 200; held to the FDR, few.
        foreach ([[200, 2.5], [200, 4.0], [20, 8.0], [50, 1.0]] as [$n, $lambda]) {
            $any = 0;
            $trials = 400;
            for ($t = 0; $t < $trials; $t++) {
                $rows = [];
                for ($i = 0; $i < $n; $i++) {
                    $rows[] = ['cost' => 100.0, 'cover' => 1.0, 'sales' => (float) self::poisson($lambda), 'group' => 'google', 'test' => true];
                }
                $any += ZeroSales::judge($rows)['flagged'] > 0 ? 1 : 0;
            }
            self::assertLessThanOrEqual(ZeroSales::FDR + 0.015, $any / $trials, "$n rows at $lambda each: any flagged in $any of $trials");
        }
    }

    /**
     * Power: among 50 keywords selling 3 per $100, one that spent $500 and
     * cannot sell (15 expected) is flagged in nearly every export, and its
     * money is under its spend.
     */
    public function testAKeywordThatCannotSellIsStillFound(): void
    {
        mt_srand(9618);
        $found = 0;
        $trials = 200;
        for ($t = 0; $t < $trials; $t++) {
            $rows = [['cost' => 500.0, 'cover' => 1.0, 'sales' => 0.0, 'group' => 'google', 'test' => true]];
            for ($i = 0; $i < 50; $i++) {
                $rows[] = ['cost' => 100.0, 'cover' => 1.0, 'sales' => (float) self::poisson(3.0), 'group' => 'google', 'test' => true];
            }
            $j = ZeroSales::judge($rows);
            if ($j['rows'][0]['flagged']) {
                $found++;
                self::assertLessThan(500.0, $j['rows'][0]['money']);
                self::assertGreaterThan(0.0, $j['rows'][0]['money']);
            }
        }
        self::assertGreaterThanOrEqual(0.95 * $trials, $found, "found in $found of $trials");
    }

    /**
     * A keyword Prosper202 saw 55% of the clicks of is expected 55% of the
     * sales: 0 tracked on $300 where the others sell 3 per $100 is 9 expected
     * at full coverage (flagged) and 4.95 at 55% (not).
     */
    public function testAKeywordIsExpectedTheShareOfSalesItsTrackedClicksCanCarry(): void
    {
        $rows = [];
        for ($i = 1; $i <= 20; $i++) {
            $rows[$i] = ['cost' => 100.0, 'cover' => 1.0, 'sales' => 3.0, 'group' => 'prosper202', 'test' => true];
        }
        $full = ZeroSales::judge([0 => ['cost' => 300.0, 'cover' => 1.0, 'sales' => 0.0, 'group' => 'prosper202', 'test' => true]] + $rows);
        $part = ZeroSales::judge([0 => ['cost' => 300.0, 'cover' => 0.55, 'sales' => 0.0, 'group' => 'prosper202', 'test' => true]] + $rows);

        self::assertEqualsWithDelta(9.0, $full['rows'][0]['expected'], 1e-9);
        self::assertEqualsWithDelta(4.95, $part['rows'][0]['expected'], 1e-9);
        self::assertTrue($full['rows'][0]['flagged']);
        self::assertFalse($part['rows'][0]['flagged']);
        self::assertSame(0, $part['flagged']);

        // Every row alike: alpha is the bound, and the money is spend less
        // its likely worth, cost × 9 / (10 + 9).
        self::assertSame(['prosper202' => ZeroSales::ALPHA_MAX], $full['alpha']);
        self::assertEqualsWithDelta(300.0 * 9 / 19, $full['rows'][0]['money'], 1e-9);
    }

    /**
     * The same, end to end through TrackedSales: 20 keywords Prosper202 saw
     * every click of selling 3 each, and one on $300 with 0 tracked. Seen in
     * full it is flagged; seen on 55 of its 100 clicks it is not, while the
     * reference rule ($300 is over twice the $33 average) flags it either way.
     */
    public function testCoverageReachesTheWasteCheckThroughTrackedSales(): void
    {
        $rows = [[300.0, 2, 100]];
        $tracked = [];
        for ($i = 2; $i <= 21; $i++) {
            $rows[] = [100.0, 3, 100];
            $tracked[] = ['name' => "keyword $i", 'clicks' => 100, 'conversions' => 3, 'revenue' => 0.0];
        }
        $export = self::keywordReport($rows);
        $kwWaste = static function (int $seen) use ($export, $tracked): array {
            $d = ExportReader::read($export);
            $m = TrackedSales::apply($d, [['name' => 'keyword 1', 'clicks' => $seen, 'conversions' => 0, 'revenue' => 0.0], ...$tracked], [], static fn (string $s): string => $s);
            self::assertSame(21, $m['keywords']['matched']);

            return array_column(HealthCheck::answer($d, 'USD', 'account', $m, TrackedSales::gapCheck($m, 'Google Ads'))['checks'], null, 'id')['kw-waste'];
        };

        $full = $kwWaste(100);
        self::assertSame('fix', $full['status']);
        self::assertSame('prosper202', $full['judged_on']);
        self::assertStringContainsString('keyword 1 (exact): $300, 0 conversions where 9.0 were expected', implode("\n", $full['items']));
        self::assertSame('likely_waste', $full['money_kind']);
        self::assertLessThan(300.0, $full['money']);

        $part = $kwWaste(55);
        self::assertSame('pass', $part['status'], (string) $part['evidence']);

        $d = ExportReader::read($export);
        TrackedSales::apply($d, [['name' => 'keyword 1', 'clicks' => 55, 'conversions' => 0, 'revenue' => 0.0], ...$tracked], [], static fn (string $s): string => $s);
        TrackedSales::counts($d, true);
        $reference = array_column((new AccountAudit('$', referenceRules: true))->audit($d)['results'], null, 'id')['kw-waste'];
        self::assertSame('fail', $reference['s'], 'the reference rule calls it waste at 55%');
    }

    public function testBenjaminiHochbergRejectsUpToTheLargestRankUnderItsLine(): void
    {
        // m = 5, q = 0.05: lines 0.01, 0.02, 0.03, 0.04, 0.05.
        $p = ['a' => 0.03, 'b' => 0.001, 'c' => 0.5, 'd' => 0.04, 'e' => 0.2];
        self::assertSame(['b' => true], ZeroSales::benjaminiHochberg($p, 0.05), '0.03 is over its line of 0.02');
        $p['e'] = 0.039;
        // Step-up: 0.04 at rank 4 is under its line, so every smaller p goes with it (0.03 included).
        self::assertEqualsCanonicalizing(['a', 'b', 'd', 'e'], array_keys(ZeroSales::benjaminiHochberg($p, 0.05)));
        self::assertSame([], ZeroSales::benjaminiHochberg([], 0.05));
    }

    public function testAGroupWithNoSalesTestsNothingAndBadInputIsRefused(): void
    {
        $j = ZeroSales::judge([['cost' => 10.0, 'cover' => 1.0, 'sales' => 0.0, 'group' => 'google', 'test' => true]]);
        self::assertSame(0, $j['tested']);
        $this->expectException(\InvalidArgumentException::class);
        ZeroSales::judge([['cost' => NAN, 'cover' => 1.0, 'sales' => 0.0, 'group' => 'google', 'test' => true]]);
    }
}
