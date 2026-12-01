<?php

declare(strict_types=1);

namespace Prosper202\Http;

/**
 * An IP address in the one form the app keeps and compares
 * (invariants/click.md CLICK-22): inet_ntop()'s text, with an IPv4-mapped
 * IPv6 address (`::ffff:198.51.100.9`, how a dual-stack listener reports an
 * IPv4 peer) read as the IPv4 address it is. VisitorIp gives every consumer
 * this form, so the click path, the address test, the privacy mask (which
 * masked a mapped address to `::`, one address for every IPv4 visitor) and
 * the filters see one address.
 *
 * Rows stored before 1.9.81 can hold the mapped form; a comparison with a
 * stored address asks both (forms()).
 */
final class IpAddressText
{
    private const MAPPED = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    private function __construct()
    {
    }

    /** The address's one form, or '' when $address is no IP address. */
    public static function canonical(string $address): string
    {
        if ($address === '' || filter_var($address, FILTER_VALIDATE_IP) === false) {
            return '';
        }
        $packed = inet_pton($address);
        if ($packed === false) {
            return '';
        }
        $text = inet_ntop(self::unmapped($packed));

        return $text === false ? '' : $text;
    }

    /** Packed bytes, an IPv4-mapped IPv6 address as its four IPv4 bytes. */
    public static function unmapped(string $packed): string
    {
        return strlen($packed) === 16 && str_starts_with($packed, self::MAPPED) ? substr($packed, 12) : $packed;
    }

    /**
     * Every form a stored row can hold the address in: canonical(), and for
     * an IPv4 address its mapped form too. Empty for no address.
     *
     * @return list<string>
     */
    public static function forms(string $address): array
    {
        $canonical = self::canonical($address);
        if ($canonical === '') {
            return [];
        }
        $packed = (string) inet_pton($canonical);

        return strlen($packed) === 4 ? [$canonical, (string) inet_ntop(self::MAPPED . $packed)] : [$canonical];
    }
}
