<?php

declare(strict_types=1);

namespace Tests\Conversion\Ledger;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\ReversalException;
use Prosper202\Conversion\Ledger\ReversalLimit;

/**
 * MONEY-19 (documentation/invariants/money.md): how much of a sale a
 * reversal takes back is one rule, ReversalLimit, and every path asks it.
 */
final class ReversalLimitTest extends TestCase
{
    /** Every asked amount (none, and -12..12 units) against every remaining 0..10, capped and not. */
    public function testItNeverTakesMoreThanIsLeftAndRefusesOnlyWhatItMayNotCap(): void
    {
        $checked = 0;
        foreach ([null, ...range(-12, 12)] as $asked) {
            foreach (range(0, 10) as $left) {
                $want = $asked === null ? $left : abs($asked);
                self::assertSame(min($want, $left), ReversalLimit::take($asked, $left, true, 'S'), "capped: $asked of $left");
                try {
                    self::assertSame($want, ReversalLimit::take($asked, $left, false, 'S'), "$asked of $left");
                    self::assertLessThanOrEqual($left, $want, "$asked of $left was taken");
                } catch (ReversalException $e) {
                    self::assertGreaterThan($left, $want, "$asked of $left was refused");
                    self::assertSame([ReversalException::CONFLICT, ReversalException::EXCEEDS_SALE], [$e->kind, $e->reason]);
                    self::assertSame(\Prosper202\Conversion\Ledger\Amount::fromUnits($left), $e->remaining);
                }
                $checked++;
            }
        }
        self::assertSame(26 * 11, $checked);
    }

    public function testTheRefusalNamesTheSaleWhatIsLeftAndWhatWasAsked(): void
    {
        try {
            ReversalLimit::take(-1000000, 300000, false, 'Conversion 4 (transaction id "S") on click 9', 'EUR');
            self::fail('refused nothing');
        } catch (ReversalException $e) {
            self::assertSame('Conversion 4 (transaction id "S") on click 9 has 3.00000 EUR left to reverse, and this reversal'
                . ' states 10.00000 EUR. Send at most 3.00000, or no amount to reverse all that is left. Nothing was recorded.', $e->getMessage());
        }
    }

    public function testWhatIsLeftIsTheSaleLessItsReversalsAndNeverBelowZero(): void
    {
        self::assertSame(700, ReversalLimit::remaining(1000, [-100, -200]));
        self::assertSame(700, ReversalLimit::remaining(-1000, [100, 200]), 'sizes, whatever the signs');
        self::assertSame(0, ReversalLimit::remaining(1000, [-600, -600]));
        self::assertSame(1000, ReversalLimit::remaining(1000, []));
        $this->expectException(\InvalidArgumentException::class);
        ReversalLimit::take(1, -1, true, 'S');
    }

    /**
     * The rule's shape, `min(abs(asked), left)`, written anywhere else is a
     * second copy of it that can drift (CLAUDE.md #5). Scanned as tokens over
     * the code that records or answers reversals.
     */
    public function testNoOtherCodeCapsAReversalByItself(): void
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        foreach (['202-config', 'api', 'tracking202'] as $dir) {
            $files = new \RecursiveIteratorIterator(\Tests\Support\SourceScan::tree($root . '/' . $dir));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php' || str_ends_with($file->getPathname(), '/Ledger/ReversalLimit.php')) {
                    continue;
                }
                $code = array_values(array_filter(
                    \PhpToken::tokenize((string) file_get_contents($file->getPathname())),
                    static fn (\PhpToken $t): bool => !$t->isIgnorable()
                ));
                foreach ($code as $i => $t) {
                    if (strtolower($t->text) === 'min' && ($code[$i + 1]->text ?? '') === '(' && strtolower($code[$i + 2]->text ?? '') === 'abs') {
                        $found[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $t->line;
                    }
                }
            }
        }
        self::assertSame([], $found, 'cap a reversal with ReversalLimit::take()');
    }
}
