<?php

declare(strict_types=1);

namespace Tests\Rotator;

use PHPUnit\Framework\TestCase;
use Tests\Support\Property;

/**
 * getSplitTestValue() gives each destination exactly its weight's share of
 * the draws, proved by running the function's own text on every draw it
 * can make (documentation/invariants/rotator.md, ROTATOR-01 and ROTATOR-02).
 *
 * The function draws once, mt_rand(1, total). Its text is taken from
 * connect2.php and evaluated in a namespace of its own, where mt_rand()
 * is this test's: it hands out the draw the test names and records the
 * range asked for. So for a list of weights the test runs every draw from
 * 1 to the total and counts where each lands; with a uniform draw (PHP's
 * mt_rand() over a range, which SplitTestValueTest samples) a destination
 * is chosen with probability weight / total, with no rounding.
 */
final class SplitSelectionExhaustiveTest extends TestCase
{
    private const NS = 'Tests\\Rotator\\SplitSelectionExhaustive';

    /** Totals up to this have every draw run; 1000 is the largest the API and the page write (ten at 100). */
    private const EVERY_DRAW_UP_TO = 2000;

    /** How many lists had a total too large to run every draw of. */
    private static int $pastEveryDraw = 0;

    public static function setUpBeforeClass(): void
    {
        if (function_exists(self::NS . '\\getSplitTestValue')) {
            return;
        }
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/202-config/connect2.php');
        $found = preg_match('/^function getSplitTestValue\(array \$values\)\n\{\n.*?^\}\n/ms', $src, $m);
        self::assertSame(1, $found, 'getSplitTestValue() not found in connect2.php');
        self::assertSame(1, substr_count($m[0], 'mt_rand('), 'the chooser no longer draws once with mt_rand()');
        eval('namespace ' . self::NS . ';'
            . ' function mt_rand(int $min, int $max): int {'
            . ' $GLOBALS["p202SplitDraw"]["asked"][] = [$min, $max]; return $GLOBALS["p202SplitDraw"]["next"]; }'
            . ' ' . $m[0]);
    }

    /** The share a stored weight takes: its whole number when it is one above 0, else none. */
    private static function share(mixed $weight): int
    {
        return is_numeric($weight) && (int) $weight > 0 ? (int) $weight : 0;
    }

    /**
     * Every draw of one list: each destination must take exactly its share.
     *
     * @param list<array<string, mixed>> $arms
     */
    private static function assertEveryDrawLandsByWeight(array $arms): void
    {
        $choose = self::NS . '\\getSplitTestValue';
        $shares = array_map(static fn (array $arm): int => self::share($arm['weight'] ?? null), $arms);
        $total = array_sum($shares);
        if ($total === 0) {
            $GLOBALS['p202SplitDraw'] = ['next' => 1, 'asked' => []];
            self::assertSame(0, $choose($arms), 'with no weight above 0 the first destination takes the visit');
            self::assertSame([], $GLOBALS['p202SplitDraw']['asked'], 'and nothing is drawn');

            return;
        }
        if ($total > self::EVERY_DRAW_UP_TO) {
            self::$pastEveryDraw++;
            self::assertTheEdgesOfEachShareLandInIt($arms, $shares, $total);

            return;
        }
        $landed = array_fill(0, count($arms), 0);
        for ($draw = 1; $draw <= $total; $draw++) {
            $GLOBALS['p202SplitDraw'] = ['next' => $draw, 'asked' => []];
            $key = $choose($arms);
            if ($GLOBALS['p202SplitDraw']['asked'] !== [[1, $total]]) {
                self::fail('the chooser drew from ' . json_encode($GLOBALS['p202SplitDraw']['asked']) . ", not once from 1 to $total");
            }
            if (!is_int($key) || !isset($landed[$key])) {
                self::fail("draw $draw of $total chose " . var_export($key, true) . ', which is no destination');
            }
            $landed[$key]++;
        }
        self::assertSame($shares, $landed, 'each destination takes exactly its weight of the draws');
    }

    /**
     * A total too large to run every draw of ("9e9" is a weight of nine
     * billion): the first and last draw of each share land in it. Not every
     * draw, so not the proof the small totals get.
     *
     * @param list<array<string, mixed>> $arms
     * @param list<int> $shares
     */
    private static function assertTheEdgesOfEachShareLandInIt(array $arms, array $shares, int $total): void
    {
        $choose = self::NS . '\\getSplitTestValue';
        $from = 1;
        foreach ($shares as $key => $share) {
            foreach ($share === 0 ? [] : [$from, $from + $share - 1] as $draw) {
                $GLOBALS['p202SplitDraw'] = ['next' => $draw, 'asked' => []];
                $chosen = $choose($arms);
                if ($chosen !== $key || $GLOBALS['p202SplitDraw']['asked'] !== [[1, $total]]) {
                    self::fail("draw $draw of $total chose " . var_export($chosen, true) . ", not destination $key");
                }
            }
            $from += $share;
        }
    }

    public function testEveryDrawOfEveryListOfUpToFourWeightsLandsByWeight(): void
    {
        // What a weight column has held: numbers as text and as numbers, 0,
        // blank, NULL, text, a negative, a fraction, a sign, an exponent.
        $weights = ['0', '1', '2', '5', 3, '', null, 'abc', '-4', '2.9', '+2', ' 3', '1e1'];
        $lists = static function () use ($weights): iterable {
            foreach ([1, 2, 3, 4] as $length) {
                $at = array_fill(0, $length, 0);
                while (true) {
                    yield array_map(static fn (int $i): array => ['weight' => $weights[$i]], $at);
                    for ($p = $length - 1; $p >= 0 && ++$at[$p] === count($weights); $p--) {
                        $at[$p] = 0;
                    }
                    if ($p < 0) {
                        break;
                    }
                }
            }
        };

        $checked = Property::exhaust(
            'each destination is chosen by exactly its weight of the draws from 1 to the total',
            $lists(),
            static function (array $arms): void {
                self::assertEveryDrawLandsByWeight($arms);
            }
        );

        self::assertSame(13 + 13 ** 2 + 13 ** 3 + 13 ** 4, $checked);
        self::assertSame(0, self::$pastEveryDraw, 'every draw of every list was run');
    }

    public function testEveryWeightTheColumnCanHoldInAsciiTakesItsShareBesideAnother(): void
    {
        // 202_rotator_rules_redirects.weight is char(3): every text of up to
        // three printable ASCII characters, beside a destination weighted 1.
        $texts = static function (): iterable {
            yield '';
            for ($a = 0x20; $a <= 0x7E; $a++) {
                yield chr($a);
                for ($b = 0x20; $b <= 0x7E; $b++) {
                    yield chr($a) . chr($b);
                    for ($c = 0x20; $c <= 0x7E; $c++) {
                        yield chr($a) . chr($b) . chr($c);
                    }
                }
            }
        };

        $before = self::$pastEveryDraw;
        $checked = Property::exhaust(
            'a stored weight takes its whole number of draws, and none when it is no number above 0',
            $texts(),
            static function (string $weight): void {
                self::assertEveryDrawLandsByWeight([['weight' => $weight], ['weight' => '1']]);
            }
        );

        self::assertSame(1 + 95 + 95 ** 2 + 95 ** 3, $checked);
        // A digit, e or E, and an exponent: "2e3" to "9e3" and "1e4" to "9e9", 8 * 2 + 9 * 2 * 6
        // texts whose total is past every draw. Only their edges were run.
        self::assertSame(124, self::$pastEveryDraw - $before);
    }

    public function testADestinationWithNoWeightKeyTakesNoShare(): void
    {
        self::assertEveryDrawLandsByWeight([[], ['weight' => '4'], ['weight' => '1']]);
    }
}
