<?php

declare(strict_types=1);

namespace Tests\Destinations;

use PHPUnit\Framework\TestCase;
use Prosper202\Destinations\PersonalValue;

/** What reads as an email address or a phone number in a link's value, and the ids and words that must not. */
final class PersonalValueTest extends TestCase
{
    /** @dataProvider values */
    public function testKind(?string $expected, string $value): void
    {
        self::assertSame($expected, PersonalValue::kind($value), (string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** @return iterable<string, array{0: string|null, 1: string}> */
    public static function values(): iterable
    {
        $groups = [
            'email' => [PersonalValue::EMAIL, [
                'jane.doe@example.com', 'JANE.Doe@Example.COM', ' jane+tag@mail.example.co.uk ', 'lead_jane@example.com_7',
                'jane%40example.com', 'jane%2540example.com', 'Jane%252540Example.com', 'email%3Djane%40example.com%26x%3D1',
                'jane&#64;example.com', 'jane&commat;example.com', 'jane＠example.com', 'josé@exämple.de', 'jane@xn--exmple-cua.de',
                "jan\xE9@example.com", 'https://x.example/?e=jane@example.com', 'logo@2x.png',
                str_repeat('k', 140) . ' jane.doe@e', str_repeat('k', 141) . ' jane.do@',
            ]],
            'phone' => [PersonalValue::PHONE, [
                '+12125550143', '+1 (212) 555-0143', '+44 (0)20 7946 0958', '%2B12125550143', '%252B12125550143', '＋１２１２５５５０１４３',
                ' 12125550143', '%2012125550143', 'lead_+4915112345678', 'tel:12125550143', 'TEL:+12125550143',
                '(212) 555-0143', '(212)555-0143', 'call (212) 555-0143', '212-555-0143', '212.555.0143', '212 555 0143', '1-212-555-0143',
                "+1\u{00A0}212\u{2011}555\u{2011}0143",
            ]],
            // Digits alone are an id, whatever they look like.
            'id' => [null, [
                '12125550143', '2125550143', '4915112345678', '23842938479120', '120330000000001', '0012125550143', '1234567890',
                '123-456-7890', '2123456789.1700000000', 'GA1.1.2123456789.1700000000', '12345+12125550143', 'camp-12125550143',
                '+1234567', '+1234567890123456', ' 123456789', '2026-12-21', '2026-12-21 10:15:30', '203.0.113.10', '300x250', '12125550143 23842938479120',
                '0f8fad5b-d9cb-469f-a165-70867728950e',
            ]],
            'words' => [null, [
                '', ' ', 'spring-sale', '+running +shoes', '1 800 flowers', '@handle', 'jane@', 'shoes @ home', 'https://x.example/@handle.name',
                '100% wool', '50%25 off', 'a&b', "caf\xE9", str_repeat('k', 200),
            ]],
            // Documented as not caught.
            'missed' => [null, ['jane at example dot com', 'amFuZUBleGFtcGxlLmNvbQ==', '020 7946 0958', 'Jane Doe']],
        ];
        foreach ($groups as $group => [$expected, $values]) {
            foreach ($values as $n => $value) {
                yield $group . ' ' . $n => [$expected, $value];
            }
        }
    }

    public function testAValueEncodedAsDeepAsAColumnHoldsIsStillRead(): void
    {
        self::assertSame(PersonalValue::EMAIL, PersonalValue::kind('jane%' . str_repeat('25', 170) . '40example.com'));
    }
}
