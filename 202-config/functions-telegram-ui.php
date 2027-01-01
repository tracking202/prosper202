<?php

/**
 * Account › API integrations' Telegram card: its form's handling, which finds
 * the chat and sends it a message before anything is saved, and the card.
 * Needs functions-account-ui.php.
 */

declare(strict_types=1);

use Prosper202\Attribution\WebhookSender;
use Prosper202\Database\Connection;
use Prosper202\Integrations\Registry;
use Prosper202\Notifications\TelegramBot;
use Prosper202\Security\IntegrationSecretStore;
use Prosper202\Security\UnreadableSecret;

const P202_TELEGRAM_RETURN = '202-account/api-integrations.php#telegram';

/**
 * A POST of the card: saved and redirected, or the refusals to show under the
 * fields and the chat that was typed. The page has checked the token.
 *
 * @param array<array-key, mixed> $post the request body
 * @param callable(): void $changed called once the saved bot is another one, or gone
 * @param ?TelegramBot $telegram Telegram itself when null
 * @return array{errors: array<string, string>, chat: string|null}
 */
function p202_telegram_post(
    \mysqli $db,
    int $userId,
    array $post,
    callable $changed,
    ?TelegramBot $telegram = null
): array {
    $action = $post['telegram_action'] ?? null;
    if ($action !== 'save' && $action !== 'remove') {
        return ['errors' => [], 'chat' => null];
    }
    $store = new IntegrationSecretStore(new Connection($db));
    p202_account_require_shown(
        $db,
        $userId,
        'telegram',
        static fn (): array => p202_telegram_shown($db, $userId),
        P202_TELEGRAM_RETURN
    );
    if ($action === 'remove') {
        try {
            $removed = $store->clear($userId, TelegramBot::NAME, $userId, 'page', time());
        } catch (\Throwable $e) {
            error_log('api-integrations.php: the Telegram bot was not removed: ' . $e->getMessage());
            p202_account_flash('bad', 'Your Telegram bot could not be removed just now; nothing changed. Try again.');
            p202_account_redirect(P202_TELEGRAM_RETURN);
        }
        if ($removed) {
            $changed();
        }
        p202_account_flash('ok', 'Your Telegram bot was removed. Nothing more is sent to Telegram.');
        p202_account_redirect(P202_TELEGRAM_RETURN);
    }

    $chat = $post['telegram_chat'] ?? '';
    $typed = is_string($chat) ? trim($chat) : '';
    $refused = static fn (string $field, string $why): array => ['errors' => [$field => $why], 'chat' => $typed];
    $token = $post['telegram_token'] ?? '';
    if (!is_string($token) || !is_string($chat)) {
        return $refused(
            is_string($chat) ? 'telegram_token' : 'telegram_chat',
            'This arrived as a list; enter it as one value.'
        );
    }
    $saved = null;
    try {
        $saved = TelegramBot::ofAccount(new Connection($db), $userId);
    } catch (UnreadableSecret $e) {
        // Replaced like none; the reason goes to the log.
        error_log('api-integrations.php: ' . $e->getMessage());
    } catch (\Throwable $e) {
        error_log('api-integrations.php: the Telegram bot could not be read: ' . $e->getMessage());

        return $refused('telegram_token', 'Your saved bot could not be read just now; nothing changed. Try again.');
    }
    // The saved token is never shown, so an empty field keeps it.
    $token = trim($token) === '' ? (TelegramBot::parts((string) $saved)[0] ?? '') : trim($token);
    if ($token === '') {
        return $refused('telegram_token', 'Paste the token @BotFather gave you.');
    }
    if (!TelegramBot::isToken($token)) {
        return $refused('telegram_token', 'This is not a bot\'s token. @BotFather gives it as digits, a colon and about'
            . ' 35 letters and digits; copy all of it.');
    }
    if ($typed !== '' && !TelegramBot::isChat($typed)) {
        return $refused(
            'telegram_chat',
            'A chat ID is a whole number such as -1001234567890, or a public channel\'s @name.'
        );
    }

    $found = p202_telegram_try($telegram ?? new TelegramBot(), $token, $typed);
    if ($found['error'] !== null) {
        return $refused(...$found['error']);
    }
    ['chat' => $typed, 'called' => $called] = $found;

    try {
        $isNew = $saved !== $token . ' ' . $typed;
        if ($isNew) {
            $store->put($userId, TelegramBot::NAME, $token . ' ' . $typed, 0, $userId, 'page', time());
        }
    } catch (\Throwable $e) {
        error_log('api-integrations.php: the Telegram bot was not saved: ' . $e->getMessage());

        return $refused(
            'telegram_token',
            'This could not be saved just now; the old bot is still in place. Try again.'
        );
    }
    if ($isNew) {
        $changed();
    }
    p202_account_flash('ok', 'Telegram is connected: a test message is in ' . ($called === '' ? 'the chat' : $called)
        . '. Your notifications and alerts go there too now.');
    p202_account_redirect(P202_TELEGRAM_RETURN);
}

/**
 * Find the chat when none was typed, and send it a test message.
 *
 * @return array{error: array{string, string}|null, chat: string, called: string} the field refused and why, or
 *     the chat that took the message and what it is called when it was found
 */
function p202_telegram_try(TelegramBot $telegram, #[\SensitiveParameter] string $token, string $chat): array
{
    $refused = static fn (string $field, string $why): array => [
        'error' => [$field, $why],
        'chat' => $chat,
        'called' => '',
    ];
    $called = '';
    if ($chat === '') {
        try {
            ['name' => $name, 'chats' => $chats] = $telegram->look($token);
        } catch (\RuntimeException $e) {
            return $refused('telegram_token', rtrim($e->getMessage(), '.') . '. Nothing was saved.');
        }
        if (count($chats) !== 1) {
            return $refused('telegram_chat', p202_telegram_which_chat($name, $chats));
        }
        $called = reset($chats);
        $chat = (string) array_key_first($chats);
    }
    $sent = $telegram->deliver($token . ' ' . $chat, TelegramBot::HELLO, WebhookSender::TIMEOUT);
    if (!$sent->isDelivered()) {
        return $refused(
            in_array($sent->status, [401, 404], true) ? 'telegram_token' : 'telegram_chat',
            'A test message could not be sent, so nothing was saved: ' . rtrim($sent->reason, '.') . '.'
        );
    }

    return ['error' => null, 'chat' => $chat, 'called' => $called];
}

/**
 * What to do when Telegram names no chat, or more than one.
 *
 * @param array<int, string> $chats
 */
function p202_telegram_which_chat(string $bot, array $chats): string
{
    $bot = $bot === '' ? 'your bot' : '@' . $bot;
    if ($chats === []) {
        return "Nobody has written to $bot in the last day. Open $bot in Telegram and press Start, or add it to a"
            . ' group, then press Connect again. If you did, enter the chat ID.';
    }
    $listed = [];
    foreach (array_reverse($chats, true) as $id => $called) {
        $listed[] = $called . ' (' . $id . ')';
    }
    $more = count($listed) - 10;

    return $bot . ' is in more than one chat. Enter the ID of the one to use: '
        . implode(', ', array_slice($listed, 0, 10)) . ($more > 0 ? ", and $more more" : '') . '.';
}

/**
 * What the form shows, as its version: the saved bot's, read without opening it.
 *
 * @return array{version: ?string}
 */
function p202_telegram_shown(\mysqli $db, int $userId): array
{
    return ['version' => (new IntegrationSecretStore(new Connection($db)))->version($userId, TelegramBot::NAME)];
}

/**
 * The inside of the card.
 *
 * @param array{errors: array<string, string>, chat: string|null} $answer p202_telegram_post()'s
 */
function p202_telegram_card(\mysqli $db, int $userId, array $answer, string $action): string
{
    $e = static fn (?string $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $manifest = Registry::get('telegram');
    $errors = $answer['errors'];
    $version = $chat = null;
    $problem = '';
    try {
        $shown = p202_telegram_shown($db, $userId);
        $version = $shown['version'];
        $chat = TelegramBot::chatOf(TelegramBot::ofAccount(new Connection($db), $userId));
    } catch (UnreadableSecret $unread) {
        error_log('api-integrations.php: ' . $unread->getMessage());
        $problem = 'The saved bot could not be read (the server\'s error log says why).'
            . ' Paste its token again to replace it.';
    } catch (\Throwable $unread) {
        error_log('api-integrations.php: the Telegram bot could not be read: ' . $unread->getMessage());
        $shown = null;
        $problem = 'Whether a bot is saved could not be read just now. Load the page again.';
    }
    $connected = $chat !== null;
    $head = '<div class="p202-panel__head"><i class="bi bi-telegram" aria-hidden="true"></i>'
        . '<h2 class="p202-panel__title">' . $e($manifest->name) . '</h2>'
        . ($connected ? '<span class="p202-pill p202-pill--good">Connected</span>'
            : ($problem === '' ? '<span class="p202-pill">Not connected</span>'
                : '<span class="p202-pill p202-pill--warn">Unreadable</span>'))
        . '</div>';
    $body = '<p class="text-secondary">Get the notifications and alerts Slack gets in a Telegram chat, group or'
        . ' channel, sent by a bot of your own.</p>'
        . ($problem === '' ? '' : '<p class="text-warning-emphasis">' . $e($problem) . '</p>');
    if ($shown === null) {
        return $head . '<div class="p202-panel__body">' . $body . '</div>';
    }
    if ($connected) {
        $body .= '<div class="d-flex align-items-center gap-3 mb-3"><p class="mb-0">'
            . '<span class="text-secondary">Sends to chat:</span> '
            . '<span data-telegram-chat>' . $e($chat) . '</span></p>'
            . '<form method="post" action="' . $e($action) . '"'
            . ' data-p202-confirm="Remove this bot? Nothing more is sent to Telegram until you connect one again.">'
            . p202_account_token_field() . p202_account_shown_field('telegram', $shown)
            . '<input type="hidden" name="telegram_action" value="remove">'
            . '<button type="submit" class="p202-list__action p202-list__action--danger">remove</button></form></div>';
    }
    $chatShown = $answer['chat'] ?? '';
    $hint = $connected ? 'the bot or the chat' : 'about two minutes';
    $placeholder = $errors === [] ? '' : 'Paste it again: it is kept only once it works';
    if ($connected) {
        $placeholder = 'Leave empty to keep the saved one';
    }
    $body .= '<details class="p202-disclosure"' . ($errors === [] ? '' : ' open') . '>'
        . '<summary>' . ($connected ? 'Update' : 'Connect')
        . ' <span class="p202-disclosure__hint">' . $hint . '</span></summary>'
        . '<div class="p202-disclosure__body">'
        . '<ol class="ps-3">'
        . '<li>In Telegram, open <a href="https://t.me/BotFather" target="_blank" rel="noopener">@BotFather</a>, send'
        . ' <code>/newbot</code>, and answer its two questions. It gives you the bot’s token.</li>'
        . '<li>Open your new bot and press Start. To use a group instead, add the bot to it.</li>'
        . '<li>Paste the token here. Prosper202 finds the chat and sends it a test message.</li></ol>'
        . '<form method="post" action="' . $e($action) . '">'
        . p202_account_token_field() . p202_account_shown_field('telegram', $shown)
        . '<input type="hidden" name="telegram_action" value="save">'
        . '<label class="form-label" for="telegram_token">' . ($connected ? 'New bot token' : 'Bot token') . '</label>'
        . '<input type="text" class="form-control' . p202_account_invalid($errors, 'telegram_token') . '"'
        . ' id="telegram_token"'
        . ' name="telegram_token" autocomplete="off" spellcheck="false" value=""'
        . ($connected ? '' : ' required') . ($placeholder === '' ? '' : ' placeholder="' . $placeholder . '"') . '>'
        . p202_account_field_error($errors, 'telegram_token')
        . '<label class="form-label mt-3" for="telegram_chat">Chat ID'
        . ' <span class="text-secondary">(optional)</span></label>'
        . '<input type="text" class="form-control' . p202_account_invalid($errors, 'telegram_chat') . '"'
        . ' id="telegram_chat"'
        . ' name="telegram_chat" autocomplete="off" spellcheck="false" value="' . $e($chatShown) . '">'
        . p202_account_field_error($errors, 'telegram_chat')
        . '<p class="form-text">Leave this empty and it is found for you. A channel needs it: its @name, with the bot'
        . ' added as an administrator that may post.</p>'
        . '<button class="btn btn-secondary" type="submit">' . ($connected ? 'Save' : 'Connect') . '</button>'
        . '</form></div></details>';

    return $head . '<div class="p202-panel__body">' . $body . '</div>';
}
