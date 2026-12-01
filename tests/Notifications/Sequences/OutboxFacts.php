<?php

declare(strict_types=1);

namespace Tests\Notifications\Sequences;

use PHPUnit\Framework\Assert;
use Prosper202\Notifications\NotificationOutbox;
use Prosper202\Notifications\NotificationStatus;

/**
 * What must hold of 202_notification_pending between any two moments,
 * whatever ran in between: asked of the table itself, before and after.
 * Each rule is an entry of the catalogue (SEQB-NO-…).
 */
final class OutboxFacts
{
    private const FIXED = ['user', 'conv', 'pixel', 'destination', 'kind', 'generation', 'url', 'created'];

    /**
     * Every row, by id.
     *
     * @return array<int, array{user: int, conv: int, pixel: int, destination: int, kind: string, generation: int, status: string, url: string, attempts: int, next: int, error: ?string, created: int, sent_at: ?int}>
     */
    public static function read(\mysqli $db): array
    {
        $result = $db->query('SELECT * FROM 202_notification_pending ORDER BY notification_id');
        Assert::assertInstanceOf(\mysqli_result::class, $result, 'the outbox was read');
        $rows = [];
        foreach ($result->fetch_all(MYSQLI_ASSOC) as $r) {
            $rows[(int) $r['notification_id']] = [
                'user' => (int) $r['user_id'], 'conv' => (int) $r['conv_id'], 'pixel' => (int) $r['pixel_id'], 'destination' => (int) $r['destination'],
                'kind' => (string) $r['kind'], 'generation' => (int) $r['generation'], 'status' => (string) $r['status'], 'url' => (string) $r['url'],
                'attempts' => (int) $r['attempts'], 'next' => (int) $r['next_attempt_at'], 'error' => $r['last_error'], 'created' => (int) $r['created_at'],
                'sent_at' => $r['sent_at'] === null ? null : (int) $r['sent_at'],
            ];
        }

        return $rows;
    }

    /**
     * The rules of one moment.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param list<string> $unknown stored values the test planted that no case names
     * @param bool $reachable false when the test forced rows into states no sequence reaches (sent with no try counted)
     */
    public static function now(array $rows, array $unknown = [], bool $reachable = true): void
    {
        $generations = [];
        foreach ($rows as $id => $row) {
            $state = NotificationStatus::tryFrom($row['status']);
            if ($state === null) {
                Assert::assertContains($row['status'], $unknown, "notification $id holds a status no case names");
                continue;
            }
            Assert::assertSame($state === NotificationStatus::Sent, $row['sent_at'] !== null, "notification $id: sent_at is set exactly when the row is sent (it is {$row['status']})");
            if (!$reachable) {
                continue;
            }
            Assert::assertContains($row['kind'], [NotificationOutbox::KIND_REACHED, NotificationOutbox::KIND_CORRECTION, NotificationOutbox::KIND_RETRACTION], "notification $id: its kind");
            if ($row['kind'] === NotificationOutbox::KIND_REACHED) {
                Assert::assertSame(0, $row['generation'], "notification $id: an outcome is announced under one row per destination");
                Assert::assertNotSame(NotificationStatus::Suppressed, $state, "notification $id: only an amendment is suppressed");
            }
            if ($row['kind'] === NotificationOutbox::KIND_RETRACTION) {
                Assert::assertNotSame(NotificationStatus::Withheld, $state, "notification $id: a retraction is never withheld; it takes back what the network was told");
            }
            if ($state === NotificationStatus::Suppressed) {
                Assert::assertSame('', $row['url'], "notification $id: a suppressed amendment has nowhere to go");
            }
            if ($row['url'] === '') {
                // Suppressed, or suppressed and then stopped by a revival: never waiting, never tried.
                Assert::assertContains($state, [NotificationStatus::Suppressed, NotificationStatus::Cancelled], "notification $id is {$row['status']} with no address");
                Assert::assertSame(0, $row['attempts'], "notification $id has no address and a try counted");
            }
            if ($row['kind'] === NotificationOutbox::KIND_REACHED && $state === NotificationStatus::Cancelled && $row['attempts'] > 0) {
                // A reached is stopped after a try only by a later amendment of its outcome at its place (SEQB-NO-14).
                Assert::assertStringStartsWith(NotificationOutbox::SUPERSEDED, (string) $row['error'], "notification $id: a reached is stopped after a try only by a later amendment");
            }
            if (in_array($state, [NotificationStatus::Sent, NotificationStatus::Failed], true)) {
                Assert::assertGreaterThan(0, $row['attempts'], "notification $id is {$row['status']} and no try was counted");
            }
            $generations[$row['conv'] . ':' . $row['pixel'] . ':' . $row['destination'] . ':' . $row['kind']][] = $row['generation'];
        }
        foreach ($reachable ? $rows : [] as $id => $row) {
            if ($row['status'] !== NotificationStatus::Pending->value) {
                continue;
            }
            foreach ($rows as $later => $other) {
                // SEQB-NO-14: a queued amendment stops what waits before it at its place, so nothing of the outcome waits to land after it.
                Assert::assertFalse($later > $id && $other['conv'] === $row['conv'] && $other['pixel'] === $row['pixel'] && $other['destination'] === $row['destination']
                    && $other['kind'] !== NotificationOutbox::KIND_REACHED
                    && !in_array($other['status'], [NotificationStatus::Cancelled->value, NotificationStatus::Suppressed->value], true),
                    "notification $id ({$row['kind']}) still waits beside $later, a later {$other['kind']} ({$other['status']}) of the same conversion at the same place");
            }
        }
        foreach ($reachable ? $generations : [] as $key => $list) {
            Assert::assertSame(range(0, count($list) - 1), $list, "the generations at $key are numbered from 0 in the order they were recorded");
        }
    }

    /**
     * The rules of a change.
     *
     * @param array<int, array<string, mixed>> $before
     * @param array<int, array<string, mixed>> $after
     * @return array{moves: list<array{0: int, 1: string, 2: string}>, claimed: list<int>, added: list<int>} what happened in between
     */
    public static function between(array $before, array $after, string $what): array
    {
        $moves = [];
        $claimed = [];
        foreach ($before as $id => $was) {
            Assert::assertArrayHasKey($id, $after, "$what: notification $id was deleted");
            $is = $after[$id];
            foreach (self::FIXED as $fixed) {
                Assert::assertSame($was[$fixed], $is[$fixed], "$what: notification $id changed its $fixed");
            }
            $from = NotificationStatus::tryFrom($was['status']);
            if ($from === null || $from->isTerminal()) {
                Assert::assertSame($was, $is, "$what: notification $id was {$was['status']} and was written; " . ($from === null ? 'a status no case names is never acted on' : 'that state is final'));
                continue;
            }
            if ($was['status'] !== $is['status']) {
                $to = NotificationStatus::tryFrom($is['status']);
                Assert::assertNotNull($to, "$what: notification $id was given a status no case names ({$is['status']})");
                Assert::assertTrue($from->canMoveTo($to), "$what: notification $id moved {$was['status']} to {$is['status']}, which NotificationStatus::next() does not list");
                $moves[] = [$id, $was['status'], $is['status']];
                if ($from === NotificationStatus::Cancelled && $to === NotificationStatus::Pending) {
                    Assert::assertSame([NotificationOutbox::KIND_REACHED, 0, null], [$is['kind'], $is['attempts'], $is['error']], "$what: notification $id was queued again; only a reached stopped before any try is");
                }
            }
            $delta = $is['attempts'] - $was['attempts'];
            Assert::assertContains($delta, [0, 1], "$what: notification $id's tries went from {$was['attempts']} to {$is['attempts']}");
            if ($delta === 1) {
                Assert::assertSame(NotificationStatus::Pending, $from, "$what: notification $id's tries rose while it was {$was['status']}");
                $claimed[] = $id;
            }
            Assert::assertGreaterThanOrEqual($was['next'], $is['next'], "$what: notification $id's next try came nearer");
            if ($from !== NotificationStatus::Pending && $was['status'] === $is['status']) {
                Assert::assertSame($was, $is, "$what: notification $id is {$was['status']}, did not move, and was written all the same");
            }
        }
        $added = array_keys(array_diff_key($after, $before));
        foreach ($added as $id) {
            // Created in an initial state; cancelled when the transaction that created it also stopped it (a replacement's reached, where its predecessor was heard).
            $state = NotificationStatus::tryFrom($after[$id]['status']);
            Assert::assertContains($state, [...NotificationStatus::initial(), NotificationStatus::Cancelled], "$what: notification $id was created {$after[$id]['status']}");
            Assert::assertSame([0, null], [$after[$id]['attempts'], $after[$id]['sent_at']], "$what: notification $id was created with a try counted or a send recorded");
        }

        return ['moves' => $moves, 'claimed' => $claimed, 'added' => $added];
    }
}
