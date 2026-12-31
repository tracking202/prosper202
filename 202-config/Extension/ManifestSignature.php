<?php

declare(strict_types=1);

namespace Prosper202\Extension;

/**
 * A publisher's detached Ed25519 signature of a manifest's exact text. The
 * first signed install names the key's fingerprint, which the person got
 * from the publisher; the key is kept, and only it signs later versions.
 */
final class ManifestSignature
{
    private function __construct()
    {
    }

    /** What a person compares with the publisher's: `ed25519:` and the key's SHA-256 in hex. */
    public static function fingerprint(string $publicKey): string
    {
        return 'ed25519:' . hash('sha256', self::key($publicKey));
    }

    /** @throws ExtensionProblem unless $signature is $publicKey's of $manifest, byte for byte */
    public static function verify(string $manifest, string $signature, string $publicKey): void
    {
        $key = self::key($publicKey);
        $sig = base64_decode(trim($signature), true);
        if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw ExtensionProblem::invalid('The signature cannot be used', [
                'signature' => 'must be the base64 of a 64-byte Ed25519 signature',
            ]);
        }
        try {
            $valid = sodium_crypto_sign_verify_detached($sig, $manifest, $key);
        } catch (\SodiumException) {
            $valid = false;
        }
        if (!$valid) {
            throw ExtensionProblem::invalid('The manifest is not signed by this key', [
                'signature' => 'does not match the manifest. It was changed after it was signed, or signed by another key',
            ]);
        }
    }

    /** @return non-empty-string the 32 raw bytes */
    private static function key(string $publicKey): string
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw ExtensionProblem::conflict("This server's PHP has no sodium extension, so a signature cannot be checked");
        }
        $key = base64_decode(trim($publicKey), true);
        if ($key === false || $key === '' || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw ExtensionProblem::invalid('The public key cannot be used', [
                'public_key' => 'must be the base64 of a 32-byte Ed25519 public key',
            ]);
        }

        return $key;
    }
}
