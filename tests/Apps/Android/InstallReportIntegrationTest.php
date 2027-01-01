<?php

declare(strict_types=1);

namespace Tests\Apps\Android;

use Api\V3\Controllers\AppReportController;
use Api\V3\Exception\ValidationException;
use Prosper202\Goals\GoalDefinition;
use Prosper202\Goals\GoalScope;
use Tests\TestCase;

/**
 * GET /apps/report with Android in it (plan §5.6, PR 11), against a real
 * database: the install figures, the goals those installs reached and what
 * they were credited, each breakdown, the funnel's goal rows, the trust
 * default, and the cross-platform rules (a one-platform grouping or filter
 * without its platform is a 422; totals are per platform plus a labelled
 * combined figure).
 *
 * The fixture, through the real intake: two attributed installs on
 * campaign 30's clicks (each the install goal at 2.50), one organic, one
 * forged (a tampered token, refuted); the first attributed install then
 * reaches the campaign's Level 3 ($4) and the app's own Tutorial goal
 * (after the install goal), and so does the organic install.
 *
 * @group integration
 */
final class InstallReportIntegrationTest extends TestCase
{
    use AndroidDatabase;

    private const U1 = '00000000-0000-4000-8000-0000000000a1';
    private const U2 = '00000000-0000-4000-8000-0000000000a2';
    private const U3 = '00000000-0000-4000-8000-0000000000a3';
    private const U4 = '00000000-0000-4000-8000-0000000000a4';

    private int $installGoal = 0;
    private int $level3 = 0;
    private int $tutorial = 0;

    private function seed(): void
    {
        $this->click(100);
        $this->click(101);
        $this->level3 = $this->campaignGoal(30, ['name' => 'Level 3', 'trigger' => ['event' => 'level_reached', 'where' => [['prop' => 'level', 'op' => 'gte', 'value' => 3]]],
            'value' => ['type' => 'fixed', 'amount' => 4]]);
        $this->installGoal = $this->goals->ensureBuiltinInstallGoal(1, 5, 1);
        $this->goals->attach(1, 30, $this->installGoal, null, true, 1);
        $this->tutorial = $this->goals->create(1, GoalScope::REGISTRATION, 5, GoalDefinition::parse([
            'name' => 'Tutorial', 'trigger' => ['event' => 'tutorial_done'], 'after' => [$this->installGoal],
            'within' => ['days' => 7, 'from' => 'install'],
        ]), 1);

        self::assertSame('attributed', $this->install(self::body(self::U1, 'p202=' . self::tokenFor(100)))['body']['data']['match']);
        self::assertSame('attributed', $this->install(self::body(self::U2, 'p202=' . self::tokenFor(101)))['body']['data']['match']);
        self::assertSame('organic', $this->install(self::body(self::U3, 'utm_source=google-play&utm_medium=organic'))['body']['data']['match']);
        $forged = substr(self::tokenFor(100), 0, -2) . 'xx';
        self::assertSame('bad_token', $this->install(self::body(self::U4, 'p202=' . $forged))['body']['data']['match']);

        $t = self::CLICK_TIME + 100;
        foreach ([self::U1, self::U3] as $uuid) {
            self::assertSame(200, $this->events($uuid, [
                ['event_id' => 'l3', 'name' => 'level_reached', 'occurred_at' => $t + 1, 'properties' => ['level' => 3]],
                ['event_id' => 't1', 'name' => 'tutorial_done', 'occurred_at' => $t + 2],
            ])['status']);
        }
    }

    /** @param array<string, mixed> $params */
    private function report(array $params): array
    {
        return (new AppReportController(self::$db, 1))->report($params);
    }

    /** @return array<string, mixed> */
    private static function jsonRound(array $value): array
    {
        return json_decode((string) json_encode($value), true);
    }

    public function testTheAndroidFiguresCountTrustedInstallsWithEveryOtherClassBesideThem(): void
    {
        $this->seed();
        $r = self::jsonRound($this->report(['platform' => 'android', 'group_by' => 'registration']));

        self::assertSame(['registration', 'android'], [$r['data']['group_by'], $r['data']['platform']]);
        self::assertSame('trusted-only', $r['meta']['trusted']);
        self::assertCount(1, $r['data']['groups'], 'user 1 has one Android app; user 2\'s is not theirs to see');
        $g = $r['data']['groups'][0];
        self::assertSame([5, 'Summit', 'com.example.summit', 'android'], [$g['registration_id'], $g['app_name'], $g['app_key'], $g['platform']]);
        self::assertSame(
            ['received' => 4, 'installs' => 2, 'organic' => 1, 'pending' => 0, 'trusted_count' => 2, 'refuted_count' => 1, 'unvouched_count' => 1, 'test_count' => 0],
            array_intersect_key($g, array_flip(['received', 'installs', 'organic', 'pending', 'trusted_count', 'refuted_count', 'unvouched_count', 'test_count']))
        );
        self::assertEqualsCanonicalizing(['attributed' => 2, 'organic' => 1, 'bad_token' => 1], $g['match_states']);
        self::assertSame(['not_requested' => 4], $g['integrity_states']);

        // The goals trusted installs reached: two installs (2.50 each, paid
        // on campaign 30), U1's Level 3 ($4, paid) and U1's Tutorial (tracked,
        // unpaid). The organic install's goals are not headline figures.
        self::assertSame(4, $g['goals_reached']);
        self::assertEqualsWithDelta(9.0, $g['revenue'], 0.00001);
        self::assertEqualsCanonicalizing([
            'install' => ['count' => 2, 'revenue' => 5],
            'Level 3' => ['count' => 1, 'revenue' => 4],
            'Tutorial' => ['count' => 1, 'revenue' => 0],
        ], $g['events']);

        // Totals are the ungrouped query, and agree here because nothing was cut.
        $t = $r['data']['totals'];
        self::assertSame(['android', 4, 2, 4], [$t['platform'], $t['received'], $t['installs'], $t['goals_reached']]);
        self::assertEqualsWithDelta(9.0, $t['revenue'], 0.00001);
        self::assertFalse($r['meta']['groups_truncated']);
    }

    /**
     * Codex P2 on PR #157: an outcome whose conversion was reversed or
     * deleted stays live (the funnel still counts it), but its revenue is
     * what the ledger kept — 0 — in every grouping and the totals, as in the
     * click's payout and MTA. The report used to keep summing the outcome's
     * own value.
     */
    public function testRevenueIsWhatTheLedgerKeptAfterAReversalAndADelete(): void
    {
        $this->seed();
        $repo = new \Prosper202\Conversion\MysqlConversionRepository(new \Prosper202\Database\Connection(self::$db));
        $l3 = self::$db->query("SELECT o.conversion_id FROM 202_goal_outcomes o WHERE o.goal_id = {$this->level3} AND o.superseded_at IS NULL
            AND o.subject_id = (SELECT install_row_id FROM 202_app_installs WHERE install_uuid = '" . self::U1 . "')")->fetch_assoc();
        self::assertNotNull($l3['conversion_id'] ?? null, 'U1 reached Level 3 with a ledger row');
        $l3Conv = (int) $l3['conversion_id'];
        // A network's reversal of that sale names it by transaction id.
        self::fixture("UPDATE 202_conversion_logs SET transaction_id = 'L3-TX' WHERE conv_id = $l3Conv");
        $rev = $repo->record(1, ['click_id' => 100, 'transaction_id' => 'L3-TX', 'reversal' => true, 'source' => 'postback'], \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID);
        self::assertSame($l3Conv, (int) $rev['reversesConvId']);

        $u2 = self::$db->query("SELECT o.conversion_id FROM 202_goal_outcomes o WHERE o.goal_id = {$this->installGoal} AND o.superseded_at IS NULL
            AND o.subject_id = (SELECT install_row_id FROM 202_app_installs WHERE install_uuid = '" . self::U2 . "')")->fetch_assoc();
        $repo->softDelete((int) $u2['conversion_id'], 1);

        // Kept: U1's install, 2.50. Reversed: U1's Level 3. Deleted: U2's install.
        $pick = [
            'registration' => static fn (array $g): bool => true,
            'day' => static fn (array $g): bool => true,
            'campaign' => static fn (array $g): bool => ($g['aff_campaign_id'] ?? null) === 30,
            'match-state' => static fn (array $g): bool => $g['match_state'] === 'attributed',
        ];
        foreach ($pick as $groupBy => $which) {
            $r = self::jsonRound($this->report(['platform' => 'android', 'group_by' => $groupBy]));
            $matching = array_values(array_filter($r['data']['groups'], $which));
            self::assertCount(1, $matching, "$groupBy: the group the trusted installs fall in");
            $g = $matching[0];
            self::assertSame(4, $g['goals_reached'], "$groupBy: the funnel still counts every outcome");
            self::assertEqualsWithDelta(2.5, $g['revenue'], 0.00001, "$groupBy: revenue is what the ledger kept");
            self::assertEqualsCanonicalizing([
                'install' => ['count' => 2, 'revenue' => 2.5],
                'Level 3' => ['count' => 1, 'revenue' => 0],
                'Tutorial' => ['count' => 1, 'revenue' => 0],
            ], $g['events'], $groupBy);
            self::assertEqualsWithDelta(2.5, $r['data']['totals']['revenue'], 0.00001, "$groupBy totals");
        }
        $byName = [];
        foreach (self::jsonRound($this->report(['platform' => 'android', 'group_by' => 'goal']))['data']['groups'] as $row) {
            $byName[$row['goal_name']] = [$row['goals_reached'], (float) $row['revenue']];
        }
        self::assertEquals(['install' => [2, 2.5], 'Level 3' => [1, 0.0], 'Tutorial' => [1, 0.0]], $byName, 'goal rows');
    }

    /**
     * U1's install earned 2.50 in the account's euros and its Level 3 sale 4
     * dollars; U2's install 2.50 with no currency recorded. No figure adds
     * two of them, in any grouping, and every install and goal counts once.
     */
    public function testRevenueInAnotherCurrencyIsBesideTheAccountsAndNeverInIt(): void
    {
        $this->seed();
        $had = self::$db->query('SELECT user_account_currency FROM 202_users_pref WHERE user_id = 1')->fetch_row();
        self::fixture('DELETE FROM 202_users_pref WHERE user_id = 1');
        self::fixture("INSERT INTO 202_users_pref SET user_id = 1, user_account_currency = 'EUR'");
        try {
            $rowOf = fn (int $goal, string $uuid): string => "conv_id = (SELECT o.conversion_id FROM 202_goal_outcomes o WHERE o.goal_id = $goal
                AND o.superseded_at IS NULL AND o.subject_id = (SELECT install_row_id FROM 202_app_installs WHERE install_uuid = '$uuid'))";
            self::fixture("UPDATE 202_conversion_logs SET currency = 'EUR' WHERE user_id = 1");
            self::fixture("UPDATE 202_conversion_logs SET currency = 'USD', transaction_id = 'L3-TX' WHERE " . $rowOf($this->level3, self::U1));
            self::fixture("UPDATE 202_conversion_logs SET currency = '' WHERE " . $rowOf($this->installGoal, self::U2));

            $usd = ['currency' => 'USD', 'conversions' => 1, 'amount' => 4];
            $none = ['currency' => null, 'conversions' => 1, 'amount' => 2.5];
            foreach (['registration', 'platform', 'day', 'campaign', 'match-state', 'integrity-state', 'ctit-flag'] as $groupBy) {
                $r = self::jsonRound($this->report(['platform' => 'android', 'group_by' => $groupBy]));
                self::assertSame(['EUR', [$usd, $none]], [$r['currency'], $r['other_currencies']], $groupBy);
                self::assertSame([2.5, 'EUR', [$usd, $none], 4], [$r['data']['totals']['revenue'], $r['data']['totals']['currency'],
                    $r['data']['totals']['other_currencies'], $r['data']['totals']['goals_reached']], $groupBy);
                $earning = array_values(array_filter($r['data']['groups'], static fn (array $g): bool => $g['goals_reached'] > 0));
                self::assertCount(1, $earning, $groupBy);
                self::assertSame([2.5, 'EUR', [$usd, $none], 4], [$earning[0]['revenue'], $earning[0]['currency'], $earning[0]['other_currencies'], $earning[0]['goals_reached']], $groupBy);
                self::assertEquals([
                    'install' => ['count' => 2, 'revenue' => 2.5, 'other_currencies' => [$none]],
                    'Level 3' => ['count' => 1, 'revenue' => 0, 'other_currencies' => [$usd]],
                    'Tutorial' => ['count' => 1, 'revenue' => 0],
                ], $earning[0]['events'], $groupBy);
                foreach ($r['data']['groups'] as $group) {
                    self::assertSame('EUR', $group['currency']);
                    self::assertTrue($group['goals_reached'] > 0 || !array_key_exists('other_currencies', $group), 'a row without the key has none');
                }
            }

            $rows = array_column(self::jsonRound($this->report(['platform' => 'android', 'group_by' => 'goal']))['data']['groups'], null, 'goal_name');
            self::assertSame([2, 2, 2.5, [$none]], [$rows['install']['installs'], $rows['install']['goals_reached'], $rows['install']['revenue'], $rows['install']['other_currencies']]);
            self::assertEquals([1, 1, 0, [$usd]], [$rows['Level 3']['installs'], $rows['Level 3']['goals_reached'], $rows['Level 3']['revenue'], $rows['Level 3']['other_currencies']]);
            self::assertArrayNotHasKey('other_currencies', $rows['Tutorial']);

            $all = self::jsonRound($this->report(['platform' => 'all', 'group_by' => 'platform']));
            self::assertSame([2.5, 'EUR', [$usd, $none]], [$all['data']['totals']['combined']['revenue'], $all['data']['totals']['combined']['currency'], $all['data']['totals']['combined']['other_currencies']]);
            self::assertSame([['ios', 'EUR'], ['android', 'EUR']], array_map(static fn (array $g): array => [$g['platform'], $g['currency']], $all['data']['groups']));
            self::assertSame([$usd, $none], $all['other_currencies']);
            $ios = $this->report([]);
            self::assertSame(['EUR', []], [$ios['currency'], $ios['other_currencies']]);

            // Taken back in full: the sale is still listed, with nothing left of it.
            (new \Prosper202\Conversion\MysqlConversionRepository(new \Prosper202\Database\Connection(self::$db)))->record(1, ['click_id' => 100,
                'transaction_id' => 'L3-TX', 'reversal' => true, 'source' => 'postback'], \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID);
            self::assertEquals([['amount' => 0] + $usd, $none], $this->report(['platform' => 'android'])['other_currencies']);
        } finally {
            self::fixture('DELETE FROM 202_users_pref WHERE user_id = 1');
            if ($had !== null) {
                self::fixture("INSERT INTO 202_users_pref SET user_id = 1, user_account_currency = '" . $had[0] . "'");
            }
        }
    }

    public function testEachBreakdownGroupsTheSameInstalls(): void
    {
        $this->seed();

        $byCampaign = self::jsonRound($this->report(['platform' => 'android', 'group_by' => 'campaign']))['data']['groups'];
        $campaigns = [];
        foreach ($byCampaign as $g) {
            $campaigns[(string) ($g['aff_campaign_id'] ?? 'none')] = [$g['received'], $g['installs'], $g['aff_campaign_name']];
        }
        self::assertSame([2, 2, 'c30'], $campaigns['30'], 'the two attributed installs, by their clicks\' campaign');
        self::assertSame([2, 0, null], $campaigns['none'], 'the organic and the forged install have no campaign of the user\'s');

        $byState = self::jsonRound($this->report(['platform' => 'android', 'group_by' => 'match-state']))['data']['groups'];
        $states = array_column($byState, 'received', 'match_state');
        ksort($states);
        self::assertSame(['attributed' => 2, 'bad_token' => 1, 'organic' => 1], $states);

        $byIntegrity = self::jsonRound($this->report(['platform' => 'android', 'group_by' => 'integrity-state']))['data']['groups'];
        self::assertSame([['not_requested', 4]], array_map(static fn (array $g): array => [$g['integrity_state'], $g['received']], $byIntegrity));

        $byDay = self::jsonRound($this->report(['platform' => 'android', 'group_by' => 'day']))['data']['groups'];
        self::assertSame([gmdate('Y-m-d', $this->clock)], array_column($byDay, 'date'));
        self::assertSame(2, $byDay[0]['installs']);
    }

    /**
     * A redirector re-click gives U1's click another 202_clicks row, an hour
     * on, on campaign 31, and records it as the latest visit: the install is
     * one install, under the click's latest visit, in every grouping, the
     * totals and the goal rows. So is one whose latest visit a fast clock
     * stamped two days from now.
     *
     * @dataProvider latestVisits
     */
    public function testAnInstallOnAReClickedClickCountsOnceUnderItsLatestVisit(int $at): void
    {
        $this->seed();
        $this->campaign(31, null);
        $this->click(100, 31, 1, $at);
        \Prosper202\Click\LatestVisit::refresh($this->conn, 100);

        $byCampaign = self::jsonRound($this->report(['platform' => 'android', 'group_by' => 'campaign']))['data'];
        $campaigns = [];
        foreach ($byCampaign['groups'] as $g) {
            $key = (string) ($g['aff_campaign_id'] ?? 'none');
            $campaigns[$key] = [$g['received'], $g['installs'], $g['goals_reached']];
        }
        ksort($campaigns);
        self::assertSame(
            ['30' => [1, 1, 1], '31' => [1, 1, 3], 'none' => [2, 0, 0]],
            $campaigns,
            'U2 on campaign 30, U1 on 31 only'
        );

        $t = self::jsonRound($this->report(['platform' => 'android', 'group_by' => 'registration']))['data']['totals'];
        self::assertSame([4, 2, 4], [$t['received'], $t['installs'], $t['goals_reached']]);
        self::assertEqualsWithDelta(9.0, $t['revenue'], 0.00001);

        $goals = $this->report(['platform' => 'android', 'group_by' => 'goal', 'registration_id' => '5']);
        $installs = array_column(self::jsonRound($goals)['data']['groups'], 'installs', 'goal_name');
        self::assertSame(['Level 3' => 1, 'Tutorial' => 1, 'install' => 2], array_sort_keys($installs));
    }

    /** @return iterable<string, array{int}> */
    public static function latestVisits(): iterable
    {
        yield 'an hour on' => [self::CLICK_TIME + 3600];
        yield 'ahead of the clock' => [time() + 2 * 86400];
    }

    /**
     * The totals are every group's, whatever the limit left out, their
     * states and goals in one order whichever group each came from; and
     * groups of one size stay in their key's order.
     */
    public function testALimitCutsTheGroupsAndNotTheTotals(): void
    {
        $this->seed();
        foreach ([self::U1 => 'missing', self::U2 => 'valid', self::U4 => 'invalid'] as $uuid => $state) {
            self::$db->query("UPDATE 202_app_installs SET integrity_state = '$state' WHERE install_uuid = '$uuid'");
        }
        $by = ['platform' => 'android', 'group_by' => 'match-state'];
        $all = self::jsonRound($this->report($by));
        self::assertSame(['attributed', 'bad_token', 'organic'], array_column($all['data']['groups'], 'match_state'));
        self::assertSame(
            ['attributed' => 2, 'bad_token' => 1, 'organic' => 1],
            $all['data']['totals']['match_states']
        );
        self::assertSame(
            ['invalid' => 1, 'missing' => 1, 'not_requested' => 1, 'valid' => 1],
            $all['data']['totals']['integrity_states']
        );
        self::assertSame(['Level 3', 'install', 'Tutorial'], array_keys($all['data']['totals']['events']));

        $cut = self::jsonRound($this->report($by + ['limit' => '1']));
        self::assertTrue($cut['meta']['groups_truncated']);
        self::assertSame([$all['data']['groups'][0]], $cut['data']['groups']);
        self::assertSame($all['data']['totals'], $cut['data']['totals']);

        // Two days: the newest is kept, and a goal both reached is one event.
        self::$db->query('UPDATE 202_app_installs SET received_at = received_at + 86400'
            . " WHERE install_uuid IN ('" . self::U1 . "', '" . self::U4 . "')");
        $byDay = ['platform' => 'android', 'group_by' => 'day'];
        $days = self::jsonRound($this->report($byDay));
        self::assertSame([1, 3], array_column($days['data']['groups'], 'goals_reached'), 'oldest first');
        self::assertSame($all['data']['totals'], $days['data']['totals']);
        $newest = self::jsonRound($this->report($byDay + ['limit' => '1']))['data'];
        self::assertSame([$days['data']['groups'][1]], $newest['groups']);
        self::assertSame($all['data']['totals'], $newest['totals']);
    }

    public function testCampaignPageBoundsMemoryAndCountsAllInstalls(): void
    {
        $this->seed();
        $by = ['platform' => 'android', 'group_by' => 'campaign'];
        $before = self::jsonRound($this->report($by));
        // Even the two installs without a campaign can head the page. Their
        // NULL group must stay distinct from the other campaigns left out.
        $first = self::jsonRound($this->report($by + ['limit' => 1]));
        self::assertNull($first['data']['groups'][0]['aff_campaign_id']);
        self::assertSame($before['data']['totals'], $first['data']['totals']);
        self::assertTrue($first['meta']['groups_truncated']);

        // A different campaign per click. Insert in sets, keeping the test
        // itself small even when every campaign has to be counted.
        for ($i = 1000; $i < 6000; $i += 500) {
            $clicks = [];
            for ($id = $i; $id < $i + 500; $id++) {
                $clicks[] = "($id, 1, $id, 70, 0, " . self::CLICK_TIME . ')';
            }
            self::fixture('INSERT INTO 202_clicks'
                . ' (click_id, user_id, aff_campaign_id, ppc_account_id, click_cpc, click_time)'
                . ' VALUES ' . implode(',', $clicks));
        }
        self::fixture("INSERT INTO 202_app_installs
            (user_id, registration_id, install_uuid, click_id, match_state, trusted, received_at)
            SELECT 1, 5, UUID(), click_id, 'attributed', 1, click_time + 1 FROM 202_clicks WHERE click_id >= 1000");

        memory_reset_peak_usage();
        $start = memory_get_usage();
        $page = self::jsonRound($this->report($by + ['limit' => 2]));
        self::assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $start);
        self::assertTrue($page['meta']['groups_truncated']);
        self::assertSame($before['data']['groups'], $page['data']['groups']);
        self::assertSame(5004, $page['data']['totals']['received']);
        self::assertSame(5002, $page['data']['totals']['installs']);
        self::assertSame($before['data']['totals']['events'], $page['data']['totals']['events']);

        $trusted = self::jsonRound($this->report($by + ['limit' => 1, 'trusted' => '1']));
        self::assertSame([30], array_column($trusted['data']['groups'], 'aff_campaign_id'));
        self::assertSame(5002, $trusted['data']['totals']['received']);
    }

    public function testRegistrationLimitKeepsTiesInIdOrderAndOmittedGoalsInTotals(): void
    {
        $this->seed();
        self::fixture("INSERT INTO 202_app_registrations SET registration_id=7, user_id=1, platform='android',
            app_key='com.example.second', app_name='Second', app_token=REPEAT('c',64), created_at=1, updated_at=1");
        self::fixture("UPDATE 202_app_installs SET registration_id = 7
            WHERE install_uuid IN ('" . self::U1 . "', '" . self::U3 . "')");
        $by = ['platform' => 'android', 'group_by' => 'registration'];
        $all = self::jsonRound($this->report($by + ['limit' => 2]));
        self::assertFalse($all['meta']['groups_truncated']);
        self::assertSame(['Summit', 'Second'], array_column($all['data']['groups'], 'app_name'));
        $page = self::jsonRound($this->report($by + ['limit' => 1]));
        self::assertTrue($page['meta']['groups_truncated']);
        self::assertSame([$all['data']['groups'][0]], $page['data']['groups']);
        self::assertSame(1, $page['data']['groups'][0]['goals_reached']);
        self::assertSame(4, $page['data']['totals']['goals_reached']);
        self::assertSame($all['data']['totals'], $page['data']['totals']);
    }

    /**
     * Only an install's campaign is its click's: every other grouping
     * answers while another session holds the click table, whose join asks
     * each of its partitions for each install.
     */
    public function testOnlyTheCampaignReadsTheClicks(): void
    {
        $this->seed();
        $android = ['platform' => 'android'];
        $free = [];
        foreach (['day', 'registration', 'platform', 'match-state', 'integrity-state', 'ctit-flag', 'goal'] as $by) {
            $free[$by] = self::jsonRound($this->report($android + ['group_by' => $by]));
        }

        $locker = new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::assertTrue($locker->query('LOCK TABLES 202_clicks WRITE'));
        self::assertTrue(self::$db->query('SET SESSION lock_wait_timeout = 1'));
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        try {
            foreach ($free as $by => $answer) {
                self::assertSame($answer, self::jsonRound($this->report($android + ['group_by' => $by])), $by);
            }
            foreach ([['group_by' => 'campaign'], ['group_by' => 'day', 'aff_campaign_id' => '30']] as $reads) {
                try {
                    $this->report($android + $reads);
                    self::fail('the lock holds the click table');
                } catch (\mysqli_sql_exception $e) {
                    self::assertSame(1205, $e->getCode(), $e->getMessage());
                }
            }
        } finally {
            mysqli_report(MYSQLI_REPORT_STRICT);
            self::$db->query('SET SESSION lock_wait_timeout = DEFAULT');
            $locker->close();
        }
    }

    public function testTheGoalRowsAreTheFunnel(): void
    {
        $this->seed();
        $rows = self::jsonRound($this->report(['platform' => 'android', 'group_by' => 'goal', 'registration_id' => '5']))['data']['groups'];
        $byName = [];
        foreach ($rows as $row) {
            $byName[$row['goal_name']] = $row;
        }
        self::assertSame(['Level 3', 'Tutorial', 'install'], array_keys(array_sort_keys($byName)));
        self::assertSame([2, 1, 0, 'install'], [$byName['install']['installs'], $byName['install']['unvouched_count'], $byName['install']['refuted_count'], $byName['install']['builtin']],
            'two trusted installs and the organic one reached the install goal; the forged one reached nothing');
        self::assertSame([1, 1, [$this->installGoal], 'registration', 5], [$byName['Tutorial']['installs'], $byName['Tutorial']['unvouched_count'],
            $byName['Tutorial']['after'], $byName['Tutorial']['goal_scope'], $byName['Tutorial']['goal_scope_id']], 'the step says what it comes after');
        self::assertSame([1, 4.0], [$byName['Level 3']['goals_reached'], (float) $byName['Level 3']['revenue']]);
    }

    public function testAnExplicitTrustClassRecomputesTheGoalsOverIt(): void
    {
        $this->seed();
        $r = self::jsonRound($this->report(['platform' => 'android', 'group_by' => 'platform', 'trusted' => 'unvouched']));
        self::assertSame('as-filtered', $r['meta']['trusted']);
        $g = $r['data']['groups'][0];
        self::assertSame([1, 1, 1, 2], [$g['received'], $g['installs'], $g['unvouched_count'], $g['goals_reached']],
            'the organic install, counted as the class the filter selected: its install goal and Tutorial (Level 3 is campaign 30\'s, and an organic install has no campaign)');
        self::assertEqualsWithDelta(0.0, $g['revenue'], 0.00001, 'nothing an organic install reaches is paid');
    }

    /**
     * `installs` means one thing in every grouping: distinct installs of the
     * class the figures count. The install groupings partition the installs,
     * so their rows sum to the totals'; the goal rows count the installs of
     * that class that reached each goal, once each, so none exceeds them.
     * The goal grouping counted the filtered class while every other
     * grouping counted trusted installs whatever the filter said (#180).
     */
    public function testInstallsMeanTheSameInEveryGroupingUnderEveryTrustFilter(): void
    {
        $this->seed();
        $expected = ['' => 2, 'trusted' => 2, 'refuted' => 1, 'unvouched' => 1];
        foreach ($expected as $trusted => $count) {
            $params = ['platform' => 'android'] + ($trusted !== '' ? ['trusted' => $trusted] : []);
            $totals = null;
            foreach (['day', 'registration', 'platform', 'campaign', 'match-state', 'integrity-state'] as $groupBy) {
                $r = self::jsonRound($this->report($params + ['group_by' => $groupBy]))['data'];
                $totals = $totals ?? $r['totals']['installs'];
                self::assertSame($totals, $r['totals']['installs'], "trusted=$trusted: the totals do not depend on the grouping ($groupBy)");
                self::assertSame($totals, array_sum(array_column($r['groups'], 'installs')), "trusted=$trusted: the $groupBy rows sum to the totals");
            }
            self::assertSame($count, $totals, "trusted=$trusted: installs is the class the figures count");

            $goals = self::jsonRound($this->report($params + ['group_by' => 'goal']))['data'];
            self::assertSame($totals, $goals['totals']['installs'], "trusted=$trusted: goal grouping, same totals");
            foreach ($goals['groups'] as $row) {
                self::assertLessThanOrEqual($totals, $row['installs'], "trusted=$trusted: goal " . $row['goal_name'] . ' counts no install twice');
            }
            $install = array_values(array_filter($goals['groups'], static fn (array $row): bool => $row['builtin'] === 'install'));
            // Every install of a class that reached anything reached the
            // install goal first; the forged (refuted) one reached nothing.
            self::assertSame($trusted === 'refuted' ? [] : [$count], array_column($install, 'installs'), "trusted=$trusted: the install goal's row");
        }
    }

    public function testBothPlatformsTogether(): void
    {
        $this->seed();
        $r = self::jsonRound($this->report(['platform' => 'all', 'group_by' => 'platform']));
        self::assertSame('all', $r['data']['platform']);
        self::assertSame(['ios', 'android'], array_column($r['data']['groups'], 'platform'));
        self::assertSame(0, $r['data']['groups'][0]['installs'], 'no postbacks: the iOS row is zeros, not missing');
        self::assertSame(['ios', 'android', 'combined'], array_keys($r['data']['totals']));
        self::assertSame(2, $r['data']['totals']['combined']['installs']);
        self::assertSame(4, $r['data']['totals']['combined']['goals_reached']);
        self::assertEqualsWithDelta(9.0, $r['data']['totals']['combined']['revenue'], 0.00001);
        foreach (['installs', 'revenue', 'goals_reached', 'trusted_count', 'events'] as $shared) {
            self::assertArrayHasKey($shared, $r['data']['groups'][0], "every row carries $shared, iOS rows included");
        }
    }

    /**
     * Left out, platform is iOS: the report's meaning before Android
     * installs existed, so a client that never names one reads what it
     * always read, and the answer says whose it is.
     */
    public function testNoPlatformIsIosAsBeforeAndroid(): void
    {
        $this->seed();
        $r = self::jsonRound($this->report(['group_by' => 'ad-network', 'signature' => 'valid']));
        self::assertSame(['ios', 'ios'], [$r['data']['platform'], $r['meta']['platform']]);
        self::assertSame(['ios', 'ios'], [$r['data']['platform'], $r['data']['totals']['platform']], 'iOS totals, not {ios, android, combined}');
    }

    /** @return iterable<string, array{0: array<string, string>, 1: string, 2: string}> */
    public static function oneSidedRequests(): iterable
    {
        yield 'an iOS grouping with both platforms' => [['group_by' => 'ad-network', 'platform' => 'all'], 'group_by', 'platform=ios'];
        yield 'an iOS grouping on Android' => [['group_by' => 'country', 'platform' => 'android'], 'group_by', 'platform=ios'];
        yield 'an Android grouping by default' => [['group_by' => 'goal'], 'group_by', 'platform=android'];
        yield 'an Android grouping with both platforms' => [['group_by' => 'goal', 'platform' => 'all'], 'group_by', 'platform=android'];
        yield 'an Android grouping on iOS' => [['group_by' => 'match-state', 'platform' => 'ios'], 'group_by', 'platform=android'];
        yield 'a postback filter with both platforms' => [['signature' => 'valid', 'platform' => 'all'], 'signature', 'platform=ios'];
        yield 'an install filter by default' => [['match_state' => 'organic'], 'match_state', 'platform=android'];
        yield 'an install filter on iOS' => [['match_state' => 'organic', 'platform' => 'ios'], 'match_state', 'platform=android'];
        yield 'a platform nobody has' => [['platform' => 'windows'], 'platform', 'ios (the default), android or all'];
        yield 'an unknown state' => [['platform' => 'android', 'match_state' => 'maybe'], 'match_state', 'attributed'];
        yield 'a cast trust class' => [['platform' => 'android', 'trusted' => 'yes'], 'trusted', 'unvouched'];
    }

    /**
     * @dataProvider oneSidedRequests
     * @param array<string, string> $params
     */
    public function testAOneSidedGroupingOrFilterNeedsItsPlatform(array $params, string $field, string $says): void
    {
        try {
            $this->report($params);
            self::fail('a report that would silently leave one platform out was answered');
        } catch (ValidationException $e) {
            self::assertArrayHasKey($field, $e->getFieldErrors());
            self::assertStringContainsString($says, $e->getFieldErrors()[$field]);
        }
    }
}

/**
 * @param array<string, mixed> $a
 * @return array<string, mixed>
 */
function array_sort_keys(array $a): array
{
    ksort($a);

    return $a;
}
