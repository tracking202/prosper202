<?php

declare(strict_types=1);

namespace Tests\Attribution;

use Api\V3\Controllers\AttributionController;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionReports;
use Prosper202\Attribution\ExportCsv;
use Prosper202\Attribution\ModelType;
use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\Ledger\MatchMethod;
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

    private function sale(int $click, string $tx, string $amount, string $currency): void
    {
        $this->ledger->record(1, ['click_id' => $click, 'source' => 'postback', 'transaction_id' => $tx, 'payout' => $amount,
            'currency' => $currency, 'conv_time' => self::BASE + 30000], MatchMethod::CLICK_ID);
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

    public function testAnotherAccountsSalesAreNoPartOfIt(): void
    {
        $this->scenario();
        $before = $this->breakdown(false);
        self::fixture("UPDATE 202_conversion_logs SET user_id = 2 WHERE transaction_id = 'B'");
        $rows = array_column($this->breakdown(false)['rows'], null, 'key');
        self::assertArrayNotHasKey('other_currencies', $rows[1]);
        self::assertNotSame($before['rows'], array_values($rows));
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
        self::fixture("UPDATE 202_conversion_logs SET currency = 'EUR'");
        $all = $this->breakdown(true);
        $rows = array_column($all['rows'], null, 'key');
        self::assertSame(['28.00000', 1300.0, 'EUR'], [$rows[1]['attributed_revenue'], $rows[1]['roi'], $rows[1]['currency']]);
        self::assertSame('50.00000', $all['totals']['attributed_revenue']);
        foreach ([...$all['rows'], $all['totals']] as $row) {
            self::assertSame([], preg_grep('/other_currencies/', array_keys($row)));
        }
    }
}
