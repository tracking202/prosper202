<?php

declare(strict_types=1);

namespace Prosper202\Integrations\Providers;

use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Integrations\AuthMethod;
use Prosper202\Integrations\Endpoint;
use Prosper202\Integrations\Inbound;
use Prosper202\Integrations\Manifest;
use Prosper202\Integrations\Provider;
use Prosper202\Integrations\Secret;
use Prosper202\PaymentNotification\Shopify\ShopifyAdapter;
use Prosper202\PaymentNotification\Shopify\ShopifyWebhookSecret;

final class Shopify implements Provider
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'shopify',
            name: 'Shopify',
            auth: AuthMethod::SIGNATURE,
            secret: new Secret(
                name: ShopifyWebhookSecret::NAME,
                label: 'Shopify webhook secret',
                help: 'Shopify webhook signing secret, as Shopify shows it under Settings > Notifications > Webhooks;'
                    . ' it verifies the Shopify webhook URL',
                rule: 'the secret Shopify signs the store\'s webhooks with (Settings › Notifications › Webhooks, or a'
                    . ' custom app\'s client secret), which `tracking202/static/shopify.php` verifies'
                    . ' `X-Shopify-Hmac-Sha256` with, stored trimmed and sealed (it replaces the stored one at once,'
                    . ' with no overlap; `documentation/features/integration-secrets.md`): 16 to 250 letters, digits'
                    . ' and punctuation',
                parse: ShopifyWebhookSecret::parse(...),
                usable: static fn (string $stored): bool => ShopifyWebhookSecret::stored($stored) !== null,
            ),
            docs: 'shopify',
            // What the log keeps of an order is the adapter's to say (ShopifyAdapter::logged()).
            inbound: new Inbound(
                source: ConversionSource::SHOPIFY,
                endpoints: [new Endpoint('shopify', 'Webhook URL', 'tracking202/static/shopify.php')],
                noun: 'webhook',
                adapter: static fn (\mysqli $db): ShopifyAdapter => new ShopifyAdapter($db),
                holdsOtherCurrencies: true,
            ),
        );
    }
}
