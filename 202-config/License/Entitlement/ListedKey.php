<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** One signing key of the key document, and what it may sign. */
final readonly class ListedKey
{
    /** @param list<string> $classes */
    public function __construct(
        public string $raw,
        public string $issuer,
        public array $classes,
        public int $notBefore,
        public ?int $notAfter,
    ) {
    }

    /**
     * Refuses a document this key may not sign: another issuer's, or one
     * issued outside the time the key was in use.
     *
     * @throws TokenRefused
     */
    public function mustHaveSigned(string $issuer, int $issuedAt): void
    {
        if ($issuer !== $this->issuer) {
            throw new TokenRefused(TokenRefused::WRONG_ISSUER, 'It is signed with a key that belongs to another issuer.');
        }
        if ($issuedAt < $this->notBefore || ($this->notAfter !== null && $issuedAt > $this->notAfter)) {
            throw new TokenRefused(TokenRefused::KEY_NOT_CURRENT, 'It is signed with a key that was not in use when it was issued.');
        }
    }
}
