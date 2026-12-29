<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Delivery\Outbox;
use Prosper202\Ltv\MysqlWebhookRepository;
use Tests\Support\FakeMysqliConnection;

/**
 * A dispatch-side write that is a deadlock's victim is run again whichever
 * exception the reporting mode throws (CLAUDE.md #34), and nothing else is.
 */
final class WebhookDispatchWriteRetryTest extends TestCase
{
    private const SQL = 'UPDATE 202_outbox d';

    /** @return array<string, array{\Throwable}> */
    public static function deadlocks(): array
    {
        return [
            'mysqli_sql_exception (STRICT|ERROR)' => [new \mysqli_sql_exception('Deadlock found when trying to get lock', 1213)],
            'QueryException (STRICT)' => [new QueryException('MySQL execute failed: Deadlock found [errno 1213]')],
        ];
    }

    /** @dataProvider deadlocks */
    public function testADeadlockVictimIsRunAgain(\Throwable $deadlock): void
    {
        [$write, $repo] = self::repo();
        $write->whenQueryContainsAffectedRows(self::SQL, 1);
        $write->whenQueryContainsExecuteThrows(self::SQL, $deadlock, $deadlock);

        self::assertTrue($repo->holdDelivery(7, 5, 1300, 1000));
        self::assertCount(3, $write->statementsContaining(self::SQL));
        foreach ($write->statementsContaining(self::SQL) as $stmt) {
            self::assertSame([MysqlWebhookRepository::HELD_REASON, MysqlWebhookRepository::OFF_REASON, 1000, 5, 7, 1300], $stmt->boundValues);
        }
    }

    /** @dataProvider deadlocks */
    public function testTheTriesAreBounded(\Throwable $deadlock): void
    {
        [$write, $repo] = self::repo();
        $write->whenQueryContainsExecuteThrows(self::SQL, ...array_fill(0, Outbox::DEADLOCK_TRIES, $deadlock));

        $passedOn = null;
        try {
            $repo->holdDelivery(7, 5, 1300, 1000);
        } catch (\mysqli_sql_exception|QueryException $e) {
            $passedOn = $e;
        }
        self::assertSame($deadlock, $passedOn, 'the last deadlock is passed on');
        self::assertCount(Outbox::DEADLOCK_TRIES, $write->statementsContaining(self::SQL));
    }

    public function testALockWaitTimeoutOrAnotherErrorIsNotRunAgain(): void
    {
        foreach ([
            'Lock wait timeout exceeded' => new \mysqli_sql_exception('Lock wait timeout exceeded', 1205),
            // Connection passes it on without the value it quotes.
            "Duplicate entry ? for key 'PRIMARY'" => new \mysqli_sql_exception("Duplicate entry 'Deadlock found' for key 'PRIMARY'", 1062),
        ] as $passedOn => $error) {
            [$write, $repo] = self::repo();
            $write->whenQueryContainsExecuteThrows(self::SQL, $error);
            try {
                $repo->holdDelivery(7, 5, 1300, 1000);
                self::fail('errno ' . $error->getCode() . ' is passed on');
            } catch (\mysqli_sql_exception $e) {
                self::assertSame([$error->getCode(), $passedOn], [$e->getCode(), $e->getMessage()]);
            }
            self::assertCount(1, $write->statementsContaining(self::SQL));
        }
    }

    /** @return array{FakeMysqliConnection, MysqlWebhookRepository} */
    private static function repo(): array
    {
        $write = new FakeMysqliConnection();

        return [$write, new MysqlWebhookRepository(new Connection($write, new FakeMysqliConnection()))];
    }
}
