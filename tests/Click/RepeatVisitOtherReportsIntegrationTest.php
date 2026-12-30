<?php

declare(strict_types=1);

namespace Tests\Click;

use Api\V3\Controllers\FatigueController;
use Api\V3\Controllers\PriceTestsController;
use Api\V3\Controllers\ReportsController;
use Api\V3\Controllers\SplitTestsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\Filter\ClickFilterVerdict;
use Prosper202\Click\RepeatVisitOutcomes;
use Prosper202\DataEngine\ClickRollupSql;
use Prosper202\DataEngine\ShowRows;
use Prosper202\Fraud\FraudVerdictUndo;
use Prosper202\Fraud\IpqsClient;
use Prosper202\Fraud\IpqsScoring;
use Prosper202\Spend\SpendLedger;
use Tracking202\Report\RotatorBreakdown;

require_once dirname(__DIR__, 2) . '/202-config/static-endpoint-helpers.php';

/**
 * The reports that read more than a click's own row (the spend ledger, the
 * split and price tests, first orders, sales by source, the currencies
 * line) under show=real and show=filtered, with a repeat visit's outcome.
 *
 * @group integration
 */
final class RepeatVisitOtherReportsIntegrationTest extends TestCase
{
    use RepeatVisitFixture;

    private const REPEAT = ['reason' => ClickFilterVerdict::REPEAT_VISIT];
    private const NETWORK = 990871;
    private const RULE = 990871;
    private const LOW = 990871;
    private const HIGH = 990872;
    private const VARIABLE_SET = 990871;
    private const COUNTRY = 990871;
    private const C1 = 990871;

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
        self::q('DELETE FROM 202_spend_ledger WHERE user_id = ' . self::USER);
        foreach (['202_ipqs_scores', '202_ipqs_progress', '202_click_filter_entries'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
        self::q('DELETE FROM 202_tracking_c1 WHERE c1_id = ' . self::C1);
        self::q('DELETE FROM 202_locations_country WHERE country_id = ' . self::COUNTRY);
        self::q('DELETE FROM 202_locations_city WHERE city_id = ' . self::COUNTRY);
        self::q('DELETE FROM 202_ppc_networks WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_ppc_network_variables WHERE ppc_network_id = ' . self::NETWORK);
        self::q('DELETE FROM 202_custom_variables WHERE custom_variable_id = ' . self::VARIABLE_SET);
        self::q('DELETE FROM 202_variable_sets2 WHERE variable_set_id = ' . self::VARIABLE_SET);
        self::q('DELETE FROM 202_rotator_rules WHERE id = ' . self::RULE);
        self::q('DELETE FROM 202_rotator_rules_redirects WHERE rule_id = ' . self::RULE);
    }

    /** @return array<string, string> */
    private static function params(string $show): array
    {
        $w = self::window();

        return ['time_from' => (string) $w['from'], 'time_to' => (string) $w['to'], 'show' => $show];
    }

    private static function reports(): ReportsController
    {
        return new ReportsController(self::requireScratch(), self::USER);
    }

    /** Each `show`'s [clicks, leads, income, cost], as the summary, the campaign breakdown and the rotator page each give it. */
    private static function shows(): array
    {
        $out = [];
        foreach (['all', 'real', 'filtered'] as $show) {
            $s = self::reports()->summary(self::params($show))['data'];
            $figures = static fn (array $r): array => [(int) $r['total_clicks'], (int) $r['total_leads'],
                round((float) $r['total_income'], 5), round((float) $r['total_cost'], 5)];
            $rows = self::reports()->breakdown(self::params($show) + ['breakdown' => 'campaign'])['data'];
            $out[$show] = $figures($s);
            self::assertSame($out[$show], $figures([
                'total_clicks' => array_sum(array_column($rows, 'total_clicks')),
                'total_leads' => array_sum(array_column($rows, 'total_leads')),
                'total_income' => array_sum(array_column($rows, 'total_income')),
                'total_cost' => array_sum(array_column($rows, 'total_cost')),
            ]), "show=$show by campaign");
            $w = self::window();
            $page = (new RotatorBreakdown(self::requireScratch()))->rotators(self::USER, $w['from'], $w['to'], $show)[0]['totals'];
            self::assertSame($out[$show], [$page['clicks'], $page['leads'], round($page['income'], 5), round($page['cost'], 5)],
                "show=$show on the rotator page");
        }

        return $out;
    }

    /** One ad's hour of spend, carried by every click there. */
    private static function spend(string $amount): void
    {
        self::row('202_ppc_networks', ['ppc_network_id' => self::NETWORK, 'user_id' => self::USER, 'ppc_network_name' => 'ChatGPT Ads',
            'ppc_network_platform' => 'chatgpt_ads', 'ppc_network_time' => 0]);
        self::row('202_ppc_network_variables', ['ppc_variable_id' => self::NETWORK, 'ppc_network_id' => self::NETWORK,
            'name' => 'ad_id', 'parameter' => 'ad_id', 'placeholder' => '{ad_id}']);
        self::row('202_custom_variables', ['custom_variable_id' => self::VARIABLE_SET, 'ppc_variable_id' => self::NETWORK, 'variable' => 'ad_A']);
        self::row('202_variable_sets2', ['variable_set_id' => self::VARIABLE_SET, 'variables' => (string) self::VARIABLE_SET]);
        self::q('UPDATE 202_dataengine SET ppc_network_id = ' . self::NETWORK . ', ppc_account_id = 1, variable_set_id = '
            . self::VARIABLE_SET . ' WHERE user_id = ' . self::USER);
        $ledger = new SpendLedger(self::conn());
        [$rows, $errors] = $ledger->parse(self::USER, [['platform' => 'openai_ads', 'account_ref' => 'adacct_demo', 'campaign_ref' => 'cmp_1',
            'ad_group_ref' => null, 'ad_ref' => 'ad_A', 'hour_start' => self::$base, 'impressions' => 10, 'clicks' => 4,
            'spend' => $amount, 'currency' => 'USD']]);
        self::assertSame([], $errors);
        $ledger->write(self::USER, $rows);
    }

    public function testTheSpendLedgersCostIsSplitBetweenRealAndFilteredOnce(): void
    {
        self::click(1, 0);
        $moved = self::click(2, 15, self::REPEAT);
        $alone = self::click(3, 20, self::REPEAT + ['visitor' => 5, 'ip' => self::SECOND_IP]);
        $perAction = self::click(4, 25, self::REPEAT + ['visitor' => 6, 'ip' => self::SECOND_IP, 'cpc' => '0', 'cpa' => true]);
        self::convert($moved, '25');
        self::convert($alone, '7');
        self::convert($perAction, '9', cpa: '3.00000');

        self::assertSame(
            ['all' => [4, 3, 41.0, 4.5], 'real' => [1, 3, 41.0, 3.5], 'filtered' => [3, 0, 0.0, 1.0]],
            self::shows(),
            'before any spend is recorded: CPC on the click, the cost per action with its action'
        );

        self::spend('8.00');
        self::assertSame(
            ['all' => [4, 3, 41.0, 8.0], 'real' => [1, 3, 41.0, 2.0], 'filtered' => [3, 0, 0.0, 6.0]],
            self::shows(),
            'each click carries its share where the click is counted, and an outcome alone carries none'
        );
    }

    /** Rotator Breakdown splits its money by currency too: a repeat visit's sale moves with the currency it was made in. */
    public function testTheRotatorPageKeepsAMovedSaleInItsCurrency(): void
    {
        self::click(1, 0);
        $moved = self::click(2, 15, self::REPEAT);
        $alone = self::click(3, 20, self::REPEAT + ['visitor' => 5, 'ip' => self::SECOND_IP]);
        $perAction = self::click(4, 25, self::REPEAT + ['visitor' => 6, 'ip' => self::SECOND_IP, 'cpc' => '0', 'cpa' => true]);
        $sales = [self::convert($moved, '25'), self::convert($alone, '7')];
        self::convert($perAction, '9', cpa: '3.00000');
        self::q("UPDATE 202_conversion_logs SET currency = 'EUR' WHERE conv_id IN (" . implode(', ', $sales) . ')');
        self::spend('8.00');

        $w = self::window();
        $read = static function (string $show, int $to) use ($w): array {
            $t = (new RotatorBreakdown(self::requireScratch()))->rotators(self::USER, $w['from'], $to, $show)[0]['totals'];
            $others = array_map('floatval', array_filter($t['others'], static fn (string|int $v): bool => (float) $v !== 0.0));
            ksort($others);

            return [$t['clicks'], $t['leads'], round($t['income'], 5), round($t['cost'], 5), $others];
        };
        $euros = ['other_amount_EUR' => 32.0, 'other_conversions_EUR' => 2.0];
        self::assertSame([4, 3, 9.0, 8.0, $euros], $read('all', $w['to']));
        self::assertSame([1, 3, 9.0, 2.0, $euros], $read('real', $w['to']));
        self::assertSame([3, 0, 0.0, 6.0, []], $read('filtered', $w['to']), 'an outcome is in one of the two, in euros as in dollars');
        self::assertSame(
            [1, 1, 0.0, ['other_amount_EUR' => 25.0, 'other_conversions_EUR' => 1.0]],
            array_values(array_diff_key($read('real', self::$base + 60), [3 => true])),
            'the visit that sold is after the window, its real click in it'
        );
    }

    public function testSplitAndPriceTestsCountTheSaleOnceForTheVisitorsVersion(): void
    {
        self::row('202_rotator_rules', ['id' => self::RULE, 'rotator_id' => self::USER, 'rule_name' => 'prices', 'status' => 1]);
        foreach ([self::LOW => 'Low', self::HIGH => 'High'] as $id => $name) {
            self::row('202_rotator_rules_redirects', ['id' => $id, 'rule_id' => self::RULE, 'name' => $name, 'weight' => '50',
                'redirect_url' => 'https://offer.example/' . $id]);
        }
        $low = ['rule' => self::RULE, 'redirect' => self::LOW];
        $high = ['rule' => self::RULE, 'redirect' => self::HIGH];
        self::click(1, 0, $low);
        $sold = self::click(2, 15, self::REPEAT + $low);
        self::click(3, 5, $high + ['visitor' => 5, 'ip' => self::SECOND_IP]);
        // No real click: an outcome, and no visitor of the test.
        $alone = self::click(4, 20, self::REPEAT + $high + ['visitor' => 6, 'ip' => 0]);
        self::convert($sold, '25');
        self::convert($alone, '7');

        $split = new SplitTestsController(self::requireScratch(), self::USER);
        $price = new PriceTestsController(self::requireScratch(), self::USER);
        $byName = static fn (array $versions, string $made): array => array_combine(
            array_column($versions, 'name'),
            array_map(static fn (array $v): array => [$v['visitors'], $v[$made], round((float) $v['revenue'], 5)], $versions)
        );
        foreach (['real' => ['Low' => [1, 1, 25.0], 'High' => [1, 0, 0.0]], 'all' => ['Low' => [2, 1, 25.0], 'High' => [2, 1, 7.0]],
            'filtered' => ['Low' => [1, 0, 0.0], 'High' => [1, 0, 0.0]]] as $show => $expected) {
            self::assertSame($expected, $byName($split->rotatorRule(self::USER, self::RULE, self::params($show))['data']['versions'], 'conversions'), "split $show");
            self::assertSame($expected, $byName($price->rotatorRule(self::USER, self::RULE, self::params($show))['data']['versions'], 'buyers'), "price $show");
        }
    }

    public function testTheFatigueReportHasTheSaleAndItsMoneyInOnePlace(): void
    {
        self::click(1, 0);
        $moved = self::click(2, 15, self::REPEAT);
        self::click(3, 20, ['visitor' => 5, 'ip' => self::SECOND_IP]);
        self::convert($moved, '25');
        self::row('202_tracking_c1', ['c1_id' => self::C1, 'c1' => 'rv-ad']);
        self::q('UPDATE 202_dataengine SET c1_id = ' . self::C1 . ' WHERE user_id = ' . self::USER);

        $read = static function (string $show): array {
            $report = (new FatigueController(self::requireScratch(), self::USER))->fatigue(self::params($show) + ['by' => 'c1']);
            self::assertSame(['rv-ad'], array_column($report['data'], 'name'));

            return [$report['data'][0]['exposures'], $report['data'][0]['events'], $report['revenue_per_sale'], $report['target_basis']];
        };
        self::assertSame([2, 1, 25.0, 'break_even'], $read('real'));
        self::assertSame([1, 0, null, null], $read('filtered'));
        self::assertSame([3, 1, 25.0, 'break_even'], $read('all'));
    }

    public function testTheLedgerReadsAgreeWithTheTotals(): void
    {
        $real = self::click(1, 0);
        $moved = self::click(2, 15, self::REPEAT);
        $alone = self::click(3, 20, self::REPEAT + ['visitor' => 5, 'ip' => self::SECOND_IP]);
        self::convert($real, '4');
        $sale = self::convert($moved, '25', ['transaction_id' => 'T1']);
        self::convert($alone, '7');
        self::q("UPDATE 202_conversion_logs SET currency = 'EUR' WHERE conv_id = $sale");

        // The first counted sale of each click: the real click's own 4 is replaced by the moved 25.
        foreach (['real' => [32.0, 2, 1], 'filtered' => [0.0, 0, 0], 'all' => [36.0, 3, 1]] as $show => [$gross, $sales, $inEuros]) {
            $first = self::reports()->firstOrderAmounts(self::params($show), 'USD');
            self::assertSame([$gross, $sales], [$first['gross'], $first['sales']], "first orders, show=$show");
            $bySource = self::reports()->salesBySource(self::params($show));
            self::assertSame($sales, array_sum(array_column($bySource, 'conversions')), "sales by source, show=$show");
            $summary = self::reports()->summary(self::params($show));
            self::assertSame($inEuros === 0 ? [] : [['currency' => 'EUR', 'conversions' => $inEuros, 'amount' => 25.0]],
                $summary['other_currencies'], "in another currency, show=$show");
            self::assertSame($gross - 25.0 * $inEuros, (float) $summary['data']['total_income'], "income, show=$show");
        }
    }

    /**
     * A sale from before the ledger has no row until its click converts
     * again, and is one sale beside those a repeat visit moves to it.
     */
    public function testASaleFromBeforeTheLedgerIsCountedBesideAMovedOne(): void
    {
        $adds = self::ACCUMULATE_CAMPAIGN;
        $cases = [
            'the old sale alone' => [$adds, [], [1, 1, 0]],
            'an own sale' => [$adds, [['own', 'a', '6']], [2, 2, 0]],
            'a moved sale' => [$adds, [['moved', 'a', '6']], [2, 2, 0]],
            'a moved sale that replaces it' => [self::CAMPAIGN, [['moved', 'a', '6']], [2, 1, 0]],
            'two moved sales' => [$adds, [['moved', 'a', '6'], ['moved', 'b', '3']], [3, 3, 0]],
            'a moved sale of 0' => [$adds, [['moved', 'a', '0']], [2, 2, 0]],
            'a moved sale and its refund' => [$adds, [['moved', 'a', '6'], ['moved', 'a', '6', 'refund']], [2, 2, 0]],
            'a moved sale, then an own one' => [$adds, [['moved', 'a', '6'], ['own', 'b', '3']], [3, 3, 0]],
        ];
        foreach ($cases as $name => [$campaign, $after, $expected]) {
            self::cleanUp();
            self::seedAccounts();
            $clicks = ['own' => self::click(1, 0, ['campaign' => $campaign, 'lead' => 1, 'payout' => '20'])];
            foreach ($after as $event) {
                $clicks[$event[0]] ??= self::click(2, 15, self::REPEAT + ['campaign' => $campaign]);
                self::convert($clicks[$event[0]], $event[2], ['transaction_id' => $event[1]] + (isset($event[3]) ? ['reversal' => true] : []));
            }
            $sales = static fn (string $show): int => (int) array_sum(array_column(self::reports()->salesBySource(self::params($show)), 'conversions'));
            self::assertSame($expected, array_map($sales, ['all', 'real', 'filtered']), $name);
        }
    }

    public function testAFraudVerdictAndItsUndoMoveTheOutcomeWithTheRealClick(): void
    {
        $earlier = self::click(1, 0);
        $real = self::click(2, 5, ['ip' => self::SECOND_IP]);
        $repeat = self::click(3, 15, self::REPEAT);
        self::convert($repeat, '25');
        $on = static fn (): ?int => RepeatVisitOutcomes::explain(self::conn(), $repeat)['moved_to'];
        self::assertSame($real, $on());

        // The score of the real click's address is cached, so nothing is looked up.
        $now = self::$base + 3600;
        self::q("UPDATE 202_ips SET ip_address = '8.8.4.4' WHERE ip_id = " . self::SECOND_IP);
        self::row('202_locations_country', ['country_id' => self::COUNTRY, 'country_code' => 'US', 'country_name' => 'United States (test)']);
        self::q('UPDATE 202_clicks_advance SET country_id = ' . self::COUNTRY . " WHERE click_id = $real");
        self::q("UPDATE 202_users_pref SET ipqs_api_key = 'k' WHERE user_id = " . self::USER);
        self::row('202_ipqs_scores', ['user_id' => self::USER, 'ip_id' => self::SECOND_IP, 'fraud_score' => 100, 'scored_at' => $now]);
        $report = (new IpqsScoring(self::conn(), new IpqsClient('http://127.0.0.1:9'), static fn (): int => $now))->run($now + 30);
        self::assertSame([1, 0], [$report['filtered'], $report['lookups']]);
        self::assertSame($earlier, $on(), 'the scoring works it out itself');

        self::assertSame(1, (new FraudVerdictUndo(self::conn()))->undo(self::USER, $real)['clicks'] ?? null);
        self::assertSame($real, $on(), 'and so does the undo');
        self::assertSame([2, 1, 25.0, 1.0], self::shows()['real']);
    }

    /** A Google Ads plan is applied once per observation, so narrowing the report by `show` makes no new ones. */
    public function testAClickIsOneGeoObservationWhateverShowSays(): void
    {
        self::row('202_locations_country', ['country_id' => self::COUNTRY, 'country_code' => 'ZQ', 'country_name' => 'Testland']);
        $ids = [];
        for ($n = 1; $n <= 40; $n++) {
            $ids[] = self::click($n, $n, ['visitor' => null, 'ip' => self::SECOND_IP]);
        }
        $real = self::click(50, 45);
        $repeat = self::click(51, 50, self::REPEAT);
        $spare = self::click(52, 55, self::REPEAT);
        self::row('202_locations_city', ['city_id' => self::COUNTRY, 'main_country_id' => self::COUNTRY, 'city_name' => 'Testville']);
        self::q('UPDATE 202_clicks_advance SET country_id = ' . self::COUNTRY . ', city_id = ' . self::COUNTRY . ' WHERE click_id BETWEEN ' . self::FIRST_CLICK . ' AND ' . self::LAST_CLICK);
        foreach ([...$ids, $real, $repeat, $spare] as $id) {
            ClickRollupSql::rollUpClick(self::conn(), $id);
        }
        foreach (array_slice($ids, 0, 20) as $id) {
            self::convert($id, '25');
        }
        $observed = static function (string $show, string $level = 'country'): array {
            $answer = self::reports()->geo(self::params($show) + ['level' => $level, 'target' => '10'], null, true);
            self::assertTrue($answer['judged'], (string) ($answer['not_judged_because'] ?? ''));
            self::assertCount(1, $answer['data']);

            return $answer['data'][0]['observations'];
        };
        self::assertCount(43, $observed('all'));
        self::assertCount(41, $before = $observed('real'));
        self::assertSame([], array_diff($before, $observed('all')));

        self::convert($repeat, '25');
        self::assertSame($real, RepeatVisitOutcomes::explain(self::conn(), $repeat)['moved_to']);
        $after = $observed('real');
        self::assertCount(42, $after, 'the outcome moved here is an observation of its own click');
        self::assertCount(1, array_diff($after, $before), 'and the only new one');
        self::assertSame([], array_diff($after, $observed('all')));
        self::assertSame($after, $observed('real', 'city'));

        self::spend('80.00');
        $spent = $observed('real', 'city');
        self::assertCount(42, $spent);
        self::assertCount(42, array_diff($spent, $after), 'the ledger\'s cost is in every one');
        self::assertSame([], array_diff($spent, $observed('all')));
    }
}
