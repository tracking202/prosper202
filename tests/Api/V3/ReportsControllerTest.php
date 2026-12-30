<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\ReportDimension;
use Api\V3\Support\HourByDayAnswer;
use Tests\TestCase;
use Tests\Support\BeginsASnapshot;

/**
 * ReportsController against a mocked mysqli. These tests lived in
 * ControllerTest.php, where PHPUnit runs only the class named after the file,
 * so they never ran.
 */
final class ReportsControllerTest extends TestCase
{
    public function testDaypartReturnsTwentyFourRowsWithMetricsAndTimezone(): void
    {
        $db = $this->createMysqliMock([
            'SELECT user_timezone FROM 202_users' => ['user_timezone' => 'America/New_York'],
            'GROUP BY hour_of_day' => [
                [
                    'hour_of_day' => 3,
                    'total_clicks' => 10,
                    'total_click_throughs' => 8,
                    'total_leads' => 2,
                    'total_income' => 20.5,
                    'total_cost' => 7.5,
                    'total_net' => 13.0,
                    'epc' => 2.05,
                    'avg_cpc' => 0.75,
                    'conv_rate' => 25,
                    'roi' => 173.33,
                    'cpa' => 3.75,
                ],
            ],
        ]);

        $controller = new ReportsController($db, 1, self::noLedger());
        $result = $controller->daypart([]);

        $this->assertSame('America/New_York', $result['timezone']);
        $this->assertCount(24, $result['data']);
        $this->assertSame(0, $result['data'][0]['hour_of_day']);
        $this->assertSame(23, $result['data'][23]['hour_of_day']);

        $row = $result['data'][3];
        foreach (['total_clicks', 'total_click_throughs', 'total_leads', 'total_income', 'total_cost', 'total_net', 'epc', 'avg_cpc', 'conv_rate', 'roi', 'cpa'] as $field) {
            $this->assertArrayHasKey($field, $row);
        }
    }

    public function testDaypartZeroFillsMissingHours(): void
    {
        $db = $this->createMysqliMock([
            'SELECT user_timezone FROM 202_users' => ['user_timezone' => 'UTC'],
            'GROUP BY hour_of_day' => [
                [
                    'hour_of_day' => 10,
                    'total_clicks' => 5,
                    'total_click_throughs' => 4,
                    'total_leads' => 1,
                    'total_income' => 8,
                    'total_cost' => 3,
                    'total_net' => 5,
                    'epc' => 1.6,
                    'avg_cpc' => 0.6,
                    'conv_rate' => 25,
                    'roi' => 166.67,
                    'cpa' => 3,
                ],
            ],
        ]);

        $controller = new ReportsController($db, 1, self::noLedger());
        $result = $controller->daypart([]);

        $this->assertCount(24, $result['data']);
        $this->assertSame(0, $result['data'][9]['total_clicks']);
        $this->assertSame(5, $result['data'][10]['total_clicks']);
        $this->assertSame(0, $result['data'][11]['total_clicks']);
    }

    public function testDaypartSortsByMetricDescendingWithHourTieBreaker(): void
    {
        $db = $this->createMysqliMock([
            'SELECT user_timezone FROM 202_users' => ['user_timezone' => 'UTC'],
            'GROUP BY hour_of_day' => [
                ['hour_of_day' => 2, 'total_clicks' => 1, 'total_click_throughs' => 1, 'total_leads' => 1, 'total_income' => 4, 'total_cost' => 2, 'total_net' => 2, 'epc' => 4, 'avg_cpc' => 2, 'conv_rate' => 100, 'roi' => 100, 'cpa' => 2],
                ['hour_of_day' => 1, 'total_clicks' => 1, 'total_click_throughs' => 1, 'total_leads' => 1, 'total_income' => 4, 'total_cost' => 2, 'total_net' => 2, 'epc' => 4, 'avg_cpc' => 2, 'conv_rate' => 100, 'roi' => 100, 'cpa' => 2],
                ['hour_of_day' => 3, 'total_clicks' => 1, 'total_click_throughs' => 1, 'total_leads' => 1, 'total_income' => 3, 'total_cost' => 2, 'total_net' => 1, 'epc' => 3, 'avg_cpc' => 2, 'conv_rate' => 100, 'roi' => 50, 'cpa' => 2],
            ],
        ]);

        $controller = new ReportsController($db, 1, self::noLedger());
        $result = $controller->daypart(['sort' => 'roi', 'sort_dir' => 'DESC']);

        $this->assertSame(1, $result['data'][0]['hour_of_day']);
        $this->assertSame(2, $result['data'][1]['hour_of_day']);
        $this->assertSame(3, $result['data'][2]['hour_of_day']);
    }

    public function testDaypartInvalidSortThrowsValidationException(): void
    {
        $db = $this->createMysqliMock();
        $controller = new ReportsController($db, 1, self::noLedger());

        $this->expectException(ValidationException::class);
        $controller->daypart(['sort' => 'bad_field']);
    }

    public function testDaypartInvalidTimezoneFallsBackToUtc(): void
    {
        $db = $this->createMysqliMock([
            'SELECT user_timezone FROM 202_users' => ['user_timezone' => 'Invalid/Timezone'],
            'GROUP BY hour_of_day' => [],
        ]);

        $controller = new ReportsController($db, 1, self::noLedger());
        $result = $controller->daypart([]);

        $this->assertSame('UTC', $result['timezone']);
    }

    public function testTimeseriesInvalidIntervalThrowsValidationException(): void
    {
        $db = $this->createMysqliMock();
        $controller = new ReportsController($db, 1, self::noLedger());

        $this->expectException(ValidationException::class);
        $controller->timeseries(['interval' => 'bad']);
    }

    public function testTimeseriesIncludesComputedMetrics(): void
    {
        $db = $this->createMysqliMock([
            'GROUP BY period' => [
                [
                    'period' => '2026-02-15',
                    'total_clicks' => 100,
                    'total_click_throughs' => 80,
                    'total_leads' => 10,
                    'total_income' => 250,
                    'total_cost' => 100,
                    'total_net' => 150,
                    'epc' => 2.5,
                    'avg_cpc' => 1.0,
                    'conv_rate' => 12.5,
                    'roi' => 150,
                    'cpa' => 10,
                ],
            ],
        ]);

        $controller = new ReportsController($db, 1, self::noLedger());
        $result = $controller->timeseries(['interval' => 'day']);

        $this->assertCount(1, $result['data']);
        foreach (['total_click_throughs', 'epc', 'avg_cpc', 'conv_rate', 'roi', 'cpa'] as $field) {
            $this->assertArrayHasKey($field, $result['data'][0]);
        }
    }

    // ─── breakdown paging ───────────────────────────────────────────

    /**
     * @return iterable<string, array{string}>
     */
    public static function breakdownDimensions(): iterable
    {
        foreach (ReportsController::breakdownDimensions() as $dimension) {
            yield $dimension => [$dimension];
        }
    }

    /**
     * Rows tied on the sort column (many campaigns with 0 clicks) have no
     * defined order, so LIMIT/OFFSET pages could skip some and repeat others.
     * The dimension's id must break the tie: the one the answer's rows are
     * grouped on, or the clicks' own, which the clicks are added up by and
     * the dimension is joined on.
     *
     * @dataProvider breakdownDimensions
     */
    public function testBreakdownBreaksSortTiesByIdForStablePaging(string $dimension): void
    {
        $sorts = [[[], 'total_clicks DESC'], [['sort' => 'roi', 'sort_dir' => 'asc'], 'roi ASC']];
        foreach ($sorts as [$sortParams, $expectedSort]) {
            $prepared = [];
            $db = $this->recordingDb([], $prepared);

            $params = ['breakdown' => $dimension, 'limit' => 500, 'offset' => 500] + $sortParams;
            (new ReportsController($db, 1, self::noLedger()))->breakdown($params);

            $sql = $this->onlyStatementContaining($prepared, 'LIMIT ? OFFSET ?');
            self::assertSame(1, preg_match('/^SELECT\s+(?:STRAIGHT_JOIN\s+)?(\S.*?) as id,/s', $sql, $id), $sql);
            $byName = isset(ReportDimension::CONVERSIONS[$dimension]);
            self::assertSame(
                1,
                preg_match(
                    '/ORDER BY ' . preg_quote($expectedSort, '/') . ', ((?:ref|de)\.\w+|id) ASC\s+LIMIT \? OFFSET \?$/',
                    $sql,
                    $tie
                ),
                "breakdown=$dimension must order by the sort column, then its id"
            );
            if ($byName) {
                // By its name: MariaDB refuses the CASE written again, under ONLY_FULL_GROUP_BY.
                self::assertSame('id', $tie[1]);
                self::assertStringStartsWith('CASE WHEN lcp.conv_id IS NULL', $id[1]);
                self::assertMatchesRegularExpression('/GROUP BY id\s+ORDER BY /', $sql);
                continue;
            }
            self::assertMatchesRegularExpression('/^ref\.\w+$/D', $id[1]);
            if ($tie[1] === $id[1]) {
                self::assertStringContainsString("GROUP BY {$id[1]},", $sql, 'the tie-breaker must be the grouped id');
                continue;
            }
            self::assertStringContainsString("GROUP BY de.user_id, {$tie[1]}) de", $sql, 'clicks are added up by it');
            self::assertStringContainsString(" ON {$tie[1]} = {$id[1]}", $sql, 'and it is the dimension\'s id');
        }
    }

    /** As the breakdown: a level of conversions is grouped by its name, every other by its columns. */
    public function testGroupsNamesTheLevelsOfConversionsItGroupsBy(): void
    {
        $prepared = [];
        (new ReportsController($this->recordingDb([], $prepared), 1, self::noLedger()))
            ->groups(['by' => 'campaign,goal,match_method,transaction']);
        self::assertMatchesRegularExpression(
            '/GROUP BY ref0\.aff_campaign_id, ref0\.aff_campaign_name, l1_id, l2_id, l3_id\s+LIMIT \?/',
            $this->onlyStatementContaining($prepared, 'AS l3_id')
        );
    }

    // ─── timeseries truncation ──────────────────────────────────────

    public function testTimeseriesFlagsTruncationWhenMoreBucketsExistThanTheCap(): void
    {
        $prepared = [];
        $db = $this->recordingDb($this->periodRows(2001), $prepared);

        $result = (new ReportsController($db, 1, self::noLedger()))->timeseries(['interval' => 'hour']);

        self::assertStringContainsString('LIMIT 2001', $this->onlyStatementContaining($prepared, 'GROUP BY period'));
        self::assertCount(2000, $result['data']);
        self::assertTrue($result['truncated']);
        self::assertSame(2000, $result['limit']);
        self::assertSame('hour', $result['interval']);
        // Oldest first: the cut drops the newest bucket, never an earlier one.
        self::assertSame('p0000', $result['data'][0]['period']);
        self::assertSame('p1999', $result['data'][1999]['period']);
        self::assertSame(['data', 'interval', 'timezone', 'truncated', 'limit', 'currency', 'other_currencies'], array_keys($result));
    }

    public function testTimeseriesReadsOnlyOneRowPastTheCap(): void
    {
        $prepared = [];
        $db = $this->recordingDb($this->periodRows(5000), $prepared);

        $result = (new ReportsController($db, 1, self::noLedger()))->timeseries(['interval' => 'day']);

        self::assertCount(2000, $result['data']);
        self::assertTrue($result['truncated']);
    }

    public function testTimeseriesAtExactlyTheCapIsNotTruncated(): void
    {
        $prepared = [];
        $db = $this->recordingDb($this->periodRows(2000), $prepared);

        $result = (new ReportsController($db, 1, self::noLedger()))->timeseries(['interval' => 'day']);

        self::assertCount(2000, $result['data']);
        self::assertFalse($result['truncated']);
        self::assertSame(2000, $result['limit']);
        self::assertSame('p1999', $result['data'][1999]['period']);
    }

    public function testTimeseriesBelowTheCapIsNotTruncated(): void
    {
        $prepared = [];
        $db = $this->recordingDb($this->periodRows(3), $prepared);

        $result = (new ReportsController($db, 1, self::noLedger()))->timeseries(['interval' => 'month']);

        self::assertCount(3, $result['data']);
        self::assertFalse($result['truncated']);
    }

    public function testTimeseriesFailedResultFetchIsAnErrorNotAnEmptySeries(): void
    {
        /** @var \mysqli_stmt&\PHPUnit\Framework\MockObject\MockObject $stmt */
        $stmt = $this->getMockBuilder(\mysqli_stmt::class)->disableOriginalConstructor()->getMock();
        $stmt->method('bind_param')->willReturn(true);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('get_result')->willReturn(false);

        /** @var \mysqli&\PHPUnit\Framework\MockObject\MockObject $db */
        $db = BeginsASnapshot::on($this->getMockBuilder(\mysqli::class)->disableOriginalConstructor()->getMock());
        $db->method('prepare')->willReturn($stmt);

        $this->expectException(DatabaseException::class);
        (new ReportsController($db, 1, self::noLedger()))->timeseries(['interval' => 'day']);
    }

    // ─── breakdown parameters: refused, never replaced ──────────────

    /**
     * An unknown breakdown sort became total_clicks without a word, so
     * `sort=cpa` came back ranked by clicks and read as ranked by CPA. Every
     * metric a row carries is a sort now, and anything else is a 422.
     */
    public function testBreakdownRefusesAnUnknownSortAndAcceptsEveryMetric(): void
    {
        $prepared = [];
        $controller = new ReportsController($this->recordingDb([], $prepared), 1, self::noLedger());
        foreach (['total_click_throughs', 'avg_cpc', 'cpa', 'roi'] as $sort) {
            $controller->breakdown(['breakdown' => 'campaign', 'sort' => $sort]);
            self::assertStringContainsString("ORDER BY $sort DESC,", (string) end($prepared), $sort);
        }
        foreach (['bogus', 'name; DROP TABLE x', 'TOTAL_CLICKS'] as $sort) {
            try {
                $controller->breakdown(['breakdown' => 'campaign', 'sort' => $sort]);
                self::fail("sort=$sort was accepted");
            } catch (ValidationException $e) {
                self::assertStringContainsString(
                    'total_clicks, total_click_throughs, total_leads',
                    $e->getFieldErrors()['sort']
                );
            }
        }
    }

    public function testBreakdownRefusesABadDirectionAndPagingOutOfRange(): void
    {
        $controller = new ReportsController($this->createMysqliMock(), 1, self::noLedger());
        $refused = [
            ['sort_dir' => 'up'], ['limit' => '1000'], ['limit' => '0'], ['limit' => 'ten'],
            ['offset' => '-1'], ['offset' => '1.5'], ['breakdown' => ['campaign']],
        ];
        foreach ($refused as $bad) {
            try {
                $controller->breakdown($bad);
                self::fail('accepted ' . json_encode($bad));
            } catch (ValidationException $e) {
                self::assertSame([array_key_first($bad)], array_keys($e->getFieldErrors()), json_encode($bad));
            }
        }
        foreach ([['daypart', ['sort_dir' => 'sideways']], ['weekpart', ['sort_dir' => 'x']]] as [$report, $bad]) {
            try {
                $controller->$report($bad);
                self::fail("$report accepted sort_dir {$bad['sort_dir']}");
            } catch (ValidationException $e) {
                self::assertArrayHasKey('sort_dir', $e->getFieldErrors());
            }
        }
    }

    public function testBreakdownPagingDefaultsAndBounds(): void
    {
        $prepared = [];
        $binds = [];
        $db = $this->bindRecordingDb([], $prepared, $binds);
        $result = (new ReportsController($db, 1, self::noLedger()))->breakdown(['sort_dir' => 'asc', 'limit' => '', 'offset' => '']);
        self::assertSame([1, 51, 0], end($binds)['values'], 'the user, then limit 50 (one more read) and offset 0');
        self::assertSame([50, 0], [$result['limit'], $result['offset']]);
        self::assertStringContainsString('ORDER BY total_clicks ASC,', (string) end($prepared));
        $result = (new ReportsController($db, 1, self::noLedger()))->breakdown(['limit' => '500', 'offset' => '1000']);
        self::assertSame([1, 501, 1000], end($binds)['values']);
        self::assertSame([500, 1000], [$result['limit'], $result['offset']]);
    }

    // ─── waste ──────────────────────────────────────────────────────

    /** Three keywords over the window: a sure loser, a seller, a small zero-conversion row. */
    /**
     * @param list<array<string, mixed>> $otherCurrencies ledger rows in a currency not the account's
     */
    /**
     * @param array<string, float> $matured matured_cost by row name, where it is not the row's whole cost
     * @param list<array<string, mixed>> $lags the delay query's buckets
     */
    private function wasteDb(
        array $otherCurrencies = [],
        float $accountIncome = 200.0,
        ?array $matured = [],
        array $lags = []
    ): \mysqli {
        $rows = [
            ['id' => 1, 'name' => 'free stuff', 'total_clicks' => 100, 'total_leads' => 0, 'total_income' => 0, 'total_cost' => 100],
            ['id' => 2, 'name' => 'running shoes', 'total_clicks' => 50, 'total_leads' => 10, 'total_income' => 200, 'total_cost' => 50],
            ['id' => 3, 'name' => 'free tips', 'total_clicks' => 10, 'total_leads' => 0, 'total_income' => 0, 'total_cost' => 10],
        ];
        foreach ($rows as $i => $row) {
            if ($matured !== null) {
                $rows[$i]['matured_cost'] = (string) ($matured[$row['name']] ?? $row['total_cost']);
            }
        }

        return $this->createMysqliMock([
            'converted_name' => [],
            // The delay query reads the conversion logs too: it comes first.
            'lag_bucket' => $lags,
            // The account's recorded currencies, those that count, and what the report's clicks earned in them.
            'GROUP BY user_id, currency' => $otherCurrencies,
            'SELECT DISTINCT cl.currency' => $otherCurrencies,
            'STRAIGHT_JOIN 202_dataengine' => ['other_amount_EUR' => '10', 'other_conversions_EUR' => 1],
            'user_account_currency' => [],
            'GROUP BY de' => $rows,
            'GROUP BY ref' => $rows,
            'FROM 202_dataengine' => ['total_clicks' => 160, 'total_leads' => 10, 'total_income' => $accountIncome, 'total_cost' => 160],
        ]);
    }

    public function testWasteRefusesToValueConversionsByRevenueInSeveralCurrencies(): void
    {
        $eur = [['currency' => 'EUR']];
        try {
            (new ReportsController($this->wasteDb($eur), 1, self::noLedger()))->waste([]);
            self::fail('judged rows by revenue summed across currencies');
        } catch (ValidationException $e) {
            self::assertStringContainsString('another currency', $e->getFieldErrors()['payout'] ?? '');
        }

        foreach ([['target_cpa' => '5'], ['payout' => '20']] as $params) {
            $answer = (new ReportsController($this->wasteDb($eur), 1, self::noLedger()))->waste($params);
            self::assertSame('free stuff', $answer['data'][0]['name'], json_encode($params) . ' does not read the revenue');
            self::assertNotSame([], $answer['other_currencies']);
        }
    }

    public function testWasteByCostAloneIsJudgedWhenRefundsTakeTheRevenueBelowZero(): void
    {
        $answer = (new ReportsController($this->wasteDb([], -40.0), 1, self::noLedger()))->waste(['target_cpa' => '5']);
        self::assertSame('cut', array_column($answer['data'], null, 'name')['free stuff']['action']);

        try {
            (new ReportsController($this->wasteDb([], -40.0), 1, self::noLedger()))->waste([]);
            self::fail('valued conversions by a net refund');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('target_cpa', $e->getFieldErrors(), 'the model asks for a target, as with no revenue');
        }
    }

    public function testWastePagesItsListedRowsAndKeepsTheTotalsWhole(): void
    {
        $all = (new ReportsController($this->wasteDb(), 1, self::noLedger()))->waste([]);
        self::assertSame(['free stuff', 'free tips', 'running shoes'], array_column($all['data'], 'name'));
        self::assertSame([3, 3, 0], [$all['listed'], $all['matching'], $all['offset']]);

        $page = (new ReportsController($this->wasteDb(), 1, self::noLedger()))->waste(['limit' => '1', 'offset' => '1']);
        self::assertSame(['free tips'], array_column($page['data'], 'name'));
        self::assertSame([1, 3, 1, 1], [$page['listed'], $page['matching'], $page['limit'], $page['offset']]);
        self::assertSame($all['totals'], $page['totals'], 'the totals cover every row judged, whatever the page');
        self::assertSame($all['fixes'], $page['fixes']);

        $past = (new ReportsController($this->wasteDb(), 1, self::noLedger()))->waste(['offset' => '9']);
        self::assertSame([[], 0, 3], [$past['data'], $past['listed'], $past['matching']]);
    }

    /**
     * A click's sales take time to come in, so its spend counts for the
     * share of them the account's measured delay says are in: a row whose
     * spend is mostly from the last hours is not waste for selling nothing
     * yet.
     */
    public function testWasteReadsRecentSpendByTheShareOfItsSalesIn(): void
    {
        $now = 1_800_000_000;
        $grown = (new ReportsController($this->wasteDb(), 1, self::noLedger()))->waste(['target_cpa' => '5'], $now);
        $byName = array_column($grown['data'], null, 'name');
        self::assertSame('waste', $byName['free stuff']['verdict']);
        self::assertSame(100.0, $byName['free stuff']['matured_cost']);

        $young = (new ReportsController($this->wasteDb([], 200.0, ['free stuff' => 3.5]), 1, self::noLedger()))
            ->waste(['target_cpa' => '5'], $now);
        $byName = array_column($young['data'], null, 'name');
        self::assertNotSame('waste', $byName['free stuff']['verdict'], '$3.50 of its $100 has had time to sell');
        self::assertSame(3.5, $byName['free stuff']['matured_cost']);
        self::assertSame(100.0, $byName['free stuff']['total_cost']);

        $d = $young['delay'];
        self::assertIsArray($d, 'a window reaching into the last 30 days reads the delay');
        self::assertSame(ReportsController::WASTE_HORIZON_DAYS, $d['horizon_days']);
        self::assertSame(['from' => $now - 120 * 86400, 'to' => $now - 30 * 86400], $d['history_window']);
        self::assertSame(
            [0, 0, 0.0, 'days'],
            [$d['sales_measured'], $d['sales_after_horizon'], $d['measured_weight'], $d['fallback_curve']]
        );

        // 30 measured sales, all in their first hour, weigh 30 / (30 + 20) against the preset.
        $lags = [['lag_bucket' => 0, 'sales' => 30], ['lag_bucket' => -1, 'sales' => 2]];
        $d = (new ReportsController($this->wasteDb([], 200.0, [], $lags), 1, self::noLedger()))
            ->waste(['target_cpa' => '5'], $now)['delay'];
        self::assertSame([30, 2, 0.6], [$d['sales_measured'], $d['sales_after_horizon'], $d['measured_weight']]);
        self::assertLessThan(1.0, $d['median_days']);

        $refused = [['lag_bucket' => 'soon', 'sales' => 1]];
        try {
            (new ReportsController($this->wasteDb([], 200.0, [], $refused), 1, self::noLedger()))
                ->waste(['target_cpa' => '5'], $now);
            self::fail('read a bucket that is not a number');
        } catch (DatabaseException) {
            self::assertTrue(true);
        }
    }

    /** A window that ended a horizon ago has all its sales in: no delay is read or applied. */
    public function testWasteOfAWindowWhoseSalesAreAllInReadsNoDelay(): void
    {
        $now = 1_800_000_000;
        // Neither the delay query nor a matured_cost column may be asked for: either would throw here.
        $db = $this->wasteDb([], 200.0, null, [['lag_bucket' => 'unread', 'sales' => 1]]);
        $answer = (new ReportsController($db, 1, self::noLedger()))->waste([
            'target_cpa' => '5',
            'time_from' => (string) ($now - 90 * 86400),
            'time_to' => (string) ($now - 31 * 86400),
        ], $now);
        self::assertNull($answer['delay']);
        $byName = array_column($answer['data'], null, 'name');
        self::assertSame(100.0, $byName['free stuff']['matured_cost']);
    }

    public function testWasteWithinItsTargetHasNoAction(): void
    {
        $all = (new ReportsController($this->wasteDb(), 1, self::noLedger()))->waste([]);
        $byName = array_column($all['data'], null, 'name');
        self::assertSame('cut', $byName['free stuff']['action']);
        self::assertNull($byName['running shoes']['action']);
        self::assertNull($byName['running shoes']['bid_adjust']);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $window every row of the breakdown, id and veto_name, as the exact
     *     list's check reads them
     */
    private function wasteRowsDb(array $rows, array $window = []): \mysqli
    {
        $rows = array_map(static fn (array $r): array => $r + ['matured_cost' => $r['total_cost']], $rows);

        return $this->createMysqliMock([
            'lag_bucket' => [],
            'veto_name' => $window,
            'converted_name' => [],
            '202_conversion_logs' => [],
            'user_account_currency' => [],
            'GROUP BY' => $rows,
            'FROM 202_dataengine' => [
                'total_clicks' => 100, 'total_leads' => 2, 'total_income' => 0, 'total_cost' => 1504,
            ],
        ]);
    }

    /**
     * The phrase negatives are read from every row judged, and a breakdown
     * cut at WASTE_MAX_ROWS has rows nobody read, a converting one perhaps:
     * it lists none. An exact negative leaves out a row that was never
     * judged.
     */
    public function testWasteListsNoPhraseNegativesPastItsCutAndSparesRowsItNeverJudged(): void
    {
        $row = static fn (string $name, float $cost): array => [
            'id' => crc32($name), 'name' => $name, 'total_clicks' => 5, 'total_leads' => 0, 'total_income' => 0,
            'total_cost' => $cost,
        ];
        $rows = [
            $row('free shoes', 500.0), $row('free boots', 500.0), $row('free sandals', 500.0),
            $row('[cheap trial]', 300.0), $row('Cheap Trial', 0.0),
        ];
        $params = ['target_cpa' => '20', 'platform' => 'google'];

        $whole = (new ReportsController($this->wasteRowsDb($rows), 1, self::noLedger()))->waste($params);
        self::assertFalse($whole['truncated']);
        self::assertSame(['free'], array_column($whole['word_drains'], 'phrase'));
        // Rows with the same figures are judged by different folds' priors, so their order is not asked.
        $exact = explode("\n", $whole['fixes']['google']['lists'][0]['text']);
        sort($exact);
        self::assertSame(['[free boots]', '[free sandals]', '[free shoes]'], $exact);

        for ($i = count($rows); $i <= ReportsController::WASTE_MAX_ROWS; $i++) {
            $rows[] = $row("row $i", 0.01);
        }
        $cut = (new ReportsController($this->wasteRowsDb($rows), 1, self::noLedger()))->waste($params);
        self::assertTrue($cut['truncated']);
        self::assertSame([], $cut['word_drains']);
        self::assertStringContainsString('[free shoes]', $cut['fixes']['google']['lists'][0]['text']);
    }

    /**
     * The breakdown is cut at its costliest rows, and a converting twin of
     * a costly waste row ("free shoes", $1, one sale, beside "[free shoes]")
     * sorts last by cost. The exact negative would block it, so it is not
     * offered; with no twin past the cut it still is, and when the rows
     * past the cut are too many to check, no exact negative is.
     */
    public function testAnExactNegativeNeverBlocksAConvertingRowPastTheCut(): void
    {
        $row = static fn (int $id, string $name, float $cost, int $leads = 0): array => [
            'id' => $id, 'name' => $name, 'total_clicks' => 5, 'total_leads' => $leads,
            'total_income' => $leads * 300, 'total_cost' => $cost,
        ];
        $rows = [$row(1, '[free shoes]', 30000.0), $row(2, '[free boots]', 20000.0)];
        for ($i = 0; $i < ReportsController::WASTE_MAX_ROWS; $i++) {
            $rows[] = $row(100 + $i, "filler $i", 10.0);
        }
        $rows[] = $row(9, 'boots sale', 5.0, 1);
        $rows[] = $row(10, 'free shoes', 1.0, 1);
        $window = array_map(static fn (array $r): array => ['id' => $r['id'], 'veto_name' => $r['name']], $rows);
        // What the costliest-first read answers: one row past the cut.
        $rows = array_slice($rows, 0, ReportsController::WASTE_MAX_ROWS + 1);
        $params = ['target_cpa' => '20', 'platform' => 'google'];

        $answer = (new ReportsController($this->wasteRowsDb($rows, $window), 1, self::noLedger()))->waste($params);
        self::assertTrue($answer['truncated']);
        $lists = array_column($answer['fixes']['google']['lists'], null, 'title');
        $exact = $lists['Negative keywords, exact match']['text'] ?? null;
        self::assertSame('[free boots]', $exact, 'the converting "free shoes" past the cut is spared');

        $noTwin = array_values(array_filter($window, static fn (array $r): bool => $r['id'] !== 10));
        $answer = (new ReportsController($this->wasteRowsDb($rows, $noTwin), 1, self::noLedger()))->waste($params);
        $lists = array_column($answer['fixes']['google']['lists'], null, 'title');
        self::assertSame("[free shoes]\n[free boots]", $lists['Negative keywords, exact match']['text'] ?? null);

        $tooMany = $noTwin;
        for ($i = count($tooMany); $i <= ReportsController::WASTE_VETO_MAX_ROWS; $i++) {
            $tooMany[] = ['id' => 100000 + $i, 'veto_name' => "unread $i"];
        }
        $answer = (new ReportsController($this->wasteRowsDb($rows, $tooMany), 1, self::noLedger()))->waste($params);
        $titles = array_column($answer['fixes']['google']['lists'], 'title');
        self::assertNotContains('Negative keywords, exact match', $titles);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function refusedWasteParams(): iterable
    {
        yield 'offset not a number' => [['offset' => 'x'], 'offset'];
        yield 'negative offset' => [['offset' => '-1'], 'offset'];
        yield 'limit past the cap' => [['limit' => '501'], 'limit'];
        yield 'target not a number' => [['target_cpa' => 'abc'], 'target_cpa'];
        yield 'zero target' => [['target_roas' => '0'], 'target_roas'];
        yield 'cost target with a payout' => [['target_cpa' => '5', 'payout' => '10'], 'target_cpa'];
        yield 'unknown verdict' => [['verdict' => 'waste,bad'], 'verdict'];
        yield 'unknown platform' => [['platform' => 'yahoo'], 'platform'];
        yield 'unknown breakdown' => [['breakdown' => 'moon'], 'breakdown'];
    }

    /**
     * @param array<string, string> $params
     * @dataProvider refusedWasteParams
     */
    public function testWasteRefusesWhatItCannotRead(array $params, string $field): void
    {
        try {
            (new ReportsController($this->wasteDb(), 1, self::noLedger()))->waste($params);
            self::fail('accepted ' . json_encode($params));
        } catch (ValidationException $e) {
            self::assertArrayHasKey($field, $e->getFieldErrors(), $e->getMessage());
        }
    }

    // ─── breakdown truncation ───────────────────────────────────────

    /**
     * A page said nothing about the rows after it, so a reader that summed
     * the default 50 rows read them as the account's. One row past the
     * page is read and dropped: it is what `truncated` says.
     */
    public function testBreakdownFlagsTruncationWhenRowsRemainPastThePage(): void
    {
        $result = (new ReportsController($this->pagingDb($this->nameRows(51)), 1, self::noLedger()))->breakdown([]);

        self::assertCount(50, $result['data']);
        self::assertTrue($result['truncated']);
        self::assertSame(50, $result['limit']);
        self::assertSame(0, $result['offset']);
        self::assertSame('n0049', $result['data'][49]['name'], 'the extra row is read, never served');
        self::assertSame(
            ['data', 'breakdown', 'available_breakdowns', 'available_variables', 'truncated', 'limit', 'offset', 'currency', 'other_currencies'],
            array_keys($result)
        );
    }

    public function testBreakdownAtExactlyTheLimitIsNotTruncated(): void
    {
        foreach ([[50, []], [7, ['limit' => '7']], [500, ['limit' => '500']]] as [$count, $params]) {
            $result = (new ReportsController($this->pagingDb($this->nameRows($count)), 1, self::noLedger()))->breakdown($params);

            self::assertCount($count, $result['data'], json_encode($params));
            self::assertFalse($result['truncated'], json_encode($params));
            self::assertSame($count, $result['limit']);
        }
    }

    public function testBreakdownPagesSayWhetherRowsRemainAfterThem(): void
    {
        $db = $this->pagingDb($this->nameRows(120));
        $pages = [
            ['0', 50, true, 'n0000'],
            ['50', 50, true, 'n0050'],
            ['100', 20, false, 'n0100'],
            ['70', 50, false, 'n0070'],
            ['120', 0, false, null],
            ['5000', 0, false, null],
        ];
        foreach ($pages as [$offset, $rows, $truncated, $first]) {
            $result = (new ReportsController($db, 1, self::noLedger()))->breakdown(['offset' => $offset]);

            self::assertCount($rows, $result['data'], "offset $offset");
            self::assertSame($truncated, $result['truncated'], "offset $offset");
            self::assertSame((int) $offset, $result['offset']);
            self::assertSame($first, $result['data'][0]['name'] ?? null, "offset $offset");
        }
    }

    // ─── the dimensions the Analyze pages had ───────────────────────

    /**
     * Dimension, join, id, name, sanitized.
     *
     * @return iterable<string, array{string, string, string, string, bool}>
     */
    public static function newDimensions(): iterable
    {
        yield 'ip' => [
            'ip', 'INNER JOIN 202_ips ref ON de.ip_id = ref.ip_id', 'ref.ip_id',
            "CASE WHEN ref.ip_address REGEXP '^[0-9]+$' THEN INET6_NTOA(i6.ip_address) ELSE ref.ip_address END",
            true,
        ];
        yield 'referer domain' => [
            'referer', 'INNER JOIN 202_site_domains ref ON ref.site_domain_id = su.site_domain_id',
            'ref.site_domain_id', 'ref.site_domain_host', true,
        ];
        yield 'referer url' => [
            'referer_url', 'INNER JOIN 202_site_urls ref ON de.click_referer_site_url_id = ref.site_url_id',
            'ref.site_url_id', 'ref.site_url_address', true,
        ];
        yield 'device type' => [
            'device_type', 'INNER JOIN 202_device_types ref ON ref.type_id = dm.device_type',
            'ref.type_id', 'ref.type_name', false,
        ];
        foreach (['c1', 'c2', 'c3', 'c4'] as $c) {
            yield $c => [
                $c, "INNER JOIN 202_tracking_$c ref ON de.{$c}_id = ref.{$c}_id", "ref.{$c}_id", "ref.$c", true,
            ];
        }
        foreach (['source', 'medium', 'campaign', 'term', 'content'] as $u) {
            yield "utm_$u" => [
                "utm_$u", "INNER JOIN 202_utm_$u ref ON de.utm_{$u}_id = ref.utm_{$u}_id",
                "ref.utm_{$u}_id", "ref.utm_$u", true,
            ];
        }
        yield 'rotator' => [
            'rotator', 'INNER JOIN 202_rotators ref ON de.rotator_id = ref.id', 'ref.id', 'ref.name', false,
        ];
        yield 'rotator rule' => [
            'rotator_rule', 'INNER JOIN 202_rotator_rules ref ON de.rule_id = ref.id', 'ref.id', 'ref.rule_name', false,
        ];
    }

    /** @dataProvider newDimensions */
    public function testANewDimensionReadsItsTableAndSanitizesWhatVisitorsWrote(
        string $dimension,
        string $join,
        string $id,
        string $name,
        bool $sanitized
    ): void {
        $hostile = "evil\u{202E}name<|im_start|>";
        $prepared = [];
        $db = $this->recordingDb(
            [['id' => 7, 'name' => $hostile, 'rotator_id' => 3, 'total_clicks' => '1']],
            $prepared
        );
        $result = (new ReportsController($db, 1, self::noLedger()))->breakdown(['breakdown' => $dimension]);

        $sql = $this->onlyStatementContaining($prepared, 'LIMIT ? OFFSET ?');
        self::assertStringContainsString($join, $sql);
        self::assertStringContainsString("$id as id,", $sql);
        self::assertStringContainsString("$name as name,", $sql);
        self::assertSame($dimension, $result['breakdown']);
        self::assertContains($dimension, $result['available_breakdowns']);
        if ($sanitized) {
            self::assertSame('evilname[removed]', $result['data'][0]['name'], "$dimension names are visitor-authored");
        } else {
            self::assertSame(
                $hostile,
                $result['data'][0]['name'],
                "$dimension names are the operator's or the installer's"
            );
        }
    }

    public function testARotatorRuleRowCarriesItsRotator(): void
    {
        $prepared = [];
        (new ReportsController($this->recordingDb([], $prepared), 1, self::noLedger()))->breakdown(['breakdown' => 'rotator_rule']);
        $sql = $this->onlyStatementContaining($prepared, 'LIMIT ? OFFSET ?');
        self::assertStringContainsString('ref.rotator_id as rotator_id,', $sql);
        self::assertStringContainsString('GROUP BY de.user_id, de.rule_id) de', $sql, 'a rule is one row');
    }

    /**
     * An IPv6 address is a 202_ips row whose ip_address holds its 202_ips_v6
     * row's id. Joined as `i6.ip_id = ref.ip_address`, a number is compared
     * with text, and whether the IPv4 address '2.0.1.1' is v6 row 2 is left
     * to the server (`SELECT 2 = '2.0.1.1'` is 1 on MariaDB 10.11). Only an
     * all-digit ip_address is a reference, compared as a number.
     */
    public function testTheIpDimensionJoinsOnlyAnAllDigitReferenceToIpv6(): void
    {
        $prepared = [];
        (new ReportsController($this->recordingDb([], $prepared), 1, self::noLedger()))->breakdown(['breakdown' => 'ip']);
        $sql = $this->onlyStatementContaining($prepared, 'LIMIT ? OFFSET ?');
        self::assertStringContainsString(
            "LEFT JOIN 202_ips_v6 i6 ON (ref.ip_address REGEXP '^[0-9]+$'"
            . ' AND i6.ip_id = CAST(ref.ip_address AS UNSIGNED))',
            $sql
        );
        self::assertStringNotContainsString('i6.ip_id = ref.ip_address', $sql);
    }

    // ─── periods in the account's timezone ──────────────────────────

    /**
     * today and yesterday were strtotime('today midnight'): the server's
     * midnight. Kiritimati is UTC+14, so its midnight is never the server's
     * (UTC here) and the bounds the report binds say which one was used.
     */
    public function testTodayAndYesterdayBindTheAccountsMidnight(): void
    {
        $tz = new \DateTimeZone('Pacific/Kiritimati');
        foreach (['today' => 0, 'yesterday' => 1] as $period => $daysBack) {
            $prepared = [];
            $binds = [];
            $db = $this->bindRecordingDb(
                ['SELECT user_timezone FROM 202_users' => ['user_timezone' => 'Pacific/Kiritimati']],
                $prepared,
                $binds
            );
            $before = (new \DateTimeImmutable('now', $tz))->setTime(0, 0)->modify("-$daysBack day")->getTimestamp();
            (new ReportsController($db, 1, self::noLedger()))->summary(['period' => $period]);
            $after = (new \DateTimeImmutable('now', $tz))->setTime(0, 0)->modify("-$daysBack day")->getTimestamp();

            $summary = array_values(array_filter(
                $binds,
                static fn (array $b): bool => str_contains($b['sql'], 'FROM 202_dataengine')
            ));
            self::assertCount(1, $summary);
            $from = $summary[0]['values'][1];
            self::assertContains($from, [$before, $after], "$period starts at Kiritimati's midnight");
            $serverDay = (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))
                ->modify("-$daysBack day")->getTimestamp();
            self::assertNotSame($serverDay, $from, "$period is not the server's day");
            if ($period === 'yesterday') {
                self::assertSame($from + 86399, $summary[0]['values'][2]);
            }
        }
    }

    // ─── rotator stats ──────────────────────────────────────────────

    public function testRotatorStatsListsEveryRuleTheDefaultAndADeletedRule(): void
    {
        $prepared = [];
        $binds = [];
        // Every row carries the totals of all of them.
        $totals = [
            't_total_clicks' => '13', 't_total_click_throughs' => '0', 't_total_leads' => '1',
            't_total_income' => '9.50000', 't_total_cost' => '3.00000', 't_total_net' => '6.50000',
            't_epc' => '0', 't_avg_cpc' => '0', 't_conv_rate' => '0', 't_roi' => '0', 't_cpa' => '3.0',
        ];
        $db = $this->bindRecordingDb([
            'FROM 202_rotators WHERE id = ?' => ['id' => 9, 'name' => 'Geo split'],
            'FROM 202_rotator_rules AS ru WHERE ru.rotator_id = ?' => [
                ['id' => 4, 'rule_name' => 'US', 'status' => 1],
                ['id' => 5, 'rule_name' => 'Mobile', 'status' => 0],
            ],
            'GROUP BY COALESCE(de.rule_id, 0)' => [
                [
                    'rule_id' => 4, 'total_clicks' => '8', 'total_leads' => '1',
                    'total_income' => '9.50000', 'total_cost' => '2.00000', 'roi' => '375.0',
                ] + $totals,
                [
                    'rule_id' => 0, 'total_clicks' => '4', 'total_leads' => '0',
                    'total_income' => '0.00000', 'total_cost' => '1.00000',
                ] + $totals,
                [
                    'rule_id' => 2, 'total_clicks' => '1', 'total_leads' => '0',
                    'total_income' => '0', 'total_cost' => '0',
                ] + $totals,
            ],
        ], $prepared, $binds);

        $data = (new ReportsController($db, 7, self::noLedger()))->rotatorStats(9, ['period' => 'last30', 'show' => 'real'])['data'];

        self::assertSame(['id' => 9, 'name' => 'Geo split'], $data['rotator']);
        self::assertSame(13, $data['totals']['total_clicks']);
        self::assertSame(3.0, $data['totals']['total_cost']);
        self::assertSame(3.0, $data['totals']['cpa'], 'the totals\' own ratios');
        self::assertSame(
            [4, 5, 2],
            array_column($data['rules'], 'rule_id'),
            'every rule in the order the redirects try them, then one deleted since'
        );
        self::assertSame(['US', 'Mobile', null], array_column($data['rules'], 'rule_name'));
        self::assertSame([false, false, true], array_column($data['rules'], 'deleted'));
        self::assertSame([1, 0, null], array_column($data['rules'], 'status'));
        self::assertSame(
            [8, 0, 1],
            array_column($data['rules'], 'total_clicks'),
            'a rule with no clicks is listed at zero'
        );
        self::assertSame(375.0, $data['rules'][0]['roi']);
        self::assertSame(4, $data['default']['total_clicks']);
        self::assertSame(
            $data['totals']['total_clicks'],
            array_sum(array_column($data['rules'], 'total_clicks')) + $data['default']['total_clicks'],
            'the rules and the default add up to the totals'
        );

        $stats = array_values(array_filter(
            $binds,
            static fn (array $b): bool => str_contains($b['sql'], 'FROM 202_dataengine')
        ));
        self::assertCount(1, $stats, 'the clicks are read once');
        foreach ($stats as $stat) {
            self::assertStringContainsString('de.user_id = ?', $stat['sql']);
            self::assertStringContainsString('de.click_filtered = 0', $stat['sql']);
            self::assertStringContainsString('de.rotator_id = ?', $stat['sql']);
            self::assertSame(7, $stat['values'][0], 'the caller\'s own rows');
            self::assertSame(9, end($stat['values']), 'this rotator');
        }
    }

    public function testRotatorStatsOfAnotherAccountsRotatorIsNotFound(): void
    {
        $prepared = [];
        $binds = [];
        $db = $this->bindRecordingDb([], $prepared, $binds);
        try {
            (new ReportsController($db, 7, self::noLedger()))->rotatorStats(9, []);
            self::fail('a rotator the account does not own was read');
        } catch (\Api\V3\Exception\NotFoundException) {
            self::assertSame([9, 7], $binds[0]['values'], 'looked up by id AND the caller');
            self::assertStringContainsString('WHERE id = ? AND user_id = ?', $binds[0]['sql']);
        }
    }

    /**
     * The summary says which currency its money is in: the account's, read
     * as the report pages read it, so a client adding two servers' amounts
     * can tell USD from EUR.
     */
    public function testTheSummaryStatesTheAccountsCurrency(): void
    {
        foreach (['EUR' => 'EUR', 'gbp ' => 'GBP', 'XYZ' => 'USD', '' => 'USD'] as $stored => $want) {
            $prepared = [];
            $binds = [];
            $db = $this->bindRecordingDb(
                ['FROM 202_users_pref' => $stored === '' ? [] : ['user_account_currency' => $stored]],
                $prepared,
                $binds
            );
            $data = (new ReportsController($db, 7, self::noLedger()))->summary([])['data'];

            self::assertSame($want, $data['currency'], "stored '$stored'");
            $read = array_values(array_filter(
                $binds,
                static fn (array $b): bool => str_contains($b['sql'], '202_users_pref')
            ));
            self::assertCount(1, $read);
            self::assertSame([7], $read[0]['values'], "the key's own account's currency");
        }
    }

    /** A currency that could not be read is not USD: the summary fails. */
    public function testAFailedCurrencyReadIsAnErrorNotTheDefault(): void
    {
        /** @var \mysqli&\PHPUnit\Framework\MockObject\MockObject $db */
        $db = BeginsASnapshot::on($this->getMockBuilder(\mysqli::class)->disableOriginalConstructor()->getMock());
        $db->method('prepare')->willReturnCallback(function (string $sql): \mysqli_stmt {
            /** @var \mysqli_stmt&\PHPUnit\Framework\MockObject\MockObject $stmt */
            $stmt = $this->getMockBuilder(\mysqli_stmt::class)->disableOriginalConstructor()->getMock();
            $stmt->method('bind_param')->willReturn(true);
            $stmt->method('execute')->willReturn(true);
            $stmt->method('get_result')->willReturnCallback(
                fn () => str_contains($sql, '202_users_pref')
                    ? false
                    : $this->buildResultMock(
                        $sql,
                        ($extra = self::summaryExtraRow($sql)) === null ? [] : [$sql => $extra]
                    )
            );

            return $stmt;
        });

        try {
            (new ReportsController($db, 1, self::noLedger()))->summary([]);
            self::fail('a failed currency read answered a summary');
        } catch (DatabaseException $e) {
            self::assertSame('Failed to read the account currency', $e->getPrevious()?->getMessage());
        }
    }

    /** A false get_result() is a failure, never "no rows" (CLAUDE.md #1). */
    public function testAFailedResultFetchIsAnErrorForEveryReport(): void
    {
        /** @var \mysqli_stmt&\PHPUnit\Framework\MockObject\MockObject $stmt */
        $stmt = $this->getMockBuilder(\mysqli_stmt::class)->disableOriginalConstructor()->getMock();
        $stmt->method('bind_param')->willReturn(true);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('get_result')->willReturn(false);
        /** @var \mysqli&\PHPUnit\Framework\MockObject\MockObject $db */
        $db = BeginsASnapshot::on($this->getMockBuilder(\mysqli::class)->disableOriginalConstructor()->getMock());
        $db->method('prepare')->willReturn($stmt);

        foreach (['summary', 'breakdown'] as $report) {
            try {
                (new ReportsController($db, 1, self::noLedger()))->$report([]);
                self::fail("$report read a failed fetch as an answer");
            } catch (DatabaseException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(DatabaseException::class);
        (new ReportsController($db, 1, self::noLedger()))->rotatorStats(1, []);
    }

    /**
     * A mysqli mock that records every prepared statement with what was bound
     * to it, and answers like createMysqliMock (first matching pattern).
     *
     * @param array<string, mixed> $results
     * @param list<string> $prepared
     * @param list<array{sql: string, types: string, values: list<mixed>}> $binds
     */
    private function bindRecordingDb(array $results, array &$prepared, array &$binds): \mysqli
    {
        /** @var \mysqli&\PHPUnit\Framework\MockObject\MockObject $db */
        $db = BeginsASnapshot::on($this->getMockBuilder(\mysqli::class)->disableOriginalConstructor()->getMock());
        $db->method('prepare')->willReturnCallback(
            function (string $sql) use ($results, &$prepared, &$binds): \mysqli_stmt {
                // A test that stores a currency reads it back, and sees the read.
                if (self::isMoneyRead($sql) && !(isset($results['FROM 202_users_pref']) && str_contains($sql, '202_users_pref'))) {
                    return $this->buildStmtMock($sql, []);
                }
                if (($extra = self::summaryExtraRow($sql)) !== null) {
                    return $this->buildStmtMock($sql, [$sql => $extra]);
                }
                $prepared[] = $sql;
                /** @var \mysqli_stmt&\PHPUnit\Framework\MockObject\MockObject $stmt */
                $stmt = $this->getMockBuilder(\mysqli_stmt::class)->disableOriginalConstructor()->getMock();
                $stmt->method('bind_param')->willReturnCallback(
                    function (string $types, mixed ...$values) use ($sql, &$binds): bool {
                        $binds[] = ['sql' => $sql, 'types' => $types, 'values' => $values];

                        return true;
                    }
                );
                $stmt->method('execute')->willReturn(true);
                $stmt->method('close')->willReturn(true);
                $stmt->method('get_result')->willReturnCallback(fn () => $this->buildResultMock($sql, $results));

                return $stmt;
            }
        );

        return $db;
    }

    /**
     * A mysqli mock that records every prepared statement and, like the
     * server, returns no more rows than the statement's trailing LIMIT n.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $prepared
     */
    private function recordingDb(array $rows, array &$prepared): \mysqli
    {
        /** @var \mysqli&\PHPUnit\Framework\MockObject\MockObject $db */
        $db = BeginsASnapshot::on($this->getMockBuilder(\mysqli::class)->disableOriginalConstructor()->getMock());
        $db->method('prepare')->willReturnCallback(
            function (string $sql) use ($rows, &$prepared): \mysqli_stmt {
                if (self::isMoneyRead($sql)) {
                    return $this->buildStmtMock($sql, []);
                }
                if (str_contains($sql, 'FROM 202_ppc_network_variables')) {
                    return $this->buildStmtMock($sql, []);
                }
                $prepared[] = $sql;
                if (preg_match('/LIMIT (\d+)\s*$/', $sql, $m) === 1) {
                    $rows = array_slice($rows, 0, (int) $m[1]);
                }

                return $this->buildStmtMock($sql, ['SELECT' => $rows]);
            }
        );

        return $db;
    }

    /**
     * The two reads every report answer makes for what its money is in
     * (ReportsController::money()): the account's currency, and the period's
     * revenue in other currencies. The mocks answer them with no rows (USD,
     * and none) and keep them out of what a test reads the report's own
     * statements from.
     */
    /**
     * The row the server answers the summary's other aggregates with over no
     * clicks (its people and refunds, and the inbound log's counts), which
     * every summary reads beside its metrics; null for any other statement.
     *
     * @return ?array<string, int|string|null>
     */
    private static function summaryExtraRow(string $sql): ?array
    {
        return match (true) {
            str_contains($sql, 'as identified_visitors') => [
                'identified_visitors' => 0, 'identified_clicks' => '0', 'unidentified_clicks' => '0',
            ],
            str_contains($sql, 'as total_refunds') => [
                'total_conversions' => '0', 'total_refunds' => '0',
                'total_refund_amount' => '0.00000', 'refund_rate' => '0',
            ],
            str_contains($sql, 'COUNT(*) AS n, MIN(received_at)') => ['n' => 0, 'oldest' => null],
            str_contains($sql, 'COUNT(*) AS n FROM 202_inbound_log') => ['n' => 0],
            default => null,
        };
    }

    private static function isMoneyRead(string $sql): bool
    {
        return str_starts_with($sql, 'SELECT user_account_currency FROM 202_users_pref')
            || str_starts_with($sql, 'SELECT currency FROM 202_conversion_logs WHERE user_id = ? GROUP BY')
            || str_starts_with($sql, 'SELECT changed_at, from_currency FROM 202_currency_changes')
            || str_starts_with($sql, 'SELECT cl.currency, SUM(');
    }

    /**
     * @param list<string> $prepared
     */
    private function onlyStatementContaining(array $prepared, string $needle): string
    {
        $matches = array_values(array_filter($prepared, static fn (string $sql): bool => str_contains($sql, $needle)));
        self::assertCount(1, $matches, "expected one statement containing '$needle'");

        return $matches[0];
    }

    /**
     * A mysqli mock that, like the server, answers a statement ending in
     * `LIMIT ? OFFSET ?` with the rows its last two binds select.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function pagingDb(array $rows): \mysqli
    {
        /** @var \mysqli&\PHPUnit\Framework\MockObject\MockObject $db */
        $db = BeginsASnapshot::on($this->getMockBuilder(\mysqli::class)->disableOriginalConstructor()->getMock());
        $db->method('prepare')->willReturnCallback(function (string $sql) use ($rows): \mysqli_stmt {
            if (self::isMoneyRead($sql) || str_starts_with($sql, 'SELECT v.ppc_variable_id, v.parameter')) {
                return $this->buildStmtMock($sql, []);
            }
            self::assertMatchesRegularExpression('/LIMIT \? OFFSET \?$/', $sql);
            $bound = [];
            /** @var \mysqli_stmt&\PHPUnit\Framework\MockObject\MockObject $stmt */
            $stmt = $this->getMockBuilder(\mysqli_stmt::class)->disableOriginalConstructor()->getMock();
            $record = function (string $types, mixed ...$values) use (&$bound): bool {
                $bound = $values;

                return true;
            };
            $stmt->method('bind_param')->willReturnCallback($record);
            $stmt->method('execute')->willReturn(true);
            $stmt->method('close')->willReturn(true);
            $stmt->method('get_result')->willReturnCallback(function () use (&$bound, $rows, $sql): \mysqli_result {
                [$limit, $offset] = array_slice($bound, -2);

                return $this->buildResultMock($sql, ['SELECT' => array_slice($rows, $offset, $limit)]);
            });

            return $stmt;
        });

        return $db;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function nameRows(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['id' => $i + 1, 'name' => sprintf('n%04d', $i), 'total_clicks' => $count - $i];
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function periodRows(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['period' => sprintf('p%04d', $i), 'total_clicks' => 1];
        }

        return $rows;
    }

    public function testBotClicksRefusesWhatItCannotReadBeforeAnyQuery(): void
    {
        $prepared = [];
        $binds = [];
        $controller = new ReportsController($this->bindRecordingDb([], $prepared, $binds), 1, self::noLedger());
        $refused = [
            [['targets' => 'USA'], 'targets'],
            [['targets' => 'US,c4'], 'targets'],
            [['targets' => 'US,,CA'], 'targets'],
            [['targets' => 'US,CA,'], 'targets'],
            [['targets' => 'US CA'], 'targets'],
            [['targets' => ['US']], 'targets'],
            [['targets' => implode(',', array_map(
                static fn (int $i): string => chr(65 + intdiv($i, 26)) . chr(65 + $i % 26),
                range(0, 100)
            ))], 'targets'],
            [['cpc' => '0'], 'cpc'],
            [['cpc' => '1.2abc'], 'cpc'],
            [['cpc' => '-1'], 'cpc'],
            [['place_by' => 'referer_url'], 'place_by'],
            [['platform' => 'myspace'], 'platform'],
            [['account' => "a\nb"], 'account'],
            [['account' => str_repeat('x', 65)], 'account'],
            [['limit' => '0'], 'limit'],
            [['limit' => '501'], 'limit'],
            [['limit' => '10x'], 'limit'],
            [['sort' => 'clicks'], 'sort'],
        ];
        foreach ($refused as [$bad, $field]) {
            try {
                $controller->botClicks($bad);
                self::fail('accepted ' . json_encode($bad));
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->getFieldErrors(), json_encode($bad));
            }
        }
        self::assertSame([], $prepared, 'refused before any statement');
    }

    public function testBotClicksRefusesMoreClicksThanItScoresAtOnce(): void
    {
        $prepared = [];
        $binds = [];
        $tooMany = [
            'SELECT COUNT(*) AS clicks FROM 202_dataengine' => [['clicks' => ReportsController::BOT_CLICKS_MAX + 1]],
        ];
        $db = $this->bindRecordingDb($tooMany, $prepared, $binds);
        try {
            (new ReportsController($db, 1, self::noLedger()))
                ->botClicks(['time_from' => '2026-01-01', 'time_to' => '2026-06-30']);
            self::fail('scored more clicks than the cap');
        } catch (ValidationException $e) {
            self::assertStringContainsString(
                'at most 200000 are scored at once',
                $e->getFieldErrors()['time_from'] ?? ''
            );
        }
        $engineReads = array_filter(
            $prepared,
            static fn (string $sql): bool => str_contains($sql, 'FROM 202_dataengine')
        );
        self::assertCount(1, $engineReads, 'only the count ran');

        try {
            (new ReportsController($this->createMysqliMock($tooMany), 1, self::noLedger()))->botClicks([]);
            self::fail('scored more clicks than the cap');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('period', $e->getFieldErrors(), 'with no window, the default period is named');
        }
    }

    public function testBotClicksAnswersAnUnreadableCountAsAFailure(): void
    {
        $db = $this->createMysqliMock(['SELECT COUNT(*) AS clicks FROM 202_dataengine' => [['clicks' => 'many']]]);
        $this->expectException(DatabaseException::class);
        (new ReportsController($db, 1, self::noLedger()))->botClicks(['period' => 'last7']);
    }

    /**
     * The ledger has no part in these reports: the fakes answer the report's
     * own statements only (LedgerCostIntegrationTest runs the ledger's).
     */
    /**
     * @param list<array{0: int, 1: int, 2: int, 3: int, 4: float, 5: float}> $cells day, hour, clicks, leads, cost, income
     * @return list<array<string, int|float>>
     */
    private static function hourByDayRows(array $cells, ?int $firstCost = null, ?int $firstClick = null, ?int $lastCost = null): array
    {
        // Spent in for longer than any window these tests ask about, and
        // still running, unless a test says when it began or stopped.
        $firstClick ??= $firstCost ?? time() - 40 * 86400;
        $firstCost ??= $firstClick;
        $lastCost ??= 4000000000;

        return array_map(static fn (array $c): array => [
            'day_of_week' => $c[0], 'hour_of_day' => $c[1],
            'total_clicks' => $c[2], 'total_click_throughs' => $c[2], 'total_leads' => $c[3],
            'total_income' => $c[5], 'total_cost' => $c[4], 'total_net' => $c[5] - $c[4],
            'epc' => 0, 'avg_cpc' => 0, 'conv_rate' => 0, 'roi' => 0, 'cpa' => 0,
            'first_cost_at' => $c[4] > 0 ? (string) $firstCost : null,
            'first_click_through_at' => $c[2] > 0 ? (string) $firstClick : null,
            'first_click_at' => $c[2] > 0 ? (string) $firstClick : null,
            'last_cost_at' => $c[4] > 0 ? (string) $lastCost : null,
            'last_click_through_at' => $c[2] > 0 ? (string) $lastCost : null,
            'last_click_at' => $c[2] > 0 ? (string) $lastCost : null,
        ], $cells);
    }

    /**
     * A campaign running around the clock, 40 clicks an hour at $20 with a
     * sale every other hour (more in the evening), from Monday 1 June 2026
     * 00:00 New York time to Tuesday 15:00.
     *
     * @return array{0: list<array{0: int, 1: int, 2: int, 3: int, 4: float, 5: float}>, 1: int, 2: int}
     *   the cells, Monday's midnight, and Tuesday 15:00
     */
    private static function mondayAndTuesdayAfternoon(): array
    {
        $monday = (new \DateTimeImmutable('2026-06-01 00:00', new \DateTimeZone('America/New_York')))->getTimestamp();
        $cells = [];
        for ($i = 0; $i < 24 + 15; $i++) {
            $h = $i % 24;
            $cells[] = [intdiv($i, 24), $h, 40, $h >= 18 && $h <= 21 ? 3 : $i % 2, 20.0, 60.0];
        }

        return [$cells, $monday, $monday + (24 + 15) * 3600];
    }

    /**
     * A window that reaches only part of the week gives no schedule: the
     * hours it never reached would be left out of it, and an hour left out
     * of a pasted schedule does not run. Monday and Tuesday to 15:00 of a
     * campaign that runs all week would have switched off Tuesday evening
     * and Wednesday to Sunday.
     */
    public function testHourByDayWritesNoScheduleFromPartOfTheWeek(): void
    {
        [$cells, $monday, $tuesday3pm] = self::mondayAndTuesdayAfternoon();
        $missed = 'Tuesday 3:00 PM to 12:00 AM; Wednesday, Thursday, Friday, Saturday and Sunday all day';
        $windows = [
            'a window that ends Tuesday 15:00' => [['time_from' => '2026-06-01', 'time_to' => (string) ($tuesday3pm - 1)], $tuesday3pm + 30 * 86400, true, $missed],
            // today, with the rest of the day still to come
            'a window that runs to now' => [['time_from' => '2026-06-01'], $tuesday3pm - 1, true, $missed],
            'a window to the end of a day not over yet' => [['time_from' => '2026-06-01', 'time_to' => '2026-06-02'], $tuesday3pm - 1, true, $missed],
            // the last 28 whole days, which leave out today (Tuesday), in
            // which the campaign began on Monday
            'no window, the clicks starting Monday' => [[], $tuesday3pm - 1, false, 'Tuesday, Wednesday, Thursday, Friday, Saturday and Sunday all day'],
        ];
        foreach ($windows as $name => [$params, $now, $ranBefore, $missedHere]) {
            $db = $this->createMysqliMock([
                'SELECT user_timezone FROM 202_users' => ['user_timezone' => 'America/New_York'],
                'GROUP BY day_of_week, hour_of_day' => self::hourByDayRows($cells, $monday + 1800, null, $tuesday3pm - 1800),
                // running the week before too: the window is what is short
                'as cost_before' => self::spentBefore($ranBefore),
            ]);
            $result = (new ReportsController($db, 1, self::noLedger()))->hourByDay($params, $now);
            self::assertTrue($result['fitted'], $name);
            self::assertNull($result['schedule'], "$name: no schedule");
            self::assertNull($result['paste'], "$name: nothing to paste");
            self::assertStringContainsString(
                sprintf('does not reach %d of its 168 hours (%s)', $missedHere === $missed ? 129 : 144, $missedHere),
                (string) $result['not_scheduled_reason'],
                $name
            );
            self::assertStringContainsString(
                $params === [] ? 'the first cost in this window, Mon 1 Jun 2026 12:30 AM, had none in the 7 days before it, so the window does not reach' : 'pick a longer window',
                (string) $result['not_scheduled_reason'],
                $name
            );
            $judged = array_filter($result['data'], static fn (array $c): bool => in_array($c['verdict'], ['losing', 'winning', 'unsure'], true));
            self::assertCount(39, $judged, "$name: the hours it reached are still judged");
            self::assertNotNull($result['data'][19]['chance_worse'], "$name: Monday 7pm is judged");
        }
    }

    /**
     * A campaign that began inside the window reaches the week from its
     * first spend, not from the window's start: free clicks before it say
     * nothing about the hours it would run.
     */
    public function testHourByDayCountsTheWeekFromTheFirstSpend(): void
    {
        [$cells, $monday, $tuesday3pm] = self::mondayAndTuesdayAfternoon();
        $db = $this->createMysqliMock([
            'SELECT user_timezone FROM 202_users' => ['user_timezone' => 'America/New_York'],
            'as cost_prior_grid' => [],
            'GROUP BY day_of_week, hour_of_day' => self::hourByDayRows($cells, $monday + 1800, $monday - 60 * 86400, $tuesday3pm - 1800),
            'as cost_before' => self::spentBefore(false),
            // and it went on after the window
            'as cost_after' => self::lookAround('after', true),
            'as cost_existed' => self::lookAround('existed', false, false),
        ]);
        $result = (new ReportsController($db, 1, self::noLedger()))->hourByDay(['time_from' => '2026-05-04', 'time_to' => '2026-06-02'], $tuesday3pm + 30 * 86400);
        self::assertSame('cpa', $result['metric']);
        self::assertNull($result['paste'], 'four weeks of window, two days of spend');
        self::assertStringContainsString(
            'the first cost in this window, Mon 1 Jun 2026 12:30 AM, had none in the 7 days before it, so the window does not reach 120 of its 168 hours (Wednesday, Thursday, Friday, Saturday and Sunday all day) while it ran',
            (string) $result['not_scheduled_reason']
        );
        self::assertStringEndsWith('a schedule needs a week in which it ran throughout', (string) $result['not_scheduled_reason']);
        self::assertStringNotContainsString('stopped', (string) $result['not_scheduled_reason'], 'it ran to the end of the window it was given');

        // On clicks, the clicks reach the whole window.
        $db = $this->createMysqliMock([
            'SELECT user_timezone FROM 202_users' => ['user_timezone' => 'America/New_York'],
            'as cost_prior_grid' => [],
            'GROUP BY day_of_week, hour_of_day' => self::hourByDayRows($cells, $monday + 1800, $monday - 60 * 86400, $tuesday3pm - 1800),
            'as cost_before' => self::spentBefore(false),
            // and it went on after the window
            'as cost_after' => self::lookAround('after', true),
            'as cost_existed' => self::lookAround('existed', false, false),
        ]);
        $result = (new ReportsController($db, 1, self::noLedger()))->hourByDay(['time_from' => '2026-05-04', 'time_to' => '2026-06-02', 'metric' => 'conv_rate'], $tuesday3pm + 30 * 86400);
        self::assertNull($result['not_scheduled_reason']);
        self::assertNotNull($result['paste']);
    }

    /**
     * Paid 7am to 11pm and free traffic around the clock, over four weeks:
     * every hour of the week was reached, so the 56 hours with clicks but
     * no cost are not judged and left out of every paste, as before.
     */
    public function testHourByDayLeavesOutFreeHoursOfAWholeWeek(): void
    {
        $cells = [];
        for ($d = 0; $d < 7; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $paid = $h >= 7 && $h < 23;
                $cells[] = [$d, $h, $paid ? 200 : 30, $paid ? ($h >= 18 && $h <= 21 ? 10 : 5) : 2, $paid ? 120.0 : 0.0, 150.0];
            }
        }
        $start = (new \DateTimeImmutable('2026-05-04 07:00', new \DateTimeZone('America/New_York')))->getTimestamp();
        $db = $this->createMysqliMock([
            'SELECT user_timezone FROM 202_users' => ['user_timezone' => 'America/New_York'],
            'as cost_prior_grid' => [],
            'GROUP BY day_of_week, hour_of_day' => self::hourByDayRows($cells, $start, $start - 7 * 3600),
            // begun inside the window, which still reaches the week from then
            'as cost_before' => self::spentBefore(false, false),
        ]);
        $result = (new ReportsController($db, 1, self::noLedger()))->hourByDay(['time_from' => '2026-05-04', 'time_to' => '2026-05-31'], $start + 60 * 86400);
        self::assertNull($result['not_scheduled_reason'], 'begun at 7am on the first day, and the later Mondays reach its midnight to 7am');
        self::assertSame(56, $result['summary']['hours_not_judged']);
        self::assertSame(0, $result['summary']['hours_off']);
        foreach ($result['data'] as $cell) {
            if ($cell['total_cost'] == 0) {
                self::assertSame(['not_judged', null], [$cell['verdict'], $cell['bid_adjust']], $cell['day_name'] . ' ' . $cell['hour_of_day']);
            }
        }
        self::assertSame(str_repeat("7:00 AM to 11:00 PM\n", 7), preg_replace('/^\w+: /m', '', $result['paste']['meta_tiktok'] . "\n"));
    }

    /** @return list<array<string, int|null>> the look-back's row */
    private static function spentBefore(bool $cost, bool $clicks = true): array
    {
        return self::lookAround('before', $cost, $clicks);
    }

    /**
     * The row of one look around the window (before, after, existed,
     * week_earlier): whether its stretch had cost, and clicks.
     *
     * @return list<array<string, int|null>>
     */
    private static function lookAround(string $purpose, bool $cost, bool $clicks = true): array
    {
        return [[
            "cost_$purpose" => $clicks ? (int) $cost : null,
            "click_through_$purpose" => $clicks ? 1 : null,
            "click_$purpose" => $clicks ? 1 : null,
        ]];
    }

    /**
     * A campaign that runs 7am to 11pm (paid only: no clicks at night),
     * judged over windows whose first spend comes after their start. When
     * it spent in the week before the window, the window's own start is
     * where the week is reached from, so the nights are left out of the
     * schedule; when it did not, it began inside the window, and the hours
     * before it began are hours nothing was seen in.
     */
    public function testHourByDayReachesTheWeekFromTheWindowWhenItRanBefore(): void
    {
        $zone = new \DateTimeZone('America/New_York');
        $day = static fn (string $local): int => (new \DateTimeImmutable($local, $zone))->getTimestamp();
        $parted = [];
        for ($d = 0; $d < 7; $d++) {
            for ($h = 7; $h < 23; $h++) {
                $parted[] = [$d, $h, 200, $h >= 18 && $h <= 21 ? 10 : 5, 100.0, 150.0];
            }
        }
        $around = [];
        for ($d = 0; $d < 7; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $around[] = [$d, $h, $h < 3 ? 4 : 200, $h < 3 ? 0 : 5, $h < 3 ? 2.0 : 100.0, 150.0];
            }
        }
        // The last spend is 10:30pm too: the hours after it are its nights,
        // which it was silent in a week earlier as well, and it went on
        // after the window where the window ended before now.
        $cases = [
            'an exact week, from 7am' => [$parted, $day('2026-06-01 07:00'), ['time_from' => '2026-06-01', 'time_to' => '2026-06-07'], $day('2026-06-20 12:00'), $day('2026-06-07 22:30')],
            // last7 asked at 5am: midnight 7 days ago to now
            'the last 7 days at 5am, from 7am' => [$parted, $day('2026-06-03 07:00'), ['time_from' => '2026-06-03'], $day('2026-06-10 05:00'), $day('2026-06-09 22:30')],
            'a quiet first hour, from 1:20am' => [$around, $day('2026-06-01 01:20'), ['time_from' => '2026-06-01', 'time_to' => '2026-06-07'], $day('2026-06-20 12:00'), null],
        ];
        $nightsAsBefore = [
            'as cost_after' => self::lookAround('after', true),
            'as cost_existed' => self::lookAround('existed', true),
            'as cost_week_earlier' => self::lookAround('week_earlier', false),
        ];
        foreach ($cases as $name => [$cells, $firstCost, $params, $now, $lastCost]) {
            $db = $this->createMysqliMock([
                'SELECT user_timezone FROM 202_users' => ['user_timezone' => 'America/New_York'],
                'as cost_prior_grid' => [],
                'GROUP BY day_of_week, hour_of_day' => self::hourByDayRows($cells, $firstCost, null, $lastCost),
                'as cost_before' => self::spentBefore(true),
            ] + $nightsAsBefore);
            $result = (new ReportsController($db, 1, self::noLedger()))->hourByDay($params, $now);
            self::assertNull($result['not_scheduled_reason'], $name);
            self::assertNotNull($result['paste'], $name);
            if ($cells === $parted) {
                self::assertSame(56, $result['summary']['hours_not_judged'], "$name: the nights");
                self::assertSame(str_repeat("7:00 AM to 11:00 PM\n", 7), preg_replace('/^\w+: /m', '', $result['paste']['meta_tiktok'] . "\n"), $name);
            }

            // Nothing in the week before: it began inside the window.
            $db = $this->createMysqliMock([
                'SELECT user_timezone FROM 202_users' => ['user_timezone' => 'America/New_York'],
                'as cost_prior_grid' => [],
                'GROUP BY day_of_week, hour_of_day' => self::hourByDayRows($cells, $firstCost, null, $lastCost),
                'as cost_before' => self::spentBefore(false, false),
            ] + $nightsAsBefore);
            $result = (new ReportsController($db, 1, self::noLedger()))->hourByDay($params, $now);
            self::assertNull($result['paste'], "$name, begun inside the window");
            self::assertStringContainsString('had none in the 7 days before it', (string) $result['not_scheduled_reason'], $name);
        }
    }

    /**
     * A campaign that ran around the clock for weeks and stopped inside the
     * window (paused, out of budget): the hours after its last spend were
     * not seen running, so a schedule would switch them off for good. It
     * ran in those hours a week earlier, so the silence is a stop, not its
     * schedule. A campaign that goes on after the window, or that stops on
     * the window's last day, is held to the same.
     */
    public function testHourByDayWritesNoScheduleWhenTheCampaignStoppedInsideTheWindow(): void
    {
        $zone = new \DateTimeZone('America/New_York');
        $day = static fn (string $local): int => (new \DateTimeImmutable($local, $zone))->getTimestamp();
        $through = static function (int $days, int $hours): array {
            $cells = [];
            for ($i = 0; $i < $days * 24 + $hours; $i++) {
                $h = $i % 24;
                $cells[] = [intdiv($i, 24), $h, 40, $h >= 18 && $h <= 21 ? 3 : $i % 2, 20.0, 60.0];
            }

            return $cells;
        };
        $week = ['time_from' => '2026-06-01', 'time_to' => '2026-06-07'];
        $ranBefore = [
            'as cost_before' => self::lookAround('before', true),
            'as cost_existed' => self::lookAround('existed', true),
            'as cost_week_earlier' => self::lookAround('week_earlier', true),
        ];
        $answer = function (array $cells, int $lastCost, array $after) use ($day, $week, $ranBefore): array {
            $db = $this->createMysqliMock([
                'SELECT user_timezone FROM 202_users' => ['user_timezone' => 'America/New_York'],
                'as cost_prior_grid' => [],
                'GROUP BY day_of_week, hour_of_day' => self::hourByDayRows($cells, $day('2026-06-01 00:30'), null, $lastCost),
                'as cost_after' => $after,
            ] + $ranBefore);

            return (new ReportsController($db, 1, self::noLedger()))->hourByDay($week, $day('2026-06-20 12:00'));
        };

        // Stopped at Friday 00:00, nothing since.
        $stopped = $answer($through(4, 0), $day('2026-06-04 23:30'), self::lookAround('after', false, false));
        self::assertTrue($stopped['fitted']);
        self::assertNull($stopped['paste'], 'Friday to Sunday would have been switched off');
        self::assertNull($stopped['schedule']);
        self::assertStringContainsString(
            'the campaign stopped inside the window: its last cost, Thu 4 Jun 2026 11:30 PM, had none after it, so the window does not reach 72 of its 168 hours (Friday, Saturday and Sunday all day) while it ran',
            (string) $stopped['not_scheduled_reason']
        );
        self::assertStringNotContainsString('first cost', (string) $stopped['not_scheduled_reason'], 'it ran before the window');

        // Resumed spend does not make a pause into a recurring schedule
        // when we saw activity in those hours the previous week.
        $control = $answer($through(4, 0), $day('2026-06-04 23:30'), self::lookAround('after', true));
        self::assertStringContainsString('72 of its 168 hours', (string) $control['not_scheduled_reason']);
        self::assertNull($control['paste']);

        // A campaign that kept running all week.
        $running = $answer($through(7, 0), $day('2026-06-07 23:30'), self::lookAround('after', false, false));
        self::assertNull($running['not_scheduled_reason'], 'its last spend is in the last hour of the window');
        self::assertNotNull($running['paste']);
        self::assertStringNotContainsString('off all day', $running['paste']['meta_tiktok']);

        // Began Monday, stopped Tuesday 15:00, and never ran before: its
        // silence a week earlier is from before it existed, not a schedule.
        [$cells, $monday, $tuesday3pm] = self::mondayAndTuesdayAfternoon();
        $db = $this->createMysqliMock([
            'SELECT user_timezone FROM 202_users' => ['user_timezone' => 'America/New_York'],
            'as cost_prior_grid' => [],
            'GROUP BY day_of_week, hour_of_day' => self::hourByDayRows($cells, $monday + 1800, null, $tuesday3pm - 1800),
            'as cost_before' => self::lookAround('before', false, false),
            'as cost_after' => self::lookAround('after', false, false),
            'as cost_existed' => self::lookAround('existed', false, false),
            'as cost_week_earlier' => self::lookAround('week_earlier', false, false),
        ]);
        $brief = (new ReportsController($db, 1, self::noLedger()))->hourByDay($week, $day('2026-06-20 12:00'));
        self::assertNull($brief['paste']);
        self::assertStringContainsString(
            'the first cost in this window, Mon 1 Jun 2026 12:30 AM, had none in the 7 days before it, and the campaign stopped inside the window: its last cost, Tue 2 Jun 2026 2:30 PM, had none after it, so the window does not reach 129 of its 168 hours',
            (string) $brief['not_scheduled_reason']
        );

        // Stopped on the window's last day, at noon.
        $lastDay = $answer($through(6, 12), $day('2026-06-07 11:30'), self::lookAround('after', false, false));
        self::assertNull($lastDay['paste']);
        self::assertStringContainsString(
            'its last cost, Sun 7 Jun 2026 11:30 AM, had none after it, so the window does not reach 12 of its 168 hours (Sunday 12:00 PM to 12:00 AM)',
            (string) $lastDay['not_scheduled_reason']
        );
    }

    public function testHourByDayRefusesAnUnreadableFirstClick(): void
    {
        $rows = self::hourByDayRows(self::weekWithDeadNights());
        foreach ([
            'missing' => static function (array $row): array {
                unset($row['first_cost_at']);

                return $row;
            },
            'not a time' => static fn (array $row): array => ['first_cost_at' => 'soon'] + $row,
        ] as $name => $spoil) {
            $db = $this->createMysqliMock(['GROUP BY day_of_week, hour_of_day' => array_map($spoil, $rows)]);
            try {
                (new ReportsController($db, 1, self::noLedger()))->hourByDay([]);
                self::fail("$name: read as a time");
            } catch (DatabaseException $e) {
                self::assertStringContainsString('first_cost_at', (string) $e->getPrevious()?->getMessage(), $name);
            }
        }

        // A look around the window, when it is asked, must answer.
        $late = self::hourByDayRows(self::weekWithDeadNights(), 2000000000);
        foreach ([
            'no row' => [],
            'a column missing' => [['cost_before' => 1, 'click_before' => 1]],
            'not a flag' => [['cost_before' => 'yes', 'click_through_before' => 1, 'click_before' => 1]],
        ] as $name => $answer) {
            $db = $this->createMysqliMock(['GROUP BY day_of_week, hour_of_day' => $late, 'as cost_before' => $answer]);
            try {
                (new ReportsController($db, 1, self::noLedger()))->hourByDay(['time_from' => '2033-05-01'], 2000000000 + 30 * 86400);
                self::fail("$name: read as an answer");
            } catch (DatabaseException $e) {
                self::assertStringContainsString('look-around', (string) $e->getPrevious()?->getMessage(), $name);
            }
        }
    }

    /** @return list<array{0: int, 1: int, 2: int, 3: int, 4: float, 5: float}> */
    private static function weekWithDeadNights(bool $cost = true): array
    {
        $cells = [];
        for ($d = 0; $d < 7; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $leads = $h < 6 ? 0 : ($h >= 18 && $h <= 21 ? 10 : 5);
                $cells[] = [$d, $h, 200, $leads, $cost ? 100.0 : 0.0, $leads * 30.0];
            }
        }

        return $cells;
    }

    public function testHourByDayJudgesEachHourOfEachDay(): void
    {
        $db = $this->createMysqliMock([
            'SELECT user_timezone FROM 202_users' => ['user_timezone' => 'America/New_York'],
            'GROUP BY day_of_week, hour_of_day' => self::hourByDayRows(self::weekWithDeadNights()),
        ]);
        $result = (new ReportsController($db, 1, self::noLedger()))->hourByDay(['period' => 'last30']);

        self::assertTrue($result['fitted']);
        self::assertNull($result['not_fitted_reason']);
        self::assertSame(['cpa', false, 'cost', 'America/New_York'], [$result['metric'], $result['metric_set'], $result['exposure'], $result['timezone']]);
        self::assertCount(168, $result['data']);
        $night = $result['data'][2];
        self::assertSame([0, 'Mon', 2], [$night['day_of_week'], $night['day_name'], $night['hour_of_day']]);
        self::assertSame(['losing', true, null], [$night['verdict'], $night['off'], $night['bid_adjust']]);
        self::assertSame(99, $night['chance_worse'], 'never shown as certain');
        self::assertSame(100.0, $night['total_cost'], 'the report figures ride along');
        $evening = $result['data'][6 * 24 + 19];
        self::assertSame([6, 'Sun', 19, 50, false], [$evening['day_of_week'], $evening['day_name'], $evening['hour_of_day'], $evening['bid_adjust'], $evening['off']]);
        self::assertSame(42, $result['summary']['hours_off']);
        self::assertSame(42, $result['summary']['losing_hours']);
        self::assertCount(7, $result['schedule']);
        self::assertSame(['from_hour' => 0, 'to_hour' => 6, 'off' => true, 'not_judged' => false, 'bid_adjust' => null], $result['schedule'][0]['blocks'][0]);
        self::assertStringStartsWith("Day\tFrom\tTo\tBid adjustment\nMonday\t6:00 AM\t", $result['paste']['google_ads']);
        self::assertStringContainsString("Sunday: 6:00 AM to 12:00 AM", $result['paste']['meta_tiktok']);
        self::assertSame(50, $result['max_increase']);
    }

    public function testHourByDayReadsTheEveryDayRowAndClicksWithoutCost(): void
    {
        $prepared = [];
        $binds = [];
        $hours = array_values(array_filter(self::weekWithDeadNights(false), static fn (array $c): bool => $c[0] === 0));
        $db = $this->bindRecordingDb(['GROUP BY day_of_week, hour_of_day' => self::hourByDayRows($hours)], $prepared, $binds);
        $result = (new ReportsController($db, 1, self::noLedger()))->hourByDay(['same_every_day' => '1', 'max_increase' => '20']);

        $sql = implode("\n", $prepared);
        self::assertStringContainsString('0 as day_of_week', $sql, 'the days read as one row');
        self::assertStringNotContainsString('WEEKDAY(', $sql);
        self::assertSame(['conv_rate', 'click_throughs', true], [$result['metric'], $result['exposure'], $result['same_every_day']]);
        self::assertCount(24, $result['data']);
        self::assertSame([null, 'Every day'], [$result['data'][0]['day_of_week'], $result['data'][0]['day_name']]);
        self::assertSame(20, $result['data'][19]['bid_adjust'], 'held to max_increase');
        self::assertNull($result['data'][19]['lost'], 'no money is lost on clicks');
        self::assertNull($result['summary']['lost']);
        self::assertSame('Every day', $result['schedule'][0]['day_name']);
        // off 0-6, then 6-18 as bid, 18-22 raised, 22-24 as bid
        self::assertSame(1 + 7 * 3, count(explode("\n", $result['paste']['google_ads'])), 'three running blocks written for each of the seven days');
    }

    /**
     * Nights with free clicks and sales but no cost, and hours with no
     * clicks at all: neither is judged, neither gets a bid, and the schedule
     * and every paste leave them out.
     */
    public function testHourByDayLeavesHoursWithNoCostUnjudged(): void
    {
        $cells = [];
        for ($d = 0; $d < 7; $d++) {
            for ($h = 0; $h < 24; $h++) {
                if ($h < 3) {
                    $cells[] = [$d, $h, 50, 3, 0.0, 90.0];
                } elseif ($h >= 6) {
                    $cells[] = [$d, $h, 200, $h >= 18 && $h <= 21 ? 10 : 5, 100.0, 150.0];
                }
            }
        }
        $db = $this->createMysqliMock(['GROUP BY day_of_week, hour_of_day' => self::hourByDayRows($cells)]);
        $result = (new ReportsController($db, 1, self::noLedger()))->hourByDay(['metric' => 'cpa']);
        self::assertTrue($result['fitted']);
        $free = $result['data'][1];
        self::assertSame(['not_judged', null, null, null, false, 3], [$free['verdict'], $free['chance_worse'], $free['chance_better'], $free['bid_adjust'], $free['off'], $free['total_leads']]);
        $empty = $result['data'][4];
        self::assertSame(['no_traffic', null, null, false], [$empty['verdict'], $empty['chance_worse'], $empty['bid_adjust'], $empty['off']]);
        self::assertSame(['from_hour' => 0, 'to_hour' => 6, 'off' => false, 'not_judged' => true, 'bid_adjust' => null], $result['schedule'][0]['blocks'][0]);
        self::assertSame(42, $result['summary']['hours_not_judged']);
        self::assertSame(0, $result['summary']['hours_off']);
        self::assertStringStartsWith("Day\tFrom\tTo\tBid adjustment\nMonday\t6:00 AM\t", $result['paste']['google_ads']);
        self::assertDoesNotMatchRegularExpression('/^\w+\t12:00 AM\t/m', $result['paste']['google_ads'], 'no block starts at midnight');
        self::assertStringContainsString("Monday: 6:00 AM to 12:00 AM", $result['paste']['meta_tiktok']);
        self::assertStringNotContainsString('all day', $result['paste']['meta_tiktok']);
    }

    /**
     * With no window the report reads the last four weeks of whole days, so
     * a first look shows a week's pattern rather than today's part-day, and
     * says so; a window asked for is read as asked.
     */
    public function testHourByDayWithoutAWindowReadsTheLastFourWeeksOfWholeDays(): void
    {
        $now = 1794268800 + 15 * 3600; // 2026-11-10 15:00 UTC
        $prepared = [];
        $binds = [];
        $db = $this->bindRecordingDb([
            'SELECT user_timezone FROM 202_users' => [['user_timezone' => 'America/New_York']],
            // spending since before the window, so it reaches the whole week
            'GROUP BY day_of_week, hour_of_day' => self::hourByDayRows(self::weekWithDeadNights(), $now - 60 * 86400),
        ], $prepared, $binds);
        $result = (new ReportsController($db, 1, self::noLedger()))->hourByDay([], $now);

        $zone = new \DateTimeZone('America/New_York');
        [$from, $to] = [$result['window']['from'], $result['window']['to']];
        self::assertTrue($result['window']['defaulted']);
        $local = static fn (int $t): string => (new \DateTimeImmutable('@' . $t))
            ->setTimezone($zone)
            ->format('Y-m-d H:i:s');
        self::assertSame('2026-10-13 00:00:00', $local($from), '28 days before today, at midnight');
        self::assertSame('2026-11-10 00:00:00', $local($to + 1), 'today left out');
        self::assertSame(HourByDayAnswer::defaultWindow('America/New_York', $now), [$from, $to]);
        $main = array_values(array_filter(
            $binds,
            static fn (array $b): bool => str_contains($b['sql'], 'GROUP BY day_of_week, hour_of_day')
        ));
        self::assertCount(1, $main);
        self::assertContains($from, $main[0]['values']);
        self::assertContains($to, $main[0]['values']);
        self::assertTrue($result['fitted']);

        $asked = (new ReportsController($db, 1, self::noLedger()))->hourByDay(['period' => 'today'], $now);
        self::assertFalse($asked['window']['defaulted']);
        self::assertLessThan(86400 + 3600, $asked['window']['to'] - $asked['window']['from'], 'today, as asked');
    }

    public function testHourByDaySaysWhyItCannotJudge(): void
    {
        $db = $this->createMysqliMock(['GROUP BY day_of_week, hour_of_day' => self::hourByDayRows(self::weekWithDeadNights(false))]);
        $result = (new ReportsController($db, 1, self::noLedger()))->hourByDay(['metric' => 'cpa']);
        self::assertFalse($result['fitted']);
        self::assertStringContainsString('conv_rate', (string) $result['not_fitted_reason']);
        self::assertCount(168, $result['data']);
        self::assertNull($result['data'][0]['verdict']);
        self::assertSame(['cpa', true], [$result['metric'], $result['metric_set']]);
        self::assertNull($result['schedule']);
        self::assertNull($result['paste']);
    }

    public function testHourByDayRefusesWhatItCannotRead(): void
    {
        $controller = new ReportsController($this->createMysqliMock(), 1, self::noLedger());
        $refused = [
            [['metric' => 'cpc'], 'metric'],
            [['metric' => ['cpa']], 'metric'],
            [['target' => '25'], 'target'],
            [['metric' => 'cpa', 'target' => '0'], 'target'],
            [['metric' => 'cpa', 'target' => '25abc'], 'target'],
            [['max_increase' => '1000'], 'max_increase'],
            [['max_increase' => '-5'], 'max_increase'],
            [['same_every_day' => 'yes please'], 'same_every_day'],
            [['sort' => 'hour_of_day'], 'sort'],
        ];
        foreach ($refused as [$bad, $field]) {
            try {
                $controller->hourByDay($bad);
                self::fail('accepted ' . json_encode($bad));
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->getFieldErrors(), json_encode($bad));
            }
        }
    }

    public function testHourByDayRefusesACellOutsideTheWeek(): void
    {
        $db = $this->createMysqliMock(['GROUP BY day_of_week, hour_of_day' => self::hourByDayRows([[7, 3, 10, 1, 5.0, 0.0]])]);
        $this->expectException(DatabaseException::class);
        (new ReportsController($db, 1, self::noLedger()))->hourByDay([]);
    }

    private static function noLedger(): \Closure
    {
        return static fn (?int $from, ?int $to): ?\Prosper202\Spend\LedgerCost => null;
    }

    public function testOnlyADimensionReadFromTheConversionsAsksForTheirScope(): void
    {
        foreach (['goal', 'match_method', 'transaction'] as $dimension) {
            self::assertTrue(ReportsController::readsConversions(['breakdown' => $dimension]), $dimension);
            self::assertTrue(ReportsController::readsConversions(['by' => "campaign, $dimension"]), $dimension);
        }
        // An array is no dimension: reading it as text would warn before the 422.
        foreach ([[], ['breakdown' => 'campaign'], ['by' => 'campaign,keyword'], ['breakdown' => ['goal']], ['by' => ['goal']]] as $params) {
            self::assertFalse(ReportsController::readsConversions($params), json_encode($params, JSON_THROW_ON_ERROR));
        }
    }
}
