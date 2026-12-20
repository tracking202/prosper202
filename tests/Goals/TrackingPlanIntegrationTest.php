<?php

declare(strict_types=1);

namespace Tests\Goals;

use Api\V3\Controllers\EventsController;
use Api\V3\Controllers\TrackingPlanController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Goals\GoalEngine;

/** @group integration */
final class TrackingPlanIntegrationTest extends TestCase
{
    use GoalDatabase;

    private static function plan(): array
    {
        $events = [
            ['event_id' => 'tour', 'name' => 'tour', 'occurred_at' => 10, 'received_at' => 15],
            ['event_id' => 'save', 'name' => 'inquiry', 'source' => 'server', 'occurred_at' => 18, 'saved' => false],
        ];
        $rejected = $events;
        $events[1]['saved'] = true;
        $events[] = $events[1];
        $steps = [
            ['name' => 'Lead', 'after' => ['Visit'], 'conversion' => true, 'trigger' => ['event' => 'inquiry']],
            ['name' => 'Visit', 'trigger' => ['event' => 'tour']],
        ];
        for ($i = 1; $i <= 28; $i++) {
            $steps[] = ['name' => 'Photo ' . $i, 'trigger' => ['event' => 'photo' . $i], 'sample' => ['index' => $i]];
        }
        return ['version' => 1, 'campaign_id' => 7, 'steps' => $steps, 'journeys' => [
            ['visit_id' => 'bad-form', 'events' => $rejected, 'expect' => 0],
            ['visit_id' => 'good-form', 'events' => $events, 'expect' => 1],
            ['visit_id' => 'admin', 'admin' => true, 'events' => $events, 'expect' => 0],
            ['visit_id' => 'opt-out', 'consent' => false, 'events' => $events, 'expect' => 0],
            ['visit_id' => 'preview', 'preview' => true, 'events' => $events, 'expect' => 0],
        ]];
    }

    public function testIgnoredRowsCannotCarryAnEarlierBatchTimeIntoTheNextRequest(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $first = ['event_id' => 'earlier', 'name' => 'view', 'source' => 'server', 'saved' => true, 'occurred_at' => 10];
        $sale = ['event_id' => 'sale', 'name' => 'purchase', 'source' => 'server', 'saved' => true, 'occurred_at' => 86401];
        $body = ['plan' => ['version' => 1, 'campaign_id' => 7, 'steps' => [[
            'name' => 'Order', 'trigger' => ['event' => 'purchase'], 'conversion' => true,
            'within' => ['days' => 1, 'from' => 'click'], 'value' => ['type' => 'fixed', 'amount' => 29],
        ]]]];
        foreach ([
            ['preview' => true], ['consent' => false], ['admin' => true],
            ['source' => 'server', 'saved' => false], ['source' => 'server', 'saved' => true, 'admin' => true],
        ] as $flags) {
            $events = [$first, $flags + ['event_id' => 'ignored', 'name' => 'view'], $sale];
            $body['plan']['journeys'] = [['visit_id' => 'boundary', 'click_at' => 1, 'expect' => 0, 'events' => $events]];
            $late = $api->run($body, false)['data']['test_visits'][0];
            self::assertSame(86401, $late['events'][2]['received_at']);
            self::assertSame(0, $late['conversions']);
            self::assertTrue($late['passed']);
        }
        $body['plan']['journeys'][0]['events'][2]['occurred_at'] = 86400;
        $body['plan']['journeys'][0]['expect'] = 1;
        $draft = $api->run($body, false)['data'];
        self::assertTrue($draft['passed']);
        $published = $api->run($body + ['approval' => $draft['approval']], true)['data'];
        self::assertSame('29.00000', $published['test_visits'][0]['click_payout']);
        $now = time() + 10;
        foreach ([86400 => 721, 86401 => 722] as $at => $click) {
            $this->click($click, 7, $now - $at + 1);
            $events = new EventsController(self::$db, 1, static fn(): int => $now);
            $events->create(['click_id' => $click, 'events' => [['event_id' => 'sale', 'name' => 'purchase']]]);
            self::assertCount($at === 86400 ? 1 : 0, $this->counted($click));
        }
    }

    public function testWebsitePlanRefusesInstallWindowEvenWithoutJourneys(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => ['version' => 1, 'campaign_id' => 7, 'steps' => [[
            'name' => 'Paid', 'trigger' => ['event' => 'order'], 'conversion' => true,
            'within' => ['days' => 7, 'from' => 'install'],
        ]]]];
        foreach ([false, true] as $apply) {
            try {
                $api->run($body + ($apply ? ['approval' => str_repeat('0', 64)] : []), $apply);
                self::fail('accepted a website goal requiring an install timestamp');
            } catch (ValidationException $e) {
                self::assertStringContainsString('click', $e->getMessage());
                self::assertSame(0, $this->goals->list(1, [], 0, 50)['total']);
            }
        }
        $body['plan']['steps'][0]['within']['from'] = 'click';
        $body['plan']['journeys'] = [['visit_id' => 'order', 'expect' => 1, 'events' => [
            ['event_id' => 'order', 'name' => 'order', 'saved' => true, 'source' => 'server'],
        ]]];
        $draft = $api->run($body, false)['data'];
        self::assertTrue($draft['passed']);
        self::assertTrue($api->run($body + ['approval' => $draft['approval']], true)['data']['applied']);
    }

    public function testPreviewRejectsUnstorableClickPayoutsAndShowsTheCountedAmount(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => ['version' => 1, 'campaign_id' => 7, 'steps' => [[
            'name' => 'Paid invoice', 'trigger' => ['event' => 'invoice'], 'conversion' => true,
            'repeat' => ['mode' => 'each', 'max' => 2], 'value' => ['type' => 'fixed', 'amount' => '500000.00000'],
        ]], 'journeys' => [['visit_id' => 'paid', 'expect' => 2, 'events' => [
            ['event_id' => 'a', 'name' => 'invoice', 'saved' => true, 'source' => 'server'],
            ['event_id' => 'b', 'name' => 'invoice', 'saved' => true, 'source' => 'server'],
        ]]]]];
        $overflow = $api->run($body, false)['data'];
        self::assertFalse($overflow['passed']);
        self::assertStringContainsString('click value', $overflow['test_visits'][0]['error']);
        try {
            $api->run($body + ['approval' => $overflow['approval']], true);
            self::fail('allowed approval with a total beyond the ledger limit');
        } catch (ConflictException) {
            self::assertSame(0, $this->goals->list(1, [], 0, 50)['total']);
        }
        $this->setMode(7, 'replace');
        $replace = $api->run($body, false)['data']['test_visits'][0];
        self::assertTrue($replace['passed']);
        self::assertSame('500000.00000', $replace['click_payout']);
        self::assertFalse($replace['events'][0]['outcomes'][0]['counted']);
        self::assertTrue($replace['events'][1]['outcomes'][0]['counted']);
        $this->setMode(7, 'accumulate');
        // The click ledger holds five places but the spy row rounds to cents.
        $body['plan']['steps'][0]['value']['amount'] = '499999.99999';
        self::assertFalse($api->run($body, false)['data']['passed']);
        $body['plan']['steps'][0]['value']['amount'] = '499999.99749';
        $draft = $api->run($body, false)['data'];
        $saved = $api->run($body + ['approval' => $draft['approval']], true)['data'];
        $visit = $saved['test_visits'][0];
        self::assertSame('999999.99498', $visit['click_payout']);
        self::assertSame('499999.99749', $visit['events'][0]['outcomes'][0]['amount']);
        $now = time() + 10;
        $this->click(763, 7, $now);
        $api = new EventsController(self::$db, 1, static fn(): int => $now);
        $api->create(['click_id' => 763, 'events' => [
            ['event_id' => 'a', 'name' => 'invoice'], ['event_id' => 'b', 'name' => 'invoice'],
        ]]);
        self::assertSame($visit['click_payout'], $this->clickState(763)['payout']);
    }

    public function testPlanWithoutJourneysRefusesAPayoutTheClickCannotStore(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $fixed = ['type' => 'fixed', 'amount' => '999999.99500'];
        $property = ['type' => 'from_property', 'prop' => 'order_total'];
        foreach ([[$fixed, []], [$property, ['order_total' => 999999.995]]] as [$value, $sample]) {
            $body = ['plan' => ['version' => 1, 'campaign_id' => 7, 'steps' => [[
                'name' => 'Paid invoice', 'trigger' => ['event' => 'invoice'], 'conversion' => true,
                'value' => $value, 'sample' => $sample,
            ]]]];
            try {
                $api->run($body, false);
                self::fail('previewed a payout that rounds to a million cents');
            } catch (ValidationException $e) {
                self::assertStringContainsString('999999.99', $e->getMessage());
                self::assertSame(0, $this->goals->list(1, [], 0, 50)['total']);
            }
        }
        $body['plan']['steps'][0]['value'] = ['type' => 'fixed', 'amount' => '999999.99499'];
        $body['plan']['steps'][0]['sample'] = [];
        $draft = $api->run($body, false)['data'];
        self::assertTrue($draft['passed']);
        self::assertTrue($api->run($body + ['approval' => $draft['approval']], true)['data']['applied']);
        $now = time() + 10;
        $this->click(764, 7, $now);
        $events = new EventsController(self::$db, 1, static fn(): int => $now + 1);
        $events->create(['click_id' => 764, 'events' => [['event_id' => 'a', 'name' => 'invoice']]]);
        self::assertSame('999999.99499', $this->clickState(764)['payout']);
    }

    public function testNonFinitePlanNumbersFailValidationBeforePreviewOrApply(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $body['plan']['journeys'][1]['events'][0]['properties'] = ['size' => 12.5];
        $draft = $api->run($body, false)['data'];
        self::assertTrue($draft['passed']);
        $approval = ['approval' => $draft['approval']];
        foreach ([false, true] as $apply) {
            foreach (['sample', 'event'] as $location) {
                $invalid = $body;
                $bad = json_decode('{"size":1e999}', true, 4, JSON_THROW_ON_ERROR);
                if ($location === 'sample') {
                    $invalid['plan']['steps'][1]['sample'] = $bad;
                } else {
                    $invalid['plan']['journeys'][1]['events'][0]['properties'] = $bad;
                }
                try {
                    $api->run($invalid + ($apply ? $approval : []), $apply);
                    self::fail('accepted an unrepresentable number');
                } catch (ValidationException $e) {
                    self::assertStringContainsString('finite', $e->getMessage());
                    self::assertSame(0, $this->goals->list(1, [], 0, 50)['total']);
                }
            }
        }
        self::assertTrue($api->run($body + $approval, true)['data']['applied']);
    }

    public function testPromotingTrackingOnlyHistoryCannotPayAnOldBrowserEventOnReplay(): void
    {
        $this->assertBrowserPayoutPreserved(false);
    }

    public function testReplacingZeroOverrideCannotPayAnOldBrowserEventOnReplay(): void
    {
        $this->assertBrowserPayoutPreserved('0');
    }

    private function assertBrowserPayoutPreserved(string|false $override): void
    {
        $this->campaign(7);
        $before = $this->clock = time() - 100;
        $signup = $this->goal(7, ['name' => 'Signup', 'trigger' => ['event' => 'signup']], false);
        $quote = $this->goal(7, ['name' => 'Quote', 'trigger' => ['event' => 'quote'],
            'after' => [$signup], 'value' => ['type' => 'fixed', 'amount' => 35]], $override);
        $this->click(705, 7, $before);
        $this->ingest(705, [$this->event('web-quote', 'quote', $before + 10)]);
        self::assertSame([], $this->ledger(705));

        $plans = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => ['version' => 1, 'campaign_id' => 7, 'steps' => [
            ['name' => 'Quote', 'trigger' => ['event' => 'quote'], 'conversion' => true,
                'value' => ['type' => 'fixed', 'amount' => 35]],
        ]]];
        $refused = false;
        try {
            $draft = $plans->run($body, false)['data'];
            $plans->run($body + ['approval' => $draft['approval']], true);
        } catch (ConflictException $e) {
            self::assertStringContainsString('new goal name', $e->getMessage());
            $refused = true;
            $body['plan']['steps'][0]['name'] = 'Saved quote';
            $body['plan']['steps'][0]['trigger']['event'] = 'saved_quote';
            $fresh = $plans->run($body, false)['data'];
            $plans->run($body + ['approval' => $fresh['approval']], true);
        }
        $now = time() + 10;
        $events = new EventsController(self::$db, 1, static fn(): int => $now);
        $late = $events->create(['click_id' => 705, 'events' => [
            ['event_id' => 'late-signup', 'name' => 'signup', 'occurred_at' => $before + 5],
        ]]);
        self::assertTrue($late['data']['replayed']);
        $expected = $override === false ? [] : ['0.00000'];
        self::assertSame($expected, array_column($this->counted(705), 'click_payout'), 'browser payout changed');
        self::assertTrue($refused);
        $terms = $this->goals->campaignTerms(7, 1);
        if ($override === false) {
            self::assertArrayNotHasKey($quote, $terms);
        } else {
            self::assertSame('0.00000', $terms[$quote]['payout']);
        }
        $events->create(['click_id' => 705, 'events' => [['event_id' => 'saved-quote', 'name' => 'saved_quote']]]);
        self::assertCount(count($expected) + 1, $this->counted(705));
        self::assertSame('35.00000', $this->clickState(705)['payout']);
    }

    public function testLateDiscountRetainsAnEarlierPaymentOnlyAcrossSeparateRequests(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $sale = ['event_id' => 'sale', 'name' => 'adjustment', 'source' => 'server', 'saved' => true,
            'properties' => ['delta' => 120], 'occurred_at' => 20, 'received_at' => 20];
        $discount = ['event_id' => 'discount', 'name' => 'adjustment', 'source' => 'server', 'saved' => true,
            'properties' => ['delta' => -40], 'occurred_at' => 10, 'received_at' => 30];
        $body = ['plan' => ['version' => 1, 'campaign_id' => 7, 'steps' => [[
            'name' => 'Net checkout', 'trigger' => ['event' => 'adjustment'], 'conversion' => true,
            'threshold' => ['sum' => ['prop' => 'delta', 'gte' => 100]], 'sample' => ['delta' => 120],
            'value' => ['type' => 'fixed', 'amount' => 25],
        ]], 'journeys' => [
            ['visit_id' => 'late', 'expect' => 1, 'events' => [$sale, $discount]],
            ['visit_id' => 'together', 'expect' => 0, 'events' => [['received_at' => 30] + $sale, $discount]],
        ]]];
        $separate = $body;
        $separate['plan']['journeys'] = [['visit_id' => 'ignored', 'expect' => 1, 'events' => [
            array_diff_key($sale, ['received_at' => true]),
            ['event_id' => 'ignored', 'name' => 'view', 'consent' => false],
            array_diff_key($discount, ['received_at' => true]),
        ]]];
        $late = $api->run($separate, false)['data']['test_visits'][0];
        self::assertTrue($late['passed']);
        self::assertSame('25.00000', $late['click_payout']);
        $preview = $api->run($body, false)['data'];
        self::assertTrue($preview['passed']);
        self::assertSame([1, 0], array_column($preview['test_visits'], 'counted_conversions'));
        $saved = $api->run($body + ['approval' => $preview['approval']], true)['data'];
        self::assertSame([1, 0], array_column($saved['test_visits'], 'conversions'));
        $now = time() + 10;
        $this->click(790, 7, $now);
        $this->click(791, 7, $now);
        foreach ([&$sale, &$discount] as &$event) {
            unset($event['source'], $event['saved'], $event['received_at']);
            $event['occurred_at'] += $now;
        }
        unset($event);
        (new EventsController(self::$db, 1, static fn(): int => $now + 20))->create(['click_id' => 790, 'events' => [$sale]]);
        $later = new EventsController(self::$db, 1, static fn(): int => $now + 30);
        self::assertTrue($later->create(['click_id' => 790, 'events' => [$discount]])['data']['replayed']);
        $later->create(['click_id' => 791, 'events' => [$sale, $discount]]);
        self::assertCount(1, $this->counted(790));
        self::assertSame('25.00000', $this->clickState(790)['payout']);
        self::assertSame([], $this->counted(791));
    }

    public function testJourneyIncludesRetainedSharedPayoutsAndApprovalBindsTheirTerms(): void
    {
        $this->campaign(7);
        $this->campaign(8);
        $api = new TrackingPlanController(self::$db, 1);
        $existing = $this->goal(8, ['name' => 'Existing deposit', 'trigger' => ['event' => 'deposit']]);
        $this->goals->attach(1, 7, $existing, 1200000, false, $this->clock);
        $body = ['plan' => [
            'version' => 1, 'campaign_id' => 7, 'steps' => [[
                'name' => 'Checkout', 'conversion' => true, 'trigger' => ['event' => 'deposit'],
            ]], 'journeys' => [['visit_id' => 'paid', 'expect' => 1, 'events' => [[
                'event_id' => 'saved', 'name' => 'deposit', 'source' => 'server', 'saved' => true,
            ]]]],
        ]];
        $draft = $api->run($body, false)['data'];
        self::assertSame(2, $draft['test_visits'][0]['conversions']);
        self::assertFalse($draft['passed']);
        self::assertSame(['Checkout'], array_keys($draft['integration']));
        try {
            $api->run($body + ['approval' => $draft['approval']], true);
            self::fail('published overlapping payouts despite a single-conversion assertion');
        } catch (ConflictException) {
            self::assertSame([$existing], array_keys($this->goals->campaignTerms(7, 1)));
        }
        $body['plan']['steps'][0]['trigger']['event'] = 'other';
        $draft = $api->run($body, false)['data'];
        self::assertTrue($draft['passed']);
        $this->goals->attach(1, 7, $existing, 1300000, false, $this->clock + 1);
        try {
            $api->run($body + ['approval' => $draft['approval']], true);
            self::fail('accepted a changed retained payout');
        } catch (ConflictException) {
            self::assertCount(1, $this->goals->campaignTerms(7, 1));
        }
        $fresh = $api->run($body, false)['data'];
        $saved = $api->run($body + ['approval' => $fresh['approval']], true)['data'];
        self::assertSame(1, $saved['test_visits'][0]['conversions']);
        self::assertSame($existing, $saved['test_visits'][0]['events'][0]['outcomes'][0]['goal_id']);
        self::assertNotSame($existing, $saved['steps'][0]['goal_id']);
    }

    public function testThirtyGoalsTwiceWithAnIsolatedTraceAndARealSavedInquiry(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $preview = $api->run($body, false)['data'];
        self::assertTrue($preview['passed'], json_encode($preview['test_visits']));
        self::assertSame(30, $preview['changes']);
        self::assertSame(['delayed', 'rejected'], array_column($preview['test_visits'][0]['events'], 'status'));
        self::assertSame(['delayed', 'reached', 'duplicate'], array_column($preview['test_visits'][1]['events'], 'status'));
        self::assertSame([0, 1, 0, 0, 0], array_column($preview['test_visits'], 'conversions'));
        self::assertSame(0, $this->goals->list(1, [], 0, 50)['total']);
        $approval = ['approval' => $preview['approval']];
        $saved = $api->run($body + $approval, true)['data'];
        self::assertSame(30, $saved['changes']);
        $again = $api->run($body + $approval, true)['data'];
        self::assertSame(0, $again['changes']);
        self::assertSame(array_column($saved['steps'], 'goal_id'), array_column($again['steps'], 'goal_id'));
        self::assertSame(30, $this->goals->list(1, [], 0, 50)['total']);
        self::assertSame(30, (int) self::$db->query('SELECT COUNT(*) FROM 202_goal_versions')->fetch_row()[0]);
        foreach (['202_clicks', '202_goal_events', '202_goal_outcomes', '202_conversion_logs'] as $table) {
            self::assertSame(0, (int) self::$db->query("SELECT COUNT(*) FROM $table")->fetch_row()[0]);
        }
        $now = time() + 10;
        $this->click(765, 7, $now);
        $events = new EventsController(self::$db, 1, static fn(): int => $now + 2);
        $events->create(['click_id' => 765, 'events' => [['event_id' => 'tour', 'name' => 'tour', 'occurred_at' => $now]]]);
        $this->clock = $now + 1;
        $this->ingest(765, [$this->event('pixel', 'inquiry', $now + 1, [], 50, true)]);
        self::assertSame(0, $this->clickState(765)['lead']);
        $inquiry = ['click_id' => 765, 'events' => [['event_id' => 'saved', 'name' => 'inquiry']]];
        self::assertTrue($events->create($inquiry)['data']['outcomes'][0]['payable']);
        self::assertSame(['saved'], $events->create($inquiry)['data']['duplicates']);
        self::assertSame(1, $this->clickState(765)['lead']);
        $row = self::$db->query("SELECT * FROM 202_goal_events WHERE event_id = 'saved'")->fetch_assoc();
        self::assertTrue(GoalEngine::eventFromRow($row)->viaApi);
        self::assertSame([], GoalEngine::eventFromRow($row)->properties);
        self::assertSame(1, (int) self::$db->query('SELECT COUNT(*) FROM 202_conversion_logs WHERE payable=1')->fetch_row()[0]);
    }

    public function testGeneratedServerExampleCarriesRevenueIntoThePublishedGoal(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => [
            'version' => 1, 'campaign_id' => 7, 'steps' => [[
                'name' => 'Paid reservation', 'conversion' => true, 'trigger' => ['event' => 'reservation_paid'],
                'value' => ['type' => 'from_property'], 'sample' => ['form' => 'reservation'],
            ]],
            'journeys' => [['visit_id' => 'paid', 'expect' => 1, 'events' => [[
                'event_id' => 'example-reservation', 'name' => 'reservation_paid', 'source' => 'server',
                'saved' => true, 'revenue' => 25, 'properties' => ['form' => 'reservation'],
            ]]]],
        ]];
        $preview = $api->run($body, false)['data'];
        self::assertTrue($preview['passed']);
        self::assertSame(1, $preview['integration']['Paid reservation']['body']['events'][0]['revenue']);
        $saved = $api->run($body + ['approval' => $preview['approval']], true)['data'];

        $now = time() + 10;
        $this->click(766, 7, $now);
        $events = new EventsController(self::$db, 1, static fn(): int => $now + 1);
        $example = $saved['integration']['Paid reservation']['body'];
        $example['click_id'] = 766;
        $outcome = $events->create($example)['data']['outcomes'][0];
        self::assertTrue($outcome['payable']);
        self::assertSame('1.00000', $this->clickState(766)['payout']);
    }

    public function testPreviewUsesTheGoalNamesDatabaseCollation(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $plan = ['version' => 1, 'campaign_id' => 7, 'steps' => [
            ['name' => 'Café signup', 'trigger' => ['event' => 'signup_finished']],
            ['name' => 'Cafe survey', 'trigger' => ['event' => 'survey_completed']],
        ]];
        self::assertSame(2, $api->run(['plan' => $plan], false)['data']['changes']);

        $plan['steps'][1]['name'] = 'Cafe signup';
        try {
            $api->run(['plan' => $plan], false);
            self::fail('Preview accepted two names that cannot be published together');
        } catch (ValidationException $e) {
            self::assertStringContainsString('unique step names', $e->getMessage());
        }
        self::assertSame(0, $this->goals->list(1, [], 0, 50)['total']);
    }

    public function testNameResumeVersionChangeAndStaleApproval(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $draft = $api->run($body, false)['data'];
        $visit = $this->goal(7, ['name' => 'Visit', 'trigger' => ['event' => 'different']]);
        try {
            $api->run($body + ['approval' => $draft['approval']], true);
            self::fail('stale approval accepted');
        } catch (ConflictException) {
            self::assertSame(1, $this->goals->list(1, [], 0, 50)['total']);
        }
        $fresh = $api->run($body, false)['data'];
        $saved = $api->run($body + ['approval' => $fresh['approval']], true)['data'];
        self::assertSame($visit, $saved['steps'][0]['goal_id']);
        self::assertSame(2, $saved['steps'][0]['version']);
        self::assertSame(0, $api->run($body, false)['data']['changes']);
    }

    public function testSharedGoalCannotBeRewrittenEvenIfAttachedAfterPreview(): void
    {
        $this->campaign(7);
        $this->campaign(8);
        $api = new TrackingPlanController(self::$db, 1);
        $id = $this->goal(7, ['name' => 'Lead', 'trigger' => ['event' => 'inquiry']]);
        $body = ['plan' => self::plan()];
        $preview = $api->run($body, false)['data'];
        $this->goals->attach(1, 8, $id, null, false, time());
        foreach ([true, false] as $apply) {
            try {
                $api->run($body + ($apply ? ['approval' => $preview['approval']] : []), $apply);
                self::fail('shared goal edit allowed');
            } catch (ConflictException $e) {
                self::assertStringContainsString('another campaign', $e->getMessage());
                self::assertSame(1, $this->goals->list(1, [], 0, 50)['total']);
                self::assertSame(1, (int) self::$db->query("SELECT current_version FROM 202_goals WHERE goal_id=$id")
                    ->fetch_row()[0]);
            }
        }
        $this->goals->detach(1, 8, $id);
        self::assertTrue($api->run($body + ['approval' => $preview['approval']], true)['data']['applied']);
    }

    public function testAConflictingSavedRetryInvalidatesTheJourneyAndApproval(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $visit = &$body['plan']['journeys'][1];
        foreach ([1, 2] as $i) {
            $visit['events'][$i]['properties'] = ['quantity' => 3];
        }
        $original = $api->run($body, false)['data'];
        self::assertTrue($original['passed']);
        $visit['events'][2]['properties']['quantity'] = 3.0;
        $conflict = $api->run($body, false)['data'];
        self::assertNotSame($original['approval'], $conflict['approval']);
        self::assertFalse($conflict['passed']);
        self::assertSame(0, $conflict['test_visits'][1]['conversions']);
        self::assertSame('rejected', $conflict['test_visits'][1]['events'][2]['status']);
        foreach ([$original, $conflict] as $preview) {
            try {
                $api->run($body + ['approval' => $preview['approval']], true);
                self::fail('accepted a conflicting retry');
            } catch (ConflictException) {
                self::assertSame(0, $this->goals->list(1, [], 0, 50)['total']);
            }
        }
        $visit['expect'] = 0;
        self::assertFalse($api->run($body, false)['data']['passed']);
    }

    public function testGeneratedExampleMustMatchTheTrigger(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $step = &$body['plan']['steps'][0];
        $step['trigger']['where'] = [['prop' => 'amount', 'op' => 'gte', 'value' => 3]];
        try {
            $api->run($body, false);
            self::fail('nonmatching example provided');
        } catch (ValidationException $e) {
            self::assertStringContainsString('sample', $e->getMessage());
        }
        $step['sample'] = ['amount' => 4];
        $example = $api->run($body, false)['data']['integration']['Lead']['body']['events'][0];
        self::assertSame(4, $example['properties']['amount']);
    }

    public function testAnIndirectlySharedPrerequisiteIsProtectedOnApply(): void
    {
        $this->campaign(7);
        $this->campaign(8);
        $api = new TrackingPlanController(self::$db, 1);
        $visit = $this->goal(7, ['name' => 'Visit', 'trigger' => ['event' => 'visit']]);
        $view = $this->goal(7, ['name' => 'View', 'trigger' => ['event' => 'view'], 'after' => [$visit]]);
        $lead = $this->goal(7, ['name' => 'Shared', 'trigger' => ['event' => 'lead'], 'after' => [$view]]);
        $body = ['plan' => self::plan()];
        $preview = $api->run($body, false)['data'];
        $this->goals->attach(1, 8, $lead, null, false, time(), false);
        try {
            $api->run($body + ['approval' => $preview['approval']], true);
            self::fail('changed a prerequisite of a shared goal');
        } catch (ConflictException $e) {
            self::assertStringContainsString('another campaign', $e->getMessage());
            self::assertSame(3, $this->goals->list(1, [], 0, 50)['total']);
        }
        $body['plan']['steps'][1]['name'] = 'Unrelated';
        $body['plan']['steps'][0]['after'] = ['Unrelated'];
        $preview = $api->run($body, false)['data'];
        self::assertTrue($api->run($body + ['approval' => $preview['approval']], true)['data']['applied']);
    }

    public function testServerBatchUsesOneClockAndRefusesExplicitNullTime(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $body['plan']['journeys'] = [['visit_id' => 'inquiry', 'expect' => 1, 'events' => [
            ['event_id' => 'z-tour', 'name' => 'tour', 'source' => 'server', 'saved' => true],
            ['event_id' => 'b-save', 'name' => 'inquiry', 'source' => 'server', 'saved' => true],
        ]]];
        $events = &$body['plan']['journeys'][0]['events'];
        $preview = $api->run($body, false)['data'];
        self::assertFalse($preview['passed']);
        self::assertSame(0, $preview['test_visits'][0]['conversions']);
        $events[0]['event_id'] = 'a-tour';
        self::assertTrue($api->run($body, false)['data']['passed']);
        $events[1]['occurred_at'] = null;
        $this->expectException(ValidationException::class);
        $api->run($body, false);
    }

    public function testMalformedSiblingCannotLeaveAPassingServerBatch(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $visit = &$body['plan']['journeys'][1];
        // Both arrive at 19. The first request entry explicitly says 18.
        $visit['events'][1]['received_at'] = $visit['events'][2]['received_at'] = 19;
        unset($visit['events'][2]['occurred_at']);
        self::assertFalse($api->run($body, false)['data']['passed']);
        $visit['events'][2]['event_id'] = 'different';
        $visit['events'][2]['properties'] = ['invalid' => ['nested']];
        $this->expectException(ValidationException::class);
        $api->run($body, false);
    }

    public function testRevenueSampleProducesAUsableServerExample(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => ['version' => 1, 'campaign_id' => 7, 'steps' => [[
            'name' => 'Reservation', 'conversion' => true, 'sample_revenue' => 25,
            'value' => ['type' => 'from_property'],
            'trigger' => ['event' => 'reserved', 'where' => [['prop' => '$revenue', 'op' => 'gte', 'value' => 20]]],
        ]]]];
        $draft = $api->run($body, false)['data'];
        $saved = $api->run($body + ['approval' => $draft['approval']], true)['data'];
        $example = $saved['integration']['Reservation']['body'];
        self::assertSame(25, $example['events'][0]['revenue']);
        $now = time() + 10;
        $this->click(766, 7, $now);
        $example['click_id'] = 766;
        $events = new EventsController(self::$db, 1, static fn(): int => $now + 1);
        self::assertCount(1, $events->create($example)['data']['outcomes']);
    }

    public function testUntimedServerBatchFollowsTheBrowserAndKeepsItsOwnTies(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => [
            'version' => 1, 'campaign_id' => 7,
            'steps' => [
                ['name' => 'Tour', 'trigger' => ['event' => 'tour']],
                ['name' => 'Form', 'trigger' => ['event' => 'form'], 'after' => ['Tour']],
                ['name' => 'Saved', 'trigger' => ['event' => 'save'], 'after' => ['Form'], 'conversion' => true],
            ],
            'journeys' => [['visit_id' => 'checkout', 'click_at' => 12, 'expect' => 1, 'events' => [
                ['event_id' => 'z-tour', 'name' => 'tour'],
                ['event_id' => 'y-form', 'name' => 'form'],
                ['event_id' => 'a-save', 'name' => 'save', 'source' => 'server', 'saved' => true],
                ['event_id' => 'a-save', 'name' => 'save', 'source' => 'server', 'saved' => true],
            ]]],
        ]];
        $preview = $api->run($body, false)['data'];
        self::assertTrue($preview['passed']);
        self::assertSame(['reached', 'reached', 'reached', 'duplicate'],
            array_column($preview['test_visits'][0]['events'], 'status'));
        $events = &$body['plan']['journeys'][0]['events'];
        $events[1] += ['occurred_at' => 40, 'received_at' => 45];
        $preview = $api->run($body, false)['data'];
        self::assertTrue($preview['passed']);
        $saved = $api->run($body + ['approval' => $preview['approval']], true)['data'];
        self::assertSame(1, $saved['test_visits'][0]['conversions']);
        $events[2]['received_at'] = $events[3]['received_at'] = 20;
        self::assertFalse($api->run($body, false)['data']['passed']);
    }

    public function testLaterServerRetryUsesStoredTimeButMustMatchContent(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $events = &$body['plan']['journeys'][1]['events'];
        unset($events[1]['occurred_at'], $events[2]['occurred_at']);
        $events[1]['received_at'] = 20;
        $events[2]['received_at'] = 30;
        $preview = $api->run($body, false)['data'];
        self::assertTrue($preview['passed']);
        self::assertSame('duplicate', $preview['test_visits'][1]['events'][2]['status']);
        self::assertTrue($api->run($body + ['approval' => $preview['approval']], true)['data']['applied']);
        $events[2]['revenue'] = 25;
        self::assertFalse($api->run($body, false)['data']['passed']);
        unset($events[2]['revenue']);
        $events[2]['occurred_at'] = 30;
        self::assertFalse($api->run($body, false)['data']['passed']);
    }

    public function testBrowserPrerequisiteUsesTheLandingPageRevenueFormat(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $view = &$body['plan']['journeys'][1]['events'][0];
        foreach ([1.234567, 1.23456, 0.00001, 0.000001] as $amount) {
            $view['revenue'] = $amount;
            $preview = $api->run($body, false)['data'];
            $accepted = in_array($amount, [1.23456, 0.00001], true);
            self::assertSame($accepted, $preview['passed']);
            self::assertSame((int) $accepted, $preview['test_visits'][1]['conversions']);
        }
        $body['plan']['steps'][1]['sample_revenue'] = 25;
        $body['plan']['steps'][1]['trigger']['where'] = [['prop' => '$revenue', 'op' => 'gte', 'value' => 20]];
        $preview = $api->run($body, false)['data'];
        self::assertStringContainsString('{"revenue":25}', $preview['integration']['Visit']['browser']);
    }

    public function testMixedTimesShareOneReceiptAndMatchAuthenticatedIntake(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $now = time() + 30;
        $body['plan']['journeys'] = [['visit_id' => 'mixed', 'click_at' => $now - 1, 'expect' => 0, 'events' => [
            ['event_id' => 'z-cart', 'name' => 'tour', 'source' => 'server', 'saved' => true, 'occurred_at' => $now],
            ['event_id' => 'a-order', 'name' => 'inquiry', 'source' => 'server', 'saved' => true],
        ]]];
        $draft = $api->run($body, false)['data'];
        self::assertTrue($draft['passed']);
        $saved = $api->run($body + ['approval' => $draft['approval']], true)['data'];
        self::assertSame(0, $saved['test_visits'][0]['conversions']);
        $this->click(776, 7, $now - 1);
        $events = new EventsController(self::$db, 1, static fn(): int => $now);
        $input = array_map(static fn(array $event): array => array_diff_key($event, ['source' => 1, 'saved' => 1]),
            $body['plan']['journeys'][0]['events']);
        $live = $events->create(['click_id' => 776, 'events' => $input])['data']['outcomes'];
        self::assertCount(1, $live);
        self::assertFalse($live[0]['payable']);
        $body['plan']['journeys'][0]['events'][0]['event_id'] = '0-cart';
        self::assertSame(1, $api->run($body, false)['data']['test_visits'][0]['conversions']);
    }

    public function testCampaignDefaultInstallPayoutIsPartOfApproval(): void
    {
        $this->campaign(7, 'accumulate', '5.00');
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $draft = $api->run($body, false)['data'];
        self::assertTrue($draft['unlisted_install_payout']['before']);
        self::assertFalse($draft['unlisted_install_payout']['after']);
        self::assertSame(5.0, (float) $draft['unlisted_install_payout']['campaign_default']);
        self::fixture('UPDATE 202_aff_campaigns SET aff_campaign_payout=7 WHERE aff_campaign_id=7');
        try {
            $api->run($body + ['approval' => $draft['approval']], true);
            self::fail('accepted a changed default payout');
        } catch (ConflictException) {
            self::assertSame([], $this->goals->campaignTerms(7, 1));
        }
        $fresh = $api->run($body, false)['data'];
        $api->run($body + ['approval' => $fresh['approval']], true);
        self::assertCount(1, $this->goals->campaignTerms(7, 1));
        $body['plan']['steps'][0]['conversion'] = false;
        $body['plan']['journeys'] = [];
        $restored = $api->run($body, false)['data'];
        self::assertFalse($restored['unlisted_install_payout']['before']);
        self::assertTrue($restored['unlisted_install_payout']['after']);
        $this->goal(7, ['name' => 'Separate', 'trigger' => ['event' => 'other']]);
        self::assertFalse($api->run($body, false)['data']['unlisted_install_payout']['after']);
    }

    public function testEncodedBrowserBodyFitsTheLandingEndpoint(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $properties = [];
        foreach (range(1, 32) as $i) {
            $properties['room' . $i] = str_repeat('&', 220);
        }
        $body['plan']['journeys'][1]['events'][0]['properties'] = $properties;
        self::assertFalse($api->run($body, false)['data']['passed']);
        $smaller = array_slice($properties, 0, 16);
        $body['plan']['journeys'][1]['events'][0]['properties'] = $smaller;
        $body['plan']['steps'][1]['sample'] = $smaller;
        self::assertTrue($api->run($body, false)['data']['passed']);
        $body['plan']['steps'][1]['sample'] = $properties;
        $this->expectException(ValidationException::class);
        $api->run($body, false);
    }

    public function testRetryBatchChecksTheFirstOccurrenceAgainstTheStoreOnlyOnce(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $events = &$body['plan']['journeys'][1]['events'];
        $events[1]['received_at'] = 18;
        unset($events[2]['occurred_at']);
        $events[2]['received_at'] = 25;
        $events[] = $events[2] + ['occurred_at' => 25];
        $preview = $api->run($body, false)['data'];
        self::assertTrue($preview['passed']);
        self::assertSame(['delayed', 'reached', 'duplicate', 'duplicate'],
            array_column($preview['test_visits'][1]['events'], 'status'));
        $events[3]['occurred_at'] = 24;
        self::assertFalse($api->run($body, false)['data']['passed']);
    }

    public function testSampleForAPropertyValuedConversionMustActuallyPay(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => ['version' => 1, 'campaign_id' => 7, 'steps' => [[
            'name' => 'Paid', 'trigger' => ['event' => 'order'], 'conversion' => true,
            'value' => ['type' => 'from_property', 'prop' => 'order_total'],
        ]]]];
        foreach ([[], ['order_total' => -1], ['order_total' => '40']] as $sample) {
            $body['plan']['steps'][0]['sample'] = $sample;
            try {
                $api->run($body, false);
                self::fail('generated an unpaid conversion example');
            } catch (ValidationException $e) {
                self::assertStringContainsString('order_total', $e->getMessage());
            }
        }
        $body['plan']['steps'][0]['sample'] = ['order_total' => 42.5];
        $draft = $api->run($body, false)['data'];
        $saved = $api->run($body + ['approval' => $draft['approval']], true)['data'];
        $now = time() + 10;
        $this->click(776, 7, $now);
        $example = $saved['integration']['Paid']['body'];
        $example['click_id'] = 776;
        $events = new EventsController(self::$db, 1, static fn(): int => $now + 1);
        self::assertTrue($events->create($example)['data']['outcomes'][0]['payable']);
        self::assertSame('42.50000', $this->clickState(776)['payout']);
    }

    public function testFirstTrackingOnlyStepDisclosesLegacyConversionCutover(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $web = new \Prosper202\Goals\WebEvents($this->conn);
        $body = ['plan' => ['version' => 1, 'campaign_id' => 7, 'steps' => [[
            'name' => 'Pricing', 'trigger' => ['event' => 'pricing'],
        ]]]];
        $query = ['event' => 'purchase'];
        self::assertFalse($web->campaignEvaluatesEvent(1, 7, time(), $query));
        $draft = $api->run($body, false)['data'];
        self::assertTrue($draft['legacy_event_routing']['changes']);
        self::assertStringContainsString('postback', $draft['legacy_event_routing']['warning']);
        $other = $this->goal(7, ['name' => 'Unpaid', 'trigger' => ['event' => 'view']], false);
        try {
            $api->run($body + ['approval' => $draft['approval']], true);
            self::fail('accepted stale routing');
        } catch (ConflictException) {
            self::assertGreaterThan(0, $other);
        }
        $fresh = $api->run($body, false)['data'];
        self::assertFalse($fresh['legacy_event_routing']['changes']);
        $api->run($body + ['approval' => $fresh['approval']], true);
        self::assertTrue($web->campaignEvaluatesEvent(1, 7, time() + 10, $query));
        self::assertTrue($web->campaignEvaluatesEvent(1, 7, time() + 10, ['event' => 'pricing']));
    }

    public function testPayoutModeChangesInvalidateApprovalAndDistinguishCountedRows(): void
    {
        $this->campaign(7, 'accumulate');
        $this->goal(7, ['name' => 'Existing', 'trigger' => ['event' => 'purchase']], '33');
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => ['version' => 1, 'campaign_id' => 7, 'steps' => [[
            'name' => 'New', 'trigger' => ['event' => 'purchase'], 'conversion' => true,
            'value' => ['type' => 'fixed', 'amount' => 48],
        ]], 'journeys' => [['visit_id' => 'purchase', 'expect' => 2, 'events' => [
            ['event_id' => 'sale', 'name' => 'purchase', 'source' => 'server', 'saved' => true],
        ]]]]];
        $both = $api->run($body, false)['data'];
        $this->setMode(7, 'replace');
        $latest = $api->run($body, false)['data'];
        self::assertNotSame($both['approval'], $latest['approval']);
        self::assertSame('accumulate', $both['payout_mode']);
        self::assertSame(2, $both['test_visits'][0]['counted_conversions']);
        self::assertSame('replace', $latest['payout_mode']);
        self::assertSame(2, $latest['test_visits'][0]['conversions']);
        self::assertSame(1, $latest['test_visits'][0]['counted_conversions']);
        try {
            $api->run($body + ['approval' => $both['approval']], true);
            self::fail('approved an intervening change to replace mode');
        } catch (ConflictException) {
            self::assertSame(1, $this->goals->list(1, [], 0, 50)['total']);
        }
        $saved = $api->run($body + ['approval' => $latest['approval']], true)['data'];
        self::assertSame(1, $saved['test_visits'][0]['counted_conversions']);
        $now = time() + 10;
        $this->click(764, 7, $now);
        $events = new EventsController(self::$db, 1, static fn(): int => $now);
        $events->create(['click_id' => 764, 'events' => [['event_id' => 'sale', 'name' => 'purchase']]]);
        self::assertCount(2, $this->ledger(764));
        self::assertCount($saved['test_visits'][0]['counted_conversions'], $this->counted(764));
        self::assertSame('48.00000', $this->clickState(764)['payout']);
    }

    public function testSharedEventIdBetweenBrowserAndApiIsNotAnIdempotentRetry(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $event = ['event_id' => 'same-id', 'name' => 'booking'];
        $body = ['plan' => ['version' => 1, 'campaign_id' => 7, 'steps' => [[
            'name' => 'Saved', 'trigger' => ['event' => 'booking'], 'conversion' => true,
        ]], 'journeys' => [['visit_id' => 'booking', 'expect' => 0, 'events' => [
            $event, $event + ['source' => 'server', 'saved' => true],
        ]]]]];
        $preview = $api->run($body, false)['data'];
        self::assertFalse($preview['passed']);
        self::assertSame('rejected', $preview['test_visits'][0]['events'][1]['status']);
        $body['plan']['journeys'][0]['events'][1]['event_id'] = 'unique-id';
        $body['plan']['journeys'][0]['expect'] = 1;
        $fresh = $api->run($body, false)['data'];
        $api->run($body + ['approval' => $fresh['approval']], true);
        $now = $this->clock = time() + 10;
        $this->click(765, 7, $now);
        $this->ingest(765, [$this->event('same-id', 'booking', $now)]);
        $events = new EventsController(self::$db, 1, static fn(): int => $now);
        try {
            $events->create(['click_id' => 765, 'events' => [$event]]);
            self::fail('silently discarded authenticated evidence');
        } catch (ConflictException) {
            self::assertSame([], $this->ledger(765));
        }
        $saved = ['click_id' => 765, 'events' => [['event_id' => 'unique-id'] + $event]];
        self::assertTrue($events->create($saved)['data']['outcomes'][0]['payable']);
        self::assertSame(['unique-id'], $events->create($saved)['data']['duplicates']);
        self::assertCount(1, $this->ledger(765));
    }

    public function testHistoricalEventRetriesDoNotAcquireNewServerEvidence(): void
    {
        $this->campaign(7);
        $now = $this->clock = time() + 10;
        $this->click(767, 7, $now);
        $this->goal(7, ['name' => 'Saved', 'trigger' => ['event' => 'booking', 'server_only' => true]]);
        foreach (['legacy-api' => true, 'legacy-page' => false] as $id => $trusted) {
            $event = $this->event($id, 'booking', $now, [], null, $trusted);
            $this->ingest(767, [$event]);
            $old = $event->fingerprint(legacy: true);
            self::fixture("UPDATE 202_goal_events SET fingerprint='$old' WHERE subject_id=767 AND event_id='$id'");
        }
        $api = new EventsController(self::$db, 1, static fn(): int => $now + 40);
        $body = ['click_id' => 767, 'events' => [['event_id' => 'legacy-api', 'name' => 'booking']]];
        self::assertSame(['legacy-api'], $api->create($body)['data']['duplicates']);
        self::assertSame(['legacy-page'], $this->ingest(767, [$event])['duplicates']);
        self::assertSame([], $this->ledger(767));
        $body['events'][0]['event_id'] = 'legacy-page';
        $this->expectException(ConflictException::class);
        $api->create($body);
    }

    public function testCampaignCaptureSettingControlsBrowserDeliveryAndBindsApproval(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $body['plan']['journeys'] = [$body['plan']['journeys'][1]];
        $active = $api->run($body, false)['data'];
        self::assertTrue($active['passed']);
        self::assertArrayHasKey('browser', $active['integration']['Visit']);
        self::fixture('UPDATE 202_aff_campaigns SET identity_signals=0 WHERE aff_campaign_id=7');
        $off = $api->run($body, false)['data'];
        self::assertFalse($off['passed']);
        self::assertNotSame($active['approval'], $off['approval']);
        self::assertFalse($off['browser_delivery']['identity_signals']);
        self::assertSame(0, $off['test_visits'][0]['conversions']);
        self::assertSame('ignored', $off['test_visits'][0]['events'][0]['status']);
        self::assertArrayNotHasKey('browser', $off['integration']['Visit']);
        self::assertSame('tour', $off['integration']['Visit']['body']['events'][0]['name']);
        foreach ([$active, $off] as $draft) {
            try {
                $api->run($body + ['approval' => $draft['approval']], true);
                self::fail('published a campaign with an undeliverable browser prerequisite');
            } catch (ConflictException) {
                self::assertSame(0, $this->goals->list(1, [], 0, 50)['total']);
            }
        }
        $body['plan']['journeys'][0]['events'][0] += ['source' => 'server', 'saved' => true];
        $server = $api->run($body, false)['data'];
        self::assertTrue($server['passed']);
        $saved = $api->run($body + ['approval' => $server['approval']], true)['data'];
        self::assertSame(1, $saved['test_visits'][0]['conversions']);
        self::assertSame(0, (int) self::$db->query('SELECT identity_signals FROM 202_aff_campaigns WHERE aff_campaign_id=7')->fetch_row()[0]);
    }

    public function testDelayedBrowserPrerequisiteUsesReceiptClockAndRetriesKeepTheFirstReceipt(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $events = &$body['plan']['journeys'][1]['events'];
        $events[0]['received_at'] = 40;
        $preview = $api->run($body, false)['data'];
        self::assertFalse($preview['passed']);
        self::assertSame(0, $preview['test_visits'][1]['conversions']);
        self::assertSame(40, $preview['test_visits'][1]['events'][0]['occurred_at']);
        self::assertSame(30, $preview['test_visits'][1]['events'][0]['delayed_seconds']);
        try {
            $api->run($body + ['approval' => $preview['approval']], true);
            self::fail('accepted a prerequisite that arrived too late');
        } catch (ConflictException) {
            self::assertSame(0, $this->goals->list(1, [], 0, 50)['total']);
        }
        $events[0]['received_at'] = 15;
        $events[] = ['occurred_at' => 35, 'received_at' => 40] + $events[0];
        $preview = $api->run($body, false)['data'];
        self::assertTrue($preview['passed']);
        self::assertSame('duplicate', $preview['test_visits'][1]['events'][3]['status']);
        $saved = $api->run($body + ['approval' => $preview['approval']], true)['data'];
        self::assertSame(1, $saved['test_visits'][1]['conversions']);
    }

    public function testBrowserExampleAndRetriesUseTheValuesSentByJavaScript(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $body['plan']['steps'][1]['sample'] = ['__proto__' => 'hall'];
        $events = &$body['plan']['journeys'][1]['events'];
        $events[0]['properties'] = ['quantity' => 3];
        $events[] = $events[0];
        $events[3]['properties']['quantity'] = 3.0;
        $draft = $api->run($body, false)['data'];
        self::assertTrue($draft['passed']);
        self::assertSame('duplicate', $draft['test_visits'][1]['events'][3]['status']);
        self::assertStringContainsString('JSON.parse(', $draft['integration']['Visit']['browser']);
        self::assertStringContainsString('same second', $draft['timing_warning']);
        $events[3]['properties']['quantity'] = 4;
        self::assertFalse($api->run($body, false)['data']['passed']);
    }

    public function testBrowserBodyAccountsForNumbersExpandedByStringify(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $sample = [];
        foreach (range(0, 18) as $i) {
            $sample['field' . $i] = str_repeat('&', 255);
        }
        foreach (range(0, 11) as $i) {
            $sample['numericid' . $i] = 1e20;
        }
        $body['plan']['steps'][1]['sample'] = $sample + ['extra' => str_repeat('&', 240)];
        self::assertTrue($api->run($body, false)['data']['passed']);
        $body['plan']['steps'][1]['sample']['extra'] = str_repeat('&', 245);
        $this->expectException(ValidationException::class);
        $api->run($body, false);
    }

    public function testNoApplyOnFailedAssertionsOrInvalidDependencies(): void
    {
        $this->campaign(7);
        $api = new TrackingPlanController(self::$db, 1);
        $body = ['plan' => self::plan()];
        $body['plan']['journeys'][0]['expect'] = 1;
        $preview = $api->run($body, false)['data'];
        self::assertFalse($preview['passed']);
        try {
            $api->run($body + ['approval' => $preview['approval']], true);
            self::fail('applied a failing plan');
        } catch (ConflictException) {
            self::assertSame(0, $this->goals->list(1, [], 0, 50)['total']);
        }
        $body['plan']['steps'][1]['after'] = ['Lead'];
        $this->expectException(ValidationException::class);
        $api->run($body, false);
    }
}
