<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification;

use InvalidArgumentException;
use Prosper202\Click\ClickRef;

/** What one of a payment platform's ids stands for: the click it was bought on, or the sale it belongs to. */
final class PaymentReference
{
    /** What the columns hold: an id in visible ASCII. */
    private const ID = '/^[\x21-\x7E]{1,255}$/D';

    private function __construct(
        public readonly string $reference,
        public readonly ?ClickRef $click,
        public readonly ?string $transactionId,
    ) {
        foreach ([$reference, $transactionId ?? $reference] as $id) {
            if (preg_match(self::ID, $id) !== 1) {
                throw new InvalidArgumentException('a payment reference is 1 to 255 visible characters');
            }
        }
    }

    public static function ofClick(string $reference, ClickRef $click): self
    {
        return new self($reference, $click, null);
    }

    public static function ofSale(string $reference, string $transactionId): self
    {
        return new self($reference, null, $transactionId);
    }
}
