<?php

declare(strict_types=1);

namespace Tests\Conversion\Ledger;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\Amount;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * What the ledger's integer amounts rely on
 * (documentation/invariants/money.md, MONEY-01 to MONEY-04): writing units
 * and reading them back is the identity, a longer fraction rounds half away
 * from zero as the column does, an integer is read as its digits, and a
 * number of up to five decimals survives being a float.
 */
final class AmountInvariantsTest extends TestCase
{
    /**
     * MONEY-01. fromUnits() writes the whole part with PHP's own integer
     * printing and the fraction as five padded digits, and toUnits() reads
     * the two apart again, so the round trip can only break in the fraction
     * or at the sign: every fraction is run, with wholes at each width's
     * edge, both signs.
     */
    public function testUnitsSurviveTheirDecimalTextForEveryFraction(): void
    {
        $wholes = [0, 1, 9, 10, 99999, 999999, 1000000, 9999999999999];
        $domain = static function () use ($wholes): iterable {
            foreach ($wholes as $whole) {
                for ($fraction = 0; $fraction < 100000; $fraction++) {
                    yield $whole * 100000 + $fraction;
                }
            }
        };
        $checked = Property::exhaust('toUnits(fromUnits(n)) = n, both signs', $domain(), static function (int $units): void {
            foreach ([$units, -$units] as $n) {
                $text = Amount::fromUnits($n);
                if (preg_match('/^-?(0|[1-9]\d*)\.\d{5}$/D', $text) !== 1 || $text === '-0.00000') {
                    throw new \RuntimeException("fromUnits($n) wrote \"$text\"");
                }
                if (Amount::toUnits($text) !== $n) {
                    throw new \RuntimeException("$n was written \"$text\" and read back " . Amount::toUnits($text));
                }
            }
        });
        self::assertSame(count($wholes) * 100000, $checked);
    }

    /** MONEY-01, the widths between the edges. */
    public function testGeneratedUnitsSurviveTheirDecimalText(): void
    {
        Property::forAll(
            'toUnits(fromUnits(n)) = n below 10^18',
            static fn (Randomizer $r): int => $r->getInt(-999999999999999999, 999999999999999999),
            static function (int $n): void {
                self::assertSame($n, Amount::toUnits(Amount::fromUnits($n)));
            },
            2000
        );
    }

    /** Half away from zero at the fifth place, by whole-number arithmetic. */
    private static function rounded(string $whole, string $fraction, bool $negative): int
    {
        $digits = str_pad($fraction, 6, '0');
        $units = (int) $whole * 100000 + (int) substr($digits, 0, 5) + ((int) $digits[5] >= 5 ? 1 : 0);

        return $negative ? -$units : $units;
    }

    /**
     * MONEY-02. Every six-digit fraction, where the rounding is decided,
     * both signs: the sixth digit alone decides, and a tie goes away from
     * zero, as MySQL stores an over-precise value into decimal(11,5)
     * (LedgerMoneyInvariantsIntegrationTest asks the server).
     */
    public function testEverySixDigitFractionRoundsHalfAwayFromZero(): void
    {
        $domain = static function (): iterable {
            for ($f = 0; $f < 1000000; $f++) {
                yield str_pad((string) $f, 6, '0', STR_PAD_LEFT);
            }
        };
        $checked = Property::exhaust('six decimals read into five', $domain(), static function (string $fraction): void {
            foreach ([['7', false], ['0', true]] as [$whole, $negative]) {
                $text = ($negative ? '-' : '') . $whole . '.' . $fraction;
                $want = self::rounded($whole, $fraction, $negative);
                if (Amount::toUnits($text) !== $want) {
                    throw new \RuntimeException("\"$text\" read as " . Amount::toUnits($text) . ", not $want");
                }
            }
        });
        self::assertSame(1000000, $checked);
    }

    /** MONEY-02: digits past the sixth never change the answer. */
    public function testDigitsPastTheSixthDecideNothing(): void
    {
        Property::forAll(
            'toUnits(w.f) depends on the first six decimals only',
            static function (Randomizer $r): array {
                $fraction = '';
                for ($n = $r->getInt(0, 30), $i = 0; $i < $n; $i++) {
                    $fraction .= (string) $r->getInt(0, 9);
                }

                return [(string) $r->getInt(0, 9999999999999), $fraction, $r->getInt(0, 1) === 1];
            },
            static function (array $in): void {
                [$whole, $fraction, $negative] = $in;
                $text = ($negative ? '-' : '') . $whole . ($fraction === '' ? '' : '.' . $fraction);
                self::assertSame(self::rounded($whole, substr($fraction, 0, 6), $negative), Amount::toUnits($text), $text);
            },
            3000
        );
    }

    /**
     * MONEY-03. An integer is its digits. From 10^14 the product with the
     * scale left the integers and the declared return type answered
     * (a TypeError); now the same refusal a string of those digits gets.
     */
    public function testAnIntegerIsReadAsItsDigits(): void
    {
        foreach ([0, 1, -1, 99999, -100000, 9999999999999, -9999999999999, 10000000000000, 92233720368547, 92233720368548,
            -92233720368548, 100000000000000, PHP_INT_MAX, PHP_INT_MIN] as $n) {
            $asInt = $asText = null;
            try {
                $asInt = Amount::toUnits($n);
            } catch (InvalidArgumentException $e) {
                $asInt = $e->getMessage();
            }
            try {
                $asText = Amount::toUnits((string) $n);
            } catch (InvalidArgumentException $e) {
                $asText = $e->getMessage();
            }
            self::assertSame($asText, $asInt, (string) $n);
            if (abs($n) <= 9999999999999) {
                self::assertSame($n * 100000, $asInt);
            } else {
                self::assertIsString($asInt, $n . ' has more than 13 digits and is refused');
            }
        }
    }

    /**
     * MONEY-04. A JSON number of up to five decimals reaches PHP as the
     * nearest double, and is read as the number that was written: the double
     * is within 2^-53 of it, far inside the eighth decimal toUnits() prints
     * a float to. (A float of nine or more decimals within 5e-9 of a tie is
     * not: 1.000004999 reads as 1.00001; the catalogue has it.)
     */
    public function testANumberOfFiveDecimalsSurvivesBeingAFloat(): void
    {
        $max = Amount::columnMaxUnits();
        $check = static function (int $units): void {
            $text = Amount::fromUnits($units);
            self::assertSame($units, Amount::toUnits((float) $text), $text . ' as a float');
            self::assertSame($units, Amount::toUnits(json_decode($text, false, 512, JSON_THROW_ON_ERROR)), $text . ' as JSON');
        };
        foreach ([0, 1, -1, 5, 10000, 30000, 12345612345, $max, -$max, $max - 1, 29, 57, 115] as $units) {
            $check($units);
        }
        Property::forAll(
            'toUnits((float) fromUnits(n)) = n within a row\'s range',
            static fn (Randomizer $r): int => $r->getInt(-$max, $max),
            $check,
            5000
        );
    }

    /**
     * MONEY-06, the bound the API documents: a JSON number of eight or fewer
     * decimals is read as its digits are, within a row's range. Exhaustive
     * over digits 6 to 8 at the wholes and leading digits below, both signs;
     * generated over the rest.
     */
    public function testAJsonNumberOfEightDecimalsIsReadAsItsDigits(): void
    {
        $check = static function (string $text): void {
            self::assertSame(Amount::toUnits($text), Amount::toUnits(json_decode($text, false, 512, JSON_THROW_ON_ERROR)), $text . ' as JSON');
        };
        $domain = static function (): iterable {
            foreach (['0', '1', '999999'] as $whole) {
                foreach (['00000', '00001', '12345', '49999', '99999'] as $lead) {
                    for ($tail = 0; $tail < 1000; $tail++) {
                        foreach (['', '-'] as $sign) {
                            yield $sign . $whole . '.' . $lead . str_pad((string) $tail, 3, '0', STR_PAD_LEFT);
                        }
                    }
                }
            }
        };
        self::assertSame(30000, Property::exhaust('a JSON number of eight decimals reads as its digits', $domain(), $check));
        Property::forAll(
            'a JSON number of eight decimals reads as its digits, within a row\'s range',
            static function (Randomizer $r): string {
                $n = $r->getInt(-99999999999999, 99999999999999);
                $digits = str_pad((string) abs($n), 9, '0', STR_PAD_LEFT);

                return ($n < 0 ? '-' : '') . substr($digits, 0, -8) . '.' . substr($digits, -8);
            },
            $check,
            1000
        );
    }

    /**
     * MONEY-06, and where it stops: with a ninth decimal, a JSON number is
     * read as its digits are except just below a half, where it is rounded
     * up once more (its eight-decimal text reaches the half). Exhaustive over
     * digits 6 to 9 at the wholes and leading digits below, both signs.
     */
    public function testANinthDecimalChangesTheReadingOnlyJustBelowAHalf(): void
    {
        self::assertSame([100001, 100000], [Amount::toUnits(1.000004999), Amount::toUnits('1.000004999')], 'the documented example');
        $differ = 0;
        $domain = static function (): iterable {
            foreach (['0', '1', '999999'] as $whole) {
                foreach (['00000', '12345', '99999'] as $lead) {
                    for ($tail = 0; $tail < 10000; $tail++) {
                        foreach (['', '-'] as $sign) {
                            yield [$sign . $whole . '.' . $lead . str_pad((string) $tail, 4, '0', STR_PAD_LEFT), $tail];
                        }
                    }
                }
            }
        };
        $checked = Property::exhaust('a ninth decimal moves the reading only within 0.000000005 below a half', $domain(), static function (array $in) use (&$differ): void {
            [$text, $tail] = $in;
            $asDigits = Amount::toUnits($text);
            $asNumber = Amount::toUnits(json_decode($text, false, 512, JSON_THROW_ON_ERROR));
            if ($asNumber === $asDigits) {
                return;
            }
            $differ++;
            self::assertTrue($tail >= 4995 && $tail <= 4999, $text . ' is read as ' . $asNumber . ', not ' . $asDigits . ', away from a half');
            self::assertSame($asDigits + (str_starts_with($text, '-') ? -1 : 1), $asNumber, $text . ': one unit further from 0');
        });
        self::assertSame(180000, $checked);
        self::assertGreaterThan(0, $differ, 'the bound is real: some number just below a half is read up');
    }
}
