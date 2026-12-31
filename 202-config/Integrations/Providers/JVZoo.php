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
use Prosper202\PaymentNotification\JVZoo\JVZooAdapter;
use Prosper202\PaymentNotification\JVZoo\JVZooKey;
use Prosper202\PaymentNotification\JVZoo\JVZooRole;

final class JVZoo implements Provider
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'jvzoo',
            name: 'JVZoo',
            auth: AuthMethod::SIGNATURE,
            secret: new Secret(
                name: JVZooKey::COLUMN,
                label: 'JVZoo secret key',
                help: 'JVZoo JVZIPN secret key, as JVZoo shows it under Seller Settings; it verifies both JVZoo URLs',
                rule: 'the JVZIPN secret key (JVZoo, My Account › Account Details › Seller Settings) both JVZoo URLs are'
                    . ' verified with, stored trimmed: at most 250 characters of text (a line break, a control'
                    . ' character or bytes that are not UTF-8 are refused, since no notification would verify with'
                    . ' them)',
                storage: SecretStorage::COLUMN,
                parse: JVZooKey::parse(...),
                usable: static fn (string $stored): bool => JVZooKey::stored($stored) !== null,
            ),
            docs: 'jvzoo',
            inbound: new Inbound(
                source: ConversionSource::JVZOO,
                endpoints: [
                    new Endpoint(
                        'jvzoo',
                        'Affiliate IPN URL',
                        JVZooRole::SCRIPT,
                        'role=' . JVZooRole::AFFILIATE->value
                    ),
                    new Endpoint(
                        'jvzoo_vendor',
                        'Vendor JVZIPN URL',
                        JVZooRole::SCRIPT,
                        'role=' . JVZooRole::VENDOR->value
                    ),
                ],
                noun: 'IPN',
                adapter: static fn (\mysqli $db, string $endpoint): JVZooAdapter => JVZooAdapter::forQuery(
                    ($endpoint === 'jvzoo_vendor' ? JVZooRole::VENDOR : JVZooRole::AFFILIATE)->value
                ),
                loggedFields: [
                    'ctransaction', 'ctransreceipt', 'ctransamount', 'ctranstime', 'ctranspaymentmethod',
                    'ctransvendor', 'cproditem', 'cprodtitle', 'cprodtype', 'cupsellreceipt', 'caffitid', 'cvendthru',
                ],
                loggedPairs: ['cvendthru' => ['subid']],
            ),
        );
    }
}
