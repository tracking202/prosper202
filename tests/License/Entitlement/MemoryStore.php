<?php

declare(strict_types=1);

namespace Tests\License\Entitlement;

use Prosper202\License\Entitlement\EntitlementStore;
use Prosper202\License\Entitlement\Held;
use Prosper202\License\Entitlement\Taken;

/** EntitlementStore in memory, with the MySQL store's rule for claiming a request. */
final class MemoryStore implements EntitlementStore
{
    public int $reads = 0;
    public int $saws = 0;
    public ?\Throwable $fails = null;

    public function __construct(public Held $held = new Held())
    {
    }

    #[\Override]
    public function read(): Held
    {
        $this->reads++;
        if ($this->fails !== null) {
            throw $this->fails;
        }

        return $this->held;
    }

    #[\Override]
    public function change(\Closure $change): Taken
    {
        $taken = $change($this->held);
        $this->held = $taken->held;

        return $taken;
    }

    #[\Override]
    public function saw(int $clock): void
    {
        $this->saws++;
        $this->set(['lastSeen' => max($clock, $this->held->lastSeen)]);
    }

    #[\Override]
    public function claimAttempt(int $clock, int $holdOff, bool $urgent = false, bool $asked = false): bool
    {
        $next = $this->held->nextAttemptAt;
        $last = $this->held->lastAttemptAt;
        $granted = $asked || $next === null || $next <= $clock || $next > $clock + 2 * 86400
            || ($urgent && ($last === null || $last <= $clock - $holdOff || $last > $clock));
        if ($granted) {
            $this->set(['lastAttemptAt' => $clock, 'nextAttemptAt' => $clock + $holdOff]);
        }

        return $granted;
    }

    #[\Override]
    public function recordOutcome(string $outcome, string $message, int $nextAttemptAt): void
    {
        $this->set(['lastOutcome' => $outcome, 'lastMessage' => $message, 'nextAttemptAt' => $nextAttemptAt]);
    }

    #[\Override]
    public function askSoon(): void
    {
        $this->set(['nextAttemptAt' => null]);
    }

    /** @param array<string, mixed> $with */
    private function set(array $with): void
    {
        $this->held = new Held(...$with + get_object_vars($this->held));
    }
}
