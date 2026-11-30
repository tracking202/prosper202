<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\DynamicBid;
use Tests\Support\Property;

/**
 * A bid a link names is the click's cost to the hundred-thousandth, or none
 * (documentation/invariants/click.md, CLICK-14): never another number, and
 * never one the click tables refuse (above 99.99). The cost is money a
 * report multiplies by clicks.
 */
final class DynamicBidIsTheNumberSentTest extends TestCase
{
    public function testEveryDecimalUpToTheLimitIsItselfAndEveryOnePastItIsNone(): void
    {
        self::setLogSink();
        $checked = Property::exhaust(
            'fromRequest("i.fffff") is the same number with five decimals when it is at most 99.99, and null past it',
            (static function (): iterable {
                // Every thousandth from 0 to 101, and every hundred-thousandth around the limit.
                for ($n = 0; $n <= 101_000; $n++) {
                    yield $n * 100;
                }
                for ($n = 9_998_000; $n <= 10_000_100; $n++) {
                    yield $n;
                }
            })(),
            static function (int $hundredThousandths): void {
                $whole = intdiv($hundredThousandths, 100_000);
                $fraction = sprintf('%05d', $hundredThousandths % 100_000);
                $expected = $hundredThousandths <= 9_999_000 ? $whole . '.' . $fraction : null;

                self::assertSame($expected, DynamicBid::fromRequest($whole . '.' . $fraction));
                self::assertSame($expected, DynamicBid::fromRequest('$' . $whole . '.' . $fraction));
                $short = rtrim(rtrim($whole . '.' . $fraction, '0'), '.');
                self::assertSame($expected, DynamicBid::fromRequest($short), $short);
            }
        );
        self::restoreLogSink();

        self::assertSame(101_001 + 2_101, $checked);
    }

    public function testNothingButAPlainDecimalIsABid(): void
    {
        self::setLogSink();
        foreach (['', ' ', '1e1', '-1', '+1', ' 1', '1 ', "1\n", '0x1', '1,5', '.', '1..2', '{bid}', 'NaN', 'INF', '99.991', '100', '1e-3', str_repeat('9', 400)] as $not) {
            self::assertNull(DynamicBid::fromRequest($not), var_export($not, true));
        }
        foreach ([null, 1, 1.5, ['1'], true] as $not) {
            self::assertNull(DynamicBid::fromRequest($not));
        }
        self::restoreLogSink();
    }

    private static string $log = '';

    private static function setLogSink(): void
    {
        self::$log = (string) ini_get('error_log');
        ini_set('error_log', '/dev/null');
    }

    private static function restoreLogSink(): void
    {
        ini_set('error_log', self::$log);
    }
}
