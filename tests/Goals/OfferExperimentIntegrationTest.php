<?php

declare(strict_types=1);

namespace Tests\Goals;

use Api\V3\Controllers\EventsController;
use Api\V3\Controllers\LtvController;
use Api\V3\Controllers\MaxxController;
use Api\V3\Controllers\OfferTestsController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Conversion\Ledger\SupersededReason;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Lpo\MaxxClient;
use Prosper202\Ltv\MysqlCustomerRepository;

/** @group integration */
final class OfferExperimentIntegrationTest extends TestCase
{
    use GoalDatabase;

    private const KEY = '0123456789abcdef0123456789abcdef';
    private const SITE = 'p202_abcdefgh1234';
    private const EXP = 'exp_abcdefgh1234';

    private int $liveVersion = 4;
    /** @var (\Closure(): void)|null run once, as Maxx is read */
    private ?\Closure $meanwhile = null;
    private ?array $pageRule = null;

    public static function pageConfig(): array
    {
        return ['site_key' => self::SITE, 'key' => self::EXP, 'status' => 'running', 'version' => 4,
            'url_rules' => [['type' => 'exact', 'pattern' => 'https://studio.example/team']],
            'sections' => [['key' => 'hero', 'variants' => [
                ['key' => 'sharing', 'content' => 'Share with your team'],
                ['key' => 'original', 'control' => true, 'content' => null],
                ['key' => 'permissions', 'content' => 'Control access'],
            ]]],
            'goal' => ['type' => 'p202_conversion', 'params' => ['purchase_campaign_id' => 8]],
            'attribution_window_hours' => 168];
    }

    public static function signed(int $click, string $assignment, string $variant = 'sharing', ?int $at = null): string
    {
        $encode = static fn(string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $data = $encode(json_encode(['site' => self::SITE, 'experiment' => self::EXP, 'version' => 4,
            'campaign' => 8, 'aid' => $assignment, 'click' => (string) $click,
            'sections' => ['hero'], 'variants' => [$variant], 'at' => $at ?? time()], JSON_THROW_ON_ERROR));
        return $data . '.' . $encode(hash_hmac('sha256', 'offer-assignment-v1.' . $data, self::KEY, true));
    }

    private function setupOffer(bool $unrestricted = false, bool $shared = false): array
    {
        foreach (['202_customers', '202_customer_aliases', '202_clicks_tracking', '202_clicks_rotator', '202_subscriptions', '202_revenue_events',
            '202_revenue_line_items', '202_products',
            '202_offer_decisions', '202_offer_tests', '202_offer_pools', '202_offer_recommendations', '202_offer_exposures'] as $table) {
            self::fixture("TRUNCATE TABLE $table");
        }
        $cfg = json_encode(['ctx_key' => bin2hex(self::KEY)]);
        self::fixture("INSERT INTO 202_users_pref SET user_id=1, lpo_status='active', lpo_site_key='p202_abcdefgh1234',
            lpo_bridge_config='$cfg', user_account_currency='USD' ON DUPLICATE KEY UPDATE lpo_status='active',
            lpo_site_key='p202_abcdefgh1234', lpo_bridge_config='$cfg', user_account_currency='USD'");
        $this->campaign(8);
        $this->campaign(9);
        self::fixture("UPDATE 202_aff_campaigns SET aff_campaign_url='https://studio.example/team' WHERE aff_campaign_id=8");
        self::fixture("UPDATE 202_aff_campaigns SET aff_campaign_url='https://homes.example/tour' WHERE aff_campaign_id=9");
        $repo = new MysqlCustomerRepository($this->conn);
        $id = $repo->resolveOrCreateByAlias(1, 'custom', 'test-buyer', [], null, time());
        self::fixture("INSERT INTO 202_subscriptions SET user_id=1, customer_id=$id, external_sub_id='sub-test',
            plan_name='Solo', status='active', mrr=30");
        foreach ([101 => 8, 102 => 9] as $click => $campaign) {
            $this->click($click, $campaign, time() - 60);
            $repo->stampClickCustomer($click, $id);
        }
        $this->clock = time() - 30;
        $goals = [];
        foreach (['Team sale', 'New order'] as $name) {
            $definition = ['name' => $name, 'trigger' => ['event' => 'purchase'], 'value' => ['type' => 'from_property']];
            if ($shared && $goals === []) {
                $definition['within'] = ['days' => 8, 'from' => 'click'];
                $goal = $this->goals->create(1, \Prosper202\Goals\GoalScope::ACCOUNT, 0,
                    \Prosper202\Goals\GoalDefinition::parse($definition), $this->clock);
                $this->goals->attach(1, 8, $goal, null, true, $this->clock);
            } else {
                $goal = $this->goal(8, $definition);
            }
            $goals[] = ['id' => $goal, 'version' => 1, 'role' => 'conversion'];
        }
        $this->goal(9, ['name' => 'Tour', 'trigger' => ['event' => 'tour']]);
        $policy = ['pools' => [
            ['id' => 'studio', 'name' => 'Studio', 'domains' => ['studio.example'], 'plans' => ['Solo'], 'mode' => 'manual'],
            ['id' => 'homes', 'name' => 'Property', 'campaigns' => [9], 'mode' => 'manual'],
        ], 'offers' => [
            ['campaign' => 8, 'priority' => 90, 'kind' => 'upgrade', 'requires' => ['plan:Solo']],
            ['campaign' => 9, 'priority' => 100],
        ]];
        if ($unrestricted) {
            unset($policy['pools'][0]['plans']);
            $policy['offers'][0] = ['campaign' => 8, 'priority' => 90];
        }
        $api = new LtvController(self::$db, 1);
        $api->saveOfferPools(['revision' => 0, 'policy' => $policy]);
        $client = new MaxxClient('fixture', 'https://maxx.example.test', function (string $method, string $url): array {
            self::assertSame('GET', $method);
            self::assertStringEndsWith('/experiments/' . self::EXP . '/config', $url);
            [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
            if ($meanwhile !== null) {
                $meanwhile();
            }
            $page = ['version' => $this->liveVersion] + self::pageConfig();
            if ($this->pageRule !== null) {
                $page['url_rules'] = [$this->pageRule];
            }
            return [200, json_encode(['valid' => true, 'data' => ['experiment' => $page]])];
        });
        $tests = new OfferTestsController(self::$db, 1, new MaxxController(self::$db, 1, $client));
        $discover = $tests->discover(['campaign' => 8])['data'];
        self::assertCount(2, $discover['goals']);
        $plan = ['account' => $discover['account'], 'pool' => 'studio', 'pool_revision' => 1,
            'campaign' => 8, 'goals' => $goals, 'site' => self::SITE, 'experiment' => self::EXP, 'version' => 4,
            'section' => 'hero', 'primary' => 'net_revenue', 'attribution_hours' => 168, 'observation_days' => 90];
        return [$tests, $id, $plan, $api, $policy];
    }

    public static function maxxUrlRules(): array
    {
        $url = 'https://studio.example/team';
        $root = 'https://studio.example/';
        return [
            'CLI exact' => [['type' => 'exact', 'value' => $url], true],
            'CLI prefix' => [['type' => 'prefix', 'value' => $root], true],
            'compiled prefix' => [['type' => 'prefix', 'pattern' => $root], true],
            'matching aliases' => [['type' => 'exact', 'value' => $url, 'pattern' => $url], true],
            'conflicting aliases' => [['type' => 'exact', 'pattern' => $url, 'value' => $root], false],
            'exact is not prefix' => [['type' => 'exact', 'value' => $root], false],
            'other host' => [['type' => 'prefix', 'value' => 'https://studio.example.org/'], false],
        ];
    }

    /** @dataProvider maxxUrlRules */
    public function testMaxxPageRulesThroughPreviewAndPublish(array $rule, bool $accepted): void
    {
        $this->pageRule = $rule;
        [$tests, , $plan] = $this->setupOffer();
        if (!$accepted) {
            $this->expectException(ValidationException::class);
        }
        $approval = $tests->preview(['plan' => $plan])['data']['approval'];
        $tests->publish(['plan' => $plan, 'approval' => $approval]);
        self::assertTrue($tests->report(['approval' => $approval])['data']['active']);
    }

    public static function smallPurchases(): array
    {
        return [[0.00001, '0.00001'], [0.00009, '0.00009'], [0.0001, '0.00010'], [40, '40.00000']];
    }

    /** @dataProvider smallPurchases */
    public function testPurchaseRevenueFromStoredEventNumbers(float $revenue, string $expected): void
    {
        [$tests, $id, $plan] = $this->setupOffer();
        $key = ['approval' => $tests->preview(['plan' => $plan, 'customer_id' => $id])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        $tests->shown($key + ['customer_id' => $id, 'receipt' => self::signed(101, 'a1'), 'consent' => true, 'rendered' => true]);
        (new EventsController(self::$db, 1))->create(['click_id' => 101, 'events' => [[
            'event_id' => 'paid', 'name' => 'purchase', 'transaction_id' => 'paid-1', 'revenue' => $revenue,
        ]]]);
        $orders = $tests->report($key)['data']['traces'][0]['orders'];
        self::assertCount(1, $orders);
        self::assertSame($expected, $orders[0]['net']);
    }

    public function testOfferExperimentDeliveryPurchaseRefundAndPause(): void
    {
        [$tests, $id, $plan, $api] = $this->setupOffer();
        $preview = $tests->preview(['plan' => $plan, 'customer_id' => $id])['data'];
        self::assertTrue($preview['example']['eligible']);
        self::assertSame('original', $preview['snapshot']['page']['control']);
        self::assertSame('0', self::$db->query('SELECT COUNT(*) FROM 202_offer_exposures')->fetch_row()[0]);
        $key = ['approval' => $preview['approval']];
        $pub = $tests->publish($key + ['plan' => $plan]);
        self::assertArrayNotHasKey('unchanged', $pub['data']);
        // Published by another request while this one read Maxx.
        self::fixture('DELETE FROM 202_offer_tests');
        $this->meanwhile = static function () use ($tests, $key, $plan): void {
            $tests->publish($key + ['plan' => $plan]);
        };
        $again = $tests->publish($key + ['plan' => $plan])['data'];
        self::assertTrue($again['unchanged'] ?? null);
        // The second publishing has its own time, which may be a second later.
        self::assertEquals(['published_at' => $again['published_at']] + $pub['data'] + ['unchanged' => true], $again);
        self::assertEquals(['data' => $again], $tests->publish($key + ['plan' => $plan]));
        $payload = $key + ['customer_id' => $id, 'receipt' => self::signed(101, 'a1'), 'consent' => true, 'rendered' => true];
        self::assertFalse($tests->shown(['consent' => false] + $payload)['data']['attributed']);
        self::assertFalse($tests->shown(['receipt' => ''] + $payload)['data']['attributed']);
        $shown = $tests->shown($payload)['data'];
        self::assertTrue($shown['recorded']);
        self::assertSame('sharing', $shown['variant']);
        self::assertFalse($tests->shown($payload)['data']['recorded']);
        $events = new EventsController(self::$db, 1);
        $events->create(['click_id' => 102, 'events' => [['event_id' => 'tour', 'name' => 'tour']]]);
        self::assertSame([], $tests->report($key)['data']['traces'][0]['outcomes']);
        $payment = ['click_id' => 101, 'events' => [['event_id' => 'p1', 'name' => 'purchase',
            'transaction_id' => 'team-1', 'revenue' => 40]]];
        $events->create($payment);
        $events->create($payment);
        $trace = fn() => $tests->report($key + ['decision' => $shown['decision']])['data']['traces'][0];
        self::assertCount(2, $trace()['outcomes']);
        self::assertCount(1, $trace()['orders']);
        self::assertSame('40.00000', $trace()['orders'][0]['net']);
        self::assertNull($api->customerNextOffer($id, ['pool' => 'studio'])['data']);
        $refund = ['customer_id' => $id, 'event_type' => 'refund', 'amount' => '10',
            'transaction_id' => 'return-1', 'external_ref' => 'team-1', 'idempotency_key' => 'return-1'];
        $api->recordRevenue($refund);
        $api->recordRevenue($refund);
        self::assertSame('30.00000', $trace()['orders'][0]['net']);
        self::assertSame('1', self::$db->query('SELECT COUNT(*) FROM 202_offer_exposures')->fetch_row()[0]);
        self::assertFalse($tests->pause($key)['data']['active']);
        self::assertFalse($tests->pause($key)['data']['active']);
        $api->recordRevenue(['amount' => 30, 'transaction_id' => 'return-2', 'idempotency_key' => 'return-2'] + $refund);
        self::assertSame('0.00000', $trace()['orders'][0]['net']);
        self::assertNull($tests->report($key)['data']['descriptive_leader']);
    }

    public function testRefundAfterGoalRevivalStillIdentifiesTheOriginalSale(): void
    {
        [$tests, $id, $plan, $api] = $this->setupOffer();
        $this->goals->detach(1, 8, $plan['goals'][1]['id']);
        $plan['goals'] = [$plan['goals'][0]];
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        $tests->shown($key + ['customer_id' => $id, 'consent' => true, 'rendered' => true,
            'receipt' => self::signed(101, 'revival')]);
        (new EventsController(self::$db, 1))->create(['click_id' => 101, 'events' => [[
            'event_id' => 'paid', 'name' => 'purchase', 'transaction_id' => 'revived', 'revenue' => 40,
        ]]]);
        $trace = fn() => $tests->report($key)['data']['traces'][0];
        self::assertSame('40.00000', $trace()['orders'][0]['net']);
        $repo = new MysqlConversionRepository($this->conn);
        [$conv, $dedupe] = self::$db->query("SELECT cl.conv_id, cl.dedupe_key FROM 202_conversion_logs cl
            JOIN 202_revenue_events r ON r.conv_id = cl.conv_id AND r.user_id = cl.user_id
            WHERE cl.user_id = 1 AND cl.click_id = 101 AND r.transaction_id = 'revived' ORDER BY cl.conv_id LIMIT 1")->fetch_row();
        $conv = (int) $conv;
        $revive = function () use ($repo, $conv, $dedupe): void {
            $ledger = new MysqlConversionLedger($this->conn);
            $ledger->clickTransaction(101, 1, fn() => $repo->retireGoalRowInTransaction($conv, 1, SupersededReason::REPLAY));
            $ledger->clickTransaction(101, 1, fn() => $repo->reviveGoalRowInTransaction($conv, 1, 101, $dedupe));
        };
        $revive();
        self::assertSame('40.00000', $trace()['orders'][0]['net']);
        $api->recordRevenue(['customer_id' => $id, 'event_type' => 'refund', 'amount' => '10',
            'transaction_id' => 'return', 'external_ref' => 'revived', 'idempotency_key' => 'return']);
        self::assertSame([], $trace()['unattributed']);
        self::assertSame('30.00000', $trace()['orders'][0]['net']);
        $revive();
        self::assertSame('30.00000', $trace()['orders'][0]['net']);

        $api->recordRevenue(['customer_id' => $id, 'event_type' => 'purchase', 'amount' => '40',
            'transaction_id' => 'revived', 'idempotency_key' => 'second-payment']);
        self::assertSame([], $trace()['orders']);
        self::assertSame('revived', $trace()['unattributed'][0]['transaction_id']);
    }

    public static function refundIdentities(): array
    {
        $cutoff = 90 * 86400 - 10; // The sale is ten seconds after assignment.

        return [
            'zero reference' => ['0', [0, 0], '30.00000'],
            'before and at cutoff' => ['1', [1, $cutoff], '30.00000'],
            'both late' => ['late', [$cutoff + 1, $cutoff + 2], '40.00000'],
            'before sale' => ['return', [-1, 0], null],
            'early then late' => ['replay', [$cutoff, $cutoff + 1], null],
            'late then early' => ['replay', [$cutoff + 1, $cutoff], null],
        ];
    }

    /** @dataProvider refundIdentities */
    public function testRefundReplayRequiresAStableIdentityAndValidChronology(string $reference, array $offsets, ?string $expected): void
    {
        [$tests, $id, $plan, $api] = $this->setupOffer();
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        self::fixture('UPDATE 202_offer_tests SET published_at=published_at-50');
        $at = time() - 10;
        $shown = $tests->shown($key + ['customer_id' => $id, 'consent' => true, 'rendered' => true,
            'receipt' => self::signed(101, 'refund-retry', 'sharing', $at - 10)])['data'];
        self::assertTrue($shown['recorded']);
        (new EventsController(self::$db, 1))->create(['click_id' => 101, 'events' => [[
            'event_id' => 'order', 'name' => 'purchase', 'occurred_at' => $at, 'transaction_id' => 'ord', 'revenue' => 40,
        ]]]);
        self::fixture('UPDATE 202_offer_decisions SET shown_at=shown_at-91*86400');
        self::fixture('UPDATE 202_goal_outcomes SET reached_at=reached_at-91*86400');
        self::fixture('UPDATE 202_revenue_events SET occurred_at=occurred_at-91*86400');
        $at -= 91 * 86400;
        foreach ($offsets as $index => $offset) {
            $delivery = 'delivery-' . $index;
            $api->recordRevenue(['customer_id' => $id, 'event_type' => 'refund', 'amount' => '10',
                'occurred_at' => $at + $offset, 'transaction_id' => $reference, 'external_ref' => 'ord',
                'idempotency_key' => $delivery]);
        }
        $trace = $tests->report($key)['data']['traces'][0];
        self::assertTrue($trace['mature']);
        if ($expected === null) {
            self::assertSame([], $trace['orders']);
            self::assertSame('ord', $trace['unattributed'][0]['transaction_id']);
        } else {
            self::assertCount(1, $trace['orders'][0]['refunds']);
            self::assertSame('30.00000', $trace['orders'][0]['net']);
            self::assertSame($expected, $trace['orders'][0]['observation_net']);
        }
    }

    public function testPublishRetryReadsTheOriginalLinkAfterPageOrPolicyChanges(): void
    {
        [$tests, , $plan, $api, $policy] = $this->setupOffer();
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $published = $tests->publish($key + ['plan' => $plan]);
        $published['data']['unchanged'] = true;
        $this->liveVersion++;
        self::assertEquals($published, $tests->publish($key + ['plan' => array_reverse($plan, true)]));
        $this->liveVersion--;
        $policy['pools'][1]['name'] = 'Other homes';
        $api->saveOfferPools(['revision' => 1, 'policy' => $policy]);
        self::assertEquals($published, $tests->publish($key + ['plan' => $plan]));
        $tests->pause($key);
        self::assertFalse($tests->publish($key + ['plan' => $plan])['data']['active']);
        foreach ([[], array_slice($plan, 1), ['version' => 5] + $plan, $plan + ['unexpected' => 1]] as $wrong) {
            try {
                $tests->publish($key + ['plan' => $wrong]);
                self::fail('Only the complete original plan can be replayed');
            } catch (ConflictException $e) {
                self::assertStringContainsString('plan', $e->getMessage());
            }
        }
        self::assertSame(1, (int) self::$db->query('SELECT COUNT(*) FROM 202_offer_tests')->fetch_row()[0]);
    }

    public function testRenamedPoolCannotReuseAnActiveExperimentUntilPaused(): void
    {
        [$tests, , $plan, $api, $policy] = $this->setupOffer();
        $first = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($first + ['plan' => $plan]);
        self::assertFalse($tests->preview(['plan' => $plan])['data']['publishable']);

        $policy['pools'][0]['id'] = 'studio2';
        $api->saveOfferPools(['revision' => 1, 'policy' => $policy]);
        $plan['pool'] = 'studio2';
        $plan['pool_revision'] = 2;
        $blocked = $tests->preview(['plan' => $plan])['data'];
        self::assertSame(1, $blocked['snapshot']['revision']);
        self::assertFalse($blocked['publishable']);
        try {
            $tests->publish(['plan' => $plan, 'approval' => $blocked['approval']]);
            self::fail('A second mapping cannot take an active experiment');
        } catch (ConflictException $e) {
            self::assertStringContainsString('pause', $e->getMessage());
        }

        $tests->pause($first);
        $available = $tests->preview(['plan' => $plan])['data'];
        self::assertTrue($available['publishable']);
        self::assertSame(1, $available['snapshot']['revision']);
        self::assertTrue($tests->publish(['plan' => $plan, 'approval' => $available['approval']])['data']['active']);
    }

    public function testRetryingAnOldPauseKeepsItsMaxxExperimentRunningForTheNewRevision(): void
    {
        [$tests, , $plan] = $this->setupOffer();
        $first = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($first + ['plan' => $plan]);
        $paused = $tests->pause($first)['data'];
        self::assertFalse($paused['active']);
        self::assertSame('Pause page traffic with maxx experiment pause.', $paused['maxx_action']);
        self::assertSame($paused, $tests->pause($first)['data']);

        // The mapping is revised while the same experiment and page version keep running.
        $second = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        self::assertNotSame($first, $second);
        $replacement = $tests->publish($second + ['plan' => $plan])['data'];
        self::assertTrue($replacement['active']);
        self::assertSame($paused['snapshot']['experiment'], $replacement['snapshot']['experiment']);
        self::assertSame($paused['snapshot']['version'], $replacement['snapshot']['version']);

        $retried = $tests->pause($first)['data'];
        self::assertFalse($retried['active']);
        self::assertSame($paused['paused_at'], $retried['paused_at']);
        self::assertSame(
            'Another active offer test uses this Maxx experiment. Leave page traffic unchanged.',
            $retried['maxx_action']
        );
        self::assertTrue($tests->report($second)['data']['active']);
    }

    public static function campaignPayouts(): array
    {
        return [['10', null, null], ['0', null, null], ['40', null, '0.00000'], ['40', '10', '30.00000']];
    }

    /** @dataProvider campaignPayouts */
    public function testReversalMustUseThePurchaseBasis(string $payout, ?string $partial, ?string $net): void
    {
        [$tests, $buyer, $plan] = $this->setupOffer();
        $plan['goals'] = [$plan['goals'][0]];
        self::fixture("UPDATE 202_campaign_goals SET payout='$payout' WHERE campaign_id=8 AND user_id=1");
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        $tests->shown($key + ['customer_id' => $buyer, 'receipt' => self::signed(101, 'a1'),
            'rendered' => true, 'consent' => true]);
        (new EventsController(self::$db, 1))->create(['click_id' => 101, 'events' => [[
            'event_id' => 'sale', 'name' => 'purchase', 'transaction_id' => 'order-1', 'revenue' => 40,
        ]]]);
        $trace = fn (): array => $tests->report($key)['data']['traces'][0];
        self::assertSame('40.00000', $trace()['orders'][0]['net'] ?? null);
        $request = ['click_id' => 101, 'transaction_id' => 'order-1', 'reversal' => true, 'source' => 'postback'];
        if ($partial !== null) {
            $request['payout'] = $partial;
        }
        $refund = (new MysqlConversionRepository($this->conn))->record(1, $request, MatchMethod::CLICK_ID);
        self::assertNotNull($refund['reversesConvId']);
        $after = $trace();
        self::assertSame($net, $after['orders'][0]['net'] ?? null);
        self::assertSame($net === null, $after['unattributed'] !== []);
    }

    public function testOfferExperimentNetsLinkedReversalFromAnotherContact(): void
    {
        [$tests, $buyer, $plan, $api] = $this->setupOffer();
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        $decision = $tests->shown($key + ['customer_id' => $buyer, 'receipt' => self::signed(101, 'a1'),
            'rendered' => true, 'consent' => true])['data']['decision'];

        $writer = new MysqlConversionRepository($this->conn);
        $purchase = ['click_id' => 101, 'customer_id' => $buyer, 'source' => 'shopify', 'transaction_id' => 'team-1'];
        $record = fn (array $data): array => $this->conn->transaction(
            fn (): array => $writer->recordInTransaction(1, $data + $purchase, MatchMethod::CLICK_ID)
        );
        $sale = $record(['payout' => '40']);
        (new EventsController(self::$db, 1))->create(['click_id' => 101, 'events' => [[
            'event_id' => 'paid', 'name' => 'purchase', 'transaction_id' => 'team-1', 'revenue' => 40,
        ]]]);
        $orders = fn (): array => $tests->report($key + ['decision' => $decision])['data']['traces'][0]['orders'];
        $before = $orders();
        self::assertCount(1, $before);
        self::assertSame('40.00000', $before[0]['net']);

        $refundContact = (new MysqlCustomerRepository($this->conn))
            ->resolveOrCreateByAlias(1, 'custom', 'refund-contact', [], null, time());
        $api->recordRevenue(['customer_id' => $refundContact, 'event_type' => 'refund', 'amount' => 10,
            'transaction_id' => 'standalone-return', 'external_ref' => 'team-1', 'idempotency_key' => 'standalone-return']);
        self::assertSame($before, $orders(), 'A reference alone cannot refund another customer’s order.');

        $refund = $record(['customer_id' => $refundContact, 'reversal' => true]);
        self::assertSame($sale['convId'], $refund['reversesConvId']);
        $after = $orders();
        self::assertCount(1, $after);
        self::assertSame('0.00000', $after[0]['net']);
        self::assertSame('0.00000', $after[0]['observation_net']);
        self::assertSame(['-40.00000'], array_column($after[0]['refunds'], 'amount'));
    }

    public function testOfferExperimentKeepsFailedRendersAndRejectsAmbiguousPayments(): void
    {
        [$tests, $id, $plan] = $this->setupOffer();
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        $body = $key + ['customer_id' => $id, 'consent' => true, 'rendered' => false];
        self::assertFalse($tests->shown($body + ['receipt' => self::signed(102, 'other')])['data']['attributed']);
        $tests->shown($body + ['receipt' => self::signed(101, 'actual', 'original')]);
        try {
            $tests->shown($body + ['receipt' => self::signed(101, 'another')]);
            self::fail('An assignment cannot be replaced on a reload');
        } catch (ConflictException) {
            self::assertSame('1', self::$db->query('SELECT COUNT(*) FROM 202_offer_exposures')->fetch_row()[0]);
        }
        $events = new EventsController(self::$db, 1);
        $events->create(['click_id' => 101, 'events' => [['event_id' => 'sale', 'name' => 'purchase',
            'transaction_id' => 'ambiguous', 'revenue' => 40]]]);
        $report = fn () => $tests->report($key)['data'];
        $original = array_column($report()['groups'], null, 'variant')['original'];
        self::assertSame(1, $original['assigned']);
        self::assertSame(1, $original['failed_render']);
        self::assertSame(1, $original['paid_orders']);
        self::fixture("INSERT INTO 202_revenue_events SET user_id=1,customer_id=777,transaction_id='ambiguous',
            amount=40,event_type='purchase',source='api',occurred_at=UNIX_TIMESTAMP()");
        self::assertSame([], $report()['traces'][0]['orders']);
        self::assertCount(1, $report()['traces'][0]['unattributed']);
        self::fixture('UPDATE 202_offer_decisions SET shown_at=shown_at-8*86400');
        self::assertCount(2, $report()['traces'][0]['outcomes']);
        self::assertSame([], $report()['traces'][0]['unattributed']);
        self::fixture('UPDATE 202_offer_decisions SET shown_at=shown_at-90*86400');
        self::assertSame([], $report()['traces'][0]['outcomes']);
    }

    public function testSharedCampaignGoalCanQualifyButOnlyBeforeTheAssignment(): void
    {
        [$tests, $id, $plan] = $this->setupOffer();
        $goal = $this->goal(9, ['name' => 'Shared eligibility', 'trigger' => ['event' => 'eligible']]);
        self::assertNotContains($goal, array_map('intval', array_column($tests->discover(['campaign' => 8])['data']['goals'], 'goal_id')));
        $this->goals->attach(1, 8, $goal, null, false, $this->clock, false);
        self::assertContains($goal, array_map('intval', array_column($tests->discover(['campaign' => 8])['data']['goals'], 'goal_id')));
        $plan['goals'][] = ['id' => $goal, 'version' => 1, 'role' => 'qualification'];
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        self::fixture('UPDATE 202_offer_tests SET published_at=published_at-50');
        $at = time() - 20;
        (new EventsController(self::$db, 1))->create(['click_id' => 101, 'events' => [
            ['event_id' => 'qualify', 'name' => 'eligible', 'occurred_at' => $at + 1],
        ]]);
        $payload = $key + ['customer_id' => $id, 'consent' => true, 'rendered' => true];
        $early = $tests->shown($payload + ['receipt' => self::signed(101, 'early', 'sharing', $at)])['data'];
        self::assertFalse($early['attributed'] ?? true);
        self::assertSame('Qualification incomplete.', $early['reason']);
        $valid = $tests->shown($payload + ['receipt' => self::signed(101, 'after', 'sharing', $at + 2)])['data'];
        self::assertTrue($valid['recorded']);
    }

    public static function exposureAges(): array
    {
        return [[86399, false], [86400, true], [86401, true]];
    }

    /** @dataProvider exposureAges */
    public function testAssignmentKeepsTheExactExposureWindow(int $age, bool $expected): void
    {
        [$tests, $id, $plan, $api, $policy] = $this->setupOffer();
        $policy['pools'][0]['days'] = 1;
        $policy['pools'][0]['limit'] = 1;
        $api->saveOfferPools(['revision' => 1, 'policy' => $policy]);
        $plan['pool_revision'] = 2;
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        $at = time();
        $rec = new \Prosper202\Ltv\MysqlRecommendationRepository($this->conn);
        $this->conn->transaction(fn() => $rec->recordImpression(1, $id, 8, 'api', 'manual', $at - $age, 'studio'));
        $shown = $tests->shown($key + ['customer_id' => $id, 'consent' => true, 'rendered' => true,
            'receipt' => self::signed(101, 'exposure-test', 'sharing', $at)])['data'];
        self::assertSame($expected, $shown['recorded'] ?? false, json_encode($shown));
    }

    public function testFutureAssignmentCannotStartAttributionOrConsumeAnImpression(): void
    {
        [$tests, $id, $plan] = $this->setupOffer();
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        $input = $key + ['customer_id' => $id, 'consent' => true, 'rendered' => true];
        $future = time() + 30;
        try {
            $tests->shown($input + ['receipt' => self::signed(101, 'early', 'sharing', $future)]);
            self::fail('An early delivery must wait for its assignment');
        } catch (ConflictException $e) {
            self::assertStringContainsString("Retry at $future", $e->getMessage());
        }
        foreach (['202_offer_decisions', '202_offer_exposures'] as $table) {
            self::assertSame(0, (int) self::$db->query("SELECT COUNT(*) FROM $table")->fetch_row()[0]);
        }
        $now = time();
        self::assertTrue($tests->shown($input + ['receipt' => self::signed(101, 'on-time', 'sharing', $now)])['data']['recorded']);
        self::assertSame($now, (int) self::$db->query('SELECT shown_at FROM 202_offer_decisions')->fetch_row()[0]);
    }

    public function testDiscoveryCanRecoverAnOlderActiveApproval(): void
    {
        [$tests, , $plan] = $this->setupOffer();
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        $now = time() + 1;
        for ($i = 1; $i <= 101; ++$i) {
            $approval = hash('sha256', "other-$i");
            self::fixture("INSERT INTO 202_offer_tests SET user_id=1, approval='$approval', campaign_id=9, pool='homes',
                experiment='other', revision=$i, published_at=$now, paused_at=$now, snapshot='{}'");
        }
        $first = $tests->discover(['campaign' => 8])['data'];
        self::assertCount(100, $first['tests']);
        self::assertSame($first['tests'][99]['approval'], $first['next_after']);
        $second = $tests->discover(['campaign' => 8, 'after' => $first['next_after']])['data'];
        self::assertCount(2, $second['tests']);
        self::assertCount(102, array_unique(array_column([...$first['tests'], ...$second['tests']], 'approval')));
        self::assertSame($key['approval'], $second['tests'][1]['approval']);
        self::assertNull($second['next_after']);
        $tests->pause(['approval' => $second['tests'][1]['approval']]);
        $foreign = hash('sha256', 'foreign');
        self::fixture("INSERT INTO 202_offer_tests SET user_id=2, approval='$foreign', campaign_id=9, pool='homes',
            experiment='other', revision=1, published_at=$now, paused_at=$now, snapshot='{}'");
        foreach ([$foreign, '', null, [], 'unknown'] as $after) {
            try {
                $tests->discover(['after' => $after]);
                self::fail('Accepted an invalid discovery cursor');
            } catch (ValidationException $e) {
                self::assertStringContainsString('next_after', $e->getMessage());
            }
        }
        self::assertFalse($tests->report($key)['data']['active']);
    }

    public function testShownRetrySurvivesLaterVisitsButStillChecksCurrentPermission(): void
    {
        [$tests, $id, $plan] = $this->setupOffer();
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        $at = time() - 300;
        self::fixture("UPDATE 202_offer_tests SET published_at=$at-1");
        self::fixture("UPDATE 202_clicks SET click_time=$at-10 WHERE click_id=101");
        $input = $key + ['customer_id' => $id, 'consent' => true, 'rendered' => true];
        $receipt = $input + ['receipt' => self::signed(101, 'repeat-visit', 'sharing', $at)];
        $first = $tests->shown($receipt)['data'];
        self::assertTrue($first['recorded']);
        foreach ([60, 61] as $offset) {
            $this->click(101, 8, $at + $offset);
            $again = $tests->shown($receipt)['data'];
            self::assertSame($first['decision'], $again['decision'] ?? null, "Retry at +$offset");
            self::assertFalse($again['recorded']);
        }
        $different = $input + ['receipt' => self::signed(101, 'other', 'sharing', $at)];
        self::assertFalse($tests->shown($different)['data']['attributed']);
        self::assertFalse($tests->shown(['consent' => false] + $receipt)['data']['attributed']);
        self::fixture("UPDATE 202_clicks SET click_filtered=1 WHERE click_id=101 AND click_time=$at+61");
        self::assertFalse($tests->shown($receipt)['data']['attributed']);
        self::assertSame(1, (int) self::$db->query('SELECT COUNT(*) FROM 202_offer_decisions')->fetch_row()[0]);
    }

    public function testLateMaxxReceiptPreservesTheLatestImpressionAndItsMetadata(): void
    {
        [$tests, $id, $plan] = $this->setupOffer();
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        self::fixture('UPDATE 202_offer_tests SET published_at=published_at-180');
        $latest = time();
        $earliest = $latest - 120;
        $rec = new \Prosper202\Ltv\MysqlRecommendationRepository($this->conn);
        $rec->recordImpression(1, $id, 8, 'api', 'manual', $latest);
        $payload = $key + ['customer_id' => $id, 'consent' => true, 'rendered' => true,
            'receipt' => self::signed(101, 'backdated', 'sharing', $earliest)];
        self::fixture('UPDATE 202_clicks SET click_time=click_time-180 WHERE click_id=101');
        self::assertTrue($tests->shown($payload)['data']['recorded']);
        self::assertFalse($tests->shown($payload)['data']['recorded']);
        $read = static fn() => self::$db->query("SELECT times_shown, first_shown_at, last_shown_at, basis, policy
            FROM 202_offer_recommendations WHERE customer_id=$id AND campaign_id=8")->fetch_assoc();
        $reverse = $read();
        self::assertSame(2, (int) $reverse['times_shown']);
        self::assertSame($earliest, (int) $reverse['first_shown_at']);
        self::assertSame($latest, (int) $reverse['last_shown_at']);
        self::assertSame('manual', $reverse['basis']);
        self::fixture("DELETE FROM 202_offer_recommendations WHERE customer_id=$id");
        $this->conn->transaction(fn() => $rec->recordImpression(1, $id, 8, 'api', 'maxx', $earliest, 'studio'));
        $rec->recordImpression(1, $id, 8, 'api', 'manual', $latest);
        self::assertSame($reverse, $read());
    }

    public static function assignmentBoundaries(): array
    {
        return [[-1, true], [0, true], [1, true], [-1, false], [0, false], [1, false]];
    }

    /** @dataProvider assignmentBoundaries */
    public function testPurchaseBeforeReceiptDoesNotExcludeAnAssignedBuyer(int $offset, bool $paymentFirst): void
    {
        [$tests, $id, $plan] = $this->setupOffer();
        $plan['goals'][] = ['role' => 'exclusion'] + $plan['goals'][0];
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        self::fixture('UPDATE 202_offer_tests SET published_at=published_at-50');
        $at = time() - 20;
        $purchase = static fn() => (new EventsController(self::$db, 1))->create(['click_id' => 101, 'events' => [
            ['event_id' => 'checkout', 'name' => 'purchase', 'occurred_at' => $at + $offset,
                'transaction_id' => 'late-receipt', 'revenue' => 40],
        ]]);
        if ($paymentFirst) {
            $purchase();
        }
        $shown = $tests->shown($key + ['customer_id' => $id, 'consent' => true, 'rendered' => true,
            'receipt' => self::signed(101, 'delivery-late', 'sharing', $at),
        ])['data'];
        if ($paymentFirst && $offset < 0) {
            self::assertFalse($shown['attributed']);
            return;
        }
        self::assertTrue($shown['recorded'] ?? false, json_encode($shown));
        if (!$paymentFirst) {
            $purchase();
        }
        $trace = $tests->report($key + ['decision' => $shown['decision']])['data']['traces'][0];
        if ($offset < 0) {
            self::assertSame([], $trace['orders']);
        } else {
            self::assertSame('40.00000', $trace['orders'][0]['net']);
        }
        (new \Prosper202\Click\ClickRetention($this->conn))->deleteClicks([101]);
        self::assertSame([], $tests->report($key)['data']['traces']);
        self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_offer_decisions')->fetch_row()[0]);
        self::assertGreaterThan(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_revenue_events')->fetch_row()[0]);
    }

    public static function revenueComparisons(): array
    {
        return [['0.10000', null], ['0.09999', 'sharing'], ['0.10001', 'original']];
    }

    public function testApprovalPinsTheWholeDependencyChain(): void
    {
        [$tests, $customer, $plan] = $this->setupOffer();
        $visit = $this->goal(8, ['name' => 'Visit', 'trigger' => ['event' => 'view']]);
        $cart = $this->goal(8, ['name' => 'Cart', 'trigger' => ['event' => 'cart'], 'after' => [$visit]]);
        $paid = $this->goal(8, ['name' => 'Checkout', 'trigger' => ['event' => 'checkout'], 'after' => [$cart]]);
        $plan['goals'] = [['id' => $paid, 'version' => 1, 'role' => 'conversion']];
        $payload = ['plan' => $plan];
        $preview = $tests->preview($payload)['data'];
        $this->goals->addVersion(1, $visit, \Prosper202\Goals\GoalDefinition::parse([
            'name' => 'Visit', 'trigger' => ['event' => 'new_view'],
        ], $visit), time());
        try {
            $tests->publish($payload + ['approval' => $preview['approval']]);
            self::fail('A prerequisite changed after the review.');
        } catch (ConflictException) {
            self::assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM 202_offer_tests')->fetch_row()[0]);
        }
        $fresh = $tests->preview($payload)['data'];
        self::assertNotSame($preview['approval'], $fresh['approval']);
        $expected = [['id' => $visit, 'version' => 2], ['id' => $cart, 'version' => 1]];
        self::assertSame($expected, $fresh['snapshot']['prerequisites']);
        $active = $tests->publish($payload + ['approval' => $fresh['approval']])['data'];
        self::assertSame($expected, $active['snapshot']['prerequisites']);
        $this->goals->addVersion(1, $cart, \Prosper202\Goals\GoalDefinition::parse([
            'name' => 'Cart', 'trigger' => ['event' => 'new_cart'],
        ], $cart), time());
        $this->expectException(ConflictException::class);
        $tests->shown(['approval' => $fresh['approval'], 'customer_id' => $customer, 'consent' => true,
            'rendered' => true, 'receipt' => self::signed(101, 'after-edit', 'sharing')]);
    }

    public function testSameSecondEditCannotRedefineAnApprovedPrerequisite(): void
    {
        [$tests, , $key, , $chain] = $this->matureRevenueComparison(true);
        $published = (int) self::$db->query('SELECT published_at FROM 202_offer_tests')->fetch_row()[0];
        $this->goals->addVersion(1, $chain[0], \Prosper202\Goals\GoalDefinition::parse([
            'name' => 'Edited visit', 'trigger' => ['event' => 'other_view'],
        ], $chain[0]), $published);
        $report = $tests->report($key)['data'];
        self::assertTrue($report['preliminary']);
        self::assertNull($report['descriptive_leader']);
    }

    public function testPrerequisiteEditsBoundTheWholeAttributionWindow(): void
    {
        [$tests, , $key, , $chain] = $this->matureRevenueComparison(true);
        $shown = (int) self::$db->query('SELECT MIN(shown_at) FROM 202_offer_decisions')->fetch_row()[0];
        $last = (int) self::$db->query('SELECT MAX(shown_at) FROM 202_offer_decisions')->fetch_row()[0];
        foreach ($chain as $goal) {
            $this->goals->addVersion(1, $goal, \Prosper202\Goals\GoalDefinition::parse([
                'name' => 'Edited ' . $goal, 'trigger' => ['event' => 'other_event'],
            ], $goal), time());
            foreach ([$shown + 3600, $last + 168 * 3600, $last + 168 * 3600 + 1] as $changed) {
                self::fixture("UPDATE 202_goal_versions SET effective_at=$changed WHERE goal_id=$goal AND version=2");
                $report = $tests->report($key)['data'];
                $edited = $changed <= $last + 168 * 3600;
                self::assertSame($edited, $report['preliminary']);
                self::assertSame($edited ? null : 'sharing', $report['descriptive_leader']);
            }
        }
    }

    public static function lateOfferEvents(): array
    {
        return [['view'], ['purchase']];
    }

    /** @dataProvider lateOfferEvents */
    public function testLateOfferEventCanLoseAnOutcomeAtTheReceiptBoundary(string $trigger): void
    {
        [$tests, , $key, , $chain, $purchase] = $this->matureRevenueComparison(true);
        $goal = $trigger === 'view' ? $chain[0] : $purchase;
        $this->goals->addVersion(1, $goal, \Prosper202\Goals\GoalDefinition::parse([
            'name' => 'Revised view', 'trigger' => ['event' => 'revised_view'],
        ], $goal), time());
        // A late event was accepted but does not fire under v2.
        (new EventsController(self::$db, 1))->create(['click_id' => 106, 'events' => [
            ['event_id' => 'late-event', 'name' => $trigger],
        ]]);
        $deadline = (int) self::$db->query('SELECT MAX(shown_at) FROM 202_offer_decisions')->fetch_row()[0] + 168 * 3600;
        $shown = (int) self::$db->query('SELECT shown_at FROM 202_offer_decisions WHERE click_id=106')->fetch_row()[0];
        $changed = $deadline + 10;
        self::fixture("UPDATE 202_goal_versions SET effective_at=$changed WHERE goal_id=$goal AND version=2");
        foreach ([
            // Earlier events can satisfy a prerequisite or contribute
            // to a threshold when replaying the same click.
            [$trigger, $shown - 1, $changed - 1, false],
            [$trigger, $shown - 1, $changed, true],
            [$trigger, $shown, $changed, true],
            [$trigger, $deadline - 1, $changed - 1, false],
            [$trigger, $deadline - 1, $changed, true],
            [$trigger, $deadline - 1, $changed + 1, true],
            [$trigger, $deadline + 1, $changed + 1, false],
            ['revised_view', $shown, $changed - 1, false],
            ['revised_view', $shown, $changed, true],
            ['revised_view', $shown - 1, $changed + 1, true],
            ['revised_view', $deadline + 1, $changed + 1, false],
            ['unrelated', $deadline - 1, $changed, false],
        ] as [$name, $occurred, $received, $lost]) {
            self::fixture("UPDATE 202_goal_events SET name='$name', occurred_at=$occurred, received_at=$received
                WHERE subject_type='click' AND subject_id=106 AND event_id='late-event'");
            $report = $tests->report($key)['data'];
            self::assertSame($lost, $report['preliminary']);
            self::assertSame($lost ? null : 'sharing', $report['descriptive_leader']);
        }
    }

    public static function replayedGoals(): array
    {
        return [['visit'], ['cart'], ['purchase']];
    }

    /** @dataProvider replayedGoals */
    public function testAppliedGoalEditsCannotSilentlyReverseTheLeader(string $step): void
    {
        [$tests, , $key, , $chain, $purchase] = $this->matureRevenueComparison(true);
        $goal = ['visit' => $chain[0], 'cart' => $chain[1], 'purchase' => $purchase][$step];
        // Existing receipts are in the original window. No late event
        // or surviving v2 outcome can reveal the missing order.
        self::fixture('UPDATE 202_goal_events SET occurred_at=occurred_at-91*86400, received_at=received_at-91*86400');
        $this->clock = time() + 1;
        $this->goals->addVersion(1, $goal, \Prosper202\Goals\GoalDefinition::parse([
            'name' => 'Replacement rule', 'trigger' => ['event' => 'different_event'],
        ], $goal), $this->clock);
        $this->engine->reevaluate(1, $goal, 1, true, 1);
        self::assertSame('sharing', $tests->report($key)['data']['descriptive_leader']);
        $this->engine->reevaluate(1, $goal, 2, false, 1);
        self::assertSame('sharing', $tests->report($key)['data']['descriptive_leader']);
        $this->engine->reevaluate(1, $goal, 2, true, 1);
        $report = $tests->report($key)['data'];
        self::assertTrue($report['preliminary']);
        self::assertNull($report['descriptive_leader']);
        self::assertNotEmpty($report['traces'][0]['unattributed']);
    }

    private function matureRevenueComparison(bool $prerequisites = false): array
    {
        [$tests, $first, $plan, $api] = $this->setupOffer();
        $chain = [];
        if ($prerequisites) {
            $visit = $this->goal(8, ['name' => 'Visit', 'trigger' => ['event' => 'view']]);
            $cart = $this->goal(8, ['name' => 'Cart', 'trigger' => ['event' => 'cart'], 'after' => [$visit]]);
            $purchase = $this->goal(8, ['name' => 'Checkout', 'trigger' => ['event' => 'purchase'],
                'after' => [$cart], 'value' => ['type' => 'from_property']]);
            $plan['goals'] = [['id' => $purchase, 'version' => 1, 'role' => 'conversion']];
            $chain = [$visit, $cart];
        }
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        $events = new EventsController(self::$db, 1);
        $customers = new MysqlCustomerRepository($this->conn);
        foreach ([101 => 'sharing', 103 => 'sharing', 105 => 'original', 106 => 'permissions'] as $click => $variant) {
            $id = $first;
            if ($click !== 101) {
                $id = $customers->resolveOrCreateByAlias(1, 'custom', 'tie-' . $click, [], null, time());
                self::fixture("INSERT INTO 202_subscriptions SET user_id=1, customer_id=$id, external_sub_id='sub-$click',
                    plan_name='Solo', status='active', mrr=30");
                $this->click($click, 8, time() - 60);
                $customers->stampClickCustomer($click, $id);
            }
            $shown = $tests->shown($key + ['customer_id' => $id, 'consent' => true, 'rendered' => true,
                'receipt' => self::signed($click, 'assigned-' . $click, $variant)])['data'];
            self::assertTrue($shown['recorded']);
            if ($variant !== 'permissions') {
                $sequence = $prerequisites ? [
                    ['event_id' => 'a-view-' . $click, 'name' => 'view'],
                    ['event_id' => 'cart-' . $click, 'name' => 'cart'],
                ] : [];
                $sequence[] = ['event_id' => 'order-' . $click, 'name' => 'purchase',
                    'transaction_id' => 'sale-' . $click, 'revenue' => $variant === 'sharing' ? ($click === 101 ? 100 : 10) : 30];
                $events->create(['click_id' => $click, 'events' => $sequence]);
            }
        }
        self::fixture('UPDATE 202_offer_tests SET published_at=published_at-91*86400');
        self::fixture('UPDATE 202_goal_versions SET effective_at=effective_at-91*86400');
        self::fixture('UPDATE 202_offer_decisions SET shown_at=shown_at-91*86400');
        self::fixture('UPDATE 202_goal_outcomes SET reached_at=reached_at-91*86400');
        self::fixture('UPDATE 202_revenue_events SET occurred_at=occurred_at-91*86400');
        $report = $tests->report($key)['data'];
        self::assertFalse($report['preliminary']);
        self::assertSame('sharing', $report['descriptive_leader']);

        return [$tests, $first, $key, $api, $chain, $plan['goals'][0]['id']];
    }

    public static function linkedAdjustments(): array
    {
        return [
            'linked' => ['api', 'sale-101', 1, '50.00000', '50.00000', 'original'],
            'imported' => ['import', 'sale-101', 1, '50.00000', '50.00000', 'original'],
            'outside observation' => ['api', 'sale-101', 90 * 86400 + 60, '50.00000', '110.00000', 'sharing'],
            'different order' => ['api', 'other', 1, '110.00000', '110.00000', 'sharing'],
            'case differs' => ['api', 'SALE-101', 1, '110.00000', '110.00000', 'sharing'],
            'before sale' => ['api', 'sale-101', -1, null, null, null],
            'second payment' => ['api', 'sale-101', 2, null, null, null, true],
        ];
    }

    /** @dataProvider linkedAdjustments */
    public function testLinkedAdjustmentAffectsTheRevenueLeader(
        string $source,
        string $ref,
        int $offset,
        ?string $net,
        ?string $observed,
        ?string $leader,
        bool $secondPayment = false
    ): void {
        [$tests, $id, $key, $api] = $this->matureRevenueComparison();
        $at = (int) self::$db->query("SELECT MIN(occurred_at) FROM 202_revenue_events WHERE transaction_id='sale-101'")->fetch_row()[0];
        if ($secondPayment) {
            $api->recordRevenue(['customer_id' => $id, 'event_type' => 'one_time', 'amount' => '100',
                'occurred_at' => $at + 1, 'transaction_id' => 'sale-101', 'idempotency_key' => 'other-payment']);
        }
        $debit = ['customer_id' => $id, 'event_type' => 'adjustment', 'amount' => '-60', 'occurred_at' => $at + $offset,
            'transaction_id' => 'credit-1', 'external_ref' => $ref, 'idempotency_key' => 'credit-1'];
        $api->recordRevenue($debit);
        $api->recordRevenue($debit);
        if ($source === 'import') {
            self::fixture("UPDATE 202_revenue_events SET source='import' WHERE transaction_id='credit-1'");
        }
        $report = $tests->report($key)['data'];
        self::assertSame($leader === null, $report['preliminary']);
        self::assertSame($leader, $report['descriptive_leader']);
        if ($leader !== null) {
            $group = array_column($report['groups'], null, 'variant')['sharing'];
            self::assertSame($net, $group['net_revenue']['USD']);
            self::assertSame($observed, $group['observed_net_revenue']['USD']);
        }
    }

    public function testLatestCampaignRequiredEvenWithoutClickExpiry(): void
    {
        [$tests, , $key] = $this->matureRevenueComparison();
        // An exit can change the campaign on the same visit without moving its timestamp.
        self::fixture('UPDATE 202_clicks SET aff_campaign_id=9 WHERE click_id=106');
        $off = $tests->report($key)['data'];
        self::assertTrue($off['preliminary']);
        self::assertNull($off['descriptive_leader']);
        $trace = array_column($off['traces'], null, 'variant')['permissions'];
        self::assertStringContainsString('cover', $trace['unattributed'][0]['reason']);
        // Only the latest visit matters. An older row on a different campaign is harmless.
        $this->click(106, 8, time());
        self::assertSame('sharing', $tests->report($key)['data']['descriptive_leader']);
        // For a same-second tie, the current route decides which visit the engine credits.
        self::fixture('UPDATE 202_clicks SET click_time=1600000000, rotator_id=5, rule_id=aff_campaign_id WHERE click_id=106');
        self::fixture('INSERT INTO 202_clicks_rotator SET click_id=106, rotator_id=5, rule_id=3, rule_redirect_id=9');
        self::assertNull($tests->report($key)['data']['descriptive_leader']);
        self::fixture('UPDATE 202_clicks_rotator SET rule_redirect_id=8 WHERE click_id=106');
        self::assertSame('sharing', $tests->report($key)['data']['descriptive_leader']);
        self::fixture('DELETE FROM 202_clicks WHERE click_id=106');
        $missing = $tests->report($key)['data'];
        self::assertTrue($missing['preliminary']);
        self::assertNull($missing['descriptive_leader']);
    }

    public function testRecordedCountSurvivesPagingAndEmptyResults(): void
    {
        [$tests, , $key] = $this->matureRevenueComparison();
        for ($click = 200; $click <= 296; ++$click) {
            $this->click($click, 8, time() - 91 * 86400);
            self::fixture("INSERT INTO 202_offer_decisions
                (decision,user_id,approval,assignment,customer_id,click_id,campaign_id,variant,rendered,shown_at)
                SELECT MD5('$click'),user_id,approval,SHA2('$click',256),customer_id,$click,campaign_id,variant,rendered,shown_at
                FROM 202_offer_decisions WHERE click_id=106");
        }
        self::fixture('UPDATE 202_offer_tests SET recorded_count=101 WHERE user_id=1');
        $read = function () use ($tests, $key): array {
            $first = $tests->report($key + ['limit' => 100])['data'];
            self::assertCount(100, $first['traces']);
            self::assertNotNull($first['next_after']);
            $last = $tests->report($key + ['limit' => 100, 'after' => $first['next_after']])['data'];
            self::assertCount(1, $last['traces']);
            self::assertNull($last['next_after']);
            self::assertSame($first['recorded_count'], $last['recorded_count']);
            self::assertNull($last['descriptive_leader']);
            return $first;
        };
        $complete = $read();
        self::assertSame(101, $complete['recorded_count']);
        // The same visible decisions, but an additional assignment was erased.
        self::fixture('UPDATE 202_offer_tests SET recorded_count=102 WHERE user_id=1');
        $partial = $read();
        self::assertSame(102, $partial['recorded_count']);
        self::assertSame($complete['traces'], $partial['traces']);
        $filtered = $tests->report($key + ['decision' => str_repeat('0', 32)])['data'];
        self::assertSame([], $filtered['traces']);
        self::assertSame(102, $filtered['recorded_count']);
        self::fixture('DELETE FROM 202_offer_decisions');
        $empty = $tests->report($key)['data'];
        self::assertSame(102, $empty['recorded_count']);
        self::assertStringContainsString('incomplete', $empty['totals']);
    }

    public function testPartialRetentionCannotReverseTheReportedLeader(): void
    {
        [$tests, , $key] = $this->matureRevenueComparison();
        // Both variants still have mature assignments, but the largest
        // purchase no longer has a decision. The remaining means are 10 vs 30.
        (new \Prosper202\Click\ClickRetention($this->conn))->deleteClicks([101]);
        $partial = $tests->report($key)['data'];
        self::assertCount(3, $partial['traces']);
        self::assertSame([1, 1, 1], array_column($partial['groups'], 'assigned'));
        self::assertTrue($partial['preliminary']);
        self::assertNull($partial['descriptive_leader']);
        self::assertStringContainsString('incomplete', $partial['totals']);
    }

    /** @dataProvider revenueComparisons */
    public function testRevenueLeaderUsesExactPerAssignmentUnits(string $other, ?string $expected): void
    {
        [$tests, $first, $plan] = $this->setupOffer();
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        $events = new EventsController(self::$db, 1);
        $customers = new MysqlCustomerRepository($this->conn);
        foreach ([101 => 'sharing', 103 => 'sharing', 104 => 'sharing', 105 => 'original', 106 => 'permissions'] as $click => $variant) {
            $id = $first;
            if ($click !== 101) {
                $id = $customers->resolveOrCreateByAlias(1, 'custom', 'tie-' . $click, [], null, time());
                self::fixture("INSERT INTO 202_subscriptions SET user_id=1, customer_id=$id, external_sub_id='sub-$click',
                    plan_name='Solo', status='active', mrr=30");
                $this->click($click, 8, time() - 60);
                $customers->stampClickCustomer($click, $id);
            }
            $shown = $tests->shown($key + ['customer_id' => $id, 'consent' => true, 'rendered' => true,
                'receipt' => self::signed($click, 'assigned-' . $click, $variant)])['data'];
            self::assertTrue($shown['recorded']);
            if ($variant !== 'permissions') {
                $events->create(['click_id' => $click, 'events' => [['event_id' => 'order-' . $click,
                    'name' => 'purchase', 'transaction_id' => 'sale-' . $click,
                    'revenue' => $variant === 'sharing' ? 0.1 : (float) $other]]]);
            }
        }
        self::fixture('UPDATE 202_offer_decisions SET shown_at=shown_at-91*86400');
        self::fixture('UPDATE 202_goal_outcomes SET reached_at=reached_at-91*86400');
        self::fixture('UPDATE 202_revenue_events SET occurred_at=occurred_at-91*86400');
        $report = $tests->report($key)['data'];
        self::assertFalse($report['preliminary']);
        self::assertSame(4, array_sum(array_column($report['groups'], 'paid_orders')));
        self::assertSame($expected, $report['descriptive_leader']);
    }

    public function testBothAssignmentsReplayAfterTheirCustomersMerge(): void
    {
        [$tests, $first, $plan] = $this->setupOffer(true);
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        $customers = new MysqlCustomerRepository($this->conn);
        $second = $customers->resolveOrCreateByAlias(1, 'custom', 'other-buyer', [], null, time());
        $this->click(103, 8, time() - 60);
        $customers->stampClickCustomer(103, $second);
        $input = $key + ['consent' => true, 'rendered' => true];
        $receipts = [101 => self::signed(101, 'before-merge-1'), 103 => self::signed(103, 'before-merge-2', 'original')];
        $decisions = [];
        foreach ([101 => $first, 103 => $second] as $click => $customer) {
            $result = $tests->shown($input + ['receipt' => $receipts[$click], 'customer_id' => $customer])['data'];
            self::assertTrue($result['recorded']);
            $decisions[$click] = $result['decision'];
        }
        $crm = new \Prosper202\Ltv\MysqlCustomerCrmRepository(
            $this->conn, $customers, new \Prosper202\Ltv\MysqlCustomerFieldRepository($this->conn)
        );
        $crm->merge(1, $second, $first);
        $input['customer_id'] = $first;
        foreach ($receipts as $click => $receipt) {
            $retry = $tests->shown($input + ['receipt' => $receipt])['data'];
            self::assertFalse($retry['recorded']);
            self::assertSame($decisions[$click], $retry['decision']);
        }
        $this->click(104, 8, time() - 60);
        $customers->stampClickCustomer(104, $first);
        foreach ([self::signed(101, 'different-assignment'), self::signed(104, 'third-assignment'),
            self::signed(104, 'before-merge-1'), self::signed(101, 'before-merge-1', 'original')] as $receipt) {
            try {
                $tests->shown($input + ['receipt' => $receipt]);
                self::fail('A new enrollment or changed assignment must still conflict');
            } catch (ConflictException $e) {
                self::assertStringContainsString('assignment', $e->getMessage());
            }
        }
        foreach (['202_offer_decisions', '202_offer_exposures'] as $table) {
            self::assertSame(2, (int) self::$db->query("SELECT COUNT(*) FROM $table WHERE user_id=1")->fetch_row()[0]);
        }
    }

    public function testErasureBeforeFirstReceiptDoesNotRestoreAnAssignment(): void
    {
        [$tests, $first, $plan] = $this->setupOffer(true);
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        $customers = new MysqlCustomerRepository($this->conn);
        $neighbor = $customers->resolveOrCreateByAlias(1, 'custom', 'neighbor', [], null, time());
        $this->click(103, 8, time() - 60);
        $customers->stampClickCustomer(103, $neighbor);
        $input = $key + ['consent' => true, 'rendered' => true];
        $delayed = $input + ['customer_id' => $first, 'receipt' => self::signed(101, 'before-erase')];
        $crm = new \Prosper202\Ltv\MysqlCustomerCrmRepository(
            $this->conn, $customers, new \Prosper202\Ltv\MysqlCustomerFieldRepository($this->conn)
        );
        $crm->erase(1, $first);
        try {
            $tests->shown($delayed);
            self::fail('An erased customer cannot receive another assignment');
        } catch (\Api\V3\Exception\NotFoundException $e) {
            self::assertSame('Customer not found', $e->getMessage());
        }
        foreach (['202_offer_decisions', '202_offer_exposures'] as $table) {
            self::assertSame(0, (int) self::$db->query("SELECT COUNT(*) FROM $table WHERE customer_id=$first")->fetch_row()[0]);
        }
        $result = $tests->shown($input + ['customer_id' => $neighbor, 'receipt' => self::signed(103, 'still-active')]);
        self::assertTrue($result['data']['recorded']);
    }

    public function testPaidOrderLeaderRequiresOneCurrencyAcrossAllMatureGroups(): void
    {
        [$tests, $first, $plan] = $this->setupOffer(shared: true);
        $plan['primary'] = 'paid_orders';
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        $customers = new MysqlCustomerRepository($this->conn);
        $events = new EventsController(self::$db, 1);
        foreach ([101 => 'sharing', 103 => 'original', 104 => 'permissions', 105 => 'original'] as $click => $variant) {
            $id = $first;
            if ($click !== 101) {
                $id = $customers->resolveOrCreateByAlias(1, 'custom', 'buyer-' . $click, [], null, time());
                self::fixture("INSERT INTO 202_subscriptions SET user_id=1, customer_id=$id, external_sub_id='sub-$click',
                    plan_name='Solo', status='active', mrr=30");
                $this->click($click, 8, time() - 60);
                $customers->stampClickCustomer($click, $id);
            }
            $shown = $tests->shown($key + ['customer_id' => $id, 'consent' => true, 'rendered' => true,
                'receipt' => self::signed($click, 'assigned-' . $click, $variant),
            ])['data'];
            self::assertTrue($shown['recorded']);
            if ($click === 101 || $click === 103) {
                $events->create(['click_id' => $click, 'events' => [['event_id' => 'order-' . $click,
                    'name' => 'purchase', 'transaction_id' => 'sale-' . $click, 'revenue' => 40]]]);
            }
        }
        self::fixture('UPDATE 202_offer_decisions SET shown_at=shown_at-91*86400');
        self::fixture('UPDATE 202_goal_outcomes SET reached_at=reached_at-91*86400');
        self::fixture('UPDATE 202_revenue_events SET occurred_at=occurred_at-91*86400');
        $goal = $plan['goals'][0]['id'];
        $shown = (int) self::$db->query('SELECT MIN(shown_at) FROM 202_offer_decisions')->fetch_row()[0];
        self::fixture("UPDATE 202_campaign_goals SET created_at=$shown WHERE goal_id=$goal AND campaign_id=8");
        self::fixture('UPDATE 202_clicks SET click_time=click_time-91*86400');
        $report = $tests->report($key)['data'];
        self::assertFalse($report['preliminary']);
        self::assertSame('sharing', $report['descriptive_leader']);

        // A goal expires at the exclusive end of its eighth day. The
        // seventh day after exposure still belongs to the experiment.
        $anchor = (int) self::$db->query('SELECT shown_at FROM 202_offer_decisions WHERE click_id=104')->fetch_row()[0];
        foreach ([86401, 86400, 86399] as $age) {
            $visit = $anchor - $age;
            self::fixture("UPDATE 202_clicks SET click_time=$visit WHERE click_id=104");
            $window = $tests->report($key)['data'];
            self::assertSame($age >= 86400, $window['preliminary']);
            self::assertSame($age >= 86400 ? null : 'sharing', $window['descriptive_leader']);
        }

        $this->goals->detach(1, 8, $goal);
        $lost = $tests->report($key)['data'];
        self::assertTrue($lost['preliminary']);
        self::assertNull($lost['descriptive_leader']);
        $this->goals->attach(1, 8, $goal, null, true, $shown + 100);
        self::assertNull($tests->report($key)['data']['descriptive_leader']);
        $this->goals->setEveryCampaign(1, $goal, $shown + 50, time());
        self::assertNull($tests->report($key)['data']['descriptive_leader']);
        $this->goals->setEveryCampaign(1, $goal, $shown, time());
        self::assertSame('sharing', $tests->report($key)['data']['descriptive_leader']);
        $this->goals->detach(1, 8, $goal);
        self::assertSame('sharing', $tests->report($key)['data']['descriptive_leader']);

        // Only a rule change during attribution can hide a missed conversion.
        $this->goals->addVersion(1, $goal, \Prosper202\Goals\GoalDefinition::parse([
            'name' => 'Edited', 'trigger' => ['event' => 'different_purchase'], 'value' => ['type' => 'from_property'],
        ], $goal), time());
        self::assertSame('sharing', $tests->report($key)['data']['descriptive_leader']);
        $changed = $shown + 3600;
        self::fixture("UPDATE 202_goal_versions SET effective_at=$changed WHERE goal_id=$goal AND version=2");
        $uncertain = $tests->report($key)['data'];
        self::assertTrue($uncertain['preliminary']);
        self::assertNull($uncertain['descriptive_leader']);
        self::assertNotEmpty($uncertain['traces'][0]['unattributed']);
        self::fixture("UPDATE 202_goal_versions SET effective_at=UNIX_TIMESTAMP() WHERE goal_id=$goal AND version=2");
        self::fixture("UPDATE 202_revenue_events SET currency='EUR' WHERE transaction_id='sale-103'");
        $mixed = $tests->report($key)['data'];
        self::assertSame(2, array_sum(array_column($mixed['groups'], 'paid_orders')));
        self::assertTrue($mixed['preliminary']);
        self::assertNull($mixed['descriptive_leader']);
    }

    public function testDelayedReceiptKeepsOutcomesAfterTheSignedAssignment(): void
    {
        [$tests, $id, $plan] = $this->setupOffer();
        $prior = $this->goal(8, ['name' => 'Trial viewed', 'trigger' => ['event' => 'trial-viewed']]);
        $progress = $this->goal(8, ['name' => 'Trial started', 'trigger' => ['event' => 'trial-started']]);
        $plan['goals'][] = ['id' => $prior, 'version' => 1, 'role' => 'progress'];
        $plan['goals'][] = ['id' => $progress, 'version' => 1, 'role' => 'progress'];
        $key = ['approval' => $tests->preview(['plan' => $plan])['data']['approval']];
        $tests->publish($key + ['plan' => $plan]);
        // Set the publication fixture in the past so both events can be
        // delivered before the receipt without depending on a real wait.
        self::fixture('UPDATE 202_offer_tests SET published_at=published_at-50');
        $at = time() - 20;
        $events = new EventsController(self::$db, 1);
        $events->create(['click_id' => 101, 'events' => [
            ['event_id' => 'before-assignment', 'name' => 'trial-viewed', 'occurred_at' => $at - 1],
            ['event_id' => 'before-collection', 'name' => 'trial-started', 'occurred_at' => $at + 1],
        ]]);

        $shown = $tests->shown($key + ['customer_id' => $id, 'consent' => true, 'rendered' => true,
            'receipt' => self::signed(101, 'delivery-late', 'sharing', $at),
        ])['data'];
        self::assertTrue($shown['recorded']);
        $trace = $tests->report($key + ['decision' => $shown['decision']])['data']['traces'][0];
        self::assertCount(1, $trace['outcomes']);
        self::assertSame($progress . '/1', $trace['outcomes'][0]['goal']);
        self::assertSame($at, $trace['shown_at']);
        self::assertSame($at, (int) self::$db->query('SELECT shown_at FROM 202_offer_exposures')->fetch_row()[0]);
    }

    public function testOfferExperimentQualificationExclusionAndLateReturns(): void
    {
        [$tests, $id, $plan, $api] = $this->setupOffer();
        $qualified = $this->goal(8, ['name' => 'Invited', 'trigger' => ['event' => 'invited']]);
        $plan['goals'][] = ['id' => $qualified, 'version' => 1, 'role' => 'qualification'];
        $preview = fn (array $p) => $tests->preview(['plan' => $p, 'customer_id' => $id])['data'];
        self::assertFalse($preview($plan)['example']['eligible']);
        $events = new EventsController(self::$db, 1);
        $events->create(['click_id' => 101, 'events' => [['event_id' => 'i', 'name' => 'invited', 'occurred_at' => time() - 2]]]);
        self::assertTrue($preview($plan)['example']['eligible']);
        $excluded = $plan;
        $excluded['goals'][] = ['id' => $qualified, 'version' => 1, 'role' => 'exclusion'];
        self::assertFalse($preview($excluded)['example']['eligible']);
        $key = ['approval' => $preview($plan)['approval']];
        $tests->publish($key + ['plan' => $plan]);
        $tests->shown($key + ['customer_id' => $id, 'receipt' => self::signed(101, 'a1'),
            'rendered' => true, 'consent' => true]);
        $events->create(['click_id' => 101, 'events' => [['event_id' => 'sale', 'name' => 'purchase',
            'transaction_id' => 'sale', 'revenue' => 40]]]);
        self::fixture('UPDATE 202_offer_decisions SET shown_at=shown_at-91*86400');
        self::fixture('UPDATE 202_goal_outcomes SET reached_at=reached_at-91*86400');
        self::fixture('UPDATE 202_revenue_events SET occurred_at=occurred_at-91*86400');
        $api->recordRevenue(['customer_id' => $id, 'event_type' => 'refund', 'amount' => 10,
            'transaction_id' => 'return', 'external_ref' => 'sale', 'idempotency_key' => 'late']);
        $order = $tests->report($key)['data']['traces'][0]['orders'][0];
        self::assertTrue($order['refunds'][0]['late']);
        self::assertSame('40.00000', $order['observation_net']);
        self::assertSame('30.00000', $order['net']);
    }

    public function testOfferExperimentRefusesForeignStaleAndUnverifiedInputs(): void
    {
        [$tests, $id, $plan] = $this->setupOffer();
        $preview = $tests->preview(['plan' => $plan])['data'];
        $approved = ['approval' => $preview['approval']];
        foreach (['site' => 'p202_different', 'account' => 'other', 'pool_revision' => 3, 'campaign' => 9,
            'primary' => 'paid_orders', 'version' => 2, 'goals' => [['id' => 3, 'version' => 1, 'role' => 'conversion']]] as $key => $value) {
            try {
                $tests->publish($approved + ['plan' => [$key => $value] + $plan]);
                self::fail('Accepted changed ' . $key);
            } catch (ValidationException | ConflictException) {
                self::assertSame([], $tests->discover([])['data']['tests']);
            }
        }
        $tests->publish($approved + ['plan' => $plan]);
        foreach ([self::signed(101, 'receipt') . 'x', self::signed(101, 'receipt', 'unreviewed')] as $receipt) {
            try {
                $tests->shown($approved + ['customer_id' => $id, 'receipt' => $receipt, 'consent' => true, 'rendered' => true]);
                self::fail('Accepted changed receipt');
            } catch (ValidationException) {
                self::assertSame([], $tests->report($approved)['data']['traces']);
            }
        }
        $tests->pause($approved);
        $this->expectException(ConflictException::class);
        $tests->shown($approved + ['customer_id' => $id, 'receipt' => self::signed(101, 'receipt'), 'consent' => true, 'rendered' => true]);
    }
}
