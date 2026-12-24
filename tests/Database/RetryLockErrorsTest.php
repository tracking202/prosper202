<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\Exceptions\RetryTransactionException;

/** A transaction MySQL rolled back for a lock is run again, a bounded number of times, and nothing else is. */
final class RetryLockErrorsTest extends TestCase
{
    /** @return iterable<string, array{\Throwable, int}> the failure of every try, and how many tries it gets */
    public static function failures(): iterable
    {
        yield 'a deadlock' => [new \mysqli_sql_exception('x', 1213), Connection::DEADLOCK_TRIES];
        yield 'a deadlock named by its tag' => [new QueryException('MySQL execute failed: x [errno 1213]'), Connection::DEADLOCK_TRIES];
        yield 'a transaction that asks to run again' => [new RetryTransactionException('again'), Connection::DEADLOCK_TRIES];
        yield 'a lock wait timeout, which has waited' => [new \mysqli_sql_exception('x', 1205), 2];
        yield 'a duplicate key' => [new \mysqli_sql_exception('Deadlock found', 1062), 1];
        yield 'a failure of the caller\'s' => [new \RuntimeException('no'), 1];
    }

    /** @dataProvider failures */
    public function testAFailureIsThrownAfterItsTries(\Throwable $failure, int $tries): void
    {
        $ran = 0;
        $thrown = null;
        try {
            Connection::retryLockErrors(static function () use (&$ran, $failure): never {
                $ran++;
                throw $failure;
            });
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        self::assertSame($failure, $thrown);
        self::assertSame($tries, $ran);
    }

    public function testALockWaitTimeoutIsNotTriedAgainWhereTheCallerSaysSo(): void
    {
        foreach ([1205 => 1, 1213 => Connection::DEADLOCK_TRIES] as $errno => $tries) {
            $ran = 0;
            try {
                Connection::retryLockErrors(static function () use (&$ran, $errno): never {
                    $ran++;
                    throw new \mysqli_sql_exception('x', $errno);
                }, timeoutTries: 1);
            } catch (\mysqli_sql_exception) {
            }
            self::assertSame($tries, $ran, (string) $errno);
        }
    }

    public function testTheTryThatSucceedsIsTheAnswer(): void
    {
        $ran = 0;
        $answer = Connection::retryLockErrors(static function () use (&$ran): string {
            if (++$ran < Connection::DEADLOCK_TRIES) {
                throw new \mysqli_sql_exception('x', 1213);
            }

            return 'recorded';
        });
        self::assertSame(['recorded', Connection::DEADLOCK_TRIES], [$answer, $ran]);
    }
}
