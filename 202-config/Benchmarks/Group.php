<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * The group a contributor is compared within, which the person picks; it is
 * never inferred. Both parts are required before any tool can be switched on.
 */
final class Group
{
    public const BUSINESS_TYPES = [
        'ecommerce' => 'Online store',
        'subscription_software' => 'Subscription software',
        'lead_generation' => 'Lead generation',
        'mobile_app' => 'Mobile app',
        'info_products' => 'Courses and digital products',
        'local_services' => 'Local services',
        'agency' => 'Agency running ads for clients',
        'other' => 'Something else',
    ];

    public const REGIONS = [
        'north_america' => 'North America',
        'europe' => 'Europe',
        'latin_america' => 'Latin America',
        'asia_pacific' => 'Asia Pacific',
        'middle_east_africa' => 'Middle East and Africa',
        'global' => 'Worldwide',
    ];

    private function __construct(public readonly string $businessType, public readonly string $region)
    {
    }

    /** @throws ValueRefused naming group.business_type or group.region */
    public static function of(mixed $businessType, mixed $region): self
    {
        if (!is_string($businessType) || !array_key_exists($businessType, self::BUSINESS_TYPES)) {
            throw new ValueRefused('group.business_type', 'must be one of ' . implode(', ', array_keys(self::BUSINESS_TYPES)));
        }
        if (!is_string($region) || !array_key_exists($region, self::REGIONS)) {
            throw new ValueRefused('group.region', 'must be one of ' . implode(', ', array_keys(self::REGIONS)));
        }

        return new self($businessType, $region);
    }

    /** @return array{business_type: string, region: string} */
    public function toArray(): array
    {
        return ['business_type' => $this->businessType, 'region' => $this->region];
    }
}
