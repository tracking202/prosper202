<?php

declare(strict_types=1);

namespace Prosper202\Referral;

/**
 * What a merchant signed: a receipt or an arrival acknowledgement
 * (the referral spec, v1, sections 7 and 8). Reading
 * the merchant's name is how its key is found, so parse() runs before the
 * signature is checked and what it answers is a claim until then.
 *
 * A key the spec does not name is refused: a receipt carries no buyer data,
 * and one that tried to would otherwise be kept with it.
 */
final readonly class MerchantStatement
{
    private const MAX_TOUCHES = 100;
    private const MAX_NAME = 100;
    private const MAX_CLICK_ID = 255;

    private function __construct(
        public string $type,
        public string $merchant,
        public ReferralToken $token,
        public int $at,
        public ?string $orderHash,
        public ?string $amount,
        public ?string $currency,
        public ?string $rule,
    ) {
    }

    /** @throws InvalidDocument */
    public static function parse(string $type, string $payload): self
    {
        try {
            $body = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidDocument('payload', 'is not JSON: ' . $e->getMessage());
        }
        if (!is_array($body) || ($body['v'] ?? null) !== 1) {
            throw new InvalidDocument('v', 'is not a version 1 document');
        }

        return match ($type) {
            Envelope::ACK => self::ack($body),
            Envelope::RECEIPT => self::receipt($body),
            default => throw new InvalidDocument('payloadType', 'is not a receipt or an arrival acknowledgement'),
        };
    }

    /** @param array<array-key, mixed> $body */
    private static function ack(array $body): self
    {
        self::only($body, ['v', 'merchant', 'token', 'seen_at'], '');

        return new self(
            Envelope::ACK,
            self::merchant($body),
            self::token($body['token'] ?? null, 'token'),
            self::time($body, 'seen_at', 'seen_at'),
            null,
            null,
            null,
            null
        );
    }

    /** @param array<array-key, mixed> $body */
    private static function receipt(array $body): self
    {
        self::only($body, [
            'v', 'merchant', 'order', 'amount', 'currency', 'completed_at', 'credited', 'touches', 'agent', 'network_click_id',
        ], '');
        $order = $body['order'] ?? null;
        if (!is_string($order) || preg_match('/\A[0-9a-f]{64}\z/D', $order) !== 1) {
            throw new InvalidDocument('order', 'must be the order\'s hash, 64 lower-case hex characters');
        }
        $amount = $body['amount'] ?? null;
        if (!is_string($amount) || preg_match('/\A(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,5})?\z/D', $amount) !== 1) {
            throw new InvalidDocument('amount', 'must be a decimal string of at most five decimals');
        }
        $currency = $body['currency'] ?? null;
        if (!is_string($currency) || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1) {
            throw new InvalidDocument('currency', 'must be a three-letter currency code');
        }
        $credited = $body['credited'] ?? null;
        if (!is_array($credited)) {
            throw new InvalidDocument('credited', 'must name the credited token and the rule');
        }
        self::only($credited, ['token', 'rule'], 'credited.');
        self::touches($body['touches'] ?? []);
        self::agent($body['agent'] ?? null);
        if (($body['network_click_id'] ?? null) !== null) {
            self::text($body['network_click_id'], 'network_click_id', self::MAX_CLICK_ID);
        }

        return new self(
            Envelope::RECEIPT,
            self::merchant($body),
            self::token($credited['token'] ?? null, 'credited.token'),
            self::time($body, 'completed_at', 'completed_at'),
            $order,
            $amount,
            $currency,
            self::text($credited['rule'] ?? null, 'credited.rule', self::MAX_NAME)
        );
    }

    private static function touches(mixed $touches): void
    {
        if (!is_array($touches) || !array_is_list($touches) || count($touches) > self::MAX_TOUCHES) {
            throw new InvalidDocument('touches', 'must be a list of at most ' . self::MAX_TOUCHES);
        }
        foreach ($touches as $index => $touch) {
            $field = 'touches[' . $index . ']';
            if (!is_array($touch)) {
                throw new InvalidDocument($field, 'must be an object');
            }
            self::only($touch, ['token', 'agent', 'at'], $field . '.');
            if (isset($touch['token']) === isset($touch['agent'])) {
                throw new InvalidDocument($field, 'must name a token or an agent, and not both');
            }
            // Another referrer's touch, so any party's token and not only ours.
            isset($touch['token'])
                ? self::token($touch['token'], $field . '.token')
                : self::text($touch['agent'], $field . '.agent', self::MAX_NAME);
            self::time($touch, 'at', $field . '.at');
        }
    }

    private static function agent(mixed $agent): void
    {
        if ($agent === null) {
            return;
        }
        if (!is_array($agent)) {
            throw new InvalidDocument('agent', 'must be an object or null');
        }
        self::only($agent, ['declared', 'verdict'], 'agent.');
        if (($agent['declared'] ?? null) !== null) {
            self::text($agent['declared'], 'agent.declared', self::MAX_NAME);
        }
        self::text($agent['verdict'] ?? null, 'agent.verdict', self::MAX_NAME);
    }

    /**
     * @param array<array-key, mixed> $given
     * @param list<string> $known
     */
    private static function only(array $given, array $known, string $prefix): void
    {
        foreach (array_keys($given) as $name) {
            if (!in_array($name, $known, true)) {
                throw new InvalidDocument($prefix . $name, 'is not a field of this document');
            }
        }
    }

    /** @param array<array-key, mixed> $body */
    private static function merchant(array $body): string
    {
        $merchant = $body['merchant'] ?? null;
        if (!is_string($merchant) || !MerchantDomain::isOne($merchant)) {
            throw new InvalidDocument('merchant', 'must be the merchant\'s domain in lower case');
        }

        return $merchant;
    }

    private static function token(mixed $value, string $field): ReferralToken
    {
        return ReferralToken::parse($value) ?? throw new InvalidDocument($field, 'is not a referral token');
    }

    /** @param array<array-key, mixed> $body */
    private static function time(array $body, string $name, string $field): int
    {
        $time = $body[$name] ?? null;
        if (!is_int($time) || $time < 1 || $time > 4294967295) {
            throw new InvalidDocument($field, 'must be a Unix time');
        }

        return $time;
    }

    private static function text(mixed $value, string $field, int $max): string
    {
        if (!is_string($value) || preg_match('/\A[\x21-\x7e]{1,' . $max . '}\z/D', $value) !== 1) {
            throw new InvalidDocument($field, 'must be 1 to ' . $max . ' printable ASCII characters without spaces');
        }

        return $value;
    }
}
