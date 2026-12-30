<?php

declare(strict_types=1);

namespace Prosper202\Integrations\Providers;

use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Integrations\AuthMethod;
use Prosper202\Integrations\Card;
use Prosper202\Integrations\Endpoint;
use Prosper202\Integrations\Inbound;
use Prosper202\Integrations\Manifest;
use Prosper202\Integrations\Provider;
use Prosper202\Integrations\Secret;
use Prosper202\Integrations\SecretStorage;
use Prosper202\PaymentNotification\ClickBank\ClickBankAdapter;

final class ClickBank implements Provider
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'clickbank',
            name: 'ClickBank',
            auth: AuthMethod::ENCRYPTION,
            secret: new Secret(
                name: 'cb_key',
                label: 'ClickBank secret key',
                help: 'ClickBank secret key; changing it resets its verification',
                rule: 'at most 250 characters (changing it resets `cb_verified`)',
                storage: SecretStorage::COLUMN,
                verifiedColumn: 'cb_verified',
            ),
            docs: 'clickbank-sales-notification',
            // The INS body is encrypted, so the log keeps none of its fields.
            inbound: new Inbound(
                source: ConversionSource::CLICKBANK,
                endpoints: [new Endpoint('clickbank', 'INS URL', 'tracking202/static/cb202.php')],
                noun: 'INS',
                adapter: static fn (\mysqli $db): ClickBankAdapter => new ClickBankAdapter(),
            ),
            card: new Card(
                description: 'Update conversions from ClickBank’s Instant Notifications: put tid=[[subid]] on your'
                    . ' HopLink.',
                icon: 'clickbank.png',
                help: 'clickbank',
                unavailable: static fn (): ?string => function_exists('openssl_decrypt') ? null
                    : 'The OpenSSL PHP extension, which decrypts ClickBank’s notifications, is required for this'
                        . ' integration. Install it, or ask your hosting provider for assistance.',
            ),
        );
    }
}
