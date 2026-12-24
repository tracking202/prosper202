<?php

declare(strict_types=1);

namespace Prosper202\Integrations\Providers;

use Prosper202\Fraud\IpqsScoring;
use Prosper202\Integrations\AuthMethod;
use Prosper202\Integrations\Card;
use Prosper202\Integrations\Manifest;
use Prosper202\Integrations\Provider;
use Prosper202\Integrations\Secret;
use Prosper202\Integrations\SecretStorage;

final class IPQualityScore implements Provider
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'ipqs',
            name: 'IPQualityScore',
            auth: AuthMethod::API_KEY,
            secret: new Secret(
                name: 'ipqs_api_key',
                label: 'IPQualityScore API key',
                help: 'IPQualityScore API key',
                storage: SecretStorage::COLUMN,
            ),
            docs: 'ipqualityscore',
            card: new Card(
                description: 'Score your clicks for fraud. A few minutes after a click arrives, IPQualityScore scores'
                    . ' its visitor’s IP address, and a click scoring ' . IpqsScoring::FRAUD_THRESHOLD . ' or more (out'
                    . ' of 100) is filtered out of your reports: Visitors shows it as "Filtered: fraud score", and its'
                    . ' Not fraud button counts it again and always counts that address from then on.',
                icon: 'ipqs.png',
                link: ['Get a free API key', 'https://202.redirexit.com/tracking202/redirect/dl.php?t202id=12608&t202kw='],
            ),
        );
    }
}
