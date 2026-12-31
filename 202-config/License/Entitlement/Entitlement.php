<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** A signed licence: who it is for, what it includes and until when. */
final readonly class Entitlement
{
    private const int DAY = 86400;
    private const int MAX_LIFE_DAYS = 40;
    private const int MAX_GRACE_DAYS = 60;

    private function __construct(
        public string $issuer,
        public string $id,
        public string $subject,
        public ?string $deploymentId,
        public string $trackingDomain,
        public LicenceClass $class,
        public int $issuedAt,
        public int $expiresAt,
        public int $graceUntil,
        public ?int $paidThrough,
    ) {
    }

    /** @throws TokenRefused */
    public static function open(string $token, KeyDocument $document): self
    {
        ['kid' => $kid, 'payload' => $c] = Jws::open($token, Jws::ENTITLEMENT, $document->publicKeys());

        $issuer = $c['iss'] ?? null;
        if (!is_string($issuer) || !Claim::isIssuer($issuer)) {
            Claim::refuse('iss', 'is not an https origin');
        }
        $id = $c['jti'] ?? null;
        if (!is_string($id) || !Claim::isId($id, 'ent')) {
            Claim::refuse('jti', 'is not a licence id');
        }
        $subject = $c['sub'] ?? null;
        $tenant = Claim::isId($subject, 'ten');
        if (!is_string($subject) || (!$tenant && !Claim::isId($subject, 'ins'))) {
            Claim::refuse('sub', 'is not an install or tenant id');
        }
        $deployment = $c['deployment_id'] ?? null;
        if (
            $tenant !== array_key_exists('deployment_id', $c)
            || ($tenant && !Claim::isId($deployment, 'dep')) || ($deployment !== null && !is_string($deployment))
        ) {
            Claim::refuse('deployment_id', 'goes with a tenant, and only with one');
        }
        $domain = $c['tracking_domain'] ?? null;
        if (!is_string($domain) || !Claim::isDomain($domain)) {
            Claim::refuse('tracking_domain', 'is not a domain name');
        }
        $issuedAt = $c['iat'] ?? null;
        if (!is_int($issuedAt) || !Claim::isTime($issuedAt)) {
            Claim::refuse('iat', 'is not a time');
        }
        $expiresAt = $c['exp'] ?? null;
        if (!is_int($expiresAt) || $expiresAt <= $issuedAt || $expiresAt - $issuedAt > self::MAX_LIFE_DAYS * self::DAY) {
            Claim::refuse('exp', 'is not within ' . self::MAX_LIFE_DAYS . ' days after iat');
        }
        $graceUntil = array_key_exists('grace_until', $c) ? $c['grace_until'] : $expiresAt;
        if (!is_int($graceUntil) || $graceUntil < $expiresAt || $graceUntil - $expiresAt > self::MAX_GRACE_DAYS * self::DAY) {
            Claim::refuse('grace_until', 'is not within ' . self::MAX_GRACE_DAYS . ' days after exp');
        }
        $paidThrough = $c['paid_through'] ?? null;
        if (array_key_exists('paid_through', $c) && (!is_int($paidThrough) || $paidThrough < $expiresAt)) {
            Claim::refuse('paid_through', 'is not a time at or after exp');
        }
        $class = $c['license_class'] ?? null;
        $key = $document->keys[$kid];
        $key->mustHaveSigned($issuer, $issuedAt);
        if (!is_string($class) || !in_array($class, $key->classes, true)) {
            throw new TokenRefused(TokenRefused::CLASS_NOT_ALLOWED, 'It is signed with a key that may not sign this kind of licence.');
        }
        $known = LicenceClass::tryFrom($class);
        if ($known === null || $known->isTenants() !== $tenant) {
            Claim::refuse('license_class', 'is not one this version of Prosper202 knows for such an install');
        }

        return new self(
            $issuer,
            $id,
            $subject,
            $deployment,
            $domain,
            $known,
            $issuedAt,
            $expiresAt,
            $graceUntil,
            is_int($paidThrough) ? $paidThrough : null
        );
    }

    /** Half way through its life: when an install asks for the next one. */
    public function halfLife(): int
    {
        return $this->issuedAt + intdiv($this->expiresAt - $this->issuedAt, 2);
    }
}
