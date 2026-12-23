<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** my.tracking202.com, as the licence renewal asks it. Never throws: whatever goes wrong is no answer. */
interface LicencePortal
{
    public function issue(#[\SensitiveParameter] string $key, string $installId, string $trackingDomain, string $version): PortalAnswer;

    public function documents(): PortalAnswer;
}
