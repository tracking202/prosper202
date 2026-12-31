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
use Prosper202\PaymentNotification\Zaxaa\ZaxaaAdapter;
use Prosper202\PaymentNotification\Zaxaa\ZaxaaSignature;

final class Zaxaa implements Provider
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'zaxaa',
            name: 'Zaxaa',
            auth: AuthMethod::SIGNATURE,
            secret: new Secret(
                name: ZaxaaSignature::COLUMN,
                label: 'Zaxaa API signature',
                help: 'Zaxaa API signature',
                rule: 'at most 250 characters, none a line break or a control character',
                storage: SecretStorage::COLUMN,
                parse: ZaxaaSignature::parse(...),
                usable: static fn (string $stored): bool => ZaxaaSignature::stored($stored) !== null,
            ),
            docs: 'zaxaa',
            inbound: new Inbound(
                source: ConversionSource::ZAXAA,
                endpoints: [new Endpoint('zaxaa', 'ZPN URL', 'tracking202/static/zpn.php')],
                noun: 'ZPN',
                adapter: static fn (\mysqli $db): ZaxaaAdapter => new ZaxaaAdapter(),
                holdsOtherCurrencies: true,
            ),
            card: new Card(
                description: 'Update conversions from Zaxaa Payment Notification (ZPN): put custom=[[subid]] on your'
                    . ' Zaxaa order link and paste the ZPN URL into the product’s Notification Handler URL. Use the'
                    . ' https:// form of the ZPN URL.',
                icon: 'zaxaa.png',
            ),
        );
    }
}
