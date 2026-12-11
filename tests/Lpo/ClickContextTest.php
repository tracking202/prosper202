<?php

declare(strict_types=1);

namespace Tests\Lpo;

use PHPUnit\Framework\TestCase;
use Prosper202\Lpo\ClickContext;
use Prosper202\Lpo\CtxToken;

/**
 * The claims and key ClickContext hands to CtxToken, shared by the rotator
 * (rtr.php) and the landing page script (record_simple.php, record_adv.php).
 */
final class ClickContextTest extends TestCase
{
    private const KEY_HEX = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';

    /** @return array<string, mixed> */
    private static function pref(string $status = 'active', string $kw = '1', ?string $config = null): array
    {
        return [
            'lpo_status' => $status,
            'lpo_bridge_config' => $config ?? json_encode(['ctx_key' => self::KEY_HEX]),
            'lpo_ctx_kw' => $kw,
        ];
    }

    public function testClaimsCarryTheClickInCanonicalShape(): void
    {
        $claims = ClickContext::claims('9001', [
            'acc' => 12, 'cmp' => 7, 'lp' => 3, 'kw' => 'shoes',
            'c1' => 'a', 'c2' => '', 'c3' => 'c', 'c4' => '', 'cc' => 'US',
        ], self::pref(), 1700000000);

        self::assertSame(
            ['v' => 1, 't' => 1700000000, 'sid' => '9001', 'acc' => 12, 'cmp' => 7, 'lp' => 3,
                'kw' => 'shoes', 'c1' => 'a', 'c3' => 'c', 'cc' => 'US'],
            $claims
        );
    }

    public function testIdsAtOrBelowZeroAndEmptyTextsAreLeftOut(): void
    {
        $claims = ClickContext::claims('5', ['acc' => 0, 'cmp' => -1, 'lp' => 0, 'kw' => '', 'cc' => ''], self::pref(), 1);

        self::assertSame(['v' => 1, 't' => 1, 'sid' => '5'], $claims);
    }

    public function testKeywordIsLeftOutWhenTheAccountTurnedItOff(): void
    {
        $claims = ClickContext::claims('5', ['acc' => 12, 'kw' => 'shoes'], self::pref('active', '0'), 1);

        self::assertArrayNotHasKey('kw', $claims);
        self::assertSame(12, $claims['acc']);
    }

    public function testKeyNeedsAnActivePairingAndACachedKey(): void
    {
        self::assertSame(hex2bin(self::KEY_HEX), ClickContext::keyOf(self::pref()));
        self::assertNull(ClickContext::keyOf(null));
        self::assertNull(ClickContext::keyOf(self::pref('inactive')));
        self::assertNull(ClickContext::keyOf(self::pref('active', '1', '')));
        self::assertNull(ClickContext::keyOf(self::pref('active', '1', '{"ctx_key":"ABC"}')));
        self::assertNull(ClickContext::keyOf(self::pref('active', '1', json_encode(['ctx_key' => strtoupper(self::KEY_HEX)]))));
        self::assertNull(ClickContext::keyOf(self::pref('active', '1', json_encode(['ctx_key' => 12]))));
        self::assertNull(ClickContext::keyOf(['lpo_bridge_config' => json_encode(['ctx_key' => self::KEY_HEX])]));
    }

    public function testTheClaimsMintTheSameTokenTheRotatorDid(): void
    {
        $key = ClickContext::keyOf(self::pref());
        self::assertNotNull($key);
        $claims = ClickContext::claims('9001', ['acc' => 12, 'cmp' => 7, 'kw' => 'shoes', 'cc' => 'US'], self::pref(), 1700000000);

        self::assertSame(
            CtxToken::mint(['v' => 1, 't' => 1700000000, 'sid' => '9001', 'acc' => 12, 'cmp' => 7, 'kw' => 'shoes', 'cc' => 'US'], $key),
            CtxToken::mint($claims, $key)
        );
    }
}
