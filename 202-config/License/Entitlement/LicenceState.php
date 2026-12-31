<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** The held licence, checked: its standing, and what the screens and the gates read from it. */
final readonly class LicenceState
{
    private function __construct(
        public Standing $standing,
        public int $now,
        public Held $held,
        public ?Identity $identity = null,
        public ?Entitlement $entitlement = null,
        public ?KeyDocument $document = null,
        public ?string $problem = null,
        public ?int $revokedAt = null,
        /** The system's own time, which $now may be ahead of. */
        public int $clock = 0,
    ) {
    }

    public static function unavailable(int $now): self
    {
        return new self(Standing::Unavailable, $now, new Held());
    }

    public static function unreadable(int $now, string $problem): self
    {
        return new self(Standing::Unreadable, $now, new Held(), problem: $problem);
    }

    /**
     * The rules of section 7 of the format, in their order. $clock is the
     * system's time: the latest of it, the last time seen and the licence's
     * own issue time is now.
     *
     * @param array<string, string> $roots RootKeys::usable()
     */
    public static function of(Held $held, array $roots, Identity $identity, int $clock): self
    {
        $now = max($clock, $held->lastSeen);
        $document = self::document($held, $roots);
        if ($held->entitlement === null) {
            return new self(Standing::None, $now, $held, $identity, document: $document);
        }
        if ($document === null) {
            return new self(
                Standing::Refused,
                $now,
                $held,
                $identity,
                problem: 'The keys it is checked with are missing or not signed by Tracking202.'
            );
        }
        try {
            $entitlement = Entitlement::open($held->entitlement, $document);
        } catch (TokenRefused $e) {
            return new self(Standing::Refused, $now, $held, $identity, document: $document, problem: $e->getMessage());
        }
        $now = max($now, $entitlement->issuedAt);
        $revocations = self::revocations($held, $document, $entitlement->issuer);
        $revoked = $revocations !== null && $revocations->names($entitlement);
        $standing = match (true) {
            !$identity->isNamedBy($entitlement) => Standing::NotThisInstall,
            $revoked => Standing::Revoked,
            $now < $entitlement->expiresAt => Standing::Licensed,
            $now < $entitlement->graceUntil => Standing::Grace,
            default => Standing::Expired,
        };

        return new self(
            $standing,
            $now,
            $held,
            $identity,
            $entitlement,
            $document,
            revokedAt: $standing === Standing::Revoked ? $revocations?->issuedAt : null,
            clock: $clock
        );
    }

    /**
     * The held key document, or null when it does not verify under $roots.
     *
     * @param array<string, string> $roots
     */
    public static function document(Held $held, array $roots): ?KeyDocument
    {
        try {
            return $held->keyDocument === null ? null : KeyDocument::open($held->keyDocument, $roots);
        } catch (TokenRefused) {
            return null;
        }
    }

    /**
     * The held list of $issuer's withdrawn licences, or null when there is
     * none its keys still stand behind: a list a dropped key signed says
     * nothing, and must not keep a good one out.
     */
    public static function revocations(Held $held, KeyDocument $document, string $issuer): ?Revocations
    {
        try {
            $token = $held->revocations[$issuer] ?? null;

            return $token === null ? null : Revocations::open($token, $document);
        } catch (TokenRefused) {
            return null;
        }
    }

    /** Whether the held licence licenses this install now. */
    public function admits(): bool
    {
        return $this->standing === Standing::Licensed || $this->standing === Standing::Grace;
    }

    /**
     * Whether only a clock that once ran ahead ended the held licence: it
     * runs past the time this server gives now, and the latest time seen is
     * later than that. Then a new one is asked for though this one has life.
     */
    public function endedByTheClock(): bool
    {
        return $this->standing === Standing::Expired && (int) $this->entitlement?->expiresAt > $this->clock;
    }

    /** Whether the held licence includes the Pro-only features now. */
    public function isPro(): bool
    {
        return $this->admits() && $this->entitlement !== null && $this->entitlement->class->isPro();
    }

    /**
     * The time up to which the held licence has settled the question: an
     * answer of the licence service recorded by then says nothing about the
     * time after a licence ran out or was withdrawn. Null: nothing settled.
     */
    public function settledUntil(): ?int
    {
        return match ($this->standing) {
            Standing::Expired => $this->entitlement?->graceUntil,
            Standing::Revoked => $this->revokedAt,
            default => null,
        };
    }

    /**
     * The origin a partner tenant's install asks for its next licence: the
     * issuer its held licence names, when that licence is this tenant's and
     * the held key document, which a root key signed, lists the issuer. A
     * licence whose own key was dropped still names it: the issuer's new key
     * signs the next. Null: nobody to ask.
     */
    public function tenantIssuer(): ?string
    {
        if ($this->identity === null || !$this->identity->isTenant() || $this->held->entitlement === null) {
            return null;
        }
        $says = Jws::unchecked($this->held->entitlement) ?? [];
        $issuer = $says['iss'] ?? null;

        return is_string($issuer)
            && ($says['sub'] ?? null) === $this->identity->subject
            && ($says['deployment_id'] ?? null) === $this->identity->deploymentId
            && $this->document?->listsTenantIssuer($issuer) === true
            ? $issuer
            : null;
    }

    /** When the next licence is asked for: the portal's word when it is within this one's life, else half way. */
    public function renewAfter(): ?int
    {
        $entitlement = $this->entitlement;
        if ($entitlement === null) {
            return null;
        }
        $said = $this->held->renewAfter;

        return $said !== null && $said > $entitlement->issuedAt && $said < $entitlement->expiresAt
            ? $said
            : $entitlement->halfLife();
    }
}
