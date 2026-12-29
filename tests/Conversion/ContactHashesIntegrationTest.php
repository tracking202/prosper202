<?php

declare(strict_types=1);

namespace Tests\Conversion;

use Api\V3\Controllers\ConversionsController;
use Api\V3\Controllers\PrivacyController;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\ContactHashes;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Identity\IdentityGraph;
use Prosper202\Ltv\MysqlCustomerCrmRepository;
use Prosper202\Ltv\MysqlCustomerFieldRepository;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Privacy\PersonData;
use Tests\Apps\Android\AndroidDatabase;

/**
 * What POST /conversions takes beside the sale: its currency, and the buyer's
 * hashed email and phone, which are kept with it and go when it, its customer
 * or the visitor's consent does.
 *
 * @group integration
 */
final class ContactHashesIntegrationTest extends TestCase
{
    use AndroidDatabase {
        setUp as private databaseSetUp;
    }

    private string $email;
    private string $phone;

    protected function setUp(): void
    {
        $this->databaseSetUp();
        foreach (
            [
            '202_customers',
            '202_click_consent_refusals',
            '202_exchange_rates',
            ] as $table
        ) {
            self::fixture("TRUNCATE TABLE $table");
        }
        self::fixture('DELETE FROM 202_currency_changes WHERE user_id IN (1, 2)');
        self::fixture('DELETE FROM 202_users_pref WHERE user_id IN (1, 2)');
        self::fixture("INSERT INTO 202_users_pref SET user_id=1, user_pref_privacy='disabled',"
            . " user_account_currency='USD'");
        self::fixture("INSERT INTO 202_users_pref SET user_id=2, user_pref_privacy='disabled',"
            . " user_account_currency='USD'");
        $this->campaign(31, null);
        $this->campaign(40, null, user: 2);
        $this->click(100, 31);
        $this->click(101, 31);
        $this->click(200, 40, 2);
        $this->email = hash('sha256', 'jane@example.com');
        $this->phone = hash('sha256', '15551234567');
    }

    /** @param array<string, mixed> $body */
    private static function send(array $body, int $user = 1): array
    {
        return (new ConversionsController(self::$db, $user))->create($body + ['transaction_id' => 'ORD-1']);
    }

    /** @return array{email: list<string>, phone: list<string>} */
    private function kept(int $convId, int $user = 1): array
    {
        return ContactHashes::of($this->conn, $user, $convId);
    }

    /** @param array<string, mixed> $body */
    private function refusal(array $body): ValidationException
    {
        try {
            self::send($body);
        } catch (ValidationException $e) {
            return $e;
        }
        self::fail('it was recorded');
    }

    public function testASaleIsRecordedInTheCurrencyItNamesAndARefundInItsSalesOwn(): void
    {
        $sale = self::send(['click_id' => 100, 'payout' => 40, 'currency' => 'eur'])['data'];
        self::assertSame([40.0, 'EUR', null], [$sale['click_payout'], $sale['currency'], $sale['stated_amount']]);

        // The same request again is the same sale; another currency is not.
        self::assertTrue(self::send(['click_id' => 100, 'payout' => 40, 'currency' => 'EUR'])['duplicate']);
        $refused = $this->refusal(['click_id' => 100, 'payout' => 40, 'currency' => 'USD']);
        self::assertStringContainsString('currency recorded EUR, sent USD', $refused->getMessage());

        // 11 USD at 1.10 USD to the euro.
        self::fixture(
            "INSERT INTO 202_exchange_rates SET from_currency='EUR', to_currency='USD', rate='1.1', fetched_at="
            . time()
        );
        $refund = [
            'click_id' => 100,
            'payout' => 11,
            'currency' => 'USD',
            'status' => 'reversed',
            'reversal_id' => 'R1',
        ];
        $row = self::send($refund)['data'];
        self::assertSame(
            [-10.0, 'EUR', -11.0, 'USD'],
            [$row['click_payout'], $row['currency'], $row['stated_amount'], $row['stated_currency']]
        );
        self::assertTrue(self::send($refund)['duplicate']);
        self::assertStringContainsString('payout', $this->refusal(['payout' => 12] + $refund)->getMessage());
    }

    public function testARefundWithNoRateToItsSaleIsAskedForAgainLater(): void
    {
        self::send(['click_id' => 100, 'payout' => 40, 'currency' => 'EUR']);
        try {
            self::send(['click_id' => 100, 'payout' => 11, 'currency' => 'JPY', 'status' => 'reversed']);
            self::fail('it was recorded');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame([503, 3600], [$e->getHttpStatus(), $e->retryAfter]);
        }
        self::assertSame(1, self::rows('202_conversion_logs'));
    }

    public function testACurrencyThatIsNotOneOrNamesNoAmountIsRefused(): void
    {
        foreach (['ERU', 'eu', 978, ['EUR'], ''] as $bad) {
            self::assertArrayHasKey(
                'currency',
                $this->refusal(['click_id' => 100, 'payout' => 5, 'currency' => $bad])->getFieldErrors()
            );
        }
        self::assertArrayHasKey('currency', $this->refusal(['click_id' => 100, 'currency' => 'EUR'])->getFieldErrors());
        self::assertSame(0, self::rows('202_conversion_logs'));
    }

    public function testTheHashesAreKeptInTheOrderSentAndComparedWhenTheSaleComesAgain(): void
    {
        $google = hash('sha256', 'janedoe@gmail.com');
        $body = [
            'click_id' => 100,
            'payout' => 5,
            'hashed_email' => [$this->email, $google],
            'hashed_phone' => $this->phone,
        ];
        $id = (int) self::send($body)['data']['conv_id'];

        self::assertSame(['email' => [$this->email, $google], 'phone' => [$this->phone]], $this->kept($id));
        $reversed = ['click_id' => 101, 'transaction_id' => 'ORD-2', 'hashed_email' => [$google, $this->email]];
        self::assertSame([$google, $this->email], $this->kept((int) self::send($reversed)['data']['conv_id'])['email']);
        self::assertSame(['email' => [], 'phone' => []], $this->kept($id, 2), 'another account reads none of them');
        self::assertTrue(self::send($body)['duplicate']);
        self::assertStringContainsString(
            'hashed_email recorded another',
            $this->refusal(['hashed_email' => $google] + $body)->getMessage()
        );

        $plain = (int) self::send(['click_id' => 101, 'payout' => 5])['data']['conv_id'];
        self::assertStringContainsString(
            'hashed_phone recorded none',
            $this->refusal(['click_id' => 101, 'payout' => 5, 'hashed_phone' => $this->phone])->getMessage()
        );
        self::assertSame(['email' => [], 'phone' => []], $this->kept($plain));
    }

    public function testARefundTakesNone(): void
    {
        self::send(['click_id' => 100, 'payout' => 5]);
        $errors = $this->refusal([
            'click_id' => 100,
            'status' => 'reversed',
            'hashed_email' => $this->email,
        ])->getFieldErrors();
        self::assertSame(['hashed_email'], array_keys($errors));
    }

    public function testNoneAreKeptForAVisitorWhoRefusedAndTheAnswerSaysSo(): void
    {
        ConsentRefusal::record($this->conn, 100, time());
        $body = ['click_id' => 100, 'payout' => 5, 'hashed_email' => $this->email];
        $answer = self::send($body);

        self::assertSame('the visitor refused consent', $answer['contact_hashes_not_kept']);
        self::assertSame(0, self::rows('202_conversion_contact_hashes'));
        self::assertTrue(self::send($body)['duplicate'], 'the same request again is the same sale');
        self::assertArrayNotHasKey('contact_hashes_not_kept', self::send(['click_id' => 101] + $body));

        // A later sale's own request refuses for the click, so the earlier sale's go too.
        self::assertSame(1, self::rows('202_conversion_contact_hashes'));
        (new MysqlConversionRepository($this->conn))->record(1, [
            'click_id' => 101, 'payout' => '5', 'transaction_id' => 'ORD-2', 'source' => 'postback',
            'consent_withheld' => true,
        ], MatchMethod::CLICK_ID);
        self::assertSame(0, self::rows('202_conversion_contact_hashes'));
    }

    public function testAProposalSaysTheCurrency(): void
    {
        $planned = fn (array $more): array => (new ConversionsController(self::$db, 1))
            ->planned(['click_id' => 100] + $more);
        self::assertSame(['payout' => '5.00000', 'currency' => 'EUR'], $planned(['payout' => 5, 'currency' => 'eur']));
        self::assertSame(['payout' => '5.00000'], $planned(['payout' => 5]));
    }

    public function testTheyGoWithTheirSaleTheirClickTheirCustomerAndTheirTime(): void
    {
        $sale = fn (int $click, string $tx): int => (int) self::send(
            ['click_id' => $click, 'payout' => 5, 'transaction_id' => $tx, 'hashed_email' => $this->email]
        )['data']['conv_id'];
        [$deleted, $withdrawn, $erased, $old, $kept, $new] = [
            $sale(100, 'A'),
            $sale(101, 'B'),
            $sale(100, 'C'),
            $sale(100, 'D'),
            $sale(100, 'E'),
            $sale(100, 'F'),
        ];
        $other = (int) self::send(
            ['click_id' => 200, 'payout' => 5, 'hashed_email' => $this->email],
            2
        )['data']['conv_id'];
        $now = time();
        self::assertSame(7, self::rows('202_conversion_contact_hashes'));

        (new MysqlConversionRepository($this->conn))->softDelete($deleted, 1);
        $this->conn->transaction(fn (): array => (new IdentityGraph($this->conn))->forgetClicks(1, [101, 200]));
        self::fixture("INSERT INTO 202_customers SET customer_id=9, user_id=1, primary_ref='j', first_seen_time=1,"
            . " last_activity_time=1, created_at=1, updated_at=1");
        self::fixture("UPDATE 202_conversion_logs SET customer_id=9 WHERE conv_id=$erased");
        $customers = new MysqlCustomerRepository($this->conn);
        (new MysqlCustomerCrmRepository(
            $this->conn,
            $customers,
            new MysqlCustomerFieldRepository($this->conn)
        ))->erase(1, 9);
        self::fixture(
            'UPDATE 202_conversion_contact_hashes SET stored_at='
            . ($now - ContactHashes::KEEP_DAYS * 86400 - 1)
            . " WHERE conv_id=$old"
        );
        self::fixture(
            'UPDATE 202_conversion_contact_hashes SET stored_at='
            . ($now - ContactHashes::KEEP_DAYS * 86400)
            . " WHERE conv_id=$kept"
        );
        self::assertSame(1, ContactHashes::prune($this->conn, $now));

        self::assertSame(
            [[], [], [], [], [$this->email], [$this->email]],
            array_map(
                fn (int $id): array => $this->kept($id)['email'],
                [$deleted, $withdrawn, $erased, $old, $kept, $new]
            )
        );
        self::assertSame([$this->email], $this->kept($other, 2)['email'], 'another account\'s sale keeps its own');
        self::fixture('UPDATE 202_conversion_contact_hashes SET stored_at = 1');
        self::assertSame(3, ContactHashes::prune($this->conn, $now), 'every account\'s');
        $cleared = $sale(100, 'G');
        (new MysqlConversionRepository($this->conn))->clearClicks(1, [100]);
        self::assertSame([], $this->kept($cleared)['email'], 'the click\'s sales were cleared');
    }

    public function testAPersonIsFoundByTheHashStatedWithTheirSaleAndItGoesWithThem(): void
    {
        $id = (int) self::send(['click_id' => 100, 'payout' => 5, 'hashed_email' => $this->email])['data']['conv_id'];
        self::send(['click_id' => 200, 'payout' => 5, 'hashed_email' => $this->email], 2);
        self::assertSame([100], ContactHashes::clicksOf($this->conn, 1, $this->email));
        $export = (new PrivacyController(self::$db, 1, 'a test'))->export([PersonData::EMAIL => $this->email])['data'];
        self::assertEquals(
            [['conv_id' => $id, 'kind' => 'email', 'sha256' => $this->email]],
            $export['hashed_contacts']
        );
        $data = new PersonData($this->conn);
        $person = $data->find(1, PersonData::EMAIL, $this->email);

        self::assertSame([100], $person['clicks']);
        $data->delete(1, $person, static function (): void {
        });
        self::assertSame([], $this->kept($id)['email']);
        self::assertSame(1, self::rows('202_conversion_contact_hashes'), 'the other account\'s');
    }

    public function testBeforeTheUpgradeMakesTheTableASaleWithoutHashesIsRecorded(): void
    {
        self::fixture('RENAME TABLE 202_conversion_contact_hashes TO 202_conversion_contact_hashes_away');
        try {
            $id = (int) self::send(['click_id' => 100, 'payout' => 5])['data']['conv_id'];
            self::assertSame(['email' => [], 'phone' => []], $this->kept($id));
            (new MysqlConversionRepository($this->conn))->softDelete($id, 1);
            self::assertSame(0, ContactHashes::prune($this->conn, time()));
        } finally {
            self::fixture('RENAME TABLE 202_conversion_contact_hashes_away TO 202_conversion_contact_hashes');
        }
    }
}
