<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Prosper202\Http\ClientAddressHeader;
use Prosper202\Http\TrustedProxies;
use Prosper202\Http\VisitorIp;
use Tests\Support\Property;

/**
 * The address VisitorIp answers is never one the client wrote, and nothing
 * the client adds to the request changes it (documentation/invariants/auth.md,
 * AUTH-13, AUTH-14 and AUTH-15).
 *
 * A listed proxy writes the address it was reached from into the header
 * P202_CLIENT_ADDRESS_HEADER names: X-Forwarded-For and Forwarded by
 * appending to what the client sent, a single-value header such as
 * CF-Connecting-IP by overwriting it. Every other header reaches the server
 * as the client sent it. The client's own address is no listed proxy (one
 * that is would be a proxy by the operator's word). Then, for every
 * client-written prefix of the header from the sets below (every chain of up
 * to three hops from seven, and chains of 25 and 60 hops; every Forwarded
 * list of up to two elements from eight, malformed ones among them, and one
 * longer than ForwardedHeader::MAX_BYTES), with none, each and all of the
 * other forwarding headers, behind 0, 1 and MAX_HOPS - 1 listed proxies: the
 * answer is the client's address, exactly as with nothing added.
 */
final class VisitorIpClientCannotChooseTest extends TestCase
{
    private const PEER = '10.0.0.1';
    private const CLIENT = '203.0.113.9';

    /** What a client can write as one hop: addresses of its choosing, a listed proxy's, and noise. */
    private const WRITTEN_HOPS = [
        '198.51.100.1', '10.0.0.2', 'unknown', 'garbage', '198.51.100.1:80', '[2001:db8::1]:443', '"',
    ];

    private const WRITTEN_FORWARDED = [
        'for=198.51.100.1', 'garbage;;', 'for="unclosed', 'for="[2001:db8::7]";proto=https',
        'for=198.51.100.1, for=10.0.0.2', 'for=10.0.0.2', 'for=unknown', 'for="a\\"b\\\\", ,',
    ];

    /** @return iterable<list<string>> */
    private static function writtenChains(int $upTo): iterable
    {
        $level = [[]];
        yield [];
        for ($n = 1; $n <= $upTo; $n++) {
            $next = [];
            foreach ($level as $prefix) {
                foreach (self::WRITTEN_HOPS as $hop) {
                    $next[] = [...$prefix, $hop];
                    yield [...$prefix, $hop];
                }
            }
            $level = $next;
        }
        yield array_fill(0, 25, '10.0.0.2');
        yield array_fill(0, 60, '198.51.100.1');
    }

    /**
     * None, each, and all of the other forwarding headers a client can send.
     *
     * @return list<array<string, string>>
     */
    private static function otherHeaders(string $named): array
    {
        $sets = [[]];
        $all = [];
        foreach (VisitorIp::FORWARDING_HEADERS as $key) {
            if ($key === $named) {
                continue;
            }
            $value = $key === VisitorIp::RFC7239_HEADER ? 'for=198.51.100.1;proto=https' : '198.51.100.1';
            $sets[] = [$key => $value];
            $all[$key] = $value;
        }
        $sets[] = $all;

        return $sets;
    }

    /** @return list<list<string>> the listed proxies between the client and the peer */
    private static function proxyChains(): array
    {
        return [[], ['10.0.0.3'], array_fill(0, VisitorIp::MAX_HOPS - 1, '10.0.0.4')];
    }

    public function testBehindAProxyThatAppendsToXForwardedForWhatTheClientAddsChangesNothing(): void
    {
        $trusted = TrustedProxies::parse('10.0.0.0/8');
        $header = ClientAddressHeader::parse('X-Forwarded-For');
        $cases = static function (): iterable {
            foreach (self::writtenChains(3) as $written) {
                foreach (self::otherHeaders('HTTP_X_FORWARDED_FOR') as $others) {
                    foreach (self::proxyChains() as $proxies) {
                        yield [$written, $others, $proxies];
                    }
                }
            }
        };
        $count = Property::exhaust(
            'fromServer() is the address the listed proxy appended, whatever the client adds',
            $cases(),
            static function (array $case) use ($trusted, $header): void {
                [$written, $others, $proxies] = $case;
                $appended = implode(', ', [self::CLIENT, ...$proxies]);
                $sent = $written === [] ? $appended : implode(', ', $written) . ', ' . $appended;
                $server = ['REMOTE_ADDR' => self::PEER, 'HTTP_X_FORWARDED_FOR' => $sent] + $others;
                self::assertSame(self::CLIENT, VisitorIp::fromServer($server, $trusted, $header));
            }
        );
        self::assertSame((1 + 7 + 49 + 343 + 2) * (count(VisitorIp::FORWARDING_HEADERS) + 1) * 3, $count);
    }

    public function testBehindAProxyThatAppendsToForwardedWhatTheClientAddsChangesNothing(): void
    {
        $trusted = TrustedProxies::parse('10.0.0.0/8');
        $header = ClientAddressHeader::parse('Forwarded');
        $prefixes = static function (): iterable {
            yield null;
            foreach (self::WRITTEN_FORWARDED as $one) {
                yield $one;
                foreach (self::WRITTEN_FORWARDED as $two) {
                    yield $one . ', ' . $two;
                }
            }
            yield str_repeat('for=198.51.100.1, ', 300);
        };
        $cases = static function () use ($prefixes): iterable {
            foreach ($prefixes() as $written) {
                foreach (self::otherHeaders(VisitorIp::RFC7239_HEADER) as $others) {
                    foreach (self::proxyChains() as $proxies) {
                        yield [$written, $others, $proxies];
                    }
                }
            }
        };
        $count = Property::exhaust(
            'fromServer() is the node the listed proxy appended, whatever the client adds',
            $cases(),
            static function (array $case) use ($trusted, $header): void {
                [$written, $others, $proxies] = $case;
                $appended = implode(', ', array_map(static fn (string $a): string => "for=$a", [self::CLIENT, ...$proxies]));
                $server = [
                    'REMOTE_ADDR' => self::PEER,
                    'HTTP_FORWARDED' => ($written === null ? '' : $written . ', ') . $appended,
                ] + $others;
                self::assertSame(self::CLIENT, VisitorIp::fromServer($server, $trusted, $header));
            }
        );
        self::assertSame((1 + 8 + 64 + 1) * (count(VisitorIp::FORWARDING_HEADERS) + 1) * 3, $count);
    }

    public function testBehindAProxyThatSetsASingleValueHeaderWhatTheClientAddsChangesNothing(): void
    {
        $trusted = TrustedProxies::parse('10.0.0.0/8');
        foreach (['CF-Connecting-IP', 'X-Real-IP', 'True-Client-IP'] as $name) {
            $header = ClientAddressHeader::parse($name);
            $key = (string) $header->serverKey();
            $cases = static function () use ($key): iterable {
                foreach (self::writtenChains(2) as $writtenXff) {
                    foreach (self::otherHeaders($key) as $others) {
                        yield [$writtenXff, $others];
                    }
                }
            };
            Property::exhaust(
                "fromServer() is the $name the listed proxy set",
                $cases(),
                static function (array $case) use ($trusted, $header, $key): void {
                    [$writtenXff, $others] = $case;
                    $server = ['REMOTE_ADDR' => self::PEER, $key => self::CLIENT]
                        + ($writtenXff === [] ? [] : ['HTTP_X_FORWARDED_FOR' => implode(', ', $writtenXff)])
                        + $others;
                    self::assertSame(self::CLIENT, VisitorIp::fromServer($server, $trusted, $header));
                }
            );
        }
    }

    /**
     * AUTH-14's case: the header named is one the listed proxy does not write
     * (it appends to the other chain, or sets a single-value header only), so
     * the client writes it. Then the answer can be the client's choice; this
     * pins that the setting decides it, and Settings warns
     * (ListedProxyHeaderSighting, ListedProxyHeaderSightingTest).
     */
    public function testANamedHeaderTheProxyDoesNotWriteIsTheClients(): void
    {
        $trusted = TrustedProxies::parse('10.0.0.0/8');
        $server = ['REMOTE_ADDR' => self::PEER, 'HTTP_X_REAL_IP' => self::CLIENT, 'HTTP_X_FORWARDED_FOR' => '198.51.100.1'];
        self::assertSame('198.51.100.1', VisitorIp::fromServer($server, $trusted, ClientAddressHeader::parse('')));
        self::assertSame(self::CLIENT, VisitorIp::fromServer($server, $trusted, ClientAddressHeader::parse('X-Real-IP')));
        self::assertSame(
            ['peer' => self::PEER, 'headers' => ['HTTP_X_REAL_IP']],
            VisitorIp::listedPeerWithoutHeader(['REMOTE_ADDR' => self::PEER, 'HTTP_X_REAL_IP' => self::CLIENT], $trusted, ClientAddressHeader::parse(''))
        );
    }

    /** From a peer that is no listed proxy, every header is the client's own claim. */
    public function testFromAnUnlistedPeerTheAnswerIsThePeerWhateverIsSent(): void
    {
        $settings = ['10.0.0.0/8', 'none', '', 'cloudflare', 'not-an-address', '0.0.0.0/0'];
        $headers = ['', 'Forwarded', 'CF-Connecting-IP', 'nonsense'];
        $cases = static function () use ($settings, $headers): iterable {
            foreach ($settings as $setting) {
                foreach ($headers as $header) {
                    foreach (self::writtenChains(2) as $written) {
                        foreach ([null, ...self::WRITTEN_FORWARDED] as $forwarded) {
                            foreach (VisitorIp::FORWARDING_HEADERS as $single) {
                                yield [$setting, $header, $written, $forwarded, $single];
                            }
                        }
                    }
                }
            }
        };
        Property::exhaust(
            'an unlisted REMOTE_ADDR is the answer',
            $cases(),
            static function (array $case): void {
                [$setting, $header, $written, $forwarded, $single] = $case;
                $server = ['REMOTE_ADDR' => self::CLIENT, $single => '198.51.100.1']
                    + ($written === [] ? [] : ['HTTP_X_FORWARDED_FOR' => implode(', ', $written)])
                    + ($forwarded === null ? [] : ['HTTP_FORWARDED' => $forwarded]);
                self::assertSame(
                    self::CLIENT,
                    VisitorIp::fromServer($server, TrustedProxies::parse($setting), ClientAddressHeader::parse($header))
                );
            }
        );
    }

    /** A range of every address is not a range: `0.0.0.0/0` trusts nothing, as any malformed entry does. */
    public function testNoSettingTrustsEveryAddress(): void
    {
        foreach (['0.0.0.0/0', '::/0', '10.0.0.0/8 0.0.0.0/0', 'cloudflare,::/0', '10.0.0.0/33', '10.0.0.0/8/8'] as $setting) {
            $parsed = TrustedProxies::parse($setting);
            self::assertTrue($parsed->isEmpty(), $setting);
            self::assertNotNull($parsed->error(), $setting);
            self::assertFalse($parsed->trusts('10.0.0.1'), $setting);
        }
    }

    /** A header the setting cannot name reads none: the listed proxy's own address, which nobody chose. */
    public function testAnUnreadableHeaderSettingReadsNoHeader(): void
    {
        $trusted = TrustedProxies::parse('10.0.0.0/8');
        $server = ['REMOTE_ADDR' => self::PEER];
        foreach (VisitorIp::FORWARDING_HEADERS as $key) {
            $server[$key] = $key === VisitorIp::RFC7239_HEADER ? 'for=' . self::CLIENT : self::CLIENT;
        }
        foreach (['X-Forwarded', 'Forwarded-For', 'X-Forwarded-For,Forwarded', 'Remote-Addr', 'X Forwarded For', str_repeat('A', 80)] as $setting) {
            $header = ClientAddressHeader::parse($setting);
            self::assertNull($header->serverKey(), $setting);
            self::assertNotNull($header->error(), $setting);
            self::assertSame(self::PEER, VisitorIp::fromServer($server, $trusted, $header), $setting);
        }
        foreach (VisitorIp::ADDRESS_HEADERS as $key) {
            self::assertSame($key, ClientAddressHeader::parse(VisitorIp::headerName($key))->serverKey());
            self::assertSame($key, ClientAddressHeader::parse(strtolower(substr($key, 5)))->serverKey());
            self::assertSame(self::CLIENT, VisitorIp::fromServer($server, $trusted, ClientAddressHeader::parse(VisitorIp::headerName($key))));
        }
        self::assertSame(VisitorIp::DEFAULT_ADDRESS_HEADER, ClientAddressHeader::parse('')->serverKey());
        self::assertSame(VisitorIp::DEFAULT_ADDRESS_HEADER, ClientAddressHeader::parse("  \t")->serverKey());
    }
}
