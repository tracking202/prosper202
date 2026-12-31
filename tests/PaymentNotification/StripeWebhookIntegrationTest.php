<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use PHPUnit\Framework\TestCase;
use Prosper202\PaymentNotification\HeldReplay;
use Prosper202\PaymentNotification\Outcome;
use Prosper202\PaymentNotification\PaymentReferences;
use Prosper202\PaymentNotification\Receiver;
use Prosper202\PaymentNotification\Stripe\StripeAdapter;
use Prosper202\PaymentNotification\Stripe\StripeWebhookSecrets;

/**
 * Stripe's webhooks end to end on a real server: the sealed secrets, the
 * signature, what each id stands for, and the rows the real writer leaves.
 *
 * @group integration
 */
final class StripeWebhookIntegrationTest extends TestCase
{
    use SellerFixture;

    private const ACCOUNT = 991801;
    private const OTHER = 991802;
    private const CAMPAIGN = 991861;
    private const OTHER_CAMPAIGN = 991862;
    private const CLICK = 99180101;
    private const SECOND_CLICK = 99180102;
    private const OTHER_CLICK = 99180111;
    private const SECRET_NAME = StripeWebhookSecrets::NAME;

    private const FIRST = StripeAdapterTest::SECRET;
    private const SECOND = 'whsec_P202testSigningSecretNumberTwo';

    private int $status = 0;

    /** @param array<string, mixed> $object */
    private function send(
        string $type,
        array $object,
        string $secret = self::FIRST,
        bool $live = true,
        int $ago = 0
    ): Outcome {
        $body = StripeAdapterTest::event($type, $object, $live, time() - $ago);
        $receiver = new Receiver(new StripeAdapter(self::requireScratch()), self::requireScratch());
        $outcome = $receiver->receive(StripeAdapterTest::request($body, StripeAdapter::sign($body, $secret, time())));
        $this->status = $receiver->status($outcome);

        return $outcome;
    }

    /**
     * @param array<string, mixed> $o
     * @return array<string, mixed>
     */
    private static function session(array $o = [], int $click = self::CLICK): array
    {
        return StripeAdapterTest::session($o + ['client_reference_id' => 'p202_' . $click]);
    }

    /** @return array<string, mixed> */
    private static function subscribed(int $click = self::CLICK): array
    {
        return self::session(['mode' => 'subscription', 'payment_intent' => null, 'invoice' => 'in_1',
            'subscription' => 'sub_1', 'amount_total' => 2900], $click);
    }

    /**
     * @param array<string, mixed> $o
     * @return array<string, mixed>
     */
    private static function refund(array $o = []): array
    {
        return $o + ['id' => 're_1', 'object' => 'refund', 'amount' => 1000, 'currency' => 'usd', 'charge' => 'ch_1',
            'payment_intent' => 'pi_1', 'status' => 'succeeded', 'created' => time()];
    }

    public function testAPaymentIsRecordedOnceAndItsRefundsTakeItBack(): void
    {
        self::secret(self::ACCOUNT, self::SECOND . "\n" . self::FIRST);
        self::assertOutcome('recorded', $this->send('checkout.session.completed', self::session()));
        self::assertOutcome('duplicate', $this->send('checkout.session.completed', self::session()));
        self::assertSame('47.00', self::value());

        self::assertOutcome('reversed', $this->send('refund.created', self::refund()));
        self::assertOutcome('duplicate', $this->send('refund.updated', self::refund()));
        self::assertSame('37.00', self::value());
        self::assertOutcome(
            'reversed',
            $this->send('refund.created', self::refund(['id' => 're_2', 'amount' => 3700]))
        );
        self::assertSame('0.00', self::value());
        self::assertSame(['pi_1', 'pi_1', 'pi_1'], array_column(self::conversions(), 1));
        self::assertSame(['stripe'], array_values(array_unique(array_column(self::read('SELECT source FROM'
            . ' 202_conversion_logs WHERE user_id = ' . self::ACCOUNT), 0))));
    }

    /** A reference of the seller's own names no click, and the answer says what a click's looks like. */
    public function testAReferenceWithoutThePrefixIsTheSellersOwn(): void
    {
        self::secret(self::ACCOUNT, self::FIRST);
        foreach (['cart-77', (string) self::CLICK] as $own) {
            $outcome = $this->send('checkout.session.completed', self::session(['client_reference_id' => $own]));
            self::assertOutcome('no_click', $outcome);
            self::assertStringContainsString('carries no client_reference_id starting with p202_ (the Payment Link'
                . ' had no client_reference_id=p202_[[subid]])', $outcome->message);
        }
        $forged = $this->send('checkout.session.completed', self::session(), 'whsec_someoneElsesSigningSecret01');
        self::assertStringContainsString(
            'does not verify with any Stripe webhook signing secret stored in',
            $forged->message
        );
        self::assertSame([], self::conversions());
    }

    /** What the buyer or the secret is never reaches the inbound log; the event's type and id do. */
    public function testTheLogKeepsTheEventAndNotTheBuyer(): void
    {
        self::secret(self::ACCOUNT, self::FIRST);
        $this->send('checkout.session.completed', self::session());
        [$row] = self::read('SELECT endpoint, outcome, transaction_id, fields FROM 202_inbound_log WHERE user_id = '
            . self::ACCOUNT);
        self::assertSame(['stripe', 'recorded', 'pi_1'], array_slice($row, 0, 3));
        self::assertSame(
            ['type' => 'checkout.session.completed', 'event_id' => 'evt_1Abc'],
            json_decode((string) $row[3], true, 8, JSON_THROW_ON_ERROR)
        );
        self::assertStringNotContainsString('buyer@', (string) file_get_contents($this->log));
        self::assertStringNotContainsString('whsec_', (string) file_get_contents($this->log));
    }

    public function testARenewalCountsOnTheSubscriptionsClickInWhicheverOrderItsEventsCome(): void
    {
        self::secret(self::ACCOUNT, self::FIRST);
        $first = StripeAdapterTest::invoice(['billing_reason' => 'subscription_create']);
        self::assertOutcome('no_click', $this->send('invoice.paid', $first));
        self::assertSame(200, $this->status, 'the checkout names the click');
        self::assertOutcome('recorded', $this->send('checkout.session.completed', self::subscribed()));
        self::assertOutcome('duplicate', $this->send('invoice.paid', $first));

        self::assertOutcome('recorded', $this->send('invoice.paid', StripeAdapterTest::invoice(['id' => 'in_2'])));
        self::assertSame('58.00', self::value());
        // The first click named keeps the subscription.
        $this->send(
            'checkout.session.completed',
            ['payment_status' => 'unpaid'] + self::subscribed(self::SECOND_CLICK)
        );
        self::assertOutcome('recorded', $this->send('invoice.paid', StripeAdapterTest::invoice(['id' => 'in_3'])));
        self::assertSame('87.00', self::value());
        self::assertSame('0.00', self::value(self::SECOND_CLICK));
    }

    public function testASubscriptionsRefundNamesItsPaymentAndTakesItsInvoiceBack(): void
    {
        self::secret(self::ACCOUNT, self::FIRST);
        $this->send('checkout.session.completed', self::subscribed());
        $refund = self::refund(['payment_intent' => 'pi_9', 'charge' => 'ch_9', 'amount' => 2900]);
        self::assertOutcome('no_click', $this->send('refund.created', $refund));
        self::assertSame(404, $this->status, 'the event that says which invoice it paid may be on its way');

        self::assertOutcome('ignored', $this->send('invoice_payment.paid', ['id' => 'inpay_1', 'invoice' => 'in_1',
            'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_9']]));
        self::assertOutcome('reversed', $this->send('refund.created', $refund));
        self::assertSame('0.00', self::value());
    }

    /** A one-time checkout can make an invoice, whose payment is still the checkout's sale. */
    public function testARefundOfACheckoutThatMadeAnInvoiceFindsTheSale(): void
    {
        self::secret(self::ACCOUNT, self::FIRST);
        $this->send('checkout.session.completed', self::session(['invoice' => 'in_7']));
        $this->send('invoice_payment.paid', ['id' => 'inpay_7', 'invoice' => 'in_7',
            'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_1']]);
        self::assertOutcome('reversed', $this->send('refund.created', self::refund()));
        self::assertSame('37.00', self::value());
    }

    public function testMoneyThatComesBackPutsTheSaleBack(): void
    {
        self::secret(self::ACCOUNT, self::FIRST);
        $this->send('checkout.session.completed', self::session());
        $dispute = [
            'id' => 'du_1',
            'amount' => 4700,
            'currency' => 'usd',
            'payment_intent' => 'pi_1',
            'charge' => 'ch_1',
        ];
        self::assertOutcome('reversed', $this->send('charge.dispute.funds_withdrawn', $dispute));
        self::assertSame('0.00', self::value());
        self::assertOutcome('restored', $this->send('charge.dispute.funds_reinstated', $dispute));
        self::assertSame(200, $this->status);
        self::assertSame('47.00', self::value());
        self::assertOutcome('duplicate', $this->send('charge.dispute.funds_reinstated', $dispute));
        self::assertOutcome('ignored', $this->send('charge.dispute.funds_withdrawn', $dispute));
        self::assertSame('47.00', self::value(), 'one undone does not count when it is sent again');

        // A refund that failed before Prosper202 heard that it had succeeded.
        self::assertOutcome('ignored', $this->send('refund.failed', self::refund(['status' => 'failed'])));
        self::assertOutcome('ignored', $this->send('refund.updated', self::refund()));
        self::assertSame('47.00', self::value());
    }

    public function testAnotherAccountsClickOrSaleIsNotTouched(): void
    {
        self::secret(self::ACCOUNT, self::FIRST);
        self::secret(self::OTHER, self::SECOND);
        self::assertOutcome(
            'unknown_click',
            $this->send('checkout.session.completed', self::session([], self::OTHER_CLICK))
        );
        self::assertSame(200, $this->status);
        $this->send('checkout.session.completed', self::subscribed());
        // The other account's own Stripe names the same subscription and payment.
        self::assertOutcome(
            'no_click',
            $this->send('invoice.paid', StripeAdapterTest::invoice(['id' => 'in_2']), self::SECOND)
        );
        self::assertOutcome(
            'no_click',
            $this->send('refund.created', self::refund(['payment_intent' => 'in_1']), self::SECOND)
        );
        self::assertOutcome('ignored', $this->send(
            'charge.dispute.funds_reinstated',
            self::refund(['id' => 'du_1', 'payment_intent' => 'in_1']),
            self::SECOND
        ));
        self::assertSame('29.00', self::value());
        self::assertCount(1, self::conversions());
    }

    public function testATestAndAForgeryRecordNothing(): void
    {
        self::secret(self::ACCOUNT, self::FIRST);
        self::assertOutcome('test', $this->send('checkout.session.completed', self::subscribed(), live: false));
        self::assertOutcome('unverified', $this->send('checkout.session.completed', self::session(), self::SECOND));
        self::assertSame(403, $this->status);
        self::assertSame([], self::conversions());
        self::assertSame([], self::read('SELECT 1 FROM 202_payment_references WHERE user_id = ' . self::ACCOUNT));
    }

    /** A secret this server cannot open may be the one that signed it: a failure Stripe sends again, never "not verified". */
    public function testASecretThatCannotBeOpenedIsAFailure(): void
    {
        self::secret(self::ACCOUNT, self::FIRST);
        self::q("UPDATE 202_integration_secrets SET wrapped_key = REPEAT('A', 60) WHERE user_id = " . self::ACCOUNT);
        self::assertOutcome('failed', $this->send('checkout.session.completed', self::session()));
        self::assertSame(500, $this->status);
        self::secret(self::OTHER, self::SECOND);
        self::assertOutcome(
            'recorded',
            $this->send('checkout.session.completed', self::session([], self::OTHER_CLICK), self::SECOND)
        );
    }

    public function testAPaymentInAnotherCurrencyIsHeldWithItsRefundAndAnUndoneRefundIsDropped(): void
    {
        self::secret(self::ACCOUNT, self::FIRST);
        self::assertOutcome(
            'currency_mismatch',
            $this->send('checkout.session.completed', self::session(['currency' => 'jpy']))
        );
        self::assertSame(200, $this->status);
        self::assertOutcome('currency_mismatch', $this->send('refund.created', self::refund(['currency' => 'jpy'])));
        self::assertOutcome(
            'currency_mismatch',
            $this->send('refund.created', self::refund(['id' => 're_2', 'amount' => 700, 'currency' => 'jpy']))
        );
        self::assertSame([['sale', '4700'], ['refund', '1000'], ['refund', '700']], array_map(
            static fn (array $r): array => [$r[0], (string) (int) $r[1]],
            self::read('SELECT kind, amount FROM 202_held_payment_notifications WHERE user_id = ' . self::ACCOUNT
                . ' ORDER BY held_id')
        ));
        $undone = $this->send('refund.failed', self::refund(['status' => 'failed', 'currency' => 'jpy']));
        self::assertOutcome('ignored', $undone);
        self::assertStringContainsString('was dropped', $undone->message);

        self::q("UPDATE 202_users_pref SET user_account_currency = 'JPY' WHERE user_id = " . self::ACCOUNT);
        $done = (new HeldReplay(self::requireScratch()))->replay(self::ACCOUNT, 'stripe');
        self::assertSame([2, 0], [$done['recorded'], $done['left']]);
        self::assertSame('4000.00', self::value());
    }

    public function testWithoutTheTableItWaitsForTheUpgrade(): void
    {
        self::secret(self::ACCOUNT, self::FIRST);
        $versions = self::read('SELECT version FROM 202_version');
        self::q('RENAME TABLE 202_payment_references TO 202_payment_references_kept');
        try {
            self::q('DELETE FROM 202_version');
            self::q("INSERT INTO 202_version SET version = '1.9.79'");
            self::assertOutcome('upgrade_pending', $this->send('checkout.session.completed', self::session()));
            self::assertSame(503, $this->status);
            self::assertSame([], self::conversions());
        } finally {
            self::q('RENAME TABLE 202_payment_references_kept TO 202_payment_references');
            self::q('DELETE FROM 202_version');
            foreach ($versions as [$version]) {
                self::q("INSERT INTO 202_version SET version = '$version'");
            }
        }
    }

    /** A payment past any refund is dropped; a subscription's click has no end. */
    public function testThePruneKeepsSubscriptions(): void
    {
        self::secret(self::ACCOUNT, self::FIRST);
        $this->send('checkout.session.completed', self::subscribed());
        $this->send('invoice_payment.paid', ['id' => 'inpay_1', 'invoice' => 'in_1',
            'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_9']]);
        $references = new PaymentReferences(new \Prosper202\Database\Connection(self::requireScratch()));
        $kept = static fn (): array => array_column(self::read('SELECT reference'
            . ' FROM 202_payment_references WHERE user_id = '
            . self::ACCOUNT . ' ORDER BY reference'), 0);
        $references->prune(time() + PaymentReferences::KEEP_SECONDS - 60);
        self::assertSame(['pi_9', 'sub_1'], $kept());
        self::assertSame(1, $references->prune(time() + PaymentReferences::KEEP_SECONDS + 60));
        self::assertSame(['sub_1'], $kept());
    }
}
