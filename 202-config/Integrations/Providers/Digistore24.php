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
use Prosper202\PaymentNotification\Digistore24\Digistore24Adapter;
use Prosper202\PaymentNotification\Digistore24\Digistore24Passphrase;

final class Digistore24 implements Provider
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'digistore24',
            name: 'Digistore24',
            auth: AuthMethod::SIGNATURE,
            secret: new Secret(
                name: Digistore24Passphrase::NAME,
                label: 'Digistore24 SHA passphrase',
                help: 'Digistore24 SHA passphrase: one you make up, the same as in the Digistore24 IPN connection; it'
                    . ' verifies the Digistore24 IPN URL',
                rule: 'the SHA passphrase of the Digistore24 IPN connection that sends to'
                    . ' `tracking202/static/digistore24.php`, which you make up and enter in both places: 8 to 250'
                    . ' letters, digits and punctuation, stored trimmed and sealed'
                    . ' (`documentation/features/integration-secrets.md`)',
                parse: Digistore24Passphrase::parse(...),
                usable: static fn (string $stored): bool => Digistore24Passphrase::stored($stored) !== [],
            ),
            docs: 'digistore24',
            inbound: new Inbound(
                source: ConversionSource::DIGISTORE24,
                endpoints: [new Endpoint('digistore24', 'IPN URL', 'tracking202/static/digistore24.php')],
                noun: 'IPN',
                adapter: static fn (\mysqli $db): Digistore24Adapter => new Digistore24Adapter($db),
                holdsOtherCurrencies: true,
                loggedFields: [
                    'event', 'api_mode', 'order_id', 'payment_id', 'transaction_id', 'transaction_type',
                    'transaction_amount', 'transaction_currency', 'transaction_processed_at', 'pay_sequence_no',
                    'product_id', 'product_name', 'custom',
                ],
            ),
            card: new Card(
                description
                    : 'Record Digistore24 payments, rebills, refunds and chargebacks: put custom=[[subid]] on your'
                    . ' Digistore24 order form link, add an IPN connection of the type Generic with the IPN URL, and'
                    . ' enter the same SHA passphrase there and here.',
            ),
        );
    }
}
