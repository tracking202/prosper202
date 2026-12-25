<?php

declare(strict_types=1);

namespace Prosper202\Referral;

/**
 * A referrer's signed word that its keys are published on a domain
 * (the referral spec, v1, section 11). Reading the domain is how the key is
 * found, so what parse() answers is a claim until isSignedBy().
 */
final readonly class Registration
{
    /** How far the signer's clock may be from ours, and so how long a registration can be sent. */
    public const MAX_AGE = 600;

    /** @param array<string, mixed> $envelope */
    private function __construct(
        public string $referrerId,
        public string $domain,
        public int $at,
        private array $envelope,
    ) {
    }

    public static function payload(string $referrerId, string $domain, int $at): string
    {
        return json_encode(['v' => 1, 'referrer' => $referrerId, 'domain' => $domain, 'at' => $at], JSON_THROW_ON_ERROR);
    }

    /** @throws InvalidDocument */
    public static function parse(mixed $envelope, int $now): self
    {
        if ((Envelope::claims($envelope)['type'] ?? null) !== Envelope::REGISTRATION) {
            throw new InvalidDocument('payloadType', 'must be ' . Envelope::REGISTRATION . ', in a DSSE envelope with one signature');
        }
        $body = json_decode((string) base64_decode((string) $envelope['payload'], true), true, 4);
        if (!is_array($body) || ($body['v'] ?? null) !== 1) {
            throw new InvalidDocument('v', 'is not a version 1 registration');
        }
        foreach (array_keys($body) as $name) {
            if (!in_array($name, ['v', 'referrer', 'domain', 'at'], true)) {
                throw new InvalidDocument((string) $name, 'is not a field of a registration');
            }
        }
        $referrer = $body['referrer'] ?? null;
        if (!is_string($referrer) || preg_match('/\A[0-9a-f]{12}\z/D', $referrer) !== 1) {
            throw new InvalidDocument('referrer', 'must be 12 lower-case hex characters');
        }
        $domain = $body['domain'] ?? null;
        if (!is_string($domain) || !MerchantDomain::isOne($domain)) {
            throw new InvalidDocument('domain', 'must be the lower-case domain the keys are published on');
        }
        $at = $body['at'] ?? null;
        if (!is_int($at) || abs($now - $at) > self::MAX_AGE) {
            throw new InvalidDocument('at', 'must be a Unix time within ' . self::MAX_AGE . ' seconds of this registry\'s clock, now '
                . $now . '; sign a new registration');
        }

        return new self($referrer, $domain, $at, $envelope);
    }

    /** Only the newest key counts: one that was replaced may be in other hands. */
    public function isSignedBy(KeyDocument $keys): bool
    {
        return $keys->referrerId === $this->referrerId
            && (Envelope::claims($this->envelope)['key_id'] ?? null) === $keys->newestKeyId()
            && $keys->open($this->envelope, Envelope::REGISTRATION) !== null;
    }
}
