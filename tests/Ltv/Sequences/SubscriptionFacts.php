<?php

declare(strict_types=1);

namespace Tests\Ltv\Sequences;

use PHPUnit\Framework\Assert;
use Prosper202\Ltv\MysqlSubscriptionRepository;
use Prosper202\Ltv\SubscriptionStatus;

/**
 * What must hold of an account's subscriptions and of its customers' cached
 * sums at any moment: asked of the tables themselves. Each rule is an entry
 * of the catalogue (SEQB-LTV-…).
 */
final class SubscriptionFacts
{
    /**
     * @return array{subs: array<string, array<string, mixed>>, customers: array<int, array{mrr: string, active: int}>, events: int, announced: int}
     */
    public static function read(\mysqli $db, int $user): array
    {
        $rows = static fn (string $sql): array => $db->query($sql)->fetch_all(MYSQLI_ASSOC);
        $out = ['subs' => [], 'customers' => [], 'events' => 0, 'announced' => 0];
        foreach ($rows('SELECT * FROM 202_subscriptions WHERE user_id = ' . $user . ' ORDER BY subscription_id') as $r) {
            $out['subs'][(string) $r['external_sub_id']] = [
                'id' => (int) $r['subscription_id'], 'customer' => (int) $r['customer_id'], 'status' => (string) $r['status'], 'amount' => (string) $r['amount'],
                'interval' => (string) $r['billing_interval'], 'count' => (int) $r['billing_interval_count'], 'mrr' => (string) $r['mrr'],
                'start' => (int) $r['current_period_start'], 'end' => (int) $r['current_period_end'], 'grace' => (int) $r['grace_days'],
                'canceled_at' => $r['canceled_at'] === null ? null : (int) $r['canceled_at'],
            ];
        }
        foreach ($rows('SELECT customer_id, mrr, active_subscription_count FROM 202_customers WHERE user_id = ' . $user) as $r) {
            $out['customers'][(int) $r['customer_id']] = ['mrr' => (string) $r['mrr'], 'active' => (int) $r['active_subscription_count']];
        }
        $out['events'] = (int) $rows('SELECT COUNT(*) AS n FROM 202_revenue_events WHERE user_id = ' . $user)[0]['n'];
        $out['announced'] = (int) $rows("SELECT COUNT(*) AS n FROM 202_ltv_webhook_deliveries WHERE event_name = 'subscription.changed' AND user_id = " . $user)[0]['n'];

        return $out;
    }

    /** The rules of one moment. */
    public static function now(array $state, string $what): void
    {
        $sums = [];
        foreach ($state['subs'] as $name => $sub) {
            $status = SubscriptionStatus::tryFrom($sub['status']);
            Assert::assertNotNull($status, "$what: subscription $name holds a status no case names ('{$sub['status']}')");
            Assert::assertSame($status === SubscriptionStatus::Canceled, $sub['canceled_at'] !== null,
                "$what: subscription $name is {$sub['status']} and canceled_at is " . var_export($sub['canceled_at'], true) . '; it is set exactly while the status is canceled');
            $monthly = MysqlSubscriptionRepository::normalizeMrr((float) $sub['amount'], $sub['interval'], $sub['count']);
            if ($status === SubscriptionStatus::Trialing) {
                Assert::assertSame(0.0, (float) $sub['mrr'], "$what: subscription $name is a trial and carries MRR");
            }
            if ($status === SubscriptionStatus::Active) {
                Assert::assertEqualsWithDelta($monthly, (float) $sub['mrr'], 0.00001, "$what: subscription $name is active and its MRR is not its amount's monthly figure");
                $sums[$sub['customer']] = ['mrr' => ($sums[$sub['customer']]['mrr'] ?? 0.0) + (float) $sub['mrr'], 'active' => ($sums[$sub['customer']]['active'] ?? 0) + 1];
            }
            Assert::assertGreaterThan($sub['start'], $sub['end'], "$what: subscription $name's period ends before it starts");
            Assert::assertArrayHasKey($sub['customer'], $state['customers'], "$what: subscription $name belongs to a customer that is not the account's");
        }
        foreach ($state['customers'] as $id => $cached) {
            Assert::assertEqualsWithDelta($sums[$id]['mrr'] ?? 0.0, (float) $cached['mrr'], 0.0001, "$what: customer $id's cached MRR is not the sum of their active subscriptions");
            Assert::assertSame($sums[$id]['active'] ?? 0, $cached['active'], "$what: customer $id's cached count of active subscriptions");
        }
    }
}
