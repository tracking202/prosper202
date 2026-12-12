<?php

declare(strict_types=1);

namespace Tests\Destinations;

use PHPUnit\Framework\TestCase;
use Prosper202\Destinations\DestinationInputException;
use Prosper202\Destinations\RefundRate;

/** A stated refund rate is read strictly, and the kept value is rounded to the unit. */
final class RefundRateTest extends TestCase
{
    /** @return iterable<string, array{mixed}> */
    public static function unreadableRates(): iterable
    {
        yield 'above the cap' => [0.95];
        yield 'negative' => [-0.01];
        yield 'a string' => ['0.1'];
        yield 'not a number' => [NAN];
        yield 'infinite' => [INF];
        yield 'null' => [null];
        yield 'a bool' => [true];
    }

    /** @dataProvider unreadableRates */
    public function testAnUnreadableRateIsRefusedNotReadAsNone(mixed $rate): void
    {
        $this->expectException(DestinationInputException::class);
        RefundRate::parse($rate);
    }

    public function testTheKeptValueRoundsToTheUnit(): void
    {
        self::assertSame(1350000, RefundRate::kept(1500000, 0.1));
        self::assertSame(1500000, RefundRate::kept(1500000, 0.0));
        self::assertSame(2, RefundRate::kept(3, 0.5), '1.5 units rounds half up');
        self::assertSame(1, RefundRate::kept(1, 0.04999), 'a rate is read to the basis point');
    }
}
