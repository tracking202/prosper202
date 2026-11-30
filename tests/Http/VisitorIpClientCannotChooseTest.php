<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Prosper202\Http\TrustedProxies;
use Prosper202\Http\VisitorIp;
use Tests\Support\Property;

/**
 * The address VisitorIp answers is never one the client wrote
 * (documentation/invariants/auth.md, AUTH-13 and AUTH-14).
 *
 * A listed proxy appends the address it was reached from to one header and
 * passes the rest of that header, and the whole of the other, through as the
 * client sent them. Whatever the client sends, the answer is the address the
 * proxy appended or the proxy's own: every client-written X-Forwarded-For of
 * up to three hops, with every client-written Forwarded header of a list,
 * for a proxy that appends to either header.
 *
 * It is not the stronger rule, "what the client sends changes nothing": a
 * client can turn the answer from its own address into the proxy's (AUTH-15,
 * a decision for the owner, with its reproduction in the catalogue).
 */
final class VisitorIpClientCannotChooseTest extends TestCase
{
    private const PEER = '10.0.0.1';
    private const CLIENT = '203.0.113.9';

    /** What a client can write as one hop: addresses of its choosing, a listed proxy's, and noise. */
    private const WRITTEN_HOPS = [
        '198.51.100.1', '10.0.0.2', 'unknown', 'garbage', '198.51.100.1:80', '[2001:db8::1]:443', '203.0.113.9',
    ];

    private const WRITTEN_FORWARDED = [
        null, 'for=198.51.100.1', 'garbage;;', 'for=203.0.113.9', 'for="[2001:db8::7]";proto=https',
        'for=198.51.100.1, for=203.0.113.9', 'for=10.0.0.2', 'for=unknown',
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
    }

    public function testBehindAProxyThatAppendsToXForwardedForTheAnswerIsTheAppendedHopOrTheProxy(): void
    {
        $trusted = TrustedProxies::parse('10.0.0.0/8');
        $cases = static function (): iterable {
            foreach (self::writtenChains(3) as $written) {
                foreach (self::WRITTEN_FORWARDED as $forwarded) {
                    yield [$written, $forwarded];
                }
            }
        };
        $own = 0;
        $count = Property::exhaust(
            'fromServer() is the hop the listed proxy appended, or the proxy',
            $cases(),
            static function (array $case) use ($trusted, &$own): void {
                [$written, $forwarded] = $case;
                $server = [
                    'REMOTE_ADDR' => self::PEER,
                    'HTTP_X_FORWARDED_FOR' => implode(', ', [...$written, self::CLIENT]),
                ] + ($forwarded === null ? [] : ['HTTP_FORWARDED' => $forwarded]);
                $answer = VisitorIp::fromServer($server, $trusted);
                self::assertContains($answer, [self::CLIENT, self::PEER]);
                $own += $answer === self::CLIENT ? 1 : 0;
            }
        );
        self::assertSame((1 + 7 + 49 + 343) * 8, $count);
        // With no Forwarded header of the client's, its own hops change nothing.
        self::assertGreaterThanOrEqual(400, $own);
    }

    public function testBehindAProxyThatAppendsToForwardedTheAnswerIsTheAppendedNodeOrTheProxy(): void
    {
        $trusted = TrustedProxies::parse('10.0.0.0/8');
        $cases = static function (): iterable {
            foreach (self::writtenChains(2) as $writtenXff) {
                foreach (self::WRITTEN_FORWARDED as $forwarded) {
                    yield [$writtenXff, $forwarded];
                }
            }
        };
        Property::exhaust(
            'fromServer() is the node the listed proxy appended, or the proxy',
            $cases(),
            static function (array $case) use ($trusted): void {
                [$writtenXff, $forwarded] = $case;
                $server = [
                    'REMOTE_ADDR' => self::PEER,
                    'HTTP_FORWARDED' => ($forwarded === null ? '' : $forwarded . ', ') . 'for=' . self::CLIENT,
                ] + ($writtenXff === [] ? [] : ['HTTP_X_FORWARDED_FOR' => implode(', ', $writtenXff)]);
                self::assertContains(VisitorIp::fromServer($server, $trusted), [self::CLIENT, self::PEER]);
            }
        );
    }

    /** From a peer that is no listed proxy, every header is the client's own claim. */
    public function testFromAnUnlistedPeerTheAnswerIsThePeerWhateverIsSent(): void
    {
        $settings = ['10.0.0.0/8', 'none', '', 'cloudflare', 'not-an-address', '0.0.0.0/0'];
        $cases = static function () use ($settings): iterable {
            foreach ($settings as $setting) {
                foreach (self::writtenChains(2) as $written) {
                    foreach (self::WRITTEN_FORWARDED as $forwarded) {
                        foreach (VisitorIp::FORWARDING_HEADERS as $single) {
                            yield [$setting, $written, $forwarded, $single];
                        }
                    }
                }
            }
        };
        Property::exhaust(
            'an unlisted REMOTE_ADDR is the answer',
            $cases(),
            static function (array $case): void {
                [$setting, $written, $forwarded, $single] = $case;
                $server = ['REMOTE_ADDR' => self::CLIENT, $single => '198.51.100.1']
                    + ($written === [] ? [] : ['HTTP_X_FORWARDED_FOR' => implode(', ', $written)])
                    + ($forwarded === null ? [] : ['HTTP_FORWARDED' => $forwarded]);
                self::assertSame(self::CLIENT, VisitorIp::fromServer($server, TrustedProxies::parse($setting)));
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
}
