<?php

declare(strict_types=1);

namespace Tests\Destinations\Sequences;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DeliveryRows;
use Prosper202\Destinations\DeliveryStatus;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\SendResult;
use Prosper202\Destinations\WithheldFor;
use Tests\Support\RowSchedules;
use Tests\Support\SteppingMysqli;

/**
 * Two actors on one delivery, in every order their steps can take: two real
 * connections, each actor cut at its writes to the queue, at its commit and
 * at the send itself (RowSchedules, SteppingMysqli). A worker's run is four
 * segments (read what is due | claim | send | write how it ended), a delete
 * three (delete the destination | cancel its rows | commit), a send again, a
 * release and a late-queued conversion two or three: C(8, 4) = 70 schedules
 * for two workers, 35 for a worker and a delete.
 *
 * After every segment the committed table is read on a third connection and
 * held to DeliveryFacts; after every schedule to what the actors answered.
 *
 * @group integration
 */
final class DeliveryInterleavingsIntegrationTest extends TestCase
{
    use QueueWorld {
        setUp as private worldSetUp;
        tearDown as private worldTearDown;
    }

    private const NOW = 1_800_000_000;
    private const DESTINATION = 10;
    private const ROW = 1;

    private static ?SteppingMysqli $a = null;
    private static ?SteppingMysqli $b = null;

    /** A schedule that failed may have left an actor's transaction open: ended here, before the next test's setUp() needs its tables. */
    protected function tearDown(): void
    {
        self::$a?->rollback();
        self::$b?->rollback();
        $this->worldTearDown();
    }

    protected function setUp(): void
    {
        $this->worldSetUp();
        self::$a ??= SteppingMysqli::scratch();
        self::$b ??= SteppingMysqli::scratch();
        $seam = static fn (string $sql): ?string => match (true) {
            preg_match('/^\s*(UPDATE|INSERT INTO) `?202_destination_deliveries/', $sql) === 1 => 'write',
            $sql === 'COMMIT' => 'commit',
            default => null,
        };
        foreach ([self::$a, self::$b] as $db) {
            $db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES'");
            $db->seam = $seam;
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$a?->close();
        self::$b?->close();
        self::$a = self::$b = null;
    }

    /**
     * One delivery of conversion 0 for destination 10, in $state, and nothing else.
     *
     * @param array<string, mixed> $state columns that differ from a row just queued
     */
    private static function world(array $state = []): \ArrayObject
    {
        // What a dropped schedule left open is ended first: it may hold the row.
        self::$a->rollback();
        self::$b->rollback();
        self::fixture('DELETE FROM 202_destination_deliveries');
        self::fixture('DELETE FROM 202_destinations');
        self::fixture('INSERT INTO 202_destinations SET destination_id=' . self::DESTINATION . ", user_id=1, type='" . ScriptedDestination::TYPE . "', name='d', enabled=1,
            settings='{\"tag\":" . self::DESTINATION . "}', credentials='', created_at=1, updated_at=1");
        $row = $state + ['status' => 'pending', 'attempts' => 0, 'next' => self::NOW - 10, 'error' => null, 'currency' => 'USD'];
        self::fixture('UPDATE 202_conversion_logs SET deleted = 0, currency = ' . ($row['currency'] === null ? 'NULL' : "'USD'") . ' WHERE user_id = 1');
        if ($row['status'] !== 'none') {
            self::fixture('INSERT INTO 202_destination_deliveries SET delivery_id=' . self::ROW . ', user_id=1, destination_id=' . self::DESTINATION . ', conv_id=' . self::$convs[0]
                . ", kind='conversion', status='{$row['status']}', attempts={$row['attempts']}, next_attempt_at={$row['next']}, created_at=" . (self::NOW - 500)
                . ', last_error=' . ($row['error'] === null ? 'NULL' : "'" . self::$db->real_escape_string($row['error']) . "'"));
        }

        return new \ArrayObject(['table' => DeliveryFacts::read(self::$db), 'sends' => [], 'flying' => []]);
    }

    /** A worker's run at $now, whose platform answers $answer; its send is a seam. */
    private static function worker(string $name, SteppingMysqli $db, string $answer, int $now = self::NOW): \Closure
    {
        return static function (\ArrayObject $world) use ($name, $db, $answer, $now): array {
            $conn = new Connection($db);
            $adapter = new ScriptedDestination(static function (?int $conv, int $destination, bool $test) use ($world, $name, $answer, $now): SendResult {
                // The claim this send goes out under, as committed.
                $claim = DeliveryFacts::read(self::$db)[self::ROW]['claim'];
                $world['sends'] = [...$world['sends'], ['worker' => $name, 'claim' => $claim, 'answer' => $answer, 'now' => $now]];
                $world['flying'] = [$name => $now] + $world['flying'];
                RowSchedules::step('send');
                $world['flying'] = array_diff_key($world['flying'], [$name => true]);

                return self::answer($answer, $now);
            });

            return (new DestinationQueue($conn, new DestinationStore($conn, [ScriptedDestination::TYPE => $adapter]), static fn (string $ip): bool => false))->sendDue(5, 5, $now);
        };
    }

    private static function deleter(SteppingMysqli $db): \Closure
    {
        return static fn (\ArrayObject $world): bool => (new DestinationStore(new Connection($db)))->delete(1, self::DESTINATION, self::NOW);
    }

    private static function resender(SteppingMysqli $db): \Closure
    {
        return static function (\ArrayObject $world) use ($db): ?array {
            $conn = new Connection($db);

            return (new DestinationQueue($conn, new DestinationStore($conn, [ScriptedDestination::TYPE => new ScriptedDestination(static fn () => self::answer('D', self::NOW))])))
                ->resend(1, self::DESTINATION, self::ROW, '', self::NOW + 5);
        };
    }

    private static function releaser(SteppingMysqli $db): \Closure
    {
        return static fn (\ArrayObject $world): int => (new DestinationQueue(new Connection($db)))->releaseHeldForCurrency(1, self::NOW + 5);
    }

    /** A conversion's transaction that read its destinations before it queues for them, as record() has. */
    private static function recorder(SteppingMysqli $db): \Closure
    {
        return static function (\ArrayObject $world) use ($db): int {
            $conn = new Connection($db);

            return $conn->transaction(static fn (): int => (new DestinationQueue($conn))->queueConversion(1, self::$convs[0], 31, self::NOW));
        };
    }

    /** authorise()'s write: every waiting row of the destination is due now. */
    private static function dueMaker(SteppingMysqli $db): \Closure
    {
        return static function (\ArrayObject $world) use ($db): bool {
            $conn = new Connection($db);
            $conn->transaction(static fn () => (new DeliveryRows($conn))->makeDue(1, self::DESTINATION, self::NOW));

            return true;
        };
    }

    /** After every segment: the committed table moved only as the lifecycle allows. */
    private static function afterStep(\ArrayObject $world, array $trace): void
    {
        $table = DeliveryFacts::read(self::$db);
        DeliveryFacts::now($table);
        DeliveryFacts::between($world['table'], $table, [DeliveryFacts::CLAIM, DeliveryFacts::WAIT, DeliveryFacts::MAKE_DUE], 'segment ' . count($trace));
        $world['table'] = $table;
        $world['history'] = [...($world['history'] ?? []), $table];
    }

    /**
     * The rules of every schedule, whoever the actors were.
     *
     * @param array<string, mixed> $answers
     * @return array{row: ?array<string, mixed>, delivered: bool}
     */
    private static function settled(\ArrayObject $world, array $answers): array
    {
        foreach ($answers as $name => $answer) {
            self::assertNotInstanceOf(\Throwable::class, $answer, "$name threw" . ($answer instanceof \Throwable ? ': ' . $answer->getMessage() : ''));
        }
        $table = DeliveryFacts::read(self::$db);
        DeliveryFacts::now($table);
        $row = $table[self::ROW] ?? null;
        $claims = array_column($world['sends'], 'claim');
        self::assertSame(array_unique($claims), $claims, 'two sends went out under one claim: ' . json_encode($world['sends']));
        $delivered = in_array('D', array_column($world['sends'], 'answer'), true);
        if ($row !== null) {
            self::assertSame($delivered, $row['status'] === 'sent', 'the row says sent exactly when the platform took a send (CLAUDE.md #13)');
        }
        $said = ['sent' => 0, 'failed' => 0, 'withheld' => 0, 'cancelled' => 0, 'retrying' => 0];
        foreach ($answers as $answer) {
            if (is_array($answer) && array_key_exists('retrying', $answer)) {
                self::assertLessThanOrEqual(1, array_sum($answer), 'a run answered for more than the one row there is');
                foreach ($answer as $what => $n) {
                    $said[$what] += $n;
                }
            }
        }
        self::assertSame($delivered ? 1 : 0, $said['sent'], 'one run, and only one, says it sent the row the platform took');
        self::assertLessThanOrEqual(1, $said['failed'], 'two runs say they failed one row');
        self::assertLessThanOrEqual(1, $said['cancelled'], 'two runs say they cancelled one row');

        return ['row' => $row, 'delivered' => $delivered, 'said' => $said];
    }

    /** The next run, long after: what it finds waiting for a deleted destination it cancels, and it sends nothing for one. */
    private static function nextRun(): array
    {
        $conn = new Connection(self::$db);
        $adapter = new ScriptedDestination(static fn () => self::answer('D', self::NOW));
        (new DestinationQueue($conn, new DestinationStore($conn, [ScriptedDestination::TYPE => $adapter]), static fn (string $ip): bool => false))->sendDue(5, 5, self::NOW + 1_000_000);

        return [DeliveryFacts::read(self::$db), count($adapter->sends)];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function twoAnswers(): array
    {
        $cases = [];
        foreach (['D', 'R', 'F', 'W'] as $one) {
            foreach (['D', 'R', 'F', 'W'] as $other) {
                $cases["$one and $other"] = [$one, $other];
            }
        }

        return $cases;
    }

    /**
     * Two runs at one moment: exactly one of them takes the row, whatever
     * order their steps fall in, and the row ends as that one's send did.
     *
     * @dataProvider twoAnswers
     */
    public function testExactlyOneOfTwoWorkersTakesARow(string $one, string $other): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::world(),
            ['a' => self::worker('a', self::$a, $one), 'b' => self::worker('b', self::$b, $other)],
            static function (\ArrayObject $world, array $answers) use ($one, $other): void {
                $end = self::settled($world, $answers);
                self::assertCount(1, $world['sends'], 'exactly one worker takes the row: ' . json_encode($world['sends']));
                $sender = $world['sends'][0];
                $idle = $answers[$sender['worker'] === 'a' ? 'b' : 'a'];
                self::assertSame(0, array_sum($idle), 'the run that did not take the row answers for nothing');
                self::assertSame(match ($sender['answer']) {
                    'D' => ['sent', 1, 'sent'],
                    'R' => ['pending', 1, 'retrying'],
                    'F' => ['failed', 1, 'failed'],
                    'W' => ['pending', 0, 'retrying'],
                }, [$end['row']['status'], $end['row']['attempts'], array_search(1, $answers[$sender['worker']], true)], 'the row is as its one send ended, and its run says so');
            },
            4,
            self::afterStep(...)
        );

        // 70 when both run all four segments; a run whose claim is refused ends there, so fewer orders exist.
        self::assertSame([0, ['a' => 4, 'b' => 4]], [$out['blocked'], $out['segments']]);
        self::assertGreaterThanOrEqual(18, $out['schedules']);
    }

    /**
     * A second run a backoff later, while the first run's send is still out:
     * each send goes out under its own claim, a delivery by either is the
     * row's end, and neither run writes over what the other's claim holds.
     *
     * @dataProvider twoAnswers
     */
    public function testASendThatOutlivesItsClaimNeverSharesIt(string $one, string $other): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::world(),
            ['a' => self::worker('a', self::$a, $one), 'b' => self::worker('b', self::$b, $other, self::NOW + 61)],
            static function (\ArrayObject $world, array $answers, array $trace): void {
                $end = self::settled($world, $answers);
                self::assertContains(count($world['sends']), [1, 2]);
                $givenBack = count(array_filter($world['sends'], static fn (array $send): bool => $send['answer'] === 'W' && $answers[$send['worker']]['retrying'] === 1));
                self::assertSame(count($world['sends']) - $givenBack, $end['row']['attempts'], 'every counted try is one send, and a wait written gives its try back');
                // A run answers for the row only while its claim is the row's: just before its last write, the row held the claim it sent under.
                foreach ($world['sends'] as $send) {
                    self::assertNotNull($send['claim'], 'a send goes out under a claim');
                    $before = $world['history'][array_search($send['worker'] . ':end', $trace, true) - 1][self::ROW];
                    if ($answers[$send['worker']]['failed'] + $answers[$send['worker']]['retrying'] === 1) {
                        self::assertSame($send['claim'], $before['claim'], "run {$send['worker']} says it failed or kept the row, which a later claim held by then");
                    }
                }
                if (!$end['delivered']) {
                    self::assertSame($end['said']['failed'] === 1 ? 'failed' : 'pending', $end['row']['status'], 'undelivered, the row is failed exactly when a run says it failed it');
                    $last = end($world['sends']);
                    if ($end['row']['status'] === 'pending') {
                        self::assertGreaterThanOrEqual($last['now'] + 60, $end['row']['next'], 'a row still waiting is not due before its latest claim\'s backoff');
                    }
                }
            },
            4,
            self::afterStep(...)
        );

        self::assertSame(0, $out['blocked']);
        self::assertGreaterThanOrEqual(18, $out['schedules']);
        self::assertSame(['a' => 4, 'b' => 4], $out['segments']);
    }

    /** @return array<string, array{0: string}> */
    public static function oneAnswer(): array
    {
        return ['delivered' => ['D'], 'try again' => ['R'], 'refused' => ['F'], 'wait' => ['W']];
    }

    /**
     * A destination deleted while its row is waiting or being sent: the row
     * ends sent (the platform took it) or cancelled, or failed when the
     * platform refused it before the delete; never waiting, and nothing is
     * sent for the destination once its delete has committed.
     *
     * @dataProvider oneAnswer
     */
    public function testADestinationDeletedUnderAWorker(string $answer): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::world(),
            ['worker' => self::worker('worker', self::$a, $answer), 'delete' => self::deleter(self::$b)],
            static function (\ArrayObject $world, array $answers, array $trace) use ($answer): void {
                $end = self::settled($world, $answers);
                self::assertTrue($answers['delete'], 'the delete deleted');
                self::assertLessThanOrEqual(1, count($world['sends']));
                $committed = array_search('delete:end', $trace, true);
                foreach ($trace as $i => $step) {
                    self::assertFalse($step === 'worker:send' && $i > $committed, 'a send began after the delete had committed');
                }
                [$table, $sends] = self::nextRun();
                self::assertSame(0, $sends, 'the next run sent for a deleted destination');
                $allowed = match (true) {
                    $end['delivered'] => ['sent'],
                    $answer === 'F' && $end['said']['failed'] === 1 => ['failed'],
                    default => ['cancelled'],
                };
                self::assertContains($table[self::ROW]['status'], $allowed, 'how the row ended (the worker said ' . json_encode($answers['worker']) . ')');
                self::assertSame($end['row']['status'] === 'pending' ? 'cancelled' : $end['row']['status'], $table[self::ROW]['status'], 'the next run changes only a row still waiting');
            },
            4,
            self::afterStep(...)
        );

        self::assertGreaterThanOrEqual(15, $out['schedules']);
        self::assertGreaterThan(0, $out['blocked'], 'some schedules have the worker write the row the delete holds');
        self::assertSame(['worker' => 4, 'delete' => 3], $out['segments']);
    }

    /**
     * A conversion recorded while its destination is deleted: its
     * transaction read the destination live, and queues after the delete
     * cancelled what there was. The next run cancels what the delete could
     * not see.
     */
    public function testAConversionQueuedAcrossADelete(): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::world(['status' => 'none']),
            ['record' => self::recorder(self::$a), 'delete' => self::deleter(self::$b)],
            static function (\ArrayObject $world, array $answers): void {
                self::settled($world, $answers);
                self::assertTrue($answers['delete']);
                [$table, $sends] = self::nextRun();
                self::assertSame(0, $sends);
                self::assertSame($answers['record'], count($table), 'the recording says how many rows it queued');
                foreach ($table as $row) {
                    self::assertSame(['cancelled', DeliveryRows::DESTINATION_DELETED], [$row['status'], $row['error']]);
                }
            },
            3,
            self::afterStep(...)
        );

        self::assertGreaterThanOrEqual(5, $out['schedules']);
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function setAside(): array
    {
        return ['failed' => ['failed', 'the platform refused: bad event'], 'withheld for a currency' => ['withheld', WithheldFor::NoCurrency->value]];
    }

    /**
     * A row put back in the queue (the operator's send again, the release
     * after a currency is recorded) while its destination is deleted: it is
     * cancelled by the delete or by the next run, or was never put back.
     *
     * @dataProvider setAside
     */
    public function testARowPutBackInTheQueueAcrossADelete(string $status, string $reason): void
    {
        foreach (['resend' => self::resender(self::$a), 'release' => self::releaser(self::$a)] as $name => $actor) {
            $out = RowSchedules::explore(
                static fn (): \ArrayObject => self::world(['status' => $status, 'attempts' => 3, 'error' => $reason]),
                [$name => $actor, 'delete' => self::deleter(self::$b)],
                static function (\ArrayObject $world, array $answers) use ($name, $status, $reason): void {
                    $end = self::settled($world, $answers);
                    self::assertTrue($answers['delete']);
                    $queued = $name === 'resend' ? ($answers[$name]['queued'] ?? 0) : $answers[$name];
                    self::assertSame($queued === 1 ? 0 : 3, $end['row']['attempts'], 'a row put back has all its tries, and one left alone keeps its count');
                    [$table, $sends] = self::nextRun();
                    self::assertSame(0, $sends);
                    self::assertSame($queued === 1 ? 'cancelled' : $status, $table[self::ROW]['status'], "$name answered " . json_encode($answers[$name]));
                },
                3,
                self::afterStep(...)
            );
            self::assertGreaterThan(1, $out['schedules'], $name);
        }
    }

    /**
     * The operator sends a row again while a run is ending it: the send
     * again takes the row only once the run has written failed, and then the
     * row is new (no try counted, due at once).
     *
     * @dataProvider oneAnswer
     */
    public function testASendAgainUnderAWorker(string $answer): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::world(['attempts' => 7]),
            ['worker' => self::worker('worker', self::$a, $answer), 'resend' => self::resender(self::$b)],
            static function (\ArrayObject $world, array $answers) use ($answer): void {
                $end = self::settled($world, $answers);
                $queued = $answers['resend']['queued'];
                self::assertCount(1, $world['sends']);
                // The eighth try: a send that did not deliver ends failed.
                self::assertSame(match (true) {
                    $answer === 'D' => ['sent', 8, 0],
                    $answer === 'W' => ['pending', 7, 0],
                    $queued === 1 => ['pending', 0, 1],
                    default => ['failed', 8, 0],
                }, [$end['row']['status'], $end['row']['attempts'], $queued]);
                if ($queued === 1) {
                    self::assertSame([self::NOW + 5, null], [$end['row']['next'], $end['row']['error']]);
                }
            },
            4,
            self::afterStep(...)
        );

        self::assertSame(15, $out['schedules']);
    }

    /**
     * The release after a currency is recorded, while a run withholds the
     * row for having none: the row ends withheld for that reason, or
     * waiting as a new row; the release counts it exactly when it put it back.
     */
    public function testAReleaseUnderAWorkerThatWithholds(): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::world(['currency' => null]),
            ['worker' => self::worker('worker', self::$a, 'D'), 'release' => self::releaser(self::$b)],
            static function (\ArrayObject $world, array $answers): void {
                $end = self::settled($world, $answers);
                self::assertSame([], $world['sends'], 'an amount with no currency is not sent');
                self::assertSame(1, $answers['worker']['withheld']);
                self::assertSame(
                    $answers['release'] === 1 ? ['pending', 0, null] : ['withheld', 1, WithheldFor::NoCurrency->value],
                    [$end['row']['status'], $end['row']['attempts'], $end['row']['error']]
                );
            },
            3,
            self::afterStep(...)
        );

        self::assertSame(10, $out['schedules']);
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function authorisedUnder(): array
    {
        $cases = [];
        foreach (['D', 'R', 'F', 'W', 'O'] as $answer) {
            // Due, with the reason a wait for the operator left when an earlier authorise made it due.
            $cases["$answer, the row due"] = [$answer, self::NOW - 10];
            // Withheld waiting for the operator: due only once authorise has made it so.
            $cases["$answer, the row waiting for the operator"] = [$answer, self::NOW + 3000];
        }

        return $cases;
    }

    /**
     * A destination authorised while a run sends one of its rows
     * (DeliveryRows::makeDue() in authorise()'s transaction): the row whose
     * send is out is never made due (SEQB-DD-16), so no second run could
     * take it; a row withheld waiting for the operator is made due, and the
     * run sends it at most once.
     *
     * @dataProvider authorisedUnder
     */
    public function testWaitingRowsMadeDueUnderAWorker(string $answer, int $next): void
    {
        $dueInFlight = 0;
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::world(['next' => $next, 'error' => SendResult::FOR_OPERATOR . 'connect the account']),
            ['worker' => self::worker('worker', self::$a, $answer), 'authorise' => self::dueMaker(self::$b)],
            static function (\ArrayObject $world, array $answers, array $trace) use ($answer, $next): void {
                $end = self::settled($world, $answers);
                // The worker reads what is due in its first segment.
                $read = min(array_keys(array_filter($trace, static fn (string $step): bool => str_starts_with($step, 'worker:'))));
                if ($next > self::NOW && array_search('authorise:end', $trace, true) > $read) {
                    // The run read before the authorise committed: the row was not due, and nothing was sent.
                    self::assertSame([], $world['sends']);
                    self::assertSame(self::NOW, $end['row']['next'], 'the authorise made the withheld row due');

                    return;
                }
                self::assertCount(1, $world['sends']);
                self::assertSame(['D' => 'sent', 'R' => 'pending', 'F' => 'failed', 'W' => 'pending', 'O' => 'pending'][$answer], $end['row']['status']);
            },
            // A wait for the operator writes twice: the row's wait, then the destination's hold.
            $answer === 'O' ? 5 : 4,
            static function (\ArrayObject $world, array $trace) use (&$dueInFlight): void {
                self::afterStep($world, $trace);
                if ($world['flying'] !== [] && $world['table'][self::ROW]['next'] <= self::NOW) {
                    $dueInFlight++;
                }
            }
        );

        self::assertGreaterThan(0, $out['schedules']);
        self::assertSame(0, $dueInFlight, 'a row whose send was out was made due (SEQB-DD-16)');
    }
}
