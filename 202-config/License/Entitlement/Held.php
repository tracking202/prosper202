<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** What this install holds, as stored: signed documents not yet checked, and how its renewals went. */
final readonly class Held
{
    /** @param array<string, string> $revocations each issuer's signed list */
    public function __construct(
        public ?string $entitlement = null,
        public ?string $keyDocument = null,
        public array $revocations = [],
        public int $lastSeen = 0,
        public ?int $renewAfter = null,
        public ?int $lastAttemptAt = null,
        public ?int $nextAttemptAt = null,
        public ?string $lastOutcome = null,
        public ?string $lastMessage = null,
    ) {
    }

    /** @param array<string, string> $revocations */
    public function with(?string $entitlement, ?string $keyDocument, array $revocations, int $lastSeen, ?int $renewAfter): self
    {
        return new self(
            $entitlement,
            $keyDocument,
            $revocations,
            $lastSeen,
            $renewAfter,
            $this->lastAttemptAt,
            $this->nextAttemptAt,
            $this->lastOutcome,
            $this->lastMessage
        );
    }
}
