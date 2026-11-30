<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use PHPUnit\Framework\TestCase;
use Prosper202\PaymentNotification\HeldNotifications;
use Prosper202\PaymentNotification\Processor;

/**
 * Two keys that decide whether a notification was seen before, each on every
 * member of a domain built from the characters the key is written with:
 *
 *  - HeldNotifications' dedupe key (a held notification's source, kind, ids,
 *    amount, currency, click and refund key): two different lists of parts
 *    never share one, a part that is null is not the part "-" or "", and a
 *    separator inside a part does not move the boundary (CLAUDE.md #17);
 *  - Processor::bodyFingerprint(), which keys a refund with no id of its own
 *    by its fields: the order the fields arrive in does not change it, and a
 *    value moved to another field does.
 */
final class HeldNotificationKeysNameOneNotificationTest extends TestCase
{
    public function testTwoDifferentHeldNotificationsNeverShareADedupeKey(): void
    {
        $dedupe = new \ReflectionMethod(HeldNotifications::class, 'dedupe');
        $parts = [null, '', '-', '-;', ';', ':', '1', '1:', '1:-;', '0:;', '2:-;', '1:1;1:1'];
        $seen = [];
        foreach ($parts as $a) {
            foreach ($parts as $b) {
                foreach ($parts as $c) {
                    $key = $dedupe->invoke(null, [$a, $b, $c]);
                    self::assertIsString($key);
                    self::assertArrayNotHasKey($key, $seen, var_export([$a, $b, $c], true) . ' shares a key with '
                        . var_export($seen[$key] ?? null, true));
                    $seen[$key] = [$a, $b, $c];
                }
            }
        }
        self::assertCount(count($parts) ** 3, $seen);
        // A part is not the two parts it could be cut into.
        self::assertNotSame($dedupe->invoke(null, ['ab', '']), $dedupe->invoke(null, ['a', 'b']));
        self::assertNotSame($dedupe->invoke(null, ['a']), $dedupe->invoke(null, ['a', null]));
    }

    public function testABodysFingerprintIsOfItsFieldsNotTheirOrder(): void
    {
        $names = ['a', 'b', '1', '10', '9'];
        $values = ['', 'x', 'a', '1', ['x'], ['k' => 'x']];
        $seen = [];
        $count = 0;
        // Every body of two different names with a value each, in both orders.
        foreach ($names as $first) {
            foreach ($names as $second) {
                if ($first >= $second) {
                    continue;
                }
                foreach ($values as $v) {
                    foreach ($values as $w) {
                        $forward = Processor::bodyFingerprint([$first => $v, $second => $w]);
                        self::assertSame($forward, Processor::bodyFingerprint([$second => $w, $first => $v]));
                        $body = serialize([$first, $v, $second, $w]);
                        self::assertArrayNotHasKey($forward, $seen, $body . ' shares a fingerprint with ' . ($seen[$forward] ?? ''));
                        $seen[$forward] = $body;
                        $count++;
                    }
                }
            }
        }
        self::assertSame($count, count($seen));
        self::assertGreaterThan(300, $count);
        // Nested lists too: a product list's entries keep their order, their fields do not.
        self::assertSame(
            Processor::bodyFingerprint(['products' => [['custom' => '1', 'sku' => 'a']]]),
            Processor::bodyFingerprint(['products' => [['sku' => 'a', 'custom' => '1']]])
        );
        self::assertNotSame(
            Processor::bodyFingerprint(['products' => [['custom' => '1'], ['custom' => '2']]]),
            Processor::bodyFingerprint(['products' => [['custom' => '2'], ['custom' => '1']]])
        );
    }
}
