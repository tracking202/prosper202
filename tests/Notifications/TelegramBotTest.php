<?php

declare(strict_types=1);

namespace Tests\Notifications;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Notifications\PostbackResult;
use Prosper202\Notifications\TelegramBot;

/**
 * ZG15: the account's Telegram bot and chat: what may be saved, what
 * Telegram is sent, what each of its answers makes of a notice, and how its
 * chats are found. The bot's token, in every request's path, is in no reason.
 */
final class TelegramBotTest extends TestCase
{
    private const TOKEN = '123456789:AAsecretTokenPart_-secretTokenPart1';
    private const BOT = self::TOKEN . ' 42';

    /** @var list<array<int, mixed>> */
    private array $sent = [];

    /** @param array<string, mixed> ...$answers one for each request, the last for every one after */
    private function bot(array ...$answers): TelegramBot
    {
        $transport = function (array $options) use (&$answers): array {
            $this->sent[] = $options;
            $answer = count($answers) > 1 ? array_shift($answers) : ($answers[0] ?? []);

            return $answer + [
                'status' => 200,
                'error' => null,
                'primary_ip' => null,
                'location' => null,
                'body' => '{"ok":true}',
            ];
        };
        $resolve = static fn (string $host): array => $host === 'api.telegram.org' ? ['149.154.167.220'] : [];

        return new TelegramBot(new WebhookSender(new WebhookGuard($resolve, ''), $transport));
    }

    /** @param array<string, mixed> $answer */
    private static function refusal(int $status, string $says, array $answer = []): array
    {
        return [
            'status' => $status,
            'body' => (string) json_encode(['ok' => false, 'error_code' => $status, 'description' => $says] + $answer),
        ];
    }

    /** @return array<string, mixed> what a request posted */
    private function posted(int $i): array
    {
        return json_decode((string) $this->sent[$i][CURLOPT_POSTFIELDS], true, 8, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array{string, string}> */
    public static function saved(): array
    {
        return [
            'a person' => [self::TOKEN . ' 42', self::TOKEN . ' 42'],
            'a group' => ["  " . self::TOKEN . " \t -1001234567890\n", self::TOKEN . ' -1001234567890'],
            'a channel' => [self::TOKEN . ' @my_channel', self::TOKEN . ' @my_channel'],
            'none' => ['  ', ''],
        ];
    }

    /** @dataProvider saved */
    public function testAnAcceptedOneIsStoredWithOneSpace(string $value, string $stored): void
    {
        self::assertSame($stored, TelegramBot::accepted($value));
        self::assertSame($stored === '' ? null : explode(' ', $stored), TelegramBot::parts($stored));
    }

    /** @return array<string, array{string, string}> */
    public static function refused(): array
    {
        return [
            'no chat' => [self::TOKEN, 'The chat is missing'],
            'the chat first' => ['42 ' . self::TOKEN, 'Must start with the bot\'s token'],
            'a token cut short' => ['123456789:AAsecret 42', 'Must start with the bot\'s token'],
            'a token with a path in it' => ['123456789:AAsecretTokenPart/../secretTokenPart1 42', 'Must start with'],
            'a chat of words' => [self::TOKEN . ' secretgroup', 'The chat must be its id'],
            'chat 0' => [self::TOKEN . ' 0', 'The chat must be its id'],
            'two chats' => [self::TOKEN . ' 42 43', 'and nothing else'],
        ];
    }

    /** @dataProvider refused */
    public function testARefusedOneSaysWhyWithoutRepeatingIt(string $value, string $why): void
    {
        try {
            TelegramBot::accepted($value);
            self::fail('accepted');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($why, $e->getMessage());
            self::assertStringNotContainsStringIgnoringCase('secret', $e->getMessage());
        }
        self::assertNull(TelegramBot::parts($value));
    }

    public function testANoticeIsPostedAsTelegramsHtmlWithNoPreview(): void
    {
        $result = $this->bot()->deliver(self::BOT, 'John &amp; Jane', 7);

        self::assertTrue($result->isDelivered());
        self::assertSame('https://api.telegram.org/bot' . self::TOKEN . '/sendMessage', $this->sent[0][CURLOPT_URL]);
        self::assertSame(7, $this->sent[0][CURLOPT_TIMEOUT]);
        self::assertSame(
            [
                'chat_id' => '42',
                'text' => 'John &amp; Jane',
                'parse_mode' => 'HTML',
                'link_preview_options' => ['is_disabled' => true],
            ],
            $this->posted(0)
        );
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: int|null, 3: string}> */
    public static function answers(): array
    {
        return [
            'no answer' => [
                ['status' => 0, 'error' => 'Operation timed out'],
                PostbackResult::FAILED,
                null,
                'no answer: Operation timed out',
            ],
            '429' => [
                self::refusal(429, 'Too Many Requests: retry after 9'),
                PostbackResult::FAILED,
                429,
                'Telegram answered 429',
            ],
            '502' => [['status' => 502, 'body' => '<html>'], PostbackResult::FAILED, 502, 'Telegram answered 502'],
            'a revoked token' => [
                self::refusal(401, 'Unauthorized'),
                PostbackResult::REFUSED,
                401,
                'it was revoked or mistyped',
            ],
            'an unknown token' => [
                self::refusal(404, 'Not Found'),
                PostbackResult::REFUSED,
                404,
                'it was revoked or mistyped',
            ],
            'no such chat' => [
                self::refusal(400, 'Bad Request: chat not found'),
                PostbackResult::REFUSED,
                400,
                'press Start',
            ],
            'blocked' => [
                self::refusal(403, 'Forbidden: bot was blocked by the user'),
                PostbackResult::REFUSED,
                403,
                'is blocked in that chat',
            ],
            'kicked' => [
                self::refusal(403, 'Forbidden: bot was kicked from the supergroup chat'),
                PostbackResult::REFUSED,
                403,
                'removed from that chat',
            ],
            'one it repeats the notice in' => [
                self::refusal(
                    400,
                    'Bad Request: buyer@example.com is not allowed'
                ), PostbackResult::REFUSED, 400, 'Telegram answered 400',
            ],
            'a redirect' => [['status' => 302], PostbackResult::REFUSED, 302, 'Telegram answered 302'],
            'landed elsewhere' => [['primary_ip' => '10.9.9.9'], PostbackResult::REFUSED, null, 'went to 10.9.9.9'],
        ];
    }

    /**
     * @dataProvider answers
     * @param array<string, mixed> $answer
     */
    public function testEachAnswerIsFailedOrRefusedAndSaysWhatToDo(
        array $answer,
        string $outcome,
        ?int $status,
        string $why
    ): void {
        $result = $this->bot($answer)->deliver(self::BOT, 'x');

        self::assertSame([$outcome, $status], [$result->outcome, $result->status]);
        self::assertStringContainsString($why, $result->reason);
        self::assertStringNotContainsString('secretTokenPart', $result->reason);
        self::assertStringNotContainsString('buyer@example.com', $result->reason);
        self::assertCount(1, $this->sent);
    }

    public function testAFailureWaitsAsLongAsTelegramAsks(): void
    {
        $asked = self::refusal(429, 'Too Many Requests', ['parameters' => ['retry_after' => 35]]);
        self::assertSame(35, $this->bot($asked)->deliver(self::BOT, 'x')->retryAfter);
        self::assertSame(20, $this->bot(['status' => 503, 'retry_after' => '20'])->deliver(self::BOT, 'x')->retryAfter);
    }

    /** A group that became a supergroup: the same call sends the notice to the id Telegram names, once. */
    public function testANoticeFollowsAGroupToItsNewId(): void
    {
        $moved = self::refusal(
            400,
            'Bad Request: group chat was upgraded to a supergroup chat',
            ['parameters' => ['migrate_to_chat_id' => -1001234567890]]
        );
        self::assertTrue($this->bot($moved, [])->deliver(self::TOKEN . ' -42', 'x', 10)->isDelivered());
        self::assertSame(['-42', '-1001234567890'], [$this->posted(0)['chat_id'], $this->posted(1)['chat_id']]);
        self::assertLessThanOrEqual(10, $this->sent[1][CURLOPT_TIMEOUT]);

        $this->sent = [];
        self::assertSame(PostbackResult::REFUSED, $this->bot($moved)->deliver(self::TOKEN . ' -42', 'x', 10)->outcome);
        self::assertCount(2, $this->sent, 'and never in a circle');
    }

    public function testAThrowingTransportIsAFailureThatDoesNotNameTheToken(): void
    {
        $sender = new WebhookSender(
            new WebhookGuard(static fn (): array => ['149.154.167.220'], ''),
            static function (array $options): array {
                throw new \RuntimeException('boom at ' . $options[CURLOPT_URL]);
            }
        );
        $result = (new TelegramBot($sender))->deliver(self::BOT, 'x');

        self::assertSame(PostbackResult::FAILED, $result->outcome);
        self::assertStringContainsString('boom at https://api.telegram.org/…', $result->reason);
        self::assertStringNotContainsString('secretTokenPart', $result->reason);
    }

    public function testAStoredValueThatCannotBeOneIsRefusedUnsent(): void
    {
        self::assertSame(PostbackResult::REFUSED, $this->bot()->deliver('nonsense', 'x')->outcome);
        self::assertSame([], $this->sent);
    }

    public function testTheSenderIsNamedAndEscaped(): void
    {
        self::assertSame('Hi &lt;b&gt;', TelegramBot::text('Hi &lt;b&gt;'));
        self::assertSame("Hi\n<i>a&amp;b.example</i>", TelegramBot::text('Hi', 'a&b.example'));
        self::assertSame(
            '<a href="https://x.example/?a=1&amp;b=&quot;2">A &lt; B</a>',
            TelegramBot::link('https://x.example/?a=1&b="2', 'A < B')
        );
    }

    /** Telegram counts UTF-16 units after the markup is read. */
    public function testANoticeTooLongIsCutToWhatTelegramTakes(): void
    {
        $units = static fn (string $s): int => intdiv(
            strlen(mb_convert_encoding(html_entity_decode($s), 'UTF-16LE', 'UTF-8')),
            2
        );

        $fits = '<b>' . str_repeat('&amp;', TelegramBot::MAX_TEXT) . '</b>';
        self::assertSame($fits, TelegramBot::text($fits), '4096 once read, though longer as written');

        $long = TelegramBot::text('<b>' . str_repeat('&lt;', TelegramBot::MAX_TEXT + 1) . '</b>');
        self::assertSame(
            str_repeat('&lt;', TelegramBot::MAX_TEXT - 1) . '…',
            $long,
            'its markup gone, its text escaped'
        );

        // An emoji is two units, and is not cut in half.
        $emoji = TelegramBot::text(str_repeat('😀', 3000));
        self::assertTrue(mb_check_encoding($emoji, 'UTF-8'));
        self::assertMatchesRegularExpression('/^(?:😀)+…$/u', $emoji);
        self::assertLessThanOrEqual(TelegramBot::MAX_TEXT, $units($emoji));
    }

    public function testItsChatsAreFoundAndOneItWasRemovedFromIsNot(): void
    {
        $member = static fn (int $id, string $title, string $status): array =>
            ['my_chat_member' => [
                'chat' => ['id' => $id, 'title' => $title],
                'new_chat_member' => ['status' => $status],
            ]];
        $updates = [
            ['message' => ['chat' => ['id' => 7, 'first_name' => 'Ann']]],
            $member(-5, 'Left', 'member'),
            $member(-6, 'Team', 'administrator'),
            $member(-5, 'Left', 'kicked'),
            ['channel_post' => ['chat' => ['id' => -1009, 'title' => 'News']]],
            ['message' => ['chat' => ['id' => 7, 'first_name' => 'Ann', 'username' => 'ann_x']]],
            ['poll' => ['id' => 'x']],
            'junk',
        ];
        $found = $this->bot(
            ['body' => '{"ok":true,"result":{"id":1,"is_bot":true,"username":"my_bot"}}'],
            ['body' => (string) json_encode(['ok' => true, 'result' => $updates])]
        )->look(self::TOKEN);

        self::assertSame(['name' => 'my_bot', 'chats' => [-6 => 'Team', -1009 => 'News', 7 => '@ann_x']], $found);
        self::assertStringEndsWith('/getMe', (string) $this->sent[0][CURLOPT_URL]);
        self::assertStringEndsWith('/getUpdates', (string) $this->sent[1][CURLOPT_URL]);
        self::assertArrayNotHasKey('offset', $this->posted(1), 'an offset would make Telegram forget them');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function unread(): array
    {
        return [
            'a wrong token' => [self::refusal(401, 'Unauthorized'), 'it was revoked or mistyped'],
            'no answer' => [['status' => 0, 'error' => 'Operation timed out'], 'could not be asked: no answer'],
            'a bot with a webhook' => [self::refusal(409, 'Conflict: webhook is active'), 'enter the chat ID'],
            'not JSON' => [['body' => '<html>'], 'Telegram answered 200'],
        ];
    }

    /**
     * @dataProvider unread
     * @param array<string, mixed> $answer
     */
    public function testChatsThatCannotBeReadAreNotNoChats(array $answer, string $why): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($why);
        $this->bot(['body' => '{"ok":true,"result":{"username":"b"}}'], $answer)->look(self::TOKEN);
    }

    /** The card: one chat is used once it took a message; none or several are the operator's to settle. */
    public function testTheCardUsesTheOneChatThatTakesAMessage(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/functions-telegram-ui.php';
        $me = ['body' => '{"ok":true,"result":{"username":"my_bot"}}'];
        $chats = static fn (int ...$ids): array => ['body' => (string) json_encode(['ok' => true, 'result' => array_map(
            static fn (int $id): array => ['message' => ['chat' => ['id' => $id, 'title' => 'Chat ' . abs($id)]]],
            $ids
        )])];

        self::assertSame(
            ['error' => null, 'chat' => '-5', 'called' => 'Chat 5'],
            p202_telegram_try($this->bot($me, $chats(-5), []), self::TOKEN, '')
        );
        self::assertSame(['-5', TelegramBot::HELLO], [$this->posted(2)['chat_id'], $this->posted(2)['text']]);

        $this->sent = [];
        self::assertSame(
            ['error' => null, 'chat' => '@news_x', 'called' => ''],
            p202_telegram_try($this->bot([]), self::TOKEN, '@news_x')
        );
        self::assertCount(1, $this->sent, 'a chat that was typed is not looked for');

        $none = p202_telegram_try($this->bot($me, $chats()), self::TOKEN, '');
        self::assertSame('telegram_chat', $none['error'][0] ?? null);
        self::assertStringContainsString('Open @my_bot in Telegram and press Start', $none['error'][1] ?? '');

        $this->sent = [];
        $several = p202_telegram_try($this->bot($me, $chats(-5, 6)), self::TOKEN, '');
        self::assertStringContainsString('Chat 6 (6), Chat 5 (-5)', $several['error'][1] ?? '', 'the newest first');
        self::assertCount(2, $this->sent, 'and neither is written to');

        $blocked = p202_telegram_try(
            $this->bot(self::refusal(403, 'Forbidden: bot was blocked by the user')),
            self::TOKEN,
            '42'
        );
        self::assertSame('telegram_chat', $blocked['error'][0] ?? null);
        self::assertStringContainsString('nothing was saved', $blocked['error'][1] ?? '');
        $revoked = p202_telegram_try($this->bot(self::refusal(401, 'Unauthorized')), self::TOKEN, '42');
        self::assertSame('telegram_token', $revoked['error'][0] ?? null);
    }
}
