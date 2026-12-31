<?php

declare(strict_types=1);

namespace Prosper202\Referral;

use Prosper202\Click\ClickId;

/**
 * The token a link carries (the referral spec, v1,
 * section 4): `<referrer id>-<click id>-<commitment prefix>`.
 *
 * Hex and hyphens only, as a signed PurLink SubID is: the Shopify theme
 * snippet already pasted into stores keeps nothing else.
 */
final readonly class ReferralToken
{
    public const MAX_CHARS = 40;
    public const REFERRER_CHARS = 12;
    public const COMMITMENT_CHARS = 15;
    public const CLICK_DIGITS = 11;

    private const SHAPE = '/\A([0-9a-f]{12})-([1-9][0-9]{0,10})-([0-9a-f]{15})\z/D';

    private function __construct(
        public string $referrerId,
        public int $clickId,
        public string $commitmentPrefix,
    ) {
    }

    /** Null when the click's id is too long for a token; the link then carries the bare id. */
    public static function issue(string $referrerId, int $clickId, string $commitment): ?string
    {
        if (preg_match('/\A[0-9a-f]{12}\z/D', $referrerId) !== 1) {
            throw new \InvalidArgumentException('A referrer id is 12 lower-case hex characters');
        }
        if ($clickId <= 0) {
            throw new \InvalidArgumentException('A click id is a positive integer');
        }
        if (strlen($commitment) !== 32) {
            throw new \InvalidArgumentException('A commitment is 32 bytes, not ' . strlen($commitment));
        }
        if (strlen((string) $clickId) > self::CLICK_DIGITS) {
            return null;
        }

        return $referrerId . '-' . $clickId . '-' . self::prefixOf($commitment);
    }

    /** The token's parts; null for a value of any other shape. Whose token it is, is the caller's to check. */
    public static function parse(mixed $value): ?self
    {
        if (
            !is_string($value) || strlen($value) > self::MAX_CHARS
            || preg_match(self::SHAPE, strtolower($value), $parts) !== 1
        ) {
            return null;
        }
        $clickId = ClickId::parse($parts[2]);

        return $clickId === null ? null : new self($parts[1], $clickId, $parts[3]);
    }

    public function text(): string
    {
        return $this->referrerId . '-' . $this->clickId . '-' . $this->commitmentPrefix;
    }

    public function matches(string $commitment): bool
    {
        return strlen($commitment) === 32 && hash_equals(self::prefixOf($commitment), $this->commitmentPrefix);
    }

    private static function prefixOf(string $commitment): string
    {
        return substr(bin2hex($commitment), 0, self::COMMITMENT_CHARS);
    }
}
