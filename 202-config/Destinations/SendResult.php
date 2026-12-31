<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Http\RetryAfter;

/** One send's answer: delivered, or why not and whether a retry could change it. */
final class SendResult
{
    /**
     * How the reason of a wait only the operator ends begins (a destination not
     * connected, a token not approved, a missing conversion action): the
     * destination's reads show the latest such wait (DestinationStore).
     */
    public const FOR_OPERATOR = 'waiting for you: ';

    /**
     * @param array<string, mixed> $summary what was sent, without identifiers' values
     * @param list<string> $messages the platform's validation messages (a test fire)
     * @param int|null $waitUntil not a try: the row stays pending, its attempts unchanged, until then
     * @param bool $destinationWaits with $waitUntil: every pending row of the destination waits (it needs the operator)
     * @param bool $withheld nothing was sent and nothing ever will be (nothing the platform could match)
     * @param bool $handedOff transport started for a refund whose result is handled separately from preflight
     * @param int|null $retryAfter seconds the platform asked to be left alone (askedToWait())
     */
    public function __construct(
        public readonly bool $delivered,
        public readonly bool $retry,
        public readonly ?int $status,
        public readonly string $reason,
        public readonly array $summary = [],
        public readonly array $messages = [],
        public readonly ?int $waitUntil = null,
        public readonly bool $destinationWaits = false,
        public readonly bool $withheld = false,
        public readonly bool $handedOff = false,
        public readonly ?int $retryAfter = null,
    ) {
    }

    /** This answer with its Retry-After header, read at $now; none, or one that cannot be read, changes nothing. */
    public function askedToWait(?string $header, int $now): self
    {
        $seconds = RetryAfter::seconds($header, $now);

        return $seconds === null ? $this : new self($this->delivered, $this->retry, $this->status, $this->reason, $this->summary,
            $this->messages, $this->waitUntil, $this->destinationWaits, $this->withheld, $this->handedOff, $seconds);
    }

    /** Whether nothing answered at all (a timeout, no connection): the host is skipped for the rest of the run. */
    public function unanswered(): bool
    {
        return !$this->delivered && $this->retry && $this->status === null && $this->waitUntil === null;
    }
}
