<?php

declare(strict_types=1);

namespace Tests\Click\Filter;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\Filter\AddressRange;
use Prosper202\Click\Filter\CrawlerRanges;
use Tests\Support\Property;

/**
 * The built-in crawler ranges as a list of intervals
 * (documentation/invariants/click.md, CLICK-10 and CLICK-11): thirteen
 * disjoint blocks of IPv4, asked of the address a click is compared by
 * everywhere else in the filter (AddressRange::packedForMatch()), so the
 * click path and the address test cannot answer differently for one visitor.
 * tests/proofs/click/crawler_ranges.py proves the comparisons equal to these
 * intervals for every 32-bit address; this ties that model to the code at
 * every boundary.
 */
final class CrawlerRangesInvariantTest extends TestCase
{
    /** [first, last], ascending. The third and fourth touch: MSN ends where Level 3 begins. */
    private const INTERVALS = [
        [637534208, 654311423], [1089052672, 1089060863], [1093926912, 1094189055], [1094189056, 1094451199],
        [1123631104, 1123639295], [1208926208, 1208942591], [1209925632, 1209991167], [1241907200, 1241972735],
        [3475898368, 3475963903], [3512041472, 3512074239], [3515031552, 3515039743], [3633393664, 3633397759],
        [3640418304, 3640426495],
    ];

    public function testTheIntervalsAreAscendingAndDisjoint(): void
    {
        $previousLast = -1;
        foreach (self::INTERVALS as [$first, $last]) {
            self::assertLessThanOrEqual($last, $first);
            self::assertGreaterThan($previousLast, $first);
            self::assertGreaterThanOrEqual(0, $first);
            self::assertLessThanOrEqual(0xFFFFFFFF, $last);
            $previousLast = $last;
        }
    }

    public function testEveryBoundaryIsFilteredExactlyWhenAnIntervalHoldsIt(): void
    {
        $points = [0, 1, 0x7FFFFFFF, 0x80000000, 0xFFFFFFFE, 0xFFFFFFFF];
        foreach (self::INTERVALS as [$first, $last]) {
            array_push($points, $first - 1, $first, $first + 1, intdiv($first + $last, 2), $last - 1, $last, $last + 1);
        }
        $checked = Property::exhaust(
            'contains(a) iff an interval holds a, whether a is written as IPv4 or as IPv4-mapped IPv6',
            $points,
            static function (int $n): void {
                $held = false;
                foreach (self::INTERVALS as [$first, $last]) {
                    $held = $held || ($n >= $first && $n <= $last);
                }
                $ipv4 = (string) long2ip($n);
                self::assertSame($held, CrawlerRanges::contains($ipv4), $ipv4);
                self::assertSame($held, CrawlerRanges::contains('::ffff:' . $ipv4), '::ffff:' . $ipv4);
                // What the address test asks (ClickFilterTester): the matched form, printed.
                $asTested = (string) inet_ntop((string) AddressRange::packedForMatch('::ffff:' . $ipv4));
                self::assertSame($held, CrawlerRanges::contains($asTested));
            }
        );

        self::assertSame(6 + 13 * 7, $checked);
    }

    public function testNothingElseIsACrawler(): void
    {
        foreach (['', 'nope', '2001:db8::1', '::1', '::', '2607:f8b0:4005:805::200e', '66.249.64', '66.249.64.1/24', ' 66.249.64.1'] as $address) {
            self::assertFalse(CrawlerRanges::contains($address), $address);
        }
    }
}
