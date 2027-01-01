<?php

declare(strict_types=1);

namespace Tests\Conversion;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Conversion\Ledger\ReversalException;
use Prosper202\Conversion\Ledger\SupersededReason;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Conversion\RevenueUploadImporter;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;

/**
 * The conversion ledger against a real MySQL/MariaDB: every path that sets
 * a click's value, with the value read back from 202_clicks and explained
 * by the rows. The calculator's rules are unit-tested in
 * ClickValueCalculatorTest; this is the proof that the writer applies them
 * to the real tables, under the real keys, in one transaction.
 *
 * Skips unless P202_TEST_DB_HOST (and friends) name a scratch database.
 *
 * @group integration
 */
final class ConversionLedgerIntegrationTest extends TestCase
{
    private static ?\mysqli $db = null;
    private MysqlConversionRepository $repo;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        if (!class_exists('DataEngine', false)) {
            eval('class DataEngine { public function setDirtyHour($id) {} public function getSummary($s,$e,$p,$u=1,$up=false,$n=false){ return ""; } }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = @mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        if (!$db) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        // The ledger runs under strict mode in production; so does this.
        $db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES'");
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (!self::$db) {
            self::markTestSkipped('No test database configured (set P202_TEST_DB_HOST).');
        }
        foreach (['202_conversion_logs', '202_clicks', '202_clicks_spy', '202_clicks_tracking', '202_aff_campaigns', '202_attribution_pending', '202_conversion_uploads', '202_dataengine'] as $t) {
            self::$db->query('TRUNCATE TABLE ' . $t);
        }
        // Conversion IDs restart on each test. Reset their ledger rows as well.
        self::truncateLtv();
        $this->repo = new MysqlConversionRepository(new Connection(self::$db));
    }

    /** Fixture rows omit columns the tracking code fills; only the writer runs strict. */
    private static function fixture(string $sql): void
    {
        self::$db->query("SET SESSION sql_mode=''");
        try {
            if (self::$db->query($sql) !== true) {
                throw new \RuntimeException('fixture failed: ' . self::$db->error);
            }
        } finally {
            self::$db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES'");
        }
    }

    private function campaign(int $id, string $mode = 'replace', string $payout = '10.00'): void
    {
        self::fixture("INSERT INTO 202_aff_campaigns SET aff_campaign_id=$id, user_id=1, aff_network_id=1, aff_campaign_name='c$id',
            aff_campaign_url='http://x', aff_campaign_payout=$payout, aff_campaign_time=1, aff_campaign_foreign_payout=$payout, payout_mode='$mode'");
    }

    private function click(int $id, int $campaign, string $payout = '10.00', int $lead = 0): void
    {
        foreach (['202_clicks', '202_clicks_spy'] as $t) {
            self::fixture("INSERT INTO $t SET click_id=$id, user_id=1, aff_campaign_id=$campaign, click_payout=$payout, click_cpc=0, click_lead=$lead, click_time=1700000000");
        }
    }

    /** @return array{lead: int, payout: string, spy_payout: string} */
    private function clickState(int $id): array
    {
        $c = self::$db->query("SELECT click_lead, click_payout FROM 202_clicks WHERE click_id=$id")->fetch_assoc();
        $s = self::$db->query("SELECT click_payout FROM 202_clicks_spy WHERE click_id=$id")->fetch_assoc();

        return ['lead' => (int) $c['click_lead'], 'payout' => (string) $c['click_payout'], 'spy_payout' => (string) $s['click_payout']];
    }

    /** @return list<array<string, mixed>> */
    private function rows(int $clickId): array
    {
        $r = self::$db->query("SELECT conv_id, click_payout, source, dedupe_key, superseded_by, superseded_reason, deleted, reverses_conv_id, source_ref
            FROM 202_conversion_logs WHERE click_id=$clickId ORDER BY conv_id");

        return $r->fetch_all(MYSQLI_ASSOC);
    }

    private function record(int $clickId, array $data): array
    {
        return $this->repo->record(1, ['click_id' => $clickId, 'source' => 'postback'] + $data, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID);
    }

    public function testReplaceKeepsTheLatestAndSaysWhatItReplaced(): void
    {
        $this->campaign(7);
        $this->click(100, 7);

        $a = $this->record(100, ['payout' => '5', 'transaction_id' => 'A']);
        $b = $this->record(100, ['payout' => '10', 'transaction_id' => 'B']);

        self::assertSame(['lead' => 1, 'payout' => '10.00000', 'spy_payout' => '10.00'], $this->clickState(100));
        $rows = $this->rows(100);
        self::assertSame((string) $b['convId'], (string) $rows[0]['superseded_by']);
        self::assertSame('replace', $rows[0]['superseded_reason']);
        self::assertNull($rows[1]['superseded_reason']);
        self::assertSame(['tx:A', 'tx:B'], array_column($rows, 'dedupe_key'));

        // Deleting the winner restores the one it replaced.
        $this->repo->softDelete((int) $b['convId'], 1);
        self::assertSame('5.00000', $this->clickState(100)['payout']);
        self::assertNull($this->rows(100)[0]['superseded_reason'], 'no longer superseded');

        // Deleting the last one leaves a click that is no longer a lead.
        $this->repo->softDelete((int) $a['convId'], 1);
        self::assertSame(0, $this->clickState(100)['lead']);
    }

    public function testAReplayIsADuplicateAndChangesNothing(): void
    {
        $this->campaign(7);
        $this->click(100, 7);

        $first = $this->record(100, ['payout' => '5', 'transaction_id' => 'A']);
        $again = $this->record(100, ['payout' => '99', 'transaction_id' => 'A']);

        self::assertTrue($again['duplicate']);
        self::assertSame($first['convId'], $again['convId']);
        self::assertCount(1, $this->rows(100));
        self::assertSame('5.00000', $this->clickState(100)['payout']);
    }

    /**
     * A network's transaction id is its own identity, byte for byte. Under
     * the table's case-insensitive collation `tx:A-1` and `tx:a-1` were one
     * key on a click, so the second sale was answered as a replay of the
     * first and its money dropped (CLAUDE.md #17); dedupe_key and
     * transaction_id are binary-collated so both are stored and counted.
     */
    public function testTransactionIdsThatDifferOnlyInCaseAreTwoSales(): void
    {
        $this->campaign(8, 'accumulate', '4.00');
        $this->click(200, 8, '4.00');

        $upper = $this->record(200, ['payout' => '5', 'transaction_id' => 'A-1']);
        $lower = $this->record(200, ['payout' => '3', 'transaction_id' => 'a-1']);

        self::assertFalse($lower['duplicate'], 'a-1 is not a replay of A-1');
        self::assertNotSame($upper['convId'], $lower['convId']);
        self::assertSame(['tx:A-1', 'tx:a-1'], array_column($this->rows(200), 'dedupe_key'), 'both are stored');
        self::assertSame('8.00000', $this->clickState(200)['payout'], 'both are counted');

        $breakdown = (new \Prosper202\Conversion\Ledger\ClickBreakdown(new Connection(self::$db)))->forClick(200, 1);
        self::assertNotNull($breakdown);
        self::assertSame([true, true], array_column($breakdown['rows'], 'counted'), 'the click breakdown counts both');

        // Each still deduplicates against itself, exactly.
        $again = $this->record(200, ['payout' => '3', 'transaction_id' => 'a-1']);
        self::assertTrue($again['duplicate']);
        self::assertSame($lower['convId'], $again['convId']);
        self::assertCount(2, $this->rows(200));

        // A reversal names its sale exactly: reversing a-1 nets the $3, not
        // the older A-1 the case-insensitive lookup found first.
        $rev = $this->record(200, ['transaction_id' => 'a-1', 'reversal' => true]);
        self::assertSame((string) $lower['convId'], (string) $this->rows(200)[2]['reverses_conv_id']);
        self::assertSame('5.00000', $this->clickState(200)['payout']);
        self::assertFalse($rev['duplicate']);
    }

    public function testAccumulateAddsAndAPlainConversionHappensOnce(): void
    {
        $this->campaign(8, 'accumulate', '4.00');
        $this->click(200, 8, '4.00');

        $this->record(200, ['payout' => '5', 'transaction_id' => 'A']);
        $this->record(200, ['payout' => '3', 'transaction_id' => 'B']);
        self::assertSame('8.00000', $this->clickState(200)['payout']);

        // No id of its own: the campaign's one plain conversion, worth the
        // campaign's payout (the click's cached value is a running total).
        $plain = $this->record(200, []);
        self::assertFalse($plain['duplicate']);
        self::assertSame('12.00000', $this->clickState(200)['payout']);
        $retry = $this->record(200, []);
        self::assertTrue($retry['duplicate'], 'an id-less retry must not double the money');
        self::assertSame('12.00000', $this->clickState(200)['payout']);
        self::assertSame('conversion', $this->rows(200)[2]['dedupe_key']);
    }

    public function testAReversalNetsItsSaleOnceAndSaysWhichSale(): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        $sale = $this->record(100, ['payout' => '3', 'transaction_id' => 'S-1']);

        $rev = $this->record(100, ['transaction_id' => 'S-1', 'reversal' => true]);
        self::assertFalse($rev['duplicate']);
        self::assertSame(['lead' => 1, 'payout' => '0.00000', 'spy_payout' => '0.00'], $this->clickState(100));
        $row = $this->rows(100)[1];
        self::assertSame('-3.00000', $row['click_payout']);
        self::assertSame((string) $sale['convId'], (string) $row['reverses_conv_id']);
        self::assertSame('conv:' . $sale['convId'], $row['source_ref']);
        self::assertSame('rev:' . $sale['convId'] . ':1', $row['dedupe_key']);

        self::assertTrue($this->record(100, ['transaction_id' => 'S-1', 'reversal' => true])['duplicate'], 'a replayed reversal');

        try {
            $this->record(100, ['transaction_id' => 'S-1', 'reversal' => true, 'reversal_ref' => 'R-2']);
            self::fail('a second, different reversal of one sale was accepted');
        } catch (ReversalException $e) {
            self::assertSame(ReversalException::CONFLICT, $e->kind);
            self::assertStringContainsString('already reversed by conversion ' . $rev['convId'], $e->getMessage());
        }

        try {
            $this->record(100, ['transaction_id' => 'NOPE', 'reversal' => true]);
            self::fail('a reversal of an unknown sale was accepted');
        } catch (ReversalException $e) {
            self::assertSame(ReversalException::NO_TARGET, $e->kind);
            self::assertStringContainsString('"NOPE"', $e->getMessage());
        }
        self::assertCount(2, $this->rows(100), 'refused reversals write nothing');
    }

    public function testANegativeAmountForAKnownSaleIsAPartialReversal(): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        $this->record(100, ['payout' => '10', 'transaction_id' => 'S-1']);
        $this->record(100, ['payout' => '-4', 'transaction_id' => 'S-1']);

        self::assertSame('6.00000', $this->clickState(100)['payout']);
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function salesAfterTheirRefund(): iterable
    {
        foreach (['replace', 'accumulate'] as $mode) {
            yield "$mode, an amount" => [$mode, ['payout' => '20']];
            yield "$mode, the campaign's payout" => [$mode, []];
            yield "$mode, a payment platform's sale" => [$mode, ['payout' => '20', 'source' => 'clickbank']];
        }
    }

    /**
     * A refund can be reported before its sale. The sale is recorded when it
     * comes, and the refund is taken off it, as in the other order.
     *
     * @dataProvider salesAfterTheirRefund
     * @param array<string, mixed> $sale
     */
    public function testARefundThatComesBeforeItsSaleIsTakenOffTheSale(string $mode, array $sale): void
    {
        self::truncateLtv();
        $this->campaign(7, $mode, '20.00');
        $this->click(100, 7, '20.00');
        $customer = ['customer_ref' => 'early-1', 'customer_ref_type' => 'custom'];
        $early = $this->record(100, ['payout' => '-20', 'transaction_id' => 'S-1'] + $customer);
        self::assertFalse($early['duplicate']);
        self::assertTrue($this->record(100, ['payout' => '-20', 'transaction_id' => 'S-1'] + $customer)['duplicate'], 'a retry before the sale');
        self::assertCount(1, $this->rows(100));

        $recorded = $this->record(100, $sale + ['transaction_id' => 'S-1'] + $customer);
        self::assertFalse($recorded['duplicate'], 'the sale is recorded');
        self::assertSame(['lead' => 1, 'payout' => '0.00000', 'spy_payout' => '0.00'], $this->clickState(100));
        $live = array_values(array_filter($this->rows(100), static fn (array $r): bool => (int) $r['deleted'] === 0));
        self::assertSame(['20.00000', '-20.00000'], array_column($live, 'click_payout'));
        self::assertSame((string) $recorded['convId'], (string) $live[1]['reverses_conv_id'], 'the refund names its sale');
        $this->assertLtv('early-1', '0.00', 'and the customer paid nothing');

        $rows = $this->rows(100);
        self::assertTrue($this->record(100, $sale + ['transaction_id' => 'S-1'] + $customer)['duplicate'], 'a retry of the sale');
        self::assertTrue($this->record(100, ['payout' => '-20', 'transaction_id' => 'S-1'] + $customer)['duplicate'], 'a retry of the refund');
        self::assertSame($rows, $this->rows(100));
    }

    public function testAPartialRefundBeforeItsSaleLeavesTheRestAndAnotherSaleIsUntouched(): void
    {
        $this->campaign(7, 'accumulate');
        $this->click(100, 7);
        $this->record(100, ['payout' => '-5', 'transaction_id' => 'S-1', 'reversal_ref' => 'RF-1']);

        $this->record(100, ['payout' => '8', 'transaction_id' => 'S-2']);
        self::assertSame('3.00000', $this->clickState(100)['payout'], 'S-2 is another sale');
        $this->record(100, ['payout' => '20', 'transaction_id' => 'S-1']);
        self::assertSame('23.00000', $this->clickState(100)['payout']);
        self::assertTrue($this->record(100, ['payout' => '-5', 'transaction_id' => 'S-1', 'reversal_ref' => 'RF-1'])['duplicate']);

        try {
            $this->record(100, ['payout' => '-5', 'transaction_id' => 'S-1', 'reversal_ref' => 'RF-2']);
            self::fail('a second, different reversal of one sale was accepted');
        } catch (ReversalException $e) {
            self::assertSame(ReversalException::CONFLICT, $e->kind);
        }
    }

    public function testASecondDifferentRefundBeforeTheSaleIsRefused(): void
    {
        $this->campaign(7, 'accumulate');
        $this->click(100, 7);
        $this->record(100, ['payout' => '-5', 'transaction_id' => 'S-1', 'reversal_ref' => 'RF-1']);

        try {
            $this->record(100, ['payout' => '-5', 'transaction_id' => 'S-1', 'reversal_ref' => 'RF-2']);
            self::fail('a second, different refund of one sale was accepted');
        } catch (ReversalException $e) {
            self::assertSame(ReversalException::CONFLICT, $e->kind);
        }
        self::assertCount(1, $this->rows(100));
    }

    public function testARefundOnFileFromBeforeThisVersionDoesNotHoldItsSalesPlace(): void
    {
        $this->campaign(7, 'accumulate');
        $this->click(100, 7);
        $early = (int) $this->record(100, ['payout' => '-20', 'transaction_id' => 'S-1'])['convId'];
        self::fixture("UPDATE 202_conversion_logs SET dedupe_key = 'tx:S-1' WHERE conv_id = $early");

        self::assertTrue($this->record(100, ['payout' => '-20', 'transaction_id' => 'S-1'])['duplicate'], 'a retry is not taken off it again');
        self::assertSame('-20.00000', $this->clickState(100)['payout']);
        self::assertFalse($this->record(100, ['payout' => '20', 'transaction_id' => 'S-1'])['duplicate']);
        self::assertSame('0.00000', $this->clickState(100)['payout']);
        self::assertTrue($this->record(100, ['payout' => '-20', 'transaction_id' => 'S-1'])['duplicate']);
    }

    /** A debit another source posted under the transaction id is one to review: it does not say the sale was taken back. */
    public function testAnEarlyRefundStaysOnFileWhileADebitOfItsSaleIsToReview(): void
    {
        $this->campaign(7, 'accumulate');
        $this->click(100, 7);
        $customer = ['customer_ref' => 'early-1', 'customer_ref_type' => 'custom'];
        $early = $this->record(100, ['payout' => '-5', 'transaction_id' => 'S-1'] + $customer);
        self::ledgerEvent((int) $early['customerId'], "event_type='refund', amount=-5, source='api', external_ref='S-1', idempotency_key='rf-1'");

        $this->record(100, ['payout' => '20', 'transaction_id' => 'S-1'] + $customer);

        self::assertSame([['-5.00000', '0'], ['20.00000', '0']], self::amountsAndDeleted());
        self::assertSame('15.00000', $this->clickState(100)['payout'], 'the refund still counts');
        try {
            $this->record(100, ['payout' => '-5', 'transaction_id' => 'S-1'] + $customer);
            self::fail('the refund sent again was recorded beside the debit');
        } catch (ReversalException $refused) {
            self::assertSame(ReversalException::CONFLICT, $refused->kind);
            self::assertStringContainsString('Review the existing debit', $refused->getMessage());
        }
        self::assertSame('15.00000', $this->clickState(100)['payout']);
    }

    /** A ledger that cannot say which payment a debit is of refuses the refund, never the sale. */
    public function testASaleIsRecordedWhenTheDebitsOfItsTransactionCannotBeToldApart(): void
    {
        $this->campaign(7, 'accumulate');
        $this->click(100, 7);
        $this->click(101, 7);
        $customer = ['customer_ref' => 'early-1', 'customer_ref_type' => 'custom'];
        $id = (int) $this->record(100, ['payout' => '-5', 'transaction_id' => 'S-1'] + $customer)['customerId'];
        $this->record(101, ['payout' => '20', 'transaction_id' => 'S-1'] + $customer);
        self::ledgerEvent($id, "event_type='purchase', amount=20, source='import', transaction_id='S-1', idempotency_key='S-1'");
        self::ledgerEvent($id, "event_type='refund', amount=-5, source='api', external_ref='S-1', idempotency_key='rf-1'");

        $sale = $this->record(100, ['payout' => '20', 'transaction_id' => 'S-1'] + $customer);

        self::assertFalse($sale['duplicate']);
        self::assertSame('15.00000', $this->clickState(100)['payout']);
    }

    public function testASettledRefundKeepsWhatConfirmedIt(): void
    {
        $this->campaign(7, 'accumulate');
        $this->click(100, 7);
        $token = ['confirmed_by' => \Prosper202\Conversion\Ledger\ConfirmedBy::TOKEN];
        $this->record(100, ['payout' => '-5', 'transaction_id' => 'S-1'] + $token);
        $this->record(100, ['payout' => '20', 'transaction_id' => 'S-1'] + $token);

        self::assertSame(
            [['click_payout' => '-5.00000', 'confirmed_by' => 'token']],
            self::$db->query('SELECT click_payout, confirmed_by FROM 202_conversion_logs WHERE reverses_conv_id IS NOT NULL')->fetch_all(MYSQLI_ASSOC)
        );
    }

    private static function ledgerEvent(int $customerId, string $set): void
    {
        self::fixture("INSERT INTO 202_revenue_events SET user_id=1, customer_id=$customerId, currency='USD',"
            . " occurred_at=1700000100, created_at=1700000100, $set");
    }

    /** @return list<array{string, string}> */
    private static function amountsAndDeleted(): array
    {
        return self::$db->query('SELECT click_payout, deleted FROM 202_conversion_logs ORDER BY conv_id')->fetch_all();
    }

    public function testADeletedEarlyRefundIsNotTakenOffTheSale(): void
    {
        $this->campaign(7, 'accumulate');
        $this->click(100, 7);
        $this->repo->softDelete((int) $this->record(100, ['payout' => '-20', 'transaction_id' => 'S-1'])['convId'], 1);

        $this->record(100, ['payout' => '20', 'transaction_id' => 'S-1']);
        self::assertSame('20.00000', $this->clickState(100)['payout']);
    }

    /** A click's value can be below 0; the next sale that names no amount is still worth the campaign's payout. */
    public function testASaleWithNoAmountIsNeverWorthAClicksNegativeValue(): void
    {
        $this->campaign(7, 'replace', '12.00');
        $this->click(100, 7, '12.00');
        $this->record(100, ['payout' => '-20', 'transaction_id' => 'S-1']);

        $this->record(100, ['transaction_id' => 'S-2']);
        self::assertSame('12.00000', $this->clickState(100)['payout']);
    }

    public function testAPreLedgerClickKeepsItsValueAsABaselineRow(): void
    {
        $this->campaign(7);
        $this->click(100, 7, '20.00', 1); // converted before the upgrade: $20 cached
        self::fixture("INSERT INTO 202_conversion_logs SET click_id=100, transaction_id=NULL, campaign_id=7, click_payout=12, user_id=1,
            click_time=1, conv_time=1, time_difference='', ip='', pixel_type=2, user_agent='', deleted=0,
            source='postback', dedupe_key='row:1', superseded_reason='pre_ledger'");

        // Replace: a new conversion replaces the cached $20, as it always did.
        $this->record(100, ['payout' => '5', 'transaction_id' => 'N']);
        self::assertSame('5.00000', $this->clickState(100)['payout']);
        $rows = $this->rows(100);
        self::assertSame('legacy_baseline', $rows[1]['source']);
        self::assertSame('20.00000', $rows[1]['click_payout']);
        self::assertSame((string) $rows[1]['conv_id'], (string) $rows[0]['superseded_by'], 'the old row points at the value that stands for it');

        // And the baseline is inserted once.
        $this->record(100, ['payout' => '6', 'transaction_id' => 'M']);
        self::assertCount(1, array_filter($this->rows(100), static fn (array $r): bool => $r['source'] === 'legacy_baseline'));
    }

    public function testReversingAPreLedgerSaleNetsTheCarriedValue(): void
    {
        $this->campaign(7);
        $this->click(100, 7, '12.00', 1);
        self::fixture("INSERT INTO 202_conversion_logs SET click_id=100, transaction_id='OLD-1', campaign_id=7, click_payout=12, user_id=1,
            click_time=1, conv_time=1, time_difference='', ip='', pixel_type=2, user_agent='', deleted=0,
            source='postback', dedupe_key='tx:OLD-1', superseded_reason='pre_ledger'");

        $this->record(100, ['transaction_id' => 'OLD-1', 'reversal' => true]);
        self::assertSame(['lead' => 1, 'payout' => '0.00000', 'spy_payout' => '0.00'], $this->clickState(100));
    }

    public function testAPreLedgerClickInAnAccumulatingCampaignAddsToItsOldValue(): void
    {
        $this->campaign(8, 'accumulate');
        $this->click(200, 8, '20.00', 1);
        $this->record(200, ['payout' => '5', 'transaction_id' => 'N']);
        self::assertSame('25.00000', $this->clickState(200)['payout']);
    }

    public function testAConversionClearedBeforeTheUpgradeDoesNotComeBack(): void
    {
        $this->campaign(7);
        $this->click(100, 7, '10.00', 0); // cleared: not a lead, old row still there
        self::fixture("INSERT INTO 202_conversion_logs SET click_id=100, campaign_id=7, click_payout=50, user_id=1,
            click_time=1, conv_time=1, time_difference='', ip='', pixel_type=2, user_agent='', deleted=0,
            source='postback', dedupe_key='row:1', superseded_reason='pre_ledger'");

        $this->record(100, ['payout' => '5', 'transaction_id' => 'N']);
        self::assertSame('5.00000', $this->clickState(100)['payout'], 'the $50 cleared before the upgrade stays cleared');
        self::assertCount(0, array_filter($this->rows(100), static fn (array $r): bool => $r['source'] === 'legacy_baseline'));
    }

    public function testAnUploadIsSummedPerFileAndTheNextFileReplacesIt(): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        $this->click(101, 7);
        $this->record(100, ['payout' => '9', 'transaction_id' => 'P']); // a postback before the upload

        $importer = new RevenueUploadImporter(new Connection(self::$db), $this->repo);
        $csv = static function (string $text) {
            $h = fopen('php://memory', 'r+');
            fwrite($h, $text);
            rewind($h);
            return $h;
        };

        $first = $importer->import(1, 'a.csv', $csv("subid,amount\n100,$1.00\n100,2.00\n101,4\n999,5\n101,oops\n"), 0, 1);
        self::assertSame(3, $first['recorded']);
        self::assertSame(2, $first['skipped']);
        self::assertSame(['100' => '3.00000', '101' => '4.00000'], array_map('strval', $first['totals']));
        self::assertSame('3.00000', $this->clickState(100)['payout'], 'the file replaces the postback, summed within the file');
        self::assertSame('4.00000', $this->clickState(101)['payout']);
        $reasons = array_column(array_filter($first['lines'], static fn ($l) => $l['status'] === 'skipped'), 'reason', 'line');
        self::assertSame([5 => 'no click with this subid in your account', 6 => 'the commission is not a number'], $reasons);
        self::assertSame(
            ['line' => 1, 'subid' => 'subid', 'amount' => 'amount', 'status' => 'header', 'reason' => 'read as the header row (not a subid)'],
            $first['lines'][0],
            'line 1 is listed as the header it was read as, not dropped'
        );

        $second = $importer->import(1, 'b.csv', $csv("subid,amount\n100,5\n"), 0, 1);
        self::assertSame(1, $second['recorded']);
        self::assertSame('5.00000', $this->clickState(100)['payout'], 'the newer file replaces the older one');
        self::assertSame('4.00000', $this->clickState(101)['payout'], 'a click the newer file does not name keeps its value');
        $batchRows = array_filter($this->rows(100), static fn (array $r): bool => $r['source'] === 'revenue_upload');
        self::assertSame(['batch', 'batch', null], array_column(array_values($batchRows), 'superseded_reason'));

        // Re-applying the same file is a duplicate of every line.
        $again = $importer->import(1, 'b.csv', $csv("subid,amount\n100,5\n"), 0, 1);
        self::assertSame('5.00000', $this->clickState(100)['payout']);
        self::assertSame(1, $again['recorded'], 'a new batch: its own lines, its own keys');
    }

    /**
     * A report written with a decimal comma: every comma was deleted, so
     * "12,50" was recorded as 1250.00000 and "1.234,56" as 1.23456, each
     * line marked recorded. They are skipped as not numbers and write no
     * row; a comma between groups of three digits still reads as the
     * thousands separator it is.
     */
    public function testADecimalCommaIsSkippedNotReadAsAThousandsSeparator(): void
    {
        $this->campaign(7);
        $this->click(100, 7, '0.00');
        $this->click(101, 7, '0.00');

        $importer = new RevenueUploadImporter(new Connection(self::$db), $this->repo);
        $h = fopen('php://memory', 'r+');
        fwrite($h, "subid,amount\n100,\"12,50\"\n100,\"1.234,56\"\n100,\"1,23\"\n101,\"\$1,234.50\"\n");
        rewind($h);
        $result = $importer->import(1, 'eu.csv', $h, 0, 1);

        self::assertSame(1, $result['recorded']);
        self::assertSame(3, $result['skipped']);
        $skipped = array_filter($result['lines'], static fn ($l) => $l['status'] === 'skipped');
        $nan = 'the commission is not a number';
        self::assertSame([2 => $nan, 3 => $nan, 4 => $nan], array_column($skipped, 'reason', 'line'));
        self::assertSame(
            [2 => '12,50', 3 => '1.234,56', 4 => '1,23'],
            array_column($skipped, 'amount', 'line'),
            'each listed as the cell it was'
        );
        self::assertSame(['101' => '1234.50000'], array_map('strval', $result['totals']));
        self::assertSame([], $this->rows(100), 'no row for a commission that could not be read');
        self::assertSame('0.00000', $this->clickState(100)['payout']);
        self::assertSame('1234.50000', $this->clickState(101)['payout']);
    }

    /**
     * The legacy endpoints' id-less rule (gpb.php, upx.php, gpx.php and the
     * per-campaign pixel and postback, through p202RecordConversion): a
     * retry cannot be told from a repeat, so the click converts once. In a
     * replace campaign the row is keyed by its own id, so the click's lead
     * flag is the guard; in an accumulate campaign the key "conversion" is,
     * and the one plain conversion is still owed on a click that is a lead
     * through keyed sales.
     */
    public function testAnIdlessRetryRecordsOnceInEitherMode(): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        $idless = ['payout' => '4', 'once_per_click_unkeyed' => true];

        $first = $this->record(100, $idless);
        $retry = $this->record(100, $idless);
        self::assertFalse($first['duplicate']);
        self::assertTrue($retry['duplicate'], 'replace: the retry is refused on the lead click');
        self::assertCount(1, $this->rows(100));

        $this->campaign(8, 'accumulate', '4.00');
        $this->click(200, 8);
        $this->record(200, ['payout' => '5', 'transaction_id' => 'A1']);
        $plain = $this->record(200, ['once_per_click_unkeyed' => true]);
        $again = $this->record(200, ['once_per_click_unkeyed' => true]);
        self::assertFalse($plain['duplicate'], 'accumulate: the plain conversion is owed on a lead click');
        self::assertTrue($again['duplicate'], 'and happens once');
        self::assertSame(['tx:A1', 'conversion'], array_column($this->rows(200), 'dedupe_key'));
        self::assertSame('9.00000', $this->clickState(200)['payout']);
    }

    public function testAReportListsItsFirstUnrecordedLinesAndCountsEveryOne(): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        $this->click(101, 7);
        $listed = RevenueUploadImporter::LISTED_LINES;
        $text = "subid,amount\n100,1.50\n";
        for ($i = 0; $i < $listed + 5; $i++) {
            $text .= (900000 + $i) . ",1\n"; // no click of the account
        }
        $text .= "101,oops\nxyz,2\n101,2.25\n100,1\n";
        $stream = static function (string $text) {
            $h = fopen('php://temp', 'r+');
            fwrite($h, $text);
            rewind($h);
            return $h;
        };
        $importer = new RevenueUploadImporter(new Connection(self::$db), $this->repo);

        $preview = $importer->preview(1, $stream($text), 0, 1);
        $import = $importer->import(1, 'big.csv', $stream($text), 0, 1);

        foreach (['preview' => $preview, 'import' => $import] as $what => $r) {
            self::assertSame($listed + 7, $r['skipped'], $what);
            self::assertCount($listed, $r['lines'], "$what lists at most LISTED_LINES lines");
            self::assertSame(['line' => 1, 'status' => 'header'], ['line' => $r['lines'][0]['line'], 'status' => $r['lines'][0]['status']], "$what lists the header first");
            self::assertSame(3, $r['lines'][1]['line'], "$what lists the lines not recorded, in file order");
            self::assertSame(8, $r['unlisted'], "$what: header + $listed + 7 skipped, $listed listed");
            self::assertSame([
                'no click with this subid in your account' => $listed + 5,
                'the commission is not a number' => 1,
                'not a subid (a click id is a whole number)' => 1,
            ], $r['reasons'], "$what counts every skipped line by reason, listed or not");
            self::assertSame(['100' => '2.50000', '101' => '2.25000'], array_map('strval', $r['totals']), $what);
            self::assertSame('4.75000', $r['total'], $what);
        }
        self::assertSame(3, $preview['would_record']);
        self::assertSame(3, $import['recorded']);
        self::assertSame('2.50000', $this->clickState(100)['payout']);
    }

    /** fgetcsv() with a length split a longer record into two lines. */
    public function testALongRecordIsReadAsOneLine(): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        $this->click(101, 7);
        $text = "note,subid,amount\n" . str_repeat('x', 150000) . ",100,2.50\nshort,101,1\n";
        $stream = static function (string $text) {
            $h = fopen('php://temp', 'r+');
            fwrite($h, $text);
            rewind($h);
            return $h;
        };
        $importer = new RevenueUploadImporter(new Connection(self::$db), $this->repo);

        foreach (['preview' => $importer->preview(1, $stream($text), 1, 2), 'import' => $importer->import(1, 'long.csv', $stream($text), 1, 2)] as $what => $r) {
            self::assertSame(0, $r['skipped'], $what);
            self::assertSame(['100' => '2.50000', '101' => '1.00000'], array_map('strval', $r['totals']), "$what records the long line and the one after it");
            self::assertSame([1], array_column($r['lines'], 'line'), "$what lists only the header");
        }
    }

    public function testAPreviewRefusesAStreamItCannotReadTwice(): void
    {
        $importer = new RevenueUploadImporter(new Connection(self::$db), $this->repo);
        $pipe = popen('true', 'r');
        self::assertIsResource($pipe);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('preview() needs a seekable stream');
        try {
            $importer->preview(1, $pipe, 0, 1);
        } finally {
            pclose($pipe);
        }
    }

    public function testAHeaderlessFileStillListsItsFirstLine(): void
    {
        $this->campaign(7);
        $this->click(101, 7);
        $h = fopen('php://memory', 'r+');
        fwrite($h, "101.5,7\n101,4\n");
        rewind($h);

        $import = (new RevenueUploadImporter(new Connection(self::$db), $this->repo))->import(1, 'c.csv', $h, 0, 1);

        self::assertSame(1, $import['recorded']);
        self::assertSame(
            ['line' => 1, 'subid' => '101.5', 'amount' => '7', 'status' => 'header', 'reason' => 'read as the header row (not a subid)'],
            $import['lines'][0],
            'a malformed first subid in a file with no header is listed, not lost'
        );
    }

    public function testClearingASubidDeletesItsRowsAndItsLead(): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        $this->click(101, 7, '20.00', 1); // a pre-ledger lead with no rows
        $this->record(100, ['payout' => '5', 'transaction_id' => 'A']);

        self::assertSame(2, $this->repo->clearClicks(1, [100, 101, 999]));

        self::assertSame(0, $this->clickState(100)['lead']);
        self::assertSame(0, $this->clickState(101)['lead']);
        self::assertSame(['1'], array_values(array_unique(array_column($this->rows(100), 'deleted'))));
        self::assertSame('legacy_baseline', $this->rows(101)[0]['source'], 'the pre-ledger value is recorded, then cleared');
        self::assertSame('1', (string) $this->rows(101)[0]['deleted']);
    }

    /** @return array{leads: int, payout: string}|null The click's row in the table every report reads. */
    private function reportRow(int $clickId): ?array
    {
        $row = self::$db->query("SELECT leads, payout FROM 202_dataengine WHERE click_id=$clickId")->fetch_assoc();

        return $row === null ? null : ['leads' => (int) $row['leads'], 'payout' => (string) $row['payout']];
    }

    public function testEveryWriteRefreshesTheReportRowOfItsClick(): void
    {
        // The reports read 202_dataengine, not 202_clicks. A conversion that
        // changed the click but not its report row never showed up in any
        // report: the API, the upload and the subid pages all went through
        // record() without re-rolling the click.
        $this->campaign(7);
        $this->click(100, 7);
        self::assertNull($this->reportRow(100), 'no report row before anything happens');

        $a = $this->record(100, ['payout' => '5', 'transaction_id' => 'A']);
        self::assertSame(['leads' => 1, 'payout' => '5.00'], $this->reportRow(100), 'recorded: the report sees the lead');

        $b = $this->record(100, ['payout' => '12', 'transaction_id' => 'B']);
        self::assertSame('12.00', $this->reportRow(100)['payout'], 'replaced: the report sees the new value');

        $this->repo->softDelete((int) $b['convId'], 1);
        self::assertSame('5.00', $this->reportRow(100)['payout'], 'deleted: the report falls back');

        $this->repo->softDelete((int) $a['convId'], 1);
        self::assertSame(0, $this->reportRow(100)['leads'], 'the last one deleted: no longer a lead in the report');

        $this->record(100, ['payout' => '7', 'transaction_id' => 'C']);
        self::assertSame(1, $this->reportRow(100)['leads']);
        $this->repo->clearClicks(1, [100]);
        self::assertSame(0, $this->reportRow(100)['leads'], 'cleared: the report sees it');
    }

    public function testEveryCountedChangeIsQueuedForAttributionInTheSameTransaction(): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        $a = $this->record(100, ['payout' => '5', 'transaction_id' => 'A']);
        $b = $this->record(100, ['payout' => '10', 'transaction_id' => 'B']);

        $pending = self::$db->query('SELECT conv_id, reason, enqueue_seq FROM 202_attribution_pending ORDER BY conv_id')->fetch_all(MYSQLI_ASSOC);
        self::assertSame([(string) $a['convId'], (string) $b['convId']], array_column($pending, 'conv_id'));
        self::assertSame('counted_state', $pending[0]['reason'], 'A was queued again when B superseded it');
        self::assertSame('2', (string) $pending[0]['enqueue_seq']);

        // A reversal carries no supersession of its own: it stops netting
        // when a later sale supersedes the sale it reverses, and starts again
        // when that sale counts again. Both flips are counted-state changes
        // and must reach the outbox like any other.
        $this->click(101, 7);
        $sale = $this->record(101, ['payout' => '5', 'transaction_id' => 'S-1']);
        $rev = $this->record(101, ['transaction_id' => 'S-1', 'reversal' => true]);
        self::$db->query('DELETE FROM 202_attribution_pending');

        $later = $this->record(101, ['payout' => '10', 'transaction_id' => 'S-2']);
        self::assertSame(['lead' => 1, 'payout' => '10.00000', 'spy_payout' => '10.00'], $this->clickState(101), 'S-2 replaced S-1 and its reversal');
        $pending = self::$db->query('SELECT conv_id, reason FROM 202_attribution_pending ORDER BY conv_id')->fetch_all(MYSQLI_ASSOC);
        self::assertSame(
            [(string) $sale['convId'], (string) $rev['convId'], (string) $later['convId']],
            array_column($pending, 'conv_id'),
            'the superseded sale, the reversal that stopped netting, and the new sale are all queued'
        );
        self::assertSame('counted_state', $pending[1]['reason'], 'the reversal is queued as a counted-state change');

        self::$db->query('DELETE FROM 202_attribution_pending');
        $this->repo->softDelete((int) $later['convId'], 1);
        self::assertSame(['lead' => 1, 'payout' => '0.00000', 'spy_payout' => '0.00'], $this->clickState(101), 'S-1 counts again, net of its reversal');
        $pending = self::$db->query('SELECT conv_id FROM 202_attribution_pending ORDER BY conv_id')->fetch_all(MYSQLI_ASSOC);
        self::assertSame(
            [(string) $sale['convId'], (string) $rev['convId'], (string) $later['convId']],
            array_column($pending, 'conv_id'),
            'deleting S-2 queues it, the sale that counts again, and the reversal that nets again'
        );
    }

    private static function truncateLtv(): void
    {
        foreach (['202_customers', '202_customer_aliases', '202_revenue_events', '202_revenue_line_items'] as $t) {
            self::$db->query('TRUNCATE TABLE ' . $t);
        }
    }

    /**
     * A customer's LTV as the cache holds it and as the revenue ledger sums
     * it (what ltv_maintenance.php reconciles the cache to), both asserted.
     */
    private function assertLtv(string $ref, string $expected, string $message = ''): void
    {
        $c = self::$db->query(
            'SELECT customer_id, total_revenue FROM 202_customers WHERE primary_ref='
            . "'" . self::$db->real_escape_string($ref) . "'"
        )->fetch_assoc();
        self::assertNotNull($c, "customer $ref exists");
        $sum = self::$db->query(
            'SELECT COALESCE(SUM(amount), 0) AS s FROM 202_revenue_events WHERE customer_id=' . (int) $c['customer_id']
        )->fetch_assoc();

        self::assertSame(
            ['cached' => $expected, 'ledger' => $expected],
            [
                'cached' => number_format((float) $c['total_revenue'], 2, '.', ''),
                'ledger' => number_format((float) $sum['s'], 2, '.', ''),
            ],
            $message
        );
    }

    /**
     * Codex P2 on PR #157: a $10 sale and its -$10 reversal net to $0 in LTV.
     * Deleting the sale voided its event (-$10) while the reversal's -$10
     * stayed, so the customer ended at -$10 although the conversion ledger
     * counts neither row (a reversal nets only while its sale counts). The
     * delete now voids the live reversal's event with the sale's, in the same
     * transaction, so LTV and the ledger agree at every step — and deleting
     * the reversal afterwards changes nothing, because its event is already
     * voided under the same key.
     */
    public function testDeletingASaleWhoseReversalIsLiveKeepsLtvWithTheLedger(): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        $customer = ['customer_ref' => 'rev-ltv-1', 'customer_ref_type' => 'custom'];

        $sale = $this->record(100, ['payout' => '10', 'transaction_id' => 'S-1'] + $customer);
        $rev = $this->record(100, ['transaction_id' => 'S-1', 'reversal' => true] + $customer);
        $saleId = (int) $sale['convId'];
        $revId = (int) $rev['convId'];
        self::assertSame($saleId, (int) $rev['reversesConvId']);
        self::assertSame('0.00000', $this->clickState(100)['payout']);
        $this->assertLtv('rev-ltv-1', '0.00', 'the sale and its reversal net to nothing');

        // The API's DELETE, previewed and then performed: the preview names
        // the reversal and what happens to it.
        $api = new \Api\V3\Controllers\ConversionsController(self::$db, 1);
        $preview = $api->deletePreview($saleId)['data'];
        self::assertSame(
            [['resource' => 'conversions', 'count' => 1, 'ids' => [$revId], 'effect' => 'reversal_stops_netting']],
            $preview['cascade']
        );
        self::assertStringContainsString('Conversion ' . $revId . ' reverses it', $preview['note']);
        self::assertSame([], $api->deletePreview($revId)['data']['cascade'], 'a reversal has no reversal of its own');

        $api->delete($saleId);

        self::assertSame(
            ['lead' => 0, 'payout' => '0.00000', 'spy_payout' => '0.00'],
            $this->clickState(100),
            'the ledger counts neither row'
        );
        $this->assertLtv('rev-ltv-1', '0.00', 'and neither does LTV');
        self::assertSame('0', (string) $this->rows(100)[1]['deleted'], 'the reversal row stays, not netting');

        $this->repo->softDelete($revId, 1);
        $this->assertLtv('rev-ltv-1', '0.00', 'deleting the reversal after its sale voids nothing twice');
        $voids = self::$db->query(
            "SELECT COUNT(*) AS n FROM 202_revenue_events WHERE idempotency_key = 'void:conv:" . $revId . "'"
        )->fetch_assoc();
        self::assertSame('1', (string) $voids['n']);
    }

    /**
     * The same with a second sale that replaced the first: the ledger counts
     * S-2 ($10) whether or not S-1 and its reversal are deleted, so LTV must
     * stay at $10 across the delete (it fell to $0 before the fix).
     */
    public function testDeletingAReplacedSaleWhoseReversalIsLiveKeepsTheNewSale(): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        $customer = ['customer_ref' => 'rev-ltv-2', 'customer_ref_type' => 'custom'];
        $sale = $this->record(100, ['payout' => '10', 'transaction_id' => 'S-1'] + $customer);
        $this->record(100, ['transaction_id' => 'S-1', 'reversal' => true] + $customer);
        $this->record(100, ['payout' => '10', 'transaction_id' => 'S-2'] + $customer);
        $this->assertLtv('rev-ltv-2', '10.00');

        $this->repo->softDelete((int) $sale['convId'], 1);

        self::assertSame('10.00000', $this->clickState(100)['payout']);
        $this->assertLtv('rev-ltv-2', '10.00');
    }

    /** Clearing a subid deletes the sale and its reversal together: nothing is left, in either. */
    public function testClearingASubidWithAReversedSaleLeavesLtvAtZero(): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        $customer = ['customer_ref' => 'rev-ltv-3', 'customer_ref_type' => 'custom'];
        $this->record(100, ['payout' => '10', 'transaction_id' => 'S-1'] + $customer);
        $this->record(100, ['transaction_id' => 'S-1', 'reversal' => true] + $customer);
        $this->record(100, ['payout' => '4', 'transaction_id' => 'S-2'] + $customer);

        self::assertSame(1, $this->repo->clearClicks(1, [100]));

        self::assertSame(0, $this->clickState(100)['lead']);
        $this->assertLtv('rev-ltv-3', '0.00');
    }

    public static function goalRefunds(): iterable
    {
        yield 'partial refund' => [7];
        yield 'full refund' => [30];
    }

    public static function revivedPayments(): iterable
    {
        yield from self::goalRefunds();
        yield 'free conversion' => [0];
    }

    /** @dataProvider revivedPayments */
    public function testRevivedPaymentHistorySurvivesARefund(int $amount): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        $goal = $this->repo->record(1, [
            'click_id' => 100, 'source' => 'goal', 'payout' => $amount ? '30' : '0', 'transaction_id' => 'single',
            'customer_ref' => 'single-buyer', 'customer_ref_type' => 'custom',
        ], \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID);
        $id = (int) $goal['convId'];
        $conn = new Connection(self::$db);
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $measures = new \Prosper202\Ltv\Cohort\CohortMeasures($conn);
        $customer = ['customer_id' => $goal['customerId']];
        $profile = ['export' => ['version' => 1, 'profiles' => [$customer + ['events' => []]]]];
        if ($amount > 0) {
            $api->recordRevenue($customer + [
                'transaction_id' => 'single-refund', 'external_ref' => 'single', 'event_type' => 'refund',
                'amount' => $amount, 'currency' => 'USD', 'occurred_at' => time(),
            ]);
        }
        $check = function (bool $live) use ($amount, $measures, $api, $profile): void {
            $now = time();
            $group = $measures->makeup(1, 0, $now + 1, $now);
            self::assertSame((int) ($live && $amount === 30), $group['refunded']);
            self::assertSame((int) ($live && $amount > 0 && $amount < 30), $group['customers']);
            $preview = $api->previewReconciliation($profile)['data'];
            self::assertSame($live && $amount > 0, $preview['profiles'][0]['first_payment_at'] !== null);
            $this->assertLtv('single-buyer', number_format($live && $amount > 0 ? 30 - $amount : 0, 2));
        };
        $check(true);
        for ($cycle = 0; $cycle < 2; $cycle++) {
            $conn->transaction(function () use ($conn, $id) {
                (new MysqlConversionLedger($conn))->lockClick(100);
                return $this->repo->retireGoalRowInTransaction($id, 1, SupersededReason::REEVALUATION);
            });
            $check(false);
            $conn->transaction(function () use ($conn, $id, $goal) {
                (new MysqlConversionLedger($conn))->lockClick(100);
                return $this->repo->reviveGoalRowInTransaction($id, 1, 100, (string) $goal['dedupeKey']);
            });
            $check(true);
        }
    }

    public function testDeletedReversalDoesNotBlockAnUnrelatedApprovedRefund(): void
    {
        $this->campaign(7, 'accumulate');
        $this->click(100, 7);
        $ref = ['customer_ref' => 'two-sales', 'customer_ref_type' => 'custom'];
        $sale = $this->record(100, $ref + ['payout' => '40', 'transaction_id' => 'sale-A']);
        $paid = (int) self::$db->query('SELECT occurred_at FROM 202_revenue_events WHERE conv_id='
            . (int) $sale['convId'])->fetch_row()[0];
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $customer = ['customer_id' => $sale['customerId']];
        $payment = ['event_type' => 'purchase', 'currency' => 'USD', 'occurred_at' => $paid];
        $api->recordRevenue($customer + $payment + ['transaction_id' => 'sale-B', 'amount' => 60]);
        $body = ['export' => ['version' => 1, 'profiles' => [$customer + ['events' => [
            $payment + ['transaction_id' => 'sale-A', 'amount' => 40],
            $payment + ['transaction_id' => 'sale-C', 'amount' => 5],
            ['transaction_id' => 'refund-B', 'event_type' => 'refund', 'refund_of' => 'sale-B',
                'amount' => 8, 'currency' => 'USD', 'occurred_at' => $paid],
        ]]]]];
        $preview = static fn () => $api->previewReconciliation($body)['data'];
        $before = $preview();
        self::assertSame(['matched', 'missing_payment', 'missing_refund'], array_column($before['rows'], 'status'));
        $batch = ['batch_id' => $before['batch_id']];
        $partial = $api->applyReconciliation($batch + $body + ['limit' => 1])['data'];
        self::assertSame(1, $partial['outstanding']);
        $reversal = $this->record(100, $ref + ['transaction_id' => 'sale-A', 'reversal' => true]);
        self::assertSame('hold', $preview()['rows'][2]['status']);
        $this->repo->softDelete((int) $reversal['convId'], 1);
        self::assertSame(['matched', 'matched', 'missing_refund'], array_column($preview()['rows'], 'status'));
        $receipt = $api->applyReconciliation($batch)['data'];
        self::assertSame(['matched', 'recorded', 'recorded'], array_column($receipt['rows'], 'status'));
        $this->assertLtv('two-sales', '97.00');
    }

    /** @dataProvider goalRefunds */
    public function testRefundAfterGoalRevivalVoidsOnlyTheRemainingPurchase(int $amount): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        $goal = $this->repo->record(1, [
            'click_id' => 100, 'source' => 'goal', 'payout' => '30', 'transaction_id' => 'G-1',
            'customer_ref' => 'revived-buyer', 'customer_ref_type' => 'custom',
        ], \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID);
        $goalId = (int) $goal['convId'];
        $conn = new Connection(self::$db);
        $lock = fn () => (new MysqlConversionLedger($conn))->lockClick(100);
        $retire = function () use ($lock, $goalId) {
            $lock();

            return $this->repo->retireGoalRowInTransaction($goalId, 1, SupersededReason::REEVALUATION);
        };
        $revive = function () use ($lock, $goalId, $goal) {
            $lock();

            return $this->repo->reviveGoalRowInTransaction($goalId, 1, 100, (string) $goal['dedupeKey']);
        };
        $api = new \Api\V3\Controllers\LtvController(self::$db, 1);
        $timeline = ['export' => ['version' => 1, 'profiles' => [
            ['customer_id' => $goal['customerId'], 'events' => []],
        ]]];
        $first = static fn (): ?int => $api->previewReconciliation($timeline)['data']['profiles'][0]['first_payment_at'];
        self::$db->query("UPDATE 202_revenue_events SET occurred_at=1700000000 WHERE conv_id=$goalId");
        self::assertSame(1700000000, $first());
        $conn->transaction($retire);
        self::assertNull($first());
        $conn->transaction($revive);
        $this->assertLtv('revived-buyer', '30.00');
        self::$db->query("UPDATE 202_revenue_events SET occurred_at=1700000100 WHERE idempotency_key='reinstate:conv:$goalId:1'");
        self::assertSame(1700000100, $first());
        $api->recordRevenue(['customer_id' => $goal['customerId'], 'transaction_id' => 'other-sale',
            'event_type' => 'purchase', 'amount' => 15, 'currency' => 'USD', 'occurred_at' => 1700000200]);
        $check = function (int $expected) use ($conn): void {
            $this->assertLtv('revived-buyer', number_format($expected, 2));
            $measures = new \Prosper202\Ltv\Cohort\CohortMeasures($conn);
            $now = time();
            self::assertSame(1, $measures->makeup(1, 0, $now + 1, $now)['customers']);
            $rows = $measures->revenue(1, null, 'USD', 'UTC', 0, $now + 1, $now);
            self::assertEquals($expected, array_sum(array_column($rows, 'revenue')));
            // A read-only installation uses a separate query for the source page.
            $page = [];
            $measures->unstagedSourcePage(
                1,
                'ppc_network',
                'USD',
                'UTC',
                0,
                $now + 1,
                $now,
                10,
                0,
                static function (string $kind, array $row) use (&$page): void {
                    $page[$kind][] = $row;
                }
            );
            foreach (['revenue', 'sourceRevenue'] as $kind) {
                self::assertEquals($expected, array_sum(array_column($page[$kind] ?? [], 'revenue')), $kind);
            }
        };
        $refund = ['event_type' => 'refund', 'refund_of' => 'G-1', 'transaction_id' => 'refund-after-revival',
            'amount' => $amount, 'currency' => 'USD', 'occurred_at' => time()];
        $body = ['export' => ['version' => 1, 'profiles' => [['customer_id' => $goal['customerId'], 'events' => [$refund]]]]];
        self::assertSame('missing_refund', $api->previewReconciliation($body)['data']['rows'][0]['status']);
        $api->recordRevenue(['customer_id' => $goal['customerId'], 'external_ref' => 'G-1',
            'transaction_id' => 'refund-after-revival', 'event_type' => 'refund',
            'amount' => $amount, 'currency' => 'USD', 'occurred_at' => time()]);
        $check(45 - $amount);
        self::assertSame(1700000100, $first());
        $conn->transaction($retire);
        self::assertSame(1700000200, $first());
        $check(15);
        $conn->transaction($revive);
        $check(45 - $amount);
        $this->repo->softDelete($goalId, 1);
        $check(15);
        $preview = $api->previewReconciliation($timeline)['data'];
        self::assertSame(1700000200, $preview['profiles'][0]['first_payment_at']);
        $api->applyReconciliation(['batch_id' => $preview['batch_id']] + $timeline);
        $receipt = $api->reconciliationReceipt($preview['batch_id'])['data'];
        self::assertSame(1700000200, $receipt['profiles'][0]['first_payment_at']);
        self::assertSame(1, (int) self::$db->query("SELECT order_count FROM 202_customers WHERE primary_ref='revived-buyer'")->fetch_row()[0]);
    }

    /**
     * The goals engine retires a goal row and may revive it. A reversal of
     * that row stops netting while it is retired and nets again when it is
     * revived, so its LTV event is voided with the retirement and posted
     * again with the revival (without that, LTV read +$10 after the revival
     * while the ledger netted the pair to $0).
     */
    public function testRetiringAndRevivingAReversedGoalRowMovesItsReversalsLtvWithIt(): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        $customer = ['customer_ref' => 'rev-ltv-4', 'customer_ref_type' => 'custom'];
        $goal = $this->repo->record(
            1,
            ['click_id' => 100, 'source' => 'goal', 'payout' => '10', 'transaction_id' => 'G-1'] + $customer, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID
        );
        $goalId = (int) $goal['convId'];
        $this->record(100, ['transaction_id' => 'G-1', 'reversal' => true] + $customer);
        $this->assertLtv('rev-ltv-4', '0.00');

        $conn = new Connection(self::$db);
        // As the goals engine does: the click's lock first in each transaction.
        $lock = fn () => (new MysqlConversionLedger($conn))->lockClick(100);
        $retire = function () use ($lock, $goalId) {
            $lock();

            return $this->repo->retireGoalRowInTransaction($goalId, 1, SupersededReason::REEVALUATION);
        };
        $conn->transaction($retire);
        self::assertSame('0.00000', $this->clickState(100)['payout']);
        $this->assertLtv('rev-ltv-4', '0.00', 'retired: neither row counts');

        $dedupeKey = (string) $goal['dedupeKey'];
        $conn->transaction(function () use ($lock, $goalId, $dedupeKey) {
            $lock();

            return $this->repo->reviveGoalRowInTransaction($goalId, 1, 100, $dedupeKey);
        });
        self::assertSame('0.00000', $this->clickState(100)['payout'], 'revived: the sale counts, net of its reversal');
        $this->assertLtv('rev-ltv-4', '0.00', 'and so does LTV');

        $conn->transaction($retire);
        $this->assertLtv('rev-ltv-4', '0.00', 'a second retirement voids the second generation');
    }

    public function testCountedAmountUsesTheIndexAndWorksWithoutIt(): void
    {
        $this->campaign(8, 'accumulate');
        $this->click(101, 8);
        $this->record(101, ['payout' => '10', 'transaction_id' => 'A-1']);
        $this->record(101, ['payout' => '-4', 'transaction_id' => 'A-1']);
        $sql = 'SELECT c.conv_id, ' . \Prosper202\Attribution\CountedAmount::sql('c')
            . ' AS amount FROM 202_conversion_logs c '
            . \Prosper202\Attribution\CountedAmount::reversalsJoin('c') . ' ORDER BY c.conv_id';
        $indexed = self::$db->query($sql)->fetch_all(MYSQLI_ASSOC);
        // No lookup per conversion, on any engine: that shape read the whole ledger per row on MariaDB 11 (M4R1).
        $plan = self::$db->query('EXPLAIN ' . $sql)->fetch_all(MYSQLI_ASSOC);
        self::assertSame([], array_values(array_filter(
            $plan,
            static fn (array $row): bool => str_contains(strtoupper((string) $row['select_type']), 'DEPENDENT')
        )), 'a dependent subquery in the plan');
        self::assertTrue(self::$db->query('ALTER TABLE 202_conversion_logs DROP INDEX reverses_conv_id'));
        try {
            $unindexed = self::$db->query($sql)->fetch_all(MYSQLI_ASSOC);
            self::assertSame($indexed, $unindexed);
            self::assertSame('6.00000', $unindexed[0]['amount']);
            self::assertEquals(0, $unindexed[1]['amount']);
        } finally {
            self::assertTrue(self::$db->query('ALTER TABLE 202_conversion_logs ADD KEY reverses_conv_id (reverses_conv_id)'));
        }
    }

    /**
     * CountedAmount::sql() is of() in SQL (a report sums it where of() is
     * read one row at a time): both over the same rows, in every shape the
     * rule names — a plain sale, a partial and a full reversal, a deleted
     * reversal, a deleted and a superseded sale, and a reversal itself.
     */
    public function testCountedAmountSqlAgreesWithOfOnEveryShape(): void
    {
        $this->campaign(7);
        $this->campaign(8, 'accumulate');
        $this->click(100, 7);
        $this->click(101, 8);
        $this->click(102, 8);
        $this->record(100, ['payout' => '10', 'transaction_id' => 'P-1']);          // superseded by P-2
        $this->record(100, ['payout' => '7', 'transaction_id' => 'P-2']);           // plain
        $this->record(101, ['payout' => '10', 'transaction_id' => 'A-1']);
        $this->record(101, ['payout' => '-4', 'transaction_id' => 'A-1']);          // partial reversal
        $this->record(101, ['payout' => '5', 'transaction_id' => 'A-2']);
        $this->record(101, ['transaction_id' => 'A-2', 'reversal' => true]);        // full reversal
        $this->record(102, ['payout' => '6', 'transaction_id' => 'B-1']);
        $revB = $this->record(102, ['payout' => '-6', 'transaction_id' => 'B-1']);  // reversal, then deleted
        $this->repo->softDelete((int) $revB['convId'], 1);
        $gone = $this->record(102, ['payout' => '3', 'transaction_id' => 'B-2']);   // deleted sale
        $this->repo->softDelete((int) $gone['convId'], 1);

        $conn = new Connection(self::$db);
        $rows = self::$db->query(
            'SELECT c.conv_id, c.click_payout, c.payable, c.deleted, c.superseded_reason, c.reverses_conv_id, '
            . \Prosper202\Attribution\CountedAmount::sql('c') . ' AS counted_sql, '
            . \Prosper202\Attribution\CountedAmount::sqlOrNull('c') . ' AS counted_or_null'
            . ' FROM 202_conversion_logs c '
            . \Prosper202\Attribution\CountedAmount::reversalsJoin('c') . ' ORDER BY c.conv_id'
        )->fetch_all(MYSQLI_ASSOC);
        self::assertCount(9, $rows);
        $seen = [];
        $counts = [];
        foreach ($rows as $row) {
            $of = \Prosper202\Attribution\CountedAmount::of($conn, $row, true);
            $expected = \Prosper202\Conversion\Ledger\Amount::fromUnits($of ?? 0);
            $actual = \Prosper202\Conversion\Ledger\Amount::fromUnits(\Prosper202\Conversion\Ledger\Amount::toUnits((string) $row['counted_sql']));
            self::assertSame($expected, $actual, 'conversion ' . $row['conv_id']);
            // sqlOrNull() is NULL exactly where of() is null, and the amount elsewhere.
            self::assertSame(
                $of === null ? null : \Prosper202\Conversion\Ledger\Amount::fromUnits($of),
                $row['counted_or_null'] === null ? null : \Prosper202\Conversion\Ledger\Amount::fromUnits(\Prosper202\Conversion\Ledger\Amount::toUnits((string) $row['counted_or_null'])),
                'conversion ' . $row['conv_id'] . ', or null'
            );
            $seen[] = $expected;
            $counts[] = $of !== null;
        }
        self::assertSame([false, true, true, false, false, false, true, false, false], $counts);
        // The shapes are real: something counts in full, in part, and not at all.
        self::assertSame(['0.00000', '7.00000', '6.00000', '0.00000', '0.00000', '0.00000', '6.00000', '0.00000', '0.00000'], $seen);
    }

    public function testAFailedInsertLeavesNeitherARowNorAChangedClick(): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        try {
            // Strict mode refuses an event name longer than its column; the
            // whole transaction (row, click, outbox) must roll back.
            $this->record(100, ['payout' => '5', 'transaction_id' => 'A', 'event_name' => str_repeat('e', 300)]);
            self::fail('an over-long event name was stored');
        } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
            // A failed assertion is the test's verdict, never the error this catch is for.
            throw $failed;
        } catch (\Throwable) {
            self::addToAssertionCount(1);
        }
        self::assertSame([], $this->rows(100));
        self::assertSame(0, $this->clickState(100)['lead']);
        self::assertSame('0', (string) self::$db->query('SELECT COUNT(*) AS n FROM 202_attribution_pending')->fetch_assoc()['n']);
    }
}
