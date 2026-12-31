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
use Prosper202\PaymentNotification\Stripe\StripeAdapter;
use Prosper202\PaymentNotification\Stripe\StripeWebhookSecrets;

final class Stripe implements Provider
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'stripe',
            name: 'Stripe',
            auth: AuthMethod::SIGNATURE,
            // Every webhook endpoint in Stripe has a secret of its own, so a
            // caller adding one sends every secret it keeps.
            secret: new Secret(
                name: StripeWebhookSecrets::NAME,
                label: 'Stripe webhook signing secret',
                help: 'Stripe webhook signing secrets (whsec_...), one for each Stripe webhook endpoint, separated by'
                    . ' commas; replaces every stored secret',
                rule: 'the signing secrets of the Stripe webhook endpoints that send to'
                    . ' `tracking202/static/stripe.php`, each starting `whsec_`, separated by commas, spaces or new'
                    . ' lines: at most 10, stored sealed (`documentation/features/integration-secrets.md`). The list'
                    . ' **replaces** every stored secret (none can be read back), so send them all. One that is not a'
                    . ' signing secret is refused by its place in the list, never by its text',
                maxLength: null,
                parse: StripeWebhookSecrets::parse(...),
                usable: static fn (string $stored): bool => StripeWebhookSecrets::stored($stored) !== [],
                count: static fn (string $stored): int => count(StripeWebhookSecrets::stored($stored)),
            ),
            docs: 'stripe',
            inbound: new Inbound(
                source: ConversionSource::STRIPE,
                endpoints: [new Endpoint('stripe', 'Webhook URL', 'tracking202/static/stripe.php')],
                noun: 'webhook',
                adapter: static fn (\mysqli $db): StripeAdapter => new StripeAdapter($db),
                holdsOtherCurrencies: true,
            ),
            card: new Card(
                description: 'Record Stripe payments, subscription renewals, refunds and disputes: put'
                    . ' client_reference_id=' . StripeAdapter::CLICK_PREFIX . '[[subid]] on your Payment Link, add a'
                    . ' webhook endpoint with the webhook URL in Stripe, and paste its signing secret (whsec_…) here.'
                    . ' For several endpoints, paste every secret with a space between them.',
            ),
        );
    }
}
