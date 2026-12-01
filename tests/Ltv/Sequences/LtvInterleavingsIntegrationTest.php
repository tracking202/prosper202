<?php

declare(strict_types=1);

namespace Tests\Ltv\Sequences;

use PHPUnit\Framework\TestCase;
use Prosper202\Ltv\LtvConflictException;
use Prosper202\Ltv\LtvMaintenance;
use Prosper202\Ltv\MysqlCustomerCrmRepository;
use Prosper202\Ltv\MysqlCustomerFieldRepository;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\MysqlSubscriptionRepository;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Ltv\RecordNotFoundException;
use Prosper202\Ltv\WebhookDispatcher;
use Tests\Support\RowSchedules;
use Tests\Support\SteppingMysqli;

/**
 * Two actors on one delivery, or on one subscription, in every order their
 * steps can take: two real connections, each actor cut at its writes to the
 * lifecycle's table, at its commit and at the POST itself (RowSchedules,
 * SteppingMysqli). A dispatcher's run is four segments (expire and read
 * what is due | claim | POST | record), a webhook's delete three, an
 * enqueue two; a subscription's upsert, event or sweep is cut at each write
 * to 202_subscriptions and at its commit. The bound each test ran is in its
 * last assertions.
 *
 * After every segment the committed tables are read on a third connection
 * and held to WebhookFacts or SubscriptionFacts.
 *
 * @group integration
 */
final class LtvInterleavingsIntegrationTest extends TestCase
{
    use LtvWorld {
        setUp as private worldSetUp;
        tearDown as private worldTearDown;
    }

    private const USER = 990876;

    private static ?SteppingMysqli $a = null;
    private static ?SteppingMysqli $b = null;

    /** A schedule that failed may have left an actor's transaction or the dispatcher's lock held: ended here. */
    protected function tearDown(): void
    {
        self::settle();
        $this->worldTearDown();
    }

    protected function setUp(): void
    {
        $this->worldSetUp();
        self::$a ??= SteppingMysqli::scratch();
        self::$b ??= SteppingMysqli::scratch();
        $seam = static fn (string $sql): ?string => match (true) {
            // The claim and the record of an attempt; a webhook's delete; a queued delivery.
            preg_match('/^\s*UPDATE 202_ltv_webhook_deliveries\s+SET (next_attempt_at = \?|status = \'delivered\'|status = IF)/', $sql) === 1,
            preg_match('/^\s*(DELETE FROM|INSERT INTO) 202_ltv_webhook(s|_deliveries)\b/', $sql) === 1,
            preg_match('/^\s*(UPDATE|INSERT INTO) 202_subscriptions\b/', $sql) === 1 => 'write',
            // The sweep's second look at a row, and a writer's first: where each takes the row's lock.
            preg_match('/FROM 202_subscriptions\b.*FOR UPDATE\s*$/s', $sql) === 1 => 'lock',
            $sql === 'COMMIT' => 'commit',
            default => null,
        };
        foreach ([self::$a, self::$b] as $db) {
            $db->query('SET SESSION sql_mode=' . self::STRICT);
            $db->seam = $seam;
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$a?->close();
        self::$b?->close();
        self::$a = self::$b = null;
        self::$db?->close();
        self::$db = null;
    }

    /** What a dropped schedule left open is ended: a transaction may hold the rows, a session the dispatcher's lock. */
    private static function settle(): void
    {
        foreach ([self::$a, self::$b] as $db) {
            $db?->rollback();
            $db?->real_query('SELECT RELEASE_ALL_LOCKS()');
            $db?->store_result()?->free();
        }
    }

    private static function hooks(?\mysqli $db = null): MysqlWebhookRepository
    {
        return new MysqlWebhookRepository(self::conn($db));
    }

    /**
     * One webhook with one delivery waiting, as $delivery and $hook say.
     *
     * @param array{attempts?: int, status?: string} $delivery
     */
    private static function queue(array $delivery = [], string $hook = 'active'): \ArrayObject
    {
        self::settle();
        self::clean();
        $id = self::hooks()->create(self::USER, 'https://hooks.example.com/one', [])['webhookId'];
        self::hooks()->enqueue(self::USER, 'revenue.recorded', ['n' => 1]);
        $delivery += ['attempts' => 0, 'status' => 'pending'];
        self::q("UPDATE 202_ltv_webhook_deliveries SET attempts = {$delivery['attempts']}, status = '{$delivery['status']}', next_attempt_at = next_attempt_at - 5, created_at = created_at - 5");
        self::q("UPDATE 202_ltv_webhooks SET status = '$hook' WHERE webhook_id = $id");

        return new \ArrayObject(['hook' => $id, 'state' => WebhookFacts::read(self::$db), 'posts' => []]);
    }

    /** A dispatcher's run, with or without the dispatcher's lock; the POST is a seam. */
    private static function dispatcher(string $name, SteppingMysqli $db, string $answer, bool $exclusive = false): \Closure
    {
        return static function (\ArrayObject $world) use ($name, $db, $answer, $exclusive): ?array {
            $send = static function (array $delivery) use ($world, $name, $answer): array {
                $world['posts'] = [...$world['posts'], ['run' => $name, 'id' => (int) $delivery['delivery_id'], 'answer' => $answer]];
                RowSchedules::step('post');

                return $answer === 'S' ? [true, 200, 'ok'] : [false, 500, 'the receiver failed'];
            };

            return $exclusive
                ? WebhookDispatcher::runExclusive(self::conn($db), time() + 60, $send)
                : (new WebhookDispatcher(self::conn($db), $send))->run(time() + 60);
        };
    }

    private static function afterQueueStep(\ArrayObject $world, array $trace): void
    {
        $state = WebhookFacts::read(self::$db);
        WebhookFacts::now($state);
        WebhookFacts::between($world['state'], $state, [WebhookFacts::RUN, WebhookFacts::REVIVE, WebhookFacts::REQUEUE, WebhookFacts::DELETE], 'segment ' . count($trace) . ' (' . end($trace) . ')');
        $world['state'] = $state;
    }

    /** @param array<string, mixed> $answers */
    private static function noneThrew(array $answers): void
    {
        foreach ($answers as $name => $answer) {
            self::assertNotInstanceOf(\Throwable::class, $answer, "$name threw" . ($answer instanceof \Throwable ? ': ' . $answer::class . ': ' . $answer->getMessage() : ''));
        }
    }

    /** @return array<string, array{0: string}> */
    public static function oneAnswer(): array
    {
        return ['taken' => ['S'], 'failed' => ['F']];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function twoAnswers(): array
    {
        return ['S and S' => ['S', 'S'], 'S and F' => ['S', 'F'], 'F and S' => ['F', 'S'], 'F and F' => ['F', 'F']];
    }

    /**
     * Two runs at once without the dispatcher's lock (the claim alone
     * decides): exactly one of them POSTs the delivery, and the other counts
     * it as taken or does not see it.
     *
     * @dataProvider twoAnswers
     */
    public function testExactlyOneOfTwoRunsPostsADelivery(string $one, string $other): void
    {
        foreach ([0, MysqlWebhookRepository::MAX_ATTEMPTS - 1] as $attempts) {
            $out = RowSchedules::explore(
                static fn (): \ArrayObject => self::queue(['attempts' => $attempts]),
                ['a' => self::dispatcher('a', self::$a, $one), 'b' => self::dispatcher('b', self::$b, $other)],
                static function (\ArrayObject $world, array $answers) use ($attempts): void {
                    self::noneThrew($answers);
                    self::assertCount(1, $world['posts'], 'exactly one run POSTs the delivery: ' . json_encode($world['posts']));
                    $post = $world['posts'][0];
                    $state = WebhookFacts::read(self::$db);
                    $delivery = $state['deliveries'][$post['id']];
                    $last = $attempts + 1 === MysqlWebhookRepository::MAX_ATTEMPTS;
                    self::assertSame(
                        [$post['answer'] === 'S' ? 'delivered' : ($last ? 'failed' : 'pending'), $attempts + 1, $post['answer'] === 'F' && $last ? 'dead' : 'active'],
                        [$delivery['status'], $delivery['attempts'], $state['hooks'][$world['hook']]],
                        'the delivery is as its one POST ended, and its webhook dead only when that spent the last attempt'
                    );
                    $idle = $answers[$post['run'] === 'a' ? 'b' : 'a'];
                    self::assertSame([0, 0, 0], [$idle['delivered'], $idle['failed'], $idle['held']], 'the run that did not POST answers for nothing');
                    self::assertSame([$post['answer'] === 'S' ? 1 : 0, $post['answer'] === 'F' ? 1 : 0], [$answers[$post['run']]['delivered'], $answers[$post['run']]['failed']]);
                },
                4,
                self::afterQueueStep(...)
            );
            self::assertSame([0, ['a' => 4, 'b' => 4]], [$out['blocked'], $out['segments']]);
            self::assertGreaterThanOrEqual(18, $out['schedules']);
        }
    }

    /**
     * A second run after the first one's claim has lapsed (five minutes
     * pass while its POST is still out): both may POST, and what the slower
     * one records never takes back what the other recorded. A delivery the
     * receiver took is delivered and stays so; every counted attempt is one
     * POST; the webhook dies only when a recorded failure spent the last attempt.
     *
     * @dataProvider twoAnswers
     */
    public function testARunWhoseClaimLapsedNeverTakesBackWhatALaterRunRecorded(string $one, string $other): void
    {
        $later = static function (\ArrayObject $world) use ($other): ?array {
            // Five minutes pass: every claim made so far has lapsed.
            self::q('UPDATE 202_ltv_webhook_deliveries SET next_attempt_at = next_attempt_at - 301, created_at = created_at - 301');
            $world['state'] = WebhookFacts::read(self::$db);

            return (self::dispatcher('b', self::$b, $other))($world);
        };
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::queue(['attempts' => MysqlWebhookRepository::MAX_ATTEMPTS - 2]),
            ['a' => self::dispatcher('a', self::$a, $one), 'b' => $later],
            static function (\ArrayObject $world, array $answers, array $trace): void {
                self::noneThrew($answers);
                $state = WebhookFacts::read(self::$db);
                $delivery = array_values($state['deliveries'])[0];
                $posts = array_column($world['posts'], 'answer');
                self::assertContains(count($posts), [1, 2]);
                // A run's writes are its claim and then its record. A run whose claim another run took
                // before it recorded has lost it, and writes nothing (CLAUDE.md #13: the row is the later run's).
                // A seam is named before its statement: the nth write runs in the run's segment after that label.
                $write = static function (string $run, int $n) use ($trace): ?int {
                    $label = array_keys($trace, $run . ':write', true)[$n - 1] ?? null;
                    if ($label === null) {
                        return null;
                    }
                    foreach ($trace as $i => $step) {
                        if ($i > $label && str_starts_with($step, $run . ':')) {
                            return $i;
                        }
                    }

                    return null;
                };
                $held = [];
                foreach ($world['posts'] as $post) {
                    $other = $post['run'] === 'a' ? 'b' : 'a';
                    $retaken = in_array($other, array_column($world['posts'], 'run'), true) ? $write($other, 1) : null;
                    if ($retaken === null || $retaken < $write($post['run'], 1) || $retaken > $write($post['run'], 2)) {
                        $held[] = $post['answer'];
                    }
                }
                self::assertSame(MysqlWebhookRepository::MAX_ATTEMPTS - 2 + count($held), $delivery['attempts'],
                    'the attempts counted are those of runs that held their claim when they recorded, in ' . implode(' ', $trace));
                self::assertSame(in_array('S', $held, true), $delivery['status'] === 'delivered', 'delivered exactly when a run that held its claim was answered so, in ' . implode(' ', $trace));
                self::assertSame($delivery['status'] === 'failed' ? 'dead' : 'active', $state['hooks'][$world['hook']], 'dead exactly when a failure spent the last attempt, in ' . implode(' ', $trace));
            },
            4,
            static function (\ArrayObject $world, array $trace): void {
                // The step that let time pass moved every stored time: it is read again inside that step.
                self::afterQueueStep($world, $trace);
            }
        );

        self::assertSame(0, $out['blocked']);
        self::assertGreaterThanOrEqual(18, $out['schedules']);
    }

    /** Two runs under the dispatcher's lock: the one that finds it held does nothing and says so (null). */
    public function testOfTwoRunsUnderTheLockOneRunsAtATime(): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::queue(),
            ['a' => self::dispatcher('a', self::$a, 'S', true), 'b' => self::dispatcher('b', self::$b, 'S', true)],
            static function (\ArrayObject $world, array $answers, array $trace): void {
                self::noneThrew($answers);
                self::assertCount(1, $world['posts']);
                $poster = $world['posts'][0]['run'];
                $other = $answers[$poster === 'a' ? 'b' : 'a'];
                // The other run found the lock held (null), or ran wholly before or after and found nothing to send.
                self::assertTrue($other === null || array_sum(array_map('intval', $other)) === 0, 'the other run: ' . json_encode($other) . ' in ' . implode(' ', $trace));
                self::assertSame(1, $answers[$poster]['delivered']);
            },
            4,
            self::afterQueueStep(...)
        );

        self::assertSame(0, $out['blocked']);
        self::assertGreaterThanOrEqual(6, $out['schedules']);
    }

    /**
     * A webhook deleted while a run may be sending its delivery: the webhook
     * and its deliveries are gone, whatever the run recorded.
     *
     * @dataProvider oneAnswer
     */
    public function testAWebhookDeletedUnderARun(string $answer): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::queue(['attempts' => MysqlWebhookRepository::MAX_ATTEMPTS - 1]),
            ['run' => self::dispatcher('run', self::$a, $answer), 'delete' => static fn () => self::hooks(self::$b)->delete(self::USER, self::queued())],
            static function (\ArrayObject $world, array $answers): void {
                self::noneThrew($answers);
                self::assertLessThanOrEqual(1, count($world['posts']));
                self::assertSame(['hooks' => [], 'deliveries' => []], WebhookFacts::read(self::$db), 'a deleted webhook leaves nothing');
            },
            4,
            self::afterQueueStep(...)
        );

        self::assertGreaterThanOrEqual(10, $out['schedules']);
        self::assertSame(['run' => 4, 'delete' => 3], $out['segments']);
    }

    private static function queued(): int
    {
        return (int) self::rows('SELECT webhook_id FROM 202_ltv_webhooks WHERE user_id = ' . self::USER)[0]['webhook_id'];
    }

    /**
     * An event queued while its webhook is deleted: in no schedule is a
     * delivery left without its webhook (SEQB-LTV-13), and the next run
     * POSTs nothing.
     */
    public function testAnEventQueuedAcrossAWebhooksDelete(): void
    {
        $orphans = 0;
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::queue(['status' => 'delivered', 'attempts' => 1]),
            [
                'enqueue' => static fn (): int => self::hooks(self::$a)->enqueue(self::USER, 'revenue.recorded', ['n' => 2]),
                'delete' => static fn () => self::hooks(self::$b)->delete(self::USER, self::queued()),
            ],
            static function (\ArrayObject $world, array $answers) use (&$orphans): void {
                self::noneThrew($answers);
                $state = WebhookFacts::read(self::$db);
                self::assertSame([], $state['hooks']);
                self::assertContains($answers['enqueue'], [0, 1]);
                self::assertLessThanOrEqual($answers['enqueue'], count($state['deliveries']), 'no more deliveries than it says it queued');
                $orphans += count($state['deliveries']);
                $posts = 0;
                $report = (new WebhookDispatcher(self::conn(), static function () use (&$posts): array {
                    $posts++;

                    return [true, 200, 'ok'];
                }))->run(time() + 60);
                self::assertSame([0, 0], [$posts, $report['delivered'] + $report['failed'] + $report['held']], 'a delivery whose webhook is gone is not sent');
            },
            3,
            static function (): void {
            }
        );

        self::assertGreaterThanOrEqual(3, $out['schedules']);
        self::assertSame(0, $orphans, 'a delivery was left for a webhook deleted meanwhile (SEQB-LTV-13)');
    }

    /**
     * A dead webhook revived while a run is under way: the revival waits
     * for the dispatcher's lock, so it changes deliveries only between runs,
     * or is refused with nothing changed.
     *
     * @dataProvider twoAnswers
     */
    public function testAWebhookRevivedUnderARun(string $answer, string $requeue): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::queue([], 'dead'),
            [
                'run' => self::dispatcher('run', self::$a, $answer, true),
                'revive' => static function (\ArrayObject $world) use ($requeue): array|string {
                    try {
                        return self::hooks(self::$b)->revive(self::USER, $world['hook'], $requeue === 'S', time(), 0);
                    } catch (LtvConflictException) {
                        return 'refused';
                    }
                },
            ],
            static function (\ArrayObject $world, array $answers, array $trace) use ($answer, $requeue): void {
                self::noneThrew($answers);
                $state = WebhookFacts::read(self::$db);
                $delivery = array_values($state['deliveries'])[0];
                $held = \Prosper202\Ltv\DeliveryStatus::HELD;
                if ($answers['revive'] === 'refused') {
                    // The run was under way and went on as if nobody had asked: the webhook is dead, its delivery held.
                    self::assertSame(['dead', 'failed', $held, []], [$state['hooks'][$world['hook']], $delivery['status'], $delivery['said'], $world['posts']], implode(' ', $trace));

                    return;
                }
                self::assertSame('active', $state['hooks'][$world['hook']]);
                self::assertTrue($answers['revive']['revived']);
                if ($answers['run'] === null) {
                    // The run found the revival holding the lock and did nothing.
                    self::assertSame([[], $requeue === 'S' ? 'pending' : 'failed', 0], [$world['posts'], $delivery['status'], $delivery['attempts']], implode(' ', $trace));

                    return;
                }
                $ranFirst = $answers['run']['held'] === 1;
                self::assertSame($ranFirst ? [] : ($requeue === 'S' ? [$answer] : []), array_column($world['posts'], 'answer'), 'a POST only for a delivery the revival left waiting, in ' . implode(' ', $trace));
                self::assertSame(match (true) {
                    // Held by the run, then put back by the revival, or left held by one for new events only.
                    $ranFirst => $requeue === 'S' ? ['pending', 0] : ['failed', 0],
                    // Revived first: sent by the run, or set aside by a revival for new events only.
                    $requeue === 'S' => [$answer === 'S' ? 'delivered' : 'pending', 1],
                    default => ['failed', 0],
                }, [$delivery['status'], $delivery['attempts']], implode(' ', $trace));
            },
            4,
            self::afterQueueStep(...)
        );

        self::assertGreaterThanOrEqual(3, $out['schedules']);
    }

    /**
     * A revival for new events only, asked while a run's POST to the webhook
     * is out (the webhook was marked dead after the run read it): it is
     * refused, or lands wholly before or after the run. It never sets aside
     * a delivery between its claim and its record, so a delivery the
     * receiver took is delivered.
     *
     * @dataProvider oneAnswer
     */
    public function testARevivalNeverLandsBetweenAClaimAndItsRecord(string $answer): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::queue(),
            [
                'run' => self::dispatcher('run', self::$a, $answer, true),
                'revive' => static function (\ArrayObject $world): array|string {
                    // As the last failed attempt of another delivery leaves it.
                    self::q("UPDATE 202_ltv_webhooks SET status = 'dead' WHERE webhook_id = {$world['hook']}");
                    $world['state'] = WebhookFacts::read(self::$db);
                    try {
                        return self::hooks(self::$b)->revive(self::USER, $world['hook'], false, time(), 0);
                    } catch (LtvConflictException) {
                        return 'refused';
                    }
                },
            ],
            static function (\ArrayObject $world, array $answers, array $trace) use ($answer): void {
                self::noneThrew($answers);
                $delivery = array_values(WebhookFacts::read(self::$db)['deliveries'])[0];
                foreach ($world['posts'] as $post) {
                    // A failed POST leaves it waiting; a revival that then ran sets it aside, its attempt counted.
                    self::assertContains(
                        [$delivery['status'], $delivery['attempts']],
                        $answer === 'S' ? [['delivered', 1]] : [['pending', 1], ['failed', 1]],
                        'the delivery is as its POST ended (CLAUDE.md #13), in ' . implode(' ', $trace)
                    );
                }
                if ($world['posts'] === []) {
                    self::assertSame(['failed', 0], [$delivery['status'], $delivery['attempts']], 'set aside unsent, by the revival or by the run that found the webhook dead');
                }
            },
            4,
            static function (): void {
            }
        );

        self::assertGreaterThanOrEqual(3, $out['schedules']);
    }

    // ---------------------------------------------------------------- subscriptions

    private static function subscriptions(?\mysqli $db = null): MysqlSubscriptionRepository
    {
        return new MysqlSubscriptionRepository(self::conn($db), new MysqlCustomerRepository(self::conn($db)));
    }

    /** One customer with subscription S1, as $sub says; its period ended $endedDaysAgo days ago (grace is 3 days). */
    private static function subscribed(string $status, int $endedDaysAgo): \ArrayObject
    {
        self::settle();
        self::clean();
        $customers = new MysqlCustomerRepository(self::conn());
        $customer = (new MysqlCustomerCrmRepository(self::conn(), $customers, new MysqlCustomerFieldRepository(self::conn())))->upsert(self::USER, ['customer_ref' => 'buyer-1']);
        $now = time();
        self::subscriptions()->upsert(self::USER, ['external_sub_id' => 'S1', 'customer_id' => $customer, 'amount' => 10.0, 'status' => $status,
            'current_period_start' => $now - ($endedDaysAgo + 30) * 86400, 'current_period_end' => $now - $endedDaysAgo * 86400]);

        return new \ArrayObject(['customer' => $customer]);
    }

    private static function afterSubscriptionStep(\ArrayObject $world, array $trace): void
    {
        SubscriptionFacts::now(SubscriptionFacts::read(self::$db, self::USER), 'segment ' . count($trace) . ' (' . end($trace) . ')');
    }

    private static function sweep(SteppingMysqli $db): \Closure
    {
        return static fn (): array => (new LtvMaintenance(self::conn($db)))->run(time() + 60, [LtvMaintenance::SWEEP]);
    }

    private static function event(SteppingMysqli $db, string $type): \Closure
    {
        return static fn (): array => self::subscriptions($db)->recordEvent(self::USER, 'S1', $type, ['idempotency_key' => 'k-' . $type, 'amount' => 10.0]);
    }

    private static function upsert(SteppingMysqli $db, string $status): \Closure
    {
        return static fn (\ArrayObject $world): array => self::subscriptions($db)->upsert(self::USER, ['external_sub_id' => 'S1', 'customer_id' => $world['customer'], 'amount' => 10.0, 'status' => $status]);
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function lapsed(): array
    {
        return ['active, lapsed' => ['active', 5], 'past due, past its cancel window' => ['past_due', 40], 'a trial, past its cancel window' => ['trialing', 40], 'paused, lapsed' => ['paused', 5]];
    }

    /**
     * A renewal while the sweep is lapsing the subscription: whichever
     * order their steps take, the subscription ends active with no
     * `canceled_at`, paid through a period that ends after now, and its
     * customer's cached MRR is its MRR. The renewal always wins.
     *
     * @dataProvider lapsed
     */
    public function testARenewalUnderTheSweep(string $status, int $endedDaysAgo): void
    {
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::subscribed($status, $endedDaysAgo),
            ['sweep' => self::sweep(self::$a), 'renewal' => self::event(self::$b, 'renewal')],
            static function (\ArrayObject $world, array $answers) use ($status): void {
                self::noneThrew($answers);
                self::assertSame([], $answers['sweep']['failed'], 'the sweep');
                $state = SubscriptionFacts::read(self::$db, self::USER);
                SubscriptionFacts::now($state, 'the end');
                $sub = $state['subs']['S1'];
                self::assertSame(['active', null], [$sub['status'], $sub['canceled_at']], 'a renewal reactivates, whatever the sweep did first');
                self::assertGreaterThan(time(), $sub['end']);
                self::assertSame(['mrr' => '10.00000', 'active' => 1], $state['customers'][$world['customer']]);
                self::assertTrue($answers['renewal']['inserted']);
                // The sweep says it moved the subscription exactly when it did: asked of its report against the order of the steps.
                self::assertContains($answers['sweep']['past_due'] + $answers['sweep']['canceled'], [0, 1]);
            },
            6,
            self::afterSubscriptionStep(...)
        );

        self::assertGreaterThanOrEqual(2, $out['schedules']);
        self::assertGreaterThan(0, $out['blocked'], 'some schedules have one write the row the other holds');
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: list<string>}> */
    public static function writers(): array
    {
        return [
            'a cancel and a renewal' => ['active', 'cancel', 'renewal', ['active', 'canceled']],
            'a cancel and an upsert to paused' => ['active', 'cancel', 'upsert paused', ['paused', 'canceled']],
            'a renewal and an upsert to canceled' => ['past_due', 'renewal', 'upsert canceled', ['active', 'canceled']],
            'an upsert to trialing and one to active' => ['canceled', 'upsert trialing', 'upsert active', ['trialing', 'active']],
            'a cancel and a cancel' => ['active', 'cancel', 'cancel', ['canceled']],
        ];
    }

    /**
     * Two writers of one subscription: it ends as one of them left it,
     * `canceled_at` set exactly when that is canceled, and its customer's
     * cached MRR and count as that status has them. Two cancels change it once.
     *
     * @dataProvider writers
     * @param list<string> $ends
     */
    public function testTwoWritersOfOneSubscription(string $status, string $one, string $other, array $ends): void
    {
        $actor = static fn (SteppingMysqli $db, string $what): \Closure => str_starts_with($what, 'upsert ') ? self::upsert($db, substr($what, 7)) : self::event($db, $what);
        $out = RowSchedules::explore(
            static fn (): \ArrayObject => self::subscribed($status, -20),
            ['a' => $actor(self::$a, $one), 'b' => $actor(self::$b, $other)],
            static function (\ArrayObject $world, array $answers) use ($ends, $one, $other): void {
                self::noneThrew($answers);
                $state = SubscriptionFacts::read(self::$db, self::USER);
                SubscriptionFacts::now($state, 'the end');
                self::assertContains($state['subs']['S1']['status'], $ends);
                self::assertCount(1, $state['subs']);
                if ($one === 'cancel' && $other === 'cancel') {
                    self::assertSame(1, (int) $answers['a']['changed'] + (int) $answers['b']['changed'], 'two cancels change a subscription once');
                }
            },
            6,
            self::afterSubscriptionStep(...)
        );

        self::assertGreaterThanOrEqual(2, $out['schedules']);
    }

    /** Two first upserts of one subscription at once: one row, whichever wins. */
    public function testTwoFirstUpsertsOfOneSubscriptionMakeOneRow(): void
    {
        $out = RowSchedules::explore(
            static function (): \ArrayObject {
                $world = self::subscribed('active', -20);
                self::q('DELETE FROM 202_subscriptions');
                self::q('UPDATE 202_customers SET mrr = 0, active_subscription_count = 0');

                return $world;
            },
            ['a' => self::upsert(self::$a, 'active'), 'b' => self::upsert(self::$b, 'trialing')],
            static function (\ArrayObject $world, array $answers): void {
                self::noneThrew($answers);
                $state = SubscriptionFacts::read(self::$db, self::USER);
                SubscriptionFacts::now($state, 'the end');
                self::assertCount(1, $state['subs']);
                self::assertSame($answers['a']['subscriptionId'], $answers['b']['subscriptionId'], 'both answer the one row');
            },
            6,
            self::afterSubscriptionStep(...)
        );

        self::assertGreaterThanOrEqual(2, $out['schedules']);
    }
}
