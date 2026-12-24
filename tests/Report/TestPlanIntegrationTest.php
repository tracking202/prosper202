<?php

declare(strict_types=1);

namespace Tests\Report;

use Api\V3\Controllers\TestPlansController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\DataEngine\ClickRollupSql;

/**
 * GET /landing-pages/{id}/test-plan and /rotators/{id}/rules/{ruleId}/test-plan,
 * and the Test Planner's list of tests, over clicks the rollup wrote: the
 * plan is read from the test's own rate, traffic, weights and first click
 * (in the account's zone), with another account's page, rotator and clicks
 * beside them.
 *
 * @group integration
 */
final class TestPlanIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 5731;
    private const OTHER = 5732;
    private const ZONE = 'Asia/Kolkata';

    /**
     * The lift the measured plans look for. The fixture's page gets a few
     * visitors a day over a first click pinned to 20:00 UTC, so its measured
     * traffic changes with the hour the suite runs: at the default 10% its
     * plan sat at the ten-year limit and was refused after about 21:00 UTC.
     * At 50% it needs well under a year at any hour.
     */
    private const MEASURED_MDE = ['mde' => '50'];

    /** @var array<string, int> */
    private static array $ids = [];

    private static int $first = 0;

    /** When the fixture's weights were saved: before every click. */
    private static int $setAt = 0;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        self::$setAt = time() - 86400 * 500;
        self::seed();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
        }
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    private static function cleanUp(): void
    {
        foreach ([self::USER, self::OTHER] as $u) {
            foreach (['202_clicks_rotator', '202_clicks_tracking', '202_clicks_record'] as $t) {
                self::$db->query("DELETE x FROM $t x INNER JOIN 202_clicks c ON c.click_id = x.click_id WHERE c.user_id = $u");
            }
            self::$db->query("DELETE FROM 202_clicks WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_dataengine WHERE user_id = $u");
            self::$db->query("DELETE rr FROM 202_rotator_rules_redirects rr INNER JOIN 202_rotator_rules ru ON ru.id = rr.rule_id"
                . " INNER JOIN 202_rotators ro ON ro.id = ru.rotator_id WHERE ro.user_id = $u");
            self::$db->query("DELETE ru FROM 202_rotator_rules ru INNER JOIN 202_rotators ro ON ro.id = ru.rotator_id WHERE ro.user_id = $u");
            self::$db->query("DELETE FROM 202_rotators WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_landing_page_split_tests WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_landing_pages WHERE user_id = $u");
            self::$db->query("DELETE FROM 202_users WHERE user_id = $u");
        }
        self::$db->query("DELETE FROM 202_tracking_c4 WHERE c4 IN ('tpShort', 'tpLong', 'tpStray')");
    }

    private static function page(int $user, string $name, int $deleted = 0): int
    {
        return self::insert("INSERT INTO 202_landing_pages SET user_id = $user, aff_campaign_id = 0,"
            . ' landing_page_nickname = ' . self::str($name) . ", landing_page_url = 'https://example.com/lp',"
            . " landing_page_deleted = $deleted, landing_page_time = " . time());
    }

    private static function splitTest(int $page, int $user, string $variants): void
    {
        self::row('202_landing_page_split_tests', [
            'landing_page_id' => $page, 'user_id' => $user, 'split_status' => 1, 'split_overwrite_c4' => 0,
            'split_variants' => $variants, 'split_updated_at' => self::$setAt,
        ]);
    }

    private static function seed(): void
    {
        self::user(self::USER, self::ZONE);
        self::user(self::OTHER);
        $i = &self::$ids;
        $fifty = '[{"name":"tpShort","weight":50},{"name":"tpLong","weight":50}]';
        $i['lp'] = self::page(self::USER, 'tp b page');
        $i['lpQuiet'] = self::page(self::USER, 'tp a quiet page');
        $i['lpAll'] = self::page(self::USER, 'tp c every click converts');
        $i['lpNoTest'] = self::page(self::USER, 'tp page no test');
        $i['lpDeleted'] = self::page(self::USER, 'tp deleted page', 1);
        $i['lpOther'] = self::page(self::OTHER, 'tp other page');
        self::splitTest($i['lp'], self::USER, $fifty);
        self::splitTest($i['lpQuiet'], self::USER, $fifty);
        self::splitTest($i['lpAll'], self::USER, $fifty);
        self::splitTest($i['lpDeleted'], self::USER, $fifty);
        self::splitTest($i['lpOther'], self::OTHER, $fifty);
        $i['c4short'] = self::insert("INSERT INTO 202_tracking_c4 SET c4 = 'tpShort'");
        $i['c4long'] = self::insert("INSERT INTO 202_tracking_c4 SET c4 = 'tpLong'");
        $i['c4stray'] = self::insert("INSERT INTO 202_tracking_c4 SET c4 = 'tpStray'");

        $i['rot'] = self::insert('INSERT INTO 202_rotators SET public_id = 0, user_id = ' . self::USER . ", name = 'tp rotator'");
        $i['rotOther'] = self::insert('INSERT INTO 202_rotators SET public_id = 0, user_id = ' . self::OTHER . ", name = 'tp other'");
        $i['rule'] = self::insert("INSERT INTO 202_rotator_rules SET rotator_id = {$i['rot']}, rule_name = 'tp split', status = 1, position = 2");
        $i['ruleUnnamed'] = self::insert("INSERT INTO 202_rotator_rules SET rotator_id = {$i['rot']}, rule_name = '', status = 1, position = 1");
        $i['ruleOne'] = self::insert("INSERT INTO 202_rotator_rules SET rotator_id = {$i['rot']}, rule_name = 'tp single', status = 1, position = 3");
        $i['ruleOther'] = self::insert("INSERT INTO 202_rotator_rules SET rotator_id = {$i['rotOther']}, rule_name = 'tp theirs', status = 1");
        $dest = static fn (int $rule, string $name, string $weight): int => self::insert('INSERT INTO 202_rotator_rules_redirects SET rule_id = '
            . $rule . ', name = ' . self::str($name) . ', weight = ' . self::str($weight) . ", redirect_url = 'https://example.com/d'");
        $i['dA'] = $dest($i['rule'], 'A', '70');
        $i['dB'] = $dest($i['rule'], 'B', '30');
        $i['dOff'] = $dest($i['rule'], 'Paused', '0');
        // Two destinations, one sent nobody: listed, and refused when planned.
        $dest($i['ruleUnnamed'], 'Only', '100');
        $dest($i['ruleUnnamed'], 'Off', '0');
        $dest($i['ruleOne'], 'Alone', '100');
        $dest($i['ruleOther'], 'X', '50');
        $dest($i['ruleOther'], 'Y', '50');

        // 20:00 UTC is the next day in Kolkata. Two UTC dates back keeps
        // the first of seven clicks between 28 and 52 hours old,
        // within the ten-year plan limit even just before midnight UTC.
        self::$first = (int) (new \DateTimeImmutable('-2 days 20:00', new \DateTimeZone('UTC')))->format('U');
        $recent = time() - 600;
        $n = 0;
        $click = static function (array $c, ?int $c4, ?array $rotator) use (&$n, $recent): void {
            $n++;
            $id = 573100 + $n;
            self::row('202_clicks', $c + [
                'click_id' => $id, 'user_id' => self::USER, 'aff_campaign_id' => 0, 'landing_page_id' => 0,
                'ppc_account_id' => 0, 'click_cpc' => 0.1, 'click_payout' => 0, 'click_lead' => 0,
                'click_filtered' => 0, 'click_bot' => 0, 'click_alp' => 0, 'click_time' => $recent,
                'rotator_id' => 0, 'rule_id' => 0,
            ]);
            self::row('202_clicks_record', ['click_id' => $id, 'click_id_public' => $id, 'click_out' => 0]);
            if ($c4 !== null) {
                self::row('202_clicks_tracking', ['click_id' => $id, 'c1_id' => 0, 'c2_id' => 0, 'c3_id' => 0, 'c4_id' => $c4]);
            }
            if ($rotator !== null) {
                self::row('202_clicks_rotator', ['click_id' => $id] + $rotator);
            }
        };
        $lp = ['landing_page_id' => $i['lp']];
        $lead = ['click_lead' => 1, 'click_payout' => 10];
        // tpShort: 4 visitors, 2 leads, the first two UTC dates ago; tpLong: 3 visitors, 1 lead.
        $click($lp + $lead + ['click_time' => self::$first], $i['c4short'], null);
        $click($lp + $lead, $i['c4short'], null);
        $click($lp, $i['c4short'], null);
        $click($lp, $i['c4short'], null);
        $click($lp + $lead, $i['c4long'], null);
        $click($lp, $i['c4long'], null);
        $click($lp, $i['c4long'], null);
        // A page whose every click converts: a rate no lift can be planned on.
        foreach ([$i['c4short'], $i['c4short'], $i['c4long'], $i['c4long']] as $c4) {
            $click(['landing_page_id' => $i['lpAll']] + $lead, $c4, null);
        }
        // Clicks on the page that went to no version of the test, one before
        // its first: not the test's traffic, so neither its start nor its pace.
        $click($lp + ['click_time' => self::$first - 1800], $i['c4stray'], null);
        $click($lp, $i['c4stray'], null);
        $click($lp, $i['c4stray'], null);
        // Another account's clicks on this page, with leads, earlier still.
        $click(['user_id' => self::OTHER, 'landing_page_id' => $i['lp'], 'click_time' => self::$first - 86400] + $lead, $i['c4long'], null);

        $through = static fn (int $d): array => ['rotator_id' => $i['rot'], 'rule_id' => $i['rule'], 'rule_redirect_id' => $d];
        // A: 3 visitors, 1 lead; B: 1 visitor, no lead.
        $click(['rotator_id' => $i['rot']] + $lead, null, $through($i['dA']));
        $click(['rotator_id' => $i['rot']], null, $through($i['dA']));
        $click(['rotator_id' => $i['rot']], null, $through($i['dA']));
        $click(['rotator_id' => $i['rot']], null, $through($i['dB']));
        // The destination weighted 0 had clicks, one before the others.
        $click(['rotator_id' => $i['rot'], 'click_time' => self::$first - 1800], null, $through($i['dOff']));
        $click(['rotator_id' => $i['rot']], null, $through($i['dOff']));

        self::q(ClickRollupSql::insertSelect('202_dataengine', '2c.user_id IN (' . self::USER . ', ' . self::OTHER . ')'));
    }

    private function controller(int $user = self::USER): TestPlansController
    {
        return new TestPlansController(self::$db, $user);
    }

    /** @return array<string, string> */
    private static function window(array $more = []): array
    {
        return ['time_from' => (string) (self::$first - 3600), 'time_to' => (string) (time() + 3600)] + $more;
    }

    public function testThePlannerListsTheAccountsTestsOnly(): void
    {
        $i = self::$ids;
        $setAt = self::$setAt;
        self::assertSame([
            ['kind' => 'landing_page', 'id' => $i['lpQuiet'], 'name' => 'tp a quiet page', 'weights_set_at' => $setAt],
            ['kind' => 'landing_page', 'id' => $i['lp'], 'name' => 'tp b page', 'weights_set_at' => $setAt],
            ['kind' => 'landing_page', 'id' => $i['lpAll'], 'name' => 'tp c every click converts', 'weights_set_at' => $setAt],
            ['kind' => 'rotator_rule', 'id' => $i['rot'], 'rule_id' => $i['ruleUnnamed'], 'name' => 'tp rotator › rule ' . $i['ruleUnnamed']],
            ['kind' => 'rotator_rule', 'id' => $i['rot'], 'rule_id' => $i['rule'], 'name' => 'tp rotator › tp split'],
        ], $this->controller()->tests(), 'a deleted page, a page with no test and a rule with one destination are left out');
        self::assertSame(
            [['landing_page', $i['lpOther']], ['rotator_rule', $i['rotOther']]],
            array_map(static fn (array $t): array => [$t['kind'], $t['id']], $this->controller(self::OTHER)->tests())
        );
    }

    public function testALandingPagesPlanIsReadFromItsOwnClicks(): void
    {
        $data = $this->controller()->landingPage(self::$ids['lp'], self::window(self::MEASURED_MDE))['data'];
        $plan = $data['plan'];
        self::assertLessThan(\Prosper202\Stats\TestSizing::MAX_WEEKS / 4, $plan['weeks'], 'the fixture plans far from the ten-year refusal, whatever the hour');

        self::assertSame(['baseline' => 'measured', 'visitors_per_day' => 'measured'], $data['source']);
        self::assertEqualsWithDelta(3 / 7, $plan['baseline_rate'], 1e-12, "only this account's clicks, both versions together");
        self::assertSame(self::$first, $data['measured']['first_click_at']);
        $days = (time() - self::$first) / 86400;
        self::assertEqualsWithDelta(7 / $days, $plan['visitors_per_day'], 0.01, 'under a week: every click since the first, a day');
        self::assertSame(2, $plan['variants']);
        self::assertSame(
            (new \DateTimeImmutable('@' . self::$first))->setTimezone(new \DateTimeZone(self::ZONE))->format('Y-m-d'),
            $plan['start'],
            "the first click's day in the account's zone"
        );
        self::assertNotSame(gmdate('Y-m-d', self::$first), $plan['start'], 'the zone is the one that decides');
        self::assertSame(3, $plan['progress']['visitors_per_variant'], 'the version furthest behind');
        self::assertSame([true, true], array_column($data['versions'], 'tested'));
        self::assertSame([4, 3], array_column($data['versions'], 'visitors'));

        $given = $this->controller()->landingPage(self::$ids['lp'], self::window(['baseline' => '3.2', 'visitors_per_day' => '4000', 'start' => '2026-01-05']))['data'];
        self::assertSame(['baseline' => 'given', 'visitors_per_day' => 'given'], $given['source']);
        self::assertEqualsWithDelta(0.032, $given['plan']['baseline_rate'], 1e-12);
        self::assertSame(4000, (int) $given['plan']['visitors_per_day']);
        self::assertSame('2026-01-05', $given['plan']['start']);
    }

    public function testClicksBeforeTheWeightsWereLastSetAreNotPlannedFrom(): void
    {
        $lp = self::$ids['lp'];
        self::assertNull($this->controller()->landingPage($lp, self::window(self::MEASURED_MDE))['data']['measured']['counted_from']);

        // Set between tpShort's first click and the rest: that click is no sample of these weights.
        $setAt = self::$first + 60;
        self::q('UPDATE 202_landing_page_split_tests SET split_updated_at = ' . $setAt . " WHERE landing_page_id = $lp");
        try {
            $data = $this->controller()->landingPage($lp, self::window(self::MEASURED_MDE))['data'];
        } finally {
            self::q('UPDATE 202_landing_page_split_tests SET split_updated_at = ' . self::$setAt . " WHERE landing_page_id = $lp");
        }
        self::assertSame($setAt, $data['measured']['counted_from']);
        self::assertSame([3, 3], array_column($data['versions'], 'visitors'));
        self::assertEqualsWithDelta(2 / 6, $data['plan']['baseline_rate'], 1e-12, 'the first click and its lead are not counted');
        self::assertGreaterThan($setAt, $data['measured']['first_click_at']);
    }

    public function testARotatorRulesPlanTakesItsWeights(): void
    {
        $i = self::$ids;
        // A lift of 50%: at 4 visitors a day, 10% would take more than ten years.
        $data = $this->controller()->rotatorRule($i['rot'], $i['rule'], self::window(['mde' => '50']))['data'];
        $plan = $data['plan'];
        self::assertEqualsWithDelta(1 / 4, $plan['baseline_rate'], 1e-12);
        // The 30% destination sets the pace: 30% of the day's visitors each.
        self::assertEqualsWithDelta($plan['visitors_per_day'] * 0.3, $plan['visitors_per_variant_per_day'], 1e-9);
        self::assertSame(1, $plan['progress']['visitors_per_variant']);
        // Under a week, the 4 tested visitors over the day since the first of
        // theirs; the paused destination's earlier click is not the start.
        self::assertSame(4.0, (float) $plan['visitors_per_day'], "the paused destination's clicks are not the test's traffic");
        self::assertGreaterThan(time() - 3600, $data['measured']['first_click_at'], 'the first tested click starts the test');
        self::assertSame([true, true, false], array_column($data['versions'], 'tested'));
    }

    public function testEachDestinationsRemainingDaysComeFromItsOwnVisitorsAndWeight(): void
    {
        $i = self::$ids;
        self::q("UPDATE 202_rotator_rules_redirects SET weight = '10' WHERE id = {$i['dA']}");
        self::q("UPDATE 202_rotator_rules_redirects SET weight = '90' WHERE id = {$i['dB']}");
        try {
            $data = $this->controller()->rotatorRule($i['rot'], $i['rule'], self::window([
                'baseline' => '40', 'mde' => '50', 'confidence' => '55', 'power' => '60',
                'visitors_per_day' => '10',
            ]))['data'];
        } finally {
            self::q("UPDATE 202_rotator_rules_redirects SET weight = '70' WHERE id = {$i['dA']}");
            self::q("UPDATE 202_rotator_rules_redirects SET weight = '30' WHERE id = {$i['dB']}");
        }

        self::assertSame([10, 90], array_column(array_filter($data['versions'], fn (array $v): bool => $v['tested']), 'weight'));
        self::assertSame(91, $data['plan']['visitors_needed_per_variant']);
        // B has 1 visitor and A 3: the least is B's.
        self::assertSame(90, $data['plan']['progress']['more_visitors_per_variant']);
        // A, at 1 a day, needs 88 more; B's 90 at 9 a day take 10. Pairing
        // B's count with A's share would say 90.
        self::assertSame(88, $data['plan']['progress']['more_days']);
    }

    public function testWholeDayAtAnUnevenScheduledRateDoesNotNeedAnExtraDay(): void
    {
        $i = self::$ids;
        self::q("UPDATE 202_rotator_rules_redirects SET weight = '47' WHERE id = {$i['dA']}");
        self::q("UPDATE 202_rotator_rules_redirects SET weight = '2' WHERE id = {$i['dB']}");
        $options = ['baseline' => '40', 'mde' => '50', 'confidence' => '55', 'power' => '60'];
        try {
            $exact = $this->controller()->rotatorRule(
                $i['rot'],
                $i['rule'],
                self::window($options + ['visitors_per_day' => '49'])
            )['data']['plan'];
            $short = $this->controller()->rotatorRule(
                $i['rot'],
                $i['rule'],
                self::window($options + ['visitors_per_day' => '48'])
            )['data']['plan'];
        } finally {
            self::q("UPDATE 202_rotator_rules_redirects SET weight = '70' WHERE id = {$i['dA']}");
            self::q("UPDATE 202_rotator_rules_redirects SET weight = '30' WHERE id = {$i['dB']}");
        }

        // B's 90 more at 2 of every 49 visitors a day: 45 whole days.
        self::assertSame(91, $exact['visitors_needed_per_variant']);
        self::assertSame(90, $exact['progress']['more_visitors_per_variant']);
        self::assertSame(45, $exact['progress']['more_days']);
        self::assertSame(46, $short['progress']['more_days']);
    }

    public function testATestThatCannotBePlannedSaysWhy(): void
    {
        $i = self::$ids;
        try {
            $this->controller()->landingPage($i['lpQuiet'], self::window());
            self::fail('a test with no clicks was planned');
        } catch (ValidationException $e) {
            self::assertSame(['baseline', 'visitors_per_day'], array_keys($e->getFieldErrors()));
        }
        self::assertSame(
            ['baseline' => 'given', 'visitors_per_day' => 'given'],
            $this->controller()->landingPage($i['lpQuiet'], ['baseline' => '2', 'visitors_per_day' => '500'])['data']['source'],
            'the figures given plan it'
        );
        try {
            $this->controller()->rotatorRule($i['rot'], $i['ruleUnnamed'], self::window(['baseline' => '2', 'visitors_per_day' => '500']));
            self::fail('a rule sending one destination visitors was planned');
        } catch (ConflictException $e) {
            self::assertStringContainsString('one version', $e->getMessage());
        }
        foreach ([
            'their page' => fn () => $this->controller()->landingPage($i['lpOther'], []),
            'a deleted page' => fn () => $this->controller()->landingPage($i['lpDeleted'], []),
            'a page with no test' => fn () => $this->controller()->landingPage($i['lpNoTest'], []),
            'their rule under this rotator' => fn () => $this->controller()->rotatorRule($i['rot'], $i['ruleOther'], []),
            'this page, asked by the other account' => fn () => $this->controller(self::OTHER)->landingPage($i['lp'], []),
        ] as $what => $call) {
            try {
                $call();
                self::fail("$what was planned");
            } catch (NotFoundException) {
                self::addToAssertionCount(1);
            }
        }
        try {
            $this->controller()->landingPage($i['lpAll'], self::window());
            self::fail('planned from a rate of 100%');
        } catch (ValidationException $e) {
            self::assertSame(['baseline'], array_keys($e->getFieldErrors()), 'the rate is refused, not the lift');
            self::assertStringContainsString('100.0%', $e->getFieldErrors()['baseline']);
        }
        $tooLongs = [
            fn () => $this->controller()->landingPage(
                $i['lp'],
                self::window(['baseline' => '0.01', 'mde' => '0.01', 'visitors_per_day' => '1'])
            ),
            fn () => $this->controller()->landingPage($i['lp'], self::window(['mde' => '0.01'])),
        ];
        foreach ($tooLongs as $n => $tooLong) {
            try {
                $tooLong();
                self::fail("case $n: a test that cannot finish was planned");
            } catch (ValidationException $e) {
                self::assertSame(['plan' => \Prosper202\Stats\TestSizing::TOO_LONG], $e->getFieldErrors(), "case $n");
            }
        }
        foreach ([['weights' => '50,50'], ['variants' => '3'], ['mde' => '10abc'], ['confidence' => '100']] as $bad) {
            try {
                $this->controller()->landingPage($i['lp'], self::window($bad));
                self::fail('answered ' . json_encode($bad));
            } catch (ValidationException $e) {
                self::assertNotSame([], $e->getFieldErrors(), json_encode($bad));
            }
        }
    }
}
