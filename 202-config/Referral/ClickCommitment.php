<?php

declare(strict_types=1);

namespace Prosper202\Referral;

/**
 * A click's record as it stood when it was committed to, its nonce, and the
 * commitment to both (the referral spec, v1, section 4).
 * The record names no visitor: no address, user agent or keyword.
 */
final readonly class ClickCommitment
{
    private const NONCE_BYTES = 16;
    private const AMOUNT = '/\A[0-9]{1,12}(?:\.[0-9]{1,5})?\z/D';

    private function __construct(public string $record, public string $nonce, public string $commitment)
    {
    }

    public static function of(string $record, ?string $nonce = null): self
    {
        $nonce ??= random_bytes(self::NONCE_BYTES);
        if (strlen($nonce) !== self::NONCE_BYTES) {
            throw new \InvalidArgumentException('A record\'s nonce is ' . self::NONCE_BYTES . ' bytes, not ' . strlen($nonce));
        }

        return new self($record, $nonce, ReferralHash::of(ReferralHash::RECORD, $nonce, $record));
    }

    public static function click(
        int $clickId,
        int $accountId,
        int $clickTime,
        int $campaignId,
        int $sourceId,
        int $landingPageId,
        string $cost,
        string $payout,
        bool $bot,
        bool $filtered,
        ?string $nonce = null
    ): self {
        return self::of(json_encode([
            'v' => 1,
            'type' => 'click',
            'click' => $clickId,
            'account' => $accountId,
            'at' => $clickTime,
            'campaign' => $campaignId,
            'source' => $sourceId,
            'landing_page' => $landingPageId,
            'cost' => self::amount('cost', $cost),
            'payout' => self::amount('payout', $payout),
            'bot' => $bot,
            'filtered' => $filtered,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $nonce);
    }

    /** A conversion's record (spec section 10). $amount is negative for a refund. */
    public static function conversion(
        int $conversionId,
        int $clickId,
        int $accountId,
        int $conversionTime,
        int $campaignId,
        string $amount,
        string $currency,
        bool $payable,
        string $source,
        ?int $reverses,
        ?string $nonce = null
    ): self {
        return self::of(json_encode([
            'v' => 1,
            'type' => 'conversion',
            'conversion' => $conversionId,
            'click' => $clickId,
            'account' => $accountId,
            'at' => $conversionTime,
            'campaign' => $campaignId,
            'amount' => str_starts_with($amount, '-')
                ? '-' . self::amount('amount', substr($amount, 1)) : self::amount('amount', $amount),
            'currency' => $currency,
            'payable' => $payable,
            'source' => $source,
            'reverses' => $reverses,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $nonce);
    }

    /** Whether a stored record and nonce are still the ones the commitment was made to. */
    public static function opens(string $record, string $nonce, string $commitment): bool
    {
        return hash_equals($commitment, ReferralHash::of(ReferralHash::RECORD, $nonce, $record));
    }

    /** Five decimals, the width the click's columns keep, so an amount has one spelling. */
    private static function amount(string $field, string $value): string
    {
        if (preg_match(self::AMOUNT, $value) !== 1) {
            throw new \InvalidArgumentException($field . ' "' . $value . '" is not an amount of at most five decimals');
        }
        [$whole, $decimals] = explode('.', $value, 2) + [1 => ''];
        $whole = ltrim($whole, '0');

        return ($whole === '' ? '0' : $whole) . '.' . str_pad($decimals, 5, '0');
    }
}
