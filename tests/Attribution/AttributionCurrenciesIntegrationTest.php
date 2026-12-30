<?php

declare(strict_types=1);

namespace Tests\Attribution;

use Api\V3\Controllers\AttributionController;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionReports;
use Prosper202\Attribution\AttributionRollup;
use Prosper202\Attribution\AttributionWorker;
use Prosper202\Attribution\ExportCsv;
use Prosper202\Attribution\ExportRunner;
use Prosper202\Attribution\ModelType;
use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;
use Tests\Attribution\Support\AttributionDatabase;

/**
 * An EUR account credited with sales in EUR, USD and an unrecorded currency:
 * no breakdown adds one to another, from the credits or from the rollup.
 *
 * @group integration
 */
final class AttributionCurrenciesIntegrationTest extends TestCase
{
    use AttributionDatabase;

    /** Long sealed: the worker's own rollup pass sums it. */
    private const BASE = 1_700_000_000;

    private int $linear;

    protected function tearDown(): void
    {
        // The account's preferences are not among what the shared fixture resets.
        self::$db?->query('TRUNCATE TABLE 202_users_pref');
        self::$db?->query('TRUNCATE TABLE 202_attribution_backfill');
    }

    /**
     * One person clicks campaign 1, campaign 2, then campaign 1 again, which
     * sells for EUR 12 and USD 30. Strangers: campaign 2 sells for EUR 3;
     * campaign 3 for USD 8, refunded in full; campaign 4 for 5 with no
     * currency recorded. Every click costs 1.
     */
    private function scenario(): void
    {
        self::fixture('TRUNCATE TABLE 202_users_pref');
        self::fixture("INSERT INTO 202_users_pref SET user_id = 1, user_account_currency = 'EUR'");
        foreach ([1, 2, 3, 4] as $campaign) {
            $this->campaign($campaign, 'accumulate');
        }
        foreach ([[1, 1, 'p'], [2, 2, 'p'], [3, 1, 'p'], [4, 2, 's'], [5, 3, 't'], [6, 4, 'u']] as [$click, $campaign, $person]) {
            $this->click($click, $campaign, self::BASE + $click * 3600, '1.00');
            $this->visit($click, self::BASE + $click * 3600, self::cookie($person));
        }
        $this->sale(3, 'A', '12', 'EUR');
        $this->sale(3, 'B', '30', 'USD');
        $this->sale(4, 'C', '3', 'EUR');
        $this->sale(5, 'D', '8', 'USD');
        $this->ledger->record(1, ['click_id' => 5, 'source' => 'postback', 'transaction_id' => 'D', 'payout' => '8', 'currency' => 'USD',
            'reversal' => true, 'conv_time' => self::BASE + 40000], MatchMethod::CLICK_ID);
        $this->sale(6, 'E', '5', 'EUR');
        self::fixture("UPDATE 202_conversion_logs SET currency = '' WHERE click_id = 6");
        $this->linear = $this->addModel('Linear', ModelType::LINEAR);
        $this->work();
    }

    private function sale(int $click, string $tx, string $amount, string $currency, int $later = 0): void
    {
        $this->ledger->record(1, ['click_id' => $click, 'source' => 'postback', 'transaction_id' => $tx, 'payout' => $amount,
            'currency' => $currency, 'conv_time' => self::BASE + 30000 + $later], MatchMethod::CLICK_ID);
    }

    /** Every sale's currency restated behind the ledger's back, as a fixture; the owner's own way marks the hours (RollupDirty::conversionCurrencies()). */
    private function restate(string $currency): void
    {
        self::fixture("UPDATE 202_conversion_logs SET currency = '$currency'");
        self::fixture('INSERT INTO 202_attribution_rollup_dirty (user_id, hour_from, hour_to) VALUES (1, 0, 4000000)');
        $this->work();
    }

    /** @return array<string, mixed> */
    private function breakdown(bool $rollup, string $cohort = AttributionReports::COHORT_CONVERSION, string $by = 'campaign'): array
    {
        $reports = new AttributionReports($this->conn, $rollup);
        $all = $reports->breakdownAll(1, $this->linear, $this->defaultModelId(), $this->defaultModelId(), $by, self::BASE - 86400, self::BASE + 864000, $cohort);
        if ($rollup) {
            self::assertGreaterThan(0, $reports->lastServedHours(), 'the rollup served hours, or this proves nothing of it');
        }

        return $all;
    }

    public function testEachCurrencyIsItsOwnFigureInEveryReading(): void
    {
        $this->scenario();
        $usd = static fn (string $credit, string $amount): array => ['currency' => 'USD', 'attributed_conversions' => $credit, 'attributed_revenue' => $amount];
        $full = $this->breakdown(false);
        foreach (['credits' => $full, 'rollup' => $this->breakdown(true), 'click cohort' => $this->breakdown(false, AttributionReports::COHORT_CLICK)] as $how => $answer) {
            self::assertSame($full, $answer, $how);
        }
        $rows = array_column($full['rows'], null, 'key');

        // Campaign 1 has two of the three touches of both sales, campaign 2 one.
        self::assertSame(['8.00000', '1.33333334', null, 'EUR'], [$rows[1]['attributed_revenue'], $rows[1]['attributed_conversions'], $rows[1]['roi'], $rows[1]['currency']]);
        self::assertSame([$usd('0.66666667', '20.00000')], $rows[1]['other_currencies']);
        self::assertSame(['7.00000', null], [$rows[2]['attributed_revenue'], $rows[2]['roi']]);
        self::assertSame([$usd('0.33333333', '10.00000')], $rows[2]['other_currencies']);
        self::assertSame(['0.00000', null], [$rows[4]['attributed_revenue'], $rows[4]['roi']]);
        self::assertSame([['currency' => null, 'attributed_conversions' => '1.00000000', 'attributed_revenue' => '5.00000']], $rows[4]['other_currencies']);

        // Last touch: both of the person's sales are campaign 1's, so campaign 2 is in one currency and has an ROI.
        self::assertSame('12.00000', $rows[1]['compare_attributed_revenue']);
        self::assertSame([$usd('1.00000000', '30.00000')], $rows[1]['compare_other_currencies']);
        self::assertSame(['3.00000', 50.0], [$rows[2]['compare_attributed_revenue'], $rows[2]['compare_roi']]);
        self::assertArrayNotHasKey('compare_other_currencies', $rows[2]);

        // The clicks and their cost are counted once.
        self::assertSame([2, 2, 1, 1], [$rows[1]['clicks'], $rows[2]['clicks'], $rows[3]['clicks'], $rows[4]['clicks']]);
        self::assertSame(['15.00000', '4.00000000', 4], [$full['totals']['attributed_revenue'], $full['totals']['attributed_conversions'], $full['totals']['conversions']]);
        self::assertSame([$usd('1.00000000', '30.00000'), ['currency' => null, 'attributed_conversions' => '1.00000000', 'attributed_revenue' => '5.00000']],
            $full['totals']['other_currencies']);
        self::assertSame('EUR', $full['totals']['currency']);
        // The sale refunded in full has no credit at all.
        self::assertSame(['0.00000', -100.0], [$rows[3]['attributed_revenue'], $rows[3]['roi']]);
        self::assertArrayNotHasKey('other_currencies', $rows[3]);

        foreach (['traffic_source', 'day', 'device'] as $by) {
            $answer = $this->breakdown(true, by: $by);
            self::assertSame($this->breakdown(false, by: $by), $answer, $by);
            self::assertSame($full['totals'], $answer['totals'], $by);
        }
    }

    /**
     * The sale moved to another account is in no figure: not in its own
     * currency's list, not in the account's, not in the totals, whether the
     * credits are read or were rolled.
     */
    public function testAnotherAccountsSalesAreNoPartOfIt(): void
    {
        $figures = function (array $all): array {
            $rows = array_column($all['rows'], null, 'key');

            return [$rows[1]['attributed_revenue'], $rows[1]['attributed_conversions'], array_column($rows[1]['other_currencies'] ?? [], 'attributed_revenue'),
                $rows[1]['compare_attributed_revenue'], $all['totals']['attributed_revenue'], $all['totals']['conversions'],
                array_column($all['totals']['other_currencies'] ?? [], 'attributed_revenue'), $all['totals']['compare_attributed_revenue']];
        };
        $this->scenario();
        self::assertSame(['8.00000', '1.33333334', ['20.00000'], '12.00000', '15.00000', 4, ['30.00000', '5.00000'], '15.00000'], $figures($this->breakdown(false)));

        self::fixture("UPDATE 202_conversion_logs SET user_id = 2 WHERE transaction_id = 'B'");
        $without = ['8.00000', '0.66666667', [], '12.00000', '15.00000', 3, ['5.00000'], '15.00000'];
        self::assertSame($without, $figures($this->breakdown(false)));
        self::assertSame($without, $figures($this->breakdown(false, AttributionReports::COHORT_CLICK)));

        // Made again, the rolled sums leave the sale out too.
        $this->restate('EUR');
        $one = ['8.00000', '0.66666667', [], '12.00000', '20.00000', 3, [], '20.00000'];
        self::assertSame($one, $figures($this->breakdown(false)));
        self::assertSame($one, $figures($this->breakdown(true)));

        // A click that is another account's credits no row; its credit stays in the totals, as a removed click's does.
        self::fixture('UPDATE 202_clicks SET user_id = 2 WHERE click_id IN (1, 3)');
        self::assertSame(['0.00000', '20.00000'], [array_column($this->breakdown(false)['rows'], 'attributed_revenue', 'key')[1], $this->breakdown(false)['totals']['attributed_revenue']]);
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function writesMadeMeanwhile(): array
    {
        $cases = [];
        foreach (['the first sale in another currency', 'one more sale in another currency', 'a refund in another currency'] as $write) {
            foreach (['read' => false, 'rolled' => true] as $how => $rollup) {
                $cases["$write, $how"] = [$write, $rollup];
            }
        }

        return $cases;
    }

    /**
     * A report is of one moment, that of its first read: a sale or a refund
     * credited before a later statement, each in turn, is in none of its
     * figures, in either model's.
     *
     * @dataProvider writesMadeMeanwhile
     */
    public function testAWriteBetweenTheReadsIsInNoFigure(string $write, bool $rollup): void
    {
        for ($n = 1, $made = true; $made; $n++) {
            $this->setUp();
            $this->scenario();
            if ($write === 'the first sale in another currency') {
                $this->restate('EUR');
            }
            $before = $this->breakdown(false);

            $made = false;
            $db = $this->writingBefore($n, function () use ($write, &$made): void {
                $made = true;
                if ($write === 'a refund in another currency') {
                    $this->ledger->record(1, ['click_id' => 3, 'source' => 'postback', 'transaction_id' => 'B', 'payout' => '30', 'currency' => 'USD',
                        'reversal' => true, 'conv_time' => self::BASE + 40000], MatchMethod::CLICK_ID);
                } else {
                    $this->sale(3, 'M', '500', 'USD');
                }
                $this->work();
            });
            $answer = (new AttributionReports(new Connection($db), $rollup))->breakdownAll(1, $this->linear, $this->defaultModelId(), $this->defaultModelId(),
                'campaign', self::BASE - 86400, self::BASE + 864000);
            $db->close();
            $after = $this->breakdown(false);
            self::assertSame($n === 1 ? $after : $before, $answer, "$write before statement $n");
            self::assertSame($made, $before !== $after, 'the write changed the report');
        }
        self::assertGreaterThan(5, $n, 'the report was read in a few statements, each with the write made before it');
    }

    /** The page's two answers, together and each alone, and the file a job writes are of one moment too, as is what they say of the backfill. */
    public function testThePageAndTheExportReadAtOneMoment(): void
    {
        $range = ['time_from' => (string) (self::BASE - 86400), 'time_to' => (string) (self::BASE + 864000)];
        $job = fn (): array => ['user_id' => 1, 'group_by' => 'campaign', 'range_start' => self::BASE - 86400, 'range_end' => self::BASE + 864000,
            'model_id' => $this->defaultModelId(), 'compare_model_id' => $this->linear];
        $readers = [
            'the page' => fn (\mysqli $db): array => (new AttributionController($db, 1))->reportWithJourneys(['group_by' => 'campaign'] + $range),
            'the breakdown alone' => fn (\mysqli $db): array => (new AttributionController($db, 1))->breakdown(['group_by' => 'campaign'] + $range),
            'the journeys alone' => fn (\mysqli $db): array => (new AttributionController($db, 1))->journeyMetrics($range),
            'an export' => fn (\mysqli $db): string => (new \ReflectionMethod(ExportRunner::class, 'build'))->invoke(new ExportRunner(new Connection($db)), $job()),
        ];
        foreach ($readers as $name => $read) {
            for ($n = 1, $made = true; $made; $n++) {
                $this->setUp();
                $this->scenario();
                self::fixture('REPLACE INTO 202_attribution_backfill SET backfill_id = 1, next_click_id = 0, through_click_id = 6, started_at = 1');
                $before = $read(self::$db);
                $made = false;
                $db = $this->writingBefore($n, function () use (&$made): void {
                    $made = true;
                    $this->sale(3, 'M', '500', 'USD');
                    self::fixture("UPDATE 202_attribution_models SET model_name = 'Renamed' WHERE model_id = " . $this->linear);
                    self::fixture('UPDATE 202_attribution_backfill SET finished_at = 2');
                    $this->work();
                });
                $answer = $read($db);
                $db->close();
                $after = $read(self::$db);
                self::assertSame($n === 1 ? $after : $before, $answer, "$name, a write before statement $n");
                self::assertSame($made, $before !== $after, 'the write changed the answer');
            }
            self::assertGreaterThan(5, $n, $name);
        }
    }

    /** The scratch database on another connection, on which $write runs before the $before-th statement is prepared, or before each (null). */
    private function writingBefore(?int $before, \Closure $write): \mysqli
    {
        return new class ($write, $before) extends \mysqli {
            public function __construct(private \Closure $write, private ?int $before)
            {
                parent::__construct((string) getenv('P202_TEST_DB_HOST'), (string) (getenv('P202_TEST_DB_USER') ?: 'root'), (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                    (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
            }

            public function prepare(string $query): \mysqli_stmt|false
            {
                if ($this->before === null || --$this->before === 0) {
                    ($this->write)($query);
                }

                return parent::prepare($query);
            }
        };
    }

    /**
     * The totals are sums of credits, not of the rows a click joins to: two
     * rows of one click in one second (written before 1.9.79) are both its
     * latest visit and doubled them, and a click whose latest visit has no
     * row lost them.
     */
    public function testTheTotalsHoldEachCreditOnceWhateverRowsItsClickHas(): void
    {
        $this->scenario();
        $totals = $this->breakdown(false)['totals'];
        $this->click(3, 1, self::BASE + 3 * 3600, '1.00');
        self::fixture('INSERT INTO 202_attribution_rollup_dirty (user_id, hour_from, hour_to) VALUES (1, 0, 4000000)');
        foreach (['twice' => null, 'gone' => 'DELETE FROM 202_clicks WHERE click_id = 3', 'no latest row' => 'UPDATE 202_click_latest_visits SET click_time = click_time + 60'] as $case => $change) {
            if ($case === 'no latest row') {
                $this->click(3, 1, self::BASE + 3 * 3600, '1.00');
                LatestVisit::refresh($this->conn, 3);
            }
            if ($change !== null) {
                self::fixture($change);
            }
            foreach (['before the worker', 'after it'] as $when) {
                self::assertSame($totals, $this->breakdown(false)['totals'], "$case, credits, $when");
                self::assertSame($totals, (new AttributionReports($this->conn))->breakdownAll(1, $this->linear, $this->defaultModelId(), $this->defaultModelId(), 'campaign',
                    self::BASE - 86400, self::BASE + 864000)['totals'], "$case, rolled, $when");
                $this->work();
            }
            if ($case === 'twice') {
                self::assertSame($totals, $this->breakdown(false, AttributionReports::COHORT_CLICK)['totals'], 'by the clicks made in the range');
            }
        }
    }

    private static function dirtyHours(): int
    {
        return (int) self::scalar('SELECT COALESCE(SUM(hour_to - hour_from + 1), 0) FROM 202_attribution_rollup_dirty WHERE user_id = 1
            AND hour_from < (SELECT built_through_hour FROM 202_attribution_rollup_state WHERE user_id = 1)');
    }

    /** A rolled sum says its ledger's currency, so which one is the account's own is asked when the report runs. */
    public function testAnAccountThatChangesItsCurrencyNeedsNothingSummedAgain(): void
    {
        $this->scenario();
        self::fixture("UPDATE 202_users_pref SET user_account_currency = 'USD'");
        $this->work();
        self::assertSame(0, self::dirtyHours());
        $rolled = $this->breakdown(true);
        self::assertSame($this->breakdown(false), $rolled);
        self::assertSame(['30.00000', 'USD', [['currency' => 'EUR', 'attributed_conversions' => '2.00000000', 'attributed_revenue' => '15.00000'],
            ['currency' => null, 'attributed_conversions' => '1.00000000', 'attributed_revenue' => '5.00000']]],
            [$rolled['totals']['attributed_revenue'], $rolled['totals']['currency'], $rolled['totals']['other_currencies']]);
    }

    /** The owner says what the unrecorded sale was in: its hour is summed again, and read from the credits until then. */
    public function testARestatedCurrencyMarksItsHours(): void
    {
        $this->scenario();
        self::fixture("UPDATE 202_conversion_logs SET conv_time = conv_time + 86400 WHERE click_id = 6");
        self::fixture("UPDATE 202_attribution_credits SET conv_time = conv_time + 86400 WHERE click_id = 6");
        self::fixture("UPDATE 202_attribution_journey_meta SET conv_time = conv_time + 86400 WHERE conv_id = (SELECT conv_id FROM 202_conversion_logs WHERE click_id = 6)");
        $this->restate('EUR');
        self::fixture("UPDATE 202_conversion_logs SET currency = '' WHERE click_id = 6");
        self::fixture('INSERT INTO 202_attribution_rollup_dirty (user_id, hour_from, hour_to) VALUES (1, 0, 4000000)');
        $this->work();
        self::assertSame(0, self::dirtyHours());
        self::assertSame($this->breakdown(false), $this->breakdown(true));

        self::assertSame(1, RowCurrency::recordBefore($this->conn, 1, 'GBP', self::BASE + 864000)['stamped']);
        self::assertSame(1, self::dirtyHours(), 'the hour of its credit and no other');
        $gbp = [['currency' => 'GBP', 'attributed_conversions' => '1.00000000', 'attributed_revenue' => '5.00000']];
        foreach (['marked', 'summed again'] as $when) {
            self::assertSame($gbp, $this->breakdown(false)['totals']['other_currencies']);
            self::assertSame($this->breakdown(false), $this->breakdown(true), $when);
            $this->work();
        }
        self::assertSame(0, self::dirtyHours());
    }

    /** @return array<string, array{0: bool}> */
    public static function whoIsInterrupted(): array
    {
        return ['the statement, by the worker' => [true], 'the worker, by the statement' => [false]];
    }

    /**
     * The owner's statement and the worker, on two connections, the one run
     * whole before each of the other's statements in turn. Each time a sale
     * alone in its hour waits for its credit, which the worker writes and
     * sums: from the statement's commit on, no report has that sum in the
     * currency it was in.
     *
     * @dataProvider whoIsInterrupted
     */
    public function testACurrencyStatedWhileTheWorkerSumsIsNeverLost(bool $theWorkerInterrupts): void
    {
        $state = fn (Connection $conn): array => RowCurrency::recordBefore($conn, 1, 'GBP', self::BASE + 864000);
        $work = static fn (Connection $conn): object => (new AttributionWorker($conn))->run(30, 200);
        [$outer, $inner] = $theWorkerInterrupts ? [$state, $work] : [$work, $state];
        $this->scenario();
        $marked = 0;
        for ($n = 1, $made = true; $made; $n++) {
            $this->sale(6, "Z$n", '7', 'EUR', $n * 3600);
            self::fixture("UPDATE 202_conversion_logs SET currency = '' WHERE transaction_id = 'Z$n'");

            $made = false;
            $db = $this->writingBefore($n, function () use ($inner, &$made): void {
                $made = true;
                $inner($this->conn);
            });
            $outer(new Connection($db));
            $db->close();
            if (!$made) {
                $inner($this->conn);
            }
            $marked += min(1, self::dirtyHours());
            foreach (['as the two left it', 'after another run'] as $when) {
                $full = $this->breakdown(false);
                self::assertSame($full, $this->breakdown(true), "before statement $n, $when");
                $this->work();
            }
            self::assertSame(['currency' => 'GBP', 'attributed_conversions' => $n + 1 . '.00000000', 'attributed_revenue' => 5 + 7 * $n . '.00000'],
                $full['totals']['other_currencies'][0], "before statement $n");
            self::assertSame(0, self::dirtyHours());
        }
        self::assertGreaterThan(8, $n);
        self::assertGreaterThan(0, $marked, 'no order left a sum in the old currency, which proves nothing of the mark');
    }

    /** A row the statement chose is not another writer's to change until it commits: written over, that writer's word would be lost. */
    public function testTheRowsAStatementChoseAreHeldUntilItCommits(): void
    {
        $this->scenario();
        $this->ledger->record(1, ['click_id' => 6, 'source' => 'postback', 'transaction_id' => 'E', 'payout' => '2', 'currency' => 'EUR',
            'reversal' => true, 'conv_time' => self::BASE + 40000], MatchMethod::CLICK_ID);
        self::fixture("UPDATE 202_conversion_logs SET currency = '' WHERE click_id = 6");
        self::fixture('SET SESSION innodb_lock_wait_timeout = 1');
        $met = [];
        $db = $this->writingBefore(null, static function (string $statement) use (&$met): void {
            if (str_starts_with($statement, 'UPDATE 202_conversion_logs')) {
                $chosen = str_contains($statement, 'JOIN') ? 'IS NOT NULL' : 'IS NULL';
                $written = self::$db->query("UPDATE 202_conversion_logs SET currency = 'AUD' WHERE click_id = 6 AND reverses_conv_id $chosen");
                $met[$chosen] = [$written, self::$db->errno];
            }
        });
        try {
            self::assertSame(['stamped' => 2, 'left' => 0], RowCurrency::recordBefore(new Connection($db), 1, 'GBP', self::BASE + 864000));
        } finally {
            $db->close();
            self::fixture('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
        self::assertSame(['IS NULL' => [false, 1205], 'IS NOT NULL' => [false, 1205]], $met, 'the sale, then its refund: a lock wait that ran out');
        self::assertSame([['currency' => 'GBP'], ['currency' => 'GBP']], self::all('SELECT currency FROM 202_conversion_logs WHERE click_id = 6'));
    }

    /**
     * A sale, and then a refund, being recorded while the statement holds the
     * rows it chose waits for it: neither ends in a deadlock. Most of the
     * table is chosen, where the server would rather read all of it.
     */
    public function testASaleRecordedDuringAStatementWaitsForIt(): void
    {
        $this->scenario();
        $insert = static fn (string $key, string $sale, string $currency): string => 'INSERT INTO 202_conversion_logs (click_id, transaction_id, campaign_id,'
            . ' click_payout, user_id, click_time, conv_time, time_difference, ip, pixel_type, user_agent, reverses_conv_id, dedupe_key, currency)'
            . " VALUES (5, '$key', 1, 1, 1, 1, " . self::BASE . ", '', '', 0, '', $sale, '$key', '$currency')";
        for ($i = 0; $i < 300; $i++) {
            self::fixture($insert("old$i", 'NULL', ''));
        }
        self::fixture('INSERT INTO 202_conversion_logs (click_id, transaction_id, campaign_id, click_payout, user_id, click_time, conv_time, time_difference, ip,'
            . " pixel_type, user_agent, reverses_conv_id, dedupe_key, currency) SELECT click_id, CONCAT('back', conv_id), 1, 1, 1, 1, conv_time, '', '', 0, '',"
            . " conv_id, CONCAT('back', conv_id), '' FROM 202_conversion_logs WHERE transaction_id LIKE 'old%'");
        self::all('ANALYZE TABLE 202_conversion_logs');
        $inserting = [];
        $db = $this->writingBefore(null, function (string $statement) use (&$inserting, $insert): void {
            if (str_starts_with($statement, 'UPDATE 202_conversion_logs')) {
                $inserting[] = $other = $this->writingBefore(0, static fn () => null);
                $other->query($insert('new' . count($inserting), count($inserting) === 1 ? 'NULL' : '1', 'AUD'), MYSQLI_ASYNC);
                usleep(300000);
            }
        });
        self::assertSame(['stamped' => 601, 'left' => 0], RowCurrency::recordBefore(new Connection($db), 1, 'GBP', self::BASE + 864000));
        $db->close();
        self::assertCount(2, $inserting);
        foreach ($inserting as $other) {
            self::assertTrue($other->reap_async_query(), $other->error);
            $other->close();
        }
    }

    /** The rollup as code from before `currency` left it: one row for every currency of a sum, none saying which. */
    private function asSummedBefore(): void
    {
        self::fixture('CREATE TEMPORARY TABLE before_currency AS SELECT user_id, part, dim, model_id, grain, bucket, key_null, dim_key, SUM(n) AS n, SUM(credit) AS credit,
            SUM(revenue) AS revenue, SUM(cost) AS cost FROM 202_attribution_rollup GROUP BY user_id, part, dim, model_id, grain, bucket, key_null, dim_key');
        self::fixture('DELETE FROM 202_attribution_rollup');
        self::fixture('INSERT INTO 202_attribution_rollup (user_id, part, dim, model_id, grain, bucket, key_null, dim_key, n, credit, revenue, cost)
            SELECT * FROM before_currency');
        self::fixture('DROP TEMPORARY TABLE before_currency');
        self::fixture('UPDATE 202_attribution_rollup_state SET unlabelled_currency = NULL');
    }

    /** EUR sales on one day, a USD one on the next: only the USD one's hour is summed again, and no reading of it is wrong meanwhile. */
    public function testSumsMadeBeforeTheColumnAreReadForWhatTheyAre(): void
    {
        $this->scenario();
        $this->restate('EUR');
        $this->ledger->record(1, ['click_id' => 3, 'source' => 'postback', 'transaction_id' => 'U', 'payout' => '7', 'currency' => 'USD',
            'conv_time' => self::BASE + 30000 + 86400], MatchMethod::CLICK_ID);
        $this->work();
        $full = $this->breakdown(false);
        self::assertSame('7.00000', $full['totals']['other_currencies'][0]['attributed_revenue']);
        $this->asSummedBefore();
        self::assertSame($full, $this->breakdown(true), 'not known: the credits are read, the clicks and cost are not');

        (new AttributionRollup($this->conn))->sync(1);
        self::assertSame('EUR', self::scalar('SELECT unlabelled_currency FROM 202_attribution_rollup_state WHERE user_id = 1'));
        self::assertSame(1, self::dirtyHours(), 'the hour with the USD sale');
        self::assertSame($full, $this->breakdown(true), 'the marked hour read from the credits');
        $this->work();
        self::assertSame(0, self::dirtyHours());
        self::assertSame($full, $this->breakdown(true));
        self::assertGreaterThan(0, (int) self::scalar("SELECT COUNT(*) FROM 202_attribution_rollup WHERE part = 4 AND currency = '?'"), 'the other hour is still as it was summed');

        // And stays right when the account's currency is no longer the one its old sums are in.
        self::fixture("UPDATE 202_users_pref SET user_account_currency = 'USD'");
        self::assertSame($this->breakdown(false), $this->breakdown(true));
        self::assertSame('7.00000', $this->breakdown(true)['totals']['attributed_revenue']);
    }

    /** Sums made before the column also took the credits of a sale another account has now: its hour is summed again, without them. */
    public function testAnOldSumHoldingAnotherAccountsSaleIsSummedAgain(): void
    {
        $this->scenario();
        $this->restate('EUR');
        $this->ledger->record(1, ['click_id' => 3, 'source' => 'postback', 'transaction_id' => 'V', 'payout' => '7', 'currency' => 'EUR',
            'conv_time' => self::BASE + 30000 + 86400], MatchMethod::CLICK_ID);
        $this->work();
        $this->asSummedBefore();
        self::assertSame('57.00000', $this->breakdown(true)['totals']['attributed_revenue']);
        self::fixture("UPDATE 202_conversion_logs SET user_id = 2 WHERE transaction_id = 'V'");

        (new AttributionRollup($this->conn))->sync(1);
        self::assertSame(1, self::dirtyHours(), 'the hour of its credits and no other');
        foreach (['marked', 'summed again'] as $when) {
            self::assertSame($this->breakdown(false), $this->breakdown(true), $when);
            self::assertSame('50.00000', $this->breakdown(true)['totals']['attributed_revenue'], $when);
            $this->work();
        }
        self::assertSame(0, self::dirtyHours());
    }

    /** An account in one currency has its old sums read at once, and none of them made again. */
    public function testOneCurrencysOldSumsAreNeverSummedAgain(): void
    {
        $this->scenario();
        $this->restate('EUR');
        $full = $this->breakdown(false);
        $this->asSummedBefore();
        self::fixture('UPDATE 202_clicks SET click_payout = 1');
        $rows = self::all('SELECT * FROM 202_attribution_rollup ORDER BY part, dim, model_id, grain, bucket, key_null, dim_key');
        self::assertSame($full, $this->breakdown(true));
        (new AttributionRollup($this->conn))->sync(1);
        self::assertSame(0, self::dirtyHours());
        $this->work();
        self::assertSame($rows, self::all('SELECT * FROM 202_attribution_rollup ORDER BY part, dim, model_id, grain, bucket, key_null, dim_key'));
        self::assertSame($full, $this->breakdown(true));
        // Its first sale in another currency changes nothing it had.
        $this->ledger->record(1, ['click_id' => 3, 'source' => 'postback', 'transaction_id' => 'U', 'payout' => '7', 'currency' => 'USD',
            'conv_time' => self::BASE + 30000 + 86400], MatchMethod::CLICK_ID);
        $this->work();
        self::assertSame(0, self::dirtyHours());
        self::assertSame($this->breakdown(false), $this->breakdown(true));
    }

    /** Click 3 with an earlier visit too: its sales' credits are read once, in the account's currency and in the other. */
    public function testAReClickedClicksCreditsAreReadOnce(): void
    {
        $this->scenario();
        foreach ([AttributionReports::COHORT_CONVERSION, AttributionReports::COHORT_CLICK] as $cohort) {
            $before[$cohort] = $this->breakdown(false, $cohort);
        }
        $this->click(3, 1, self::BASE + 3 * 3600 - 60, '1.00');
        LatestVisit::refresh($this->conn, 3);
        self::assertSame(2, (int) self::scalar('SELECT COUNT(*) FROM 202_clicks WHERE click_id = 3'));
        foreach ($before as $cohort => $answer) {
            self::assertSame($answer, $this->breakdown(false, $cohort), $cohort);
        }
    }

    public function testADownloadHasALineForEachCurrency(): void
    {
        $this->scenario();
        $lines = array_map(static fn (string $l): array => str_getcsv($l, ',', '"', ''), explode("\n", trim(ExportCsv::build($this->breakdown(true)['rows'], true))));
        $head = array_shift($lines);
        self::assertSame('currency', end($head));
        $sums = [];
        foreach ($lines as $line) {
            $row = array_combine($head, $line);
            $sums[$row['currency']] = array_map(static fn (float $sum, string $cell): float => $sum + (float) $cell,
                $sums[$row['currency']] ?? [0.0, 0.0, 0.0, 0.0], [$row['clicks'], $row['cost'], $row['attributed_revenue'], $row['compare_attributed_revenue']]);
        }
        ksort($sums);
        self::assertEqualsWithDelta(['EUR' => [6, 6, 15, 15], 'USD' => [0, 0, 30, 30], 'not recorded' => [0, 0, 5, 5]], $sums, 1e-9);
    }

    public function testAConversionStatesTheCurrencyItsCreditsAreIn(): void
    {
        $this->scenario();
        $api = new AttributionController(self::$db, 1);
        $id = (int) self::scalar("SELECT conv_id FROM 202_conversion_logs WHERE transaction_id = 'B'");
        self::assertSame(['30.00000', 'USD'], [$api->journey($id)['data']['amount'], $api->journey($id)['data']['currency']]);
        $recent = array_column($api->journeyMetrics(['time_from' => (string) self::BASE, 'time_to' => (string) (self::BASE + 86400)])['data']['recent_conversions'], 'currency');
        sort($recent);
        self::assertSame([null, 'EUR', 'EUR', 'USD'], $recent);
    }

    /** Its rows are stored with no currency, and are its own. */
    public function testAnAccountWithNoPreferencesRowHasOneCurrency(): void
    {
        $this->scenario();
        self::fixture('TRUNCATE TABLE 202_users_pref');
        self::fixture("UPDATE 202_conversion_logs SET currency = ''");
        $totals = $this->breakdown(false)['totals'];
        self::assertSame(['50.00000', 'USD'], [$totals['attributed_revenue'], $totals['currency']]);
        self::assertArrayNotHasKey('other_currencies', $totals);
    }

    /** One currency, whatever it is: today's figures, and only `currency` more. */
    public function testAnAccountWithOneCurrencyReadsWhatItRead(): void
    {
        $this->scenario();
        $this->restate('EUR');
        $all = $this->breakdown(true);
        $rows = array_column($all['rows'], null, 'key');
        self::assertSame(['28.00000', 1300.0, 'EUR'], [$rows[1]['attributed_revenue'], $rows[1]['roi'], $rows[1]['currency']]);
        self::assertSame('50.00000', $all['totals']['attributed_revenue']);
        foreach ([...$all['rows'], $all['totals']] as $row) {
            self::assertSame([], preg_grep('/other_currencies/', array_keys($row)));
        }
    }
}
