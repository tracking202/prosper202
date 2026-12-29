<?php

declare(strict_types=1);

namespace Tests\Extension;

use PHPUnit\Framework\TestCase;
use Prosper202\Extension\SlotToken;
use Prosper202\Extension\UiSlots;
use Prosper202\Http\CookieDomain;
use Prosper202\Webhooks\StandardWebhook;

final class UiSlotsTest extends TestCase
{
    /** @dataProvider hosts */
    public function testAHostTheSignInCookiesReachIsNotFramed(string $origin, string $install, bool $refused): void
    {
        self::assertSame($refused, UiSlots::hostRefusal($origin, $install) !== null);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function hosts(): iterable
    {
        yield 'another domain' => ['https://a.example.com', 'track.example.org', false];
        yield 'the install itself' => ['https://track.example.org', 'track.example.org', true];
        yield 'the install on another port' => ['https://track.example.org:8443', 'track.example.org', true];
        yield 'the install in capitals' => ['https://track.example.org', 'Track.Example.ORG', true];
        yield 'a subdomain' => ['https://ext.track.example.org', 'track.example.org', true];
        yield 'a deep subdomain' => ['https://a.b.track.example.org', 'track.example.org', true];
        yield 'a sibling' => ['https://ext.example.org', 'track.example.org', false];
        yield 'a name that only ends the same' => ['https://eviltrack.example.org', 'track.example.org', false];
        yield 'an install host that cannot be read' => ['https://a.example.com', '', true];
    }

    public function testTheRememberMeCookieIsWhyASubdomainIsRefused(): void
    {
        self::assertSame('track.example.org', ltrim(CookieDomain::fromServer(['HTTP_HOST' => 'track.example.org']), '.'));
    }

    public function testThePolicyFramesOneOriginAndIsFramedOnlyHere(): void
    {
        $policy = UiSlots::policy('https://a.example.com:8443');
        self::assertStringContainsString("default-src 'none'", $policy);
        self::assertStringContainsString(' frame-src https://a.example.com:8443;', $policy);
        self::assertStringEndsWith("frame-ancestors 'self'", $policy);
        self::assertStringContainsString(" frame-src 'none';", UiSlots::policy(null));
    }

    public function testATokenIsAJwtOfTheExtensionsSecretThatEnds(): void
    {
        $secret = StandardWebhook::newSecret();
        $claims = [
            'extension' => 'com.example.a', 'installation_id' => 4, 'account_id' => 9, 'slot' => 'campaign.sidebar',
            'slot_version' => 1, 'context' => ['campaign_id' => 7],
        ];
        $token = SlotToken::mint($secret, $claims, 1000);
        [$head, $body, $signature] = explode('.', $token);
        $read = static fn (string $part): string => (string) base64_decode(strtr($part, '-_', '+/'), true);
        self::assertSame(hash_hmac('sha256', $head . '.' . $body, StandardWebhook::keyFor($secret), true), $read($signature));
        self::assertSame(['alg' => 'HS256', 'typ' => SlotToken::TYPE], json_decode($read($head), true));
        $payload = json_decode($read($body), true);
        self::assertSame(['com.example.a', 1000, 1120, ['campaign_id' => 7]], [$payload['aud'], $payload['iat'], $payload['exp'], $payload['context']]);
        ExtensionApiRecord::assertSlotToken($read($body));
        self::assertNotSame($token, SlotToken::mint($secret, $claims, 1000), 'each has its own id');
        self::assertStringContainsString('"context":{}', $read(explode('.', SlotToken::mint($secret, ['context' => []] + $claims, 1000))[1]));
    }
}
