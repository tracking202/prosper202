<?php

declare(strict_types=1);

namespace Tests\Ltv\Sequences;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\LtvInputException;
use Prosper202\Ltv\LtvMaintenance;
use Prosper202\Ltv\MysqlCustomerCrmRepository;
use Prosper202\Ltv\MysqlCustomerFieldRepository;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\MysqlSubscriptionRepository;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Ltv\SubscriptionNotFoundException;
use Prosper202\Ltv\SubscriptionStatus;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * Sequences of what a billing system and the hourly sweep do to an
 * account's subscriptions: upserts that state any status and move a
 * subscription between customers, renewals, cancels and refunds (replayed
 * under the same key too), the sweep, and time passing.
 *
 * After every step: the status is one SubscriptionStatus names;
 * `canceled_at` is set exactly while the status is canceled; a trial
 * carries no MRR and an active subscription its amount's monthly figure;
 * every customer's cached MRR and active count are the sums over their
 * subscriptions; and what the step answered is what was stored.
 *
 * The repositories read the clock themselves, so time passes by moving
 * every stored time of the subscriptions back.
 *
 * @group integration
 */
final class SubscriptionSequencesIntegrationTest extends TestCase
{
    use LtvWorld;

    private const USER = 990875;
    private const SUBS = ['S1', 'S2', 'S3'];
    private const KINDS = ['upsert', 'upsert', 'upsert', 'renewal', 'renewal', 'cancel', 'cancel', 'refund', 'sweep', 'sweep', 'sweep', 'tick', 'tick', 'tick', 'bogus'];

    private static function subscriptions(): MysqlSubscriptionRepository
    {
        return new MysqlSubscriptionRepository(self::conn(), new MysqlCustomerRepository(self::conn()));
    }

    private static function fresh(): \ArrayObject
    {
        self::clean();
        $customers = new MysqlCustomerRepository(self::conn());
        $crm = new MysqlCustomerCrmRepository(self::conn(), $customers, new MysqlCustomerFieldRepository(self::conn()));
        // A webhook for every event: what the sweep announces is counted.
        (new MysqlWebhookRepository(self::conn()))->create(self::USER, 'https://hooks.example.com/all', []);

        return new \ArrayObject(['customers' => [$crm->upsert(self::USER, ['customer_ref' => 'buyer-1']), $crm->upsert(self::USER, ['customer_ref' => 'buyer-2'])], 'keys' => []]);
    }

    /** @param array{0: string, 1: list<int>} $op */
    private static function apply(\ArrayObject $world, array $op, int $i): void
    {
        [$kind, $p] = $op;
        $what = 'step ' . ($i + 1) . " ($kind)";
        $name = $p[0] % 8 === 7 ? 'S-missing' : self::SUBS[$p[0] % 3];

        if ($kind === 'tick') {
            // Days and an odd 137 seconds: no sum of them leaves a lapse within a second of the clock, where the test's reading and the sweep's could differ.
            $seconds = [86400, 4 * 86400, 31 * 86400, 40 * 86400][$p[0] % 4] + 137;
            self::q("UPDATE 202_subscriptions SET current_period_start = current_period_start - $seconds, current_period_end = current_period_end - $seconds,
                started_at = started_at - $seconds, canceled_at = canceled_at - $seconds WHERE user_id = " . self::USER);

            return;
        }
        $before = SubscriptionFacts::read(self::$db, self::USER);
        $was = $before['subs'][$name] ?? null;
        $started = time();

        switch ($kind) {
            case 'upsert':
                $status = [...SubscriptionStatus::values(), 'active', 'active', 'expired'][$p[1] % 8];
                $customer = $world['customers'][$p[2] % 2];
                $payload = ['external_sub_id' => $name, 'customer_id' => $customer, 'amount' => [10.0, 120.0, 0.0][$p[3] % 3], 'status' => $status,
                    'billing_interval' => ['month', 'year', 'week'][$p[2] % 3]];
                if ($p[3] % 4 === 0) {
                    $payload += ['current_period_start' => $started - 40 * 86400, 'current_period_end' => $started - 10 * 86400];
                }
                try {
                    $answer = self::subscriptions()->upsert(self::USER, $payload);
                } catch (LtvInputException $e) {
                    self::assertSame('expired', $status, "$what: refused ({$e->getMessage()})");
                    self::assertSame($before, SubscriptionFacts::read(self::$db, self::USER), "$what: refused, and wrote");
                    break;
                }
                self::assertNotSame('expired', $status, "$what: a status that is not one was taken");
                $after = SubscriptionFacts::read(self::$db, self::USER);
                $is = $after['subs'][$name];
                self::assertSame([$is['id'], $is['customer']], [$answer['subscriptionId'], $answer['customerId']], "$what: the ids it answers are the row's");
                self::assertSame([$status, $customer], [$is['status'], $is['customer']], "$what: the status and the customer it stated");
                if ($was !== null) {
                    self::assertSame($was['id'], $is['id'], "$what: an upsert of a known subscription made another row");
                    if ($was['status'] === 'canceled' && $status === 'canceled') {
                        self::assertSame($was['canceled_at'], $is['canceled_at'], "$what: a cancel is stamped once");
                    }
                }
                self::assertSame(array_diff_key($before['subs'], [$name => true]), array_diff_key($after['subs'], [$name => true]), "$what: another subscription was written");
                break;
            case 'renewal':
            case 'cancel':
            case 'refund':
            case 'bogus':
                // A key used before with the body it was used with is a replay; with another body it is a different event under a spent key.
                $spent = $world['keys'][$name . $kind] ?? null;
                $replay = $spent !== null && $kind !== 'cancel' && $p[1] % 3 === 0;
                $differs = $replay && $p[2] % 4 === 0;
                $key = $replay ? $spent['key'] : 'k' . $i . '-' . $p[1];
                $occurredAt = $replay && !$differs ? $spent['at'] : $started + ($differs ? 5 : 0);
                if ($was !== null && !$replay && $kind !== 'bogus') {
                    $world['keys'] = [$name . $kind => ['key' => $key, 'at' => $occurredAt]] + $world['keys'];
                }
                try {
                    $answer = self::subscriptions()->recordEvent(self::USER, $name, $kind, ['idempotency_key' => $key, 'occurred_at' => $occurredAt, 'amount' => 25.0]);
                    self::assertFalse($differs, "$what: a spent key was taken for an event with another occurred_at");
                } catch (SubscriptionNotFoundException) {
                    self::assertNull($was, "$what: the account's subscription was not found");
                    self::assertSame($before, SubscriptionFacts::read(self::$db, self::USER), "$what: not found, and wrote");
                    break;
                } catch (LtvInputException $e) {
                    self::assertTrue($kind === 'bogus' || ($differs && $was !== null), "$what: refused ({$e->getMessage()})");
                    self::assertSame($before, SubscriptionFacts::read(self::$db, self::USER), "$what: refused, and wrote");
                    break;
                }
                self::assertNotNull($was, "$what: an event was recorded for a subscription the account does not have");
                self::assertSame($replay, !$answer['changed'] && $kind !== 'cancel', "$what: a spent key with its own body is a replay, and a new key is not");
                $started = $occurredAt;
                self::assertNotSame('bogus', $kind);
                $after = SubscriptionFacts::read(self::$db, self::USER);
                $is = $after['subs'][$name];
                self::assertSame(array_diff_key($before['subs'], [$name => true]), array_diff_key($after['subs'], [$name => true]), "$what: another subscription was written");
                self::assertSame([$is['id'], $is['customer']], [$answer['subscriptionId'], $answer['customerId']]);
                if (!$answer['changed']) {
                    self::assertSame([$was, $before['events']], [$is, $after['events']], "$what: it says nothing changed (CLAUDE.md #13)");
                }
                if ($kind === 'cancel') {
                    self::assertSame($was['status'] !== 'canceled', $answer['changed'], "$what: a cancel changes a subscription exactly when it was not canceled");
                    self::assertSame('canceled', $is['status']);
                    self::assertSame($before['events'], $after['events'], "$what: a cancel moves no money");
                    if ($answer['changed']) {
                        self::assertSame($started, $is['canceled_at'], "$what: canceled when the billing system says");
                    }
                } else {
                    self::assertSame($answer['inserted'], $answer['changed'], "$what: a money event changes something exactly when its ledger row is new");
                    self::assertSame($before['events'] + ($answer['inserted'] ? 1 : 0), $after['events'], "$what: one ledger row for a new event, none for a replay");
                    if ($kind === 'refund') {
                        self::assertSame($was, $is, "$what: a refund moves money, not the subscription");
                    } elseif ($answer['inserted']) {
                        // Declared: a renewal makes a subscription active whatever it was, a canceled one included.
                        self::assertSame(['active', null, $started], [$is['status'], $is['canceled_at'], $is['start']], "$what: a renewal reactivates (from {$was['status']})");
                        self::assertGreaterThan(max($was['end'], $started), $is['end'], "$what: a renewal pays for a period that ends after the old one and after now");
                    }
                }
                break;
            case 'sweep':
                $report = (new LtvMaintenance(self::conn(), false, 1 + $p[1] % 3))->run($started + 60, [LtvMaintenance::SWEEP]);
                self::assertSame([[], []], [$report['failed'], $report['more']], "$what: the sweep ran to its end");
                $after = SubscriptionFacts::read(self::$db, self::USER);
                $moved = ['past_due' => 0, 'canceled' => 0];
                foreach ($before['subs'] as $sub => $b) {
                    $a = $after['subs'][$sub];
                    $from = SubscriptionStatus::from($b['status']);
                    $lapsedAt = $b['end'] + $b['grace'] * 86400;
                    $cancelAt = $lapsedAt + LtvMaintenance::CANCEL_AFTER_DAYS * 86400;
                    $expected = match (true) {
                        $from === SubscriptionStatus::Canceled => 'canceled',
                        $cancelAt < $started => 'canceled',
                        $lapsedAt < $started => 'past_due',
                        default => $b['status'],
                    };
                    self::assertSame($expected, $a['status'], "$what: subscription $sub was {$b['status']}, its period and grace ended " . ($started - $lapsedAt) . ' seconds ago');
                    if ($a['status'] !== $b['status']) {
                        self::assertContains(SubscriptionStatus::from($a['status']), $from->lapsesTo(), "$what: the sweep moved $sub {$b['status']} to {$a['status']}, which lapsesTo() does not name");
                        $moved[$a['status']]++;
                        self::assertSame(array_replace($b, ['status' => $a['status'], 'canceled_at' => $a['status'] === 'canceled' ? $cancelAt : null]), $a,
                            "$what: a lapse writes the status and, for a cancel, the end of its cancel window; nothing else");
                    } else {
                        self::assertSame($b, $a, "$what: subscription $sub did not lapse and was written");
                    }
                }
                self::assertSame($moved, ['past_due' => $report['past_due'], 'canceled' => $report['canceled']], "$what: the sweep's report is what it moved (CLAUDE.md #13)");
                self::assertSame(array_sum($moved), $report['announced'] + $report['unannounced'], "$what: every move is announced or counted as too old to announce");
                self::assertSame($report['announced'], $after['announced'] - $before['announced'], "$what: one subscription.changed queued for each move it says it announced");
                break;
        }
        SubscriptionFacts::now(SubscriptionFacts::read(self::$db, self::USER), $what);
    }

    private static function generated(Randomizer $r, int $i): array
    {
        return [$i < 2 ? 'upsert' : self::KINDS[$r->getInt(0, count(self::KINDS) - 1)], [$r->getInt(0, 999), $r->getInt(0, 999), $r->getInt(0, 999), $r->getInt(0, 999)]];
    }

    public function testSequencesOfUpsertsEventsAndSweepsKeepASubscriptionLawful(): void
    {
        Property::forAllSequences(
            'canceled_at is set exactly while a subscription is canceled, the customers\' cached MRR is the sum of their active subscriptions, the sweep moves only what lapsed, and every answer is what was stored',
            self::fresh(...),
            self::generated(...),
            self::apply(...),
            120,
            40
        );
        $this->addToAssertionCount(1);
    }

    /** The generator reaches every status by every writer: the sequences above are not vacuous. */
    public function testTheSequencesReachEveryMove(): void
    {
        $r = new Randomizer(new \Random\Engine\Mt19937(20261130));
        $seen = [];
        $world = self::fresh();
        for ($i = 0; $i < 3000; $i++) {
            if ($i % 60 === 0) {
                $world = self::fresh();
            }
            $op = self::generated($r, $i % 60);
            $before = SubscriptionFacts::read(self::$db, self::USER)['subs'];
            self::apply($world, $op, $i);
            foreach (SubscriptionFacts::read(self::$db, self::USER)['subs'] as $name => $sub) {
                if (isset($before[$name]) && $before[$name]['status'] !== $sub['status']) {
                    $seen[$op[0] . ': ' . $before[$name]['status'] . ' to ' . $sub['status']] = true;
                }
            }
        }
        foreach (['active', 'trialing', 'paused'] as $from) {
            self::assertArrayHasKey("sweep: $from to past_due", $seen);
            self::assertArrayHasKey("sweep: $from to canceled", $seen);
        }
        self::assertArrayHasKey('sweep: past_due to canceled', $seen);
        foreach (['trialing', 'past_due', 'paused', 'canceled'] as $from) {
            self::assertArrayHasKey("renewal: $from to active", $seen);
            self::assertArrayHasKey("upsert: $from to active", $seen);
        }
        foreach (['trialing', 'active', 'past_due', 'paused'] as $from) {
            self::assertArrayHasKey("cancel: $from to canceled", $seen);
        }
        self::assertSame([], array_filter(array_keys($seen), static fn (string $move): bool => str_starts_with($move, 'refund') || str_starts_with($move, 'bogus')));
    }

    /**
     * Every operation from a subscription forced into every stored state:
     * the five statuses and the empty value no case names, with
     * `canceled_at` as the status requires, its period current, lapsed, or
     * lapsed past the cancel window.
     */
    public function testEveryOperationFromEveryStoredState(): void
    {
        $domain = (static function (): \Generator {
            foreach ([...SubscriptionStatus::values(), ''] as $status) {
                foreach ([-10, 5, 50] as $endedDaysAgo) {
                    foreach (['renewal', 'cancel', 'refund', 'sweep', ...array_map(static fn (string $s): string => "upsert $s", SubscriptionStatus::values())] as $op) {
                        yield compact('status', 'endedDaysAgo', 'op');
                    }
                }
            }
        })();
        $checked = Property::exhaust('every operation from every stored state of a subscription', $domain, static function (array $case): void {
            $world = self::fresh();
            self::apply($world, ['upsert', [0, 1, 0, 1]], 0);
            $now = time();
            self::plant("UPDATE 202_subscriptions SET status = '{$case['status']}', canceled_at = " . ($case['status'] === 'canceled' ? $now - 3600 : 'NULL')
                . ', mrr = ' . ($case['status'] === 'trialing' ? 0 : 120) . ', current_period_start = ' . ($now - 90 * 86400)
                . ', current_period_end = ' . ($now - $case['endedDaysAgo'] * 86400) . " WHERE external_sub_id = 'S1'");
            // The cached sums follow the planted row, as a refresh would leave them.
            self::q('UPDATE 202_customers SET mrr = ' . ($case['status'] === 'active' ? 120 : 0) . ', active_subscription_count = ' . ($case['status'] === 'active' ? 1 : 0)
                . ' WHERE customer_id = ' . $world['customers'][0]);
            if ($case['status'] === '') {
                // A value no case names: every writer refuses it or leaves it, and nothing is written.
                $before = SubscriptionFacts::read(self::$db, self::USER);
                try {
                    match (true) {
                        $case['op'] === 'sweep' => (new LtvMaintenance(self::conn()))->run($now + 60, [LtvMaintenance::SWEEP]),
                        str_starts_with($case['op'], 'upsert') => self::subscriptions()->upsert(self::USER, ['external_sub_id' => 'S1', 'customer_id' => $world['customers'][0], 'amount' => 10.0, 'status' => substr($case['op'], 7)]),
                        default => self::subscriptions()->recordEvent(self::USER, 'S1', $case['op'], ['idempotency_key' => 'k']),
                    };
                    self::assertSame('sweep', $case['op'], 'a writer took a status no case names');
                } catch (\Prosper202\Lifecycle\UnknownState) {
                }
                self::assertSame($before, SubscriptionFacts::read(self::$db, self::USER), 'a subscription whose status no case names was written');

                return;
            }
            $op = str_starts_with($case['op'], 'upsert')
                ? ['upsert', [0, array_search(substr($case['op'], 7), SubscriptionStatus::values(), true), 0, 1]]
                : [$case['op'], [0, 1, 0, 0]];
            self::apply($world, $op, 1);
        });

        self::assertSame(6 * 3 * 9, $checked);
    }
}
