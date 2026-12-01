<?php

declare(strict_types=1);

namespace Prosper202\Http;

/**
 * The last listed proxy (P202_TRUSTED_PROXIES) whose requests lack the
 * header P202_CLIENT_ADDRESS_HEADER names while carrying another forwarding
 * header, for the warning on Account › Settings and the signed-in health
 * check (documentation/invariants/auth.md, AUTH-14). Such a proxy writes the
 * client's address into another header and passes the named one through as
 * the client sent it, so a visitor who writes it chooses the address
 * recorded, and one who does not is recorded at the proxy's.
 *
 * Kept as UnlistedProxySighting keeps its peer: a file in the install's
 * 202-config/temp/, written at most once every RECORD_EVERY_SECONDS, with
 * the peer (masked when public), the header names (never their values) and
 * in how many windows it was seen. A visitor may strip the header on one
 * request, so the warning waits for MIN_WINDOWS windows of the same peer; a
 * request of that peer that carries the header removes the sighting.
 */
final class ListedProxyHeaderSighting
{
    public const FILE = '202-config/temp/listed-proxy-header.json';

    public const RECORD_EVERY_SECONDS = UnlistedProxySighting::RECORD_EVERY_SECONDS;

    public const MIN_WINDOWS = UnlistedProxySighting::MIN_WINDOWS;

    public const RECENT_SECONDS = UnlistedProxySighting::RECENT_SECONDS;

    private const MAX_BYTES = 2048;

    public static function path(string $root): string
    {
        return rtrim($root, '/') . '/' . self::FILE;
    }

    /**
     * Notes this request when a listed proxy sent it without the header
     * named. Never throws; a sighting that cannot be written is dropped.
     *
     * @param array<string, mixed> $server normally $_SERVER
     */
    public static function record(
        string $root,
        array $server,
        ?TrustedProxies $trusted = null,
        ?ClientAddressHeader $header = null,
        ?int $now = null,
    ): void {
        try {
            $trusted ??= TrustedProxies::fromEnvironment();
            $header ??= ClientAddressHeader::fromEnvironment();
            $now ??= time();
            $path = self::path($root);
            $seen = VisitorIp::listedPeerWithoutHeader($server, $trusted, $header);
            if ($seen === null) {
                self::clearOnceSent($root, $server, $trusted, $header);

                return;
            }
            clearstatcache(true, $path);
            $at = @filemtime($path);
            if ($at !== false && $now - $at >= 0 && $now - $at < self::RECORD_EVERY_SECONDS) {
                return;
            }
            $peer = self::kept($seen['peer']);
            $before = self::read($root);
            $same = $before !== null && $before['peer'] === $peer;
            $body = json_encode([
                'peer' => $peer,
                'masked' => self::isPublic($seen['peer']),
                'headers' => $seen['headers'],
                'first_at' => $same ? $before['first_at'] : $now,
                'last_at' => $now,
                'windows' => $same ? $before['windows'] + 1 : 1,
            ]);
            if ($body === false) {
                return;
            }
            $temp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($temp, $body) !== strlen($body) || !@rename($temp, $path)) {
                @unlink($temp);
            }
        } catch (\Throwable $e) {
            error_log('Prosper202: the listed-proxy header sighting was not recorded: ' . $e->getMessage());
        }
    }

    private static function kept(string $peer): string
    {
        return self::isPublic($peer) ? StoredVisitorIp::mask($peer) : $peer;
    }

    private static function isPublic(string $peer): bool
    {
        return filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * Removes the sighting when this request's peer is the listed proxy it
     * names and carries the header. Costs a stat for such a request only.
     *
     * @param array<string, mixed> $server
     */
    private static function clearOnceSent(string $root, array $server, TrustedProxies $trusted, ClientAddressHeader $header): void
    {
        $key = $header->serverKey();
        $remote = $server['REMOTE_ADDR'] ?? null;
        $sent = $key !== null && is_string($server[$key] ?? null) && trim($server[$key]) !== '';
        $packed = is_string($remote) && filter_var(trim($remote), FILTER_VALIDATE_IP) !== false ? inet_pton(trim($remote)) : false;
        $peer = $packed === false ? false : inet_ntop($packed);
        if (!$sent || $peer === false || !$trusted->trusts($peer) || !is_file(self::path($root))) {
            return;
        }
        $before = self::read($root);
        if ($before !== null && $before['peer'] === self::kept($peer)) {
            @unlink(self::path($root));
        }
    }

    /**
     * @return array{peer: string, masked: bool, headers: list<string>, first_at: int, last_at: int, windows: int}|null
     */
    public static function read(string $root): ?array
    {
        $path = self::path($root);
        if (!is_file($path)) {
            return null;
        }
        $text = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (!is_string($text) || strlen($text) > self::MAX_BYTES) {
            return null;
        }
        $data = json_decode($text, true);
        if (!is_array($data)
            || !is_string($data['peer'] ?? null) || filter_var($data['peer'], FILTER_VALIDATE_IP) === false
            || !is_bool($data['masked'] ?? null)
            || !is_array($data['headers'] ?? null) || !is_int($data['first_at'] ?? null)
            || !is_int($data['last_at'] ?? null) || !is_int($data['windows'] ?? null) || $data['windows'] < 1) {
            return null;
        }

        return [
            'peer' => $data['peer'],
            'masked' => $data['masked'],
            'headers' => array_values(array_filter(
                $data['headers'],
                static fn (mixed $h): bool => is_string($h) && in_array($h, VisitorIp::FORWARDING_HEADERS, true)
            )),
            'first_at' => $data['first_at'],
            'last_at' => $data['last_at'],
            'windows' => $data['windows'],
        ];
    }

    /**
     * The sentence Settings and the signed-in health check show, or null.
     *
     * @param array{peer: string, masked: bool, headers: list<string>, first_at: int, last_at: int, windows: int}|null $sighting
     */
    public static function warning(
        ?array $sighting,
        ?TrustedProxies $trusted = null,
        ?ClientAddressHeader $header = null,
        ?int $now = null,
    ): ?string {
        $now ??= time();
        $trusted ??= TrustedProxies::fromEnvironment();
        $header ??= ClientAddressHeader::fromEnvironment();
        $key = $header->serverKey();
        if ($sighting === null || $key === null || $sighting['windows'] < self::MIN_WINDOWS
            || $now - $sighting['last_at'] > self::RECENT_SECONDS || !$trusted->trusts($sighting['peer'])
            || in_array($key, $sighting['headers'], true)) {
            return null;
        }
        $others = array_map(VisitorIp::headerName(...), $sighting['headers']);
        $where = $sighting['masked']
            ? 'an address in ' . $sighting['peer'] . (str_contains($sighting['peer'], ':') ? '/48' : '/24')
            : $sighting['peer'];

        return sprintf(
            'Requests from the trusted proxy at %s arrive without %s, the header P202_CLIENT_ADDRESS_HEADER names,'
                . ' but with %s (since %s, the last at %s UTC). A proxy that does not write %s passes on whatever a'
                . ' visitor puts there, so a visitor can choose the address recorded. Set P202_CLIENT_ADDRESS_HEADER'
                . ' in the web server\'s environment to the header your proxy writes the visitor\'s address into.',
            $where,
            VisitorIp::headerName($key),
            $others === [] ? 'other forwarding headers' : implode(', ', $others),
            gmdate('Y-m-d H:i', $sighting['first_at']),
            gmdate('Y-m-d H:i', $sighting['last_at']),
            VisitorIp::headerName($key)
        );
    }
}
