<?php

declare(strict_types=1);

namespace Tests\Click;

use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\Filter\ClickFilterVerdict;
use Prosper202\Conversion\Ledger\RevenueCurrencies;
use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\DataEngine\ShowRows;
use Tracking202\Report\RotatorBreakdown;

require_once dirname(__DIR__, 2) . '/202-config/static-endpoint-helpers.php';

/**
 * A repeat visit's sale in another currency than the account's (EUR here)
 * is in that currency wherever `show` counts it: in every report, whether the
 * campaign replaces or adds up a click's sales, and beside a value the real
 * click has from before the ledger.
 *
 * @group integration
 */
final class RepeatVisitCurrenciesIntegrationTest extends TestCase
{
    use RepeatVisitFixture;

    private const array REPEAT = ['reason' => ClickFilterVerdict::REPEAT_VISIT];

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
        self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = " . self::USER);
    }

    private static function sale(int $click, string $amount, string $currency): void
    {
        self::convert($click, $amount, ['currency' => $currency, 'transaction_id' => "t$click"]);
    }

    /** A real click that converted before the ledger: its value, and the row its conversion had. */
    private static function oldLead(int $n, int $minute, string $value, string $currency, int $campaign): int
    {
        $click = self::click($n, $minute, ['campaign' => $campaign, 'lead' => 1, 'payout' => $value]);
        self::row('202_conversion_logs', ['click_id' => $click, 'transaction_id' => "old$n", 'campaign_id' => $campaign,
            'click_payout' => $value, 'user_id' => self::USER, 'click_time' => self::$base + $minute * 60,
            'conv_time' => self::$base + $minute * 60 + 60, 'time_difference' => '', 'pixel_type' => 0, 'user_agent' => '',
            'source' => 'postback', 'payable' => 1, 'superseded_reason' => 'pre_ledger', 'dedupe_key' => "tx:old$n", 'currency' => $currency]);

        return $click;
    }

    /**
     * What a report over [$from, $to] says it earned: in euros, and by the
     * other currencies as [conversions, amount]. Every report says the same.
     *
     * @return array{0: float, 1: array<string, array{0: int, 1: float}>}
     */
    private static function earned(string $show, ?int $from = null, ?int $to = null): array
    {
        $w = self::window();
        [$from, $to] = [$from ?? $w['from'], $to ?? $w['to']];
        $params = ['time_from' => (string) $from, 'time_to' => (string) $to, 'show' => $show];
        $said = static function (array $figures, array $others): array {
            $by = [];
            foreach ($others as $o) {
                $by[$o['currency'] ?? 'none'] = [(int) $o['conversions'], (float) $o['amount']];
            }

            return [(float) $figures['total_income'], $by];
        };
        $reports = new ReportsController(self::requireScratch(), self::USER);
        $summary = $reports->summary($params);
        $earned = $said($summary['data'], $summary['other_currencies']);

        foreach (['campaign', 'keyword'] as $by) {
            $answer = $reports->breakdown($params + ['breakdown' => $by]);
            self::assertSame($earned[1], $said(['total_income' => 0], $answer['other_currencies'])[1], "show=$show beside the $by breakdown");
        }
        $groups = $reports->groups($params + ['by' => 'campaign']);
        self::assertSame($earned, $said($groups['totals'], $groups['totals']['other_currencies'] ?? []), "show=$show in the groups");
        $figures = $reports->campaignFigures($params);
        self::assertSame($earned[1], $said(['total_income' => 0], $figures['answer']['other_currencies'])[1], "show=$show on the campaigns page");

        $page = (new RotatorBreakdown(self::requireScratch()))->rotators(self::USER, $from, $to, $show)[0]['totals'];
        self::assertSame($earned, $said(['total_income' => $page['income']], ClickCurrencies::others($page['others'])), "show=$show on the rotator page");

        $flag = $show === 'all' ? [] : ['de.click_filtered = ' . ($show === 'filtered' ? 1 : 0)];
        $shown = ShowRows::of(self::conn(), self::USER, [$show]);
        self::assertSame($earned[1], $said(['total_income' => 0], RevenueCurrencies::othersOfReportRows(
            self::conn(),
            self::USER,
            'EUR',
            ['de.user_id = ?', 'de.click_time >= ?', 'de.click_time <= ?', ...$flag],
            [self::USER, $from, $to],
            'iii',
            $shown
        ))[1], "show=$show in the notice");

        return $earned;
    }

    /** What the levels that split a click by its conversions add up to, by their transaction. */
    private static function byTransaction(string $show): array
    {
        $w = self::window();
        $rows = (new ReportsController(self::requireScratch(), self::USER))
            ->groups(['time_from' => (string) $w['from'], 'time_to' => (string) $w['to'], 'show' => $show, 'by' => 'transaction'])['data'];
        $out = [];
        foreach ($rows as $row) {
            if ($row['total_leads'] > 0 || $row['total_income'] != 0 || ($row['other_currencies'] ?? []) !== []) {
                $out[$row['name'] ?? 'none'] = [(float) $row['total_income'], array_map(
                    static fn (array $o): string => $o['conversions'] . ' ' . $o['currency'] . ' ' . (float) $o['amount'],
                    $row['other_currencies'] ?? []
                )];
            }
        }
        ksort($out);

        return $out;
    }

    /** @return iterable<string, array{int, array<string, array{0: float, 1: array<string, array{0: int, 1: float}>}>}> */
    public static function campaigns(): iterable
    {
        $all = [5.0, ['USD' => [1, 10.0]]];
        yield 'the latest sale replaces the others' => [self::CAMPAIGN, ['all' => $all, 'real' => [0.0, ['USD' => [1, 10.0]]], 'filtered' => [0.0, []]]];
        yield 'sales add up' => [self::ACCUMULATE_CAMPAIGN, ['all' => $all, 'real' => $all, 'filtered' => [0.0, []]]];
    }

    /**
     * @dataProvider campaigns
     * @param array<string, array{0: float, 1: array<string, array{0: int, 1: float}>}> $expected
     */
    public function testTheMovedSaleKeepsItsCurrency(int $campaign, array $expected): void
    {
        $real = self::click(1, 0, ['campaign' => $campaign]);
        $repeat = self::click(2, 15, self::REPEAT + ['campaign' => $campaign]);
        self::sale($real, '5', 'EUR');
        self::sale($repeat, '10', 'USD');

        foreach ($expected as $show => $earned) {
            self::assertSame($earned, self::earned($show), "show=$show");
        }
        $own = $campaign === self::CAMPAIGN ? [] : ["t$real" => [5.0, []]];
        self::assertSame($own + ["t$repeat" => [0.0, ['1 USD 10']]], self::byTransaction('real'));
    }

    /**
     * The report pages' euros are the API's, Group Overview's ledger levels
     * too (RepeatVisitReportPagesIntegrationTest's runner).
     *
     * @dataProvider campaigns
     * @param array<string, array{0: float, 1: array<string, array{0: int, 1: float}>}> $expected
     */
    public function testThePagesHaveNoDollarsInTheirEuros(int $campaign, array $expected): void
    {
        self::sale(self::click(1, 0, ['campaign' => $campaign]), '5', 'EUR');
        self::sale(self::click(2, 15, self::REPEAT + ['campaign' => $campaign]), '10', 'USD');
        $w = self::window();
        foreach ($expected as $show => [$euros]) {
            exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, __DIR__ . '/fixtures/repeat-visit-pages-runner.php',
                (string) self::USER, $show, (string) $w['from'], (string) $w['to']])), $out, $code);
            $pages = json_decode((string) array_pop($out), true);
            self::assertSame([0, 13], [$code, is_array($pages) ? count($pages) : null], implode("\n", $out));
            unset($pages['visitors']);
            self::assertSame(array_fill_keys(array_keys($pages), $euros), array_map(static fn (array $p): float => (float) $p['income'], $pages), "show=$show");
        }
    }

    /**
     * @dataProvider campaigns
     */
    public function testAsDoesOneMovedToAClickThatSoldNothing(int $campaign): void
    {
        self::click(1, 0, ['campaign' => $campaign]);
        self::sale(self::click(2, 15, self::REPEAT + ['campaign' => $campaign]), '10', 'USD');

        foreach (['all' => [0.0, ['USD' => [1, 10.0]]], 'real' => [0.0, ['USD' => [1, 10.0]]], 'filtered' => [0.0, []]] as $show => $earned) {
            self::assertSame($earned, self::earned($show), "show=$show");
        }
    }

    public function testOneWithNoRealClickIsInDollarsWhereItHappened(): void
    {
        self::sale(self::click(1, 0, self::REPEAT), '10', 'USD');

        foreach (['all' => [0.0, ['USD' => [1, 10.0]]], 'real' => [0.0, ['USD' => [1, 10.0]]], 'filtered' => [0.0, []]] as $show => $earned) {
            self::assertSame($earned, self::earned($show), "show=$show");
        }
    }

    /** The window is by the click a sale counts on. */
    public function testTheSaleIsInTheWindowOfTheRealClick(): void
    {
        self::click(1, 0);
        self::sale(self::click(2, 120, self::REPEAT), '10', 'USD');
        $between = self::$base + 3600;

        self::assertSame([0.0, ['USD' => [1, 10.0]]], self::earned('real', to: $between), 'the real click is in, the repeat visit is not');
        self::assertSame([0.0, []], self::earned('real', from: $between), 'the repeat visit is in, and counts on a click before it');
        self::assertSame([0.0, []], self::earned('all', to: $between));
        self::assertSame([0.0, ['USD' => [1, 10.0]]], self::earned('all', from: $between));
    }

    /** The real click was clicked again after the sale was worked out, so it is in the later window. */
    public function testAndOfItsLatestVisit(): void
    {
        $real = self::click(1, 0);
        self::sale(self::click(2, 15, self::REPEAT), '10', 'USD');
        $later = self::$base + 5 * 3600;
        self::q("UPDATE 202_click_latest_visits SET click_time = $later WHERE click_id = $real");
        self::q("UPDATE 202_dataengine SET click_time = $later WHERE click_id = $real");
        $w = self::window();
        $answer = (new ReportsController(self::requireScratch(), self::USER))
            ->summary(['time_from' => (string) ($later - 60), 'time_to' => (string) $w['to'], 'show' => 'real']);

        self::assertSame([0.0, 10.0], [$answer['data']['total_income'], $answer['other_currencies'][0]['amount'] ?? null]);
    }

    /** @return iterable<string, array{int, string, string, string, array{0: float, 1: array<string, array{0: int, 1: float}>}}> */
    public static function oldValues(): iterable
    {
        yield 'euros, and dollars added' => [self::ACCUMULATE_CAMPAIGN, 'EUR', '10', 'USD', [50.0, ['USD' => [1, 10.0]]]];
        yield 'euros, replaced by dollars' => [self::CAMPAIGN, 'EUR', '10', 'USD', [0.0, ['USD' => [1, 10.0]]]];
        yield 'dollars, and euros added' => [self::ACCUMULATE_CAMPAIGN, 'USD', '3', 'EUR', [3.0, ['USD' => [1, 50.0]]]];
        yield 'dollars, replaced by euros' => [self::CAMPAIGN, 'USD', '3', 'EUR', [3.0, []]];
        yield 'dollars, and dollars added' => [self::ACCUMULATE_CAMPAIGN, 'USD', '10', 'USD', [0.0, ['USD' => [2, 60.0]]]];
        yield 'dollars, and pounds added' => [self::ACCUMULATE_CAMPAIGN, 'USD', '7', 'GBP', [0.0, ['GBP' => [1, 7.0], 'USD' => [1, 50.0]]]];
    }

    /**
     * The real click's value is from before the ledger, 50 in $currency, and
     * no ledger row says it: it stays in that beside the sale moved to it.
     *
     * @dataProvider oldValues
     * @param array{0: float, 1: array<string, array{0: int, 1: float}>} $real
     */
    public function testAValueFromBeforeTheLedgerIsNoPartOfTheMovedSale(int $campaign, string $currency, string $amount, string $sold, array $real): void
    {
        self::oldLead(1, 0, '50', $currency, $campaign);
        self::assertSame($currency === 'EUR' ? [50.0, []] : [0.0, ['USD' => [1, 50.0]]], self::earned('real'), 'before the repeat visit');
        self::sale(self::click(2, 15, self::REPEAT + ['campaign' => $campaign]), $amount, $sold);

        self::assertSame($real, self::earned('real'));
        self::assertSame([0.0, []], self::earned('filtered'));
    }

    public function testARefundOfTheMovedSaleIsInItsCurrency(): void
    {
        self::sale(self::click(1, 0, ['campaign' => self::ACCUMULATE_CAMPAIGN]), '5', 'EUR');
        $repeat = self::click(2, 15, self::REPEAT + ['campaign' => self::ACCUMULATE_CAMPAIGN]);
        self::sale($repeat, '10', 'USD');
        self::convert($repeat, '4', ['currency' => 'USD', 'transaction_id' => "t$repeat", 'reversal' => true, 'reversal_ref' => 'r1']);

        self::assertSame([5.0, ['USD' => [1, 6.0]]], self::earned('real'));
        $w = self::window();
        $summary = (new ReportsController(self::requireScratch(), self::USER))
            ->summary(['time_from' => (string) $w['from'], 'time_to' => (string) $w['to'], 'show' => 'real'])['data'];
        self::assertSame([1, 0.0, [['currency' => 'USD', 'amount' => 4.0]]],
            [$summary['total_refunds'], $summary['total_refund_amount'], $summary['other_refund_amounts']]);
    }

    /** As CarriedCurrenciesIntegrationTest asks of a report of every click: MariaDB builds a UNION once. */
    public function testNoTableOfTheSplitIsFilledForEveryClick(): void
    {
        self::oldLead(1, 0, '50', 'USD', self::ACCUMULATE_CAMPAIGN);
        self::sale(self::click(2, 15, self::REPEAT + ['campaign' => self::ACCUMULATE_CAMPAIGN]), '10', 'GBP');
        $w = self::window();
        foreach (['real', 'filtered'] as $show) {
            $shown = ShowRows::of(self::conn(), self::USER, [$show]);
            self::assertFalse($shown->isPlain());
            foreach ([[null, null], [$w['from'], $w['to']]] as [$from, $to]) {
                $split = ClickCurrencies::forReport(self::conn(), self::USER, 'EUR', $from, $to, shown: $shown);
                self::assertNotNull($split);
                $tables = [$split->join];
                for ($i = 0; $i < count($tables); $i++) {
                    preg_match_all('/(?:FROM|JOIN) (\((?:[^()]++|(?1))*\))/', $tables[$i], $inner);
                    foreach ($inner[1] as $table) {
                        $tables[] = $table = substr($table, 1, -1);
                        self::assertMatchesRegularExpression('/ UNION /', (string) preg_replace('/(\((?:[^()]++|(?1))*\))/', '', $table), "$show: $table");
                    }
                }
                self::assertGreaterThanOrEqual(3, count($tables));
            }
        }
    }
}
