<?php

declare(strict_types=1);

namespace Tests\Notifications;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Database\Connection;
use Prosper202\Delivery\DeliveryLog;
use Prosper202\Notifications\NoticeQueue;
use Prosper202\Notifications\SlackNoticeQueue;
use Prosper202\Notifications\TelegramBot;
use Prosper202\Notifications\TelegramNoticeQueue;
use Prosper202\Security\IntegrationSecretStore;

/**
 * ZG15: what Slack is told, the account's Telegram chat is told too, each
 * through its own queue. SlackNoticeQueueIntegrationTest holds the rules the
 * two queues share.
 *
 * @group integration
 */
final class TelegramNoticesIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const BOTH = 990091;
    private const TELEGRAM = 990092;
    private const SLACK = 990093;
    private const NONE = 990094;
    private const TOKEN = '123456789:AAsecretTokenPart_-secretTokenPart1';

    /** @var list<array<int, mixed>> */
    private array $sent = [];
    private int $status = 200;
    private string $log = '';
    private string|false $savedLog = false;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/Slack.class.php';
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
    }

    private static function cleanUp(): void
    {
        foreach ([self::BOTH, self::TELEGRAM, self::SLACK, self::NONE] as $user) {
            foreach (
                [
                '202_outbox',
                '202_delivery_receivers',
                '202_integration_secrets',
                '202_integration_secret_events',
                '202_users_pref',
                '202_users',
                ] as $table
            ) {
                self::q("DELETE FROM $table WHERE user_id = $user");
            }
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        foreach (
            [
            self::BOTH => true,
            self::TELEGRAM => false,
            self::SLACK => true,
            self::NONE => false,
            ] as $user => $slack
        ) {
            self::user($user);
            self::row('202_users_pref', ['user_id' => $user,
                'user_slack_incoming_webhook' => $slack ? 'https://hooks.slack.com/services/T0/B0/hook-secret' : '']);
        }
        self::save(self::BOTH, '-42');
        self::save(self::TELEGRAM, '42');
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-telegram-');
        $this->savedLog = ini_get('error_log');
        ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->savedLog === false ? '' : $this->savedLog);
        @unlink($this->log);
    }

    private static function conn(): Connection
    {
        return new Connection(self::requireScratch());
    }

    private static function save(int $user, string $chat): void
    {
        (new IntegrationSecretStore(self::conn()))->put(
            $user,
            TelegramBot::NAME,
            self::TOKEN . ' ' . $chat,
            0,
            $user,
            'page',
            time()
        );
    }

    private function queue(): TelegramNoticeQueue
    {
        $transport = function (array $options): array {
            $this->sent[] = $options;

            return ['status' => $this->status, 'error' => null, 'primary_ip' => null, 'location' => null,
                'body' => $this->status === 200
                    ? '{"ok":true}'
                    : '{"ok":false,"description":"Forbidden: bot was blocked by the user"}'];
        };

        return new TelegramNoticeQueue(self::conn(), null, new TelegramBot(
            new WebhookSender(new WebhookGuard(static fn (): array => ['149.154.167.220'], ''), $transport)
        ));
    }

    /** @return array<string, string> the text of each channel's queued notice */
    private static function queued(int $user): array
    {
        $found = self::requireScratch()->query("SELECT channel, payload FROM 202_outbox WHERE user_id = $user ORDER BY channel");
        self::assertInstanceOf(\mysqli_result::class, $found);

        return array_column($found->fetch_all(MYSQLI_ASSOC), 'payload', 'channel');
    }

    public function testANoticeIsQueuedForEachPlaceTheAccountSet(): void
    {
        self::assertNull(\Slack::forAccount(self::requireScratch(), self::NONE));
        foreach (
            [
            self::BOTH => ['slack', 'telegram'],
            self::TELEGRAM => ['telegram'],
            self::SLACK => ['slack'],
            ] as $user => $channels
        ) {
            $notifier = \Slack::forAccount(self::requireScratch(), $user);
            self::assertNotNull($notifier, "account $user");
            self::assertTrue($notifier->push('failed_login', ['username' => 'a<b&c', 'ip' => '203.0.113.9']));
            self::assertSame($channels, array_keys(self::queued($user)));
        }
        $text = self::queued(self::TELEGRAM)['telegram'];
        self::assertStringContainsString('a&lt;b&amp;c', $text, 'what a visitor typed is text, not markup');
        self::assertSame('', (string) file_get_contents($this->log));
    }

    public function testTheCronJobRunsBothQueues(): void
    {
        self::assertSame(
            [SlackNoticeQueue::class, TelegramNoticeQueue::class],
            array_map(static fn (NoticeQueue $q): string => $q::class, NoticeQueue::all(self::conn()))
        );
        self::assertStringContainsString(
            'NoticeQueue::all(',
            (string) file_get_contents(dirname(__DIR__, 2) . '/202-cronjobs/index.php')
        );
    }

    public function testADeliveredNoticeStaysInTheLogWithoutItsTextOrTheToken(): void
    {
        $id = $this->queue()->queue(self::TELEGRAM, 'failed_login', 'from buyer@example.com');
        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 0], $this->queue()->sendDue(10));
        self::assertCount(1, $this->sent);
        self::assertSame('42', json_decode((string) $this->sent[0][CURLOPT_POSTFIELDS], true)['chat_id'] ?? null);
        self::assertSame(['telegram' => ''], self::queued(self::TELEGRAM), 'its text is not kept');

        $row = (new DeliveryLog(self::requireScratch()))->find(self::TELEGRAM, DeliveryLog::TELEGRAM, $id);
        self::assertSame(
            ['https://api.telegram.org', 'failed_login', 'delivered', false, null],
            [
                $row['endpoint'] ?? null,
                $row['event'] ?? null,
                $row['status'] ?? null,
                $row['can_replay'] ?? null,
                $row['replay_note'] ?? null,
            ]
        );
    }

    /** Neither queue takes the other's notices. */
    public function testEachQueueSendsItsOwn(): void
    {
        self::assertTrue(\Slack::forAccount(self::requireScratch(), self::BOTH)?->push(
            'failed_login',
            ['username' => 'x']
        ));
        self::assertSame(1, $this->queue()->sendDue(10)['sent']);
        self::assertCount(1, $this->sent);
        self::assertStringStartsWith('https://api.telegram.org/', (string) $this->sent[0][CURLOPT_URL]);
        self::assertNotSame('', self::queued(self::BOTH)['slack'], 'Slack\'s still waits');
    }

    public function testARefusedOneIsSentAgainOnlyWhileABotIsSaved(): void
    {
        $this->status = 403;
        $id = $this->queue()->queue(self::TELEGRAM, 'failed_login', 'x');
        self::assertSame(['sent' => 0, 'failed' => 1, 'retrying' => 0], $this->queue()->sendDue(10));
        $log = new DeliveryLog(self::requireScratch());
        $row = $log->find(self::TELEGRAM, DeliveryLog::TELEGRAM, $id);
        self::assertSame(
            ['failed', 403, true],
            [$row['status'] ?? null, (int) ($row['last_status_code'] ?? 0), $row['can_replay'] ?? null]
        );
        self::assertStringContainsString('the bot is blocked in that chat', (string) ($row['reason'] ?? ''));

        (new IntegrationSecretStore(self::conn()))->clear(
            self::TELEGRAM,
            TelegramBot::NAME,
            self::TELEGRAM,
            'page',
            time()
        );
        $row = $log->find(self::TELEGRAM, DeliveryLog::TELEGRAM, $id);
        self::assertSame([false, null], [$row['can_replay'] ?? null, $row['endpoint'] ?? null]);
        self::assertStringContainsString('no Telegram bot now', (string) ($row['replay_note'] ?? ''));

        $waiting = $this->queue()->queue(self::TELEGRAM, 'failed_login', 'x');
        self::assertSame(1, $this->queue()->sendDue(10)['failed'], 'one still waiting has nowhere to go');
        self::assertSame(
            TelegramNoticeQueue::NO_RECEIVER,
            $log->find(self::TELEGRAM, DeliveryLog::TELEGRAM, $waiting)['reason'] ?? null
        );
        self::assertCount(1, $this->sent);
    }

    /** A bot sealed under a key this server does not have now: the notice waits, and Slack's goes. */
    public function testABotThatCannotBeOpenedKeepsItsNoticesWaiting(): void
    {
        self::q("UPDATE 202_integration_secrets SET sealed = 'x' WHERE user_id = " . self::TELEGRAM);
        $id = $this->queue()->queue(self::TELEGRAM, 'failed_login', 'x');
        self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 1], $this->queue()->sendDue(10));
        self::assertSame([], $this->sent);
        self::assertSame(
            'pending',
            (new DeliveryLog(self::requireScratch()))->find(
                self::TELEGRAM,
                DeliveryLog::TELEGRAM,
                $id
            )['status'] ?? null
        );
    }

    /** The card saves a bot only once its chat took a message, and says a change once. */
    public function testTheCardSavesABotOnceItsChatTookAMessage(): void
    {
        $me = [200, ['ok' => true, 'result' => ['username' => 'my_bot']]];
        $chats = static fn (int ...$ids): array => [200, ['ok' => true, 'result' => array_map(
            static fn (int $id): array => ['message' => ['chat' => ['id' => $id, 'title' => "Team $id"]]],
            $ids
        )]];
        $took = [200, ['ok' => true, 'result' => []]];
        $form = ['telegram_action' => 'save', 'telegram_token' => self::TOKEN, 'telegram_chat' => ''];

        $several = self::post(self::NONE, $form, [$me, $chats(7, 8)]);
        self::assertSame([0, null], [$several['changed'], $several['flash']]);
        self::assertStringContainsString('Team 8 (8), Team 7 (7)', $several['answer']['errors']['telegram_chat'] ?? '');
        $blocked = self::post(
            self::NONE,
            $form,
            [$me, $chats(7), [403, ['ok' => false, 'description' => 'Forbidden: bot was blocked by the user']]]
        );
        self::assertStringContainsString('nothing was saved', $blocked['answer']['errors']['telegram_chat'] ?? '');
        self::assertNull(TelegramBot::ofAccount(self::conn(), self::NONE));

        $saved = self::post(self::NONE, $form, [$me, $chats(7), $took]);
        self::assertSame(
            [null, 1, [['getMe', null], ['getUpdates', null], ['sendMessage', '7']]],
            [$saved['answer'], $saved['changed'], $saved['asked']]
        );
        self::assertSame('ok', $saved['flash'][0]['kind'] ?? null);
        self::assertStringContainsString('Team 7', $saved['flash'][0]['text']);
        self::assertSame(self::TOKEN . ' 7', TelegramBot::ofAccount(self::conn(), self::NONE));

        // An empty token is the saved one's, and the same bot saved again is no change.
        $again = self::post(self::NONE, ['telegram_token' => '', 'telegram_chat' => '7'] + $form, [$took]);
        self::assertSame(['ok', 0], [$again['flash'][0]['kind'] ?? null, $again['changed']]);
        $moved = self::post(self::NONE, ['telegram_token' => '', 'telegram_chat' => '-100'] + $form, [$took]);
        self::assertSame(1, $moved['changed']);
        self::assertSame(self::TOKEN . ' -100', TelegramBot::ofAccount(self::conn(), self::NONE));

        $listed = self::post(self::NONE, ['telegram_chat' => ['7']] + $form, []);
        self::assertStringContainsString('arrived as a list', $listed['answer']['errors']['telegram_chat'] ?? '');
        $removed = self::post(self::NONE, ['telegram_action' => 'remove'], []);
        self::assertSame(1, $removed['changed']);
        self::assertNull(TelegramBot::ofAccount(self::conn(), self::NONE));
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<array{int, array<string, mixed>}> $answers
     * @return array{answer: ?array{errors: array<string, string>, chat: ?string}, flash: ?list<array{kind: string, text: string}>, changed: int, asked: list<array{string, ?string}>}
     */
    private static function post(int $user, array $fields, array $answers): array
    {
        $proc = proc_open(
            [
            PHP_BINARY,
            __DIR__ . '/fixtures/telegram-post.php',
            (string) $user,
            (string) json_encode($fields),
            (string) json_encode($answers),
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        proc_close($proc);
        $read = json_decode($out, true);
        self::assertIsArray($read, $out . $err);
        self::assertStringNotContainsString(self::TOKEN, $out . $err);

        return $read;
    }
}
