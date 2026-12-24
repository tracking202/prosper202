<?php

declare(strict_types=1);

namespace Prosper202\Integrations\Providers;

use Prosper202\Attribution\WebhookSender;
use Prosper202\Database\Connection;
use Prosper202\Fraud\IpqsClient;
use Prosper202\Fraud\IpqsLookupFailed;
use Prosper202\Fraud\IpqsScoring;
use Prosper202\Integrations\AuthMethod;
use Prosper202\Integrations\Card;
use Prosper202\Integrations\Health;
use Prosper202\Integrations\Manifest;
use Prosper202\Integrations\Outbound;
use Prosper202\Integrations\Provider;
use Prosper202\Integrations\Secret;
use Prosper202\Integrations\SecretStorage;
use Prosper202\Integrations\TestReport;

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
            outbound: new Outbound(
                testSends: 'one lookup of a public address, which uses one of your IPQualityScore credits',
                test: self::test(...),
                health: self::health(...),
            ),
        );
    }

    private static function health(Connection $conn, int $userId): Health
    {
        $progress = IpqsScoring::status($conn, $userId);
        $last = $progress['last_lookup_at'] ?? null;
        if ($progress !== null && $progress['failures'] > 0) {
            return new Health(Health::FAILING, 'The newest lookup failed: ' . ($progress['last_error'] ?? 'no reason was kept')
                . '. The clicks waiting are scored once one goes through.', lastOutAt: $last);
        }

        return $last === null
            ? new Health(Health::WAITING, 'Set up. No click has been scored yet.')
            : new Health(Health::WORKING, 'The newest lookup was answered.', lastOutAt: $last);
    }

    private static function test(Connection $conn, #[\SensitiveParameter] string $key, ?WebhookSender $sender): TestReport
    {
        try {
            // A public resolver's address, never a visitor's.
            $score = (new IpqsClient())->fraudScore(trim($key), '8.8.8.8');
        } catch (IpqsLookupFailed $e) {
            return (new TestReport())->add('Look up an address', false, $e->getMessage());
        }

        return (new TestReport())->add('Look up an address', true, 'IPQualityScore took the key and scored 8.8.8.8 at ' . $score . '.');
    }
}
