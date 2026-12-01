<?php

declare(strict_types=1);

namespace Tests\Notifications\Sequences;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Notifications\NotificationOutbox;
use Prosper202\Notifications\PostbackResult;
use Tests\Support\RowSchedules;
use Tests\Support\SteppingMysqli;

/**
 * Two actors on one outcome at one place, in every order their steps can
 * take: two real connections, each actor cut at its writes to the outbox,
 * at its commit and at the fetch itself (RowSchedules, SteppingMysqli). A
 * worker's run is four segments (read what is due | claim | fetch | mark
 * how it ended); a retirement, a replacement or a revival is its
 * transaction cut at each write and at the commit, three to five segments.
 * The bound each test ran is in its last assertion.
 *
 * After every segment the committed outbox is read on a third connection
 * and held to OutboxFacts; after every schedule to what the actors did.
 *
 * @group integration
 */
final class OutboxInterleavingsIntegrationTest extends TestCase
{
    use OutboxWorld {
        setUp as private worldSetUp;
        tearDown as private worldTearDown;
    }

    private const NOW = 1_800_000_000;
    private const CONV = 1000;
    private const NEXT_CONV = 1001;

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
        // One place: pixel 124's first URL, which has a correction URL.
        self::fixture('DELETE FROM 202_ppc_account_pixels WHERE pixel_id = 125');
        self::fixture("UPDATE 202_ppc_account_pixels SET pixel_code = 'https://a.example/r?conv=[[transactionid]]&v=[[payout]]' WHERE pixel_id = 124");
        self::$a ??= SteppingMysqli::scratch();
        self::$b ??= SteppingMysqli::scratch();
        $seam = static fn (string $sql): ?string => match (true) {
            preg_match('/^\s*(UPDATE|INSERT INTO) 202_notification_pending/', $sql) === 1 => 'write',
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
     * Conversion 1000 announced at the one place, its `reached` as $reached
     * says, and then whatever $then does (on the third connection).
     *
     * @param array{status?: string, attempts?: int} $reached
     */
    private static function world(array $reached = [], ?\Closure $then = null): \ArrayObject
    {
        // What a dropped schedule left open is ended first: it may hold the rows.
        self::$a->rollback();
        self::$b->rollback();
        self::fixture('DELETE FROM 202_notification_pending');
        self::fixture('DELETE FROM 202_conversion_logs WHERE conv_id >= 1000');
        self::ledgerRow(self::CONV, '4.00000');
        self::ledgerRow(self::NEXT_CONV, '7.50000');
        $conn = new Connection(self::$db);
        $outbox = self::writer(self::$db, self::NOW - 100);
        self::assertSame(1, $conn->transaction(static fn (): int => $outbox->queueReached(1, self::CONV, 100, 'Goal', '4.00000', 'goal:1:' . self::CONV, (string) self::CONV)));
        if ($reached !== []) {
            $reached += ['status' => 'pending', 'attempts' => 0];
            self::fixture("UPDATE 202_notification_pending SET status = '{$reached['status']}', attempts = {$reached['attempts']}"
                . ($reached['status'] === 'sent' ? ', sent_at = ' . (self::NOW - 90) : '') . " WHERE kind = 'reached'");
        }
        if ($then !== null) {
            $then($conn, $outbox);
        }

        return new \ArrayObject(['table' => OutboxFacts::read(self::$db), 'fetches' => [], 'flying' => []]);
    }

    /** A worker's run at $now, whose network answers $answer; the fetch is a seam. */
    private static function worker(string $name, SteppingMysqli $db, string $answer, int $now = self::NOW): \Closure
    {
        return static function (\ArrayObject $world) use ($name, $db, $answer, $now): array {
            $outbox = self::outbox($db, static fn (): int => $now, static function (string $url) use ($world, $name, $answer, $now): PostbackResult {
                // The claim this fetch goes out under, as committed.
                $row = current(array_filter(OutboxFacts::read(self::$db), static fn (array $r): bool => $r['url'] === $url && $r['status'] === 'pending')) ?: ['attempts' => -1];
                $world['fetches'] = [...$world['fetches'], ['worker' => $name, 'url' => $url, 'claim' => $row['attempts'], 'answer' => $answer, 'now' => $now] + self::told($url)];
                $world['flying'] = [$name => ['url' => $url, 'now' => $now]] + $world['flying'];
                RowSchedules::step('fetch');
                $world['flying'] = array_diff_key($world['flying'], [$name => true]);

                return match ($answer) {
                    'D' => PostbackResult::delivered(200),
                    'F' => PostbackResult::failed('the network answered 503', 503),
                    'R' => PostbackResult::refused('an address the sender does not call'),
                };
            });

            return $outbox->sendDue(1);
        };
    }

    /** One transaction of the sink's calls, as the engine or the operator makes it. */
    private static function writing(SteppingMysqli $db, \Closure $calls, int $now = self::NOW): \Closure
    {
        return static function (\ArrayObject $world) use ($db, $calls, $now): bool {
            $outbox = self::writer($db, $now);
            (new Connection($db))->transaction(static fn () => $calls($outbox));

            return true;
        };
    }

    /** $now is when the amendment it records is due: later than the worker's moment keeps the worker to the row under test. */
    private static function retire(SteppingMysqli $db, int $now = self::NOW + 1000): \Closure
    {
        return self::writing($db, static fn (NotificationOutbox $o) => $o->onReplaced(1, self::CONV, null), $now);
    }

    private static function replace(SteppingMysqli $db): \Closure
    {
        return self::writing($db, static function (NotificationOutbox $o): void {
            $o->queueReached(1, self::NEXT_CONV, 100, 'Goal', '7.50000', 'goal:1:' . self::NEXT_CONV, (string) self::NEXT_CONV);
            $o->onReplaced(1, self::CONV, self::NEXT_CONV);
            $o->onAnnouncedBefore(1, self::NEXT_CONV, [self::CONV]);
        }, self::NOW + 1000);
    }

    private static function revive(SteppingMysqli $db): \Closure
    {
        return self::writing($db, static fn (NotificationOutbox $o) => $o->onRevived(1, self::CONV), self::NOW);
    }

    /** After every segment: the committed outbox moved only as the lifecycle allows, and nothing is due that waits on a fetch still out. */
    private static function afterStep(\ArrayObject $world, array $trace): void
    {
        $table = OutboxFacts::read(self::$db);
        OutboxFacts::now($table);
        OutboxFacts::between($world['table'], $table, 'segment ' . count($trace) . ' (' . end($trace) . ')');
        $world['table'] = $table;
        foreach ($world['flying'] as $name => $flight) {
            $out = array_key_first(array_filter($table, static fn (array $row): bool => $row['url'] === $flight['url']));
            foreach ($table as $id => $row) {
                $sameOutcome = in_array($row['conv'], [self::CONV, self::NEXT_CONV], true);
                // SEQB-NO-14: what was recorded after a message whose fetch is out follows it, never precedes it.
                self::assertFalse($sameOutcome && $id > $out && $row['status'] === 'pending' && $row['next'] <= $flight['now'],
                    "{$row['kind']} $id is due while $name's fetch of $out, recorded before it, is still out");
            }
        }
    }

    /**
     * @param array<string, mixed> $answers
     * @return array<string, list<array<string, mixed>>> the outbox's rows by kind
     */
    private static function settled(\ArrayObject $world, array $answers): array
    {
        foreach ($answers as $name => $answer) {
            self::assertNotInstanceOf(\Throwable::class, $answer, "$name threw" . ($answer instanceof \Throwable ? ': ' . $answer->getMessage() : ''));
        }
        $table = OutboxFacts::read(self::$db);
        OutboxFacts::now($table);
        $claims = array_map(static fn (array $f): string => $f['url'] . '#' . $f['claim'], $world['fetches']);
        self::assertSame(array_unique($claims), $claims, 'two fetches went out under one claim: ' . json_encode($world['fetches']));
        $byKind = ['reached' => [], 'correction' => [], 'retraction' => []];
        foreach ($table as $row) {
            $byKind[$row['kind']][] = $row;
        }

        return $byKind;
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function twoAnswers(): array
    {
        $cases = [];
        foreach (['D', 'F', 'R'] as $one) {
            foreach (['D', 'F', 'R'] as $other) {
                $cases["$one and $other"] = [$one, $other];
            }
        }

        return $cases;
    }

    /**
     * Two runs at one moment: exactly one of them fetches the row's URL, and
     * the row ends as that fetch did.
     *
     * @dataProvider twoAnswers
     */
    public function testExactlyOneOfTwoWorkersSendsANotification(string $one, string $other): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::world(),
            ['a' => self::worker('a', self::$a, $one), 'b' => self::worker('b', self::$b, $other)],
            static function (\ArrayObject $world, array $answers): void {
                $rows = self::settled($world, $answers);
                self::assertCount(1, $world['fetches'], 'exactly one worker takes the row: ' . json_encode($world['fetches']));
                $sender = $world['fetches'][0];
                self::assertSame(0, array_sum($answers[$sender['worker'] === 'a' ? 'b' : 'a']), 'the run that did not take the row answers for nothing');
                self::assertSame(
                    ['D' => ['sent', 'sent'], 'F' => ['pending', 'retrying'], 'R' => ['failed', 'failed']][$sender['answer']],
                    [$rows['reached'][0]['status'], array_search(1, $answers[$sender['worker']], true)],
                    'the row is as its one fetch ended, and its run says so'
                );
                self::assertSame(1, $rows['reached'][0]['attempts']);
            },
            4,
            self::afterStep(...)
        );

        self::assertSame([0, ['a' => 4, 'b' => 4]], [$out['blocked'], $out['segments']]);
        self::assertGreaterThanOrEqual(18, $out['schedules']);
    }

    /**
     * A second run a backoff later, while the first run's fetch is still
     * out: each fetch goes out under its own claim and every counted try is
     * one fetch. A delivery is the row's end, even after the other run had
     * failed it (SEQB-NO-15: failed moves to sent).
     *
     * @dataProvider twoAnswers
     */
    public function testAFetchThatOutlivesItsClaimNeverSharesIt(string $one, string $other): void
    {
        $deliveredToAFailedRow = 0;
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::world(),
            ['a' => self::worker('a', self::$a, $one), 'b' => self::worker('b', self::$b, $other, self::NOW + 61)],
            static function (\ArrayObject $world, array $answers) use (&$deliveredToAFailedRow): void {
                $row = self::settled($world, $answers)['reached'][0];
                self::assertContains(count($world['fetches']), [1, 2]);
                self::assertSame(count($world['fetches']), $row['attempts'], 'every counted try is one fetch');
                $delivered = in_array('D', array_column($world['fetches'], 'answer'), true);
                $said = ['sent' => $answers['a']['sent'] + $answers['b']['sent'], 'failed' => $answers['a']['failed'] + $answers['b']['failed']];
                self::assertSame($delivered, $row['status'] === 'sent', 'the row says sent exactly when a network took a fetch (CLAUDE.md #13, SEQB-NO-15)');
                if (!$delivered) {
                    self::assertSame($said['failed'] === 1, $row['status'] === 'failed', 'undelivered, the row is failed exactly when a run says it failed it');
                } elseif ($said['failed'] === 1) {
                    // A run failed the row, and the other's delivery came back after: it is recorded.
                    $deliveredToAFailedRow++;
                }
                self::assertSame(count(array_keys(array_column($world['fetches'], 'answer'), 'D', true)) > 0 ? 1 : 0, min(1, $said['sent']));
            },
            4,
            self::afterStep(...)
        );

        self::assertSame([0, ['a' => 4, 'b' => 4]], [$out['blocked'], $out['segments']]);
        self::assertSame($one === 'D' && $other === 'R', $deliveredToAFailedRow > 0,
            'the schedules reach a delivery after the other run failed the row (SEQB-NO-15) exactly when the first run delivers and the later one is refused');
    }

    /** @return array<string, array{0: string}> */
    public static function oneAnswer(): array
    {
        return ['delivered' => ['D'], 'failed' => ['F'], 'refused' => ['R']];
    }

    /**
     * An outcome retired while the worker may be sending its `reached`: the
     * row is cancelled unsent, or it was fetched and a retraction is
     * recorded; never both, never neither.
     *
     * @dataProvider oneAnswer
     */
    public function testAnOutcomeRetiredUnderAWorker(string $answer): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::world(),
            ['worker' => self::worker('worker', self::$a, $answer), 'retire' => self::retire(self::$b)],
            static function (\ArrayObject $world, array $answers) use ($answer): void {
                $rows = self::settled($world, $answers);
                $fetched = count($world['fetches']);
                self::assertLessThanOrEqual(1, $fetched);
                self::assertCount($fetched, $rows['retraction'], 'a retraction is recorded exactly when the reached was fetched');
                self::assertSame([], $rows['correction']);
                // A tried reached still waiting is stopped by the retraction (SEQB-NO-14); one refused before the retirement read it stays failed.
                self::assertContains(
                    [$rows['reached'][0]['status'], $rows['reached'][0]['attempts']],
                    $fetched === 0 ? [['cancelled', 0]] : ['D' => [['sent', 1]], 'F' => [['cancelled', 1]], 'R' => [['failed', 1], ['cancelled', 1]]][$answer],
                    'the reached after ' . json_encode($answers['worker'])
                );
                foreach ($rows['retraction'] as $retraction) {
                    self::assertSame(['pending', 0, 'https://a.example/fix?conv=1000&v=0.00&k=retraction&prev=4.00'], [$retraction['status'], $retraction['attempts'], $retraction['url']]);
                }
            },
            4,
            self::afterStep(...)
        );

        self::assertGreaterThan(0, $out['blocked'], 'some schedules have the worker write the row the retirement holds');
        self::assertGreaterThanOrEqual(5, $out['schedules']);
        self::assertSame(['worker' => 4, 'retire' => 4], $out['segments'], 'a retirement that stops the tried reached writes once more');
    }

    /**
     * An outcome replaced while the worker may be sending its `reached`: the
     * old row is cancelled unsent and the replacement announces itself, or
     * the old row was fetched, the replacement's `reached` is cancelled and
     * a correction recorded. The place never has two `reached` that can go out.
     *
     * @dataProvider oneAnswer
     */
    public function testAnOutcomeReplacedUnderAWorker(string $answer): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::world(),
            ['worker' => self::worker('worker', self::$a, $answer), 'replace' => self::replace(self::$b)],
            static function (\ArrayObject $world, array $answers) use ($answer): void {
                $rows = self::settled($world, $answers);
                self::assertSame([], $rows['retraction']);
                [$old, $new] = $rows['reached'];
                self::assertSame([self::CONV, self::NEXT_CONV], [$old['conv'], $new['conv']]);
                $oldFetched = count($world['fetches']);
                self::assertLessThanOrEqual(1, $oldFetched);
                if ($oldFetched === 1) {
                    self::assertSame(['cancelled', 0], [$new['status'], $new['attempts']], 'the old row went out, so the replacement does not announce itself');
                    self::assertCount(1, $rows['correction']);
                    self::assertSame('https://a.example/fix?conv=1001&v=7.50&k=correction&prev=4.00', $rows['correction'][0]['url']);
                    self::assertNotSame('pending', $old['status'], 'the old reached does not wait to land after its correction (SEQB-NO-14)');
                } else {
                    self::assertSame('cancelled', $old['status'], 'the old row never went out and is stopped');
                    self::assertSame([], $rows['correction']);
                    self::assertSame(['pending', 0], [$new['status'], $new['attempts']], 'the replacement announces itself');
                }
            },
            6,
            self::afterStep(...)
        );

        self::assertGreaterThan(0, $out['blocked']);
        self::assertGreaterThanOrEqual(5, $out['schedules']);
        self::assertLessThanOrEqual(6, max($out['segments']));
    }

    /**
     * An outcome revived while the worker retries its retraction: the
     * retraction is stopped (or says sent when its fetch was delivered), a
     * correction restores the value, and the correction is not due before
     * the fetch still out has ended (afterStep()).
     *
     * @dataProvider oneAnswer
     */
    public function testAnOutcomeRevivedUnderAWorkerRetryingItsRetraction(string $answer): void
    {
        $retractionRetrying = static function (Connection $conn, NotificationOutbox $outbox): void {
            $conn->transaction(static fn () => $outbox->onReplaced(1, self::CONV, null));
            self::fixture('UPDATE 202_notification_pending SET attempts = 1, next_attempt_at = ' . (self::NOW - 5) . " WHERE kind = 'retraction'");
        };
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::world(['status' => 'sent', 'attempts' => 1], $retractionRetrying),
            ['worker' => self::worker('worker', self::$a, $answer), 'revive' => self::revive(self::$b)],
            static function (\ArrayObject $world, array $answers) use ($answer): void {
                $rows = self::settled($world, $answers);
                // The run may go on to the correction once the revival has committed it; the retraction is the row under test.
                $fetched = count(array_filter($world['fetches'], static fn (array $f): bool => $f['kind'] === NotificationOutbox::KIND_RETRACTION));
                self::assertLessThanOrEqual(1, $fetched);
                $retraction = $rows['retraction'][0];
                self::assertSame(['sent', 1], [$rows['reached'][0]['status'], $rows['reached'][0]['attempts']], 'the reached that went out is not touched');
                self::assertCount(1, $rows['correction'], 'the retraction was tried, so the value is restored by a correction');
                self::assertSame('https://a.example/fix?conv=1000&v=4.00&k=correction&prev=0.00', $rows['correction'][0]['url']);
                self::assertSame(1 + $fetched, $retraction['attempts']);
                self::assertContains($retraction['status'], match (true) {
                    $fetched === 0 => ['cancelled'],
                    $answer === 'D' => ['sent'],
                    // Refused before the revival read it: failed. After: the revival's cancel stands.
                    $answer === 'R' => ['cancelled', 'failed'],
                    default => ['cancelled'],
                }, 'the retraction after ' . json_encode($answers['worker']));
            },
            5,
            self::afterStep(...)
        );

        self::assertGreaterThan(0, $out['blocked']);
        self::assertGreaterThanOrEqual(5, $out['schedules']);
    }

    /**
     * An outcome retired twice at once (the operator's delete and the
     * engine): the network is told zero once.
     */
    public function testAnOutcomeRetiredTwiceAtOnceIsRetractedOnce(): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::world(['status' => 'sent', 'attempts' => 1]),
            ['operator' => self::retire(self::$a, self::NOW), 'engine' => self::retire(self::$b, self::NOW)],
            static function (\ArrayObject $world, array $answers): void {
                $rows = self::settled($world, $answers);
                self::assertCount(1, $rows['retraction'], 'one retraction for an outcome retired twice');
                self::assertSame(['pending', 0, 0], [$rows['retraction'][0]['status'], $rows['retraction'][0]['attempts'], $rows['retraction'][0]['generation']]);
            },
            3,
            self::afterStep(...)
        );

        self::assertGreaterThan(0, $out['blocked'], 'the second retirement waits for the first one\'s lock');
        self::assertSame(2, $out['schedules'], 'one wholly before the other, either way round');
    }

    /** @return array<string, array{0: string, 1: string, 2: int, 3: int}> */
    public static function amendedUnder(): array
    {
        $cases = [];
        foreach (['D', 'F', 'R'] as $answer) {
            foreach (['retire', 'replace'] as $amend) {
                foreach (['untried' => 0, 'retrying' => 1] as $state => $attempts) {
                    foreach (['at the same moment' => 0, 'later' => 1000] as $when => $later) {
                        $cases["$answer, $amend, $state, $when"] = [$answer, $amend, $attempts, $later];
                    }
                }
            }
        }

        return $cases;
    }

    /**
     * SEQB-NO-14: an outcome amended (retired, or replaced) while a worker
     * may be sending its `reached`, untried or retrying: once the outbox has
     * run dry, the last message the network took for the outcome is the
     * latest one recorded that went out, and the network holds the ledger's
     * value. In every schedule, and then in every run after.
     *
     * @dataProvider amendedUnder
     */
    public function testTheLastWordANetworkHearsIsTheLatestRecorded(string $answer, string $amend, int $attempts, int $later): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::world($attempts === 0 ? [] : ['attempts' => 1], $attempts === 0 ? null : static function (): void {
                // Tried once a backoff ago, and due again now.
                self::fixture('UPDATE 202_notification_pending SET next_attempt_at = ' . (self::NOW - 5) . " WHERE kind = 'reached'");
            }),
            [
                'worker' => self::worker('worker', self::$a, $answer),
                'amend' => self::writing(self::$b, $amend === 'retire'
                    ? static fn (NotificationOutbox $o) => $o->onReplaced(1, self::CONV, null)
                    : static function (NotificationOutbox $o): void {
                        $o->queueReached(1, self::NEXT_CONV, 100, 'Goal', '7.50000', 'goal:1:' . self::NEXT_CONV, (string) self::NEXT_CONV);
                        $o->onReplaced(1, self::CONV, self::NEXT_CONV);
                        $o->onAnnouncedBefore(1, self::NEXT_CONV, [self::CONV]);
                    }, self::NOW + $later),
            ],
            static function (\ArrayObject $world, array $answers) use ($amend): void {
                self::settled($world, $answers);
                $heard = array_values(array_filter($world['fetches'], static fn (array $f): bool => $f['answer'] === 'D'));
                // Run dry: every later run, a backoff apart, against a network that takes everything.
                for ($run = 1; $run <= 12 && in_array('pending', array_column(OutboxFacts::read(self::$db), 'status'), true); $run++) {
                    $at = self::NOW + $run * 25_000;
                    self::outbox(self::$db, static fn (): int => $at, static function (string $url) use (&$heard): PostbackResult {
                        $heard[] = ['url' => $url] + self::told($url);

                        return PostbackResult::delivered(200);
                    })->sendDue(100);
                }
                $table = OutboxFacts::read(self::$db);
                OutboxFacts::now($table);
                self::assertNotContains('pending', array_column($table, 'status'), 'the outbox ran dry');
                $story = json_encode(array_map(static fn (array $h): string => $h['kind'] . ' ' . $h['conv'] . '=' . $h['value'], $heard))
                    . ' rows ' . json_encode(array_map(static fn (array $r): string => $r['kind'] . ' ' . $r['conv'] . ' ' . $r['status'] . '/' . $r['attempts'], $table));
                $wentOut = array_keys(array_filter($table, static fn (array $row): bool => $row['status'] === 'sent'));
                $live = array_keys(array_filter($table, static fn (array $row): bool => $row['status'] !== 'cancelled'));
                if ($live !== [] && $table[max($live)]['status'] === 'failed') {
                    // The latest message was refused by the sender (the worker's answer R): nothing could tell the network.
                    self::assertSame('R', $world['fetches'][0]['answer'] ?? null, $story);

                    return;
                }
                if ($heard === []) {
                    self::assertSame([], $wentOut, "nothing was heard, and nothing says sent: $story");
                    self::assertSame('retire', $amend, "a replaced outcome is announced: $story");

                    return;
                }
                $last = end($heard);
                self::assertSame(max($live), max($wentOut), "the latest message recorded and not stopped went out: $story");
                self::assertSame($table[max($wentOut)]['url'], $last['url'], "the last message heard is the latest recorded: $story");
                self::assertSame($amend === 'retire' ? '0.00' : '7.50', $last['value'], "the network holds the ledger's value: $story");
            },
            6,
            self::afterStep(...)
        );

        self::assertGreaterThan(0, $out['schedules']);
    }
}
