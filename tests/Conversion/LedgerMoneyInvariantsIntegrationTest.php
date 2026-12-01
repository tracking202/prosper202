<?php

declare(strict_types=1);

namespace Tests\Conversion;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\AmountOutOfRange;
use Prosper202\Conversion\Ledger\ClickValueCalculator;
use Prosper202\Conversion\Ledger\LedgerReportSql;
use Prosper202\Conversion\Ledger\LedgerRow;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Conversion\Ledger\PayoutMode;
use Prosper202\Conversion\Ledger\ReversalException;
use Prosper202\Conversion\Ledger\SupersededReason;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickRollupSql;
use Prosper202\Database\SchemaInstaller;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * The ledger's money rules against a real server, after every step of
 * generated histories of one click (documentation/invariants/money.md,
 * MONEY-12 to MONEY-17): the click's cached value is its rows' value, the
 * reports' SQL counts the rows the calculator counts, a request sent twice
 * changes nothing the second time, a reversal that names no amount undoes
 * its sale exactly, and Shopify's partial refunds never pass their sale.
 *
 * Skips unless P202_TEST_DB_HOST (and friends) name a scratch database.
 *
 * @group integration
 */
final class LedgerMoneyInvariantsIntegrationTest extends TestCase
{
    private const USER = 1;

    private static ?\mysqli $db = null;
    private Connection $conn;
    private MysqlConversionRepository $repo;
    private int $nextClick = 1000;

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
        foreach (['202_conversion_logs', '202_clicks', '202_clicks_spy', '202_aff_campaigns', '202_attribution_pending',
            '202_dataengine', '202_exchange_rates', '202_users_pref', '202_currency_changes', '202_customers',
            '202_revenue_events', '202_customer_aliases'] as $t) {
            self::$db->query('TRUNCATE TABLE ' . $t);
        }
        $this->conn = new Connection(self::$db);
        $this->repo = new MysqlConversionRepository($this->conn);
        self::fixture("INSERT INTO 202_users_pref SET user_id=" . self::USER . ", user_account_currency='USD'");
        foreach ([1 => 'replace', 2 => 'accumulate'] as $id => $mode) {
            self::fixture("INSERT INTO 202_aff_campaigns SET aff_campaign_id=$id, user_id=" . self::USER . ", aff_network_id=1,
                aff_campaign_name='c$id', aff_campaign_url='http://x', aff_campaign_payout=10.00, aff_campaign_time=1,
                aff_campaign_currency='USD', aff_campaign_foreign_payout=0, payout_mode='$mode'");
        }
        self::fixture("INSERT INTO 202_aff_campaigns SET aff_campaign_id=3, user_id=" . self::USER . ", aff_network_id=1,
            aff_campaign_name='c3', aff_campaign_url='http://x', aff_campaign_payout=10.00, aff_campaign_time=1,
            aff_campaign_currency='EUR', aff_campaign_foreign_payout=9.00, payout_mode='accumulate'");
    }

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

    private function click(int $campaign): int
    {
        $id = $this->nextClick++;
        foreach (['202_clicks', '202_clicks_spy'] as $t) {
            self::fixture("INSERT INTO $t SET click_id=$id, user_id=" . self::USER . ", aff_campaign_id=$campaign,
                click_payout=10.00, click_cpc=0, click_lead=0, click_time=1700000000");
        }

        return $id;
    }

    /** @return array{clicks: array<string, mixed>, spy: array<string, mixed>, rows: int} */
    private function state(int $clickId): array
    {
        $read = static fn (string $t): array => (array) self::$db->query("SELECT click_lead, click_payout FROM $t WHERE click_id=$clickId")->fetch_assoc();

        return [
            'clicks' => $read('202_clicks'),
            'spy' => $read('202_clicks_spy'),
            'rows' => (int) self::$db->query("SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id=$clickId")->fetch_row()[0],
        ];
    }

    /**
     * One step of a history. Refusals the writer names are part of the
     * history; anything else fails the case.
     *
     * @param array<string, mixed> $op
     */
    private function apply(int $clickId, array $op): void
    {
        try {
            if ($op['do'] === 'delete') {
                $live = self::$db->query("SELECT conv_id FROM 202_conversion_logs WHERE click_id=$clickId AND deleted=0 ORDER BY conv_id")->fetch_all();
                if ($live !== []) {
                    $this->repo->softDelete((int) $live[$op['nth'] % count($live)][0], self::USER);
                }

                return;
            }
            $data = ['click_id' => $clickId, 'source' => $op['source'] ?? 'api']
                + (isset($op['customer_ref']) ? ['customer_ref' => $op['customer_ref']] : ['skip_ltv' => true]);
            foreach (['transaction_id', 'payout', 'reversal', 'reversal_ref'] as $key) {
                if (isset($op[$key])) {
                    $data[$key] = $op[$key];
                }
            }
            $this->repo->record(self::USER, $data, MatchMethod::CLICK_ID);
        } catch (ReversalException | AmountOutOfRange) {
            // No such sale, reversed already, nothing left, or a click value
            // past what its column holds: refused, and nothing was written.
        }
    }

    /** MONEY-12, MONEY-13: the cache is the rows, and the SQL reads the rows as the calculator does. */
    private function assertTheClickIsItsRows(int $clickId, PayoutMode $mode, string $after): void
    {
        $state = $this->state($clickId);
        $rows = (new MysqlConversionLedger($this->conn))->loadRows($clickId);
        $value = ClickValueCalculator::calculate($rows, $mode);

        self::assertSame($state['clicks']['click_lead'], $state['spy']['click_lead'], "$after: the Spy copy's click_lead");
        $managed = array_filter($rows, static fn (LedgerRow $r): bool => $r->supersededReason !== SupersededReason::PRE_LEDGER) !== [];
        if ($rows !== [] && !$managed) {
            // Only pre-ledger rows: no write has carried the click's value in
            // yet (ensureManaged()), and its cache is all that knows it.
            self::assertFalse($value->lead, "$after: a pre-ledger row counts");
            self::assertSame(['1', '10.00000'], [$state['clicks']['click_lead'], $state['clicks']['click_payout']], "$after: an unmanaged click's cache changed");

            return;
        }
        self::assertSame($value->lead ? 1 : 0, (int) $state['clicks']['click_lead'], "$after: click_lead");
        if ($value->lead) {
            self::assertSame(Amount::fromUnits((int) $value->valueUnits), (string) $state['clicks']['click_payout'], "$after: click_payout is not its rows' value");
            self::assertSame(Amount::fromUnits((int) $value->valueUnits), (string) $state['spy']['click_payout'], "$after: the Spy copy of the value");
        }
        self::assertSame(array_keys($value->counted), array_keys(ClickValueCalculator::countedAsStored($rows)), "$after: the stored marks");

        $sql = self::$db->query('SELECT cl.conv_id, cl.click_payout FROM 202_conversion_logs cl WHERE cl.click_id = ' . $clickId
            . ' AND ' . LedgerReportSql::countedPredicate('cl') . ' ORDER BY cl.conv_id')->fetch_all(MYSQLI_ASSOC);
        self::assertSame(array_keys($value->counted), array_map(static fn (array $r): int => (int) $r['conv_id'], $sql), "$after: the reports' counted rows");

        // MONEY-19: no sale has live reversals worth more than it.
        $taken = [];
        foreach ($rows as $r) {
            if ($r->reversesConvId !== null && !$r->deleted) {
                $taken[$r->reversesConvId] = ($taken[$r->reversesConvId] ?? 0) + abs($r->amountUnits);
            }
        }
        foreach ($rows as $r) {
            if (isset($taken[$r->convId])) {
                self::assertLessThanOrEqual(abs($r->amountUnits), $taken[$r->convId], "$after: conversion {$r->convId}'s reversals take back more than it");
            }
        }
        $sum = array_sum(array_map(static fn (array $r): int => Amount::toUnits((string) $r['click_payout']), $sql));
        self::assertSame($value->lead ? $value->valueUnits : 0, $value->lead ? $sum : 0, "$after: the reports' rows do not add up to the click");
    }

    /** @return array<string, mixed> */
    private static function operation(Randomizer $r): array
    {
        $tx = ['A', 'B', 'C'][$r->getInt(0, 2)];
        switch ($r->getInt(0, 9)) {
            case 0:
                return ['do' => 'delete', 'nth' => $r->getInt(0, 5)];
            case 1:
                return ['do' => 'sale'];
            case 2:
                return ['do' => 'sale', 'payout' => ['3', '0.00001', '7.5'][$r->getInt(0, 2)]];
            case 3:
                // An amount below 0 under an id: takes the sale back, or is a correction when there is none.
                return ['do' => 'sale', 'transaction_id' => $tx, 'payout' => ['-2', '-3', '-0.00001'][$r->getInt(0, 2)]];
            case 4:
            case 5:
                return ['do' => 'reversal', 'transaction_id' => $tx, 'reversal' => true] + ($r->getInt(0, 1) === 1 ? ['payout' => ['1', '3', '50'][$r->getInt(0, 2)]] : [])
                    + ($r->getInt(0, 2) === 0 ? ['reversal_ref' => 'r' . $r->getInt(1, 2)] : []);
            default:
                return ['do' => 'sale', 'transaction_id' => $tx] + ($r->getInt(0, 3) > 0 ? ['payout' => ['3', '0.00001', '7.5', '999999.99999'][$r->getInt(0, 3)]] : []);
        }
    }

    /**
     * @dataProvider modes
     */
    public function testAfterEveryStepTheClickIsItsRowsAndARepeatChangesNothing(int $campaign, PayoutMode $mode): void
    {
        $this->everyStepHolds($campaign, $mode, fn (): int => $this->click($campaign));
    }

    /**
     * The same on a click converted before the ledger: a lead whose value
     * only its cache knows, with the sale's row (transaction id A) marked
     * pre_ledger as the upgrade marks it. The first write carries the value
     * in as a baseline row, and a reversal of A nets against that.
     *
     * @dataProvider modes
     */
    public function testAfterEveryStepAPreLedgerClickIsItsRows(int $campaign, PayoutMode $mode): void
    {
        $this->everyStepHolds($campaign, $mode, function () use ($campaign): int {
            $clickId = $this->click($campaign);
            foreach (['202_clicks', '202_clicks_spy'] as $t) {
                self::fixture("UPDATE $t SET click_lead=1, click_payout=10 WHERE click_id=$clickId");
            }
            self::fixture("INSERT INTO 202_conversion_logs SET click_id=$clickId, transaction_id='A', campaign_id=$campaign,
                click_payout=10, user_id=" . self::USER . ", click_time=1700000000, conv_time=1700000100, time_difference='',
                ip='', pixel_type=0, user_agent='', deleted=0, source='postback', payable=1,
                superseded_reason='pre_ledger', dedupe_key='tx:A', currency='USD'");

            return $clickId;
        });
        self::assertGreaterThan(0, (int) self::$db->query("SELECT COUNT(*) FROM 202_conversion_logs r JOIN 202_conversion_logs t"
            . " ON t.conv_id = r.reverses_conv_id WHERE t.superseded_reason = 'pre_ledger'")->fetch_row()[0], 'no history reversed the pre-ledger sale');
    }

    /** @param callable(): int $fresh a click to run one history on */
    private function everyStepHolds(int $campaign, PayoutMode $mode, callable $fresh): void
    {
        Property::forAllSequences(
            $mode->value . ': cached value = rows = the reports\' rows; a request with an id sent twice writes once',
            $fresh,
            static fn (Randomizer $r, int $i): array => self::operation($r),
            function (int $clickId, array $op, int $i) use ($mode): void {
                $this->apply($clickId, $op);
                $this->assertTheClickIsItsRows($clickId, $mode, "step $i");
                // MONEY-14. A plain replace-mode row has no key and is never a repeat, by design.
                if (isset($op['transaction_id'])) {
                    $before = $this->state($clickId);
                    $this->apply($clickId, $op);
                    self::assertSame($before, $this->state($clickId), "step $i sent again changed the click");
                    $this->assertTheClickIsItsRows($clickId, $mode, "step $i again");
                }
            },
            40,
            10
        );
    }

    /**
     * MONEY-19. A customer's cached revenue is the sum of its revenue
     * events, after every sale, reversal and deletion on its click.
     *
     * @dataProvider modes
     */
    public function testACustomersRevenueIsTheSumOfItsEvents(int $campaign, PayoutMode $mode): void
    {
        Property::forAllSequences(
            $mode->value . ': 202_customers.total_revenue = SUM(202_revenue_events.amount)',
            fn (): int => $this->click($campaign),
            static fn (Randomizer $r, int $i): array => self::operation($r),
            function (int $clickId, array $op, int $i) use ($mode): void {
                $this->apply($clickId, $op + ($op['do'] === 'delete' ? [] : ['customer_ref' => 'customer-of-' . $clickId]));
                $this->assertTheClickIsItsRows($clickId, $mode, "step $i");
                $off = self::$db->query(
                    'SELECT c.customer_id, c.total_revenue, (SELECT COALESCE(SUM(e.amount), 0) FROM 202_revenue_events e'
                    . ' WHERE e.customer_id = c.customer_id AND e.user_id = c.user_id) AS events FROM 202_customers c HAVING total_revenue <> events'
                )->fetch_all(MYSQLI_ASSOC);
                self::assertSame([], $off, "step $i: a customer's total_revenue is not the sum of its events");
            },
            25,
            8
        );
        self::assertGreaterThan(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_revenue_events')->fetch_row()[0], 'no revenue event was written');
    }

    /** @return array<string, array{int, PayoutMode}> */
    public static function modes(): array
    {
        return ['replace' => [1, PayoutMode::REPLACE], 'accumulate' => [2, PayoutMode::ACCUMULATE]];
    }

    /**
     * MONEY-14, the case that broke it: an amount below 0 under an id no
     * sale has was recorded, and the same request again took that row back a
     * second time (-5, then -10).
     *
     * @dataProvider modes
     */
    public function testANegativeAmountSentTwiceIsRecordedOnce(int $campaign, PayoutMode $mode): void
    {
        $clickId = $this->click($campaign);
        $send = fn (): array => $this->repo->record(self::USER, [
            'click_id' => $clickId, 'transaction_id' => 'NEG', 'payout' => '-5', 'source' => 'api', 'skip_ltv' => true,
        ], MatchMethod::CLICK_ID);

        $first = $send();
        self::assertFalse($first['duplicate']);
        $second = $send();
        self::assertTrue($second['duplicate'], 'the same request again is the first one\'s repeat');
        self::assertSame($first['convId'], $second['convId']);
        self::assertSame('-5.00000', (string) $this->state($clickId)['clicks']['click_payout']);
        self::assertSame(1, $this->state($clickId)['rows']);

        // And a reversal that names it has nothing to take back.
        try {
            $this->repo->record(self::USER, [
                'click_id' => $clickId, 'transaction_id' => 'NEG', 'reversal' => true, 'source' => 'api', 'skip_ltv' => true,
            ], MatchMethod::CLICK_ID);
            self::fail('a reversal of an amount below 0 was recorded');
        } catch (ReversalException $e) {
            self::assertSame(ReversalException::CONFLICT, $e->kind);
            self::assertStringContainsString('is an amount below 0, not a sale', $e->getMessage());
        }
        self::assertSame('-5.00000', (string) $this->state($clickId)['clicks']['click_payout']);
        self::assertSame(1, $this->state($clickId)['rows']);
    }

    /**
     * MONEY-20, MONEY-21. Every amount a conversion row holds can be
     * recorded, and its click's copies hold it exactly: the Spy view's and
     * the report row's `payout` are as wide as the click's value. As
     * decimal(8,2), a value from 999999.995 refused the whole conversion
     * under a strict sql_mode, and failed the rollup of every click in its
     * hour.
     *
     * @dataProvider amountsAtTheTopOfTheRange
     */
    public function testAnAmountAtTheTopOfTheRangeIsRecordedAndItsHourStillRollsUp(string $amount): void
    {
        $copy = Amount::fromUnits(Amount::toUnits($amount));
        $neighbour = $this->click(1);
        $clickId = $this->click(1);
        $recorded = $this->repo->record(self::USER, [
            'click_id' => $clickId, 'transaction_id' => 'TOP', 'payout' => $amount, 'source' => 'api', 'skip_ltv' => true,
        ], MatchMethod::CLICK_ID);
        self::assertGreaterThan(0, $recorded['convId']);

        $state = $this->state($clickId);
        self::assertSame(Amount::fromUnits(Amount::toUnits($amount)), (string) $state['clicks']['click_payout']);
        self::assertSame($copy, (string) $state['spy']['click_payout']);
        $this->assertTheClickIsItsRows($clickId, PayoutMode::REPLACE, $amount);

        // The click's own report row, written by record() after its commit.
        $row = self::$db->query("SELECT income, payout FROM 202_dataengine WHERE click_id=$clickId")->fetch_assoc();
        self::assertIsArray($row, 'the click has no report row');
        self::assertSame(Amount::toUnits($amount), Amount::toUnits((string) $row['income']), 'income is exact');
        self::assertSame($copy, (string) $row['payout']);

        // And its hour, as the cron job rolls it up, with the click beside it.
        self::$db->query('TRUNCATE TABLE 202_dataengine');
        self::assertTrue(self::$db->query(ClickRollupSql::insertSelect('202_dataengine', '2c.click_time >= 1699999200 AND 2c.click_time <= 1700002799')), self::$db->error);
        $rolled = array_column(self::$db->query('SELECT click_id FROM 202_dataengine ORDER BY click_id')->fetch_all(), 0);
        self::assertSame([(string) $neighbour, (string) $clickId], $rolled);
    }

    /** @return array<string, array{string}> */
    public static function amountsAtTheTopOfTheRange(): array
    {
        return [
            'what decimal(8,2) held' => ['999999.99'],
            'past two decimals' => ['999999.99499'],
            'rounded past decimal(8,2)' => ['999999.995'],
            'the largest' => ['999999.99999'],
            'the smallest' => ['-999999.99999'],
        ];
    }

    /**
     * MONEY-19. A reversal never takes back more than is left of its sale:
     * one stating more, as a reversal or as an amount below 0 under the
     * sale's id, is refused naming what is left, and nothing is written. As
     * much as is left, or no amount, is recorded.
     *
     * @dataProvider modes
     */
    public function testAReversalOfMoreThanIsLeftOfItsSaleIsRefusedNamingWhatIsLeft(int $campaign, PayoutMode $mode): void
    {
        $clickId = $this->click($campaign);
        $record = fn (array $data): array => $this->repo->record(self::USER, $data + ['click_id' => $clickId, 'source' => 'api', 'skip_ltv' => true], MatchMethod::CLICK_ID);
        $sale = $record(['transaction_id' => 'S', 'payout' => '3']);

        foreach (['reversed' => ['reversal' => true, 'payout' => '10'], 'below 0' => ['payout' => '-3.00001']] as $form => $ask) {
            try {
                $record(['transaction_id' => 'S'] + $ask);
                self::fail("$form: a reversal of more than its sale was recorded");
            } catch (ReversalException $e) {
                self::assertSame([ReversalException::CONFLICT, ReversalException::EXCEEDS_SALE, '3.00000'], [$e->kind, $e->reason, $e->remaining], $form);
                self::assertStringContainsString('Conversion ' . $sale['convId'] . ' (transaction id "S") on click ' . $clickId
                    . ' has 3.00000 USD left to reverse', $e->getMessage(), $form);
            }
            self::assertSame(['3.00000', 1], [(string) $this->state($clickId)['clicks']['click_payout'], $this->state($clickId)['rows']], "$form: written");
        }

        $reversal = $record(['transaction_id' => 'S', 'payout' => '-3']);
        self::assertFalse($reversal['duplicate']);
        self::assertSame('0.00000', (string) $this->state($clickId)['clicks']['click_payout']);
        $this->assertTheClickIsItsRows($clickId, $mode, 'all of it');

        // An amountless reversal of another sale takes back all of it.
        $record(['transaction_id' => 'T', 'payout' => '7.5']);
        $record(['transaction_id' => 'T', 'reversal' => true]);
        $this->assertTheClickIsItsRows($clickId, $mode, 'an amountless reversal');
    }

    /**
     * MONEY-19 on a converted sale: a postback states its reversal in the
     * currency it stated the sale in, and is held to the amount stated.
     */
    public function testAPostbackReversalOfAConvertedSaleIsHeldToTheAmountItStated(): void
    {
        self::fixture("REPLACE INTO 202_exchange_rates SET from_currency='EUR', to_currency='USD', rate=1.1000000000, fetched_at=" . time());
        $clickId = $this->click(3);
        $record = fn (array $data): array => $this->repo->record(self::USER, $data + ['click_id' => $clickId, 'source' => 'postback', 'skip_ltv' => true], MatchMethod::CLICK_ID);
        $record(['transaction_id' => 'S', 'payout' => '9']);
        self::assertSame('9.90000', (string) $this->state($clickId)['clicks']['click_payout']);

        try {
            // 9.9 is what was recorded, in USD; the sale was sent as 9 EUR.
            $record(['transaction_id' => 'S', 'reversal' => true, 'payout' => '9.9']);
            self::fail('a reversal of more than was sent was recorded');
        } catch (ReversalException $e) {
            self::assertSame([ReversalException::EXCEEDS_SALE, '9.00000'], [$e->reason, $e->remaining]);
            self::assertStringContainsString('has 9.00000 EUR left to reverse, and this reversal states 9.90000 EUR', $e->getMessage());
        }
        $record(['transaction_id' => 'S', 'reversal' => true, 'payout' => '9']);
        self::assertSame('0.00000', (string) $this->state($clickId)['clicks']['click_payout']);
    }

    /**
     * MONEY-19 for the callers that cap (payment notifications): more than
     * the sale takes back the sale, never more, and is recorded.
     */
    public function testACappedReversalTakesBackTheWholeSaleAndNoMore(): void
    {
        $clickId = $this->click(2);
        $record = fn (array $data): array => $this->repo->record(self::USER, $data + ['click_id' => $clickId, 'source' => 'api', 'skip_ltv' => true], MatchMethod::CLICK_ID);
        $record(['transaction_id' => 'O', 'payout' => '2']);
        $record(['transaction_id' => 'S', 'payout' => '3']);
        $record(['transaction_id' => 'S', 'reversal' => true, 'payout' => '10', 'cap_at_sale' => true]);
        self::assertSame('2.00000', (string) $this->state($clickId)['clicks']['click_payout']);
        $this->assertTheClickIsItsRows($clickId, PayoutMode::ACCUMULATE, 'capped');
    }

    /**
     * MONEY-19 and MONEY-16 as the API answers them: a 422 with a stable
     * code, naming the field and, for the first, what is left of the sale.
     */
    public function testTheApiAnswersAReversalItRefusesWithItsCode(): void
    {
        $api = new \Api\V3\Controllers\ConversionsController(self::$db, self::USER);
        $clickId = $this->click(1);
        $negative = $this->click(1);
        $api->create(['click_id' => $clickId, 'transaction_id' => 'S', 'payout' => 3]);
        $api->create(['click_id' => $negative, 'transaction_id' => 'N', 'payout' => -5]);

        foreach (
            [
                'more than the sale' => [['click_id' => $clickId, 'transaction_id' => 'S', 'status' => 'reversed', 'payout' => 10], 'reversal_exceeds_sale', 'payout', 'has 3.00000 USD left to reverse'],
                'more than the sale, as an amount below 0' => [['click_id' => $clickId, 'transaction_id' => 'S', 'payout' => -10], 'reversal_exceeds_sale', 'payout', 'Send at most 3.00000'],
                'a correction, not a sale' => [['click_id' => $negative, 'transaction_id' => 'N', 'status' => 'reversed'], 'reversal_not_a_sale', 'transaction_id', 'is an amount below 0, not a sale'],
            ] as $case => [$body, $code, $field, $says]
        ) {
            try {
                $api->create($body);
                self::fail("$case: recorded");
            } catch (\Api\V3\Exception\ValidationException $e) {
                $answer = $e->toArray();
                self::assertSame([422, $code], [$answer['status'], $answer['code']], $case);
                self::assertSame([$field], array_keys($answer['field_errors']), $case);
                self::assertStringContainsString($says, $answer['message'], $case);
            }
        }
        self::assertSame('3.00000', (string) $this->state($clickId)['clicks']['click_payout']);
        self::assertSame(1, $this->state($clickId)['rows']);
    }

    /**
     * MONEY-15. A reversal that states no amount is its sale's amount
     * negated, to the unit, so sale plus reversal is 0.
     */
    public function testAReversalWithNoAmountUndoesItsSaleExactly(): void
    {
        Property::forAll(
            'sale + its amountless reversal = 0, and the click (accumulate) is back to its other rows',
            static fn (Randomizer $r): array => [$r->getInt(0, Amount::columnMaxUnits()), $r->getInt(0, 500000)],
            function (array $in): void {
                [$sale, $other] = $in;
                $clickId = $this->click(2);
                $record = fn (array $data): array => $this->repo->record(self::USER, $data + ['click_id' => $clickId, 'source' => 'api', 'skip_ltv' => true], MatchMethod::CLICK_ID);
                $record(['transaction_id' => 'O', 'payout' => Amount::fromUnits($other)]);
                $record(['transaction_id' => 'S', 'payout' => Amount::fromUnits($sale)]);
                $reversal = $record(['transaction_id' => 'S', 'reversal' => true]);

                $row = self::$db->query('SELECT click_payout FROM 202_conversion_logs WHERE conv_id=' . (int) $reversal['convId'])->fetch_assoc();
                self::assertSame(-$sale, Amount::toUnits((string) $row['click_payout']));
                self::assertSame(Amount::fromUnits($other), (string) $this->state($clickId)['clicks']['click_payout']);
            },
            60
        );
    }

    /**
     * MONEY-16. Shopify refunds a sale in parts. Whatever is asked for, in
     * whatever order, the live refunds of a sale add up to no more than it,
     * and the click never goes below its other rows.
     */
    public function testShopifysPartialRefundsNeverPassTheirSale(): void
    {
        Property::forAllSequences(
            'the live refunds of a Shopify sale add up to at most the sale',
            function (): array {
                $clickId = $this->click(2);
                $this->repo->record(self::USER, ['click_id' => $clickId, 'transaction_id' => 'ORDER', 'payout' => '20', 'source' => 'shopify', 'skip_ltv' => true], MatchMethod::CLICK_ID);

                return ['click' => $clickId];
            },
            static fn (Randomizer $r, int $i): array => $r->getInt(0, 5) === 0
                ? ['do' => 'delete', 'nth' => $r->getInt(1, 6)]
                : ['do' => 'reversal', 'transaction_id' => 'ORDER', 'reversal' => true, 'source' => 'shopify', 'reversal_ref' => 'refund' . $i]
                    + ($r->getInt(0, 4) === 0 ? [] : ['payout' => Amount::fromUnits($r->getInt(1, 1500000))]),
            function (array $subject, array $op, int $i): void {
                $clickId = $subject['click'];
                if ($op['do'] === 'delete') {
                    // A refund, never the sale (row 0 of the live rows).
                    $refunds = self::$db->query("SELECT conv_id FROM 202_conversion_logs WHERE click_id=$clickId AND deleted=0 AND reverses_conv_id IS NOT NULL ORDER BY conv_id")->fetch_all();
                    if ($refunds !== []) {
                        $this->repo->softDelete((int) $refunds[$op['nth'] % count($refunds)][0], self::USER);
                    }
                } else {
                    $this->apply($clickId, $op);
                }
                $this->assertTheClickIsItsRows($clickId, PayoutMode::ACCUMULATE, "step $i");
                $refunded = 0;
                foreach (self::$db->query("SELECT click_payout FROM 202_conversion_logs WHERE click_id=$clickId AND deleted=0 AND reverses_conv_id IS NOT NULL")->fetch_all() as [$amount]) {
                    self::assertLessThanOrEqual(0, Amount::toUnits((string) $amount), 'a refund above 0');
                    $refunded -= Amount::toUnits((string) $amount);
                }
                self::assertLessThanOrEqual(2000000, $refunded, "step $i: refunded more than the sale");
                self::assertSame(Amount::fromUnits(2000000 - $refunded), (string) $this->state($clickId)['clicks']['click_payout']);
            },
            40,
            10
        );
    }

    /**
     * MONEY-11 through the writer: a postback's sale on a campaign paid in
     * another currency is converted at the kept rate, and its refund of all
     * that was sent takes back all that was recorded, whatever the rate.
     */
    public function testARefundOfAllThatWasSentTakesBackAllThatWasRecorded(): void
    {
        Property::forAll(
            'converted sale + refund of the stated amount = 0',
            static fn (Randomizer $r): array => [
                $r->getInt(1, 5000000000),
                sprintf('%d.%010d', $r->getInt(0, 3), $r->getInt(1, 9999999999)),
            ],
            function (array $in): void {
                [$stated, $rate] = $in;
                self::fixture("REPLACE INTO 202_exchange_rates SET from_currency='EUR', to_currency='USD', rate=$rate, fetched_at=" . time());
                $clickId = $this->click(3);
                $record = fn (array $data): array => $this->repo->record(self::USER, $data + ['click_id' => $clickId, 'source' => 'postback', 'skip_ltv' => true], MatchMethod::CLICK_ID);
                $sale = $record(['transaction_id' => 'S', 'payout' => Amount::fromUnits($stated)]);
                $refund = $record(['transaction_id' => 'S', 'reversal' => true, 'payout' => Amount::fromUnits($stated)]);

                $rows = self::$db->query('SELECT conv_id, click_payout, stated_amount, currency FROM 202_conversion_logs WHERE click_id=' . $clickId . ' ORDER BY conv_id')->fetch_all(MYSQLI_ASSOC);
                self::assertCount(2, $rows);
                self::assertSame((int) $sale['convId'], (int) $rows[0]['conv_id']);
                self::assertSame((int) $refund['convId'], (int) $rows[1]['conv_id']);
                self::assertSame($stated, Amount::toUnits((string) $rows[0]['stated_amount']), 'the sale keeps what was sent');
                self::assertSame('USD', $rows[0]['currency']);
                self::assertSame(-Amount::toUnits((string) $rows[0]['click_payout']), Amount::toUnits((string) $rows[1]['click_payout']), "stated $stated at $rate");
                self::assertSame('0.00000', (string) $this->state($clickId)['clicks']['click_payout']);
            },
            60
        );
    }

    /**
     * MONEY-02 against the server: Amount::toUnits() rounds a longer
     * fraction as storing it into a decimal(n,5) column does.
     */
    public function testAmountRoundsAsTheColumnDoes(): void
    {
        $stmt = self::$db->prepare('SELECT CAST(? AS DECIMAL(25,5))');
        Property::forAll(
            'toUnits(text) = CAST(text AS DECIMAL(25,5))',
            static function (Randomizer $r): string {
                $fraction = '';
                for ($n = $r->getInt(0, 12), $i = 0; $i < $n; $i++) {
                    // Ties and near-ties more often than chance gives them.
                    $fraction .= (string) ($r->getInt(0, 3) === 0 ? [4, 5, 9, 0][$r->getInt(0, 3)] : $r->getInt(0, 9));
                }

                return ($r->getInt(0, 1) === 1 ? '-' : '') . $r->getInt(0, 999999) . ($fraction === '' ? '' : '.' . $fraction);
            },
            static function (string $text) use ($stmt): void {
                $stmt->bind_param('s', $text);
                self::assertTrue($stmt->execute());
                $result = $stmt->get_result();
                self::assertNotFalse($result);
                $stored = (string) $result->fetch_row()[0];
                self::assertSame(Amount::toUnits($stored), Amount::toUnits($text), "$text is stored as $stored");
            },
            1500
        );
        $stmt->close();
    }
}
