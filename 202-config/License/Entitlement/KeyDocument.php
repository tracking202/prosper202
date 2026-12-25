<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** The published list of the keys that sign licences, itself signed by a root key. */
final readonly class KeyDocument
{
    private const int MAX_KEYS = 16;

    /** @param array<string, ListedKey> $keys by kid */
    private function __construct(public int $version, public array $keys)
    {
    }

    /**
     * @param array<string, string> $roots kid => raw public key (RootKeys::usable())
     * @throws TokenRefused
     */
    public static function open(string $token, array $roots): self
    {
        $document = Jws::open($token, Jws::KEY_DOCUMENT, $roots)['payload'];
        $version = $document['version'] ?? null;
        $entries = $document['keys'] ?? null;
        if (!is_int($version) || $version < 1) {
            Claim::refuse('version', 'is not a whole number from 1');
        }
        if (!Claim::isTime($document['iat'] ?? null)) {
            Claim::refuse('iat', 'is not a time');
        }
        if (!is_array($entries) || !array_is_list($entries) || $entries === [] || count($entries) > self::MAX_KEYS) {
            Claim::refuse('keys', 'is not a list of 1 to ' . self::MAX_KEYS . ' keys');
        }
        $keys = [];
        foreach ($entries as $i => $entry) {
            $at = 'keys.' . $i;
            if (!is_array($entry)) {
                Claim::refuse($at, 'is not a key');
            }
            if (($entry['kty'] ?? null) !== 'OKP' || ($entry['crv'] ?? null) !== 'Ed25519') {
                // A kind of key added later: an older install passes it over.
                continue;
            }
            [$kid, $key] = self::key($entry, $at);
            if (isset($keys[$kid])) {
                Claim::refuse($at . '.kid', 'is listed twice');
            }
            $keys[$kid] = $key;
        }

        return new self($version, $keys);
    }

    /** @return array<string, string> kid => raw public key */
    public function publicKeys(): array
    {
        return array_map(static fn (ListedKey $key): string => $key->raw, $this->keys);
    }

    /** Whether $issuer has a key here that may sign a partner tenant's licence. */
    public function listsTenantIssuer(string $issuer): bool
    {
        foreach ($this->keys as $key) {
            foreach ($key->issuer === $issuer ? $key->classes : [] as $class) {
                if (LicenceClass::tryFrom($class)?->isTenants()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $entry
     * @return array{string, ListedKey}
     */
    private static function key(array $entry, string $at): array
    {
        $x = $entry['x'] ?? null;
        $raw = is_string($x) ? Jws::decode($x) : null;
        if (!is_string($x) || $raw === null || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            Claim::refuse($at . '.x', 'is not a public key');
        }
        $kid = Jws::kid($x);
        if (($entry['kid'] ?? null) !== $kid) {
            Claim::refuse($at . '.kid', 'is not this key\'s id');
        }
        $issuer = $entry['iss'] ?? null;
        if (!is_string($issuer) || !Claim::isIssuer($issuer)) {
            Claim::refuse($at . '.iss', 'is not an https origin');
        }
        $classes = $entry['classes'] ?? null;
        if (!is_array($classes) || !array_is_list($classes) || $classes === []) {
            Claim::refuse($at . '.classes', 'is not a list of licence classes');
        }
        $names = array_values(array_filter($classes, is_string(...)));
        if (count($names) !== count($classes)) {
            Claim::refuse($at . '.classes', 'is not a list of licence classes');
        }
        $notBefore = $entry['not_before'] ?? null;
        $notAfter = $entry['not_after'] ?? null;
        if (!is_int($notBefore) || !Claim::isTime($notBefore)) {
            Claim::refuse($at . '.not_before', 'is not a time');
        }
        if (!array_key_exists('not_after', $entry) || ($notAfter !== null && (!is_int($notAfter) || $notAfter < $notBefore))) {
            Claim::refuse($at . '.not_after', 'is neither null nor a time after not_before');
        }

        return [$kid, new ListedKey($raw, $issuer, $names, $notBefore, $notAfter)];
    }
}
