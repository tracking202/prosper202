<?php

declare(strict_types=1);

namespace Tests\Click;

use Api\V3\Controllers\CampaignsController;
use Api\V3\Controllers\FatigueController;
use Api\V3\Controllers\PriceTestsController;
use Api\V3\Controllers\ReportsController;
use Api\V3\Controllers\SplitTestsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\Filter\ClickFilterVerdict;
use Prosper202\Click\RepeatVisitOutcomes;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\DataEngine\ClickRollupSql;
use Prosper202\DataEngine\LedgerClicks;
use Prosper202\DataEngine\ShowRows;

require_once dirname(__DIR__, 2) . '/202-config/static-endpoint-helpers.php';

/**
 * A repeat visit's sale in euros, in an account that counts in dollars: it
 * counts on the visitor's real click (RepeatVisitOutcomes) and stays euros
 * there. One test for each kind of reader of ClickCurrencies; the pages are
 * RepeatVisitCurrencyPagesIntegrationTest's.
 *
 * @group integration
 */
final class RepeatVisitCurrenciesIntegrationTest extends TestCase
{
    use RepeatVisitFixture;

    private const REPEAT = ['reason' => ClickFilterVerdict::REPEAT_VISIT];
    private const PLACE = 990871;

    /** [clicks, leads, income, net, others] of the window, and of the campaign the sale is on, by `show`. */
    private const WHOLE = [
        'real' => [2, 2, 13.0, null, ['EUR' => [1, 25.0]]],
        'filtered' => [1, 0, 0.0, -0.5, []],
        'all' => [3, 3, 13.0, null, ['EUR' => [1, 25.0]]],
    ];
    private const ITS_ROW = [
        'real' => [1, 1, 4.0, null, ['EUR' => [1, 25.0]]],
        'filtered' => [1, 0, 0.0, -0.5, []],
        'all' => [2, 2, 4.0, null, ['EUR' => [1, 25.0]]],
    ];

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::removeAll();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::removeAll();
        self::seedAccounts();
    }

    private static function removeAll(): void
    {
        self::cleanUp();
        self::q('DELETE FROM 202_currency_changes WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_tracking_c1 WHERE c1_id = ' . self::PLACE);
        self::q('DELETE FROM 202_locations_country WHERE country_id = ' . self::PLACE);
        self::q('DELETE FROM 202_rotator_rules WHERE rotator_id = ' . self::USER);
        self::q('DELETE FROM 202_rotator_rules_redirects WHERE rule_id = ' . self::USER);
    }

    /** A real click with a sale of 4 dollars, its repeat visit's 25 euros, and another visitor's 9 dollars. */
    private static function seedSales(array $on = []): int
    {
        $on += ['campaign' => self::ACCUMULATE_CAMPAIGN];
        self::convert(self::click(1, 0, $on), '4', ['transaction_id' => 'own']);
        $sale = self::inEuros(self::convert(self::click(2, 75, self::REPEAT + $on), '25', ['transaction_id' => 'moved']));
        self::convert(self::click(3, 80, ['visitor' => 5, 'ip' => self::SECOND_IP] + $on), '9', ['transaction_id' => 'other']);

        return $sale;
    }

    private static function inEuros(int $conversion): int
    {
        self::q("UPDATE 202_conversion_logs SET currency = 'EUR' WHERE conv_id = $conversion");

        return $conversion;
    }

    private static function reports(): ReportsController
    {
        return new ReportsController(self::requireScratch(), self::USER);
    }

    /** @return array<string, string> */
    private static function params(string $show, ?int $from = null, ?int $to = null): array
    {
        $w = self::window();

        return ['time_from' => (string) ($from ?? $w['from']), 'time_to' => (string) ($to ?? $w['to']), 'show' => $show];
    }

    /** @param list<array{currency: ?string, conversions: int, amount: float}> $others */
    private static function byCode(array $others): array
    {
        $out = [];
        foreach ($others as $o) {
            self::assertArrayNotHasKey($o['currency'] ?? 'none', $out);
            $out[$o['currency'] ?? 'none'] = [$o['conversions'], (float) $o['amount']];
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    private static function figures(array $row): array
    {
        return [(int) $row['total_clicks'], (int) $row['total_leads'], round((float) $row['total_income'], 5),
            $row['total_net'] === null ? null : round((float) $row['total_net'], 5), self::byCode($row['other_currencies'] ?? [])];
    }

    /** What $rows add up to, one of them earning in another currency leaving no profit. */
    private static function sum(array $rows): array
    {
        $sum = [0, 0, 0.0, 0.0, []];
        foreach (array_map(self::figures(...), $rows) as [$clicks, $leads, $income, $net, $others]) {
            $sum = [$sum[0] + $clicks, $sum[1] + $leads, $sum[2] + $income, $sum[3] === null || $net === null ? null : $sum[3] + $net, $sum[4]];
            foreach ($others as $code => [$n, $amount]) {
                $sum[4][$code] = [($sum[4][$code][0] ?? 0) + $n, ($sum[4][$code][1] ?? 0.0) + $amount];
            }
        }

        return $sum;
    }

    /** @return iterable<string, array{string}> */
    public static function shows(): iterable
    {
        foreach (array_keys(self::WHOLE) as $show) {
            yield $show => [$show];
        }
    }

    /** @dataProvider shows */
    public function testEveryRowsReportOfTheApiHasTheEurosApart(string $show): void
    {
        self::seedSales();
        self::q('UPDATE 202_dataengine SET aff_campaign_id = ' . self::SECOND_CAMPAIGN . ' WHERE click_id = ' . (self::FIRST_CLICK + 3));
        $summary = self::reports()->summary(self::params($show));
        self::assertSame(self::WHOLE[$show], self::figures($summary['data'] + ['other_currencies' => $summary['other_currencies']]), 'summary');

        $reads = [
            'campaign overview' => static fn (array $p): array => (new CampaignsController(self::requireScratch(), self::USER))->overview($p),
            'breakdown' => static fn (array $p): array => self::reports()->breakdown($p + ['breakdown' => 'campaign']),
            'groups' => static fn (array $p): array => self::reports()->groups($p + ['by' => 'campaign']),
            'groups in two levels' => static fn (array $p): array => self::reports()->groups($p + ['by' => 'campaign,country']),
            'groups by conversion' => static fn (array $p): array => self::reports()->groups($p + ['by' => 'campaign,transaction,match_method']),
            'timeseries' => static fn (array $p): array => self::reports()->timeseries($p + ['interval' => 'hour', 'group_by' => 'campaign']),
            'daypart' => static fn (array $p): array => self::reports()->daypart($p),
            'weekpart' => static fn (array $p): array => self::reports()->weekpart($p),
        ];
        foreach ($reads as $name => $read) {
            $answer = $read(self::params($show));
            $rows = array_values(array_filter($answer['data'], static fn (array $r): bool => $r['total_clicks'] > 0 || $r['total_leads'] > 0));
            self::assertSame(self::WHOLE[$show], self::sum($rows), "$name, its rows");
            self::assertSame(self::WHOLE[$show][4], self::byCode($answer['other_currencies']), "$name, its totals");
            if (isset($answer['totals'])) {
                self::assertSame(self::WHOLE[$show], self::figures($answer['totals']), "$name, its totals row");
            }
        }
        $row = array_column(self::reports()->breakdown(self::params($show) + ['breakdown' => 'campaign'])['data'], null, 'id')[self::ACCUMULATE_CAMPAIGN];
        self::assertSame(self::ITS_ROW[$show], self::figures($row));
        self::assertSame($show === 'filtered' ? 0.0 : null, $row['epc'], 'nor earnings per click');

        // The hour is the real click's, not the repeat visit's.
        $hours = [];
        foreach (self::reports()->timeseries(self::params($show) + ['interval' => 'hour'])['data'] as $hour) {
            if (($hour['other_currencies'] ?? []) !== []) {
                $hours[] = $hour['period'];
            }
        }
        self::assertSame(match ($show) {
            'real' => [gmdate('Y-m-d H:00', self::$base)], 'all' => [gmdate('Y-m-d H:00', self::$base + 75 * 60)], default => [],
        }, $hours);
    }

    /** @dataProvider shows */
    public function testTheReportsThatJudgeSpendHaveThemApart(string $show): void
    {
        self::seedSales();
        self::row('202_locations_country', ['country_id' => self::PLACE, 'country_code' => 'ZQ', 'country_name' => 'Testland']);
        self::q('UPDATE 202_dataengine SET country_id = ' . self::PLACE . ' WHERE user_id = ' . self::USER);
        [, $leads, , , $others] = self::WHOLE[$show];
        $now = self::window()['to'];

        $geo = self::reports()->geo(self::params($show) + ['level' => 'country', 'target' => '10'], $now);
        self::assertSame($others, self::byCode($geo['other_currencies']), 'geo');
        self::assertSame(self::WHOLE[$show], self::sum($geo['data']), 'geo, its rows');
        $waste = self::reports()->waste(self::params($show) + ['breakdown' => 'campaign', 'payout' => '10'], $now);
        self::assertSame($others, self::byCode($waste['other_currencies']), 'waste');
        self::assertSame($leads, array_sum(array_column($waste['data'], 'total_leads')), 'waste, its rows');
        $hours = self::reports()->hourByDay(self::params($show), $now);
        self::assertSame($others, self::byCode($hours['other_currencies']), 'hour by day');
        $bots = self::reports()->botClicks(self::params($show));
        self::assertSame($others, self::byCode($bots['other_currencies']), 'bot clicks');

        $rotator = self::reports()->rotatorStats(self::USER, self::params($show))['data'];
        self::assertSame(self::WHOLE[$show], self::figures($rotator['totals']), 'rotator stats');
        self::assertSame(self::WHOLE[$show], self::sum([...$rotator['rules'], $rotator['default']]), 'rotator stats, by rule');
    }

    public function testASaleIsReportedByItsRealClicksTime(): void
    {
        self::seedSales();
        self::convert(self::FIRST_CLICK + 2, '5', ['transaction_id' => 'moved', 'reversal' => true, 'currency' => 'EUR']);
        $before = self::$base + 10 * 60;

        // The window holds the real click alone.
        $real = self::reports()->summary(self::params('real', null, $before));
        self::assertSame([1, 1, 4.0, null, ['EUR' => [1, 20.0]]], self::figures($real['data'] + ['other_currencies' => $real['other_currencies']]));
        self::assertSame([1, 0.0, [['currency' => 'EUR', 'amount' => 5.0]]],
            [$real['data']['total_refunds'], $real['data']['total_refund_amount'], $real['data']['other_refund_amounts']]);
        self::assertSame([0 => ['conversions' => 2, 'refund_amount' => 0.0]], self::reports()->salesBySource(self::params('real', null, $before)));
        // Its own sale is what the plain report has of it.
        $all = self::reports()->summary(self::params('all', null, $before));
        self::assertSame([1, 1, 4.0, 3.5, []], self::figures($all['data'] + ['other_currencies' => $all['other_currencies']]));

        // The window holds the repeat visit, whose sale is on a click before it.
        $real = self::reports()->summary(self::params('real', $before));
        self::assertSame([1, 1, 9.0, 8.5, []], self::figures($real['data'] + ['other_currencies' => $real['other_currencies']]));
        self::assertSame([0 => ['conversions' => 1, 'refund_amount' => 0.0]], self::reports()->salesBySource(self::params('real', $before)));
    }

    /**
     * The real click was clicked again since the sale was moved to it: the
     * report has it at that visit, and 202_repeat_visit_outcomes at the one
     * before until the next run of the cron.
     */
    public function testAndByItsLatestVisit(): void
    {
        self::seedSales();
        $real = self::FIRST_CLICK + 1;
        $again = self::$base + 5 * 3600;
        self::q("UPDATE 202_click_latest_visits SET click_time = $again WHERE click_id = $real");
        self::q("UPDATE 202_dataengine SET click_time = $again WHERE click_id = $real");

        $params = self::params('real', $again - 60, $again + 60);
        $summary = self::reports()->summary($params);
        self::assertSame(self::ITS_ROW['real'], self::figures($summary['data'] + ['other_currencies' => $summary['other_currencies']]));
        $rows = [
            'campaign' => self::reports()->breakdown($params + ['breakdown' => 'campaign'])['data'],
            'transaction' => self::reports()->breakdown($params + ['breakdown' => 'transaction'])['data'],
            'hour' => self::reports()->timeseries($params + ['interval' => 'hour'])['data'],
        ];
        foreach ($rows as $by => $of) {
            [, , $income, , $others] = self::sum($of);
            self::assertSame([4.0, ['EUR' => [1, 25.0]]], [$income, $others], $by);
        }

        // It is in neither the hours before that visit nor the ones after.
        $columns = static fn (int $from, int $to): array => array_filter(
            LedgerClicks::otherColumns(LedgerClicks::forPage(self::requireScratch(), self::USER, $from, $to, ShowRows::of(self::conn(), self::USER, ['real'])))
        );
        self::assertSame(['other_amount_EUR', 'other_conversions_EUR'], $columns($again - 60, $again + 60));
        self::assertSame([], $columns($again - 7200, $again - 3600));
        self::assertSame([], $columns($again + 60, $again + 3600));
    }

    public function testNoCurrencyIsNamedThatTheReportHoldsNoneOf(): void
    {
        self::seedSales();
        $columns = static fn (string $show): array => array_filter(
            LedgerClicks::otherColumns(LedgerClicks::forPage(
                self::requireScratch(), self::USER, self::window()['from'], self::window()['to'],
                ShowRows::of(self::conn(), self::USER, [$show])
            ))
        );
        self::assertSame(['other_amount_EUR', 'other_conversions_EUR'], $columns('real'));
        self::assertSame([], $columns('filtered'), 'the sale is no filtered click\'s');
        // Moved to a click outside the window.
        self::q('UPDATE 202_dataengine SET click_time = click_time - 864000 WHERE click_id = ' . (self::FIRST_CLICK + 1));
        self::q('UPDATE 202_repeat_visit_outcomes SET click_time = click_time - 864000 WHERE click_id = ' . (self::FIRST_CLICK + 1));
        self::q('UPDATE 202_click_latest_visits SET click_time = click_time - 864000 WHERE click_id = ' . (self::FIRST_CLICK + 1));
        self::assertSame([], $columns('real'));
    }

    /**
     * The real click has a value from before the ledger, with no counted row,
     * and a sale is moved beside it.
     *
     * @return iterable<string, array{string, ?string, bool, array<int, mixed>}>
     */
    public static function oldValues(): iterable
    {
        // [campaign's payout mode, the old value's currency, the moved sale is in euros, the figures]
        yield 'euros beside dollars, added up' => ['accumulate', 'EUR', false, [1, 1, 6.0, null, ['EUR' => [1, 20.0]]]];
        yield 'dollars beside euros, added up' => ['accumulate', 'USD', true, [1, 1, 20.0, null, ['EUR' => [1, 6.0]]]];
        yield 'euros beside euros, added up' => ['accumulate', 'EUR', true, [1, 1, 0.0, null, ['EUR' => [2, 26.0]]]];
        yield 'euros replaced by dollars' => ['replace', 'EUR', false, [1, 1, 6.0, 5.5, []]];
        yield 'dollars replaced by euros' => ['replace', 'USD', true, [1, 1, 0.0, null, ['EUR' => [1, 6.0]]]];
        yield 'with no row of its own, in the currency of its day' => ['accumulate', null, false, [1, 1, 6.0, null, ['EUR' => [1, 20.0]]]];
        yield 'dollars beside dollars' => ['accumulate', 'USD', false, [1, 1, 26.0, 25.5, []]];
    }

    /**
     * @dataProvider oldValues
     * @param array<int, mixed> $expected
     */
    public function testAValueFromBeforeTheLedgerKeepsItsCurrencyBesideAMovedSale(string $mode, ?string $old, bool $euros, array $expected): void
    {
        $on = ['campaign' => $mode === 'replace' ? self::CAMPAIGN : self::ACCUMULATE_CAMPAIGN];
        $real = self::click(1, 0, $on + ['lead' => 1, 'payout' => '20']);
        if ($old === null) {
            self::row('202_currency_changes', ['user_id' => self::USER, 'changed_at' => self::$base + 60, 'from_currency' => 'EUR',
                'to_currency' => 'USD', 'kind' => 'change']);
        } else {
            self::row('202_conversion_logs', ['click_id' => $real, 'transaction_id' => 'old', 'campaign_id' => $on['campaign'], 'click_payout' => '20',
                'user_id' => self::USER, 'click_time' => self::$base, 'conv_time' => self::$base + 60, 'time_difference' => '', 'pixel_type' => 0,
                'user_agent' => '', 'source' => 'postback', 'payable' => 1, 'superseded_reason' => 'pre_ledger', 'dedupe_key' => 'tx:old',
                'currency' => $old, 'currency_basis' => RowCurrency::BASIS_UPGRADE]);
        }
        $alone = [1, 1, $old === 'USD' ? 20.0 : 0.0, $old === 'USD' ? 19.5 : null, $old === 'USD' ? [] : ['EUR' => [1, 20.0]]];
        $read = static function (string $show): array {
            $summary = self::reports()->summary(self::params($show));
            $figures = self::figures($summary['data'] + ['other_currencies' => $summary['other_currencies']]);
            $campaigns = self::reports()->breakdown(self::params($show) + ['breakdown' => 'campaign']);
            self::assertSame($figures, self::sum($campaigns['data']), "$show, by campaign");
            self::assertSame($figures[4], self::byCode($campaigns['other_currencies']), "$show, the campaigns' total");

            return $figures;
        };
        self::assertSame($alone, $read('real'), 'before the repeat visit');

        $sale = self::convert(self::click(2, 15, self::REPEAT + $on), '6', ['transaction_id' => 'moved']);
        if ($euros) {
            self::inEuros($sale);
        }
        self::assertSame($expected, $read('real'));
        self::assertSame([1, 0, 0.0, -0.5, []], $read('filtered'));

        // A third currency elsewhere in the window changes nothing here.
        $pounds = self::convert(self::click(3, 80, ['visitor' => 5, 'ip' => self::SECOND_IP] + $on), '9', ['transaction_id' => 'pounds']);
        self::q("UPDATE 202_conversion_logs SET currency = 'GBP' WHERE conv_id = $pounds");
        self::assertEquals([2, 2, $expected[2], null, $expected[4] + ['GBP' => [1, 9.0]]], $read('real'));
    }

    public function testARepeatVisitWithNoRealClickKeepsItsEurosWhereTheyAre(): void
    {
        self::inEuros(self::convert(self::click(1, 0, self::REPEAT), '25'));
        foreach (['real' => [0, 1, 0.0, null, ['EUR' => [1, 25.0]]], 'filtered' => [1, 0, 0.0, -0.5, []]] as $show => $expected) {
            $campaigns = self::reports()->breakdown(self::params($show) + ['breakdown' => 'campaign']);
            self::assertSame($expected, self::sum($campaigns['data']), $show);
            self::assertSame($expected[4], self::byCode($campaigns['other_currencies']), "$show, the total");
        }
    }

    public function testTheReadsOfWhatASaleIsWorthLeaveTheEurosOut(): void
    {
        self::seedSales();
        $w = self::window();
        // Two dollar sales, 4 and 9: 2 * (16 + 81) / 13^2. The third click's is euros and worth no dollars.
        $client = self::reports()->clientReport(['time_from' => (string) $w['from'], 'time_to' => (string) $w['to'], 'show' => 'real', 'goal' => 'roas'], $w['to']);
        self::assertSame(['EUR' => [1, 25.0]], self::byCode($client['other_currencies']));
        $spread = new \ReflectionMethod(ReportsController::class, 'saleValueSpread');
        self::assertEqualsWithDelta(2 * (16 + 81) / 13 ** 2, $spread->invoke(self::reports(), self::params('real'), 'UTC'), 1e-9);

        $history = new \ReflectionMethod(ReportsController::class, 'lateSalesHistoryClicks');
        foreach (self::WHOLE as $show => [$clicks, $leads, $income]) {
            self::assertSame([[$clicks, $leads, $income]], array_map(
                static fn (array $r): array => [$r['clicks'], $r['sales'], $r['income']],
                $history->invoke(self::reports(), ['show' => $show], $w['from'], $w['to'])
            ), "late sales' history, show=$show");
        }
        self::assertFalse(self::reports()->firstOrderAmounts(self::params('real'), 'USD')['verified']);
        self::assertTrue(self::reports()->firstOrderAmounts(self::params('real', $w['from'], self::$base - 1), 'USD')['verified']);
    }

    /** They split nothing: money in another currency leaves their revenue unknown, on the version the sale counts for. */
    public function testTheTestsAndTheFatigueReportSayTheirRevenueIsNoOneAmount(): void
    {
        self::row('202_rotator_rules', ['id' => self::USER, 'rotator_id' => self::USER, 'rule_name' => 'Split', 'splittest' => 1, 'status' => 1]);
        foreach ([self::PLACE => 'Low', self::PLACE + 1 => 'High'] as $id => $name) {
            self::row('202_rotator_rules_redirects', ['id' => $id, 'rule_id' => self::USER, 'redirect_campaign' => 0, 'weight' => 50, 'name' => $name]);
        }
        self::seedSales(['rule' => self::USER, 'redirect' => self::PLACE]);
        self::convert(self::click(4, 90, ['visitor' => 6, 'ip' => 0, 'rule' => self::USER, 'redirect' => self::PLACE + 1]), '8', ['transaction_id' => 'high']);
        self::row('202_tracking_c1', ['c1_id' => self::PLACE, 'c1' => 'rv-ad']);
        self::q('UPDATE 202_dataengine SET c1_id = ' . self::PLACE . ' WHERE user_id = ' . self::USER);

        $revenue = static fn (array $data): array => array_combine(array_column($data['versions'], 'name'), array_column($data['versions'], 'revenue'));
        $price = (new PriceTestsController(self::requireScratch(), self::USER))->rotatorRule(self::USER, self::USER, self::params('real'))['data'];
        self::assertSame(['Low' => null, 'High' => 8.0], $revenue($price), 'price test');
        $split = (new SplitTestsController(self::requireScratch(), self::USER))->rotatorRule(self::USER, self::USER, self::params('real'))['data'];
        self::assertSame([null, null], array_values($revenue($split)), 'split test: no version is compared by revenue');
        $fatigue = static fn (string $show): ?float => (new FatigueController(self::requireScratch(), self::USER))
            ->fatigue(self::params($show) + ['by' => 'c1'])['revenue_per_sale'];
        self::assertNull($fatigue('real'));
        self::q("DELETE FROM 202_conversion_logs WHERE click_id = " . (self::FIRST_CLICK + 2));
        (new RepeatVisitOutcomes(self::conn()))->refresh(self::FIRST_CLICK + 2);
        ClickRollupSql::rollUpClick(self::conn(), self::FIRST_CLICK + 2);
        self::assertSame(7.0, $fatigue('real'), '(4 + 9 + 8) / 3 without the sale in euros');
    }
}
