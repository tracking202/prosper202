<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification\Stripe;

use InvalidArgumentException;

/**
 * An account's Stripe webhook signing secrets (whsec_…): Stripe gives every
 * webhook endpoint its own, so an account that sells through several Stripe
 * accounts keeps several, in one sealed value under NAME, one per line. The
 * page and PUT /users/{id}/preferences write it through parse(); nothing
 * serves it back.
 */
final class StripeWebhookSecrets
{
    public const NAME = 'stripe_webhook_secrets';

    public const MAX_SECRETS = 10;

    private const SECRET = '/^whsec_[A-Za-z0-9+\/=]{16,100}$/D';

    private function __construct()
    {
    }

    /**
     * The value to store for the secrets a caller sent, separated by commas,
     * spaces or new lines; "" is none. Refused whole, naming a secret by its
     * place and never by its text.
     *
     * @throws InvalidArgumentException
     */
    public static function parse(string $raw): string
    {
        $parts = preg_split('/[\s,]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            throw new InvalidArgumentException('The signing secrets could not be read.');
        }
        foreach ($parts as $i => $secret) {
            if (preg_match(self::SECRET, $secret) !== 1) {
                throw new InvalidArgumentException((count($parts) === 1 ? 'That' : 'Secret ' . ($i + 1))
                    . ' is not a Stripe signing secret. It starts with whsec_ and is on the webhook endpoint\'s page'
                    . ' in Stripe; an API key (sk_, rk_ or pk_) is not one. Separate several with a space.');
            }
        }
        $secrets = array_values(array_unique($parts));
        if (count($secrets) > self::MAX_SECRETS) {
            throw new InvalidArgumentException('At most ' . self::MAX_SECRETS . ' signing secrets, one for each'
                . ' webhook endpoint; ' . count($secrets) . ' were given.');
        }

        return implode("\n", $secrets);
    }

    /** @return list<string> the secrets a stored value lists; what is not one verifies nothing */
    public static function stored(string $value): array
    {
        return array_values(array_filter(
            explode("\n", $value),
            static fn (string $secret): bool => preg_match(self::SECRET, $secret) === 1
        ));
    }
}
