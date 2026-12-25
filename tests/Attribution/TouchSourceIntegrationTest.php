<?php

declare(strict_types=1);

namespace Tests\Attribution;

use Api\V3\Controllers\AttributionController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionReports;
use Prosper202\Attribution\ModelType;
use Prosper202\Attribution\TouchSource;
use Tests\Attribution\Support\AttributionDatabase;

/**
 * Attribution narrowed to one traffic source or account (DJ8R), and the
 * conversions whose journey it touched (5Z9D).
 *
 * @group integration
 */
final class TouchSourceIntegrationTest extends TestCase
{
    use AttributionDatabase;

    private AttributionController $api;
    private int $now;

    /**
     * Source 1 has accounts 11 and 12, source 2 has 21; all carry c1 value 5
     * ("video"). Sale A ($12): clicks on 11, 21, then 21 again. Sale B ($3):
     * one click on 12. Account 99 is user 2's, and a click of user 1's names it.
     *
     * @return array{0: int, 1: int}
     */
    private function scenario(): array
    {
        $this->now = time();
        foreach (['202_ppc_networks', '202_clicks_tracking', '202_tracking_c1'] as $t) {
            self::$db->query("TRUNCATE TABLE $t");
        }
        foreach ([[1, 1], [2, 1], [9, 2]] as [$id, $user]) {
            self::fixture("INSERT INTO 202_ppc_networks SET ppc_network_id=$id, user_id=$user, ppc_network_name='Net $id', ppc_network_time=1, ppc_network_deleted=0");
        }
        foreach ([[11, 1, 1], [12, 1, 1], [21, 2, 1], [99, 1, 2]] as [$id, $network, $user]) {
            self::fixture("INSERT INTO 202_ppc_accounts SET ppc_account_id=$id, ppc_network_id=$network, user_id=$user, ppc_account_name='Account $id', ppc_account_time=1, ppc_account_deleted=0");
        }
        self::fixture("INSERT INTO 202_tracking_c1 SET c1_id=5, c1='video'");
        $this->campaign(1);
        foreach ([[1, 11, 3 * 86400, '0.50'], [2, 21, 2 * 86400, '0.25'], [3, 21, 3600, '0.25'], [4, 12, 1800, '0.10'], [5, 99, 900, '0.70']] as [$id, $account, $ago, $cpc]) {
            $this->click($id, 1, $this->now - $ago, $cpc, $account);
            self::fixture("INSERT INTO 202_clicks_tracking SET click_id=$id, c1_id=5, c2_id=0, c3_id=0, c4_id=0");
            $this->visit($id, $this->now - $ago, self::cookie($id <= 3 ? 'p' : "s$id"));
        }
        $a = $this->convert(3, '12.00', 'A', $this->now - 3000);
        $b = $this->convert(4, '3.00', 'B', $this->now - 1000);
        $this->work();
        $this->api = new AttributionController(self::$db, 1);

        return [$a, $b];
    }

    /** @param array<string, string> $params */
    private function c1(array $params): array
    {
        $out = $this->api->breakdown(['group_by' => 'c1'] + $params);
        self::assertCount(1, $out['data']);

        return $out['data'][0] + ['totals' => $out['totals']];
    }

    public function testASourceNarrowsASharedC1ValueToItsOwnClicks(): void
    {
        $this->scenario();
        $first = (string) $this->addModel('First', ModelType::FIRST_TOUCH);
        $this->work();

        $all = $this->c1(['compare_model_id' => $first]);
        self::assertSame([5, '1.80000', '15.00000', 'video'], [$all['clicks'], $all['cost'], $all['attributed_revenue'], $all['name']]);

        $one = $this->c1(['compare_model_id' => $first, 'ppc_network_id' => '1']);
        self::assertSame([2, '0.60000'], [$one['clicks'], $one['cost']], 'the clicks of accounts 11 and 12');
        self::assertSame('3.00000', $one['attributed_revenue'], 'last touch: only sale B');
        self::assertSame('15.00000', $one['compare_attributed_revenue'], 'first touch: both sales');
        self::assertSame(1, $one['assisted_conversions'], 'click 1 assisted sale A');
        self::assertSame(['3.00000', '15.00000', 1], [$one['totals']['attributed_revenue'], $one['totals']['compare_attributed_revenue'], $one['totals']['conversions']]);

        $two = $this->c1(['compare_model_id' => $first, 'ppc_network_id' => '2']);
        self::assertSame([2, '0.50000', '12.00000', '0.00000'], [$two['clicks'], $two['cost'], $two['attributed_revenue'], $two['compare_attributed_revenue']]);
        self::assertSame(1, $two['assisted_conversions'], 'click 2 assisted sale A');

        $account = $this->c1(['ppc_account_id' => '12']);
        self::assertSame([1, '0.10000', '3.00000'], [$account['clicks'], $account['cost'], $account['attributed_revenue']]);
        self::assertSame([], $this->api->breakdown(['ppc_account_id' => '12', 'ppc_network_id' => '2'])['data'], 'an account of another source');
        $meta = $this->api->breakdown(['ppc_network_id' => '1'])['meta'];
        self::assertSame([1, null], [$meta['ppc_network_id'], $meta['ppc_account_id']]);
    }

    /** Two sales of source 2 in euros beside its dollars: each its own figure, narrowed the same in every reading. */
    public function testANarrowedReportKeepsEachCurrencyApart(): void
    {
        $this->scenario();
        foreach ([[8, 21, '20.00'], [9, 11, '40.00']] as [$id, $account, $payout]) {
            $this->click($id, 1, $this->now - 800, '0.20', $account);
            self::fixture("INSERT INTO 202_clicks_tracking SET click_id=$id, c1_id=5, c2_id=0, c3_id=0, c4_id=0");
            $this->visit($id, $this->now - 800, self::cookie("euro$id"));
            $this->ledger->record(1, ['click_id' => $id, 'source' => 'postback', 'transaction_id' => "E$id", 'payout' => $payout,
                'currency' => 'EUR', 'conv_time' => $this->now - 500], \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID);
        }
        $this->work();

        $euros = [['currency' => 'EUR', 'attributed_conversions' => '1.00000000', 'attributed_revenue' => '20.00000']];
        foreach (['conversion', 'click'] as $cohort) {
            $row = $this->c1(['ppc_network_id' => '2', 'cohort' => $cohort]);
            self::assertSame(['12.00000', 'USD', $euros], [$row['attributed_revenue'], $row['currency'], $row['other_currencies']], $cohort);
            self::assertNull($row['roi'], 'part of what it earned is in another currency');
            self::assertSame(['12.00000', $euros, 2], [$row['totals']['attributed_revenue'], $row['totals']['other_currencies'], $row['totals']['conversions']], $cohort);
        }
        $account = $this->c1(['ppc_account_id' => '12']);
        self::assertSame('3.00000', $account['attributed_revenue']);
        self::assertArrayNotHasKey('other_currencies', $account, 'the euros are another account\'s');

        $sales = array_column($this->api->listJourneys(['ppc_network_id' => '2'])['data'], 'currency', 'amount');
        self::assertSame(['20.00000' => 'EUR', '12.00000' => 'USD'], $sales);
    }

    public function testTheClickCohortIsNarrowedToo(): void
    {
        $this->scenario();
        $row = $this->c1(['cohort' => 'click', 'ppc_network_id' => '2']);
        self::assertSame([2, '12.00000', 1], [$row['clicks'], $row['attributed_revenue'], $row['assisted_conversions']]);
        self::assertSame('12.00000', $row['totals']['attributed_revenue']);
    }

    public function testANarrowedReportIsNeverReadFromTheRollup(): void
    {
        $this->scenario();
        $past = $this->now - 86400 * 10;
        $this->click(6, 1, $past, '1.00', 21);
        $this->visit(6, $past, self::cookie('old'));
        $this->convert(6, '7.00', 'C', $past + 60);
        $this->click(7, 1, $past, '1.00', 11);
        $this->visit(7, $past, self::cookie('older'));
        $this->convert(7, '9.00', 'D', $past + 60);
        $this->work();
        for ($i = 0; $i < 50; $i++) {
            (new \Prosper202\Attribution\AttributionRollup($this->conn))->run(20);
        }
        $reports = new AttributionReports($this->conn);
        $model = $this->defaultModelId();
        $reports->breakdown(1, $model, null, $model, 'campaign', $past - 86400, $this->now, 100);
        self::assertGreaterThan(0, $reports->lastServedHours(), 'the unfiltered report reads the rollup here');

        $served = $reports->breakdown(1, $model, null, $model, 'campaign', $past - 86400, $this->now, 100, 0, AttributionReports::COHORT_CONVERSION, null, null, new TouchSource(2));
        $full = (new AttributionReports($this->conn, false))->breakdown(1, $model, null, $model, 'campaign', $past - 86400, $this->now, 100, 0, AttributionReports::COHORT_CONVERSION, null, null, new TouchSource(2));
        self::assertSame(0, $reports->lastServedHours());
        self::assertSame($full, $served);
        self::assertSame('19.00000', $served['totals']['attributed_revenue'], 'sales A and C, not B or D');
    }

    public function testTheJourneysASourceTouchedNewestFirst(): void
    {
        [$a, $b] = $this->scenario();
        $list = fn (array $p): array => $this->api->listJourneys($p);
        self::assertSame([$b, $a], array_column($list([])['data'], 'conv_id'));
        self::assertArrayNotHasKey('source_touches', $list([])['data'][0]);

        $first = $list(['ppc_account_id' => '11'])['data'];
        self::assertSame([$a], array_column($first, 'conv_id'), 'touched, though another source converted it');
        self::assertSame([3, 1, false], [$first[0]['touches'], $first[0]['source_touches'], $first[0]['source_converted']]);
        self::assertSame(['12.00000', 1, 'Campaign 1'], [$first[0]['amount'], $first[0]['campaign_id'], $first[0]['campaign_name']]);

        $closer = $list(['ppc_network_id' => '2'])['data'];
        self::assertSame([[$a, 2, true]], array_map(static fn (array $r): array => [$r['conv_id'], $r['source_touches'], $r['source_converted']], $closer));

        $page = $list(['ppc_network_id' => '1', 'limit' => '1']);
        self::assertSame([[$b], true], [array_column($page['data'], 'conv_id'), $page['truncated']]);
        $next = $list(['ppc_network_id' => '1', 'limit' => '1', 'offset' => '1']);
        self::assertSame([[$a], false], [array_column($next['data'], 'conv_id'), $next['truncated']]);
        self::assertSame([], $list(['ppc_account_id' => '11', 'time_from' => (string) ($this->now - 2000)])['data'], 'the range is the sale\'s time');
    }

    public function testAnotherAccountsSourceAndSalesAreNotReadable(): void
    {
        $this->scenario();
        foreach ([['ppc_account_id' => '99'], ['ppc_network_id' => '9'], ['ppc_account_id' => '404'], ['ppc_account_id' => 'x'], ['ppc_network_id' => '0'], ['ppc_network_id' => ['1']]] as $params) {
            foreach (['breakdown', 'listJourneys'] as $method) {
                try {
                    $this->api->$method($params);
                    self::fail("$method accepted " . json_encode($params));
                } catch (ValidationException $e) {
                    self::assertArrayHasKey((string) array_key_first($params), $e->toArray()['field_errors'] ?? [], $method);
                }
            }
        }
        // User 1's click on user 2's account is not in the source, whoever asks.
        $reports = new AttributionReports($this->conn);
        self::assertSame([], $reports->breakdown(1, null, null, $this->defaultModelId(), 'c1', 0, $this->now, 100, 0, 'conversion', null, null, new TouchSource(null, 99))['rows']);
        self::assertSame([], $reports->journeysTouchedBy(2, null, 0, $this->now, 100));
        self::assertSame([], $reports->journeysTouchedBy(2, new TouchSource(1), 0, $this->now, 100));
        $this->expectException(ValidationException::class);
        $this->api->listJourneys(['touched_by' => 'ppc_account:11']);
    }

    public function testAnExportTakesDatesInTheAccountsZone(): void
    {
        $this->scenario();
        self::fixture("UPDATE 202_users SET user_timezone='America/New_York' WHERE user_id=1");
        $out = $this->api->createExport(['time_from' => '2026-07-01', 'time_to' => '2026-07-31'])['data'];
        self::assertSame([gmmktime(4, 0, 0, 7, 1, 2026), gmmktime(4, 0, 0, 8, 1, 2026) - 1], [$out['time_from'], $out['time_to']]);
        $out = $this->api->createExport(['time_from' => 1780000000, 'time_to' => '2026-10-01T09:30:00Z'])['data'];
        self::assertSame([1780000000, gmmktime(9, 30, 0, 10, 1, 2026)], [$out['time_from'], $out['time_to']]);
        foreach (['1780000000', '2026-02-30', '2026-10-01 09:30', '', 1.5, true, null] as $bad) {
            try {
                $this->api->createExport(['time_from' => $bad]);
                self::fail('accepted ' . json_encode($bad));
            } catch (ValidationException) {
                self::assertTrue(true);
            }
        }
    }
}
