<?php

declare(strict_types=1);

namespace Prosper202\Http;

/**
 * The client's IP address, as every click endpoint, pixel, page, rate limit
 * and audit row takes it: the one place in the served tree that reads a
 * forwarding header (ForwardedIpHeaderReadTest refuses a read anywhere else).
 *
 * Identity is what the client cannot choose (CLAUDE.md #16):
 *
 *  1. The connecting peer, REMOTE_ADDR, validated. When it is not one of
 *     the proxies P202_TRUSTED_PROXIES names (TrustedProxies; Cloudflare's
 *     ranges when unset) it is the client, and every forwarding header is
 *     ignored: it is the client's own claim.
 *  2. From a listed proxy, one header is read: the one the listed proxies
 *     write the client's address into, which P202_CLIENT_ADDRESS_HEADER
 *     names (ClientAddressHeader; X-Forwarded-For when unset). Every other
 *     forwarding header is one the proxy passes through as the client sent
 *     it, and is never read.
 *  3. That header is a chain of hops (`client, proxy1`; a hop may carry a
 *     port; RFC 7239 Forwarded's `for=` nodes when Forwarded is named, read
 *     element by element from the right, ForwardedHeader::lastElements()).
 *     It is walked from its right end, the hop the listed proxy appended,
 *     past every hop that is itself a listed proxy, at most MAX_HOPS hops;
 *     the first one that is not is the client. What a client sends lands to
 *     the left of that hop and is never reached, however many hops it adds
 *     or how malformed they are.
 *  4. A hop on the way that names no address (`unknown`, an obfuscated
 *     `for=_hidden`, garbage) stops the walk at the listed proxy that passed
 *     it on, which then stands for the client: an address nobody chose,
 *     never a guess past it.
 *  5. Every hop walked is listed: the leftmost walked, one of the proxies.
 *  6. Nothing usable at all (a CLI run has no REMOTE_ADDR): ''.
 *
 * So, with the client's own address not a listed proxy, the answer is the
 * hop the proxy appended or a listed proxy's address, and what the client
 * adds to the request changes neither (documentation/invariants/auth.md,
 * AUTH-13 to AUTH-15). Naming a header the proxies do not write breaks that:
 * the client writes it (AUTH-14; Settings warns, ListedProxyHeaderSighting).
 *
 * The forwarding headers the setting does not name still mark a request
 * that came through a proxy (knownClient(), UnlistedProxySighting).
 */
final class VisitorIp
{
    /** Headers a proxy (or a client claiming to be one) names a client address in. */
    public const FORWARDING_HEADERS = [
        'HTTP_X_FORWARDED_FOR',
        'HTTP_FORWARDED',
        'HTTP_CF_CONNECTING_IP',
        'HTTP_X_CLUSTER_CLIENT_IP',
        'HTTP_X_SUCURI_CLIENTIP',
        'HTTP_X_REAL_IP',
        'HTTP_CLIENT_IP',
        'HTTP_TRUE_CLIENT_IP',
        'HTTP_X_FORWARDED',
        'HTTP_FORWARDED_FOR',
    ];

    /** The headers P202_CLIENT_ADDRESS_HEADER may name (ClientAddressHeader). */
    public const ADDRESS_HEADERS = [
        'HTTP_X_FORWARDED_FOR',
        'HTTP_FORWARDED',
        'HTTP_CF_CONNECTING_IP',
        'HTTP_TRUE_CLIENT_IP',
        'HTTP_X_REAL_IP',
        'HTTP_X_CLUSTER_CLIENT_IP',
        'HTTP_X_SUCURI_CLIENTIP',
        'HTTP_CLIENT_IP',
    ];

    /** The header read when P202_CLIENT_ADDRESS_HEADER is unset. */
    public const DEFAULT_ADDRESS_HEADER = 'HTTP_X_FORWARDED_FOR';

    /** The RFC 7239 header, whose elements carry `for=` and `proto=`. */
    public const RFC7239_HEADER = 'HTTP_FORWARDED';

    /** Hops walked from the right at most; the hops to their left are never read. */
    public const MAX_HOPS = 20;

    private function __construct()
    {
    }

    /**
     * The client's address, or '' when the request carries none.
     *
     * @param array<string, mixed> $server normally $_SERVER
     * @param ?TrustedProxies $trusted the environment's setting when not given
     * @param ?ClientAddressHeader $header the environment's setting when not given
     */
    public static function fromServer(array $server, ?TrustedProxies $trusted = null, ?ClientAddressHeader $header = null): string
    {
        return self::resolve(
            $server,
            $trusted ?? TrustedProxies::fromEnvironment(),
            $header ?? ClientAddressHeader::fromEnvironment()
        )['address'];
    }

    /**
     * Whether the Forwarded element of the client fromServer() names says
     * `proto=https`: the scheme the browser used to reach the first proxy.
     * False unless Forwarded is the header P202_CLIENT_ADDRESS_HEADER names
     * (any other proxy passes a client's Forwarded through), from an
     * unlisted peer, and when the walk stopped at a hop it could not read.
     * p202_request_is_https() asks it.
     *
     * @param array<string, mixed> $server normally $_SERVER
     */
    public static function forwardedProtoIsHttps(
        array $server,
        ?TrustedProxies $trusted = null,
        ?ClientAddressHeader $header = null,
    ): bool {
        return self::resolve(
            $server,
            $trusted ?? TrustedProxies::fromEnvironment(),
            $header ?? ClientAddressHeader::fromEnvironment()
        )['proto'] === 'https';
    }

    /**
     * fromServer(), or '' when the peer is no listed proxy but the request
     * carries a forwarding header: it may have come through a proxy this
     * install was not told about, whose address would stand in for the
     * client's. For an answer that is better unknown than wrong (the sign-in
     * location that holds analytics for an EU account).
     *
     * @param array<string, mixed> $server normally $_SERVER
     * @param ?TrustedProxies $trusted the environment's setting when not given
     */
    public static function knownClient(array $server, ?TrustedProxies $trusted = null, ?ClientAddressHeader $header = null): string
    {
        $trusted ??= TrustedProxies::fromEnvironment();
        if (self::unlistedPeerForwarding($server, $trusted) !== null) {
            return '';
        }

        return self::fromServer($server, $trusted, $header);
    }

    /**
     * The peer and the forwarding headers it sent when it is no listed
     * proxy, or null: the sighting UnlistedProxySighting records. Header
     * names only, from FORWARDING_HEADERS, never their values.
     *
     * @param array<string, mixed> $server normally $_SERVER
     * @return array{peer: string, headers: list<string>}|null
     */
    public static function unlistedPeerForwarding(array $server, ?TrustedProxies $trusted = null): ?array
    {
        $trusted ??= TrustedProxies::fromEnvironment();
        $peer = self::address(self::scalar($server['REMOTE_ADDR'] ?? null));
        if ($peer === '' || $trusted->trusts($peer)) {
            return null;
        }
        $headers = [];
        foreach (self::FORWARDING_HEADERS as $key) {
            if (self::scalar($server[$key] ?? null) !== '') {
                $headers[] = $key;
            }
        }

        return $headers === [] ? null : ['peer' => $peer, 'headers' => $headers];
    }

    /**
     * The peer and the forwarding headers it sent when it is a listed proxy
     * whose request lacks the header P202_CLIENT_ADDRESS_HEADER names but
     * carries another, or null: the sighting ListedProxyHeaderSighting
     * records. Such a proxy writes the client's address somewhere else, and
     * the header named is then the client's to write. Header names only.
     *
     * @param array<string, mixed> $server normally $_SERVER
     * @return array{peer: string, headers: list<string>}|null
     */
    public static function listedPeerWithoutHeader(
        array $server,
        ?TrustedProxies $trusted = null,
        ?ClientAddressHeader $header = null,
    ): ?array {
        $trusted ??= TrustedProxies::fromEnvironment();
        $header ??= ClientAddressHeader::fromEnvironment();
        $peer = self::address(self::scalar($server['REMOTE_ADDR'] ?? null));
        $key = $header->serverKey();
        if ($peer === '' || $key === null || !$trusted->trusts($peer) || self::scalar($server[$key] ?? null) !== '') {
            return null;
        }
        $headers = [];
        foreach (self::FORWARDING_HEADERS as $other) {
            if (self::scalar($server[$other] ?? null) !== '') {
                $headers[] = $other;
            }
        }

        return $headers === [] ? null : ['peer' => $peer, 'headers' => $headers];
    }

    /** HTTP_X_FORWARDED_FOR as X-Forwarded-For, HTTP_CF_CONNECTING_IP as CF-Connecting-IP. */
    public static function headerName(string $key): string
    {
        $words = explode('_', strtolower(substr($key, 5)));

        return implode('-', array_map(
            static fn (string $w): string => in_array($w, ['ip', 'cf'], true) ? strtoupper($w) : ucfirst($w),
            $words
        ));
    }

    /**
     * The X-Forwarded-For header exactly as the client sent it, for a
     * diagnostic log line that wants to show what arrived. Never a stored
     * value or a decision: that is fromServer().
     *
     * @param array<string, mixed> $server normally $_SERVER
     */
    public static function forwardedForAsSent(array $server): string
    {
        $value = $server['HTTP_X_FORWARDED_FOR'] ?? null;

        return is_string($value) || is_int($value) ? (string) $value : '';
    }

    /**
     * @param array<string, mixed> $server
     * @return array{address: string, proto: ?string}
     */
    private static function resolve(array $server, TrustedProxies $trusted, ClientAddressHeader $header): array
    {
        $peer = self::address(self::scalar($server['REMOTE_ADDR'] ?? null));
        $key = $header->serverKey();
        if ($peer === '' || $key === null || !$trusted->trusts($peer)) {
            return ['address' => $peer, 'proto' => null];
        }
        $text = self::scalar($server[$key] ?? null);
        if ($text === '') {
            return ['address' => $peer, 'proto' => null];
        }

        return self::walk($peer, $header->isForwarded() ? self::forwardedHops($text) : self::listHops($text), $trusted);
    }

    /**
     * Walks $hops, the rightmost first (see the class comment, 3 to 5).
     *
     * @param list<array{address: string, proto: ?string}> $hops
     * @return array{address: string, proto: ?string}
     */
    private static function walk(string $peer, array $hops, TrustedProxies $trusted): array
    {
        $client = ['address' => $peer, 'proto' => null];
        foreach ($hops as $hop) {
            if ($hop['address'] === '') {
                return ['address' => $client['address'], 'proto' => null];
            }
            $client = $hop;
            if (!$trusted->trusts($hop['address'])) {
                return $hop;
            }
        }

        return $client;
    }

    /**
     * The last MAX_HOPS hops of a comma list, the rightmost first.
     *
     * @return list<array{address: string, proto: null}>
     */
    private static function listHops(string $value): array
    {
        $hops = [];
        $parts = explode(',', $value);
        for ($i = count($parts) - 1; $i >= 0 && count($hops) < self::MAX_HOPS; $i--) {
            $hop = trim($parts[$i]);
            if ($hop !== '') {
                $hops[] = ['address' => self::address(self::withoutPort($hop)), 'proto' => null];
            }
        }

        return $hops;
    }

    /**
     * The last MAX_HOPS elements of a Forwarded header, the rightmost first;
     * one that does not read names no address.
     *
     * @return list<array{address: string, proto: ?string}>
     */
    private static function forwardedHops(string $value): array
    {
        $hops = [];
        foreach (ForwardedHeader::lastElements($value, self::MAX_HOPS) as $pairs) {
            if ($pairs === null) {
                $hops[] = ['address' => '', 'proto' => null];
                continue;
            }
            $proto = isset($pairs['proto']) ? strtolower($pairs['proto']) : null;
            $hops[] = ['address' => ForwardedHeader::nodeAddress($pairs['for'] ?? ''), 'proto' => $proto];
        }

        return $hops;
    }

    /** `198.51.100.7:8080` and `[2001:db8::1]:443` without the port; anything else as it is. */
    private static function withoutPort(string $hop): string
    {
        if (preg_match('/^\[([0-9A-Fa-f:.]+)\](?::[0-9]{1,5})?$/D', $hop, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/^([0-9.]+):[0-9]{1,5}$/D', $hop, $m) === 1) {
            return $m[1];
        }

        return $hop;
    }

    private static function address(string $value): string
    {
        if ($value === '' || filter_var($value, FILTER_VALIDATE_IP) === false) {
            return '';
        }
        $packed = inet_pton($value);
        $canonical = $packed === false ? false : inet_ntop($packed);

        return $canonical === false ? $value : $canonical;
    }

    private static function scalar(mixed $value): string
    {
        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }
}
