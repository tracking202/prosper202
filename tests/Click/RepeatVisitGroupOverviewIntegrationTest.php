<?php

declare(strict_types=1);

namespace Tests\Click;

use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\Filter\ClickFilterVerdict;
use Prosper202\Conversion\Ledger\LedgerReportSql;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\DataEngine\ShowRows;

require_once dirname(__DIR__, 2) . '/202-config/static-endpoint-helpers.php';

/**
 * Group Overview by transaction, by goal and source and by match method adds
 * up to Group Overview by campaign, where a repeat visit's outcomes count on
 * the visitor's real click: also when that click has a value from before the
 * ledger, which no counted row holds until the click itself converts again.
 *
 * @group integration
 */
final class RepeatVisitGroupOverviewIntegrationTest extends TestCase
{
    use RepeatVisitFixture;

    private const KEYS = ['TRANSACTIONS' => 'b', 'GOAL_SOURCE' => 's:legacy_baseline', 'MATCH_METHOD' => 'm:unknown'];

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

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        self::seedAccounts();
    }

    /** A real click worth $value since before the ledger, with the row the upgrade marked, or none. */
    private static function oldClick(int $campaign, string $value, bool $row, string $currency = 'USD'): int
    {
        $click = self::click(1, 0, ['campaign' => $campaign, 'lead' => 1, 'payout' => $value]);
        if ($row) {
            self::row('202_conversion_logs', ['click_id' => $click, 'transaction_id' => 'old', 'campaign_id' => $campaign, 'click_payout' => $value,
                'user_id' => self::USER, 'click_time' => self::$base, 'conv_time' => self::$base + 60, 'time_difference' => '', 'pixel_type' => 0,
                'user_agent' => '', 'source' => 'postback', 'payable' => 1, 'superseded_reason' => 'pre_ledger', 'dedupe_key' => 'tx:old',
                'currency' => $currency, 'currency_basis' => RowCurrency::BASIS_UPGRADE]);
        }

        return $click;
    }

    /** @return array<string, array<string, array<string, float|array{int, float}>>> Group Overview's rows by level and key */
    private static function groups(string $show): array
    {
        $w = self::window();
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/repeat-visit-pages-runner.php', (string) self::USER, $show, (string) $w['from'], (string) $w['to'], 'groups'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($process);
        $answer = json_decode($out, true);
        self::assertSame([0, '', true], [$code, $err, is_array($answer)], $out . $err);

        return $answer;
    }

    /**
     * That the REST reports by transaction, goal and match method have the
     * page's groups, each with the page's figures.
     *
     * @param array<string, array<string, array<string, float|array{int, float}>>> $page groups()
     */
    private static function assertTheApiHasThem(array $page, string $show): void
    {
        $w = self::window();
        $params = ['show' => $show, 'time_from' => (string) $w['from'], 'time_to' => (string) $w['to']];
        $key = [
            'TRANSACTIONS' => static fn (string $id): string => $id === 'no_transaction_id' ? 'b' : str_replace('transaction:', 't:', $id),
            'GOAL_SOURCE' => static fn (string $id): string => str_replace(['source:', 'goal:'], ['s:', 'g:'], $id),
            'MATCH_METHOD' => static fn (string $id): string => "m:$id",
        ];
        foreach (['TRANSACTIONS' => 'transaction', 'GOAL_SOURCE' => 'goal', 'MATCH_METHOD' => 'match_method'] as $level => $name) {
            $reports = new ReportsController(self::requireScratch(), self::USER);
            $answers = [
                'groups' => $reports->groups($params + ['by' => $name])['data'],
                'breakdown' => $reports->breakdown($params + ['breakdown' => $name])['data'],
            ];
            foreach ($answers as $report => $rows) {
                $found = [];
                foreach ($rows as $row) {
                    $figures = ['clicks' => (float) $row['total_clicks'], 'leads' => (float) $row['total_leads'],
                        'income' => (float) $row['total_income'], 'cost' => (float) $row['total_cost']];
                    foreach ($row['other_currencies'] ?? [] as $other) {
                        $figures[$other['currency'] ?? 'none'] = [$other['conversions'], (float) $other['amount']];
                    }
                    $found[$row['id'] === null ? 'n' : $key[$level]($row['id'])] = $figures;
                }
                // A breakdown has no row for the clicks with no value at its level.
                $expected = $report === 'breakdown' ? array_diff_key($page[$level] ?? [], ['n' => 1]) : $page[$level] ?? [];
                ksort($expected);
                ksort($found);
                self::assertEqualsWithDelta($expected, $found, 0.00001, "the API's $report by $name, show=$show");
            }
        }
    }

    /**
     * [the old value, [what happens after], [clicks, leads, income, cost] by
     * campaign in `all`, `real` and `filtered`]. 'own' is on the real click,
     * 'moved' on its repeat visit; a third word 'refund' takes the sale back,
     * wholly or by the amount.
     *
     * @return iterable<string, array{int, string, list<array{string, string, string, 2?: string}>, array<string, list<float>>}>
     */
    public static function cases(): iterable
    {
        $adds = self::ACCUMULATE_CAMPAIGN;
        $last = self::CAMPAIGN;
        $alone = static fn (float $income): array => ['all' => [1, 1, $income, 0.5], 'real' => [1, 1, $income, 0.5], 'filtered' => [0, 0, 0, 0]];
        $two = static fn (float $all, int $leads, float $real): array => ['all' => [2, $leads, $all, 1], 'real' => [1, 1, $real, 0.5], 'filtered' => [1, 0, 0, 0.5]];

        yield 'an old value' => [$adds, '20', [], $alone(20)];
        yield 'an own sale' => [$adds, '20', [['own', 'a', '6']], $alone(26)];
        yield 'an own sale that replaces it' => [$last, '20', [['own', 'a', '6']], $alone(6)];
        yield 'a refund of it' => [$adds, '20', [['own', 'old', '5', 'refund']], $alone(15)];

        yield 'a moved sale' => [$adds, '20', [['moved', 'a', '6']], $two(26, 2, 26)];
        yield 'a moved sale that replaces it' => [$last, '20', [['moved', 'a', '6']], $two(26, 2, 6)];
        yield 'two moved sales' => [$adds, '20', [['moved', 'a', '6'], ['moved', 'b', '3']], $two(29, 2, 29)];
        yield 'a moved sale and its refund' => [$adds, '20', [['moved', 'a', '6'], ['moved', 'a', '6', 'refund']], $two(20, 2, 20)];
        yield 'a moved sale and a refund of the old value' => [$adds, '20', [['moved', 'a', '6'], ['own', 'old', '5', 'refund']], $two(21, 2, 21)];
        yield 'a moved sale, then an own one' => [$adds, '20', [['moved', 'a', '6'], ['own', 'b', '3']], $two(29, 2, 29)];
        yield 'an own sale, then a moved one' => [$adds, '20', [['own', 'b', '3'], ['moved', 'a', '6']], $two(29, 2, 29)];
        yield 'an old value of 0 and a moved sale' => [$adds, '0', [['moved', 'a', '6']], $two(6, 2, 6)];
        yield 'a moved sale of 0' => [$adds, '20', [['moved', 'a', '0']], $two(20, 2, 20)];
    }

    /**
     * @dataProvider cases
     * @param list<array{0: string, 1: string, 2: string, 3?: string}> $after
     * @param array<string, list<float>> $expected
     */
    public function testEachGroupingAddsUpToTheCampaigns(int $campaign, string $value, array $after, array $expected): void
    {
        foreach ([true, false] as $row) {
            if (!$row && in_array('old', array_column($after, 1), true)) {
                continue; // a refund names the old sale's row
            }
            self::cleanUp();
            self::seedAccounts();
            $clicks = ['own' => self::oldClick($campaign, $value, $row)];
            foreach ($after as $event) {
                $clicks[$event[0]] ??= self::click(2, 15, ['campaign' => $campaign, 'reason' => ClickFilterVerdict::REPEAT_VISIT]);
                self::convert($clicks[$event[0]], $event[2], ['transaction_id' => $event[1]] + (isset($event[3]) ? ['reversal' => true] : []));
            }
            foreach ($expected as $show => $figures) {
                $found = self::groups($show);
                self::assertTheApiHasThem($found, $show);
                $figures = array_combine(['clicks', 'leads', 'income', 'cost'], array_map('floatval', $figures));
                foreach (['CAMPAIGN', ...array_keys(self::KEYS)] as $level) {
                    $sum = array_map(static fn (string $f): float => array_sum(array_column($found[$level] ?? [], $f)), array_combine(array_keys($figures), array_keys($figures)));
                    self::assertEqualsWithDelta($figures, $sum, 0.00001, "$level, show=$show, " . ($row ? 'its old row marked' : 'no row'));
                }
            }
        }
    }

    /** The old value is in the group it is in on a click with no rows, with the sale in its own. */
    public function testTheOldValueKeepsItsLabel(): void
    {
        self::oldClick(self::ACCUMULATE_CAMPAIGN, '20', true);
        $before = self::groups('real');
        foreach (self::KEYS as $level => $key) {
            self::assertEquals([$key => ['clicks' => 1.0, 'leads' => 1.0, 'income' => 20.0, 'cost' => 0.5]], $before[$level], $level);
        }
        self::convert(self::click(2, 15, ['campaign' => self::ACCUMULATE_CAMPAIGN, 'reason' => ClickFilterVerdict::REPEAT_VISIT]), '6', ['transaction_id' => 'a']);

        $after = self::groups('real');
        self::assertTheApiHasThem($after, 'real');
        $sale = ['TRANSACTIONS' => 't:' . strtoupper(bin2hex('a')), 'GOAL_SOURCE' => 's:postback', 'MATCH_METHOD' => 'm:click_id'];
        foreach (self::KEYS as $level => $key) {
            self::assertEquals([
                // The click's own figures are on its sale's row, once.
                $key => ['clicks' => 0.0, 'leads' => 0.0, 'income' => 20.0, 'cost' => 0.0],
                $sale[$level] => ['clicks' => 1.0, 'leads' => 1.0, 'income' => 6.0, 'cost' => 0.5],
            ], $after[$level], $level);
        }
    }

    /** A click in two groups, its older value's and its moved sale's, reached the goal once: in the group that counts it. */
    public function testAGoalReachedIsInTheOneGroupThatCountsTheClick(): void
    {
        self::oldClick(self::ACCUMULATE_CAMPAIGN, '20', true);
        $repeat = self::click(2, 15, ['campaign' => self::ACCUMULATE_CAMPAIGN, 'reason' => ClickFilterVerdict::REPEAT_VISIT]);
        self::convert($repeat, '6', ['transaction_id' => 'a']);
        self::reachGoal($repeat);
        $w = self::window();
        $answer = (new ReportsController(self::requireScratch(), self::USER))->breakdown(['breakdown' => 'transaction', 'goals' => (string) self::GOAL,
            'show' => 'real', 'time_from' => (string) $w['from'], 'time_to' => (string) $w['to']]);
        $found = [];
        foreach ($answer['data'] as $row) {
            $found[$row['id']] = [(int) $row['total_clicks'], (float) $row['total_income'], $row['goals'][0]['reached']];
        }
        self::assertEquals(['no_transaction_id' => [0, 20.0, 0], 'transaction:61' => [1, 6.0, 1]], $found);
    }

    /** @return iterable<string, array{string, string, float, array<string, array{int, float}>, array<string, array{int, float}>}> */
    public static function currencies(): iterable
    {
        // [the old value's currency, the moved sale's, the sale's income in dollars, its other currencies, the old value's]
        yield 'euros beside dollars' => ['EUR', 'USD', 6.0, [], ['EUR' => [1, 20.0]]];
        yield 'euros beside euros' => ['EUR', 'EUR', 0.0, ['EUR' => [1, 6.0]], ['EUR' => [1, 20.0]]];
        yield 'euros beside pounds' => ['EUR', 'GBP', 0.0, ['GBP' => [1, 6.0]], ['EUR' => [1, 20.0]]];
        yield 'dollars beside euros' => ['USD', 'EUR', 0.0, ['EUR' => [1, 6.0]], []];
        yield 'none recorded beside dollars' => ['', 'USD', 6.0, [], ['none' => [1, 20.0]]];
        yield 'none recorded beside euros' => ['', 'EUR', 0.0, ['EUR' => [1, 6.0]], ['none' => [1, 20.0]]];
    }

    /**
     * @dataProvider currencies
     * @param array<string, array{int, float}> $sale
     * @param array<string, array{int, float}> $value
     */
    public function testTheOldValueKeepsItsCurrency(string $old, string $moved, float $income, array $sale, array $value): void
    {
        self::oldClick(self::ACCUMULATE_CAMPAIGN, '20', true, $old);
        $conv = self::convert(self::click(2, 15, ['campaign' => self::ACCUMULATE_CAMPAIGN, 'reason' => ClickFilterVerdict::REPEAT_VISIT]), '6', ['transaction_id' => 'a']);
        self::q("UPDATE 202_conversion_logs SET currency = '$moved' WHERE conv_id = $conv");

        $found = self::groups('real');
        self::assertTheApiHasThem($found, 'real');
        $dollars = $value === [] ? 20.0 : 0.0;
        $whole = ['clicks' => 1.0, 'leads' => 1.0, 'income' => $income + $dollars, 'cost' => 0.5];
        foreach ([$sale, $value] as $others) {
            foreach ($others as $code => [$n, $amount]) {
                $whole[$code] = [($whole[$code][0] ?? 0) + $n, ($whole[$code][1] ?? 0.0) + $amount];
            }
        }
        self::assertEquals($whole, array_values($found['CAMPAIGN'])[0]);
        $label = ['TRANSACTIONS' => 't:61', 'GOAL_SOURCE' => 's:postback', 'MATCH_METHOD' => 'm:click_id'];
        foreach (self::KEYS as $level => $key) {
            self::assertEquals([
                $key => ['clicks' => 0.0, 'leads' => 0.0, 'income' => $dollars, 'cost' => 0.0] + $value,
                $label[$level] => ['clicks' => 1.0, 'leads' => 1.0, 'income' => $income, 'cost' => 0.5] + $sale,
            ], $found[$level], $level);
        }
    }

    /**
     * A click clicked again has a report row for each visit until it is
     * rolled up again. Every level counts both, but match method, which sums
     * the visits first and has the sales once; no level counts them oftener.
     */
    public function testAClickWithTwoReportRowsIsNotCountedForEachOfThemAgain(): void
    {
        $on = ['campaign' => self::ACCUMULATE_CAMPAIGN];
        self::convert(self::click(1, 0, $on), '4', ['transaction_id' => 'a']);
        self::convert(self::click(2, 15, $on + ['reason' => ClickFilterVerdict::REPEAT_VISIT]), '6', ['transaction_id' => 'b']);
        self::q('CREATE TEMPORARY TABLE rv_again AS SELECT * FROM 202_dataengine WHERE click_id = ' . (self::FIRST_CLICK + 1));
        self::q('UPDATE rv_again SET click_time = click_time + 3600');
        $columns = implode(', ', array_diff(array_column(self::$db->query('SHOW COLUMNS FROM 202_dataengine')->fetch_all(MYSQLI_ASSOC), 'Field'), ['id']));
        self::q("INSERT INTO 202_dataengine ($columns) SELECT $columns FROM rv_again");
        self::q('DROP TEMPORARY TABLE rv_again');
        foreach (['all' => [3, 14, 10], 'real' => [2, 20, 10]] as $show => [$leads, $income, $once]) {
            foreach (self::groups($show) as $level => $rows) {
                self::assertEquals([$leads, $level === 'MATCH_METHOD' ? $once : $income],
                    [array_sum(array_column($rows, 'leads')), array_sum(array_column($rows, 'income'))], "$level, show=$show");
            }
        }
    }

    /**
     * MySQL 8 otherwise starts from the ledger, where the expression that ties
     * a combined row uses no index: every row beside every click, minutes for
     * 60,000 clicks.
     */
    public function testTheLedgerIsReadFromTheClicksOn(): void
    {
        $on = ['campaign' => self::ACCUMULATE_CAMPAIGN];
        self::convert(self::click(1, 0, $on), '4', ['transaction_id' => 'a']);
        self::convert(self::click(2, 15, $on + ['reason' => ClickFilterVerdict::REPEAT_VISIT]), '6', ['transaction_id' => 'b']);
        $table = LedgerReportSql::partsTable('s.user_id = ' . self::USER, shown: ShowRows::forPage(self::$db, self::USER, 'real'));
        $orders = [];
        foreach (self::$db->query("EXPLAIN SELECT * FROM $table p")->fetch_all(MYSQLI_ASSOC) as $step) {
            $orders[$step['id']][] = $step['table'];
        }
        $orders = array_filter($orders, static fn (array $order): bool => in_array('lp', $order, true));
        self::assertCount(2, $orders);
        foreach ($orders as $order) {
            self::assertStringStartsWith('<derived', (string) $order[0], implode(', ', $order));
        }
    }

    /** Nor is there a row for one where the ledger holds everything. */
    public function testAClickWithNoOldValueHasNoRowForOne(): void
    {
        $on = ['campaign' => self::ACCUMULATE_CAMPAIGN];
        self::convert(self::click(1, 0, $on), '4', ['transaction_id' => 'a']);
        self::convert(self::click(2, 15, $on + ['reason' => ClickFilterVerdict::REPEAT_VISIT]), '6', ['transaction_id' => 'a2']);
        $groups = self::groups('real');
        foreach (['TRANSACTIONS' => 2, 'GOAL_SOURCE' => 1, 'MATCH_METHOD' => 1] as $level => $rows) {
            self::assertCount($rows, $groups[$level], $level);
            self::assertArrayNotHasKey(self::KEYS[$level], $groups[$level]);
        }
    }
}
