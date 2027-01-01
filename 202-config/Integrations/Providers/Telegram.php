<?php

declare(strict_types=1);

namespace Prosper202\Integrations\Providers;

use Prosper202\Attribution\WebhookSender;
use Prosper202\Database\Connection;
use Prosper202\Delivery\DeliveryLog;
use Prosper202\Integrations\AuthMethod;
use Prosper202\Integrations\Manifest;
use Prosper202\Integrations\Outbound;
use Prosper202\Integrations\Provider;
use Prosper202\Integrations\Secret;
use Prosper202\Integrations\TestReport;
use Prosper202\Notifications\TelegramBot;

/** Its card is functions-telegram-ui.php's: it finds the chat. */
final class Telegram implements Provider
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'telegram',
            name: 'Telegram',
            auth: AuthMethod::API_KEY,
            secret: new Secret(
                name: TelegramBot::NAME,
                label: 'Telegram bot and chat',
                help: 'Telegram bot token, a space, and the ID of the chat notifications are sent to',
                rule: 'the bot\'s token as `@BotFather` gave it, a space, and the chat: its ID (a whole number,'
                    . ' negative for a group or channel) or a public channel\'s `@name`. Each notice is tried again for about'
                    . ' three days',
                maxLength: null,
                changed: '#[user] changed the Telegram bot and chat',
                parse: static fn (string $bot): string => TelegramBot::accepted($bot),
                usable: static fn (string $bot): bool => TelegramBot::parts($bot) !== null,
            ),
            docs: 'telegram-integration',
            outbound: new Outbound(
                testSends: 'one message to your Telegram chat',
                test: self::test(...),
                health: DeliveryLog::TELEGRAM,
            ),
        );
    }

    private static function test(
        Connection $conn,
        #[\SensitiveParameter] string $bot,
        ?WebhookSender $sender
    ): TestReport {
        $sent = (new TelegramBot($sender))->deliver($bot, TelegramBot::HELLO);

        return (new TestReport())->add(
            'Send a message',
            $sent->isDelivered(),
            $sent->isDelivered() ? 'Telegram took it. Look for it in the chat.' : ucfirst($sent->reason)
        );
    }
}
