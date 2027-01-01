<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Http\StoredVisitorIp;

/**
 * How much of the visitor's address a destination sends: the `ip_address`
 * setting, one of every destination's own (DestinationStore::COMMON_SETTINGS).
 * `full` sends it as stored (the default, and how a destination saved
 * before the setting existed reads), `truncated` sends its network only (an
 * IPv4 address's /24, an IPv6 one's /48, StoredVisitorIp::mask()), `none`
 * sends no address. A network is no visitor's address, so it never stands
 * in for an identifier a platform requires (LinkedIn's email-or-IP rule:
 * ConversionFacts::$ipIsNetworkOnly). An address the click stored masked is
 * never sent (DestinationQueue::visitorAddress()): this setting cuts only
 * an address that was stored whole.
 */
final class VisitorIp
{
    public const FULL = 'full';
    public const TRUNCATED = 'truncated';
    public const NONE = 'none';
    public const VALUES = [self::FULL, self::TRUNCATED, self::NONE];

    private function __construct()
    {
    }

    /**
     * The destination's setting. An absent one is `full`; one that cannot be
     * read sends no address (CLAUDE.md #11).
     *
     * @param array<string, mixed> $settings
     */
    public static function setting(array $settings): string
    {
        if (!array_key_exists('ip_address', $settings)) {
            return self::FULL;
        }
        $value = $settings['ip_address'];

        return is_string($value) && in_array($value, self::VALUES, true) ? $value : self::NONE;
    }

    /** $address as the setting lets it go; null for none. */
    public static function apply(?string $address, string $setting): ?string
    {
        if ($address === null || $address === '') {
            return null;
        }

        return match ($setting) {
            self::FULL => $address,
            self::TRUNCATED => StoredVisitorIp::mask($address) ?: null,
            default => null,
        };
    }
}
