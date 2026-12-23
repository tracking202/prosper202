<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/**
 * Whoever issues this install's licence, as the renewal asks: my.tracking202.com,
 * or for a partner's tenant the partner's own service, $issuer being its
 * origin. Never throws: whatever goes wrong is no answer.
 */
interface LicencePortal
{
    /** @param bool $reissue ask for a licence issued later than the held one, which a clock that ran ahead ended */
    public function issue(
        #[\SensitiveParameter] string $key,
        string $installId,
        string $trackingDomain,
        string $version,
        bool $reissue = false,
    ): PortalAnswer;

    /** The licence after $entitlement, the one a partner's tenant holds, which is all that is sent. */
    public function renew(string $issuer, #[\SensitiveParameter] string $entitlement): PortalAnswer;

    /** The key document and the withdrawn list alone; null for my.tracking202.com's. */
    public function documents(?string $issuer = null): PortalAnswer;
}
