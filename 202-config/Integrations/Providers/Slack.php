<?php

declare(strict_types=1);

namespace Prosper202\Integrations\Providers;

use Prosper202\Attribution\WebhookSender;
use Prosper202\Database\Connection;
use Prosper202\Delivery\DeliveryLog;
use Prosper202\Integrations\AuthMethod;
use Prosper202\Integrations\Card;
use Prosper202\Integrations\Manifest;
use Prosper202\Integrations\Outbound;
use Prosper202\Integrations\Provider;
use Prosper202\Integrations\Secret;
use Prosper202\Integrations\SecretStorage;
use Prosper202\Integrations\TestReport;
use Prosper202\Notifications\SlackWebhook;

final class Slack implements Provider
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'slack',
            name: 'Slack',
            auth: AuthMethod::SECRET_URL,
            secret: new Secret(
                name: SlackWebhook::COLUMN,
                label: 'Slack incoming webhook URL',
                help: 'Slack incoming webhook URL, https://, which Slack notifications are sent to',
                rule: 'an `https://` URL at a public address: refused when it names a private, loopback, link-local or'
                    . ' metadata address, a local name, a user name or a fragment (`P202_WEBHOOK_ALLOW_NETWORKS` in'
                    . ' `202-config.php` admits the operator\'s own network). Each notice is checked again when it is'
                    . ' sent, and one that fails is tried again for about three days',
                maxLength: null,
                storage: SecretStorage::COLUMN,
                parse: static fn (string $url): string => SlackWebhook::accepted($url),
            ),
            docs: 'slack-integration',
            card: new Card(
                description: 'Send Prosper202 notifications into a Slack channel through a Slack incoming webhook.',
                icon: 'slack.png',
                help: 'slack',
            ),
            outbound: new Outbound(
                testSends: 'one message to your Slack channel',
                test: self::test(...),
                health: DeliveryLog::SLACK,
            ),
        );
    }

    private static function test(Connection $conn, #[\SensitiveParameter] string $url, ?WebhookSender $sender): TestReport
    {
        // To the channel its notices go to (202-config/Slack.class.php).
        $sent = (new SlackWebhook($sender))->deliver($url, 'payload=' . rawurlencode(json_encode([
            'channel' => '#prosper202',
            'username' => 'Prosper202',
            'text' => 'This is a test from Prosper202: your notifications arrive here.',
        ], JSON_THROW_ON_ERROR)));

        return (new TestReport())->add(
            'Send a message',
            $sent->isDelivered(),
            $sent->isDelivered() ? 'Slack took it. Look for it in the channel the webhook posts to.' : ucfirst($sent->reason)
        );
    }
}
