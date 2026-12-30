<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

use Prosper202\Click\TrackingDomain;
use Prosper202\Database\Connection;
use Prosper202\Database\InstallId;

/**
 * What a licence token must name to be this install's: its subject and its
 * tracking domain.
 *
 * A partner tenant's host is given P202_TENANT_ID and P202_DEPLOYMENT_ID
 * (202-config.php or the environment) when it is installed, and takes only
 * that tenant's licences. Every other install is named by a hash of its id,
 * which itself never leaves the install.
 */
final readonly class Identity
{
    public const string TENANT = 'P202_TENANT_ID';
    public const string DEPLOYMENT = 'P202_DEPLOYMENT_ID';

    public const string NO_DOMAIN = 'No tracking domain is saved, and a licence is made out to one. Save it in Personal'
        . ' Settings, as the first user of this install.';
    public const string NOT_A_DOMAIN = 'The saved tracking domain is not a domain name (an address or "localhost" cannot'
        . ' be licensed). Save one in Personal Settings, as the first user of this install.';

    /**
     * @param string $trackingDomain '' when there is none to be licensed for
     * @param string|null $problem why it has none, in words
     */
    public function __construct(
        public string $subject,
        public ?string $deploymentId,
        public string $trackingDomain,
        public ?string $problem = null,
    ) {
    }

    /** @throws \Throwable when it cannot be read, or the tenant's ids are not ids */
    public static function of(\mysqli $db): self
    {
        [$tenant, $deployment] = self::tenant(self::setting(self::TENANT), self::setting(self::DEPLOYMENT));
        $conn = new Connection($db);
        $row = $conn->fetchOne($conn->prepareWrite('SELECT user_tracking_domain FROM 202_users_pref WHERE user_id = 1 LIMIT 1'));
        [$domain, $problem] = self::domain((string) ($row['user_tracking_domain'] ?? ''));

        return new self($tenant ?? self::installSubject(InstallId::of($db)), $deployment, $domain, $problem);
    }

    public static function installSubject(string $installId): string
    {
        return 'ins_' . substr(hash('sha256', 'p202-install:' . $installId), 0, 32);
    }

    /**
     * The stored tracking domain as a licence names it: the host alone, in
     * lower case. Never the request's Host header, which the visitor chooses.
     *
     * @return array{string, ?string} [domain or '', why it is '']
     */
    public static function domain(string $stored): array
    {
        if (trim($stored) === '') {
            return ['', self::NO_DOMAIN];
        }
        $host = strtolower((string) preg_replace('/:[0-9]*$/D', '', TrackingDomain::normalize($stored)));
        $host = str_ends_with($host, '.') ? substr($host, 0, -1) : $host;

        return Claim::isDomain($host) ? [$host, null] : ['', self::NOT_A_DOMAIN];
    }

    /**
     * Both ids or neither. One alone, or one that is not an id, is a host
     * set up wrongly: read as "not a tenant" it would ask for the wrong
     * licence without a word.
     *
     * @return array{?string, ?string}
     */
    public static function tenant(string $tenant, string $deployment): array
    {
        if ($tenant === '' && $deployment === '') {
            return [null, null];
        }
        if (!Claim::isId($tenant, 'ten') || !Claim::isId($deployment, 'dep')) {
            throw new \UnexpectedValueException(self::TENANT . ' and ' . self::DEPLOYMENT . ' go together: ten_ and dep_,'
                . ' each followed by 32 lower-case hex characters. One is missing or is not that.');
        }

        return [$tenant, $deployment];
    }

    public function isTenant(): bool
    {
        return $this->deploymentId !== null;
    }

    /** Whether $entitlement was made out to this install. */
    public function isNamedBy(Entitlement $entitlement): bool
    {
        return $entitlement->subject === $this->subject
            && $entitlement->deploymentId === $this->deploymentId
            && $this->trackingDomain !== ''
            && $entitlement->trackingDomain === $this->trackingDomain;
    }

    private static function setting(string $name): string
    {
        $value = defined($name) ? constant($name) : getenv($name);
        if ($value === false || $value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new \UnexpectedValueException($name . ' is set, and is not text.');
        }

        return trim($value);
    }
}
