<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * The visitor's address is VisitorIp's answer (CLAUDE.md #16, #30;
 * documentation/invariants/auth.md, AUTH-15): a served file that reads
 * REMOTE_ADDR itself takes a proxy's address for the visitor behind it (the
 * sign-in's failed-attempt Slack notice named Cloudflare's edge). The peer is
 * read only where the peer is the point, each listed with why;
 * ForwardedIpHeaderReadTest holds the forwarding headers the same way.
 *
 * Read: every token outside comments whose text holds REMOTE_ADDR (a quoted
 * key, an interpolated one, a getenv() name). Not read: a name assembled
 * from pieces.
 */
final class PeerAddressReadTest extends TestCase
{
    /** @var array<string, array{int, string}> file => [reads, why] */
    private const ALLOWED = [
        '202-config/Http/VisitorIp.php' => [3, 'the one reader: the peer, then a listed proxy\'s header'],
        '202-config/Http/UnlistedProxySighting.php' => [1, 'the peer itself, to clear a sighting of a peer now listed'],
        '202-config/Http/ListedProxyHeaderSighting.php' => [1, 'the peer itself, to clear a sighting of a listed proxy'],
        '202-config/request-https.php' => [1, 'whether the peer is a listed proxy whose scheme headers count'],
        '202-config/PaymentNotification/InboundRequest.php' => [1, 'a payment provider\'s server, the sender the log names'],
        '202-config/connect2.php' => [1, 'the click path\'s diagnostic line, which shows the peer beside the hops'],
        '202-config/functions-auth.php' => [1, 'the sign-in audit snapshot of the request as it arrived'],
        '202-login.php' => [1, 'the diagnostic log line of the request\'s peer'],
    ];

    public function testThePeerIsReadOnlyWhereThePeerIsThePoint(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (!str_contains($source, 'REMOTE_ADDR')) {
                continue;
            }
            foreach (\PhpToken::tokenize($source) as $token) {
                if (!$token->is([T_COMMENT, T_DOC_COMMENT]) && str_contains($token->text, 'REMOTE_ADDR')) {
                    $found[$path][] = $token->line;
                }
            }
        }
        $unlisted = [];
        foreach ($found as $path => $lines) {
            if (!isset(self::ALLOWED[$path]) || count($lines) !== self::ALLOWED[$path][0]) {
                $unlisted[] = $path . ':' . implode(',', $lines);
            }
        }
        self::assertSame([], $unlisted, "REMOTE_ADDR is read outside the listed places:\n  " . implode("\n  ", $unlisted)
            . "\nThe visitor's address is \\Prosper202\\Http\\VisitorIp::fromServer(\$_SERVER).");
        self::assertSame(array_keys(self::ALLOWED), array_values(array_intersect(array_keys(self::ALLOWED), array_keys($found))),
            'a listed file that no longer reads the peer is removed from the list');
    }
}
