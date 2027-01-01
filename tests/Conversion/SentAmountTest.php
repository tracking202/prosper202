<?php

declare(strict_types=1);

namespace Tests\Conversion;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\SentAmount;

/**
 * The one reading of `amount=` for every postback and pixel: a decimal
 * number however it is written, nothing sent, or a value that is refused.
 */
final class SentAmountTest extends TestCase
{
    /** @return iterable<string, array{mixed, string}> */
    public static function amounts(): iterable
    {
        yield 'decimals' => ['12.50', '12.50'];
        yield 'a whole number' => ['5', '5'];
        yield 'zero' => ['0', '0'];
        yield 'no digit before the point' => ['.50', '0.50'];
        yield 'no digit after the point' => ['5.', '5'];
        yield 'a plus sign' => ['+5', '5'];
        yield 'a plus sign a query string turned into a space' => [' 5', '5'];
        yield 'negative' => ['-12.50', '-12.50'];
        yield 'negative, no digit before the point' => ['-.50', '-0.50'];
        yield 'leading zeros' => ['007.25', '7.25'];
        yield 'more than five decimals' => ['1.234567', '1.234567'];
    }

    /** @dataProvider amounts */
    public function testADecimalNumberIsRead(mixed $sent, string $value): void
    {
        $read = SentAmount::of($sent);

        self::assertSame($value, $read->value);
        self::assertNull($read->refusal);
        Amount::toUnits($read->value); // the ledger reads what this reader gives
    }

    /** @return iterable<string, array{mixed}> */
    public static function nothing(): iterable
    {
        yield 'absent' => [null];
        yield 'empty' => [''];
        yield 'blank' => ['  '];
        yield 'an unfilled macro' => ['{payout}'];
        yield 'another' => ['[[payout]]'];
        yield 'an unfilled macro, encoded once more' => ['%7Bpayout%7D'];
    }

    /** @dataProvider nothing */
    public function testNoAmountIsNeitherAValueNorARefusal(mixed $sent): void
    {
        self::assertNull(SentAmount::of($sent)->value);
        self::assertNull(SentAmount::of($sent)->refusal);
    }

    /** @return iterable<string, array{mixed}> */
    public static function unreadable(): iterable
    {
        yield 'a decimal comma' => ['12,50'];
        yield 'a thousands separator' => ['1,234.56'];
        yield 'a currency sign' => ['$12.50'];
        yield 'a currency code' => ['12.50 USD'];
        yield 'an exponent' => ['1e1'];
        yield 'a point alone' => ['.'];
        yield 'a sign alone' => ['-'];
        yield 'two signs' => ['--5'];
        yield 'a word' => ['abc'];
        yield 'a list' => [['5']];
        yield 'more digits than any amount' => ['12345678901234'];
    }

    /** @dataProvider unreadable */
    public function testAnythingElseIsRefusedNamingTheParameter(mixed $sent): void
    {
        self::assertNull(SentAmount::of($sent)->value);
        self::assertStringStartsWith('amount ', (string) SentAmount::of($sent)->refusal);
    }
}
