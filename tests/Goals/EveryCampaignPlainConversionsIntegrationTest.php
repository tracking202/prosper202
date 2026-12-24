<?php

declare(strict_types=1);

namespace Tests\Goals;

use Api\V3\Controllers\GoalsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\LatestVisit;
use Prosper202\Goals\GoalDefinition;
use Prosper202\Goals\GoalScope;
use Prosper202\Goals\WebEvents;

/**
 * A campaign that never chose goals keeps recording `event=` hits as plain
 * conversions when an account goal counts on every campaign, except for the
 * events that goal takes; a campaign that chose goals evaluates every event.
 * Through the postback entry point (p202RecordWebEvent), which answers
 * `no_goals` when the hit is left to the plain conversion.
 *
 * @group integration
 */
final class EveryCampaignPlainConversionsIntegrationTest extends TestCase
{
    use GoalDatabase {
        setUp as private goalSetUp;
    }

    private const T = 1_650_000_000;

    protected function setUp(): void
    {
        $this->goalSetUp();
        require_once __DIR__ . '/../../202-config/static-endpoint-helpers.php';
        foreach (['202_clicks_rotator', '202_click_latest_visits'] as $t) {
            self::$db->query('TRUNCATE TABLE ' . $t);
        }
        $this->clock = time();
        foreach ([314, 315] as $campaign) {
            $this->campaign($campaign);
        }
        $this->click(2001, 314);
        $this->click(2002, 315);
        foreach ([2001, 2002] as $click) {
            LatestVisit::refresh($this->conn, $click);
        }
    }

    /** @return array<string, mixed>|null */
    private static function postback(int $click, string $name, string $eventId, array $extra = []): ?array
    {
        return p202RecordWebEvent(
            self::$db,
            $click,
            ['event' => $name, 'event_id' => $eventId] + $extra,
            \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID,
            ['browser' => false]
        );
    }

    private function accountGoalOnEveryCampaign(string $event = 'purchase'): int
    {
        $id = $this->goals->create(1, GoalScope::ACCOUNT, 0,
            GoalDefinition::parse(['name' => 'Purchase', 'trigger' => ['event' => $event], 'value' => ['type' => 'fixed', 'amount' => '10']]), $this->clock);
        (new GoalsController(self::$db, 1))->setEveryCampaign($id, []);

        return $id;
    }

    public function testAGoalLessCampaignKeepsItsPlainConversionForAnEventNoGoalTakes(): void
    {
        $this->accountGoalOnEveryCampaign();

        self::assertSame('no_goals', self::postback(2001, 'lead', 'l1')['status'] ?? null);
    }

    public function testAnEventTheEveryCampaignGoalTakesIsEvaluatedOnAGoalLessCampaign(): void
    {
        $this->accountGoalOnEveryCampaign();

        self::assertSame('recorded', self::postback(2001, 'purchase', 'p1')['status'] ?? null);
    }

    public function testAnEventTheEveryCampaignGoalsPredicateRefusesStaysAPlainConversion(): void
    {
        $id = $this->goals->create(1, GoalScope::ACCOUNT, 0,
            GoalDefinition::parse(['name' => 'Big purchase', 'trigger' => ['event' => 'purchase', 'where' => [['prop' => 'plan', 'op' => 'eq', 'value' => 'pro']]],
                'value' => ['type' => 'fixed', 'amount' => '10']]), $this->clock);
        (new GoalsController(self::$db, 1))->setEveryCampaign($id, []);

        $props = static fn (string $plan): array => ['event_props' => (string) json_encode(['plan' => $plan])];
        self::assertSame('no_goals', self::postback(2001, 'purchase', 'p1', $props('free'))['status'] ?? null, 'the predicate refuses it');
        self::assertSame('no_goals', self::postback(2001, 'purchase', 'p2')['status'] ?? null, 'no property at all');
        self::assertSame('recorded', self::postback(2001, 'purchase', 'p3', $props('pro'))['status'] ?? null, 'the predicate holds');
    }

    public function testATakenEventThatReachesNoOutcomeStaysAPlainConversion(): void
    {
        $api = new GoalsController(self::$db, 1);
        $count = $this->goals->create(1, GoalScope::ACCOUNT, 0,
            GoalDefinition::parse(['name' => 'Third purchase', 'trigger' => ['event' => 'purchase'], 'threshold' => ['count' => 3],
                'value' => ['type' => 'fixed', 'amount' => '10']]), $this->clock);
        $api->setEveryCampaign($count, []);

        self::assertSame('no_goals', self::postback(2001, 'purchase', 'c1')['status'] ?? null, 'hit 1 of 3');
        self::assertSame('no_goals', self::postback(2001, 'purchase', 'c2')['status'] ?? null, 'hit 2 of 3');
        self::assertSame('recorded', self::postback(2001, 'purchase', 'c3')['status'] ?? null, 'hit 3 reaches the goal');
        self::assertCount(1, $this->liveOutcomes(2001));
        self::assertSame('recorded', self::postback(2001, 'purchase', 'c3')['status'] ?? null, 'a retry of an event already taken is not a second conversion');
    }

    /** An account goal reached by the third purchase, counting on every campaign. */
    private function thirdPurchaseOnEveryCampaign(): void
    {
        $goal = $this->goals->create(1, GoalScope::ACCOUNT, 0,
            GoalDefinition::parse(['name' => 'Third purchase', 'trigger' => ['event' => 'purchase'], 'threshold' => ['count' => 3],
                'value' => ['type' => 'fixed', 'amount' => '10']]), $this->clock);
        (new GoalsController(self::$db, 1))->setEveryCampaign($goal, []);
    }

    /** The plain conversion an endpoint writes when the event is left to it. */
    private static function plain(int $click, string $name, string $transaction = ''): array
    {
        return p202RecordLegacyConversion(self::$db, $click, 2, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID,
            ['transaction_id' => $transaction, 'event_name' => $name]);
    }

    /**
     * The event is stored before the plain conversion is written, so a
     * request that stopped between the two is finished by its retry.
     */
    public function testARetryWritesThePlainConversionTheFirstRequestDidNot(): void
    {
        $this->thirdPurchaseOnEveryCampaign();
        $order = ['t202txid' => 'ORDER-1'];

        self::assertSame('no_goals', self::postback(2001, 'purchase', 'c1', $order)['status'] ?? null);
        self::assertSame([], $this->ledger(2001), 'the conversion was not written');
        self::assertSame(['status' => 'no_goals', 'event_name' => 'purchase'], self::postback(2001, 'purchase', 'c1', $order), 'the retry writes it');
        self::assertTrue(self::plain(2001, 'purchase', 'ORDER-1')['recorded']);
        self::assertSame('recorded', self::postback(2001, 'purchase', 'c1', $order)['status'] ?? null, 'and the next one finds it on file');
        self::assertCount(1, $this->ledger(2001));

        // With no transaction id: the click's one plain conversion.
        self::assertSame('no_goals', self::postback(2002, 'purchase', 'd1')['status'] ?? null);
        self::assertSame('no_goals', self::postback(2002, 'purchase', 'd1')['status'] ?? null);
        self::assertTrue(self::plain(2002, 'purchase')['recorded']);
        self::assertSame('recorded', self::postback(2002, 'purchase', 'd1')['status'] ?? null);
    }

    public function testARetryDoesNotBringBackAConversionTheOwnerDeleted(): void
    {
        $this->thirdPurchaseOnEveryCampaign();
        foreach ([2001 => 'ORDER-1', 2002 => ''] as $click => $transaction) {
            $extra = $transaction === '' ? [] : ['t202txid' => $transaction];
            self::assertSame('no_goals', self::postback($click, 'purchase', 'c1', $extra)['status'] ?? null);
            $id = self::plain($click, 'purchase', $transaction)['conv_id'];
            self::fixture("UPDATE 202_conversion_logs SET deleted = 1 WHERE conv_id = $id");
            self::assertSame('recorded', self::postback($click, 'purchase', 'c1', $extra)['status'] ?? null);
        }
    }

    public function testARetryOfAnEventTheCampaignsOwnGoalsPassedOverIsNotAPlainConversion(): void
    {
        $this->thirdPurchaseOnEveryCampaign();
        $own = $this->goal(315, ['name' => 'Signup', 'trigger' => ['event' => 'signup'], 'value' => ['type' => 'fixed', 'amount' => '2']]);

        self::fixture('UPDATE 202_goal_versions SET effective_at = effective_at - 200');
        $first = p202RecordWebEvent(self::$db, 2002, ['event' => 'purchase', 'event_id' => 'c1'],
            \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID, ['browser' => false, 'at' => time() - 100]);
        self::assertSame('recorded', $first['status'] ?? null, 'the campaign chose goals');
        self::fixture('UPDATE 202_goals SET archived_at = ' . (time() - 50) . " WHERE goal_id = $own");
        self::assertFalse((new WebEvents($this->conn))->campaignChoseGoals(1, 315, time()), 'and has none now');
        self::assertSame('recorded', self::postback(2002, 'purchase', 'c1')['status'] ?? null);
    }

    public function testAnUnmetPrerequisiteAndAnExpiredWindowLeaveThePlainConversion(): void
    {
        $api = new GoalsController(self::$db, 1);
        $lead = $this->goals->create(1, GoalScope::ACCOUNT, 0,
            GoalDefinition::parse(['name' => 'Lead', 'trigger' => ['event' => 'lead']]), $this->clock);
        $purchase = $this->goals->create(1, GoalScope::ACCOUNT, 0,
            GoalDefinition::parse(['name' => 'Purchase', 'trigger' => ['event' => 'purchase'], 'after' => [$lead], 'value' => ['type' => 'fixed', 'amount' => '10']]), $this->clock);
        $api->setEveryCampaign($purchase, []);
        $fast = $this->goals->create(1, GoalScope::ACCOUNT, 0,
            GoalDefinition::parse(['name' => 'Fast signup', 'trigger' => ['event' => 'signup'], 'within' => ['days' => 1, 'from' => 'click'],
                'value' => ['type' => 'fixed', 'amount' => '1']]), $this->clock);
        $api->setEveryCampaign($fast, []);

        self::assertSame('no_goals', self::postback(2001, 'purchase', 'u1')['status'] ?? null, 'no lead yet');
        self::assertSame('no_goals', self::postback(2001, 'signup', 'u2')['status'] ?? null, 'the click is older than the window');
        self::assertSame('recorded', self::postback(2001, 'lead', 'u3')['status'] ?? null, 'the lead is a goal of its own');
        self::assertSame('recorded', self::postback(2001, 'purchase', 'u4')['status'] ?? null, 'now the purchase reaches its goal');
    }

    public function testASignedPurLinkEventThatReachesNoOutcomeKeepsItsPlainConversionToo(): void
    {
        $count = $this->goals->create(1, GoalScope::ACCOUNT, 0,
            GoalDefinition::parse(['name' => 'Third purchase', 'trigger' => ['event' => 'purchase'], 'threshold' => ['count' => 2],
                'value' => ['type' => 'fixed', 'amount' => '10']]), $this->clock);
        $signup = $this->goals->create(1, GoalScope::ACCOUNT, 0,
            GoalDefinition::parse(['name' => 'Signup', 'trigger' => ['event' => 'signup'], 'value' => ['type' => 'fixed', 'amount' => '1']]), $this->clock);
        (new GoalsController(self::$db, 1))->setEveryCampaign($count, []);
        (new GoalsController(self::$db, 1))->setEveryCampaign($signup, []);
        self::fixture('UPDATE 202_aff_campaigns SET aff_campaign_id_public = 11101 WHERE aff_campaign_id = 314');
        self::$db->query('INSERT INTO 202_landing_pages SET user_id = 1, aff_campaign_id = 0, landing_page_type = 1,'
            . " landing_page_nickname = 'advanced', landing_page_url = 'https://example.test/', landing_page_time = 1");
        $page = (int) self::$db->insert_id;
        self::assertGreaterThan(0, $page);
        self::fixture("UPDATE 202_clicks SET landing_page_id = $page WHERE click_id = 2001");
        \Prosper202\Click\RecordedClicks::note(2001);
        $key = str_repeat('x', 32);
        $now = time();
        $proof = \Prosper202\Click\PurLinkProof::issue(\Prosper202\Click\PurLinkProof::EXIT, 2001, $page, 1, $now, 60, $key);
        $subid = (new \Prosper202\Click\PurLinkExit($this->conn))->subid($proof, '11101', $now, $key);
        self::assertIsString($subid);

        $hit = static fn (string $id): ?array => p202RecordPurLinkWebEvent(self::$db, $subid, $key, ['event' => 'purchase', 'event_id' => $id]);
        self::assertSame('no_goals', $hit('s1')['status'] ?? null, 'a taken event that reaches no outcome');
        self::assertSame('1', (string) self::$db->query('SELECT COUNT(*) FROM 202_goal_events')->fetch_row()[0], 'its progress is kept');
        self::assertSame('no_goals', $hit('s1')['status'] ?? null, 'a retry before its plain conversion was written');
        self::assertTrue(p202RecordLegacyConversion(self::$db, 2001, 2, \Prosper202\Conversion\Ledger\MatchMethod::CLICK_ID,
            ['event_name' => 'purchase', 'purlink_subid' => $subid, 'purlink_key' => $key])['recorded']);
        self::assertSame('recorded', $hit('s1')['status'] ?? null, 'a retry after');
        self::assertSame('recorded', $hit('s3')['status'] ?? null, 'the second purchase reaches the count of 2');
        self::assertSame('recorded', p202RecordPurLinkWebEvent(self::$db, $subid, $key, ['event' => 'signup', 'event_id' => 's2'])['status'] ?? null, 'one that does');
    }

    public function testAnEventAPrerequisiteOfTheEveryCampaignGoalTakesIsEvaluated(): void
    {
        $lead = $this->goals->create(1, GoalScope::ACCOUNT, 0,
            GoalDefinition::parse(['name' => 'Lead', 'trigger' => ['event' => 'lead']]), $this->clock);
        $purchase = $this->goals->create(1, GoalScope::ACCOUNT, 0,
            GoalDefinition::parse(['name' => 'Purchase', 'trigger' => ['event' => 'purchase'], 'after' => [$lead]]), $this->clock);
        (new GoalsController(self::$db, 1))->setEveryCampaign($purchase, []);

        self::assertSame('recorded', self::postback(2001, 'lead', 'l1')['status'] ?? null);
    }

    public function testANameNoGoalTakesIsLeftToThePlainConversionEvenWhenItIsInvalid(): void
    {
        $this->accountGoalOnEveryCampaign();

        self::assertSame('no_goals', self::postback(2001, 'not valid!', 'x1')['status'] ?? null);
    }

    public function testACampaignThatChoseGoalsEvaluatesEveryEventAsItDidBefore(): void
    {
        $this->accountGoalOnEveryCampaign();
        $this->goal(315, ['name' => 'Signup', 'trigger' => ['event' => 'signup'], 'value' => ['type' => 'fixed', 'amount' => '2']]);

        self::assertSame('recorded', self::postback(2002, 'lead', 'l2')['status'] ?? null, 'its own goal: an event no goal takes is not a plain conversion');
        self::assertSame([], $this->ledger(2002));
    }

    public function testACampaignWithATrackedShareOnlyKeepsItsPlainConversions(): void
    {
        $goal = $this->goals->create(1, GoalScope::ACCOUNT, 0,
            GoalDefinition::parse(['name' => 'Purchase', 'trigger' => ['event' => 'purchase'], 'value' => ['type' => 'fixed', 'amount' => '10']]), $this->clock);
        (new GoalsController(self::$db, 1))->attachCampaign($goal, 314, ['payable' => false]);

        self::assertSame('no_goals', self::postback(2001, 'lead', 'l3')['status'] ?? null);
        self::assertSame('recorded', self::postback(2001, 'purchase', 'p3')['status'] ?? null);
    }

    public function testACampaignMadeAfterEveryCampaignWasTurnedOnKeepsItsPlainConversions(): void
    {
        $this->accountGoalOnEveryCampaign();
        $this->campaign(316);
        $this->click(2003, 316);
        LatestVisit::refresh($this->conn, 2003);

        self::assertSame('no_goals', self::postback(2003, 'lead', 'l4')['status'] ?? null);
    }

    public function testTheEventNameIsTheOneThePostbackCarries(): void
    {
        self::assertNull(WebEvents::nameFrom(['event' => 'not valid!']));
        self::assertSame('lead', WebEvents::nameFrom(['event' => 'lead']));
    }
}
