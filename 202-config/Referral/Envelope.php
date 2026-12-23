<?php

declare(strict_types=1);

namespace Prosper202\Referral;

/**
 * A signed document: a DSSE v1 envelope with one Ed25519 signature
 * (the referral spec, v1, section 3). open() answers
 * the payload only after its signature verifies, so nothing parses bytes
 * nobody vouched for.
 */
final class Envelope
{
    public const HANDOVER = 'application/vnd.prosper202.key-handover.v1+json';
    public const CLAIM = 'application/vnd.prosper202.claim.v1+json';
    public const ACK = 'application/vnd.prosper202.ack.v1+json';
    public const RECEIPT = 'application/vnd.prosper202.receipt.v1+json';
    public const CHECKPOINT = 'application/vnd.prosper202.checkpoint.v1+json';
    public const WITNESS = 'application/vnd.prosper202.witness.v1+json';
    public const REGISTRATION = 'application/vnd.prosper202.registration.v1+json';

    /** @return array{payloadType: string, payload: string, signatures: list<array{keyid: string, sig: string}>} */
    public static function sign(string $type, string $payload, #[\SensitiveParameter] string $secretKey): array
    {
        $signature = sodium_crypto_sign_detached(self::signingInput($type, $payload), $secretKey);

        return [
            'payloadType' => $type,
            'payload' => base64_encode($payload),
            'signatures' => [[
                'keyid' => ReferralHash::keyId(sodium_crypto_sign_publickey_from_secretkey($secretKey)),
                'sig' => base64_encode($signature),
            ]],
        ];
    }

    /**
     * What an envelope claims, before any key is looked up: its type and the
     * key it names. Null when it is not a well-formed envelope.
     *
     * @return array{type: string, key_id: string}|null
     */
    public static function claims(mixed $envelope): ?array
    {
        $parts = self::parts($envelope);

        return $parts === null ? null : ['type' => $parts['type'], 'key_id' => $parts['key_id']];
    }

    /**
     * The payload's bytes, or null when the envelope is malformed, is of
     * another type, names another key or does not verify under this one.
     */
    public static function open(mixed $envelope, string $type, string $publicKey): ?string
    {
        $parts = self::parts($envelope);
        if (
            $parts === null || $parts['type'] !== $type || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || !hash_equals(ReferralHash::keyId($publicKey), $parts['key_id'])
        ) {
            return null;
        }

        return sodium_crypto_sign_verify_detached($parts['signature'], self::signingInput($type, $parts['payload']), $publicKey)
            ? $parts['payload'] : null;
    }

    /** DSSE v1 pre-authentication encoding. */
    public static function signingInput(string $type, string $payload): string
    {
        return 'DSSEv1 ' . strlen($type) . ' ' . $type . ' ' . strlen($payload) . ' ' . $payload;
    }

    /** @return array{type: string, payload: string, key_id: string, signature: non-empty-string}|null */
    private static function parts(mixed $envelope): ?array
    {
        if (!is_array($envelope) || count($envelope) !== 3) {
            return null;
        }
        $type = $envelope['payloadType'] ?? null;
        $payload = $envelope['payload'] ?? null;
        $signatures = $envelope['signatures'] ?? null;
        if (!is_string($type) || !is_string($payload) || !is_array($signatures) || count($signatures) !== 1) {
            return null;
        }
        $signed = $signatures[0] ?? null;
        if (!is_array($signed) || !is_string($signed['keyid'] ?? null) || !is_string($signed['sig'] ?? null)) {
            return null;
        }
        $bytes = base64_decode($payload, true);
        $signature = base64_decode($signed['sig'], true);
        if ($bytes === false || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }

        return ['type' => $type, 'payload' => $bytes, 'key_id' => $signed['keyid'], 'signature' => $signature];
    }
}
