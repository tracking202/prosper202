<?php

declare(strict_types=1);

namespace Tests\Destinations\Sequences;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Destinations\DeliveryRows;
use Prosper202\Destinations\DeliveryStatus;
use Prosper202\Destinations\DestinationInputException;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\SendResult;
use Prosper202\Destinations\WithheldFor;
use Prosper202\Notifications\NotificationOutbox;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * Sequences of what happens to a destination's queue, through the code that
 * runs it: the worker's run (DestinationQueue::sendDue()) against a platform
 * that answers every way a platform can, a worker that dies between its
 * claim and its last write, a destination deleted or switched off with rows
 * waiting, a conversion deleted or left without a currency, the operator's
 * send again, the release after a currency is recorded, and a test send.
 *
 * After every step the table is what DeliveryModel says under the queue's
 * rules as transcribed in expectRun(), the run's counts are the rows it
 * moved, a delivery the platform took is a row that says sent, and the
 * rules of DeliveryFacts hold.
 *
 * @group integration
 */
final class DeliveryQueueSequencesIntegrationTest extends TestCase
{
    use QueueWorld;

    /** Destinations 10 and 11 answer as scripted; 12's type is one the code no longer has. */
    private const SCRIPTED = [10, 11];
    private const UNREADABLE = 12;
    /**
     * How a send can end: Delivered, Retry (503), Refused (400), Unanswered, Wait, wait for the Operator,
     * witHheld by the platform's adapter, an eXception, unreadable Json, and the worker's death (a lock error) in the send.
     */
    private const ANSWERS = ['D', 'D', 'R', 'R', 'F', 'U', 'W', 'O', 'H', 'X', 'J', 'C'];
    private const KINDS = ['queue', 'queue', 'queue', 'run', 'run', 'run', 'run', 'run', 'run', 'run', 'tick', 'tick', 'tick', 'tick', 'delete', 'switch',
        'resendOne', 'resendAll', 'release', 'conversion', 'europe', 'test'];
    private const DELETED_CONVERSION = 'the conversion was deleted before this was sent';
    private const ANY = '*';

    private static function fresh(): \ArrayObject
    {
        self::fixture('DELETE FROM 202_destination_deliveries');
        self::fixture('DELETE FROM 202_destinations');
        foreach ([...self::SCRIPTED, self::UNREADABLE] as $id) {
            self::fixture("INSERT INTO 202_destinations SET destination_id=$id, user_id=1, type='" . ($id === self::UNREADABLE ? 'vanished' : ScriptedDestination::TYPE) . "',
                name='d$id', enabled=1, settings='{\"tag\":$id}', credentials='', created_at=1, updated_at=1");
        }
        self::fixture("UPDATE 202_conversion_logs SET deleted = 0, currency = 'USD' WHERE user_id = 1");

        return new \ArrayObject([
            'model' => new DeliveryModel(), 'now' => 1_800_000_000, 'deleted' => [], 'off' => [], 'gone' => [], 'uncurrencied' => [], 'europe' => false, 'died' => [],
        ]);
    }

    /**
     * The run, on the model: sendDue()'s rules, each write through the
     * model's own operation. Returns what the run should count, the sends it
     * should make, and whether the worker dies in it.
     *
     * @param \Closure(int, int): string $answerOf (conversion, destination): one of ANSWERS
     * @return array{out: array<string, int>, sends: list<array{0: int, 1: int}>, died: ?int}
     */
    private static function expectRun(\ArrayObject $world, int $limit, int $now, \Closure $answerOf): array
    {
        /** @var DeliveryModel $model */
        $model = $world['model'];
        $out = ['sent' => 0, 'retrying' => 0, 'failed' => 0, 'withheld' => 0, 'cancelled' => 0];
        $sends = [];
        $unanswered = [];
        $waiting = [];
        $after = 0;
        $tried = 0;
        while ($tried < $limit) {
            $page = [];
            foreach ($model->rows as $id => $row) {
                $read = isset($world['deleted'][$row['destination']]) || !isset($world['off'][$row['destination']]);
                if (count($page) < $limit && $id > $after && $row['status'] === 'pending' && $row['kind'] === 'conversion' && $row['next'] <= $now && $read) {
                    $page[$id] = $row;
                }
            }
            if ($page === []) {
                break;
            }
            foreach ($page as $id => $row) {
                $after = $id;
                if ($tried >= $limit) {
                    break 2;
                }
                $destination = $row['destination'];
                if (isset($world['deleted'][$destination])) {
                    self::assertTrue($model->finish(1, $id, DeliveryStatus::Cancelled, null, null, DeliveryRows::DESTINATION_DELETED, $now));
                    $out['cancelled']++;
                    continue;
                }
                if ($destination !== self::UNREADABLE && (isset($unanswered[$destination]) || isset($waiting[$destination]))) {
                    continue;
                }
                $attempts = $row['attempts'] + 1;
                // The real claim draws its token at random: the model's stands in for it until agree() reads the table's.
                $claim = -$id;
                self::assertTrue($model->claim(1, $id, $attempts - 1, $now, $claim));
                $tried++;
                $kind = match (true) {
                    $destination === self::UNREADABLE => 'unreadable',
                    isset($world['gone'][$row['conv']]) => 'gone',
                    $world['europe'] => 'europe',
                    isset($world['uncurrencied'][$row['conv']]) => 'uncurrencied',
                    default => $answerOf($row['conv'], $destination),
                };
                if (strlen($kind) === 1) {
                    $sends[] = [$row['conv'], $destination];
                }
                if ($kind === 'C') {
                    return ['out' => $out, 'sends' => $sends, 'died' => $id];
                }
                if ($kind === 'U') {
                    $unanswered[$destination] = true;
                }
                if ($kind === 'W' || $kind === 'O') {
                    $result = self::answer($kind, $now);
                    self::assertTrue($model->wait(1, $id, $claim, null, $result->reason, (int) $result->waitUntil));
                    if ($kind === 'O') {
                        $waiting[$destination] = true;
                        $model->holdUntil(1, $destination, (int) $result->waitUntil, $result->status, $result->reason);
                    }
                    $out['retrying']++;
                    continue;
                }
                [$to, $code, $reason] = match ($kind) {
                    'D' => [DeliveryStatus::Sent, 204, ''],
                    'R' => [DeliveryStatus::Pending, 503, 'the platform was busy'],
                    'U' => [DeliveryStatus::Pending, null, 'no answer'],
                    'F' => [DeliveryStatus::Failed, 400, 'the platform refused: bad event'],
                    'H' => [DeliveryStatus::Withheld, null, 'withheld: nothing the platform could match'],
                    'X' => [DeliveryStatus::Pending, null, 'not sent: RuntimeException while reading the conversion; tried again later'],
                    'J' => [DeliveryStatus::Failed, null, 'not sent: the body could not be encoded'],
                    'unreadable' => [DeliveryStatus::Pending, null, self::ANY],
                    'gone' => [DeliveryStatus::Cancelled, null, self::DELETED_CONVERSION],
                    'europe' => [DeliveryStatus::Withheld, null, self::ANY],
                    'uncurrencied' => [DeliveryStatus::Withheld, null, WithheldFor::NoCurrency->value],
                };
                if ($to === DeliveryStatus::Pending && $attempts >= NotificationOutbox::MAX_ATTEMPTS) {
                    $to = DeliveryStatus::Failed;
                }
                self::assertTrue($to === DeliveryStatus::Pending
                    ? $model->retryLater(1, $id, $claim, $code, $reason)
                    : $model->finish(1, $id, $to, $claim, $code, $reason, $now));
                $out[$to === DeliveryStatus::Pending ? 'retrying' : $to->value]++;
            }
        }

        return ['out' => $out, 'sends' => $sends, 'died' => null];
    }

    /** The table against the model; a reason the model leaves open (ANY) is the table's, when it gives one. */
    private static function agree(DeliveryModel $model, array $table, string $what): void
    {
        foreach ($model->rows as $id => $row) {
            if ($row['error'] === self::ANY) {
                self::assertNotSame('', (string) ($table[$id]['error'] ?? ''), "$what: delivery $id says why");
                $model->rows[$id]['error'] = $table[$id]['error'];
            }
            if ($row['claim'] !== null) {
                // A send still out (its worker died in it): the table holds the token the claim drew.
                self::assertNotNull($table[$id]['claim'] ?? null, "$what: delivery $id has its send out");
                $model->rows[$id]['claim'] = $table[$id]['claim'];
            }
        }
        self::assertSame($model->rows, $table, "$what: the table is the model's");
    }

    /**
     * @param array{0: string, 1: list<int>} $op
     */
    private static function apply(\ArrayObject $world, array $op, int $i): void
    {
        [$kind, $p] = $op;
        /** @var DeliveryModel $model */
        $model = $world['model'];
        $what = 'step ' . ($i + 1) . " ($kind)";
        $now = $world['now'];
        $conn = new Connection(self::$db);
        $conv = self::$convs[$p[0] % 3];
        $destination = [10, 10, 11, 11, self::UNREADABLE][$p[1] % 5];
        $before = DeliveryFacts::read(self::$db);
        $acts = [];
        $moved = null;

        switch ($kind) {
            case 'tick':
                $world['now'] += [1, 61, 3600, 21600, 21600, 90000][$p[0] % 6];

                return;
            case 'queue':
                // As the queue and a backfill write a row. A deleted destination too: the conversion that read it live before the delete committed.
                $answer = (new DeliveryRows($conn))->queue(1, $destination, $conv, $now);
                $newest = (int) self::$db->query('SELECT COALESCE(MAX(delivery_id), 0) FROM 202_destination_deliveries')->fetch_row()[0];
                self::assertSame($model->queue(1, $destination, $conv, $now, $newest), $answer, "$what: queued once");
                break;
            case 'run':
                $limit = 1 + $p[0] % 4;
                $answerOf = static fn (int $c, int $d): string => self::ANSWERS[($p[1] + $p[2] * $c + $p[3] * $d) % count(self::ANSWERS)];
                $adapter = new ScriptedDestination(static fn (?int $c, int $d, bool $test): SendResult => self::answer($answerOf((int) $c, $d), $now));
                $europe = $world['europe'];
                $queue = new DestinationQueue($conn, new DestinationStore($conn, [ScriptedDestination::TYPE => $adapter]), static fn (string $ip): bool => $europe);
                $expected = self::expectRun($world, $limit, $now, $answerOf);
                $out = null;
                $threw = null;
                try {
                    $out = $queue->sendDue($limit, 5, $now);
                } catch (QueryException $e) {
                    $threw = $e;
                }
                self::assertSame($expected['died'] !== null, $threw !== null, "$what: the run ends in the lock error exactly when the worker dies in a send" . ($threw !== null ? ' (' . $threw->getMessage() . ')' : ''));
                if ($expected['died'] !== null) {
                    $world['died'] = [$expected['died'] => ($world['died'][$expected['died']] ?? 0) + 1] + $world['died'];
                } else {
                    self::assertSame($expected['out'], $out, "$what: what the run says it did");
                }
                self::assertSame($expected['sends'], array_map(static fn (array $s): array => [$s['conv'], $s['destination']], $adapter->sends), "$what: the sends made, in order");
                $acts = [DeliveryFacts::CLAIM, DeliveryFacts::WAIT];

                // Asked of the table and the platform, not of the model.
                $table = DeliveryFacts::read(self::$db);
                $sentTo = [];
                foreach ($adapter->sends as $send) {
                    $key = $send['conv'] . ':' . $send['destination'];
                    self::assertArrayNotHasKey($key, $sentTo, "$what: conversion {$send['conv']} was sent to destination {$send['destination']} twice in one run");
                    $sentTo[$key] = true;
                    $id = self::idOf($before, $send['conv'], $send['destination']);
                    self::assertSame(['pending', true], [$before[$id]['status'], $before[$id]['next'] <= $now], "$what: delivery $id was sent, and it was not waiting and due");
                    self::assertFalse(isset($world['deleted'][$send['destination']]) || isset($world['off'][$send['destination']]), "$what: sent to a destination that is deleted or off");
                    self::assertSame($before[$id]['attempts'] + 1, $table[$id]['attempts'] + (in_array($answerOf($send['conv'], $send['destination']), ['W', 'O'], true) ? 1 : 0),
                        "$what: delivery $id's send is one counted try (given back when the platform said to wait)");
                    if ($answerOf($send['conv'], $send['destination']) === 'D') {
                        self::assertSame(['sent', $now], [$table[$id]['status'], $table[$id]['sent_at']], "$what: the platform took delivery $id and the row does not say so");
                    }
                }
                self::assertLessThanOrEqual($limit, count($adapter->sends), "$what: more sends than the run's limit");
                if ($out !== null) {
                    $moved = ['sent' => $out['sent'], 'failed' => $out['failed'], 'withheld' => $out['withheld'], 'cancelled' => $out['cancelled']];
                }
                break;
            case 'delete':
                $answer = (new DestinationStore($conn))->delete(1, $destination, $now);
                self::assertSame(!isset($world['deleted'][$destination]), $answer, "$what: deleted once");
                if ($answer) {
                    $world['deleted'] = [$destination => true] + $world['deleted'];
                    $model->cancelForDeletedDestination(1, $destination);
                }
                foreach (DeliveryFacts::read(self::$db) as $id => $row) {
                    self::assertFalse($answer && $row['destination'] === $destination && $row['status'] === 'pending', "$what: delivery $id still waits for a destination just deleted");
                }
                break;
            case 'switch':
                if (isset($world['deleted'][$destination])) {
                    return;
                }
                $off = !isset($world['off'][$destination]);
                self::fixture('UPDATE 202_destinations SET enabled = ' . ($off ? 0 : 1) . " WHERE destination_id = $destination");
                $world['off'] = array_diff_key($world['off'], [$destination => true]) + ($off ? [$destination => true] : []);

                return;
            case 'resendOne':
            case 'resendAll':
                $ids = array_keys($model->rows);
                $id = $ids === [] ? 77 : $ids[$p[2] % count($ids)];
                $status = ['failed', 'withheld', 'failed', 'withheld', 'cancelled', 'sent', 'pending', 'nonsense'][$p[3] % 8];
                $queue = new DestinationQueue($conn, new DestinationStore($conn, [ScriptedDestination::TYPE => new ScriptedDestination(static fn () => self::answer('D', $now))]));
                $from = DeliveryStatus::tryFrom($status);
                try {
                    $answer = $queue->resend(1, $destination, $kind === 'resendOne' ? $id : null, $status, $now);
                } catch (DestinationInputException $e) {
                    self::assertTrue($kind === 'resendAll' && !in_array($from, [DeliveryStatus::Failed, DeliveryStatus::Withheld], true), "$what: refused ({$e->getMessage()})");
                    self::assertSame($before, DeliveryFacts::read(self::$db), "$what: refused, and wrote");

                    return;
                }
                self::assertFalse($kind === 'resendAll' && !in_array($from, [DeliveryStatus::Failed, DeliveryStatus::Withheld], true), "$what: a send again from $status was not refused");
                if (isset($world['deleted'][$destination])) {
                    self::assertNull($answer, "$what: a deleted destination has nothing to send again");
                    break;
                }
                $queued = $kind === 'resendOne' ? $model->resendOne(1, $destination, $id, $now) : $model->resendAll(1, $destination, $from, $now - 90 * 86400, 5000, $now);
                self::assertSame(['queued' => $queued, 'more' => false], $answer, "$what: how many were queued again");
                $moved = ['pending' => $queued];
                break;
            case 'release':
                $answer = (new DestinationQueue($conn))->releaseHeldForCurrency(1, $now);
                self::assertSame($model->release(1, WithheldFor::NoCurrency, $now), $answer, "$what: how many were released");
                $moved = ['pending' => $answer];
                break;
            case 'conversion':
                // Deleted or restored; its currency lost or recorded.
                $field = ['gone', 'gone', 'uncurrencied', 'uncurrencied'][$p[1] % 4];
                $set = $p[2] % 3 !== 0;
                self::fixture('UPDATE 202_conversion_logs SET ' . ($field === 'gone' ? 'deleted = ' . ($set ? 1 : 0) : 'currency = ' . ($set ? 'NULL' : "'USD'")) . " WHERE conv_id = $conv");
                $world[$field] = array_diff_key($world[$field], [$conv => true]) + ($set ? [$conv => true] : []);

                return;
            case 'europe':
                $world['europe'] = !$world['europe'];

                return;
            case 'test':
                $adapter = new ScriptedDestination(static fn (?int $c, int $d, bool $test): SendResult => self::answer(['D', 'F', 'R'][$p[2] % 3], $now));
                $queue = new DestinationQueue($conn, new DestinationStore($conn, [ScriptedDestination::TYPE => $adapter]));
                try {
                    $answer = $queue->testFire(1, $destination, $now);
                } catch (DestinationInputException) {
                    self::assertSame(self::UNREADABLE, $destination, "$what: refused");
                    break;
                }
                if (isset($world['deleted'][$destination])) {
                    self::assertNull($answer, "$what: a deleted destination is not tested");
                    break;
                }
                self::assertNotSame(self::UNREADABLE, $destination);
                $result = self::answer(['D', 'F', 'R'][$p[2] % 3], $now);
                $model->put((int) $answer['delivery_id'], ['user' => 1, 'destination' => $destination, 'conv' => null, 'kind' => 'test', 'status' => $result->delivered ? 'sent' : 'failed',
                    'attempts' => 1, 'claim' => null, 'next' => $now, 'code' => $result->status, 'error' => $result->reason, 'sent_at' => $result->delivered ? $now : null, 'created' => $now]);
                self::assertSame($result->delivered, $answer['valid'], "$what: valid is whether it was delivered");
                self::assertCount(1, array_diff_key(DeliveryFacts::read(self::$db), $before), "$what: one row logged");
                break;
        }

        $after = DeliveryFacts::read(self::$db);
        self::agree($model, $after, $what);
        DeliveryFacts::now($after);
        $moves = DeliveryFacts::between($before, $after, $acts, $what);
        if ($moved !== null) {
            foreach ($moved as $to => $n) {
                self::assertSame($n, count(array_filter($moves, static fn (array $m): bool => $m[2] === $to)), "$what: it says $n became $to (CLAUDE.md #13)");
            }
        }
        foreach ($after as $id => $row) {
            if ($row['kind'] === 'test') {
                self::assertSame($before[$id] ?? $row, $row, "$what: a test send's log line was written again");
            }
            if (in_array($id, array_column(array_filter($moves, static fn (array $m): bool => $m[2] === 'pending'), 0), true)) {
                $world['died'] = array_diff_key($world['died'], [$id => true]);
            }
            // A row still waiting has tries left, but for the ones a dead worker counted and never answered for.
            self::assertFalse($row['status'] === 'pending' && $row['attempts'] >= NotificationOutbox::MAX_ATTEMPTS + ($world['died'][$id] ?? 0),
                "$what: delivery $id waits with {$row['attempts']} tries counted");
        }
    }

    /** @param array<int, array<string, mixed>> $rows */
    private static function idOf(array $rows, ?int $conv, int $destination): int
    {
        foreach ($rows as $id => $row) {
            if ($row['conv'] === $conv && $row['destination'] === $destination && $row['kind'] === 'conversion') {
                return $id;
            }
        }
        self::fail("conversion $conv was sent to destination $destination, which has no row for it");
    }

    public function testSequencesOfRunsDeletesAndSendAgainsKeepTheQueueLawful(): void
    {
        $kinds = self::KINDS;
        Property::forAllSequences(
            'whatever a destination\'s queue goes through, a row moves only as DeliveryStatus lists, a run answers for the rows it moved, and a delivery the platform took is recorded',
            self::fresh(...),
            static fn (Randomizer $r, int $i): array => [$i < 3 ? 'queue' : $kinds[$r->getInt(0, count($kinds) - 1)], [$r->getInt(0, 999), $r->getInt(0, 999), $r->getInt(0, 999), $r->getInt(0, 999)]],
            self::apply(...),
            120,
            40
        );
        $this->addToAssertionCount(1);
    }

    /** The positive control: the generator reaches every state and every answer, so the sequences above are not vacuous. */
    public function testTheSequencesReachEveryStateAndEveryAnswer(): void
    {
        $world = self::fresh();
        $r = new Randomizer(new \Random\Engine\Mt19937(20261130));
        $kinds = self::KINDS;
        $seen = [];
        $sends = 0;
        for ($i = 0; $i < 3000; $i++) {
            if ($i % 100 === 0) {
                $world = self::fresh();
            }
            self::apply($world, [$i % 100 < 3 ? 'queue' : $kinds[$r->getInt(0, count($kinds) - 1)], [$r->getInt(0, 999), $r->getInt(0, 999), $r->getInt(0, 999), $r->getInt(0, 999)]], $i);
            foreach ($world['model']->rows as $row) {
                $seen[$row['status']] = true;
                $seen['tries ' . min(8, $row['attempts'])] = true;
            }
            $sends += count($world['died']);
        }
        ksort($seen);
        self::assertSame(['cancelled', 'failed', 'pending', 'sent', 'tries 0', 'tries 1', 'tries 2', 'tries 3', 'tries 4', 'tries 5', 'tries 6', 'tries 7', 'withheld'], array_keys($seen));
        self::assertGreaterThan(0, $sends, 'a worker died in a send at least once');
    }

    /**
     * A row is tried MAX_ATTEMPTS times and then failed. A worker that dies
     * in a send has counted the try, so its death is one of the eight; only
     * a death in the eighth send (which leaves the row waiting with every
     * try counted) costs a ninth.
     */
    public function testARowIsSentEightTimesAndANinthOnlyWhenAWorkerDiedInTheEighth(): void
    {
        $retry = [0, 2, 0, 0];
        $die = [0, 11, 0, 0];
        $tick = ['tick', [3, 0, 0, 0]];
        foreach (['never' => [9, 8, 8], 'in the eighth send' => [8, 9, 9], 'in the third send' => [3, 8, 8]] as $when => [$death, $sends, $tries]) {
            $world = self::fresh();
            self::apply($world, ['queue', [0, 0, 0, 0]], 0);
            for ($run = 1; $run <= 10; $run++) {
                self::apply($world, ['run', $run === $death ? $die : $retry], $run);
                self::apply($world, $tick, $run);
                $row = array_values($world['model']->rows)[0];
                self::assertSame(
                    $run < $sends ? ['pending', $run] : ['failed', $tries],
                    [$row['status'], $row['attempts']],
                    "a worker dies $when: after run $run"
                );
            }
        }
    }
}
