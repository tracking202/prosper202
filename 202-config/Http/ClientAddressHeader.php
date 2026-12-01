<?php

declare(strict_types=1);

namespace Prosper202\Http;

/**
 * Which header the proxies P202_TRUSTED_PROXIES lists write the client's
 * address into: the P202_CLIENT_ADDRESS_HEADER environment variable, a header
 * name (case and `-`/`_` do not matter) from VisitorIp::ADDRESS_HEADERS.
 * VisitorIp reads that header alone, walked from the right, and never one
 * the proxy does not write: a header the proxy passes through untouched is
 * the client's to write (documentation/invariants/auth.md, AUTH-14, AUTH-15).
 *
 *  - Unset or empty: X-Forwarded-For, which Cloudflare (the default trust)
 *    and most proxies and load balancers append the address they were
 *    reached from to. RFC 7239 Forwarded, CF-Connecting-IP, X-Real-IP and
 *    the rest are read only when named here.
 *  - A name that is not one of VisitorIp::ADDRESS_HEADERS: no header is
 *    read, so every visitor through a listed proxy is recorded at the
 *    proxy's address, an address nobody chose (CLAUDE.md #11); the error log
 *    says why, at most once an hour, and Settings shows it.
 *
 * An environment variable beside P202_TRUSTED_PROXIES, for its reason: the
 * session cookie's Secure flag is decided in connect.php before
 * 202-config.php or the database is read (a `proto=https` in a Forwarded
 * header counts only when Forwarded is the header named here), and the
 * setup wizard runs with neither, so a stored or 202-config.php setting
 * would be unseen by the first reader (CLAUDE.md #3). Settings shows it.
 */
final class ClientAddressHeader
{
    public const ENV = 'P202_CLIENT_ADDRESS_HEADER';

    /** @var array<string, self> parsed settings by their raw text */
    private static array $parsed = [];

    private function __construct(private readonly ?string $serverKey, private readonly ?string $error)
    {
    }

    /** The header an unset setting names. */
    public static function standard(): self
    {
        return new self(VisitorIp::DEFAULT_ADDRESS_HEADER, null);
    }

    /**
     * @param ?string $stateDir where the hourly log mark is kept: this
     *        install's 202-config/temp/ when not given
     */
    public static function fromEnvironment(?string $stateDir = null): self
    {
        $raw = getenv(self::ENV);
        $raw = is_string($raw) ? $raw : '';
        if (!isset(self::$parsed[$raw])) {
            $header = self::parse($raw);
            if ($header->error !== null) {
                TrustedProxies::logAtMostHourly($header->error, self::ENV . '=' . $raw, $stateDir ?? dirname(__DIR__) . '/temp');
            }
            self::$parsed[$raw] = $header;
        }

        return self::$parsed[$raw];
    }

    public static function parse(string $value): self
    {
        $value = trim($value);
        if ($value === '') {
            return self::standard();
        }
        $key = preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $value) === 1
            ? 'HTTP_' . strtoupper(str_replace('-', '_', $value))
            : null;
        if ($key === null || !in_array($key, VisitorIp::ADDRESS_HEADERS, true)) {
            return new self(null, self::ENV . ' "' . substr($value, 0, 64) . '" is not one of '
                . implode(', ', array_map(VisitorIp::headerName(...), VisitorIp::ADDRESS_HEADERS))
                . '; no header is read, and every visitor through a listed proxy is recorded at the proxy\'s'
                . ' address until it is fixed.');
        }

        return new self($key, null);
    }

    /** The $_SERVER key of the header, or null when the setting names none it may read. */
    public function serverKey(): ?string
    {
        return $this->serverKey;
    }

    public function isForwarded(): bool
    {
        return $this->serverKey === VisitorIp::RFC7239_HEADER;
    }

    /** Why the setting reads no header although it is set, or null. */
    public function error(): ?string
    {
        return $this->error;
    }

    /** What Settings shows: the header read, and whether it was set. */
    public static function summary(): string
    {
        $raw = getenv(self::ENV);
        $header = self::parse(is_string($raw) ? $raw : '');
        if ($header->error !== null) {
            return $header->error;
        }
        $name = VisitorIp::headerName((string) $header->serverKey);

        return !is_string($raw) || trim($raw) === ''
            ? self::ENV . ' is not set: ' . $name . ', walked from the right'
            : self::ENV . ' = ' . $name . ', walked from the right';
    }
}
