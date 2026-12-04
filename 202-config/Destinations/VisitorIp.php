<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

/**
 * Whether a destination sends the visitor's address: the `ip_address`
 * setting, one of every destination's own (DestinationStore::COMMON_SETTINGS).
 * `full` sends it as stored (the default, and how a destination saved
 * before the setting existed reads), `none` sends no address. There is no
 * network-only choice: every platform's field for it (Meta's
 * client_ip_address, TikTok's ip, LinkedIn's PLAINTEXT_IP_ADDRESS, OpenAI's
 * ip_address) is read as the visitor's own address, so a /24 or /48 sent
 * there names another visitor, and LinkedIn would take it as the identifier
 * an event must carry. An address the click stored masked is never sent
 * (DestinationQueue::visitorAddress()) for the same reason.
 */
final class VisitorIp
{
    public const FULL = 'full';
    public const NONE = 'none';
    public const VALUES = [self::FULL, self::NONE];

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

        return $setting === self::FULL ? $address : null;
    }
}
