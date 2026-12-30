<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\RequestFlagsRetention;

/**
 * A stored user_request_headers_days is read as the number of days it spells
 * or refused: never another number, and never "keep" (CLAUDE.md #4, #11).
 */
final class RequestFlagsRetentionDaysTest extends TestCase
{
    /** @return iterable<string, array{mixed, int}> */
    public static function days(): iterable
    {
        yield 'int' => [60, 60];
        yield 'string from mysqli' => ['60', 60];
        yield 'one' => ['1', 1];
        yield 'the most' => ['36500', 36500];
    }

    /** @dataProvider days */
    public function testAStoredNumberOfDaysIsThatNumber(mixed $raw, int $days): void
    {
        self::assertSame($days, RequestFlagsRetention::days($raw));
    }

    /** @return iterable<string, array{mixed}> */
    public static function notDays(): iterable
    {
        yield 'zero' => ['0'];
        yield 'int zero' => [0];
        yield 'past the most' => ['36501'];
        yield 'leading zero' => ['060'];
        yield 'negative' => [-5];
        yield 'trailing text' => ['60 days'];
        yield 'space' => [' 60'];
        yield 'exponent' => ['6e1'];
        yield 'empty' => [''];
        yield 'null' => [null];
        yield 'float' => [60.0];
    }

    /** @dataProvider notDays */
    public function testAnythingElseIsRefused(mixed $raw): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('nothing was deleted');
        RequestFlagsRetention::days($raw);
    }

    public function testABatchHoldsARow(): void
    {
        $conn = (new \ReflectionClass(\Prosper202\Database\Connection::class))->newInstanceWithoutConstructor();
        $this->expectException(\InvalidArgumentException::class);
        new RequestFlagsRetention($conn, 0);
    }
}
