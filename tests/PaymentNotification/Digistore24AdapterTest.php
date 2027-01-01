<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Prosper202\PaymentNotification\Digistore24\Digistore24Adapter;
use Prosper202\PaymentNotification\Digistore24\Digistore24Passphrase;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\Notification;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\PaymentReference;
use Prosper202\PaymentNotification\Refusal;

/**
 * How Digistore24Adapter verifies an IPN and reads it. The database half is
 * Digistore24IpnIntegrationTest's.
 */
final class Digistore24AdapterTest extends TestCase
{
    public const PASSPHRASE = 'made-up-for-the-ipn-1';

    /**
     * A payment on click 42, with the variables the IPN guide documents.
     *
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    public static function payment(array $overrides = []): array
    {
        return $overrides + [
            'event' => 'on_payment', 'api_mode' => 'live', 'order_id' => '273732', 'payment_id' => 'PAYID-39-22012',
            'product_id' => '3323', 'product_name' => 'Course', 'pay_sequence_no' => '0', 'transaction_id' => '900001',
            'transaction_type' => 'payment', 'transaction_amount' => '97.00', 'transaction_currency' => 'EUR',
            'transaction_processed_at' => '2026-12-26 18:21:47', 'custom' => '42', 'email' => 'buyer@example.com',
            'amount_vendor' => '51.00', 'address_company' => '',
        ];
    }

    /** @param array<string, string> $fields */
    public static function signed(array $fields, string $passphrase = self::PASSPHRASE): InboundRequest
    {
        return new InboundRequest(
            'POST',
            'application/x-www-form-urlencoded',
            $fields + ['sha_sign' => Digistore24Passphrase::sign($fields, $passphrase)],
            '203.0.113.9',
            '203.0.113.9'
        );
    }

    /** @param array<string, string> $fields */
    private static function read(array $fields, ?Digistore24Adapter &$adapter = null): Notification
    {
        $adapter = new Digistore24Adapter();
        $request = self::signed($fields);
        self::assertNotNull($adapter->verify($request, [7 => [self::PASSPHRASE]]));

        return $adapter->parse($request);
    }

    /** @return array{string, ?string, ?string, ?string, ?string, ?int} kind, id, original, amount, currency, click */
    private static function said(Notification $n): array
    {
        return [$n->kind->value, $n->transactionId, $n->originalTransactionId, $n->amount, $n->currency, $n->clickId];
    }

    private static function refusal(callable $call): Refusal
    {
        try {
            $call();
        } catch (Refusal $refusal) {
            return $refusal;
        }
        self::fail('no refusal');
    }

    /** The worked example of Digistore24's IPN guide. */
    public function testItSignsAsTheGuidesExampleDoes(): void
    {
        self::assertSame(
            '342770076245D14ED7DF4D2E5D82216D7EDF8F9E7969B5964C9C5DCB53E962BB'
            . 'ECD545E90422B5329C69554FD8B1A7E7410736615FCA7FB5CBB3624CC016E4BC',
            Digistore24Passphrase::sign([
                'payment_id' => 'PAYID-39-22012', 'buyer_email' => 'claus@domain-xyz.de', 'order_id' => '273732',
                'transaction_amount' => '17.00', 'transaction_currency' => 'USD', 'empty' => '',
            'sha_sign' => 'not signed',
            ], 'xxxxx')
        );
    }

    public function testItVerifiesWithTheAccountsPassphrase(): void
    {
        $adapter = new Digistore24Adapter();
        $secrets = [7 => [self::PASSPHRASE], 8 => ['another-passphrase']];
        $request = self::signed(self::payment());
        self::assertSame([7], $adapter->verify($request, $secrets)?->accounts());
        $lower = new InboundRequest(
            'POST',
            '',
            ['sha_sign' => strtolower((string) $request->fields['sha_sign'])] + $request->fields
        );
        self::assertSame([7], $adapter->verify($lower, $secrets)?->accounts(), 'hex is hex in either case');
        $changed = new InboundRequest('POST', '', ['transaction_amount' => '1.00'] + $request->fields);
        self::assertNull($adapter->verify($changed, $secrets));
        self::assertNull($adapter->verify(self::signed(self::payment(), 'a-third-passphrase'), $secrets));

        foreach (
            [
            'no sha_sign' => self::payment(),
            'no form fields' => [],
            'as a list' => ['event' => ['x']],
            ] as $said => $fields
        ) {
            $refusal = self::refusal(static fn () => $adapter->verify(
                new InboundRequest('POST', '', $fields),
                $secrets
            ));
            self::assertStringContainsString($said, $refusal->getMessage());
        }
    }

    public function testAPaymentIsASaleAndALaterOneARebill(): void
    {
        $sale = self::read(self::payment(), $adapter);
        self::assertSame(['sale', '900001', null, '97.00', 'EUR', 42], self::said($sale));
        self::assertNull($sale->occurredAt, 'transaction_processed_at states no zone');
        self::assertSame([
            ['payment:PAYID-39-22012:3323', null, '900001'], ['payment-of:273732:3323:0', null, '900001'],
            ['order:273732', 42, null],
        ], array_map(
            static fn (PaymentReference $r): array => [$r->reference, $r->click?->clickId, $r->transactionId],
            $adapter->paymentReferences()
        ));
        self::assertSame('sale', self::read(self::payment(['pay_sequence_no' => '1']))->kind->value);
        self::assertSame('rebill', self::read(self::payment(['pay_sequence_no' => '2']))->kind->value);
        self::assertSame('ignored', self::read(self::payment(['transaction_amount' => '0.00']))->kind->value);
    }

    /** A refund carries an id of its own; which sale it takes back is looked up, and named by its payment without one. */
    public function testARefundAndAChargebackTakeBackWhatTheyState(): void
    {
        $refund = [
            'event' => 'on_refund',
            'transaction_id' => '900007',
            'transaction_amount' => '-97.00',
            'custom' => '',
        ];
        self::assertSame(
            ['refund', '900007', 'PAYID-39-22012', '97.00', 'EUR', null],
            self::said(self::read(self::payment($refund)))
        );
        self::assertSame(['chargeback', '900007', 'PAYID-39-22012', '40.00', 'EUR', null], self::said(self::read(
            self::payment(['event' => 'on_chargeback', 'transaction_amount' => '40.00', 'custom' => 'odd'] + $refund)
        )));
    }

    public function testATestAndAnEventThatMovesNoMoneyRecordNothing(): void
    {
        self::assertSame('test', self::read(['event' => 'connection_test', 'api_mode' => 'live'])->kind->value);
        self::assertSame('test', self::read(self::payment(['api_mode' => 'test']), $adapter)->kind->value);
        self::assertSame([], $adapter->paymentReferences());
        foreach (['on_payment_missed', 'on_rebill_cancelled', 'on_affiliation', 'eticket'] as $event) {
            self::assertSame('ignored', self::read(self::payment(['event' => $event]))->kind->value);
        }
    }

    public function testAFieldItCannotReadIsRefusedByName(): void
    {
        foreach (
            [['event' => ''], ['api_mode' => 'Live'], ['transaction_id' => ''], ['order_id' => 'a b'],
            ['payment_id' => ''],
                ['product_id' => '12a'], ['pay_sequence_no' => 'first'], ['transaction_amount' => '97,00'],
                ['transaction_amount' => '-97.00'], ['transaction_amount' => ''], ['transaction_currency' => 'EURO'],
                ['custom' => '[[subid]]']] as $o
        ) {
            $refusal = self::refusal(static fn () => self::read(self::payment($o)));
            self::assertSame(OutcomeKind::MALFORMED, $refusal->outcome->kind);
            self::assertStringContainsString((string) array_key_first($o), $refusal->getMessage());
        }
    }

    /** Anything but OK is sent again for ten days: a refusal a retry cannot change is not. */
    public function testWhatIsSentAgain(): void
    {
        $adapter = new Digistore24Adapter();
        foreach (
            [
            OutcomeKind::MALFORMED,
            OutcomeKind::NO_CLICK,
            OutcomeKind::UNKNOWN_CLICK,
            OutcomeKind::CURRENCY_MISMATCH,
            ] as $kind
        ) {
            self::assertSame(200, $adapter->deliveryStatus($kind));
        }
        self::assertSame(403, $adapter->deliveryStatus(OutcomeKind::UNVERIFIED));
        self::assertSame(500, $adapter->deliveryStatus(OutcomeKind::FAILED));
    }

    public function testThePassphraseIsOneBothSidesCanHold(): void
    {
        self::assertSame(self::PASSPHRASE, Digistore24Passphrase::parse(' ' . self::PASSPHRASE . "\n"));
        self::assertSame('', Digistore24Passphrase::parse(' '));
        foreach (['short-1', 'two words here', 'schlüsselwort', str_repeat('x', 251)] as $raw) {
            try {
                Digistore24Passphrase::parse($raw);
                self::fail('accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('8 to 250', $e->getMessage());
                self::assertStringNotContainsString($raw, $e->getMessage());
            }
        }
    }
}
