<?php

declare(strict_types=1);

namespace Tests\Ltv\Sequences;

use PHPUnit\Framework\TestCase;
use Prosper202\Lifecycle\UnknownState;
use Prosper202\Ltv\DeliveryStatus;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Ltv\RecordNotFoundException;
use Prosper202\Ltv\WebhookDispatcher;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * Sequences of what happens to an account's LTV webhooks and their
 * deliveries, through the code that does it: events queued, the
 * dispatcher's run against receivers that take a delivery, fail it or
 * throw, time passing (backoffs, and the seven days after which an unsent
 * delivery expires), a dead webhook revived with and without its missed
 * deliveries, a webhook deleted with deliveries waiting, and a webhook whose
 * stored status no case names.
 *
 * After every step: the rules of WebhookFacts, and what the step answered
 * is what the tables show (CLAUDE.md #13).
 *
 * The dispatcher and the repositories read the clock themselves, so time
 * passes by moving every stored time of the queue back.
 *
 * @group integration
 */
final class WebhookSequencesIntegrationTest extends TestCase
{
    use LtvWorld;

    private const USER = 990873;
    private const OTHER_USER = 990874;
    private const EVENTS = ['revenue.recorded', 'subscription.changed'];
    private const KINDS = ['enqueue', 'enqueue', 'enqueue', 'run', 'run', 'run', 'run', 'run', 'run', 'tick', 'tick', 'tick', 'tick',
        'revive', 'revive', 'delete', 'create', 'disable', 'runExclusive', 'struggle', 'struggle'];
    /** How a POST ends: the receiver took it (S), answered 500 (F), or the sender threw (X). */
    private const ANSWERS = ['S', 'S', 'F', 'F', 'F', 'F', 'X'];

    private static function hooks(): MysqlWebhookRepository
    {
        return new MysqlWebhookRepository(self::conn());
    }

    private static function fresh(): \ArrayObject
    {
        self::clean();
        // One webhook for one event, one for every event, and another account's.
        $first = self::hooks()->create(self::USER, 'https://hooks.example.com/one', ['revenue.recorded'])['webhookId'];
        $second = self::hooks()->create(self::USER, 'https://hooks.example.com/all', [])['webhookId'];
        self::hooks()->create(self::OTHER_USER, 'https://hooks.example.com/theirs', [])['webhookId'];
        self::hooks()->enqueue(self::OTHER_USER, 'revenue.recorded', ['n' => 0]);

        return new \ArrayObject(['hooks' => [$first, $second], 'delivered' => [], 'n' => 0]);
    }

    /** Every stored time of the queue moved back: $seconds pass. */
    private static function pass(int $seconds): void
    {
        self::q("UPDATE 202_ltv_webhook_deliveries SET next_attempt_at = next_attempt_at - $seconds, created_at = created_at - $seconds, updated_at = updated_at - $seconds");
    }

    /** @param array{0: string, 1: list<int>} $op */
    private static function apply(\ArrayObject $world, array $op, int $i, bool $reachable = true): void
    {
        [$kind, $p] = $op;
        $what = 'step ' . ($i + 1) . " ($kind)";
        $hookIds = $world['hooks'];
        $hook = $hookIds === [] || $p[0] % 7 === 6 ? 999000 + $p[0] : $hookIds[$p[0] % count($hookIds)];
        $acts = [];

        if ($kind === 'tick') {
            self::pass([61, 301, 3600, 3600, 3600, 3600, 8 * 86400][$p[0] % 7]);

            return;
        }
        if ($kind === 'struggle') {
            // Runs an hour apart whose every POST fails: how a webhook dies.
            for ($n = 1 + $p[1] % 6; $n > 0; $n--) {
                self::apply($world, ['run', [$p[0], 2, 0]], $i, $reachable);
                self::pass(3600);
            }

            return;
        }
        if ($kind === 'disable') {
            // A stored status the lifecycle does not name: the column's `disabled`.
            self::q("UPDATE 202_ltv_webhooks SET status = 'disabled' WHERE webhook_id = $hook AND user_id = " . self::USER);

            return;
        }
        $before = WebhookFacts::read(self::$db);
        $mine = static fn (array $state): array => array_filter($state['deliveries'], static fn (array $d): bool => $d['user'] === self::USER);

        switch ($kind) {
            case 'create':
                if (count($hookIds) >= 3) {
                    return;
                }
                $world['hooks'] = [...$hookIds, self::hooks()->create(self::USER, 'https://hooks.example.com/n' . $i, $p[1] % 2 === 0 ? [] : ['subscription.changed'])['webhookId']];
                break;
            case 'enqueue':
                $event = self::EVENTS[$p[1] % 2];
                $queued = self::hooks()->enqueue(self::USER, $event, ['n' => ++$world['n']]);
                $after = WebhookFacts::read(self::$db);
                $added = array_diff_key($after['deliveries'], $before['deliveries']);
                self::assertCount($queued, $added, "$what: it says how many it queued");
                $subscribed = self::rows('SELECT webhook_id FROM 202_ltv_webhooks WHERE user_id = ' . self::USER
                    . " AND status IN ('active', 'dead') AND (subscribed_events = '' OR FIND_IN_SET('$event', subscribed_events) > 0)");
                self::assertEqualsCanonicalizing(array_map('intval', array_column($subscribed, 'webhook_id')), array_column($added, 'hook'),
                    "$what: one delivery for each webhook of the account that is active or dead and takes the event, and for no other");
                break;
            case 'delete':
                try {
                    self::hooks()->delete(self::USER, $hook);
                    self::assertContains($hook, $hookIds, "$what: a webhook that is not the account's was deleted");
                } catch (RecordNotFoundException) {
                    self::assertNotContains($hook, $hookIds, "$what: the account's webhook was not found");
                }
                $world['hooks'] = array_values(array_diff($hookIds, [$hook]));
                $acts = [WebhookFacts::DELETE];
                $after = WebhookFacts::read(self::$db);
                self::assertSame([], array_filter($after['deliveries'], static fn (array $d): bool => $d['hook'] === $hook), "$what: a deleted webhook left deliveries");
                self::assertSame(array_diff_key($before['hooks'], [$hook => true]), $after['hooks'], "$what: only that webhook is gone");
                break;
            case 'revive':
                $requeue = $p[1] % 2 === 0;
                $was = $before['hooks'][$hook] ?? null;
                $answer = null;
                try {
                    $answer = self::hooks()->revive(self::USER, $hook, $requeue, time(), 0);
                } catch (RecordNotFoundException) {
                    self::assertNull($was, "$what: the account's webhook was not found");
                } catch (UnknownState) {
                    self::assertSame('disabled', $was, "$what: refused as a status no case names");
                }
                $after = WebhookFacts::read(self::$db);
                $acts = $requeue ? [WebhookFacts::REVIVE, WebhookFacts::REQUEUE] : [WebhookFacts::REVIVE];
                if ($answer === null || $was !== 'dead') {
                    self::assertSame($before, $after, "$what: nothing to revive, and something was written");
                    self::assertContains($answer, [null, ['revived' => false, 'requeued' => 0, 'attempts_reset' => 0, 'held' => 0]], "$what: its answer");
                    break;
                }
                self::assertSame('active', $after['hooks'][$hook], "$what: the webhook is active again");
                $counted = ['requeued' => 0, 'attempts_reset' => 0, 'held' => 0];
                foreach ($before['deliveries'] as $id => $d) {
                    $now = $after['deliveries'][$id];
                    if ($d['hook'] !== $hook) {
                        self::assertSame($d, $now, "$what: a delivery of another webhook was written");
                        continue;
                    }
                    $expected = match (true) {
                        $d['status'] === 'delivered' => $d,
                        $requeue && $d['status'] === 'failed' && $d['created'] >= time() - WebhookDispatcher::MAX_AGE_SECONDS - 2
                            => array_replace($d, ['status' => 'pending', 'attempts' => 0, 'next' => $d['created']]),
                        $requeue && $d['status'] === 'pending' => array_replace($d, ['attempts' => 0]),
                        !$requeue && $d['status'] === 'pending' => array_replace($d, ['status' => 'failed', 'code' => null, 'said' => DeliveryStatus::HELD_ON_REVIVAL]),
                        default => $d,
                    };
                    self::assertSame($expected, $now, "$what: delivery $id after the revival" . ($requeue ? ' with what it missed' : ' for new events only'));
                    $counted['requeued'] += (int) ($d['status'] === 'failed' && $now['status'] === 'pending');
                    $counted['attempts_reset'] += (int) ($d['status'] === 'pending' && $d['attempts'] > 0 && $now['attempts'] === 0);
                    $counted['held'] += (int) ($d['status'] === 'pending' && $now['status'] === 'failed');
                }
                self::assertSame(['revived' => true] + $counted, $answer, "$what: it counts what it did (CLAUDE.md #13)");
                break;
            case 'run':
            case 'runExclusive':
                $acts = [WebhookFacts::RUN];
                $posts = [];
                $send = static function (array $delivery) use (&$posts, $p): array {
                    $answer = self::ANSWERS[($p[1] + $p[2] * count($posts)) % count(self::ANSWERS)];
                    $posts[] = ['id' => (int) $delivery['delivery_id'], 'hook' => (int) $delivery['webhook_id'], 'answer' => $answer,
                        'status' => WebhookFacts::read(self::$db)['hooks'][(int) $delivery['webhook_id']] ?? 'gone'];

                    return match ($answer) {
                        'S' => [true, 200, 'ok'],
                        'F' => [false, 500, 'the receiver failed'],
                        'X' => throw new \RuntimeException('the sender broke'),
                    };
                };
                $started = time();
                $report = $kind === 'run'
                    ? (new WebhookDispatcher(self::conn(), $send))->run(time() + 60)
                    : WebhookDispatcher::runExclusive(self::conn(), time() + 60, $send);
                $ended = time();
                self::assertIsArray($report, "$what: no other run holds the dispatcher's lock");
                $after = WebhookFacts::read(self::$db);

                $posted = array_column($posts, 'answer', 'id');
                self::assertCount(count($posts), $posted, "$what: a delivery was POSTed twice in one run");
                $counted = ['delivered' => 0, 'failed' => 0, 'held' => 0, 'expired' => 0];
                foreach ($before['deliveries'] as $id => $d) {
                    $now = $after['deliveries'][$id];
                    $due = $d['status'] === 'pending' && $d['next'] <= $ended;
                    $old = $d['created'] < $ended - WebhookDispatcher::MAX_AGE_SECONDS;
                    $hookWas = $before['hooks'][$d['hook']];
                    if (isset($posted[$id])) {
                        self::assertTrue($due && !$old, "$what: delivery $id was POSTed, and it was not waiting, due and younger than seven days");
                        self::assertSame('active', $hookWas, "$what: delivery $id was POSTed to a webhook that was $hookWas");
                        self::assertNotContains($id, $world['delivered'], "$what: delivery $id was POSTed again after its receiver took it");
                        $spent = $d['attempts'] + 1 >= MysqlWebhookRepository::MAX_ATTEMPTS;
                        self::assertSame(
                            [$posted[$id] === 'S' ? 'delivered' : ($spent ? 'failed' : 'pending'), $d['attempts'] + 1],
                            [$now['status'], $now['attempts']],
                            "$what: delivery $id after its POST was answered {$posted[$id]}"
                        );
                        if ($now['status'] === 'pending') {
                            self::assertGreaterThanOrEqual($started + 2 ** $now['attempts'] * 60, $now['next'], "$what: delivery $id is due again before its backoff");
                        }
                        $counted[$posted[$id] === 'S' ? 'delivered' : 'failed']++;
                        continue;
                    }
                    if (!$due || $d['next'] > $started) {
                        // Not due when the run began: left, unless the clock ticked over during the run.
                        self::assertTrue($now === $d || $d['next'] > $started, "$what: delivery $id was not due and was written");
                        continue;
                    }
                    if ($old) {
                        self::assertSame(['failed', $d['attempts'], DeliveryStatus::EXPIRED], [$now['status'], $now['attempts'], $now['said']], "$what: delivery $id is older than seven days and was not expired");
                        $counted['expired']++;
                    } elseif ($hookWas === 'dead' || ($hookWas === 'active' && $after['hooks'][$d['hook']] === 'dead')) {
                        // Dead before the run, or marked dead by an earlier delivery of this run.
                        self::assertSame(['failed', $d['attempts'], DeliveryStatus::HELD], [$now['status'], $now['attempts'], $now['said']], "$what: delivery $id of a dead webhook was not held");
                        $counted['held']++;
                    } elseif ($hookWas === 'disabled') {
                        self::assertSame([$d['attempts'] + 1, DeliveryStatus::WEBHOOK_NOT_ACTIVE], [$now['attempts'], $now['said']], "$what: delivery $id of a webhook that is not a state spends an attempt unsent");
                        $counted['failed']++;
                    } else {
                        self::fail("$what: delivery $id was waiting, due, young and its webhook active, and it was not POSTed");
                    }
                }
                self::assertSame($counted, array_intersect_key($report, $counted), "$what: the run's report is what it did (CLAUDE.md #13)");
                self::assertSame([0, 0, false], [$report['taken'], $report['deferred'], $report['more']], "$what: nothing was taken by another run, deferred or left");
                foreach ($posts as $post) {
                    // Not only at the run's start: a webhook an earlier delivery of this run marked dead is sent nothing more.
                    self::assertSame('active', $post['status'], "$what: delivery {$post['id']} was POSTed to a webhook that was {$post['status']} when the POST began");
                    if ($post['answer'] === 'S') {
                        $world['delivered'] = [...$world['delivered'], $post['id']];
                    }
                }
                break;
        }

        $after = WebhookFacts::read(self::$db);
        WebhookFacts::now($after, $reachable);
        WebhookFacts::between($before, $after, $acts, $what);
        if (!in_array($kind, ['delete', 'run', 'runExclusive'], true)) {
            // A run is every account's; nothing else is.
            self::assertSame(array_diff_key($before['deliveries'], $mine($before)), array_diff_key($after['deliveries'], $mine($after)), "$what: another account's deliveries were written");
            $theirs = static fn (array $state): array => array_diff_key($state['hooks'], array_flip($hookIds), array_flip($world['hooks']));
            self::assertSame($theirs($before), $theirs($after), "$what: another account's webhook was written");
        }
    }

    private static function generated(Randomizer $r, int $i): array
    {
        return [$i === 0 ? 'enqueue' : self::KINDS[$r->getInt(0, count(self::KINDS) - 1)], [$r->getInt(0, 999), $r->getInt(0, 999), $r->getInt(0, 999)]];
    }

    public function testSequencesOfEventsRunsRevivalsAndDeletesKeepTheQueueLawful(): void
    {
        Property::forAllSequences(
            'a delivery moves only as DeliveryStatus lists and a webhook only as WebhookStatus lists, every POST is one waiting delivery of an active webhook, and every answer is what was stored',
            self::fresh(...),
            self::generated(...),
            static fn (\ArrayObject $world, array $op, int $i) => self::apply($world, $op, $i),
            100,
            40
        );
        $this->addToAssertionCount(1);
    }

    /** The generator reaches every state of both lifecycles: the sequences above are not vacuous. */
    public function testTheSequencesReachEveryState(): void
    {
        $r = new Randomizer(new \Random\Engine\Mt19937(20261130));
        $seen = [];
        $world = self::fresh();
        for ($i = 0; $i < 3000; $i++) {
            if ($i % 100 === 0) {
                $world = self::fresh();
            }
            self::apply($world, self::generated($r, $i % 100), $i);
            $state = WebhookFacts::read(self::$db);
            foreach ($state['deliveries'] as $d) {
                $seen['delivery ' . $d['status'] . ($d['status'] === 'failed' ? ': ' . strtok((string) $d['said'], ':') : '')] = true;
            }
            foreach ($state['hooks'] as $status) {
                $seen['webhook ' . $status] = true;
            }
        }
        ksort($seen);
        self::assertSame([
            'delivery delivered', 'delivery failed: expired', 'delivery failed: held', 'delivery failed: the receiver failed',
            'delivery pending', 'webhook active', 'webhook dead', 'webhook disabled',
        ], array_values(array_filter(array_keys($seen), static fn (string $k): bool => !in_array($k, ['delivery failed: endpoint not active', 'delivery failed: error'], true))));
    }

    /**
     * Every operation from one delivery forced into every stored state,
     * under a webhook in every stored state: 4 delivery statuses (one of
     * them the empty value no case names) x 3 attempt counts x young or
     * older than seven days x due or not x 3 webhook statuses (one of them
     * `disabled`, which no case names) x 7 operations.
     */
    public function testEveryOperationFromEveryStoredState(): void
    {
        $domain = (static function (): \Generator {
            foreach (['pending', 'delivered', 'failed', ''] as $status) {
                foreach ([0, 3, MysqlWebhookRepository::MAX_ATTEMPTS - 1] as $attempts) {
                    foreach ([60, 8 * 86400] as $age) {
                        foreach ([-5, 900] as $dueIn) {
                            foreach (['active', 'dead', 'disabled'] as $hook) {
                                foreach ([['run', 0], ['run', 2], ['runExclusive', 0], ['revive', 0], ['revive', 1], ['delete', 0], ['enqueue', 0]] as [$kind, $pick]) {
                                    yield compact('status', 'attempts', 'age', 'dueIn', 'hook', 'kind', 'pick');
                                }
                            }
                        }
                    }
                }
            }
        })();
        $checked = Property::exhaust('every operation from every stored state of a delivery and its webhook', $domain, static function (array $case): void {
            self::clean();
            $hook = self::hooks()->create(self::USER, 'https://hooks.example.com/one', [])['webhookId'];
            $bystander = self::hooks()->create(self::USER, 'https://hooks.example.com/two', ['subscription.changed'])['webhookId'];
            $now = time();
            $said = $case['status'] === 'failed' ? "'" . DeliveryStatus::HELD . "'" : 'NULL';
            self::plant("INSERT INTO 202_ltv_webhook_deliveries SET webhook_id = $hook, user_id = " . self::USER . ", event_name = 'revenue.recorded', payload = '{}',
                status = '{$case['status']}', attempts = {$case['attempts']}, next_attempt_at = " . ($now + $case['dueIn']) . ", last_response_body = $said,
                created_at = " . ($now - $case['age']) . ', updated_at = ' . ($now - $case['age']));
            self::q("UPDATE 202_ltv_webhooks SET status = '{$case['hook']}' WHERE webhook_id = $hook");
            $world = new \ArrayObject(['hooks' => [$hook, $bystander], 'delivered' => [], 'n' => 0]);
            self::apply($world, [$case['kind'], [0, $case['pick'], 0]], 0, false);
        });

        self::assertSame(4 * 3 * 2 * 2 * 3 * 7, $checked);
    }
}
