<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/**
 * The root public keys this release trusts to sign the licence key document.
 *
 * A list, so a root can be replaced over two releases. While it holds only
 * the placeholder there is no usable root: no token is read, taken or asked
 * for, and the licence works as it did before signed tokens. A root whose
 * private key is public (a test vector's) never goes here (EntitlementVectorsTest).
 */
final class RootKeys
{
    /**
     * Ed25519 public keys, base64url without padding (43 characters). The
     * placeholder has spaces: 43 letters and dashes would decode to a key.
     */
    public const array SHIPPED = [
        'PLACEHOLDER: set the licence root public key',
    ];

    /**
     * The listed keys that are keys, by kid; none when this PHP cannot check
     * a signature.
     *
     * @param array<mixed> $listed
     * @return array<string, string> kid => the 32 raw bytes
     */
    public static function usable(array $listed = self::SHIPPED): array
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            return [];
        }
        $keys = [];
        foreach ($listed as $x) {
            $raw = is_string($x) ? Jws::decode($x) : null;
            if (is_string($x) && $raw !== null && strlen($raw) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                $keys[Jws::kid($x)] = $raw;
            }
        }

        return $keys;
    }
}
