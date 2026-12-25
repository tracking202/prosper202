<?php

declare(strict_types=1);

namespace Prosper202\Referral;

/**
 * The keys a party publishes on its own domain
 * (the referral spec, v1, section 5), read only when the
 * whole hand-over chain verifies.
 */
final readonly class KeyDocument
{
    public const PATH = '/.well-known/referral-keys/';
    public const MAX_KEYS = 50;

    /**
     * @param array<string, array{public: string, from: int, until: int|null, revoked: bool}> $keys by key id, oldest first
     */
    private function __construct(
        public string $referrerId,
        public ?string $merchant,
        public ?string $receiptEndpoint,
        private array $keys,
    ) {
    }

    /** The payload a key signs to hand over to the next. */
    public static function handoverPayload(string $nextPublicKey, int $from): string
    {
        return json_encode([
            'v' => 1,
            'id' => ReferralHash::keyId($nextPublicKey),
            'public' => base64_encode($nextPublicKey),
            'from' => $from,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @throws InvalidDocument saying what is wrong with it
     */
    public static function parse(mixed $document): self
    {
        if (!is_array($document) || ($document['v'] ?? null) !== 1) {
            throw new InvalidDocument('v', 'is not a version 1 key document');
        }
        $listed = $document['keys'] ?? null;
        if (!is_array($listed) || !array_is_list($listed) || $listed === [] || count($listed) > self::MAX_KEYS) {
            throw new InvalidDocument('keys', 'must list 1 to ' . self::MAX_KEYS . ' keys');
        }
        $keys = [];
        $referrerId = '';
        $before = null;
        foreach ($listed as $index => $entry) {
            $key = self::key($entry, 'keys.' . $index);
            $id = ReferralHash::keyId($key['public']);
            if (isset($keys[$id])) {
                throw new InvalidDocument('keys.' . $index, 'repeats a key');
            }
            if ($before === null) {
                $referrerId = ReferralHash::referrerId($key['public']);
            } elseif (
                Envelope::open($entry['handover'] ?? null, Envelope::HANDOVER, $before)
                !== self::handoverPayload($key['public'], $key['from'])
            ) {
                throw new InvalidDocument('keys.' . $index . '.handover', 'is not signed by the key before it');
            }
            $keys[$id] = $key;
            $before = $key['public'];
        }

        $stated = $document['referrer'] ?? null;
        if ($stated !== null && $stated !== $referrerId) {
            throw new InvalidDocument('referrer', 'is not the id of its first key');
        }
        $merchant = $document['merchant'] ?? null;
        if ($merchant !== null && (!is_string($merchant) || !MerchantDomain::isOne($merchant))) {
            throw new InvalidDocument('merchant', 'is not a domain name');
        }
        $endpoint = $document['receipt_endpoint'] ?? null;
        if ($endpoint !== null && (!is_string($endpoint) || !str_starts_with($endpoint, 'https://'))) {
            throw new InvalidDocument('receipt_endpoint', 'is not an https URL');
        }

        return new self($referrerId, $merchant, $endpoint, $keys);
    }

    /**
     * The payload of a document one of these keys signed; null when none did.
     * A revoked key vouches for nothing.
     */
    public function open(mixed $envelope, string $type): ?string
    {
        $claims = Envelope::claims($envelope);
        $key = $claims === null ? null : ($this->keys[$claims['key_id']] ?? null);

        return $key === null || $key['revoked'] ? null : Envelope::open($envelope, $type, $key['public']);
    }

    public function has(string $keyId): bool
    {
        return isset($this->keys[$keyId]);
    }

    /** Whether this begins with the keys of $earlier. */
    public function keeps(self $earlier): bool
    {
        return array_column(array_slice($this->keys, 0, count($earlier->keys)), 'public') === array_column($earlier->keys, 'public');
    }

    /** Whether this is $earlier or a later state of it: no key dropped, none that was revoked trusted again. */
    public function continues(self $earlier): bool
    {
        if (!$this->keeps($earlier)) {
            return false;
        }
        foreach ($earlier->keys as $id => $key) {
            if ($key['revoked'] && !$this->keys[$id]['revoked']) {
                return false;
            }
        }

        return true;
    }

    public function newestKeyId(): string
    {
        return (string) array_key_last($this->keys);
    }

    /** The key the referrer id is made from, which rotation never changes. */
    public function firstKey(): string
    {
        return $this->keys[array_key_first($this->keys)]['public'];
    }

    /** @return array{public: string, from: int, until: int|null, revoked: bool} */
    private static function key(mixed $entry, string $field): array
    {
        if (!is_array($entry) || ($entry['alg'] ?? null) !== 'Ed25519') {
            throw new InvalidDocument($field . '.alg', 'must be Ed25519');
        }
        $public = is_string($entry['public'] ?? null) ? base64_decode($entry['public'], true) : false;
        if ($public === false || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new InvalidDocument($field . '.public', 'is not a 32-byte key in base64');
        }
        if (($entry['id'] ?? null) !== ReferralHash::keyId($public)) {
            throw new InvalidDocument($field . '.id', 'is not the id of its key');
        }
        $from = $entry['from'] ?? null;
        $until = $entry['until'] ?? null;
        $revoked = $entry['revoked'] ?? false;
        if (!is_int($from) || $from < 0) {
            throw new InvalidDocument($field . '.from', 'is not a Unix time');
        }
        if ($until !== null && (!is_int($until) || $until < $from)) {
            throw new InvalidDocument($field . '.until', 'is not a Unix time after "from"');
        }
        // Read strictly: a flag this cannot read must not leave the key trusted.
        if (!is_bool($revoked)) {
            throw new InvalidDocument($field . '.revoked', 'must be true or false');
        }

        return ['public' => $public, 'from' => $from, 'until' => $until, 'revoked' => $revoked];
    }
}
