<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** Where the held licence and its renewals are kept. Every method throws when it cannot do what it says. */
interface EntitlementStore
{
    public function read(): Held;

    /**
     * Replace what is held by what $change makes of it, with the row locked
     * from the read to the write: two changes at once are made one after the
     * other, the second seeing the first's.
     *
     * @param \Closure(Held): Taken $change
     */
    public function change(\Closure $change): Taken;

    /** Move the latest time seen forward to $clock; never back. */
    public function saw(int $clock): void;

    /**
     * Claim the next request to the portal, holding the one after it off for
     * $holdOff seconds. False when another process has it, or it is not yet
     * time. $urgent asks before its time, still not within $holdOff of the
     * last; $asked is a person's own request, and is always granted.
     */
    public function claimAttempt(int $clock, int $holdOff, bool $urgent = false, bool $asked = false): bool;

    /** How the request went, and when the next may go. */
    public function recordOutcome(string $outcome, string $message, int $nextAttemptAt): void;

    /** Let the next run ask, whatever the last answer was: the key changed. */
    public function askSoon(): void;
}
