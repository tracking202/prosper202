<?php

declare(strict_types=1);

namespace Prosper202\Referral;

/** The hashes of the referral spec, v1, section 2. */
final class ReferralHash
{
    public const KEY = 'p202.key.v1';
    public const REFERRER = 'p202.referrer.v1';
    public const RECORD = 'p202.record.v1';
    public const ORDER = 'p202.order.v1';
    public const LEDGER = 'p202.ledger.v1';

    /** 32 raw bytes. Every field is length-prefixed, so no two field lists share an input. */
    public static function of(string $label, string ...$fields): string
    {
        $input = '';
        foreach ([$label, ...array_values($fields)] as $field) {
            $input .= pack('N', strlen($field)) . $field;
        }

        return hash('sha256', $input, true);
    }

    public static function keyId(string $publicKey): string
    {
        return substr(bin2hex(self::of(self::KEY, self::publicKey($publicKey))), 0, 16);
    }

    public static function referrerId(string $firstPublicKey): string
    {
        return substr(bin2hex(self::of(self::REFERRER, self::publicKey($firstPublicKey))), 0, ReferralToken::REFERRER_CHARS);
    }

    public static function orderHash(string $merchant, string $orderNumber): string
    {
        return bin2hex(self::of(self::ORDER, $merchant, $orderNumber));
    }

    private static function publicKey(string $key): string
    {
        if (strlen($key) !== 32) {
            throw new \InvalidArgumentException('An Ed25519 public key is 32 bytes, not ' . strlen($key));
        }

        return $key;
    }
}
