<?php

declare(strict_types=1);

namespace Tests\Notifications;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Database\Connection;
use Prosper202\Delivery\DeliveryLog;
use Prosper202\Delivery\Outbox;
use Prosper202\Delivery\RetryPolicy;
use Prosper202\Notifications\OldSlackNotices;
use Prosper202\Notifications\SlackNoticeQueue;
use Prosper202\Notifications\SlackWebhook;

/**
 * A Slack notice is queued by the request and sent by the cron job through the
 * delivery queue (202_outbox), to the account's webhook as it is when sent, by
 * the shared retry rules, and kept as the log of what became of it. The
 * transport is a fake; the queue's SQL runs on the scratch server.
 *
 * @group integration
 */
final class SlackNoticeQueueIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const ACCOUNT = 990081;
    private const OTHER = 990082;
    private const NONE = 990083;
    private const NOW = 1_800_000_000;
    private const HOOK = 'https://hooks.slack.com/services/T0/B0/queue-secret-path';
    private const OTHER_HOOK = 'https://other.slack.example/services/T0/B0/other-secret';

    /** @var list<array<int, mixed>> */
    private array $sent = [];

    /** @var list<int> statuses the fake transport answers in turn; 200 once they run out */
    private array $answers = [];
    /** What the fake transport's answers ask to wait, and what it runs while a notice is being sent. */
    private ?string $retryAfter = null;
    private ?\Closure $onSend = null;
    /** Whether an answer of 0 takes all the time the notice is given, and what an answer says. */
    private bool $hangs = false;
    private ?string $says = null;

    private int $now = self::NOW;
    private string $log = '';
    private string|false $savedLog = false;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        foreach ([self::ACCOUNT => self::HOOK, self::OTHER => self::OTHER_HOOK, self::NONE => ''] as $user => $hook) {
            self::user($user);
            self::row('202_users_pref', ['user_id' => $user, 'user_slack_incoming_webhook' => $hook]);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    private static function cleanUp(): void
    {
        foreach ([self::ACCOUNT, self::OTHER, self::NONE] as $user) {
            foreach (['202_outbox', '202_delivery_receivers', '202_slack_notices', '202_users_pref', '202_users'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $user");
            }
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        foreach (['202_outbox', '202_delivery_receivers', '202_slack_notices'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::ACCOUNT . ', ' . self::OTHER . ', ' . self::NONE . ')');
        }
        self::q('UPDATE 202_users_pref SET user_slack_incoming_webhook = ' . self::str(self::HOOK)
            . ' WHERE user_id = ' . self::ACCOUNT);
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-slack-queue-');
        $this->savedLog = ini_get('error_log');
        ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->savedLog === false ? '' : $this->savedLog);
        @unlink($this->log);
    }

    private function queue(): SlackNoticeQueue
    {
        $transport = function (array $options): array {
            $this->sent[] = $options;
            [$run, $this->onSend] = [$this->onSend, null];
            $run === null || $run();
            $status = array_shift($this->answers) ?? 200;
            $this->now += $this->hangs && $status === 0 ? $options[CURLOPT_TIMEOUT] : 0;

            return ['status' => $status, 'error' => $status === 0 ? 'Operation timed out' : null, 'retry_after' => $this->retryAfter,
                'primary_ip' => null, 'location' => null, 'body' => $this->says ?? ($status === 404 ? 'no_service' : 'ok')];
        };
        $resolve = static fn (string $host): array => match ($host) {
            'hooks.slack.com' => ['93.184.216.34'],
            'other.slack.example', 'third.slack.example' => ['93.184.216.35'],
            default => [],
        };

        return new SlackNoticeQueue(
            new Connection(self::requireScratch()),
            fn (): int => $this->now,
            new SlackWebhook(new WebhookSender(new WebhookGuard($resolve, ''), $transport))
        );
    }

    /** @return array<string, int|string|null>|null */
    private function stored(int $id): ?array
    {
        $found = self::requireScratch()->query('SELECT * FROM 202_outbox WHERE channel = \'slack\' AND delivery_id = ' . $id);
        self::assertInstanceOf(\mysqli_result::class, $found);

        return $found->fetch_assoc();
    }

    /** @return array<string, mixed> the delivery log's row */
    private static function shown(int $id, int $user = self::ACCOUNT): array
    {
        $row = (new DeliveryLog(self::requireScratch()))->find($user, DeliveryLog::SLACK, $id);
        self::assertNotNull($row);

        return $row;
    }

    private function logged(): string
    {
        return (string) file_get_contents($this->log);
    }

    public function testADeliveredNoticeIsPostedToTheAccountsWebhookAndStaysInTheLogWithoutItsText(): void
    {
        $id = $this->queue()->queue(self::ACCOUNT, 'failed_login', 'payload={"text":"buyer@example.com"}');
        $row = $this->stored($id);
        self::assertNotNull($row);
        self::assertSame(['0', (string) self::NOW, (string) self::NOW], [$row['attempts'], $row['next_attempt_at'], $row['created_at']]);
        self::assertMatchesRegularExpression('/^msg_slack_[0-9a-f]{32}$/D', (string) $row['message_id']);

        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10));
        self::assertCount(1, $this->sent);
        self::assertSame(self::HOOK, $this->sent[0][CURLOPT_URL]);
        self::assertSame('payload={"text":"buyer@example.com"}', $this->sent[0][CURLOPT_POSTFIELDS]);
        self::assertSame(SlackNoticeQueue::SEND_TIMEOUT, $this->sent[0][CURLOPT_TIMEOUT], 'nobody waits on the cron');
        $row = $this->stored($id);
        self::assertSame(['delivered', '', '200'], [$row['status'] ?? null, $row['payload'] ?? null, (string) ($row['last_status_code'] ?? '')],
            'its text is not kept');
        $shown = self::shown($id);
        self::assertSame(['https://hooks.slack.com', 'failed_login', 'delivered', false, null],
            [$shown['endpoint'], $shown['event'], $shown['status'], $shown['can_replay'], $shown['first_failed_at']]);
        self::assertSame('', $this->logged());
    }

    /** The log is a list of what was sent, not a copy of it: neither the text nor the webhook's path is in it. */
    public function testTheLogNeverHoldsANoticesTextOrItsWebhook(): void
    {
        $waiting = $this->queue()->queue(self::ACCOUNT, 'failed_login', 'payload={"text":"buyer@example.com"}');
        $failed = $this->queue()->queue(self::ACCOUNT, 'failed_login', 'payload={"text":"buyer@example.com"}');
        $this->answers = [404];
        $this->queue()->sendDue(10, [$failed]);

        $page = (new DeliveryLog(self::requireScratch()))->page(self::ACCOUNT, DeliveryLog::CHANNELS, null, 10);
        self::assertSame([$failed, $waiting], array_column($page['rows'], 'delivery_id'));
        $json = json_encode($page, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('buyer@example.com', $json);
        self::assertStringNotContainsString('queue-secret-path', $json);
    }

    public function testTheWebhookIsTheAccountsAsItIsWhenSent(): void
    {
        $id = $this->queue()->queue(self::ACCOUNT, 'cb_key_verified', 'payload={}');
        self::q('UPDATE 202_users_pref SET user_slack_incoming_webhook = ' . self::str(self::OTHER_HOOK)
            . ' WHERE user_id = ' . self::ACCOUNT);

        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10));
        self::assertSame(self::OTHER_HOOK, $this->sent[0][CURLOPT_URL]);
        self::assertSame('delivered', $this->stored($id)['status'] ?? null);
    }

    /** One changed, and then removed, while a run is under way: no more of the run's notices go to the old one. */
    public function testAWebhookChangedDuringARunGetsNoMoreOfIt(): void
    {
        $ids = array_map(fn (string $n): int => $this->queue()->queue(self::ACCOUNT, $n, 'payload={}'), ['a', 'b', 'c']);
        $save = static fn (string $url) => self::q('UPDATE 202_users_pref SET user_slack_incoming_webhook = ' . self::str($url) . ' WHERE user_id = ' . self::ACCOUNT);
        $this->onSend = function () use ($save): void {
            $save(self::OTHER_HOOK);
            $this->onSend = static fn () => $save('');
        };

        self::assertSame(['sent' => 2, 'failed' => 1, 'retrying' => 0], $this->queue()->sendDue(10));
        self::assertSame([self::HOOK, self::OTHER_HOOK], array_column($this->sent, CURLOPT_URL));
        self::assertSame(SlackNoticeQueue::NO_RECEIVER, $this->stored($ids[2])['last_response_body'] ?? null);
    }

    /** An endpoint that repeats what it was sent, or where, tells the log nothing but its status. */
    public function testTheLogNeverRepeatsWhatTheWebhookSaid(): void
    {
        $said = 'got {"text":"Buyer Smith"} at team path T0/B0/queue-secret-path';
        $ids = [];
        foreach ([500, 400] as $status) {
            $ids[$status] = $this->queue()->queue(self::ACCOUNT, 'failed_login', 'payload={"text":"Buyer Smith"}');
            [$this->answers, $this->says] = [[$status], $said];
            $this->queue()->sendDue(10);
        }
        // As the old queue kept it.
        self::row('202_slack_notices', ['user_id' => self::OTHER, 'notice' => 'failed_login', 'body' => 'payload={}', 'attempts' => 2,
            'next_attempt_at' => self::NOW, 'created_at' => self::NOW, 'last_error' => 'the webhook answered 503: ' . $said]);
        self::q("UPDATE 202_users_pref SET user_slack_incoming_webhook = 'https://nowhere.slack.example/x' WHERE user_id = " . self::OTHER);
        $this->queue()->sendDue(10, []);
        (new OldSlackNotices(new Connection(self::requireScratch())))->takeDue(self::NOW);

        $rows = [...(new DeliveryLog(self::requireScratch()))->page(self::ACCOUNT, DeliveryLog::CHANNELS, null, 10)['rows'],
            ...(new DeliveryLog(self::requireScratch()))->page(self::OTHER, DeliveryLog::CHANNELS, null, 10)['rows']];
        self::q('UPDATE 202_users_pref SET user_slack_incoming_webhook = ' . self::str(self::OTHER_HOOK) . ' WHERE user_id = ' . self::OTHER);
        self::assertSame(['the webhook answered 400', 'the webhook answered 500', 'the webhook answered 503'], array_column($rows, 'reason'));
        self::assertStringContainsString('was not sent: the webhook answered 400', $this->logged());
        foreach ([json_encode($rows, JSON_THROW_ON_ERROR), $this->logged(), (string) json_encode([$this->stored($ids[500])['last_response_body'] ?? '', $this->stored($ids[400])['last_response_body'] ?? ''])] as $text) {
            self::assertDoesNotMatchRegularExpression('/Smith|secret-path|T0/', $text);
        }
    }

    /** A run ends in its time, whatever hangs in it, and an account whose webhook hung waits behind the others. */
    public function testWebhooksThatHangHoldNoRunPastItsTime(): void
    {
        $third = self::NONE;
        self::q("UPDATE 202_users_pref SET user_slack_incoming_webhook = 'https://third.slack.example/x' WHERE user_id = $third");
        try {
            $this->hangs = true;
            foreach ([self::ACCOUNT, self::OTHER, $third] as $user) {
                $this->queue()->queue($user, 'a', 'payload={}');
            }
            $this->answers = [0, 0, 0];
            $this->queue()->sendDue(10);
            self::assertSame(self::NOW + 20, $this->now);
            self::assertSame([10, 10], array_column($this->sent, CURLOPT_TIMEOUT), 'the third has no time left to be asked in');

            $this->now = self::NOW + 90;
            [$this->sent, $this->answers] = [[], [200, 0, 0]];
            $this->queue()->sendDue(10);
            self::assertSame(['https://third.slack.example/x', self::HOOK], array_slice(array_column($this->sent, CURLOPT_URL), 0, 2));
            self::assertLessThanOrEqual(self::NOW + 110, $this->now);

            // The try a webhook known to hang is owed is kept room for, and does not lengthen the run.
            self::q("DELETE FROM 202_outbox WHERE channel = 'slack'");
            self::q("DELETE FROM 202_delivery_receivers WHERE channel = 'slack'");
            self::q("INSERT INTO 202_delivery_receivers SET channel = 'slack', receiver_id = " . self::OTHER . ', user_id = ' . self::OTHER
                . ', standing = 2, tried_at = 1, failing_since = 1, failures = 1');
            $this->now = self::NOW + 300;
            foreach ([self::OTHER, self::ACCOUNT, $third] as $user) {
                $this->queue()->queue($user, 'a', 'payload={}');
            }
            [$this->sent, $this->answers] = [[], [0, 0, 0]];
            $this->queue()->sendDue(10);
            self::assertSame([10, 6, 4], array_column($this->sent, CURLOPT_TIMEOUT));
            self::assertSame(self::OTHER_HOOK, $this->sent[2][CURLOPT_URL]);
            self::assertSame(self::NOW + 320, $this->now);
        } finally {
            self::q("UPDATE 202_users_pref SET user_slack_incoming_webhook = '' WHERE user_id = $third");
        }
    }

    public function testANoticeThatGetsAnErrorIsRetriedByTheSharedRulesThenGivenUpOn(): void
    {
        $id = $this->queue()->queue(self::ACCOUNT, 'click_data_deleted', 'payload={}');
        $message = $this->stored($id)['message_id'] ?? null;
        $this->answers = array_fill(0, RetryPolicy::MAX_ATTEMPTS, 503);

        for ($try = 1; $try < RetryPolicy::MAX_ATTEMPTS; $try++) {
            self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 1], $this->queue()->sendDue(10), "try $try");
            $row = $this->stored($id);
            self::assertSame(['pending', (string) $try], [$row['status'] ?? null, (string) ($row['attempts'] ?? '')]);
            $wait = (int) $row['next_attempt_at'] - $this->now;
            $full = min(60 * 2 ** ($try - 1), 6 * 3600);
            self::assertLessThanOrEqual($full, $wait);
            self::assertGreaterThanOrEqual((int) floor($full * 0.8), $wait);
            self::assertStringContainsString('the webhook answered 503', (string) $row['last_response_body']);
            self::assertStringNotContainsString('queue-secret-path', (string) $row['last_response_body']);

            $this->now += $wait - 1;
            self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10), 'not due yet');
            $this->now += 1;
        }
        self::assertSame('', $this->logged(), 'a notice still being tried is not logged');

        self::assertSame(['sent' => 0, 'failed' => 1, 'retrying' => 0], $this->queue()->sendDue(10));
        self::assertCount(RetryPolicy::MAX_ATTEMPTS, $this->sent);
        self::assertStringContainsString('Slack: the "click_data_deleted" notice for account ' . self::ACCOUNT
            . ' was not sent: the webhook answered 503', $this->logged());
        self::assertStringContainsString('after ' . RetryPolicy::MAX_ATTEMPTS . ' tries', $this->logged());
        self::assertStringNotContainsString('queue-secret-path', $this->logged());

        // Sent again by a person: the same notice under its own id, and the log says since when it failed.
        $shown = self::shown($id);
        self::assertSame(['failed', true, self::NOW], [$shown['status'], $shown['can_replay'], $shown['first_failed_at']]);
        self::assertNull((new DeliveryLog(self::requireScratch()))->replay(self::ACCOUNT, $shown, $this->now));
        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10));
        $row = $this->stored($id);
        self::assertSame(['delivered', $message, (string) self::NOW],
            [$row['status'] ?? null, $row['message_id'] ?? null, (string) ($row['first_failed_at'] ?? '')]);
        self::assertSame(self::NOW, self::shown($id)['first_failed_at'], 'a notice that arrives late still says it is old');
    }

    public function testSlacksRetryAfterIsHonoured(): void
    {
        $id = $this->queue()->queue(self::ACCOUNT, 'a', 'payload={}');
        $next = $this->queue()->queue(self::ACCOUNT, 'b', 'payload={}');
        $this->answers = [429];
        $this->retryAfter = '900';

        self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 1], $this->queue()->sendDue(10));
        self::assertGreaterThanOrEqual(900, (int) ($this->stored($id)['next_attempt_at'] ?? 0) - $this->now);
        self::assertSame('0', (string) ($this->stored($next)['attempts'] ?? ''), 'a webhook that asked for quiet is left alone');
    }

    public function testARefusedNoticeFailsAtOnceAndIsLogged(): void
    {
        foreach ([404 => 'the webhook answered 404: no_service', 410 => 'the webhook answered 410'] as $status => $why) {
            $id = $this->queue()->queue(self::ACCOUNT, 'failed_login', 'payload={}');
            $this->answers = [$status];

            self::assertSame(['sent' => 0, 'failed' => 1, 'retrying' => 0], $this->queue()->sendDue(10));
            $row = $this->stored($id);
            self::assertSame(['failed', '1', (string) $status], [$row['status'] ?? null, (string) ($row['attempts'] ?? ''), (string) ($row['last_status_code'] ?? '')]);
            self::assertStringContainsString('notice for account ' . self::ACCOUNT . ' was not sent: ' . $why, $this->logged());
        }
    }

    public function testANoticeThatWaitedSevenDaysFailsUnsent(): void
    {
        $id = $this->queue()->queue(self::ACCOUNT, 'failed_login', 'payload={}');
        $this->now += RetryPolicy::MAX_AGE_SECONDS + 1;

        self::assertSame(['sent' => 0, 'failed' => 1, 'retrying' => 0], $this->queue()->sendDue(10));
        self::assertSame([], $this->sent);
        self::assertSame(['failed', SlackNoticeQueue::EXPIRED], [$this->stored($id)['status'] ?? null, $this->stored($id)['last_response_body'] ?? null]);
        self::assertStringContainsString('expired', $this->logged());

        // One tried again since is as old: it is not sent either.
        $retried = $this->queue()->queue(self::ACCOUNT, 'failed_login', 'payload={}');
        self::q('UPDATE 202_outbox SET attempts = 3, created_at = ' . self::NOW . " WHERE delivery_id = $retried");
        self::assertSame(['sent' => 0, 'failed' => 1, 'retrying' => 0], $this->queue()->sendDue(10));
        self::assertSame([], $this->sent);

        // Sent again on purpose it does go, though it is older than that; and waits if a run does not reach it.
        $first = $this->queue()->queue(self::ACCOUNT, 'b', 'payload={}');
        self::q("UPDATE 202_outbox SET next_attempt_at = next_attempt_at - 1 WHERE delivery_id = $first");
        self::assertNull((new DeliveryLog(self::requireScratch()))->replay(self::ACCOUNT, self::shown($retried), $this->now));
        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(1));
        self::assertSame(['delivered', 'pending'], [$this->stored($first)['status'] ?? null, $this->stored($retried)['status'] ?? null]);
        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10));
        self::assertNull((new DeliveryLog(self::requireScratch()))->replay(self::ACCOUNT, self::shown($id), $this->now));
        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10));
    }

    public function testANoticeForAnAccountWithNoWebhookFailsUnsentAndIsSentAgainOnceThereIsOne(): void
    {
        $id = $this->queue()->queue(self::ACCOUNT, 'failed_login', 'payload={}');
        self::q("UPDATE 202_users_pref SET user_slack_incoming_webhook = '' WHERE user_id = " . self::ACCOUNT);

        self::assertSame(['sent' => 0, 'failed' => 1, 'retrying' => 0], $this->queue()->sendDue(10));
        self::assertSame([], $this->sent);
        self::assertSame(['failed', SlackNoticeQueue::NO_RECEIVER, '0'], [$this->stored($id)['status'] ?? null,
            $this->stored($id)['last_response_body'] ?? null, (string) ($this->stored($id)['attempts'] ?? '')]);
        self::assertStringContainsString(
            'notice for account ' . self::ACCOUNT . ' was not sent: ' . SlackNoticeQueue::NO_RECEIVER,
            $this->logged()
        );
        $shown = self::shown($id);
        self::assertSame($this->now, $shown['first_failed_at']);
        self::assertFalse($shown['can_replay']);
        self::assertStringContainsString('no Slack webhook now', (string) $shown['replay_note']);
        self::assertStringContainsString('no Slack webhook now', (string) (new DeliveryLog(self::requireScratch()))->replay(self::ACCOUNT, $shown, $this->now));
        self::assertSame('failed', $this->stored($id)['status'] ?? null);

        self::q('UPDATE 202_users_pref SET user_slack_incoming_webhook = ' . self::str(self::HOOK) . ' WHERE user_id = ' . self::ACCOUNT);
        self::assertTrue(self::shown($id)['can_replay']);
    }

    public function testANoticeLeavesTheLogThirtyDaysAfterItSettled(): void
    {
        $sent = $this->queue()->queue(self::ACCOUNT, 'a', 'payload={}');
        $failed = $this->queue()->queue(self::ACCOUNT, 'b', 'payload={}');
        $this->answers = [200, 404];
        $this->queue()->sendDue(10);
        $webhook = (new Outbox(new Connection(self::requireScratch())))->addOne(Outbox::WEBHOOK, ['endpoint_id' => 1, 'user_id' => self::ACCOUNT,
            'event_name' => 'x', 'message_id' => 'msg_' . bin2hex(random_bytes(8)), 'payload' => '{}'], self::NOW);
        self::q("UPDATE 202_outbox SET status = 'delivered' WHERE delivery_id = $webhook");

        // Queued with them, and given up on a day later.
        $later = $this->queue()->queue(self::ACCOUNT, 'd', 'payload={}');
        $this->now += 86400;
        $this->answers = [404];
        $this->queue()->sendDue(10);
        $this->now -= 86400;

        $this->now += SlackNoticeQueue::KEEP_SECONDS;
        $waiting = $this->queue()->queue(self::ACCOUNT, 'c', 'payload={}');
        $this->queue()->sendDue(10, []);
        $this->answers = [503];
        $this->queue()->sendDue(10);
        self::assertNotNull($this->stored($sent), 'kept for the whole thirty days');

        $this->now += 1;
        $this->queue()->sendDue(10);
        self::assertNull($this->stored($sent));
        self::assertNull($this->stored($failed));
        self::assertNotNull($this->stored($later), 'thirty days from when it settled, not from when it was queued');
        self::assertNotNull($this->stored($waiting));
        self::assertSame(1, self::requireScratch()->query("SELECT 1 FROM 202_outbox WHERE delivery_id = $webhook")->num_rows, 'other channels keep theirs');
    }

    public function testAHostThatGaveNoAnswerIsNotAskedAgainThisRunAndTheNextRowsStillGo(): void
    {
        $first = $this->queue()->queue(self::ACCOUNT, 'a', 'payload={}');
        $second = $this->queue()->queue(self::ACCOUNT, 'b', 'payload={}');
        $other = $this->queue()->queue(self::OTHER, 'c', 'payload={}');
        $this->answers = [0];

        // The second row of the silent host is passed over, and the other
        // account's still goes (CLAUDE.md #37).
        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 1], $this->queue()->sendDue(2));
        self::assertSame([self::HOOK, self::OTHER_HOOK], array_column($this->sent, CURLOPT_URL));
        self::assertSame('1', (string) ($this->stored($first)['attempts'] ?? ''));
        self::assertSame('0', (string) ($this->stored($second)['attempts'] ?? ''), 'not tried, not counted');
        self::assertSame('delivered', $this->stored($other)['status'] ?? null);
    }

    public function testOnlyTheNamedNoticesAreSent(): void
    {
        $mine = $this->queue()->queue(self::ACCOUNT, 'a', 'payload={}');
        $theirs = $this->queue()->queue(self::OTHER, 'b', 'payload={}');

        self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10, []));
        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10, [$mine]));
        self::assertSame([self::HOOK], array_column($this->sent, CURLOPT_URL));
        self::assertSame('pending', $this->stored($theirs)['status'] ?? null);
    }

    public function testARowAnotherWorkerClaimedMeanwhileIsNotSentAgain(): void
    {
        $first = $this->queue()->queue(self::ACCOUNT, 'a', 'payload={"n":1}');
        $second = $this->queue()->queue(self::OTHER, 'b', 'payload={"n":2}');
        $resolve = static fn (string $host): array => ['93.184.216.34'];
        $nested = false;
        $other = null;
        // While this worker sends the first row, a second one runs: the first
        // row is claimed, so it tries the second, which gets a 503.
        $transport = function (array $options) use (&$nested, &$other): array {
            $this->sent[] = $options;
            if (!$nested) {
                $nested = true;
                $this->answers = [503];
                // A few seconds on, so its claim writes values this worker's would not.
                $this->now += 5;
                ($other)()->sendDue(10);
            }
            $status = array_shift($this->answers) ?? 200;

            return ['status' => $status, 'error' => null, 'primary_ip' => null, 'location' => null, 'body' => 'ok'];
        };
        $make = fn (): SlackNoticeQueue => new SlackNoticeQueue(
            new Connection(self::requireScratch()),
            fn (): int => $this->now,
            new SlackWebhook(new WebhookSender(new WebhookGuard($resolve, ''), $transport))
        );
        $other = $make;

        // This worker read both rows before the other claimed the second.
        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 0], $make()->sendDue(10));
        self::assertSame(
            ['payload={"n":1}', 'payload={"n":2}'],
            array_column($this->sent, CURLOPT_POSTFIELDS),
            'the second row went out once, from the worker that claimed it'
        );
        self::assertSame(['delivered', '1'], [$this->stored($first)['status'] ?? null, (string) ($this->stored($first)['attempts'] ?? '')]);
        self::assertSame(['pending', '1'], [$this->stored($second)['status'] ?? null, (string) ($this->stored($second)['attempts'] ?? '')]);
    }

    public function testAnAccountsNotifierQueuesItsNoticesAndSendsNothingInTheRequest(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/Slack.class.php';
        $savedName = $_SERVER['SERVER_NAME'] ?? null;
        $_SERVER['SERVER_NAME'] = 'tracker.example.com';
        try {
            $slack = \Slack::forAccount(self::requireScratch(), self::ACCOUNT);
            self::assertNotNull($slack);
            self::assertTrue($slack->push('failed_login', ['username' => 'admin', 'ip' => '198.51.100.7']));
            self::assertNull(\Slack::forAccount(self::requireScratch(), self::NONE), 'no webhook, no notifier');
        } finally {
            if ($savedName === null) {
                unset($_SERVER['SERVER_NAME']);
            } else {
                $_SERVER['SERVER_NAME'] = $savedName;
            }
        }
        $found = self::requireScratch()->query(
            'SELECT event_name AS notice, payload AS body FROM 202_outbox WHERE user_id = ' . self::ACCOUNT
        );
        self::assertInstanceOf(\mysqli_result::class, $found);
        $rows = $found->fetch_all(MYSQLI_ASSOC);
        self::assertCount(1, $rows);
        self::assertSame('failed_login', $rows[0]['notice']);
        self::assertStringStartsWith('payload=', $rows[0]['body']);
        parse_str($rows[0]['body'], $form);
        $said = json_decode((string) $form['payload'], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringStartsWith("Failed Login Attempt:\n", $said['text']);
        self::assertSame('tracker.example.com', $said['username'], 'named by the request');
        self::assertStringNotContainsString('hooks.slack.com', $rows[0]['body']);
        self::assertSame('', $this->logged());

        $this->now = time();
        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10));
        self::assertSame($rows[0]['body'], $this->sent[0][CURLOPT_POSTFIELDS]);
    }

    /** Between a deploy and its upgrade the queue is not there: a notice waits in the old one and is sent once, after it. */
    public function testANoticeQueuedDuringTheUpgradeIsSentOnceAfterIt(): void
    {
        self::q('RENAME TABLE 202_outbox TO 202_outbox_away');
        try {
            self::assertSame(0, $this->queue()->queue(self::ACCOUNT, 'failed_login', 'payload={"n":1}'));
            self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10), 'nothing is sent that cannot be recorded');
            self::assertSame([], $this->sent);
        } finally {
            self::q('RENAME TABLE 202_outbox_away TO 202_outbox');
        }
        self::assertSame(['1'], $this->old(self::ACCOUNT));

        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10));
        self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10));
        self::assertSame(['payload={"n":1}'], array_column($this->sent, CURLOPT_POSTFIELDS));
        self::assertSame([], $this->old(self::ACCOUNT));
    }

    /** A queue stamped early, without the column a try is recorded in: nothing goes out until the repair adds it. */
    public function testNothingIsSentThatTheQueueCouldNotRecord(): void
    {
        $id = $this->queue()->queue(self::ACCOUNT, 'failed_login', 'payload={}');
        self::q('ALTER TABLE 202_outbox DROP COLUMN first_failed_at');
        try {
            self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10));
            $second = $this->queue()->queue(self::ACCOUNT, 'failed_login', 'payload={}');
        } finally {
            self::q("ALTER TABLE 202_outbox ADD COLUMN first_failed_at int(10) unsigned NOT NULL DEFAULT '0' AFTER replayed_at");
        }
        self::assertSame([], $this->sent);
        self::assertSame(['pending', 'pending'], [$this->stored($id)['status'] ?? null, $this->stored($second)['status'] ?? null]);
        self::assertSame(2, $this->queue()->sendDue(10)['sent']);
    }

    public function testNoticesTheOldQueueStillHoldsAreTakenOverWithTheirTriesAndSentOnce(): void
    {
        $row = ['notice' => 'failed_login', 'body' => 'payload={"n":1}', 'next_attempt_at' => self::NOW - 10, 'created_at' => self::NOW - 100];
        self::row('202_slack_notices', $row + ['user_id' => self::ACCOUNT, 'attempts' => 2, 'last_error' => 'the webhook answered 503']);
        // Being sent by the old code, which moved its due time on when it claimed it.
        self::row('202_slack_notices', ['user_id' => self::OTHER, 'next_attempt_at' => self::NOW + 60, 'attempts' => 1] + $row);
        $this->answers = [503];

        self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 1], $this->queue()->sendDue(10));
        self::assertCount(1, $this->sent);
        self::assertSame([], $this->old(self::ACCOUNT));
        self::assertSame(['1'], $this->old(self::OTHER), 'one the old code is sending is left to it');
        $moved = self::requireScratch()->query('SELECT * FROM 202_outbox WHERE user_id = ' . self::ACCOUNT)->fetch_all(MYSQLI_ASSOC);
        self::assertCount(1, $moved);
        self::assertSame(['3', (string) (self::NOW - 100), (string) (self::NOW - 100)],
            [(string) $moved[0]['attempts'], (string) $moved[0]['created_at'], (string) $moved[0]['first_failed_at']]);
    }

    /** Two runs take the old queue's rows once between them: the second finds each gone under its lock. */
    public function testTwoRunsAtOnceTakeANoticeOverOnce(): void
    {
        self::row('202_slack_notices', ['user_id' => self::ACCOUNT, 'notice' => 'a', 'body' => 'payload={"n":1}', 'attempts' => 0,
            'next_attempt_at' => self::NOW, 'created_at' => self::NOW]);
        $this->onSend = fn () => self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10));

        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10));
        self::assertCount(1, $this->sent);
        self::assertSame(1, self::requireScratch()->query('SELECT 1 FROM 202_outbox WHERE user_id = ' . self::ACCOUNT)->num_rows);
    }

    /** The old sender claims a notice by moving its due time on; here between this run's read and its lock. */
    public function testANoticeTheOldCodeClaimsMeanwhileIsLeftToIt(): void
    {
        self::row('202_slack_notices', ['user_id' => self::ACCOUNT, 'notice' => 'a', 'body' => 'payload={"n":1}', 'attempts' => 0,
            'next_attempt_at' => self::NOW, 'created_at' => self::NOW]);
        $old = self::another();
        try {
            // Holds the row's lock for a second, then commits.
            self::assertTrue($old->query('UPDATE 202_slack_notices SET next_attempt_at = next_attempt_at + 60 + SLEEP(1) WHERE user_id = '
                . self::ACCOUNT, MYSQLI_ASYNC));
            usleep(300000);
            $began = microtime(true);
            self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10));
            self::assertGreaterThan(0.3, microtime(true) - $began, 'this run read the notice as due and waited for its lock');
            self::assertTrue($old->reap_async_query());
        } finally {
            $old->close();
        }
        self::assertSame(['1'], $this->old(self::ACCOUNT), 'or both would send it');
        self::assertSame(0, self::requireScratch()->query('SELECT 1 FROM 202_outbox WHERE user_id = ' . self::ACCOUNT)->num_rows);
    }

    public function testAClaimHoldsUntilItsLeaseEnds(): void
    {
        $id = $this->queue()->queue(self::ACCOUNT, 'a', 'payload={}');
        $outbox = new Outbox(new Connection(self::requireScratch()));

        self::assertSame(self::NOW + Outbox::LEASE_SECONDS, $outbox->claim(self::ACCOUNT, $id, self::NOW));
        self::assertNull($outbox->claim(self::ACCOUNT, $id, self::NOW + 1), 'a worker that read the row before the claim');
        self::assertNotNull($outbox->claim(self::ACCOUNT, $id, self::NOW + Outbox::LEASE_SECONDS));
    }

    /** @return list<string> one entry for each notice of the account in the old queue */
    private function old(int $user): array
    {
        return array_column(self::requireScratch()->query("SELECT '1' FROM 202_slack_notices WHERE user_id = $user")->fetch_all(MYSQLI_NUM), 0);
    }

    /** With neither table there the notice goes as it did. */
    public function testANoticeTheQueueCannotTakeIsSentAtOnce(): void
    {
        $slack = $this->notifier(new Connection(self::requireScratch()));
        self::q('RENAME TABLE 202_slack_notices TO 202_slack_notices_away, 202_outbox TO 202_outbox_away');
        try {
            self::assertTrue($slack->push('cb_key_verified'));
        } finally {
            self::q('RENAME TABLE 202_slack_notices_away TO 202_slack_notices, 202_outbox_away TO 202_outbox');
        }
        self::assertSame([self::HOOK], array_column($this->sent, CURLOPT_URL));
        self::assertSame(SlackWebhook::TIMEOUT, $this->sent[0][CURLOPT_TIMEOUT], 'in the request, so its two seconds');
        self::assertStringContainsString(
            'Slack: the "cb_key_verified" notice could not be queued, so it is sent now',
            $this->logged()
        );
        self::assertStringNotContainsString('queue-secret-path', $this->logged());
    }

    private static function another(): \mysqli
    {
        $db = mysqli_connect((string) getenv('P202_TEST_DB_HOST'), (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''), (string) getenv('P202_TEST_DB_NAME'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
        self::assertInstanceOf(\mysqli::class, $db);

        return $db;
    }

    private function notifier(Connection $conn): \Slack
    {
        require_once dirname(__DIR__, 2) . '/202-config/Slack.class.php';
        $transport = function (array $options): array {
            $this->sent[] = $options;

            return ['status' => 200, 'error' => null, 'primary_ip' => null, 'location' => null, 'body' => 'ok'];
        };
        $webhook = new SlackWebhook(new WebhookSender(new WebhookGuard(static fn (): array => ['93.184.216.34'], ''), $transport));

        return new \Slack(self::HOOK, $webhook, new SlackNoticeQueue($conn), self::ACCOUNT, $conn);
    }

    /**
     * A sale being saved queues a notice in its transaction, and the server
     * ends that transaction for a deadlock. push() passes the error on: the
     * sale is not there, and to go on as if it were would announce, and
     * commit, half of it.
     */
    public function testADeadlockWhileASaleIsBeingSavedEndsTheSaleAndSendsNothing(): void
    {
        $sale = self::requireScratch();
        $rival = self::another();
        $table = 'p202_slack_deadlock';
        self::q("DROP TABLE IF EXISTS $table");
        self::q("CREATE TABLE $table (id int PRIMARY KEY, v int NOT NULL) ENGINE=InnoDB");
        try {
            self::q("INSERT INTO $table VALUES (1, 0), (2, 0), (3, 0), (4, 0), (5, 0), (6, 0)");
            $conn = new Connection($sale);
            $slack = $this->notifier($conn);
            try {
                $conn->transaction(function () use ($conn, $slack, $rival, $table): void {
                    $conn->executeUpdate($conn->prepareWrite("UPDATE $table SET v = 1 WHERE id = 1"));
                    // The rival has written more, so this transaction is the one the server ends.
                    $rival->query('BEGIN');
                    $rival->query("UPDATE $table SET v = 2 WHERE id > 1");
                    $rival->query("SELECT delivery_id FROM 202_outbox WHERE channel = 'slack' AND endpoint_id >= 0 FOR UPDATE");
                    $rival->query("UPDATE $table SET v = 2 WHERE id = 1", MYSQLI_ASYNC);
                    usleep(300000);
                    $slack->push('failed_login', ['username' => 'admin', 'ip' => '198.51.100.7']);
                });
                $thrown = null;
            } catch (\Throwable $e) {
                $thrown = $e;
            }
            self::assertNotNull($thrown, 'the sale went on without its transaction');
            self::assertTrue(Connection::isMysqlError($thrown, 1213, ''), get_class($thrown) . ': ' . $thrown->getMessage());
            $rival->reap_async_query();
            $rival->query('ROLLBACK');
            self::assertSame('0', (string) $sale->query("SELECT v FROM $table WHERE id = 1")->fetch_row()[0], 'nothing of the sale is kept');
            self::assertSame([], $this->sent, 'and nobody is told of it');
            self::assertSame(0, $sale->query('SELECT 1 FROM 202_outbox WHERE user_id = ' . self::ACCOUNT)->num_rows);
        } finally {
            $rival->close();
            self::q("DROP TABLE IF EXISTS $table");
        }
    }

    /** What a run holds while it moves, expires and prunes notices never makes a sale's own delivery wait. */
    public function testASaleQueuesItsDeliveryWhileTheOldQueueIsBeingTakenOver(): void
    {
        self::row('202_slack_notices', ['user_id' => self::ACCOUNT, 'notice' => 'a', 'body' => 'payload={}', 'attempts' => 0,
            'next_attempt_at' => self::NOW, 'created_at' => self::NOW]);
        $sale = self::another();
        $sale->query('SET innodb_lock_wait_timeout = 1');
        $conn = new Connection(self::requireScratch());
        try {
            $conn->transaction(function () use ($conn, $sale): void {
                $conn->fetchAll($conn->prepareWrite('SELECT notice_id FROM 202_slack_notices WHERE user_id = ' . self::ACCOUNT . ' FOR UPDATE'));
                $row = ['endpoint_id' => self::ACCOUNT, 'user_id' => self::ACCOUNT, 'event_name' => 'x', 'payload' => ''];
                (new Outbox($conn))->add(Outbox::SLACK, [$row + ['message_id' => 'msg_a']], self::NOW);
                (new Outbox(new Connection($sale)))->add(Outbox::WEBHOOK, [$row + ['message_id' => 'msg_b']], self::NOW);
            });
        } finally {
            $sale->close();
        }
        self::assertSame(2, self::requireScratch()->query('SELECT 1 FROM 202_outbox WHERE user_id = ' . self::ACCOUNT)->num_rows);
    }

    public function testAQueuedNoticeNamesAnAccount(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->queue()->queue(0, 'failed_login', 'payload={}');
    }

    public function testTheNoticeNameIsCutToItsColumn(): void
    {
        $id = $this->queue()->queue(self::ACCOUNT, str_repeat('é', 130), 'payload={}');
        self::assertSame(str_repeat('é', 100), $this->stored($id)['event_name'] ?? null);
    }
}
