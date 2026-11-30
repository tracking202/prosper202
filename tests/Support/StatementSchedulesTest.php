<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;

/**
 * StatementSchedules runs every schedule and finds the race it is given: a
 * counter read and then written by two actors loses an update under some
 * schedule and under none when the read locks, and a statement that meets a
 * lock is tried again once the lock is gone.
 *
 * @group integration
 */
final class StatementSchedulesTest extends TestCase
{
    /** @var array<string, SteppedMysqli> */
    private static array $actors = [];

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        foreach (['A', 'B'] as $name) {
            self::$actors[$name] = SteppedMysqli::open(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        }
        self::$actors['A']->raw('CREATE TABLE IF NOT EXISTS p202_statement_schedules_probe (id INT PRIMARY KEY, v INT NOT NULL) ENGINE=InnoDB');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$actors !== []) {
            self::$actors['A']->raw('DROP TABLE IF EXISTS p202_statement_schedules_probe');
        }
        foreach (self::$actors as $db) {
            $db->close();
        }
        self::$actors = [];
    }

    protected function setUp(): void
    {
        if (self::$actors === []) {
            self::markTestSkipped('No test database configured (set P202_TEST_DB_HOST).');
        }
    }

    /** @return callable(): null */
    private static function fresh(): callable
    {
        return static function () {
            foreach (self::$actors as $db) {
                $db->rollback();
            }
            self::$actors['A']->raw('REPLACE INTO p202_statement_schedules_probe VALUES (1, 0)');

            return null;
        };
    }

    private static function counter(): int
    {
        return (int) self::$actors['A']->raw('SELECT v FROM p202_statement_schedules_probe WHERE id = 1')->fetch_row()[0];
    }

    /** Read the counter, write it one higher, in a transaction: three statements and the commit. */
    private static function increment(string $who, string $lock): callable
    {
        return static function () use ($who, $lock): int {
            $conn = new Connection(self::$actors[$who]);

            return $conn->transaction(static function () use ($conn, $lock): int {
                $row = $conn->fetchOne($conn->prepareWrite('SELECT v FROM p202_statement_schedules_probe WHERE id = 1' . $lock));
                $next = (int) ($row['v'] ?? 0) + 1;
                $write = $conn->prepareWrite('UPDATE p202_statement_schedules_probe SET v = ? WHERE id = 1');
                $conn->bind($write, 'i', [$next]);
                $conn->executeUpdate($write);

                return $next;
            });
        };
    }

    /** BEGIN changes nothing another actor can see, so the schedules around it are the same ones. */
    private static function notBegin(string $statement): bool
    {
        return $statement !== 'BEGIN';
    }

    public function testEveryScheduleOfTwoActorsIsRunAndTheLostUpdateIsFound(): void
    {
        $lost = 0;
        $seen = StatementSchedules::explore(
            'counted, not asserted',
            self::fresh(),
            ['A' => self::increment('A', ''), 'B' => self::increment('B', '')],
            static function ($c, array $ended) use (&$lost): void {
                // An actor refused its lock did not write; the counter is the writes that landed, unless one was lost.
                $landed = count(array_filter($ended, static fn (array $e): bool => $e[0] === 'returned'));
                $lost += self::counter() < $landed ? 1 : 0;
            },
            null,
            self::notBegin(...)
        );

        // Four steps each (the start, then SELECT, UPDATE, COMMIT); a wait removes some orders.
        self::assertGreaterThanOrEqual(20, $seen['schedules']);
        self::assertGreaterThan(0, $seen['waits'], 'some schedule has one UPDATE wait for the other');
        self::assertGreaterThan(0, $lost, 'no schedule lost an update: the explorer is not interleaving the two reads');
    }

    public function testABrokenRuleIsReportedWithItsSchedule(): void
    {
        try {
            StatementSchedules::explore(
                'both increments are kept',
                self::fresh(),
                ['A' => self::increment('A', ''), 'B' => self::increment('B', '')],
                static function ($c, array $ended): void {
                    $landed = count(array_filter($ended, static fn (array $e): bool => $e[0] === 'returned'));
                    self::assertSame($landed, self::counter());
                },
                null,
                self::notBegin(...)
            );
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('both increments are kept', $e->getMessage());
            self::assertStringContainsString('schedule:', $e->getMessage());
            self::assertStringContainsString('B runs it', $e->getMessage());

            return;
        }
        self::fail('the lost update was not reported');
    }

    public function testALockingReadLosesNothingUnderAnySchedule(): void
    {
        $seen = StatementSchedules::explore(
            'both increments are kept when the read locks',
            self::fresh(),
            ['A' => self::increment('A', ' FOR UPDATE'), 'B' => self::increment('B', ' FOR UPDATE')],
            static function ($c, array $ended): void {
                self::assertSame(['returned', 'returned'], [$ended['A'][0], $ended['B'][0]], 'a wait ends when the lock does');
                self::assertSame(2, self::counter());
            },
            null,
            self::notBegin(...)
        );

        self::assertGreaterThan(0, $seen['waits']);
        self::assertSame(0, $seen['standoffs']);
    }

    public function testStopsOnlyWhereAskedAndSaysWhenThereAreTooMany(): void
    {
        $seen = StatementSchedules::explore(
            'one stop each',
            self::fresh(),
            ['A' => self::increment('A', ' FOR UPDATE'), 'B' => self::increment('B', ' FOR UPDATE')],
            static function (): void {
            },
            null,
            static fn (string $statement): bool => $statement === 'BEGIN'
        );
        // Each actor is two steps (it starts, stopping at BEGIN, then runs to its end): the C(4,2) orders.
        self::assertSame(6, $seen['schedules']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('More than 3 schedules');
        StatementSchedules::explore('bounded', self::fresh(), ['A' => self::increment('A', ''), 'B' => self::increment('B', '')], static function (): void {
        }, null, null, 3);
    }

    public function testAConnectionMadeToFailIsRefusedOrGone(): void
    {
        self::fresh()();
        $a = self::$actors['A'];
        $a->failAt(2, 'refused');
        $a->query('SELECT 1');
        try {
            $a->query('SELECT 2');
            self::fail('the second statement was sent');
        } catch (\mysqli_sql_exception $e) {
            self::assertSame(1205, $e->getCode());
        }
        self::assertSame('3', $a->query('SELECT 3')->fetch_row()[0], 'the connection lives on');

        $b = self::$actors['B'];
        self::assertTrue($b->begin_transaction());
        $b->query('UPDATE p202_statement_schedules_probe SET v = 9 WHERE id = 1');
        $b->failAt(1, 'gone', $a);
        try {
            $b->commit();
            self::fail('the commit was sent');
        } catch (\mysqli_sql_exception $e) {
            self::assertSame(2006, $e->getCode());
        }
        self::assertSame(0, self::counter(), 'what it had not committed is rolled back by the server');
        // The suite's other tests get a live connection again.
        self::tearDownAfterClass();
        self::setUpBeforeClass();
    }
}
