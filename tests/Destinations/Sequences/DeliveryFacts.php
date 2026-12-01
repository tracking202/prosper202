<?php

declare(strict_types=1);

namespace Tests\Destinations\Sequences;

use PHPUnit\Framework\Assert;
use Prosper202\Destinations\DeliveryStatus;

/**
 * What must hold of 202_destination_deliveries between any two moments,
 * whatever ran in between: asked of the table itself, before and after, and
 * never of the model. Each rule is an entry of the catalogue (SEQB-DD-…).
 */
final class DeliveryFacts
{
    /** What may change a row's try count or bring its next try nearer. */
    public const CLAIM = 'claim';
    public const WAIT = 'wait';
    public const MAKE_DUE = 'makeDue';

    /**
     * Every row of the table, by id, as the model holds one.
     *
     * @return array<int, array{user: int, destination: int, conv: ?int, kind: string, status: string, attempts: int, claim: ?int, next: int, code: ?int, error: ?string, sent_at: ?int, created: int}>
     */
    public static function read(\mysqli $db): array
    {
        $result = $db->query('SELECT delivery_id, user_id, destination_id, conv_id, kind, status, attempts, claim_token, next_attempt_at, last_status_code, last_error, sent_at, created_at
            FROM 202_destination_deliveries ORDER BY delivery_id');
        Assert::assertInstanceOf(\mysqli_result::class, $result, 'the table was read');
        $rows = [];
        foreach ($result->fetch_all(MYSQLI_ASSOC) as $r) {
            $rows[(int) $r['delivery_id']] = [
                'user' => (int) $r['user_id'], 'destination' => (int) $r['destination_id'], 'conv' => $r['conv_id'] === null ? null : (int) $r['conv_id'],
                'kind' => (string) $r['kind'], 'status' => (string) $r['status'], 'attempts' => (int) $r['attempts'],
                'claim' => $r['claim_token'] === null ? null : (int) $r['claim_token'], 'next' => (int) $r['next_attempt_at'],
                'code' => $r['last_status_code'] === null ? null : (int) $r['last_status_code'], 'error' => $r['last_error'],
                'sent_at' => $r['sent_at'] === null ? null : (int) $r['sent_at'], 'created' => (int) $r['created_at'],
            ];
        }

        return $rows;
    }

    /**
     * The rules of one moment.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param list<string> $unknown stored values the test planted that no case names
     */
    public static function now(array $rows, array $unknown = []): void
    {
        $seen = [];
        foreach ($rows as $id => $row) {
            $state = DeliveryStatus::tryFrom($row['status']);
            if ($state === null) {
                Assert::assertContains($row['status'], $unknown, "delivery $id holds a status no case names");
                continue;
            }
            Assert::assertSame($state === DeliveryStatus::Sent, $row['sent_at'] !== null, "delivery $id: sent_at is set exactly when the row is sent (it is {$row['status']})");
            Assert::assertGreaterThanOrEqual(0, $row['attempts'], "delivery $id: tries are never negative");
            if ($row['claim'] !== null) {
                Assert::assertSame(DeliveryStatus::Pending, $state, "delivery $id: only a waiting row has a send out (claim_token), and it is {$row['status']}");
                Assert::assertGreaterThanOrEqual(1, $row['attempts'], "delivery $id: a claim counts its try");
            }
            if ($row['kind'] === 'conversion') {
                $key = $row['destination'] . ':' . $row['conv'];
                Assert::assertArrayNotHasKey($key, $seen, "delivery $id: a conversion is queued once for a destination");
                $seen[$key] = true;
            }
        }
    }

    /**
     * The rules of a change: $before became $after while only $acts ran
     * (CLAIM, WAIT, MAKE_DUE: the acts that may count a try, give one back,
     * or bring the next try nearer; a move back to pending resets both).
     *
     * @param array<int, array<string, mixed>> $before
     * @param array<int, array<string, mixed>> $after
     * @param list<string> $acts
     * @return list<array{0: int, 1: string, 2: string}> the moves made: [id, from, to]
     */
    public static function between(array $before, array $after, array $acts, string $what): array
    {
        $moves = [];
        foreach ($before as $id => $was) {
            Assert::assertArrayHasKey($id, $after, "$what: delivery $id was deleted; a delivery is a log line and stays");
            $is = $after[$id];
            foreach (['user', 'destination', 'conv', 'kind', 'created'] as $fixed) {
                Assert::assertSame($was[$fixed], $is[$fixed], "$what: delivery $id changed its $fixed");
            }
            $from = DeliveryStatus::tryFrom($was['status']);
            if ($from === null || $from === DeliveryStatus::Sent) {
                Assert::assertSame($was, $is, "$what: delivery $id was {$was['status']} and was written; " . ($from === null ? 'a status no case names is never acted on' : 'sent is final'));
                continue;
            }
            $requeued = false;
            if ($was['status'] !== $is['status']) {
                $to = DeliveryStatus::tryFrom($is['status']);
                Assert::assertNotNull($to, "$what: delivery $id was given a status no case names ({$is['status']})");
                Assert::assertTrue($from->canMoveTo($to), "$what: delivery $id moved {$was['status']} to {$is['status']}, which DeliveryStatus::next() does not list");
                // Said here and not only by the table: nothing reads a cancelled row again, so one put back would wait for a destination that is gone.
                Assert::assertFalse($from === DeliveryStatus::Cancelled && $to !== DeliveryStatus::Sent, "$what: delivery $id was cancelled and became {$is['status']}");
                $moves[] = [$id, $was['status'], $is['status']];
                $requeued = $to === DeliveryStatus::Pending;
            }
            if ($requeued) {
                Assert::assertSame([0, null, null, null, null], [$is['attempts'], $is['claim'], $is['code'], $is['error'], $is['sent_at']], "$what: delivery $id is back in the queue as a new row is");
                continue;
            }
            if ($is['claim'] !== null && $is['claim'] !== $was['claim']) {
                Assert::assertContains(self::CLAIM, $acts, "$what: delivery $id was given a claim token with no claim");
                Assert::assertSame($was['attempts'] + 1, $is['attempts'], "$what: delivery $id was claimed without its try counted");
            }
            if ($was['claim'] !== null && $is['claim'] === $was['claim']) {
                // SEQB-DD-16: only the send's own answer (which ends the claim) may bring its row's next try nearer.
                Assert::assertGreaterThanOrEqual($was['next'], $is['next'], "$what: delivery $id's next try came nearer while its send was out");
            }
            $delta = $is['attempts'] - $was['attempts'];
            if ($delta > 0) {
                Assert::assertContains(self::CLAIM, $acts, "$what: delivery $id's tries rose with no claim");
                Assert::assertSame(DeliveryStatus::Pending, $from, "$what: delivery $id's tries rose while it was {$was['status']}");
            } elseif ($delta < 0) {
                Assert::assertContains(self::WAIT, $acts, "$what: delivery $id's tries fell with no wait");
            }
            if ($is['next'] < $was['next']) {
                Assert::assertNotSame([], array_intersect([self::WAIT, self::MAKE_DUE], $acts), "$what: delivery $id's next try came nearer ({$was['next']} to {$is['next']}) with nothing that may bring it nearer");
            }
            if ($from !== DeliveryStatus::Pending && $was['status'] === $is['status']) {
                Assert::assertSame($was, $is, "$what: delivery $id is {$was['status']}, did not move, and was written all the same");
            }
        }

        return $moves;
    }
}
