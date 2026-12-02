<?php

declare(strict_types=1);

namespace Tests\Destinations\Capi;

use PHPUnit\Framework\TestCase;
use Prosper202\Destinations\Capi\PayloadCheck;

/**
 * PayloadCheck finds what the browser tool's checker finds (capi-engine.js,
 * a copy of the engine the tool runs, unchanged but for its opening
 * comment), finding for finding and in its order, on payloads for every
 * platform it reads: right ones, each kind of wrong hash and time, and
 * shapes the JavaScript reads loosely (strings where numbers go, arrays
 * where objects go, falsy values). A position in a list is compared as
 * the API writes it (data.0 for the engine's data[0]).
 */
final class PayloadCheckParityTest extends TestCase
{
    private const NOW_MS = 1795000000000;

    /** @return list<string> */
    private static function cases(): array
    {
        $now = intdiv(self::NOW_MS, 1000);
        $h = hash('sha256', 'jane@example.com');
        $j = static fn (mixed $v): string => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $metaEvent = [
            'event_name' => 'Purchase', 'event_time' => $now - 3600, 'action_source' => 'website', 'event_id' => 'o-1',
            'event_source_url' => 'https://shop.example.com/done',
            'user_data' => ['em' => [$h], 'ph' => [hash('sha256', '12125550187')], 'country' => [hash('sha256', 'us')],
                'client_ip_address' => '203.0.113.9', 'client_user_agent' => 'Mozilla/5.0', 'fbc' => 'fb.1.1794990000000.AbC', 'fbp' => 'fb.1.1794990000000.123'],
            'custom_data' => ['value' => 49.5, 'currency' => 'USD', 'order_id' => 'o-1'],
        ];

        return [
            '',
            '   ',
            'no json at all',
            '{"data": [}',
            '{"a": 1}',
            '[1, 2]',
            $j(['data' => [$metaEvent]]),
            $j(['data' => [$metaEvent], 'test_event_code' => 'TEST1']),
            "curl -X POST 'https://graph.facebook.com/v26.0/1/events' -H 'Content-Type: application/json' -d '" . $j(['data' => [$metaEvent]]) . "'",
            '{"data": [{"event_name": "Purchase", "event_time": 1700000000000, "action_source": "website", "user_data": {"em": "a@b.com"},},]}',
            $j(['data' => [['event_name' => 'Lead', 'event_time' => (string) ($now - 100), 'action_source' => 'chat', 'user_data' => [
                'em' => [hash('sha256', ''), strtoupper($h), md5('x'), base64_encode(hash('sha256', 'x', true)), '+1 (212) 555-0187', 'nothex', ''],
                'external_id' => ['plain-id'], 'client_ip_address' => 'not-an-ip', 'fbc' => 'AbCbareclick', 'fbp' => 'nope', 'client_user_agent' => $h,
            ], 'custom_data' => ['value' => '12,50', 'currency' => 'usd']]]]),
            $j(['data' => [['event_name' => 'Purchase', 'event_time' => '2026-11-30', 'action_source' => 'kiosk', 'user_data' => [], 'custom_data' => ['value' => '10.5']]]]),
            $j(['data' => [['event_time' => $now - 9 * 86400, 'action_source' => 'website', 'user_data' => ['fbc' => 'fb.1.1794990000.AbC', 'client_ip_address' => '2001:db8::1']]]]),
            $j(['data' => [['event_name' => 'Purchase', 'event_time' => $now - 70 * 86400, 'action_source' => 'physical_store', 'user_data' => ['ph' => '5550187'], 'custom_data' => ['currency' => 'EURO', 'value' => 3]]]]),
            $j(['data' => [['event_name' => 'X', 'event_time' => $now + 86400, 'user_data' => ['zp' => 12345, 'db' => true, 'ge' => [null]]]]]),
            $j(['user_data' => ['em' => $h], 'event_name' => 'Purchase', 'event_time' => $now, 'action_source' => 'email']),
            $j([['event_name' => 'Purchase', 'event_time' => $now, 'action_source' => 'app', 'user_data' => ['em' => [$h]], 'custom_data' => ['value' => 1, 'currency' => 'GBP']]]),
            $j(['data' => [null, 0, 'text', ['user_data' => 'x'], ['user_data' => ['a']]]]),
            $j(['data' => [['event_name' => 'Purchase', 'event_time' => 1.5e9, 'action_source' => 5, 'user_data' => ['em' => 7, 'external_id' => $h]]]]),
            $j(['event_source' => 'web', 'event_source_id' => 'CPIX', 'data' => [['event' => 'Purchase', 'event_time' => $now - 60, 'event_id' => 'o-1',
                'user' => ['email' => $h, 'phone' => hash('sha256', '+12125550187'), 'ttclid' => 'tt-1', 'ip' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0'],
                'properties' => ['value' => 49.5, 'currency' => 'USD', 'order_id' => 'o-1'], 'page' => ['url' => 'https://shop.example.com/done']]]]),
            $j(['pixel_code' => 'OLD', 'data' => [['event' => 'CompletePayment', 'event_time' => $now * 1000, 'user' => ['email' => 'jane@example.com', 'ttclid' => $h]]], 'test_event_code' => 'T']),
            $j(['event_source' => 'website', 'event_source_id' => 'X', 'data' => [['event' => 'PlaceAnOrder', 'event_time' => (string) $now, 'user' => 'abc'], ['user' => 5, 'properties' => ['value' => 'free']]]]),
            $j(['event_source' => 'crm', 'event_source_id' => 'S', 'data' => 'nope']),
            $j([['event' => 'Purchase', 'user' => ['email' => $h]]]),
            $j(['destinations' => [['operatingAccount' => ['accountType' => 'GOOGLE_ADS', 'accountId' => '1234567890'], 'productDestinationId' => '99']],
                'encoding' => 'HEX', 'consent' => ['adUserData' => 'CONSENT_GRANTED'], 'validateOnly' => true,
                'events' => [['adIdentifiers' => ['gclid' => 'Cj0'], 'conversionValue' => 49.5, 'currency' => 'USD', 'eventTimestamp' => '2026-11-30T10:00:00-05:00', 'transactionId' => 'o-1',
                    'userData' => ['userIdentifiers' => [['emailAddress' => $h], ['phoneNumber' => '+12125550187']]]]]]),
            $j(['destinations' => [['operatingAccount' => ['accountType' => 'DV360', 'accountId' => '123-456-7890']], []], 'events' => [
                ['eventTimestamp' => '2026-11-30 10:00:00', 'adIdentifiers' => ['gclid' => $h], 'userData' => ['userIdentifiers' => [
                    ['address' => ['givenName' => 'jane', 'familyName' => $h, 'regionCode' => 'us', 'postalCode' => $h]],
                    ['address' => ['regionCode' => strtoupper($h)], 'emailAddress' => $h],
                ]], 'conversionValue' => '9.99'],
                [],
            ]]),
            $j(['events' => []]),
            $j(['destinations' => 1, 'events' => [['eventDeviceInfo' => ['ipAddress' => '1.2.3.4'], 'eventTimestamp' => '2026-11-30T10:00:00Z']]]),
            $j(['partialFailure' => true, 'conversions' => [['conversionAction' => 'customers/1234567890/conversionActions/5', 'conversionDateTime' => '2026-11-30 10:00:00-05:00',
                'gclid' => 'Cj0', 'orderId' => 'o-1', 'conversionValue' => 49.5, 'currencyCode' => 'USD', 'consent' => ['adUserData' => 'GRANTED'],
                'userIdentifiers' => [['hashedEmail' => $h]]]]]),
            $j(['conversions' => [['conversion_action' => 'customers/x/conversionActions/5', 'conversion_date_time' => '2026-11-30T10:00:00Z', 'custom_variables' => [1],
                'user_identifiers' => [['hashedEmail' => 'jane@example.com'], ['hashedPhoneNumber' => '+12125550187'], ['addressInfo' => ['a' => 1]], [], [], []]], [], null]]),
            $j(['partial_failure' => true, 'conversions' => [['wbraid' => 'w', 'conversionValue' => 1]]]),
            $j(['conversion' => 'urn:lla:llaPartnerConversion:123', 'conversionHappenedAt' => self::NOW_MS - 3600000, 'conversionValue' => ['currencyCode' => 'USD', 'amount' => '49.50'],
                'user' => ['userIds' => [['idType' => 'SHA256_EMAIL', 'idValue' => $h], ['idType' => 'PLAINTEXT_IP_ADDRESS', 'idValue' => '203.0.113.9']]], 'eventId' => 'o-1']),
            $j(['conversion' => 'urn:li:conversion:1', 'conversionHappenedAt' => $now, 'conversionValue' => ['currencyCode' => 'usd', 'amount' => 49.5],
                'user' => ['userIds' => [['idType' => 'SHA256_EMAIL', 'idValue' => 'jane@example.com'], ['idType' => 'LINKEDIN_FIRST_PARTY_ADS_TRACKING_UUID', 'idValue' => $h], ['idType' => 'EMAIL', 'idValue' => 'x'], ['idType' => 'SHA256_PHONE', 'idValue' => '']]]]),
            $j(['elements' => [['conversionHappenedAt' => self::NOW_MS - 100 * 86400000, 'user' => ['userInfo' => ['firstName' => 'Jane', 'lastName' => 'Doe']]],
                ['conversion' => 'urn:lla:llaPartnerConversion:1', 'conversionHappenedAt' => self::NOW_MS + 86400000, 'user' => ['lead' => 'urn:li:lead:1']],
                ['conversionHappenedAt' => 'soon', 'eventId' => 'e'], null]]),
            $j(['conversionHappenedAt' => (string) (self::NOW_MS - 1000), 'conversion' => 'urn:lla:llaPartnerConversion:7', 'user' => ['userIds' => [['idValue' => 'x']]]]),
        ];
    }

    /** @return array<string, mixed> the engine's answer as PayloadCheck shapes it */
    private static function shaped(array $engine): array
    {
        if (isset($engine['error'])) {
            return ['error' => $engine['error']];
        }

        return [
            'kind' => $engine['kind'],
            'findings' => array_map(static fn (array $f): array => ['severity' => $f['s'], 'where' => (string) preg_replace('/\[([0-9]+)\]/', '.$1', $f['where']), 'message' => $f['m']], $engine['findings']),
            'bad' => $engine['bad'],
            'warn' => $engine['warn'],
        ];
    }

    public function testThePortFindsWhatTheEngineFinds(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('Node is required to run the engine.');
        }
        $cases = self::cases();
        $file = tempnam(sys_get_temp_dir(), 'capi');
        self::assertIsString($file);
        try {
            file_put_contents($file, json_encode(['now' => self::NOW_MS, 'cases' => $cases], JSON_THROW_ON_ERROR));
            $out = shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/capi-harness.js') . ' ' . escapeshellarg($file));
        } finally {
            unlink($file);
        }
        self::assertIsString($out, 'the engine did not run');
        $engine = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(count($cases), $engine);
        $kinds = [];
        foreach ($cases as $i => $text) {
            $want = self::shaped($engine[$i]);
            $got = PayloadCheck::check($text, (float) self::NOW_MS);
            unset($got['platform']);
            if (isset($want['error']) && str_starts_with($want['error'], 'This isn’t valid JSON')) {
                // The parsers word their errors differently; the verdict is the same.
                self::assertStringStartsWith('This isn’t valid JSON, so no platform would accept it.', $got['error'] ?? '', 'case ' . $i);
                continue;
            }
            self::assertSame($want, $got, 'case ' . $i . ': ' . substr($text, 0, 120));
            $kinds[$got['kind'] ?? 'error'] = true;
        }
        // Every platform and the refusals were reached.
        ksort($kinds);
        self::assertSame(['ads', 'error', 'google', 'linkedin', 'meta', 'tiktok'], array_keys($kinds));
    }
}
