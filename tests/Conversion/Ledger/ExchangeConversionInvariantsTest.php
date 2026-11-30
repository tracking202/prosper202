<?php

declare(strict_types=1);

namespace Tests\Conversion\Ledger;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\ExchangeRateCache;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * The arithmetic a converted amount and its refund rely on
 * (documentation/invariants/money.md, MONEY-10 and MONEY-11): convert() is
 * the exact product rounded half away from zero, and a refund of all that
 * was stated takes back all that was recorded, never more.
 */
final class ExchangeConversionInvariantsTest extends TestCase
{
    private const MAX_UNITS = 99999999999;

    /**
     * |$units| times $rate, exactly, rounded half away from zero: long
     * multiplication on decimal digits, no number wider than two digits'
     * product.
     */
    private static function exact(int $units, string $rate): int
    {
        [$whole, $fraction] = array_pad(explode('.', $rate, 2), 2, '');
        $places = strlen($fraction);
        $a = array_map('intval', array_reverse(str_split((string) abs($units))));
        $b = array_map('intval', array_reverse(str_split(ltrim($whole . $fraction, '0') === '' ? '0' : ltrim($whole . $fraction, '0'))));
        $product = array_fill(0, count($a) + count($b) + 1, 0);
        foreach ($a as $i => $x) {
            foreach ($b as $j => $y) {
                $product[$i + $j] += $x * $y;
            }
        }
        for ($i = 0, $n = count($product) - 1; $i < $n; $i++) {
            $product[$i + 1] += intdiv($product[$i], 10);
            $product[$i] %= 10;
        }
        $digits = ltrim(implode('', array_reverse($product)), '0');
        $digits = str_pad($digits, $places + 1, '0', STR_PAD_LEFT);
        $kept = (int) substr($digits, 0, strlen($digits) - $places);
        if ($places > 0 && (int) $digits[strlen($digits) - $places] >= 5) {
            $kept++;
        }

        return $units < 0 ? -$kept : $kept;
    }

    public function testTheLongMultiplicationIsRight(): void
    {
        self::assertSame(15, self::exact(100, '0.145'));
        self::assertSame(-15, self::exact(-100, '0.145'));
        self::assertSame(1, self::exact(1, '0.5'));
        self::assertSame(0, self::exact(1, '0.4999999999'));
        self::assertSame(36667378772, self::exact(36667240273, '1.0000037772'));
        self::assertSame(123456, self::exact(123456, '1'));
        self::assertSame(0, self::exact(0, '123.4500000000'));
    }

    /** MONEY-10, a small domain whole: 601 amounts at 3001 rates of three decimals. */
    public function testEverySmallAmountAtEveryThreeDecimalRate(): void
    {
        $domain = static function (): iterable {
            for ($units = -300; $units <= 300; $units++) {
                for ($k = 0; $k <= 3000; $k++) {
                    yield [$units, $k];
                }
            }
        };
        $checked = Property::exhaust('convert(u, k/1000) is the product rounded half away', $domain(), static function (array $in): void {
            [$units, $k] = $in;
            $abs = abs($units) * $k;
            $want = intdiv($abs, 1000) + ($abs % 1000 >= 500 ? 1 : 0);
            $want = $units < 0 ? -$want : $want;
            $rate = sprintf('%d.%03d', intdiv($k, 1000), $k % 1000);
            if (ExchangeRateCache::convert($units, $rate) !== $want) {
                throw new \RuntimeException("convert($units, $rate) = " . ExchangeRateCache::convert($units, $rate) . ", not $want");
            }
        });
        self::assertSame(601 * 3001, $checked);
    }

    /**
     * MONEY-10 over what the columns hold: an amount of a decimal(11,5) row
     * at a rate of up to ten decimals, as 202_exchange_rates keeps it. The
     * float product was one unit high here from 100,000.00000 up (the first
     * case below).
     */
    public function testAnAmountOfARowAtAKeptRateIsExact(): void
    {
        self::assertSame(36667378772, ExchangeRateCache::convert(36667240273, '1.0000037772'));
        self::assertSame(-36667378772, ExchangeRateCache::convert(-36667240273, '1.0000037772'));
        self::assertSame(89736150144, ExchangeRateCache::convert(89735359908, '1.0000088063'));

        Property::forAll(
            'convert(u, rate) is the exact product rounded half away from zero',
            static function (Randomizer $r): array {
                $units = match ($r->getInt(0, 3)) {
                    0 => $r->getInt(-100000, 100000),
                    1 => $r->getInt(10000000000, self::MAX_UNITS),
                    default => $r->getInt(-self::MAX_UNITS, self::MAX_UNITS),
                };
                $whole = match ($r->getInt(0, 2)) {
                    0 => 0,
                    1 => $r->getInt(0, 9),
                    default => $r->getInt(0, 1000000),
                };
                $places = $r->getInt(0, 10);
                $fraction = $places === 0 ? '' : '.' . str_pad((string) $r->getInt(0, 10 ** $places - 1), $places, '0', STR_PAD_LEFT);

                return [$units, $whole . $fraction];
            },
            static function (array $in): void {
                [$units, $rate] = $in;
                self::assertSame(self::exact($units, $rate), ExchangeRateCache::convert($units, $rate), "convert($units, $rate)");
                self::assertSame(-ExchangeRateCache::convert($units, $rate), ExchangeRateCache::convert(-$units, $rate), 'sign');
            },
            4000
        );
    }

    /**
     * MONEY-11, small whole: for every stated and recorded amount up to
     * 1500 units, all of what was stated is all of what was recorded.
     */
    public function testAFullRefundTakesBackAllThatWasRecordedSmall(): void
    {
        $domain = static function (): iterable {
            for ($stated = 1; $stated <= 1500; $stated++) {
                for ($recorded = 0; $recorded <= 1500; $recorded++) {
                    yield [$stated, $recorded];
                }
            }
        };
        $checked = Property::exhaust('convertAs(s, s, r) = r', $domain(), static function (array $in): void {
            [$stated, $recorded] = $in;
            if (ExchangeRateCache::convertAs($stated, $stated, $recorded) !== $recorded) {
                throw new \RuntimeException("convertAs($stated, $stated, $recorded) = " . ExchangeRateCache::convertAs($stated, $stated, $recorded));
            }
        });
        self::assertSame(1500 * 1501, $checked);
    }

    /** MONEY-11: a part of what was stated never takes back more than was recorded. */
    public function testEveryPartialRefundOfSmallAmountsStaysWithinTheSale(): void
    {
        $domain = static function (): iterable {
            for ($stated = 1; $stated <= 70; $stated++) {
                for ($recorded = 0; $recorded <= 70; $recorded++) {
                    for ($part = 0; $part <= $stated; $part++) {
                        yield [$part, $stated, $recorded];
                    }
                }
            }
        };
        Property::exhaust('0 <= convertAs(u, s, r) <= r for u <= s, rising with u', $domain(), static function (array $in): void {
            [$part, $stated, $recorded] = $in;
            $back = ExchangeRateCache::convertAs($part, $stated, $recorded);
            if ($back < 0 || $back > $recorded || ($part > 0 && $back < ExchangeRateCache::convertAs($part - 1, $stated, $recorded))) {
                throw new \RuntimeException("convertAs($part, $stated, $recorded) = $back");
            }
        });
        $this->addToAssertionCount(1);
    }

    /** MONEY-11 over a row's range. */
    public function testAFullRefundTakesBackAllThatWasRecorded(): void
    {
        Property::forAll(
            'convertAs(s, s, r) = r, and a part takes back no more',
            static fn (Randomizer $r): array => [
                $r->getInt(1, self::MAX_UNITS), $r->getInt(0, self::MAX_UNITS), $r->getInt(0, 1000000),
            ],
            static function (array $in): void {
                [$stated, $recorded, $permille] = $in;
                self::assertSame($recorded, ExchangeRateCache::convertAs($stated, $stated, $recorded));
                $part = intdiv($stated * $permille, 1000000);
                $back = ExchangeRateCache::convertAs($part, $stated, $recorded);
                self::assertGreaterThanOrEqual(0, $back);
                self::assertLessThanOrEqual($recorded, $back);
            },
            5000
        );
    }
}
