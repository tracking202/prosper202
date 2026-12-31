<?php

declare(strict_types=1);

namespace Prosper202\Notifications;

use Prosper202\Attribution\WebhookSender;
use Prosper202\Database\Connection;
use Prosper202\Http\RetryAfter;
use Prosper202\Security\IntegrationSecretStore;

/**
 * The account's Telegram bot and the chat its notices go to, kept as one
 * sealed secret: the bot's token, a space and the chat's id. The one rule for
 * what may be saved, and the one way Telegram is asked for anything: through
 * the webhooks' guarded sender (WebhookSender), to HOST only. The token is in
 * each request's path, so no reason given here ever repeats the path.
 *
 * A notice is Telegram's HTML: text escaped with SlackWebhook::escape(), whose
 * three characters are the ones Telegram asks for too, and <b>, <i> and <a>.
 */
final class TelegramBot
{
    public const NAME = 'user_telegram_bot';
    public const HOST = 'https://api.telegram.org';

    /** The most characters a message may hold once its markup is read, counted as UTF-16 units. */
    public const MAX_TEXT = 4096;

    /** What a test sends, and the page when it connects a chat. */
    public const HELLO = 'This is a test from Prosper202: your notifications arrive here.';

    private const TOKEN = '[0-9]{3,20}:[A-Za-z0-9_-]{30,100}';
    private const CHAT = '-?[1-9][0-9]{0,18}|@[A-Za-z][A-Za-z0-9_]{3,31}';

    /**
     * What Telegram's refusals say, by the start of its words, and what to do.
     * Any other is told by its status alone, since it can repeat the notice.
     */
    private const REFUSALS = [
        'Unauthorized' => 'the bot token is not one Telegram knows: it was revoked or mistyped',
        'Not Found' => 'the bot token is not one Telegram knows: it was revoked or mistyped',
        'Bad Request: chat not found'
            => 'the bot cannot see that chat: open the bot in Telegram and press Start, or add it to the group',
        'Forbidden: bot was blocked' => 'the bot is blocked in that chat: open the bot in Telegram and press Start',
        'Forbidden: bot can\'t initiate'
            => 'nobody has started the bot in that chat: open the bot in Telegram and press Start',
        'Forbidden: bot was kicked' => 'the bot was removed from that chat: add it to the group again',
        'Forbidden: bot is not a member' => 'the bot is not in that channel: add it as an administrator that may post',
        'Forbidden: user is deactivated' => 'that Telegram account no longer exists',
        'Bad Request: not enough rights' => 'the bot may not write in that chat: allow it to send messages',
        'Bad Request: need administrator rights'
            => 'the bot may not post in that channel: make it an administrator that may post',
        'Bad Request: can\'t parse entities' => 'Telegram could not read the message\'s formatting',
        'Bad Request: message is too long' => 'the message is too long for Telegram',
    ];

    public function __construct(private ?WebhookSender $sender = null)
    {
    }

    /**
     * Whether the account has saved a bot, asked without opening it.
     *
     * @throws \Prosper202\Database\Exceptions\QueryException when it cannot be read
     */
    public static function isSetFor(Connection $conn, int $accountId): bool
    {
        return $accountId > 0
            && (new IntegrationSecretStore($conn))->marker($accountId, self::NAME, time()) !== null;
    }

    /**
     * The account's saved bot and chat, or null when it has none.
     *
     * @throws \Prosper202\Security\UnreadableSecret when it is stored and cannot be opened
     * @throws \Prosper202\Database\Exceptions\QueryException when it cannot be read
     */
    public static function ofAccount(Connection $conn, int $accountId): ?string
    {
        return $accountId <= 0 ? null
            : (new IntegrationSecretStore($conn))->open($accountId, self::NAME, time())?->current;
    }

    /**
     * The value to store for one submitted: '' (no notices), or the token and
     * the chat with one space between.
     *
     * @throws \InvalidArgumentException saying why, never repeating the value
     */
    public static function accepted(#[\SensitiveParameter] string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        $parts = preg_split('/\s+/', $value);
        if ($parts === false || count($parts) > 2) {
            throw new \InvalidArgumentException(
                'Must be the bot\'s token, a space and the chat\'s id, and nothing else'
            );
        }
        if (!self::isToken($parts[0])) {
            throw new \InvalidArgumentException('Must start with the bot\'s token, as @BotFather gave it:'
                . ' digits, a colon and about 35 letters and digits');
        }
        if (!isset($parts[1])) {
            throw new \InvalidArgumentException('The chat is missing: add a space and the chat\'s id after the token'
                . ' (Account › API Integrations finds it for you)');
        }
        if (!self::isChat($parts[1])) {
            throw new \InvalidArgumentException('The chat must be its id, a whole number such as -1001234567890,'
                . ' or a public channel\'s @name');
        }

        return $parts[0] . ' ' . $parts[1];
    }

    public static function isToken(#[\SensitiveParameter] string $token): bool
    {
        return preg_match('/^(?:' . self::TOKEN . ')$/D', $token) === 1;
    }

    public static function isChat(string $chat): bool
    {
        return preg_match('/^(?:' . self::CHAT . ')$/D', $chat) === 1;
    }

    /**
     * A stored value's token and chat, or null for one accepted() would not have stored.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function parts(#[\SensitiveParameter] string $stored): ?array
    {
        return preg_match('/^(' . self::TOKEN . ') (' . self::CHAT . ')$/D', $stored, $m) === 1 ? [$m[1], $m[2]] : null;
    }

    /** The chat a stored value names, which is not a secret, or null for none. */
    public static function chatOf(#[\SensitiveParameter] ?string $stored): ?string
    {
        return $stored === null ? null : (self::parts($stored)[1] ?? null);
    }

    /**
     * A notice as Telegram takes it: $html, and who it is from under it when
     * that is known, so a chat that hears from several installs can tell them
     * apart. One longer than a message may be is cut, and loses its markup.
     */
    public static function text(string $html, string $sender = ''): string
    {
        $from = $sender === '' ? '' : "\n<i>" . SlackWebhook::escape($sender) . '</i>';
        $plain = self::plain($html . $from);
        $wide = mb_convert_encoding($plain, 'UTF-16LE', 'UTF-8');
        if (strlen($wide) <= self::MAX_TEXT * 2) {
            return $html . $from;
        }

        return SlackWebhook::escape(mb_convert_encoding(
            mb_strcut($wide, 0, (self::MAX_TEXT - 1) * 2, 'UTF-16LE'),
            'UTF-8',
            'UTF-16LE'
        ) . '…');
    }

    /** A link, its text and address escaped. */
    public static function link(string $url, string $label): string
    {
        return '<a href="' . str_replace(
            '"',
            '&quot;',
            SlackWebhook::escape($url)
        ) . '">' . SlackWebhook::escape($label) . '</a>';
    }

    private static function plain(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Send a notice (text()) and say what became of it, as NoticeQueue reads
     * it: delivered; failed, worth another try; or refused, which a later try
     * would meet the same way. A group that became a supergroup has a new id,
     * which Telegram names in its answer: the notice goes there. Never throws.
     *
     * @param string $bot a stored value (accepted())
     * @param int $timeout seconds it may take in all
     */
    public function deliver(
        #[\SensitiveParameter] string $bot,
        string $html,
        int $timeout = SlackWebhook::TIMEOUT
    ): PostbackResult {
        $parts = self::parts($bot);
        if ($parts === null) {
            return PostbackResult::refused('the saved Telegram bot cannot be used, so save it again');
        }
        $by = microtime(true) + $timeout;
        [$result, $movedTo] = $this->send($parts[0], $parts[1], $html, $timeout);
        $left = (int) floor($by - microtime(true));
        if ($movedTo === null || $left < 1) {
            return $result;
        }

        return $this->send($parts[0], $movedTo, $html, $left)[0];
    }

    /** @return array{0: PostbackResult, 1: string|null} the result, and the id the chat has now when Telegram says it changed */
    private function send(#[\SensitiveParameter] string $token, string $chat, string $html, int $timeout): array
    {
        [$unsent, $status, $answer, $retryAfter] = $this->ask($token, 'sendMessage', [
            'chat_id' => $chat,
            'text' => $html,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ], $timeout);
        if ($unsent !== null) {
            return [$unsent, null];
        }
        if ($status >= 200 && $status < 300) {
            return [PostbackResult::delivered($status), null];
        }
        $why = self::why($status, $answer);
        if ($status >= 500 || $status === 408 || $status === 429) {
            $wait = $answer['parameters']['retry_after'] ?? null;

            return [
                PostbackResult::failed($why, $status, retryAfter: is_int($wait) && $wait > 0 ? $wait : $retryAfter),
                null,
            ];
        }
        $moved = $answer['parameters']['migrate_to_chat_id'] ?? null;

        return [
            PostbackResult::refused($why, status: $status),
            is_int($moved) && self::isChat((string) $moved) ? (string) $moved : null,
        ];
    }

    /**
     * The bot's name, and the chats it has heard from in the last day.
     *
     * @return array{name: string, chats: array<int, string>} each chat's id and what it is called, the newest last
     * @throws \RuntimeException saying why they could not be read
     */
    public function look(#[\SensitiveParameter] string $token): array
    {
        $me = $this->read($token, 'getMe', []);
        $name = $me['username'] ?? null;
        $chats = [];
        // A group shows a bot nothing of what is written in it, only that the bot was added.
        foreach ($this->read($token, 'getUpdates', ['limit' => 100, 'timeout' => 0]) as $update) {
            foreach (['message', 'edited_message', 'channel_post', 'edited_channel_post', 'my_chat_member'] as $kind) {
                $seen = is_array($update) ? ($update[$kind] ?? null) : null;
                $chat = is_array($seen) ? ($seen['chat'] ?? null) : null;
                $id = is_array($chat) ? ($chat['id'] ?? null) : null;
                if (!is_array($seen) || !is_array($chat) || !is_int($id)) {
                    continue;
                }
                unset($chats[$id]);
                if (
                    $kind !== 'my_chat_member' || !in_array(
                        $seen['new_chat_member']['status'] ?? null,
                        ['left', 'kicked'],
                        true
                    )
                ) {
                    $chats[$id] = self::called($chat);
                }
            }
        }

        return ['name' => is_string($name) ? $name : '', 'chats' => $chats];
    }

    /** @param array<array-key, mixed> $chat */
    private static function called(array $chat): string
    {
        foreach (['title', 'username', 'first_name'] as $key) {
            if (is_string($chat[$key] ?? null) && trim($chat[$key]) !== '') {
                return ($key === 'username' ? '@' : '') . mb_strimwidth(trim($chat[$key]), 0, 60, '…', 'UTF-8');
            }
        }

        return 'a chat with no name';
    }

    /**
     * @param array<string, mixed> $params
     * @return array<array-key, mixed> the answer's result
     */
    private function read(#[\SensitiveParameter] string $token, string $method, array $params): array
    {
        [$unsent, $status, $answer] = $this->ask($token, $method, $params, null);
        if ($unsent !== null) {
            throw new \RuntimeException('Telegram could not be asked: ' . $unsent->reason);
        }
        if ($status === 409) {
            throw new \RuntimeException(
                'This bot gives its messages to another program, so its chats cannot be listed: enter the chat ID'
            );
        }
        $result = $answer['result'] ?? null;
        if ($status !== 200 || !is_array($result)) {
            throw new \RuntimeException(ucfirst(self::why($status, $answer)));
        }

        return $result;
    }

    /**
     * One request: why there is no answer, or its status and what it held.
     *
     * @param array<string, mixed> $params
     * @param int|null $timeout null keeps the answer whole
     * @return array{0: PostbackResult|null, 1: int, 2: array<array-key, mixed>, 3: int|null}
     */
    private function ask(#[\SensitiveParameter] string $token, string $method, array $params, ?int $timeout): array
    {
        $url = self::HOST . '/bot' . $token . '/' . $method;
        $headers = ['Content-Type: application/json', 'User-Agent: Prosper202-Telegram/1', 'Expect:'];
        try {
            $body = json_encode(
                (object) $params,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            );
            $this->sender ??= new WebhookSender();
            $sent = $timeout === null ? $this->sender->read($url, $body, $headers) : $this->sender->post(
                $url,
                $body,
                $headers,
                [],
                $timeout
            );
        } catch (\Throwable $e) {
            return [
                PostbackResult::failed(NoticePost::withoutPath(
                    'it could not be sent: ' . get_class($e) . ': ' . $e->getMessage(),
                    $url
                )),
                0,
                [],
                null,
            ];
        }
        $unsent = NoticePost::unanswered($sent, $url);
        $answer = json_decode($sent['body'], true);

        return [
            $unsent,
            $sent['status'],
            is_array($answer) ? $answer : [],
            RetryAfter::seconds($sent['retry_after'], time()),
        ];
    }

    /** @param array<array-key, mixed> $answer */
    private static function why(int $status, array $answer): string
    {
        $said = is_string($answer['description'] ?? null) ? $answer['description'] : '';
        foreach (self::REFUSALS as $start => $means) {
            if (stripos($said, $start) === 0) {
                return 'Telegram answered ' . $status . ': ' . $means;
            }
        }

        return 'Telegram answered ' . $status;
    }
}
