<?php

declare(strict_types=1);

namespace Tests\AgentGuard;

use PHPUnit\Framework\TestCase;
use Prosper202\AgentGuard\GuardEngine;
use Prosper202\AgentGuard\Policy;
use Prosper202\AgentGuard\RouteTool;

/**
 * The policy an account starts from, how a stored one is filled in, and the
 * tool each API write is checked as.
 */
final class PolicyTest extends TestCase
{
    public function testTheStartingPolicyAsksForWhatAddsSpendAndLetsTheRestRun(): void
    {
        $p = Policy::starting('EUR');
        self::assertSame([], Policy::errors($p));
        self::assertSame(['enforce', 'EUR'], [$p['mode'], $p['currency']]);
        self::assertSame($p, Policy::normalized($p, 'USD'), 'a whole policy is stored as given');
        foreach (Policy::PAUSE_TOOLS as $tool) {
            self::assertSame('pause', $p['tools'][$tool]['kind']);
        }
        $decision = static fn (string $tool, array $args = [], array $extra = []): string =>
            GuardEngine::evaluate(['tools' => $p['tools'] + $extra] + $p, ['tool' => $tool, 'args' => $args], ['budgets' => ['c' => 50.0], 'bids' => ['c' => 2.0]])['decision'];
        foreach (Policy::ENABLE_TOOLS as $tool) {
            self::assertSame('ask', $decision($tool, ['object_id' => 'c']), $tool);
        }
        foreach ([Policy::DELETE_TOOL, Policy::SETUP_TOOL, Policy::TEMPLATE_TOOL, Policy::EVENT_SETTINGS_TOOL, ...Policy::PAUSE_TOOLS] as $tool) {
            self::assertSame('allow', $decision($tool, ['object_id' => 'c']), $tool);
        }
        $elsewhere = ['set_budget' => ['kind' => 'budget', 'action' => 'check', 'campaign_arg' => 'id', 'value_arg' => 'to'], 'set_bid' => ['kind' => 'bid', 'action' => 'check', 'campaign_arg' => 'id', 'value_arg' => 'to']];
        self::assertSame(
            ['ask', 'ask', 'allow', 'allow', 'ask'],
            [
                $decision('set_budget', ['id' => 'c', 'to' => 50.01], $elsewhere),
                $decision('set_bid', ['id' => 'c', 'to' => 2.01], $elsewhere),
                $decision('set_budget', ['id' => 'c', 'to' => 1], $elsewhere),
                $decision('set_bid', ['id' => 'c', 'to' => 1], $elsewhere),
                $decision('a_tool_nobody_listed', ['id' => 'c', 'to' => 1]),
            ],
            'any raise asks, a cut does not, and a tool the policy does not list asks'
        );
    }

    public function testStartingOverIsADryRunWhoseDeletesAsk(): void
    {
        $p = Policy::startingOver('EUR');
        self::assertSame([], Policy::errors($p));
        self::assertSame(['dry_run', 'EUR', 'ask'], [$p['mode'], $p['currency'], $p['tools'][Policy::DELETE_TOOL]['action']]);
        $start = Policy::starting('EUR');
        self::assertSame(['approval' => $start['approval'], 'kill_switch' => $start['kill_switch']], ['approval' => $p['approval'], 'kill_switch' => $p['kill_switch']]);
    }

    public function testAValueIsNeverCoercedAndAnUnknownKeyNeverDropped(): void
    {
        $p = Policy::starting('USD');
        self::assertSame(['policy'], array_keys(Policy::errors([1, 2])));
        self::assertArrayHasKey('policy.steps.cooldown_hours', Policy::errors(['steps' => ['cooldown_hours' => '24']] + $p));
        self::assertArrayHasKey('policy.approval.new_spend', Policy::errors(['approval' => ['new_spend' => 1]] + $p));
        self::assertArrayHasKey('policy.approval.any_increase', Policy::errors(['approval' => ['any_increase' => 'false']] + $p));
        self::assertArrayHasKey('policy.steps.max_budget_cut_pct', Policy::errors(['steps' => ['max_budget_cut_pct' => -20]] + $p));
        self::assertArrayHasKey('policy.steps.max_budget_cut_pct', Policy::errors(['steps' => ['max_budget_cut_pct' => 100]] + $p), 'it could never hold');
        self::assertSame([], Policy::errors(['steps' => ['max_budget_cut_pct' => 99.5]] + $p));
        self::assertArrayHasKey('policy.kill_switch.pause_hours', Policy::errors(['kill_switch' => ['pause_hours' => 2161]] + $p), 'longer than the log is kept');
        self::assertSame([], Policy::errors(['kill_switch' => ['pause_hours' => 2160]] + $p));
        self::assertArrayHasKey('policy.caps.daily_spend', Policy::errors(['caps' => ['daily_spend' => -1]] + $p));
        $steps = ['max_changes_per_24h' => Policy::MAX_CHANGES_PER_24H + 1] + $p['steps'];
        self::assertArrayHasKey('policy.steps.max_changes_per_24h', Policy::errors(['steps' => $steps] + $p), 'more changes than are read to count them');
        self::assertSame([], Policy::errors(['steps' => ['max_changes_per_24h' => Policy::MAX_CHANGES_PER_24H] + $steps] + $p));
        self::assertArrayHasKey('policy.audit.0', Policy::errors(['audit' => ['password']] + $p));
        self::assertArrayHasKey('policy.tools.x.label', Policy::errors(['tools' => ['x' => ['kind' => 'other', 'action' => 'allow', 'label' => 'y']]] + $p));
        self::assertArrayHasKey('policy.tools.x.scale', Policy::errors(['tools' => ['x' => ['kind' => 'budget', 'action' => 'allow', 'scale' => 0]]] + $p));
        self::assertArrayHasKey('policy.mode', Policy::errors(array_diff_key($p, ['mode' => true])));
        self::assertArrayHasKey('policy.limits', Policy::errors(['limits' => []] + $p));
    }

    public function testAPolicyWithoutAGroupIsStoredWithItsStartingValues(): void
    {
        $n = Policy::normalized(['mode' => 'enforce', 'tools' => [], 'steps' => ['cooldown_hours' => 0]], 'GBP');
        self::assertSame(['version' => 1, 'mode' => 'enforce', 'currency' => 'GBP', 'default_action' => 'ask'], array_slice($n, 0, 4));
        self::assertSame(['any_increase' => true, 'budget_increase_over' => 0, 'new_spend' => true], $n['approval'], 'limits saved before every raise asked now ask');
        self::assertSame(72, $n['kill_switch']['pause_hours']);
        self::assertSame(['spend_multiple' => 3, 'baseline_hours' => 24], $n['anomaly'], 'a limit left out is the starting one, never 0 (off)');
        self::assertSame(['max_budget_change_pct' => 20, 'max_bid_change_pct' => 15, 'max_budget_cut_pct' => 0, 'max_changes_per_24h' => 12, 'cooldown_hours' => 0], $n['steps'], 'one given as 0 stays off');
        self::assertSame([], Policy::errors($n));
    }

    public function testABudgetTotalAtTheDailyCapIsAllowed(): void
    {
        $policy = Policy::starting('USD');
        $policy['mode'] = 'enforce';
        $policy['caps']['daily_spend'] = 75.30;
        $policy['approval']['new_spend'] = false;
        $call = ['tool' => 'ad_campaign_activate', 'args' => ['object_id' => 'new']];
        foreach ([[50.199999, 'allow'], [50.20, 'allow'], [50.200001, 'deny']] as [$budget, $decision]) {
            $result = GuardEngine::evaluate($policy, $call, [
                'budgets' => ['running' => 25.10],
                'paused_budgets' => ['new' => $budget],
            ]);
            self::assertSame($decision, $result['decision'], 'New budget: ' . $budget);
        }
    }

    public function testMonthlyCapIncludesEqualityAcrossManyCampaigns(): void
    {
        $policy = Policy::starting('USD');
        $policy['mode'] = 'enforce';
        $policy['caps']['monthly_spend'] = 9_897_680.0;
        $policy['approval']['new_spend'] = false;
        $call = ['tool' => 'ad_campaign_activate', 'args' => ['object_id' => 'new']];
        $state = [
            'now' => strtotime('2026-01-01T12:00:00Z') * 1000,
            'budgets' => array_fill(0, 2000, 159.64),
        ];
        foreach ([[0.0, 'allow'], [0.000001, 'deny']] as [$newBudget, $expected]) {
            $state['paused_budgets'] = ['new' => $newBudget];
            self::assertSame($expected, GuardEngine::evaluate($policy, $call, $state)['decision']);
        }
    }

    public function testEachWriteIsCheckedAsItsTool(): void
    {
        $p = Policy::starting('USD');
        self::assertSame(
            ['tool' => 'ad_campaign_pause', 'args' => ['connection_id' => 4, 'level' => 'campaigns', 'object_id' => 'cmp 1']],
            RouteTool::of('POST', '/ad-connections/4/campaigns/cmp%201/pause', 'ad-connections', $p)
        );
        self::assertSame('ad_group_activate', RouteTool::of('POST', '/ad-connections/4/ad-groups/g/activate', 'ad-connections', $p)['tool']);
        self::assertSame('ad_activate', RouteTool::of('POST', '/ad-connections/4/ads/a/activate', 'ad-connections', $p)['tool']);
        self::assertSame(
            ['tool' => 'ad_campaign_activate', 'args' => ['connection_id' => 12345678901, 'level' => 'campaigns', 'object_id' => 'c']],
            RouteTool::of('POST', '/ad-connections/12345678901/campaigns/c/activate', 'ad-connections', $p),
            'an id of any length the router takes is the ad tool, never setup'
        );
        self::assertSame(Policy::TEMPLATE_TOOL, RouteTool::of('POST', '/ad-connections/4/campaigns/c/template', 'ad-connections', $p)['tool']);
        self::assertSame(Policy::EVENT_SETTINGS_TOOL, RouteTool::of('POST', '/ad-connections/4/ads/a/event-settings', 'ad-connections', $p)['tool']);
        self::assertSame(Policy::SETUP_TOOL, RouteTool::of('PUT', '/ad-connections/4', 'ad-connections', $p)['tool'], 'a write to the connection itself is setup');
        self::assertSame(Policy::SETUP_TOOL, RouteTool::of('GET', '/ad-connections/4/campaigns/c/pause', 'ad-connections', $p)['tool']);
        self::assertSame(Policy::SETUP_TOOL, RouteTool::of('POST', '/ad-connections/0/campaigns/c/pause', 'ad-connections', $p)['tool'], 'no connection 0');

        self::assertSame(['tool' => Policy::DELETE_TOOL, 'args' => ['method' => 'DELETE', 'path' => '/campaigns/9']], RouteTool::of('DELETE', '/campaigns/9', 'campaigns', $p));
        $p['tools']['campaigns.delete'] = ['kind' => 'delete', 'action' => 'deny'];
        $p['tools']['rotators.write'] = ['kind' => 'other', 'action' => 'ask'];
        self::assertSame('campaigns.delete', RouteTool::of('DELETE', '/campaigns/9', 'campaigns', $p)['tool'], 'an area\'s own tool comes first');
        self::assertSame('rotators.write', RouteTool::of('PATCH', '/rotators/2', 'rotators', $p)['tool']);
        self::assertSame(Policy::SETUP_TOOL, RouteTool::of('PATCH', '/campaigns/2', 'campaigns', $p)['tool']);

        unset($p['tools'][Policy::SETUP_TOOL], $p['tools'][Policy::DELETE_TOOL], $p['tools']['campaigns.delete']);
        self::assertSame('campaigns.write', RouteTool::of('POST', '/campaigns', 'campaigns', $p)['tool'], 'unlisted, the area\'s name meets default_action');
        self::assertSame('campaigns.delete', RouteTool::of('DELETE', '/campaigns/9', 'campaigns', $p)['tool']);
    }
}
