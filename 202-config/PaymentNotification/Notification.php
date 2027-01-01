<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification;

use InvalidArgumentException;
use Prosper202\Click\ClickRef;

/**
 * A provider's notification as the processor reads it: one shape for every
 * provider, built by its adapter from a request whose signature verified.
 */
final class Notification
{
    /** An exact decimal, never negative: no sign, no exponent, no separators. */
    private const AMOUNT = '/^\d+(?:\.\d+)?$/D';

    /** The last second a conversion row's int(10) conv_time holds. */
    public const LAST_TIME = 2147483647;

    public readonly ?int $clickId;

    /** The signed PurLink SubID that named the click, unverified; null for a plain click id. */
    public readonly ?string $purLinkSubid;

    /**
     * @param string $event the provider's own name for the event ("sales", "refund")
     * @param string|null $transactionId the provider's id for this payment (for a
     *        refund, the refund's own id when the provider gives it one)
     * @param string|null $originalTransactionId the payment a refund or
     *        chargeback takes back
     * @param string|null $amount what the payment is worth, or how much a refund
     *        takes back (null: all of it)
     * @param string|null $currency ISO 4217, when the provider states one
     * @param ClickRef|int|null $clickId the click the payment came from; null
     *        when the notification names none. A signed PurLink SubID is kept
     *        in $purLinkSubid for the processor to verify.
     * @param int|null $occurredAt when the provider says it happened (Unix
     *        time), which dates the row; null when the notification states none
     * @param bool $allowHistoricalDirect the operator chose a specific old direct sale
     *        for a Shopify refund listed on more than one click
     */
    public function __construct(
        public readonly NotificationKind $kind,
        public readonly string $event,
        public readonly ?string $transactionId = null,
        public readonly ?string $originalTransactionId = null,
        public readonly ?string $amount = null,
        public readonly ?string $currency = null,
        ClickRef|int|null $clickId = null,
        public readonly ?int $occurredAt = null,
        public readonly bool $allowHistoricalDirect = false,
    ) {
        $this->purLinkSubid = $clickId instanceof ClickRef ? $clickId->purLinkSubid : null;
        $clickId = $clickId instanceof ClickRef ? $clickId->clickId : $clickId;
        $this->clickId = $clickId;
        if ($amount !== null && preg_match(self::AMOUNT, $amount) !== 1) {
            throw new InvalidArgumentException('a notification\'s amount is an exact decimal that is not negative');
        }
        if ($clickId !== null && $clickId <= 0) {
            throw new InvalidArgumentException('a notification\'s click id is a positive integer');
        }
        if ($occurredAt !== null && ($occurredAt <= 0 || $occurredAt > self::LAST_TIME)) {
            throw new InvalidArgumentException('a notification\'s time is a Unix time a conversion row can hold');
        }
    }

    /** The same notification on the click its sale names, for a refund that names none, or another item's. */
    public function onClick(int $clickId): self
    {
        return new self($this->kind, $this->event, $this->transactionId, $this->originalTransactionId, $this->amount,
            $this->currency, $clickId, $this->occurredAt, $this->allowHistoricalDirect);
    }

    /** The same notification in its sale's currency, for a refund that states none. */
    public function inCurrency(string $currency): self
    {
        return new self($this->kind, $this->event, $this->transactionId, $this->originalTransactionId, $this->amount,
            $currency, $this->purLinkSubid !== null ? ClickRef::parse($this->purLinkSubid) : $this->clickId,
            $this->occurredAt, $this->allowHistoricalDirect);
    }
}
