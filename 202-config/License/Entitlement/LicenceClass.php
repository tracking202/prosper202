<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/** What a licence token may be for. */
enum LicenceClass: string
{
    case ClickServer = 'clickserver';
    case ClickServerPro = 'clickserver_pro';
    case Customer = 'customer';
    case Agency = 'agency';

    /**
     * Whether the class includes the Pro-only features: the one place that
     * decides it. The two partner classes are licensed and not Pro until the
     * owner says otherwise; saying so is adding them here.
     */
    public function isPro(): bool
    {
        return match ($this) {
            self::ClickServerPro => true,
            self::ClickServer, self::Customer, self::Agency => false,
        };
    }

    /** Whether the class is a partner tenant's, rather than an install's own. */
    public function isTenants(): bool
    {
        return $this === self::Customer || $this === self::Agency;
    }

    public function label(): string
    {
        return match ($this) {
            self::ClickServer => 'ClickServer (free)',
            self::ClickServerPro => 'ClickServer Pro',
            self::Customer => 'Partner customer',
            self::Agency => 'Partner agency',
        };
    }
}
