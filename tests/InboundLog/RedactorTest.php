<?php

declare(strict_types=1);

namespace Tests\InboundLog;

use PHPUnit\Framework\TestCase;
use Prosper202\InboundLog\Redactor;

/**
 * The log keeps a request's field names, and a value only for the fields its
 * endpoint is known to send, never a secret or a person's details.
 */
final class RedactorTest extends TestCase
{
    public function testOnlyTheEndpointsKnownFieldsKeepTheirValues(): void
    {
        $kept = Redactor::fields([
            'subid' => '9001', 'amount' => '49.00', 'acip' => '17', 'txid' => 'ORD-1001',
            'cverify' => 'A1B2C3D4', 'hash' => 'deadbeef', 'api_key' => 'k', 'token' => 't', 'signature' => 's',
            'hmac' => 'h', 'pw' => 'p', 'cust' => 'CUS-77', 'customer_ref' => 'CUS-77', 'note' => 'Jamie Rivera',
            'ccustemail' => 'jamie@northwind.example', 'phone' => '555-0100', 'ip' => '198.51.100.7',
        ], 'pb');

        foreach (['subid' => '9001', 'amount' => '49.00', 'acip' => '17', 'txid' => 'ORD-1001'] as $name => $value) {
            self::assertSame($value, $kept[$name], $name);
        }
        foreach (['cverify', 'hash', 'api_key', 'token', 'signature', 'hmac', 'pw', 'cust', 'customer_ref', 'note',
            'ccustemail', 'phone', 'ip'] as $name) {
            self::assertSame(Redactor::REDACTED, $kept[$name], $name);
        }
        self::assertSame(['subid' => Redactor::REDACTED], Redactor::fields(['subid' => '9001'], 'an-endpoint-not-listed'));
    }

    /**
     * p202_consent is kept as the click path reads it, given ('1') or not
     * ('0'), on the endpoints that read it; a blank stays blank. Elsewhere it
     * is redacted like any field the endpoint is not known to send.
     */
    public function testAConversionRequestsConsentIsKeptAsGivenOrNot(): void
    {
        $sent = ['1' => '1', ' 1' => '1', '0' => '0', '00' => '0', 'yes' => '0', '' => ''];
        foreach (['pb', 'gpb', 'px', 'gpx', 'upx'] as $endpoint) {
            foreach ($sent as $value => $kept) {
                $value = (string) $value;
                $what = "$endpoint '$value'";
                self::assertSame($kept, Redactor::fields(['p202_consent' => $value], $endpoint)['p202_consent'], $what);
            }
            self::assertSame('0', Redactor::fields(['p202_consent' => ['1']], $endpoint)['p202_consent'], 'a list');
        }
        self::assertSame(Redactor::REDACTED, Redactor::fields(['p202_consent' => '1'], 'jvzoo')['p202_consent']);
    }

    /** The PayKickstart IPN as PayKickstartIpnIntegrationTest posts it, licence keys included. */
    public function testAPayKickstartNotificationKeepsTheSaleAndNotTheBuyerOrTheirLicences(): void
    {
        $kept = Redactor::fields([
            'event' => 'sales', 'mode' => 'live', 'payment_processor' => 'stripe', 'is_rebill' => '0',
            'amount' => '47.00', 'quantity' => '1', 'buyer_first_name' => 'Ruggero', 'buyer_email' => 'buyer@example.com',
            'transaction_id' => 'PK-TX-0001', 'invoice_id' => 'PK-INV-0001', 'transaction_time' => '1793000000',
            'product_id' => '2354', 'campaign_id' => '215', 'custom_subid' => '9001',
            'affiliate_commission_amount' => '0', 'licenses' => ['LIC-AAAA-1111', 'LIC-BBBB-2222'],
            'hash' => 'f00d', 'buyer_last_name' => 'Rossi', 'shipping_address_1' => '1 Main St', 'some_new_field' => 'x',
        ], 'paykickstart');

        foreach (['event' => 'sales', 'amount' => '47.00', 'transaction_id' => 'PK-TX-0001', 'custom_subid' => '9001',
            'product_id' => '2354', 'transaction_time' => '1793000000'] as $name => $value) {
            self::assertSame($value, $kept[$name], $name);
        }
        foreach (['licenses', 'buyer_first_name', 'buyer_email', 'buyer_last_name', 'shipping_address_1', 'hash',
            'some_new_field'] as $name) {
            self::assertSame(Redactor::REDACTED, $kept[$name], $name);
        }
        self::assertStringNotContainsString('LIC-', (string) Redactor::encode($kept));
    }

    public function testAnEmailOrAnAddressInAKeptFieldIsRedacted(): void
    {
        $kept = Redactor::fields([
            'subid' => 'jamie@northwind.example', 'cid' => '203.0.113.42', 'txid' => '2001:db8::1',
            'event' => 'spring-sale', 'order_id' => 'ip=2001:db8::7 ua', 'event_id' => '10:30:00',
            'sku' => ['TEE-01', 'pat@contoso.example'], 'product_id' => ['sku' => 'TEE-01', 'buyer' => 'Pat'],
        ], 'gpx');

        self::assertSame(Redactor::REDACTED, $kept['subid']);
        self::assertSame(Redactor::REDACTED, $kept['cid']);
        self::assertSame(Redactor::REDACTED, $kept['txid']);
        self::assertSame(Redactor::REDACTED, $kept['order_id'], 'an IPv6 address inside longer text');
        self::assertSame('spring-sale', $kept['event']);
        self::assertSame('10:30:00', $kept['event_id'], 'a time is not an address');
        self::assertSame(['0' => 'TEE-01', '1' => Redactor::REDACTED], $kept['sku']);
        self::assertSame(['sku' => 'TEE-01', 'buyer' => Redactor::REDACTED], $kept['product_id']);
    }

    public function testAnAddressThatEndsASentenceIsRedacted(): void
    {
        $kept = Redactor::fields(['product_name' => 'ordered from 203.0.113.9.', 'event' => 'v1.2.3.4.5'], 'gpx');

        self::assertSame(Redactor::REDACTED, $kept['product_name']);
        self::assertSame('v1.2.3.4.5', $kept['event'], 'a longer dotted number is not an address');
        self::assertSame('NW-1001', Redactor::scalar('NW-1001'));
        self::assertSame(Redactor::REDACTED, Redactor::scalar('203.0.113.9'));
    }

    public function testAUrlEncodedEmailIsRedacted(): void
    {
        $kept = Redactor::fields([
            'cvendthru' => 'subid=9001&email=jane%40northwind.example', 'caffitid' => 'jane%2540northwind.example',
            'ctransreceipt' => 'ORD%2D20391',
        ], 'jvzoo');

        self::assertSame('subid=9001&email=[redacted]', $kept['cvendthru']);
        self::assertSame(Redactor::REDACTED, $kept['caffitid'], 'encoded twice');
        self::assertSame('ORD%2D20391', $kept['ctransreceipt'], 'kept as sent');
    }

    /** @return iterable<string, array{string, string}> */
    public static function sentences(): iterable
    {
        yield 'an email' => ['custom_subid is "jamie@northwind.example", which is not a click id.',
            'custom_subid is "[redacted]", which is not a click id.'];
        yield 'an encoded email' => ['tid "jamie%2540northwind.example", not a click id', 'tid "[redacted]", not a click id'];
        yield 'an email cut short' => ['subid "jamie.rivera@north", not a click id', 'subid "[redacted]", not a click id'];
        yield 'an email in a longer value' => ['subid is "Jamie <jamie@northwind.example>".', 'subid is "Jamie <[redacted]>".'];
        yield 'an IPv4 address ending a sentence' => ['It came from 203.0.113.9.', 'It came from [redacted].'];
        yield 'an IPv6 address' => ['subid is "2001:db8::7", not a click id', 'subid is "[redacted]", not a click id'];
        yield 'an IPv6 address after a name' => ['It came from ip:2001:db8::7.', 'It came from [redacted].'];
        foreach ([
            'The t202subid line item property is "abc-1", which is not a click id.',
            'Recorded transaction NW-1001 on click 9001 at 47.00. Dated at the click, 2026-12-01T10:30:00Z: the time it'
                . ' states, 2026-11-30T09:15:00Z, is before the click.',
            'event_id must be 1-128 printable characters, not starting with "@"; Account > Personal Settings › currency',
            'The event @once:purchase of v1.2.3.4.5 is on file.',
        ] as $i => $plain) {
            yield 'nothing to hide ' . $i => [$plain, $plain];
        }
    }

    /** @dataProvider sentences */
    public function testASentenceKeepsAllButTheAddressesInIt(string $said, string $kept): void
    {
        self::assertSame($kept, Redactor::sentence($said));
    }

    public function testAVendorPassThroughKeepsOnlyItsSubid(): void
    {
        $cases = [
            'subid=123&token=example-secret&phone=5551234567' => 'subid=123&token=[redacted]&phone=[redacted]',
            '?subid=1&name=Jamie+Rivera&addr=1+Main+St' => 'subid=1&name=[redacted]&addr=[redacted]',
            'subid=1%26phone%3D5551234567' => 'subid=[redacted]',
            'note%3Dx=Jamie' => '_redacted_name_0=[redacted]',
            'sub%69d=7&x[y]=secret' => 'subid=7&_redacted_name_1=[redacted]',
            'subid=jane%40northwind.example' => 'subid=[redacted]',
            'free text Jamie Rivera 5551234567' => '_redacted_name_0=[redacted]',
        ];
        foreach ($cases as $sent => $expected) {
            self::assertSame($expected, Redactor::fields(['cvendthru' => $sent], 'jvzoo')['cvendthru'], $sent);
        }
        self::assertSame(Redactor::REDACTED, Redactor::fields(['cvendthru' => ['subid' => '1', 'phone' => '555']], 'jvzoo')['cvendthru']);
    }

    public function testAValueThatCannotBeScannedIsRedacted(): void
    {
        $backtrackLimit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '10');
        try {
            $kept = Redactor::fields(['subid' => 'x@' . str_repeat('a.', 300) . '1'], 'pb');
        } finally {
            ini_set('pcre.backtrack_limit', (string) $backtrackLimit);
            ini_set('pcre.jit', (string) $jit);
        }
        self::assertSame(Redactor::REDACTED, $kept['subid'], 'a PCRE error fails closed');
        self::assertSame(Redactor::REDACTED, Redactor::fields(['subid' => str_repeat('9', 3000)], 'pb')['subid']);
    }

    public function testTheKeptFieldsAreBounded(): void
    {
        $many = ['subid' => str_repeat('x', 500)];
        for ($i = 0; $i < 59; $i++) {
            $many["f$i"] = str_repeat('x', 500);
        }
        $kept = Redactor::fields($many, 'pb');

        self::assertCount(Redactor::MAX_FIELDS + 1, $kept);
        self::assertSame(20, $kept['_more_fields']);
        self::assertSame(Redactor::MAX_VALUE + 1, mb_strlen((string) $kept['subid']));
        $json = Redactor::encode($kept);
        self::assertIsString($json);
        self::assertLessThanOrEqual(Redactor::MAX_BYTES, strlen($json));
        self::assertNull(Redactor::encode([]));
        self::assertSame(Redactor::UNREADABLE, Redactor::encode(['subid' => str_repeat('x', Redactor::MAX_BYTES + 1)]));
    }

    public function testANameHoldingAnEmailOrAddressIsNotKept(): void
    {
        $kept = Redactor::fields(['jane@northwind.example' => '1', 'subid' => '9001', '198.51.100.7' => 'x'], 'pb');

        self::assertSame(['_redacted_name_0' => Redactor::REDACTED, 'subid' => '9001', '_redacted_name_2' => Redactor::REDACTED], $kept);
    }
}
