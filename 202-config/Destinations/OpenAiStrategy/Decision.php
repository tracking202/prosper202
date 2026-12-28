<?php

declare(strict_types=1);

namespace Prosper202\Destinations\OpenAiStrategy;

/**
 * What the optimization strategy made of one conversion: whether it goes as
 * the campaign's goal event, and if not, why (each rule it failed), whether
 * it goes at all, and the amount sent.
 */
final class Decision
{
    /** Each rule's code and what it says on a page, the CLI and the delivery log. */
    public const REASONS = [
        'refunded' => 'refunded or charged back during the wait',
        'returning_customer' => 'the customer had an earlier conversion of the same event type',
        'below_min_value' => 'below the minimum order value',
        'below_min_profit' => 'below the minimum profit',
        'no_margin' => 'no margin is known to work out its profit',
        'other_currency' => 'recorded in a currency other than the account\'s, so not compared with the minimums',
    ];

    /**
     * @param list<string> $reasons the codes of the rules failed, none for a goal
     * @param string|null $amount the amount sent, or null for none (profit with no margin known)
     * @param string|null $marginSource where the margin came from: destination, campaign, account; null without one
     */
    public function __construct(
        public readonly bool $goal,
        public readonly bool $send,
        public readonly array $reasons,
        public readonly ?string $amount,
        public readonly string $net,
        public readonly bool $customerUnknown,
        public readonly ?float $marginPct,
        public readonly ?string $marginSource,
        public readonly string $valueBasis,
    ) {
    }

    /** The reasons as the log and the reports word them. */
    public function words(): string
    {
        return implode('; ', array_map(static fn (string $r): string => self::REASONS[$r] ?? $r, $this->reasons));
    }
}
