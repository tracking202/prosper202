<?php

use PHPUnit\Framework\TestCase;
use Prosper202\OrderAttribution\Money\Minor;

final class MinorTest extends TestCase
{
    /** @dataProvider amounts */
    public function testAnAmountBecomesWholeMinorUnits(string $amount, int $decimals, int $want): void
    {
        $this->assertSame($want, Minor::from($amount, $decimals));
    }

    public function amounts(): array
    {
        return array(
            array('19.90', 2, 1990), array('19.9', 2, 1990), array('19', 2, 1900), array('.5', 2, 50), array('5.', 2, 500), array('', 2, 0), array('0', 2, 0),
            array('1990.00000000', 0, 1990), array('1.990', 3, 1990), array('-5.25', 2, -525), array('+3', 0, 3), array(' 7.35 ', 2, 735),
            // 1.005 * 100 is 100.49999... as a float.
            array('1.005', 2, 101), array('1.0049999', 2, 100), array('-1.005', 2, -101), array('0.5', 0, 1), array('0.49', 0, 0), array('-0.004', 2, 0),
            array('90071992547409.93', 2, 9007199254740993), array('1.0E-7', 8, 10), array('1.0E-7', 2, 0),
        );
    }

    /** @dataProvider notAmounts */
    public function testWhatIsNoAmountIsRefusedAndNotReadAsZero(string $text): void
    {
        $this->expectException(InvalidArgumentException::class);
        Minor::from($text, 2);
    }

    public function notAmounts(): array
    {
        return array(array('abc'), array('1,50'), array('1.2.3'), array('.'), array('-'), array('12abc'), array('99999999999999999999'));
    }

    public function testSumsAreExactAndRoundedOnce(): void
    {
        $this->assertSame(30, Minor::sum(array('0.10', '0.20'), 2));
        // Rounding each first would make 2.
        $this->assertSame(1, Minor::sum(array('0.005', '0.005'), 2));
        $this->assertSame(100, Minor::sum(array_fill(0, 10, '0.1'), 2));
        $this->assertSame(75, Minor::sum(array('1.25', '-0.5'), 2));
        $this->assertSame(-125, Minor::sum(array('-1.5', '0.25'), 2));
        $this->assertSame(0, Minor::sum(array(), 2));
        $this->assertSame(100000000000123, Minor::sum(array('99999999999.123', '1'), 3));
    }

    /** @dataProvider texts */
    public function testMinorUnitsAreWrittenBack(int $minor, int $decimals, string $want): void
    {
        $this->assertSame($want, Minor::text($minor, $decimals));
        $this->assertSame($minor, Minor::from($want, $decimals));
    }

    public function texts(): array
    {
        return array(array(1990, 2, '19.90'), array(5, 2, '0.05'), array(0, 2, '0.00'), array(1990, 0, '1990'), array(0, 0, '0'), array(1990, 3, '1.990'), array(-5, 2, '-0.05'), array(-1990, 0, '-1990'));
    }

    public function testTheCurrencyDecidesItsDigitsNotTheStore(): void
    {
        $this->assertSame(0, Minor::digits('JPY', 2));
        $this->assertSame(3, Minor::digits('KWD', 2));
        $this->assertSame(2, Minor::digits('USD', 0));
        $this->assertSame(2, Minor::digits('usd', 4));
        $this->assertSame(8, Minor::digits('BTC', 8));
        $this->assertSame(3, Minor::digits('POINTS', 3));
        $this->assertSame(2, Minor::digits('', 2));
    }
}
