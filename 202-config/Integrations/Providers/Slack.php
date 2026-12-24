<?php

declare(strict_types=1);

namespace Prosper202\Integrations\Providers;

use Prosper202\Integrations\AuthMethod;
use Prosper202\Integrations\Card;
use Prosper202\Integrations\Manifest;
use Prosper202\Integrations\Provider;
use Prosper202\Integrations\Secret;
use Prosper202\Integrations\SecretStorage;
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
                    . ' sent and gives up after 2 seconds',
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
        );
    }
}
