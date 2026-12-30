<?php

declare(strict_types=1);

namespace Prosper202\Notifications;

use Prosper202\Database\Connection;
use Prosper202\Delivery\Outbox;

/** Telegram's notices, by the account's own bot to the chat saved with it (TelegramBot::ofAccount()). */
final class TelegramNoticeQueue extends NoticeQueue
{
    public const CHANNEL = Outbox::TELEGRAM;
    public const SERVICE = 'Telegram';
    public const NO_RECEIVER = 'the account has no Telegram bot now';

    private readonly TelegramBot $bot;

    /** @param (callable(): (int|float))|null $clock */
    public function __construct(Connection $conn, ?callable $clock = null, ?TelegramBot $bot = null)
    {
        parent::__construct($conn, $clock);
        $this->bot = $bot ?? new TelegramBot();
    }

    protected function receiver(int $accountId): ?string
    {
        return TelegramBot::ofAccount($this->conn, $accountId);
    }

    protected function server(string $receiver): string
    {
        return TelegramBot::HOST;
    }

    protected function send(string $receiver, string $body, int $timeout): PostbackResult
    {
        return $this->bot->deliver($receiver, $body, $timeout);
    }
}
