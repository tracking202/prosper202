<?php

declare(strict_types=1);

namespace Prosper202\Click;

/**
 * One operator's published address list (AssistantSources), as networks an
 * address is tested against. A list that does not read is refused whole,
 * naming what did not read, never kept in part: a prefix dropped would read
 * that address as not the operator's, and a prefix read wider than written
 * would vouch for addresses the operator never named. A prefix wider than
 * /8 (IPv4) or /16 (IPv6) is refused too, since no operator publishes one
 * and 0.0.0.0/0 would vouch for everyone.
 */
final readonly class AssistantRangeList
{
    public const MAX_PREFIXES = 20000;
    public const MIN_IPV4_BITS = 8;
    public const MIN_IPV6_BITS = 16;

    /**
     * @param list<array{0: string, 1: int}> $networks packed network address, prefix length
     */
    private function __construct(
        private array $networks,
        public ?string $creationTime,
    ) {
    }

    /**
     * The list as an operator publishes it. $bareAddresses: an entry may be
     * one address with no length, read as that address only.
     *
     * @throws \UnexpectedValueException naming what did not read
     */
    public static function parse(string $json, bool $bareAddresses = false): self
    {
        try {
            $doc = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \UnexpectedValueException('the list is not JSON: ' . $e->getMessage());
        }
        if (!is_array($doc) || array_is_list($doc)) {
            throw new \UnexpectedValueException('the list is not a JSON object');
        }
        $creationTime = null;
        if (array_key_exists('creationTime', $doc)) {
            if (!is_string($doc['creationTime']) || strlen($doc['creationTime']) > 64) {
                throw new \UnexpectedValueException('creationTime is not a short string');
            }
            $creationTime = $doc['creationTime'];
        }
        if (!array_key_exists('prefixes', $doc) || !is_array($doc['prefixes']) || !array_is_list($doc['prefixes'])) {
            throw new \UnexpectedValueException('prefixes is missing or not a list');
        }
        $cidrs = [];
        foreach ($doc['prefixes'] as $i => $entry) {
            if (!is_array($entry) || array_is_list($entry)) {
                throw new \UnexpectedValueException("prefixes.$i is not an object");
            }
            $v4 = array_key_exists('ipv4Prefix', $entry);
            $v6 = array_key_exists('ipv6Prefix', $entry);
            if ($v4 === $v6) {
                throw new \UnexpectedValueException("prefixes.$i names neither or both of ipv4Prefix and ipv6Prefix");
            }
            $key = $v4 ? 'ipv4Prefix' : 'ipv6Prefix';
            if (!is_string($entry[$key])) {
                throw new \UnexpectedValueException("prefixes.$i.$key is not a string");
            }
            $text = $entry[$key];
            if ($bareAddresses && !str_contains($text, '/')) {
                $text .= $v4 ? '/32' : '/128';
            }
            $cidrs[] = [$text, $v4 ? 4 : 6, "prefixes.$i.$key"];
        }

        return self::build($cidrs, $creationTime);
    }

    /**
     * The list as AssistantRangeStore keeps it (prefixes()).
     *
     * @param list<string> $prefixes
     * @throws \UnexpectedValueException naming what did not read
     */
    public static function fromPrefixes(array $prefixes, ?string $creationTime): self
    {
        $cidrs = [];
        foreach ($prefixes as $i => $prefix) {
            if (!is_string($prefix)) {
                throw new \UnexpectedValueException("prefix $i is not a string");
            }
            $cidrs[] = [$prefix, str_contains($prefix, ':') ? 6 : 4, "prefix $i"];
        }

        return self::build($cidrs, $creationTime);
    }

    /** @return list<string> each network once, as address/length with the host bits cleared */
    public function prefixes(): array
    {
        return array_map(
            static fn (array $n): string => (string) inet_ntop($n[0]) . '/' . $n[1],
            $this->networks
        );
    }

    /** Whether $address (IPv4, IPv6, or IPv4-mapped IPv6) is in one of the networks. */
    public function contains(string $address): bool
    {
        $packed = self::packAddress($address);
        if ($packed === null) {
            return false;
        }
        foreach ($this->networks as [$network, $bits]) {
            if (strlen($network) === strlen($packed) && self::masked($packed, $bits) === $network) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every network a list may name that holds $address, as prefixes()
     * writes them; none for an address that does not read.
     *
     * @return list<string>
     */
    public static function networksHolding(string $address): array
    {
        $packed = self::packAddress($address);
        if ($packed === null) {
            return [];
        }
        $networks = [];
        $min = strlen($packed) === 4 ? self::MIN_IPV4_BITS : self::MIN_IPV6_BITS;
        for ($bits = strlen($packed) * 8; $bits >= $min; $bits--) {
            $networks[] = inet_ntop(self::masked($packed, $bits)) . '/' . $bits;
        }

        return $networks;
    }

    /**
     * @param list<array{0: string, 1: int, 2: string}> $cidrs text, family, where it was read
     */
    private static function build(array $cidrs, ?string $creationTime): self
    {
        if ($cidrs === []) {
            throw new \UnexpectedValueException('the list names no prefix');
        }
        if (count($cidrs) > self::MAX_PREFIXES) {
            throw new \UnexpectedValueException('the list names ' . count($cidrs) . ' prefixes, more than '
                . self::MAX_PREFIXES);
        }
        $networks = [];
        foreach ($cidrs as [$text, $family, $where]) {
            $network = self::network($text, $family, $where);
            $networks[$network[0] . '/' . $network[1]] = $network;
        }

        return new self(array_values($networks), $creationTime);
    }

    /** @return array{0: string, 1: int} */
    private static function network(string $text, int $family, string $where): array
    {
        if (preg_match('~\A([0-9A-Fa-f:.]{2,45})/([0-9]{1,3})\z~', $text, $m) !== 1) {
            throw new \UnexpectedValueException("$where is not an address/length prefix");
        }
        $flag = $family === 4 ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;
        $packed = filter_var($m[1], FILTER_VALIDATE_IP, $flag) === false ? false : inet_pton($m[1]);
        if (!is_string($packed)) {
            throw new \UnexpectedValueException("$where is not an IPv$family address");
        }
        $bits = (int) $m[2];
        $min = $family === 4 ? self::MIN_IPV4_BITS : self::MIN_IPV6_BITS;
        $max = strlen($packed) * 8;
        if ($bits < $min || $bits > $max) {
            throw new \UnexpectedValueException("$where has a length outside /$min to /$max");
        }

        return [self::masked($packed, $bits), $bits];
    }

    /** The address packed, an IPv4-mapped IPv6 address as its IPv4 address, or null when it does not read. */
    private static function packAddress(string $address): ?string
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = inet_pton($address);
        if (!is_string($packed)) {
            return null;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return substr($packed, 12);
        }

        return $packed;
    }

    private static function masked(string $packed, int $bits): string
    {
        $out = '';
        $length = strlen($packed);
        for ($i = 0; $i < $length; $i++) {
            $keep = max(0, min(8, $bits - $i * 8));
            $out .= chr(ord($packed[$i]) & ((0xFF << (8 - $keep)) & 0xFF));
        }

        return $out;
    }
}
