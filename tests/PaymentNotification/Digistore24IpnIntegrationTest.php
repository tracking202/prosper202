<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use PHPUnit\Framework\TestCase;
use Prosper202\PaymentNotification\Digistore24\Digistore24Adapter;
use Prosper202\PaymentNotification\Digistore24\Digistore24Passphrase;
use Prosper202\PaymentNotification\Outcome;
use Prosper202\PaymentNotification\Receiver;

/**
 * Digistore24's IPN end to end on a real server: the sealed passphrase, the
 * signature, which sale a refund names, and the rows the real writer leaves.
 *
 * @group integration
 */
final class Digistore24IpnIntegrationTest extends TestCase
{
    use SellerFixture;

    private const ACCOUNT = 991901;
    private const OTHER = 991902;
    private const CAMPAIGN = 991961;
    private const OTHER_CAMPAIGN = 991962;
    private const CLICK = 99190101;
    private const SECOND_CLICK = 99190102;
    private const OTHER_CLICK = 99190111;
    private const SECRET_NAME = Digistore24Passphrase::NAME;

    private int $status = 0;

    /** @param array<string, string> $fields */
    private function send(array $fields, string $passphrase = Digistore24AdapterTest::PASSPHRASE): Outcome
    {
        $receiver = new Receiver(new Digistore24Adapter(self::requireScratch()), self::requireScratch());
        $outcome = $receiver->receive(Digistore24AdapterTest::signed(
            Digistore24AdapterTest::payment($fields + [
                'transaction_currency' => 'USD',
                'custom' => (string) self::CLICK,
            ]),
            $passphrase
        ));
        $this->status = $receiver->status($outcome);

        return $outcome;
    }

    public function testAPaymentIsRecordedOnceAndItsRefundTakesItBack(): void
    {
        self::secret(self::ACCOUNT, Digistore24AdapterTest::PASSPHRASE);
        self::assertOutcome('recorded', $this->send([]));
        self::assertOutcome('duplicate', $this->send([]));
        self::assertSame('97.00', self::value());

        $refund = [
            'event' => 'on_refund',
            'transaction_id' => '900007',
            'transaction_amount' => '-30.00',
            'custom' => '',
        ];
        self::assertOutcome('reversed', $this->send($refund));
        self::assertOutcome('duplicate', $this->send($refund));
        self::assertSame('67.00', self::value());
        self::assertOutcome('reversed', $this->send(
            ['event' => 'on_chargeback', 'transaction_id' => '900008', 'transaction_amount' => '67.00'] + $refund
        ));
        self::assertSame('0.00', self::value());
    }

    /** The refund names a payment id of its own: the order and the payment's place in it say which sale. */
    public function testARefundIsFoundByItsOrderWhenItsPaymentIdIsAnother(): void
    {
        self::secret(self::ACCOUNT, Digistore24AdapterTest::PASSPHRASE);
        $this->send(['pay_sequence_no' => '1']);
        self::assertOutcome(
            'recorded',
            $this->send([
                'pay_sequence_no' => '2',
                'payment_id' => 'PAYID-2',
                'transaction_id' => '900002',
                'custom' => '',
            ])
        );
        self::assertSame('194.00', self::value(), 'a rebill that names no click counts on its order\'s');

        self::assertOutcome('reversed', $this->send(['event' => 'on_refund', 'transaction_id' => '900009',
            'payment_id' => 'PAYID-9', 'pay_sequence_no' => '2']));
        self::assertSame(
            [['900001', '0'], ['900002', '0'], ['900002', '1']],
            array_map(static fn (array $r): array => [$r[1], $r[3]], self::conversions())
        );
    }

    public function testEachProductOfAnOrderIsASaleOfItsOwnAndIsRefundedAlone(): void
    {
        self::secret(self::ACCOUNT, Digistore24AdapterTest::PASSPHRASE);
        $this->send([]);
        self::assertOutcome(
            'recorded',
            $this->send(['product_id' => '4000', 'transaction_id' => '900002', 'transaction_amount' => '20.00'])
        );
        self::assertOutcome('reversed', $this->send(['event' => 'on_refund', 'product_id' => '4000',
            'transaction_id' => '900003',
            'transaction_amount' => '20.00']));
        self::assertSame('97.00', self::value());
        self::assertSame(
            [['900001', '0'], ['900002', '0'], ['900002', '1']],
            array_map(
                static fn (array $r): array => [$r[1], $r[3]],
                self::conversions()
            ),
            'the product refunded is the one'
        );
    }

    public function testWhatIsRefusedForGoodIsAnsweredOkAndListedAsRefused(): void
    {
        self::secret(self::ACCOUNT, Digistore24AdapterTest::PASSPHRASE);
        self::assertOutcome(
            'no_click',
            $this->send(['event' => 'on_refund', 'payment_id' => 'PAYID-0', 'order_id' => '1'])
        );
        self::assertSame(200, $this->status);
        self::assertOutcome('unknown_click', $this->send(['custom' => (string) self::OTHER_CLICK]));
        self::assertSame(200, $this->status);
        self::assertOutcome('malformed', $this->send(['custom' => 'spring-sale']));
        self::assertSame(200, $this->status);
        self::assertOutcome('test', $this->send(['event' => 'connection_test']));
        self::assertOutcome('unverified', $this->send([], 'another-passphrase'));
        self::assertSame(403, $this->status);
        self::assertSame([], self::conversions());
        $logged = self::read(
            'SELECT outcome, fields FROM 202_inbound_log WHERE user_id = '
            . self::ACCOUNT
            . ' ORDER BY inbound_id'
        );
        self::assertSame(['no_click', 'unknown_click', 'malformed', 'test'], array_column($logged, 0));
        foreach ($logged as [, $fields]) {
            self::assertStringNotContainsString('buyer@', (string) $fields);
            self::assertMatchesRegularExpression('/"sha_sign":"\[redacted\]"/', (string) $fields);
        }
    }

    public function testAnotherAccountsOrderIsNotTouched(): void
    {
        self::secret(self::ACCOUNT, Digistore24AdapterTest::PASSPHRASE);
        self::secret(self::OTHER, 'another-passphrase');
        $this->send([]);
        self::assertOutcome(
            'no_click',
            $this->send(['event' => 'on_refund', 'transaction_id' => '900007'], 'another-passphrase')
        );
        self::assertSame('97.00', self::value());
    }
}
