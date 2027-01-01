<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** An issuer's signed list of the licences it withdrew before they ran out. */
final readonly class Revocations
{
    public const int MAX_REVOKED = 5000;

    /** @param array<string, true> $revoked by token id */
    private function __construct(public string $issuer, public int $issuedAt, private array $revoked)
    {
    }

    /** @throws TokenRefused */
    public static function open(string $token, KeyDocument $document): self
    {
        ['kid' => $kid, 'payload' => $list] = Jws::open($token, Jws::REVOCATIONS, $document->publicKeys());
        $issuer = $list['iss'] ?? null;
        $issuedAt = $list['iat'] ?? null;
        $revoked = $list['revoked'] ?? null;
        if (!is_string($issuer) || !Claim::isIssuer($issuer)) {
            Claim::refuse('iss', 'is not an https origin');
        }
        if (!is_int($issuedAt) || !Claim::isTime($issuedAt)) {
            Claim::refuse('iat', 'is not a time');
        }
        if (!is_array($revoked) || !array_is_list($revoked) || count($revoked) > self::MAX_REVOKED) {
            Claim::refuse('revoked', 'is not a list of at most ' . self::MAX_REVOKED . ' licences');
        }
        $ids = [];
        foreach ($revoked as $id) {
            if (!is_string($id) || !Claim::isId($id, 'ent') || isset($ids[$id])) {
                Claim::refuse('revoked', 'names something that is not a licence, or names one twice');
            }
            $ids[$id] = true;
        }
        $document->keys[$kid]->mustHaveSigned($issuer, $issuedAt);

        return new self($issuer, $issuedAt, $ids);
    }

    public function names(Entitlement $entitlement): bool
    {
        return $entitlement->issuer === $this->issuer && isset($this->revoked[$entitlement->id]);
    }

    public function count(): int
    {
        return count($this->revoked);
    }
}
