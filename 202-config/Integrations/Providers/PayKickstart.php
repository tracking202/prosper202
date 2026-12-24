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
use Prosper202\Integrations\SecretStorage;
use Prosper202\PaymentNotification\PayKickstart\PayKickstartAdapter;
use Prosper202\PaymentNotification\PayKickstart\PayKickstartKeys;

final class PayKickstart implements Provider
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'paykickstart',
            name: 'PayKickstart',
            auth: AuthMethod::SIGNATURE,
            // One key for each PayKickstart campaign, in one list: none can be
            // read back, so a caller adding one sends every key it keeps.
            secret: new Secret(
                name: PayKickstartKeys::COLUMN,
                label: 'PayKickstart IPN secret keys',
                help: 'PayKickstart IPN secret keys, one for each PayKickstart campaign, separated by commas; replaces'
                    . ' every stored key',
                rule: 'the keys PayKickstart\'s product IPN is verified with, one for each PayKickstart campaign,'
                    . ' separated by commas, spaces or new lines: at most 20, each 8 to 128 letters, digits and'
                    . ' punctuation other than the comma. The list **replaces** every stored key (none can be read'
                    . ' back), so send them all. A key that is not one is refused by its place in the list, never by'
                    . ' its text',
                maxLength: null,
                storage: SecretStorage::COLUMN,
                parse: static fn (string $keys): string => PayKickstartKeys::serialize(PayKickstartKeys::parse($keys)),
                usable: static fn (string $stored): bool => PayKickstartKeys::stored($stored)['keys'] !== [],
                count: static fn (string $stored): int => count(PayKickstartKeys::stored($stored)['keys']),
                changed: '#[user] changed the PayKickstart IPN secret keys',
            ),
            docs: 'paykickstart',
            inbound: new Inbound(
                source: ConversionSource::PAYKICKSTART,
                endpoints: [new Endpoint('paykickstart', 'IPN URL', 'tracking202/static/paykickstart.php')],
                noun: 'IPN',
                adapter: static fn (\mysqli $db): PayKickstartAdapter => new PayKickstartAdapter(),
                holdsOtherCurrencies: true,
                loggedFields: [
                    'event', 'mode', 'payment_processor', 'is_rebill', 'amount', 'quantity', 'currency',
                    'transaction_id', 'invoice_id', 'transaction_time', 'transaction_type', 'product_id',
                    'product_name', 'campaign_id', 'campaign_name', 'custom_subid', 'affiliate_commission_amount',
                    'coupon_code', 'coupon_rate', 'tax_amount', 'shipping_amount',
                ],
            ),
        );
    }
}
