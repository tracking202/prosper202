<?php

declare(strict_types=1);

namespace Prosper202\Http;

/**
 * Whether an address is public: the one answer to it in served code
 * (PublicAddressIsOneFunctionTest refuses filter_var()'s range flags
 * elsewhere). The ranges are named here rather than taken from
 * FILTER_FLAG_NO_PRIV_RANGE / FILTER_FLAG_NO_RES_RANGE, whose IPv6 list was
 * rewritten in PHP 8.3.16: before it, documentation and ORCHID addresses
 * were refused and IPv4-mapped ones passed whatever they mapped; after it,
 * the reverse. Here the union of both lists is refused, with the special
 * ranges no visitor or peer holds, and an IPv4-mapped address is judged as
 * the IPv4 address it carries, as the click path reads it
 * (AddressRange::packedForMatch()).
 */
final class PublicAddress
{
    /** [network, prefix bits] that are not public. */
    private const NOT_PUBLIC = [
        // IPv4: this network, private, shared (carrier-grade NAT), loopback, link-local,
        // IETF protocol assignments, benchmarking, multicast, reserved and broadcast.
        ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16], ['172.16.0.0', 12],
        ['192.0.0.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15], ['224.0.0.0', 4], ['240.0.0.0', 4],
        // IPv6: unspecified, loopback, unique-local, link-local, multicast.
        ['::', 128], ['::1', 128], ['fc00::', 7], ['fe80::', 10], ['ff00::', 8],
        // IPv6 forms that carry an IPv4 address: NAT64, 6to4, Teredo.
        ['64:ff9b::', 96], ['64:ff9b:1::', 48], ['2002::', 16], ['2001::', 32],
        // Documentation, ORCHID, and the old list's 3ff3::/16 and 5f::/16.
        ['2001:db8::', 32], ['2001:10::', 28], ['3ff3::', 16], ['5f::', 16],
    ];

    /**
     * The address when it is public, else null (not an address, or in a
     * range above). An IPv4-mapped address answers as its IPv4 spelling;
     * any other as given.
     */
    public static function of(string $address): ?string
    {
        if ($address === '' || filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = inet_pton($address);
        if ($packed === false) {
            return null;
        }
        $mapped = strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff";
        if ($mapped) {
            $packed = substr($packed, 12);
        }
        foreach (self::NOT_PUBLIC as [$network, $bits]) {
            $base = (string) inet_pton($network);
            if (strlen($base) === strlen($packed) && self::inPrefix($packed, $base, $bits)) {
                return null;
            }
        }

        return $mapped ? (string) inet_ntop($packed) : $address;
    }

    public static function is(string $address): bool
    {
        return self::of($address) !== null;
    }

    private static function inPrefix(string $packed, string $base, int $bits): bool
    {
        $whole = intdiv($bits, 8);
        if (substr($packed, 0, $whole) !== substr($base, 0, $whole)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$whole]) & $mask) === (ord($base[$whole]) & $mask);
    }
}
