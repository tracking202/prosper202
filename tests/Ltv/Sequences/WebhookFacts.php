<?php

declare(strict_types=1);

namespace Tests\Ltv\Sequences;

use PHPUnit\Framework\Assert;
use Prosper202\Ltv\DeliveryStatus;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Ltv\WebhookStatus;

/**
 * What must hold of 202_ltv_webhooks and 202_ltv_webhook_deliveries between
 * any two moments: asked of the tables themselves, before and after. Each
 * rule is an entry of the catalogue (SEQB-LTV-…).
 */
final class WebhookFacts
{
    /** What an operation may do that nothing else may. */
    public const RUN = 'run';
    public const REQUEUE = 'requeue';
    public const REVIVE = 'revive';
    public const DELETE = 'delete';

    private const SET_ASIDE = [DeliveryStatus::HELD, DeliveryStatus::HELD_ON_REVIVAL, DeliveryStatus::EXPIRED];

    /**
     * @return array{hooks: array<int, string>, deliveries: array<int, array{hook: int, user: int, event: string, body: string, status: string, attempts: int, next: int, code: ?int, said: ?string, created: int}>}
     */
    public static function read(\mysqli $db): array
    {
        $out = ['hooks' => [], 'deliveries' => []];
        foreach ($db->query('SELECT webhook_id, status FROM 202_ltv_webhooks ORDER BY webhook_id')->fetch_all(MYSQLI_ASSOC) as $r) {
            $out['hooks'][(int) $r['webhook_id']] = (string) $r['status'];
        }
        foreach ($db->query('SELECT * FROM 202_ltv_webhook_deliveries ORDER BY delivery_id')->fetch_all(MYSQLI_ASSOC) as $r) {
            $out['deliveries'][(int) $r['delivery_id']] = [
                'hook' => (int) $r['webhook_id'], 'user' => (int) $r['user_id'], 'event' => (string) $r['event_name'], 'body' => sha1((string) $r['payload']),
                'status' => (string) $r['status'], 'attempts' => (int) $r['attempts'], 'next' => (int) $r['next_attempt_at'],
                'code' => $r['last_status_code'] === null ? null : (int) $r['last_status_code'], 'said' => $r['last_response_body'], 'created' => (int) $r['created_at'],
            ];
        }

        return $out;
    }

    /**
     * The rules of one moment.
     *
     * @param array{hooks: array<int, string>, deliveries: array<int, array<string, mixed>>} $now
     * @param bool $reachable false when the test forced rows into states no sequence reaches
     */
    public static function now(array $now, bool $reachable = true): void
    {
        foreach ($now['deliveries'] as $id => $row) {
            $state = DeliveryStatus::tryFrom($row['status']);
            if (!$reachable) {
                continue;
            }
            Assert::assertNotNull($state, "delivery $id holds a status no case names ('{$row['status']}')");
            Assert::assertLessThanOrEqual(MysqlWebhookRepository::MAX_ATTEMPTS, $row['attempts'], "delivery $id was tried more than MAX_ATTEMPTS times");
            if ($state === DeliveryStatus::Pending) {
                Assert::assertLessThan(MysqlWebhookRepository::MAX_ATTEMPTS, $row['attempts'], "delivery $id waits with every attempt spent");
            }
            if ($state === DeliveryStatus::Delivered) {
                Assert::assertGreaterThan(0, $row['attempts'], "delivery $id is delivered and no attempt was counted");
            }
            if ($state === DeliveryStatus::Failed) {
                Assert::assertTrue(in_array($row['said'], self::SET_ASIDE, true) || $row['attempts'] === MysqlWebhookRepository::MAX_ATTEMPTS,
                    "delivery $id is failed after {$row['attempts']} attempts and says neither that it was held nor that it expired: " . var_export($row['said'], true));
            }
        }
    }

    /**
     * The rules of a change, while only $acts ran.
     *
     * @param array{hooks: array<int, string>, deliveries: array<int, array<string, mixed>>} $before
     * @param array{hooks: array<int, string>, deliveries: array<int, array<string, mixed>>} $after
     * @param list<string> $acts
     * @return list<array{0: int, 1: string, 2: string}> the deliveries' moves: [id, from, to]
     */
    public static function between(array $before, array $after, array $acts, string $what): array
    {
        $moves = [];
        foreach ($before['hooks'] as $id => $was) {
            if (!array_key_exists($id, $after['hooks'])) {
                Assert::assertContains(self::DELETE, $acts, "$what: webhook $id is gone and nothing deleted it");
                continue;
            }
            $is = $after['hooks'][$id];
            if ($was === $is) {
                continue;
            }
            $from = WebhookStatus::tryFrom($was);
            $to = WebhookStatus::tryFrom($is);
            Assert::assertNotNull($from, "$what: webhook $id held '$was', which no case names, and was made '$is'");
            Assert::assertNotNull($to, "$what: webhook $id was given a status no case names ('$is')");
            Assert::assertTrue($from->canMoveTo($to), "$what: webhook $id moved $was to $is");
            Assert::assertContains($to === WebhookStatus::Dead ? self::RUN : self::REVIVE, $acts, "$what: webhook $id became $is with nothing that may make it so");
            if ($to === WebhookStatus::Dead) {
                $spent = array_filter($after['deliveries'], static fn (array $d, int $did): bool => $d['hook'] === $id && $d['status'] === 'failed'
                    && $d['attempts'] === MysqlWebhookRepository::MAX_ATTEMPTS && ($before['deliveries'][$did] ?? null) !== $d, ARRAY_FILTER_USE_BOTH);
                Assert::assertNotSame([], $spent, "$what: webhook $id was marked dead and none of its deliveries spent its last attempt");
            }
        }
        foreach ($before['deliveries'] as $id => $was) {
            if (!array_key_exists($id, $after['deliveries'])) {
                // A webhook's delete is two statements: its deliveries go first, and for a moment the webhook is still there.
                Assert::assertContains(self::DELETE, $acts, "$what: delivery $id is gone and nothing deleted its webhook");
                continue;
            }
            $is = $after['deliveries'][$id];
            foreach (['hook', 'user', 'event', 'body', 'created'] as $fixed) {
                Assert::assertSame($was[$fixed], $is[$fixed], "$what: delivery $id changed its $fixed");
            }
            $from = DeliveryStatus::tryFrom($was['status']);
            if ($from === null || $from === DeliveryStatus::Delivered) {
                Assert::assertSame($was, $is, "$what: delivery $id was '{$was['status']}' and was written; " . ($from === null ? 'a status no case names is never acted on' : 'delivered is final'));
                continue;
            }
            $requeued = false;
            if ($was['status'] !== $is['status']) {
                $to = DeliveryStatus::tryFrom($is['status']);
                Assert::assertNotNull($to, "$what: delivery $id was given a status no case names ('{$is['status']}')");
                Assert::assertTrue($from->canMoveTo($to), "$what: delivery $id moved {$was['status']} to {$is['status']}, which DeliveryStatus::next() does not list");
                $moves[] = [$id, $was['status'], $is['status']];
                $requeued = $to === DeliveryStatus::Pending;
                if ($requeued) {
                    Assert::assertContains(self::REQUEUE, $acts, "$what: delivery $id was put back in the queue with no revival that asked for it");
                    Assert::assertSame([0, $is['created']], [$is['attempts'], $is['next']], "$what: delivery $id is back in the queue with its attempts, or not due at its queueing");
                }
            }
            $delta = $is['attempts'] - $was['attempts'];
            if ($delta !== 0 && !$requeued) {
                if ($delta === 1) {
                    Assert::assertContains(self::RUN, $acts, "$what: delivery $id's attempts rose with no run");
                    Assert::assertSame(DeliveryStatus::Pending, $from, "$what: delivery $id's attempts rose while it was {$was['status']}");
                } else {
                    Assert::assertSame([0, 'pending', 'pending'], [$is['attempts'], $was['status'], $is['status']], "$what: delivery $id's attempts went from {$was['attempts']} to {$is['attempts']}");
                    Assert::assertContains(self::REQUEUE, $acts, "$what: delivery $id's attempts were reset with no revival that asked for it");
                }
            }
            if ($from === DeliveryStatus::Failed && !$requeued) {
                Assert::assertSame($was, $is, "$what: delivery $id is failed, did not move, and was written all the same");
            }
        }
        foreach (array_diff_key($after['deliveries'], $before['deliveries']) as $id => $row) {
            Assert::assertSame(['pending', 0], [$row['status'], $row['attempts']], "$what: delivery $id was not queued pending and untried");
        }

        return $moves;
    }
}
