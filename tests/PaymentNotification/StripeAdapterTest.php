<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\Notification;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\PaymentReference;
use Prosper202\PaymentNotification\Refusal;
use Prosper202\PaymentNotification\Stripe\StripeAdapter;
use Prosper202\PaymentNotification\Stripe\StripeAmount;
use Prosper202\PaymentNotification\Stripe\StripeWebhookSecrets;

/**
 * How StripeAdapter verifies a webhook and reads it. The database half is
 * StripeWebhookIntegrationTest's.
 */
final class StripeAdapterTest extends TestCase
{
    public const SECRET = 'whsec_P202testSigningSecretNumberOne';
    private const OTHER = 'whsec_P202testSigningSecretNumberTwo';
    public const NOW = 1766750000;

    /** @param array<string, mixed> $object */
    public static function event(string $type, array $object, bool $live = true, int $at = self::NOW): string
    {
        return json_encode([
            'id' => 'evt_1Abc', 'object' => 'event', 'api_version' => '2025-09-30.clover', 'created' => $at,
            'livemode' => $live, 'type' => $type, 'data' => ['object' => $object],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function session(array $overrides = []): array
    {
        return $overrides + [
            'id' => 'cs_live_a1', 'object' => 'checkout.session', 'mode' => 'payment', 'payment_status' => 'paid',
            'amount_total' => 4700, 'currency' => 'usd', 'client_reference_id' => 'p202_42', 'payment_intent' => 'pi_1',
            'invoice' => null, 'subscription' => null, 'metadata' => [],
            'customer_details' => ['email' => 'buyer@example.com'],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function invoice(array $overrides = []): array
    {
        return $overrides + [
            'id' => 'in_1', 'object' => 'invoice', 'amount_paid' => 2900, 'currency' => 'usd',
            'billing_reason' => 'subscription_cycle', 'metadata' => [],
            'parent' => ['type' => 'subscription_details',
                'subscription_details' => ['subscription' => 'sub_1', 'metadata' => []]],
            'status_transitions' => ['paid_at' => self::NOW - 60],
        ];
    }

    public static function request(string $body, string $signature): InboundRequest
    {
        return new InboundRequest(
            'POST',
            'application/json; charset=utf-8',
            [],
            '203.0.113.9',
            '203.0.113.9',
            'Stripe/1.0 (+https://stripe.com/docs/webhooks)',
            $body,
            ['stripe-signature' => $signature]
        );
    }

    private static function read(string $body, ?StripeAdapter &$adapter = null): Notification
    {
        $adapter = new StripeAdapter(null, self::NOW);
        $request = self::request($body, StripeAdapter::sign($body, self::SECRET, self::NOW));
        self::assertNotNull($adapter->verify($request, [7 => [self::SECRET]]));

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

    /** The signature by Stripe's description, worked out here without the adapter. */
    public function testItVerifiesTheRawBodyWithAnyOfTheAccountsSecrets(): void
    {
        $body = self::event('checkout.session.completed', self::session());
        $good = hash_hmac('sha256', self::NOW . '.' . $body, self::OTHER);
        $secrets = [7 => [self::SECRET, self::OTHER], 8 => [self::SECRET]];
        $verify = static fn (string $header, string $sent = ''): ?array => (new StripeAdapter(null, self::NOW))
            ->verify(self::request($sent !== '' ? $sent : $body, $header), $secrets)?->accounts();

        self::assertSame([7], $verify('t=' . self::NOW . ",v1=$good,v0=" . str_repeat('0', 64)));
        // While a secret is rolled Stripe signs with both.
        self::assertSame([7], $verify('t=' . self::NOW . ',v1=' . str_repeat('a', 64) . ",v1=$good"));
        self::assertNull($verify('t=' . self::NOW . ",v1=$good", $body . ' '), 'another body');
        self::assertNull($verify('t=' . (self::NOW - 1) . ",v1=$good"), 'another time');
        foreach (['', "v1=$good", 't=' . self::NOW, 't=' . self::NOW . ",v0=$good"] as $header) {
            $refusal = self::refusal(static fn () => $verify($header));
            self::assertSame(OutcomeKind::UNVERIFIED, $refusal->outcome->kind);
            self::assertStringContainsString('carries no Stripe-Signature header', $refusal->getMessage());
        }
    }

    public function testACopySentLaterIsRefusedAndAServersSlowClockIsNot(): void
    {
        $body = self::event('checkout.session.completed', self::session());
        $verify = static fn (int $signed): mixed => (new StripeAdapter(null, self::NOW))
            ->verify(self::request($body, StripeAdapter::sign($body, self::SECRET, $signed)), [7 => [self::SECRET]]);

        self::assertNotNull($verify(self::NOW - 300));
        self::assertNotNull($verify(self::NOW + 4000));
        $refusal = self::refusal(static fn () => $verify(self::NOW - 301));
        self::assertSame(OutcomeKind::UNVERIFIED, $refusal->outcome->kind);
        self::assertStringContainsString('more than 5 minutes ago', $refusal->getMessage());
    }

    public function testAOneTimePaymentIsASaleUnderItsPaymentIntent(): void
    {
        $sale = self::read(self::event('checkout.session.completed', self::session()), $adapter);

        self::assertSame(['sale', 'pi_1', null, '47.00', 'USD', 42], self::said($sale));
        self::assertSame(self::NOW, $sale->occurredAt);
        self::assertSame([], $adapter->paymentReferences());
        self::assertSame(['type' => 'checkout.session.completed', 'event_id' => 'evt_1Abc'], $adapter->logFields());
        self::assertSame(['sale', 'pi_1', null, '47.00', 'USD', 42], self::said(self::read(
            self::event('checkout.session.async_payment_succeeded', self::session())
        )));
    }

    /** A seller puts ids of their own in client_reference_id: a number there is not a click. */
    public function testOnlyAMarkedReferenceNamesAClick(): void
    {
        $click = static fn (array $o): ?int => self::read(self::event(
            'checkout.session.completed',
            self::session($o)
        ))->clickId;

        self::assertNull($click(['client_reference_id' => '42']));
        self::assertNull($click(['client_reference_id' => null]));
        self::assertSame(43, $click(['client_reference_id' => 'customer-9', 'metadata' => ['t202subid' => '43']]));
        self::assertSame(43, $click(['metadata' => ['t202subid' => ' 43 ']]), 'metadata is read first');
        foreach (['p202_', 'p202_abc', 'p202_0', 'p202_[[subid]]'] as $reference) {
            $refusal = self::refusal(static fn () => $click(['client_reference_id' => $reference]));
            self::assertSame(OutcomeKind::MALFORMED, $refusal->outcome->kind);
            self::assertStringContainsString('client_reference_id is "', $refusal->getMessage());
        }
    }

    public function testACheckoutThatPaidNothingIsNoSale(): void
    {
        foreach (
            [['payment_status' => 'unpaid'], ['payment_status' => 'no_payment_required', 'amount_total' => 0],
                ['amount_total' => 0, 'payment_intent' => null], ['mode' => 'setup', 'amount_total' => null]] as $o
        ) {
            self::assertSame(
                'ignored',
                self::read(self::event('checkout.session.completed', self::session($o)))->kind->value
            );
        }
    }

    public function testASubscriptionsFirstPaymentIsItsInvoicesAndItsClickIsKept(): void
    {
        $o = ['mode' => 'subscription', 'payment_intent' => null, 'invoice' => 'in_1', 'subscription' => 'sub_1'];
        $sale = self::read(self::event('checkout.session.completed', self::session($o)), $adapter);
        self::assertSame(['sale', 'in_1', null, '47.00', 'USD', 42], self::said($sale));
        self::assertSame([['sub_1', 42, null]], self::references($adapter));

        $trial = self::session(['payment_status' => 'no_payment_required', 'amount_total' => 0] + $o);
        self::assertSame(
            'ignored',
            self::read(self::event('checkout.session.completed', $trial), $adapter)->kind->value
        );
        self::assertSame([['sub_1', 42, null]], self::references($adapter), 'its first payment comes after the trial');
    }

    public function testAnInvoiceIsASaleOrARebillAndOneOfNoSubscriptionIsNeither(): void
    {
        $first = self::invoice(['billing_reason' => 'subscription_create',
            'parent' => ['type' => 'subscription_details',
            'subscription_details' => ['subscription' => 'sub_1', 'metadata' => ['t202subid' => '42']]]]);
        $sale = self::read(self::event('invoice.paid', $first));
        self::assertSame(['sale', 'in_1', null, '29.00', 'USD', 42], self::said($sale));
        self::assertSame(self::NOW - 60, $sale->occurredAt);
        self::assertSame('rebill', self::read(self::event('invoice.paid', self::invoice()))->kind->value);
        self::assertSame(
            'ignored',
            self::read(self::event('invoice.paid', self::invoice(['parent' => null])))->kind->value
        );
        self::assertSame(
            'ignored',
            self::read(self::event('invoice.paid', self::invoice(['amount_paid' => 0])))->kind->value
        );
    }

    /** Before API version 2025-03-31 the invoice named its subscription and its payment itself. */
    public function testAnOlderInvoiceIsReadToo(): void
    {
        $older = ['parent' => null, 'subscription' => 'sub_1', 'payment_intent' => 'pi_9', 'charge' => 'ch_9',
            'subscription_details' => ['metadata' => ['t202subid' => '42']]];
        self::assertSame(
            ['rebill', 'in_1', null, '29.00', 'USD', 42],
            self::said(self::read(self::event('invoice.paid', self::invoice($older)), $adapter))
        );
        self::assertSame([['pi_9', null, 'in_1'], ['ch_9', null, 'in_1']], self::references($adapter));
    }

    public function testAnInvoicesPaymentIsKeptAndIsNoSale(): void
    {
        $payment = ['id' => 'inpay_1', 'invoice' => 'in_1', 'amount_paid' => 2900, 'currency' => 'usd',
            'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_9']];
        self::assertSame('ignored', self::read(self::event('invoice_payment.paid', $payment), $adapter)->kind->value);
        self::assertSame([['pi_9', null, 'in_1']], self::references($adapter));
    }

    public function testAPaymentTheSellersCodeMakesIsASaleWhenItNamesAClick(): void
    {
        $payment = [
            'id' => 'pi_5',
            'amount_received' => 1500,
            'currency' => 'eur',
            'metadata' => ['t202subid' => '42'],
        ];
        self::assertSame(
            ['sale', 'pi_5', null, '15.00', 'EUR', 42],
            self::said(self::read(self::event('payment_intent.succeeded', $payment)))
        );
        foreach ([['metadata' => []], ['invoice' => 'in_1']] as $o) {
            self::assertSame(
                'ignored',
                self::read(self::event('payment_intent.succeeded', $o + $payment))->kind->value
            );
        }
    }

    public function testARefundCountsOnceItSucceedsAndIsUndoneWhenItFails(): void
    {
        $refund = ['id' => 're_1', 'amount' => 1000, 'currency' => 'usd', 'payment_intent' => 'pi_1',
            'charge' => 'ch_1',
            'status' => 'succeeded', 'created' => self::NOW - 5];
        self::assertSame(
            ['refund', 're_1', 'pi_1', '10.00', 'USD', null],
            self::said(self::read(self::event('refund.created', $refund)))
        );
        foreach (['pending', 'requires_action'] as $status) {
            self::assertSame(
                'ignored',
                self::read(self::event('refund.created', ['status' => $status] + $refund))->kind->value
            );
        }
        foreach (['failed', 'canceled'] as $status) {
            $undone = self::read(self::event('refund.failed', ['status' => $status] + $refund), $adapter);
            self::assertSame(['restored', 're_1', 'pi_1', null, null, null], self::said($undone));
            self::assertSame([['undone:re_1', null, 'pi_1']], self::references($adapter));
        }
        self::assertStringContainsString('status is not one', self::refusal(static fn () =>
            self::read(self::event('refund.updated', ['status' => 'odd'] + $refund)))->getMessage());
        self::assertStringContainsString('names neither', self::refusal(static fn () =>
            self::read(self::event(
                'refund.updated',
                ['payment_intent' => null, 'charge' => null] + $refund
            )))->getMessage());
    }

    public function testADisputeCountsWhenTheMoneyMoves(): void
    {
        $dispute = [
            'id' => 'du_1',
            'amount' => 4700,
            'currency' => 'usd',
            'payment_intent' => 'pi_1',
            'charge' => 'ch_1',
        ];
        self::assertSame(
            ['chargeback', 'du_1', 'pi_1', '47.00', 'USD', null],
            self::said(self::read(self::event('charge.dispute.funds_withdrawn', $dispute)))
        );
        self::assertSame(
            ['restored', 'du_1', 'pi_1', null, null, null],
            self::said(self::read(self::event('charge.dispute.funds_reinstated', $dispute)))
        );
        self::assertSame('ignored', self::read(self::event('charge.dispute.created', $dispute), $adapter)->kind->value);
        self::assertStringContainsString('funds_withdrawn', $adapter->ignoredNote(self::request('', '')));
    }

    /** A refund whose sale is not on file may have overtaken it; nothing else a retry cannot change is sent again. */
    public function testWhatStripeIsAnsweredWith(): void
    {
        $refund = [
            'id' => 're_1',
            'amount' => 1000,
            'currency' => 'usd',
            'payment_intent' => 'pi_1',
            'status' => 'succeeded',
        ];
        self::read(self::event('refund.created', ['created' => self::NOW - 3599] + $refund), $fresh);
        self::assertSame(404, $fresh->deliveryStatus(OutcomeKind::NO_CLICK));
        self::assertSame(404, $fresh->deliveryStatus(OutcomeKind::NOTHING_TO_REVERSE));
        self::assertSame(200, $fresh->deliveryStatus(OutcomeKind::CONFLICT));
        self::read(self::event('refund.created', ['created' => self::NOW - 3600] + $refund), $old);
        self::assertSame(200, $old->deliveryStatus(OutcomeKind::NO_CLICK));
        self::read(self::event('invoice.paid', self::invoice()), $rebill);
        self::assertSame(200, $rebill->deliveryStatus(OutcomeKind::NO_CLICK));
        self::assertSame(200, $rebill->deliveryStatus(OutcomeKind::MALFORMED));
        self::assertSame(403, $rebill->deliveryStatus(OutcomeKind::UNVERIFIED));
        self::assertSame(500, $rebill->deliveryStatus(OutcomeKind::FAILED));
        self::assertSame(503, $rebill->deliveryStatus(OutcomeKind::UPGRADE_PENDING));
    }

    public function testATestModeEventIsATestWhateverItHolds(): void
    {
        self::assertSame(
            'test',
            self::read(self::event('checkout.session.completed', self::session(), live: false), $adapter)->kind->value
        );
        self::assertSame([], $adapter->paymentReferences());
        self::assertSame('test', self::read(self::event('invoice.paid', [], live: false))->kind->value);
        self::assertSame('ignored', self::read(self::event('customer.created', ['id' => 'cus_1']))->kind->value);
    }

    public function testABodyItCannotReadIsRefusedNamingWhy(): void
    {
        $event = static fn (array $o): string => json_encode($o + [
            'id' => 'evt_1', 'type' => 'checkout.session.completed', 'created' => self::NOW, 'livemode' => true,
            'data' => ['object' => self::session()],
        ], JSON_THROW_ON_ERROR);
        $cases = [
            'is not a JSON object' => ['', '[]', '"x"', '{'],
            'thin events' => [json_encode(['object' => 'v2.core.event', 'type' => 'x'], JSON_THROW_ON_ERROR)],
            'no type or no data.object' => [$event(['data' => []]), $event(['type' => ''])],
            'livemode is not true or false' => [$event(['livemode' => 'true']), $event(['livemode' => null])],
            'created is not a Unix time' => [$event(['created' => '2026'])],
            'amount_total is not a whole number' => array_map(
                static fn (mixed $a): string => self::event(
                    'checkout.session.completed',
                    self::session(['amount_total' => $a])
                ),
                ['4700', 47.5, -1, null]
            ),
            'currency is not an ISO 4217 code' => [
                self::event('checkout.session.completed', self::session(['currency' => 'dollars'])),
            ],
            'at most 999999.99' => [self::event(
                'checkout.session.completed',
                self::session(['amount_total' => 100000000])
            )],
            'carries no payment_intent' => [
                self::event('checkout.session.completed', self::session(['payment_intent' => null])),
            ],
        ];
        foreach ($cases as $said => $bodies) {
            foreach ($bodies as $body) {
                $refusal = self::refusal(static fn () => self::read($body));
                self::assertSame(OutcomeKind::MALFORMED, $refusal->outcome->kind, $body);
                self::assertStringContainsString($said, $refusal->getMessage(), $body);
            }
        }
    }

    /** docs.stripe.com/currencies: the ones without decimals, with three, and Stripe's own exceptions. */
    public function testAmountsAreReadInTheirCurrencysSmallestUnit(): void
    {
        foreach (
            [['USD', 5, '0.05'], ['USD', 4700, '47.00'], ['JPY', 500, '500'], ['KRW', 1, '1'], ['CLP', 9900, '9900'],
                ['MGA', 500, '500'], ['KWD', 5120, '5.120'], ['ISK', 50000, '500.00'], ['UGX', 50000, '500.00'],
                ['HUF', 100000, '1000.00'], ['TWD', 80045, '800.45'], ['ZZZ', 100, '1.00']] as [
                    $currency,
                    $amount,
                    $decimal,
                ]
        ) {
            self::assertSame($decimal, StripeAmount::decimal($amount, $currency), $currency);
        }
    }

    public function testTheStoredSecretsAreAListAndAMistakeIsNamedByItsPlace(): void
    {
        $both = self::SECRET . "\n" . self::OTHER;
        foreach ([' ', ',', ", \n", "\r\n"] as $between) {
            self::assertSame($both, StripeWebhookSecrets::parse(' ' . self::SECRET . $between . self::OTHER . ' '));
        }
        self::assertSame(self::SECRET, StripeWebhookSecrets::parse(self::SECRET . ' ' . self::SECRET));
        self::assertSame('', StripeWebhookSecrets::parse('  '));
        self::assertSame([self::SECRET, self::OTHER], StripeWebhookSecrets::stored($both));
        self::assertSame([], StripeWebhookSecrets::stored('sk_live_123'));
        $eleven = implode(' ', array_map(static fn (int $i): string => self::SECRET . $i, range(10, 20)));
        foreach (
            ['sk_live_51AbcdefGhijklmnop' => 'That is not a Stripe signing secret',
            self::SECRET . self::OTHER => 'That is not',
                self::SECRET
                    . ' rk_live_123' => 'Secret 2 is not', $eleven => 'At most 10 signing secrets'] as $raw => $said
        ) {
            try {
                StripeWebhookSecrets::parse($raw);
                self::fail('accepted: ' . $said);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($said, $e->getMessage());
                self::assertStringNotContainsString('live_', $e->getMessage());
                self::assertStringNotContainsString('P202test', $e->getMessage());
            }
        }
    }

    public function testParseReadsOnlyWhatWasVerified(): void
    {
        $body = self::event('checkout.session.completed', self::session());
        $this->expectException(\LogicException::class);
        (new StripeAdapter(null, self::NOW))->parse(self::request($body, ''));
    }

    /** @return list<array{string, ?int, ?string}> */
    private static function references(StripeAdapter $adapter): array
    {
        return array_map(
            static fn (PaymentReference $r): array => [$r->reference, $r->click?->clickId, $r->transactionId],
            $adapter->paymentReferences()
        );
    }
}
