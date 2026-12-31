<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\CampaignsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;

/**
 * A campaign body that names another currency than the account's gives its
 * payout in it: with none, every reader takes the payout for the account's
 * (CampaignCurrency::paidIn()), whatever the body named.
 *
 * @group integration
 */
final class CampaignPayoutCurrencyIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990871;
    private const TABLES = ['202_aff_campaigns', '202_aff_networks', '202_users_pref', '202_users'];

    private int $network = 0;
    private string $stateDir = '';

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    private static function cleanUp(): void
    {
        foreach (self::TABLES as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        $this->stateDir = sys_get_temp_dir() . '/p202-payout-it-' . bin2hex(random_bytes(4));
        mkdir($this->stateDir, 0700, true);
        putenv('P202_SERVER_STATE_DIR=' . $this->stateDir);
        self::cleanUp();
        self::user(self::USER);
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::USER . ", user_account_currency = 'EUR'");
        $this->network = self::insert(
            'INSERT INTO 202_aff_networks SET user_id = '
            . self::USER
            . ", aff_network_name = 'payouts', aff_network_time = 0"
        );
    }

    protected function tearDown(): void
    {
        putenv('P202_SERVER_STATE_DIR');
        \Tests\Support\ScratchDir::remove($this->stateDir);
    }

    private function campaigns(): CampaignsController
    {
        return new CampaignsController(self::$db, self::USER);
    }

    /** @param array<string, mixed> $money */
    private function create(array $money): int
    {
        return (int) $this->campaigns()->create($this->body($money))['data']['aff_campaign_id'];
    }

    /**
     * @param array<string, mixed> $money
     * @return array<string, mixed>
     */
    private function body(array $money): array
    {
        return $money + [
            'aff_campaign_name' => 'Boots',
            'aff_campaign_url' => 'https://o.example/',
            'aff_network_id' => $this->network,
        ];
    }

    /** @return array<string, mixed> */
    private function money(int $id): array
    {
        return array_intersect_key(
            (array) $this->campaigns()->get($id)['data'],
            ['aff_campaign_payout' => 1, 'aff_campaign_currency' => 1, 'aff_campaign_foreign_payout' => 1]
        );
    }

    private function refusal(callable $write, string $field): string
    {
        try {
            $write();
        } catch (ValidationException $e) {
            self::assertSame([$field], array_keys($e->getFieldErrors()));

            return $e->getFieldErrors()[$field];
        }
        self::fail('the write was not refused');
    }

    public function testAPayoutInAnotherCurrencyIsRefusedWithoutThePayoutInIt(): void
    {
        $said = $this->refusal(
            fn () => $this->create(['aff_campaign_payout' => 10, 'aff_campaign_currency' => 'USD']),
            'aff_campaign_foreign_payout'
        );
        self::assertStringContainsString('the payout in USD, with aff_campaign_payout the same amount in EUR', $said);
        self::assertStringContainsString('leave aff_campaign_currency out or send EUR', $said);
        $this->refusal(
            fn () => $this->campaigns()->planned($this->body([
                'aff_campaign_payout' => 10,
                'aff_campaign_currency' => 'USD',
            ])),
            'aff_campaign_foreign_payout'
        );
        self::assertSame(
            '0',
            (string) self::$db->query(
                'SELECT COUNT(*) FROM 202_aff_campaigns WHERE user_id = '
                . self::USER
            )->fetch_row()[0]
        );
    }

    /** @dataProvider accepted */
    public function testWhatIsSaidInFullIsStored(array $money, array $stored): void
    {
        self::assertEquals($stored, array_values($this->money($this->create($money))));
    }

    /** @return iterable<string, array{array<string, mixed>, list<float|int|string>}> what is sent, what is stored */
    public static function accepted(): iterable
    {
        yield 'no currency named' => [['aff_campaign_payout' => 10], [10, 'EUR', 0]];
        yield 'the account\'s own' => [['aff_campaign_payout' => 10, 'aff_campaign_currency' => 'EUR'], [10, 'EUR', 0]];
        yield 'both payouts' => [
            ['aff_campaign_payout' => 9.2, 'aff_campaign_currency' => 'USD', 'aff_campaign_foreign_payout' => 10],
            [9.2, 'USD', 10],
        ];
        yield 'paid what its postbacks send' => [
            ['aff_campaign_payout' => 0, 'aff_campaign_currency' => 'USD'],
            [0, 'USD', 0],
        ];
    }

    public function testAnUpdateIsHeldToTheCampaignItLeaves(): void
    {
        $id = $this->create(['aff_campaign_payout' => 0, 'aff_campaign_currency' => 'USD']);
        $this->refusal(
            fn () => $this->campaigns()->update($id, ['aff_campaign_payout' => 5]),
            'aff_campaign_foreign_payout'
        );
        self::assertEquals([0, 'USD', 0], array_values($this->money($id)));

        $this->campaigns()->update($id, ['aff_campaign_payout' => 4.6, 'aff_campaign_foreign_payout' => 5]);
        $this->refusal(
            fn () => $this->campaigns()->update($id, ['aff_campaign_foreign_payout' => 0]),
            'aff_campaign_foreign_payout'
        );
        self::assertEquals([4.6, 'USD', 5], array_values($this->money($id)));

        $this->campaigns()->update($id, ['aff_campaign_currency' => 'EUR', 'aff_campaign_foreign_payout' => 0]);
        self::assertEquals([4.6, 'EUR', 0], array_values($this->money($id)));
    }

    /** One stored so before (its payout reads as the account's) can still be edited, its payout included. */
    public function testACampaignAlreadyStoredSoCanBeEdited(): void
    {
        $id = $this->create(['aff_campaign_payout' => 10]);
        self::q("UPDATE 202_aff_campaigns SET aff_campaign_currency = 'XYZ' WHERE aff_campaign_id = $id");

        $this->campaigns()->update($id, ['aff_campaign_payout' => 12, 'aff_campaign_currency' => 'XYZ']);
        self::assertEquals([12, 'XYZ', 0], array_values($this->money($id)));
        $this->refusal(
            fn () => $this->campaigns()->update($id, ['aff_campaign_currency' => 'GBP']),
            'aff_campaign_foreign_payout'
        );
    }

    public function testACurrencyMustBeOneAnAccountCanUse(): void
    {
        $said = $this->refusal(
            fn () => $this->create([
                'aff_campaign_payout' => 10,
                'aff_campaign_currency' => 'XYZ',
                'aff_campaign_foreign_payout' => 5,
            ]),
            'aff_campaign_currency'
        );
        self::assertStringContainsString('Must be one of ', $said);
    }
}
