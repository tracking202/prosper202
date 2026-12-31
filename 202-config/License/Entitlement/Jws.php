<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** The compact EdDSA JWS every signed licence document is: its encoding, header and signature. */
final class Jws
{
    public const string ENTITLEMENT = 'p202-entitlement+jws';
    public const string REVOCATIONS = 'p202-revocations+jws';
    public const string KEY_DOCUMENT = 'p202-key-document+jws';

    /** The longest document of each type that is read, in characters. */
    public const array MAX_LENGTH = [
        self::ENTITLEMENT => 4096,
        self::REVOCATIONS => 262144,
        self::KEY_DOCUMENT => 16384,
    ];

    private const array NAMES = [
        self::ENTITLEMENT => 'licence token',
        self::REVOCATIONS => 'list of withdrawn licences',
        self::KEY_DOCUMENT => 'key document',
    ];

    /**
     * What $token says, once it is shown to be a $typ signed by one of $keys.
     *
     * @param array<string, string> $keys kid => raw public key
     * @return array{kid: string, payload: array<mixed>}
     * @throws TokenRefused
     */
    public static function open(string $token, string $typ, array $keys): array
    {
        $what = 'The ' . self::NAMES[$typ];
        if ($token === '' || strlen($token) > self::MAX_LENGTH[$typ]) {
            throw new TokenRefused(TokenRefused::MALFORMED, $what . ' is empty or too long to be one.');
        }
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new TokenRefused(TokenRefused::MALFORMED, $what . ' is not three parts joined by dots. Was it copied whole?');
        }
        $header = self::object($parts[0]);
        $signature = self::decode($parts[2]);
        if (
            $header === null || $signature === null || count($header) !== 3
            || ($header['alg'] ?? null) !== 'EdDSA' || !is_string($header['typ'] ?? null)
            || !is_string($header['kid'] ?? null)
        ) {
            throw new TokenRefused(TokenRefused::MALFORMED, $what . ' does not read. Was it copied whole?');
        }
        if ($header['typ'] !== $typ) {
            throw new TokenRefused(TokenRefused::WRONG_TYPE, $what . ' is some other signed document.');
        }
        $kid = $header['kid'];
        if (!isset($keys[$kid])) {
            throw new TokenRefused(TokenRefused::UNKNOWN_KEY, $what . ' is signed with a key this install does not trust.');
        }
        try {
            $good = strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
                && sodium_crypto_sign_verify_detached($signature, $parts[0] . '.' . $parts[1], $keys[$kid]);
        } catch (\SodiumException) {
            $good = false;
        }
        if (!$good) {
            throw new TokenRefused(TokenRefused::BAD_SIGNATURE, $what . ' was changed after it was signed, or was not copied whole.');
        }
        $payload = self::object($parts[1]);
        if ($payload === null) {
            throw new TokenRefused(TokenRefused::MALFORMED, $what . ' is signed, but does not read.');
        }

        return ['kid' => $kid, 'payload' => $payload];
    }

    /**
     * What $token says of itself, with nothing about it checked.
     *
     * @return array<mixed>|null
     */
    public static function unchecked(string $token): ?array
    {
        $parts = explode('.', $token);

        return count($parts) === 3 ? self::object($parts[1]) : null;
    }

    /** Canonical unpadded base64url, or null: re-encoded, it must be the same text. */
    public static function decode(string $text): ?string
    {
        try {
            $raw = sodium_base642bin($text, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            return null;
        }

        return sodium_bin2base64($raw, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING) === $text ? $raw : null;
    }

    /** A key's id, from its public half as base64url text. */
    public static function kid(string $x): string
    {
        return substr(hash('sha256', $x), 0, 16);
    }

    /** @return array<mixed>|null the JSON object a part holds */
    private static function object(string $part): ?array
    {
        $json = self::decode($part);
        if ($json === null || !json_decode($json, false, 16) instanceof \stdClass) {
            return null;
        }
        $object = json_decode($json, true, 16);

        return is_array($object) ? $object : null;
    }
}
