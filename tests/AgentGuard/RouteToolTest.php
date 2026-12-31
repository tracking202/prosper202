<?php

declare(strict_types=1);

namespace Tests\AgentGuard;

use PHPUnit\Framework\TestCase;
use Prosper202\AgentGuard\Policy;
use Prosper202\AgentGuard\RouteTool;

/**
 * The tool a write is named by does not hang on how its method is spelled:
 * Apache hands PHP the method as the client sent it.
 */
final class RouteToolTest extends TestCase
{
    public function testAMethodInAnyCaseNamesTheSameTool(): void
    {
        $policy = Policy::starting('USD');
        foreach (['DELETE', 'delete', 'Delete'] as $method) {
            self::assertSame(Policy::DELETE_TOOL, RouteTool::of($method, '/ppc-networks/3', 'ppc-networks', $policy)['tool'], $method);
        }
        foreach (['POST', 'post'] as $method) {
            $named = RouteTool::of($method, '/ad-connections/1/campaigns/cmp_1/activate', 'ad-connections', $policy);
            self::assertSame(['ad_campaign_activate', 'cmp_1'], [$named['tool'], $named['args']['object_id'] ?? null], $method);
        }
        self::assertSame(Policy::SETUP_TOOL, RouteTool::of('put', '/ppc-networks/3', 'ppc-networks', $policy)['tool']);
    }

    /** A check names a tool and no route: for a name only one kind of route carries, it is judged as that route's write is. */
    public function testAToolOnlyTheseRoutesCarryIsJudgedAsItsRouteIs(): void
    {
        $policy = Policy::starting('USD');
        $named = [];
        foreach (['campaigns', 'ad-groups', 'ads'] as $level) {
            foreach (['pause', 'activate', 'template', 'event-settings'] as $action) {
                $path = "/ad-connections/7/$level/x_1/$action";
                $tool = RouteTool::of('POST', $path, 'ad-connections', $policy)['tool'];
                self::assertSame(RouteTool::pauses('POST', $path), RouteTool::namedToolPauses($tool), $tool);
                $named[$tool] = true;
            }
        }
        $bids = '/destinations/3/google-ads/geo-bids';
        $tool = RouteTool::of('POST', $bids, 'destinations', $policy)['tool'];
        self::assertSame([RouteTool::GOOGLE_ADS_GEO_BIDS, false, false], [$tool, RouteTool::pauses('POST', $bids), RouteTool::namedToolPauses($tool)]);
        self::assertEqualsCanonicalizing([...Policy::PAUSE_TOOLS, ...Policy::ENABLE_TOOLS, Policy::TEMPLATE_TOOL, Policy::EVENT_SETTINGS_TOOL], array_keys($named));

        // A name an area's writes share, or one of a tool elsewhere, does not say what its call does.
        foreach (['maxx.write', 'ltv.write', Policy::SETUP_TOOL, Policy::DELETE_TOOL, 'google_ads.search', 'pause'] as $other) {
            self::assertNull(RouteTool::namedToolPauses($other), $other);
        }
    }

    public function testAnIdOfAnyLengthNamesTheAdObject(): void
    {
        $named = RouteTool::of('POST', '/ad-connections/12345678901/campaigns/c/activate', 'ad-connections', Policy::starting('USD'));
        self::assertSame(['ad_campaign_activate', 12345678901], [$named['tool'], $named['args']['connection_id']]);
    }

    public function testAnAdGroupTargetIsCheckedAsAnExactBid(): void
    {
        $policy = Policy::starting('USD');
        $path = '/ad-connections/4/ad-groups/adgrp_7/target';
        $call = RouteTool::of('POST', $path, 'ad-connections', $policy, ['target' => '42.500001']);
        self::assertSame(Policy::AD_GROUP_TARGET_TOOL, $call['tool']);
        self::assertSame(['connection_id' => 4, 'level' => 'ad-groups', 'object_id' => 'adgrp_7', 'target_micros' => 42500001], $call['args']);
        self::assertSame('bid', $policy['tools'][$call['tool']]['kind']);

        $unreadable = RouteTool::of('POST', $path, 'ad-connections', $policy, ['target' => 42]);
        self::assertSame(Policy::AD_GROUP_TARGET_TOOL, $unreadable['tool']);
        self::assertArrayNotHasKey('target_micros', $unreadable['args']);
    }

    public function testOnlyActiveAdGroupCreationRunsThroughTheActivationPolicy(): void
    {
        $policy = Policy::starting('USD');
        $path = '/ad-connections/4/campaigns/cmpn_7/ad-groups';
        foreach ([[], ['status' => 'paused']] as $body) {
            self::assertSame(Policy::SETUP_TOOL, RouteTool::of('POST', $path, 'ad-connections', $policy, $body)['tool']);
        }
        $active = RouteTool::of('POST', $path, 'ad-connections', $policy, ['status' => 'active']);
        self::assertSame('ad_group_activate', $active['tool']);
        self::assertSame(['connection_id' => 4, 'level' => 'campaigns', 'object_id' => 'cmpn_7'], $active['args']);
        self::assertTrue(RouteTool::isActiveAdGroupCreate($active));
        $approved = RouteTool::of('POST', $path, 'ad-connections', $policy, ['status' => 'paused'], ['create' => ['status' => 'active']]);
        self::assertSame($active, $approved);
        $paused = RouteTool::of('POST', $path, 'ad-connections', $policy, ['status' => 'active'], ['create' => ['status' => 'paused']]);
        self::assertSame(Policy::SETUP_TOOL, $paused['tool']);
        foreach ([[['status' => 'Active'], null], [['status' => true], null], [[], ['create' => []]], [[], []]] as [$body, $preview]) {
            self::assertSame($active, RouteTool::of('POST', $path, 'ad-connections', $policy, $body, $preview), json_encode([$body, $preview]));
        }
    }

    public function testANewAdGroupsTargetIsReadAsABidChangeFromTheOneItCopies(): void
    {
        $policy = Policy::starting('USD');
        $path = '/ad-connections/4/campaigns/cmpn_7/ad-groups';
        $body = ['like_ad_group' => 'adgrp_7', 'target' => '42.500001'];
        $bid = static fn (?int $micros, string $like = 'adgrp_7'): array => ['tool' => Policy::AD_GROUP_TARGET_TOOL, 'args' => [
            'connection_id' => 4, 'level' => 'ad-groups', 'object_id' => $like, 'target_micros' => $micros,
        ]];
        foreach (['active' => 'ad_group_activate', 'paused' => Policy::SETUP_TOOL] as $status => $tool) {
            $call = RouteTool::of('POST', $path, 'ad-connections', $policy, $body + ['status' => $status]);
            self::assertSame($tool, $call['tool']);
            self::assertSame(['adgrp_7', 42500001], [$call['args']['like_ad_group'], $call['args']['target_micros']]);
            self::assertSame($bid(42500001), RouteTool::newGroupTarget($call), $status);
        }
        $area = ['tools' => ['ad-connections.write' => ['kind' => 'other', 'action' => 'allow']]] + $policy;
        self::assertSame($bid(42500001), RouteTool::newGroupTarget(RouteTool::of('POST', $path, 'ad-connections', $area, $body)));

        $saved = ['create' => ['status' => 'active', 'bidding_config' => ['target_micros' => 30_000_000]]];
        self::assertSame($bid(30_000_000), RouteTool::newGroupTarget(RouteTool::of('POST', $path, 'ad-connections', $policy, $body, $saved)), 'a proposal is applied at its saved amount');
        foreach ([42, '0', 'abc', ''] as $unreadable) {
            self::assertSame($bid(null), RouteTool::newGroupTarget(RouteTool::of('POST', $path, 'ad-connections', $policy, ['target' => $unreadable] + $body)));
        }
        self::assertSame($bid(42500001, ''), RouteTool::newGroupTarget(RouteTool::of('POST', $path, 'ad-connections', $policy, ['like_ad_group' => 7] + $body)));

        $plain = RouteTool::of('POST', $path, 'ad-connections', $policy, ['like_ad_group' => 'adgrp_7', 'status' => 'active']);
        self::assertSame('adgrp_7', $plain['args']['like_ad_group'], 'the log names what was copied');
        self::assertNull(RouteTool::newGroupTarget($plain), 'a copied bid is no change');
        // The gate names another ad group the bid is judged from, and a bid may have no Target CPA to compare.
        foreach ([$plain, ['tool' => 'ad_group_activate', 'args' => ['connection_id' => 4, 'level' => 'ad-groups', 'object_id' => 'adgrp_7']]] as $call) {
            $call['args']['bid_from'] = 'adgrp_5';
            self::assertSame($bid(0, 'adgrp_5'), RouteTool::newGroupTarget($call));
            $call['args']['target_micros'] = 30_000_000;
            self::assertSame($bid(30_000_000, 'adgrp_5'), RouteTool::newGroupTarget($call));
        }
        self::assertSame([4, null, null], [RouteTool::adGroupCreateConnection('post', $path), RouteTool::adGroupCreateConnection('GET', $path),
            RouteTool::adGroupCreateConnection('POST', '/ad-connections/4/ad-groups/adgrp_7/target')]);
        self::assertNull(RouteTool::newGroupTarget(['tool' => 'google_ads.new_group', 'args' => ['like_ad_group' => 'adgrp_7', 'target_micros' => 1]]), 'a tool run elsewhere has its own rule');
    }

    public function testAWriteThatRemovesIsCheckedAsADeleteHoweverItIsSent(): void
    {
        $policy = Policy::starting('USD');
        $removing = [
            ['POST', '/conversions/subids/delete'], ['POST', '/conversions/subids/reset'], ['POST', '/conversions/uploads/4/undo'],
            ['POST', '/ltv/customers/9/merge'], ['POST', '/ltv/companies/9/merge'], ['POST', '/maxx/sites/p202_abc/revoke'],
            ['POST', '/maxx/experiments/exp_abc/archive'], ['POST', '/system/retention/delete-before'], ['PUT', '/system/retention'],
            ['PUT', '/rotators/3/rules'], ['patch', '/rotators/3/rules'],
        ];
        foreach ($removing as [$method, $path]) {
            self::assertSame(Policy::DELETE_TOOL, RouteTool::of($method, $path, 'x', $policy)['tool'], $method . ' ' . $path);
        }
        self::assertSame(Policy::SETUP_TOOL, RouteTool::of('POST', '/sync/jobs', 'sync', $policy, ['prune' => false])['tool']);
        self::assertSame(Policy::SETUP_TOOL, RouteTool::of('POST', '/sync/jobs', 'sync', $policy, [])['tool']);
        foreach ([true, 'true', 1, '1', 'yes'] as $prune) {
            self::assertSame(Policy::DELETE_TOOL, RouteTool::of('POST', '/sync/jobs', 'sync', $policy, ['prune' => $prune])['tool'], var_export($prune, true));
            self::assertSame(Policy::DELETE_TOOL, RouteTool::of('POST', '/sync/re-sync', 'sync', $policy, ['prune' => $prune])['tool']);
        }
        self::assertSame(Policy::SETUP_TOOL, RouteTool::of('POST', '/rotators/3/rules', 'rotators', $policy)['tool'], 'adding a rule removes nothing');
    }

    /**
     * With the kill switch on an agent may only pause: every route the API
     * registers that pauses is let through as one, by its path.
     */
    public function testEveryPausingRouteIsReadAsAPause(): void
    {
        // The end of each registered path (the previewing and staging routers register the same ones without their id).
        $full = [
            '/campaigns/{objectId}/pause' => ['/ad-connections/7/campaigns/c1/pause'],
            '/ad-groups/{objectId}/pause' => ['/ad-connections/7/ad-groups/g1/pause'],
            '/ads/{objectId}/pause' => ['/ad-connections/7/ads/a1/pause'],
            '/experiments/{key}/pause' => ['/maxx/experiments/exp_1/pause'],
            '/offer-tests/pause' => ['/ltv/offer-tests/pause'],
        ];
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/api/v3/index.php');
        preg_match_all("#->post\\('(?:/\\{id\\})?([^']*/pause)'#", $src, $m);
        self::assertEqualsCanonicalizing(array_keys($full), array_values(array_unique($m[1])));
        foreach ($full as [$path]) {
            self::assertTrue(RouteTool::pauses('POST', $path), $path);
        }
        self::assertTrue(RouteTool::pauses('post', '/maxx/experiments/exp_1/pause'));
        foreach ([['PUT', '/maxx/experiments/exp_1/pause'], ['POST', '/maxx/experiments/exp_1/publish'], ['POST', '/ltv/offer-tests/publish'], ['POST', '/ltv/offer-tests/pause/x'], ['POST', "/ltv/offer-tests/pause\n"]] as [$method, $path]) {
            self::assertFalse(RouteTool::pauses($method, $path), $method . ' ' . $path);
        }
    }

    /**
     * Every route the API registers with a name that removes, sent as
     * anything but DELETE, is in RouteTool::REMOVING or listed here with why.
     */
    public function testEveryRemovingRouteIsListed(): void
    {
        $notRemoving = [
            'post /reset' => 'resets the AI agent limits\' kill switch, which held keys cannot reach',
            'post /{id}/rules' => 'adds one rotator rule',
            'put /{id}/rules/{ruleId}' => 'changes one rotator rule',
            'post /rotators/{id}/rules/{ruleId}/split-test/winner' => 'sets a rule\'s weights; every destination stays',
            'post /{id}/rules/{ruleId}/split-test/winner' => 'the same route, in its group',
        ];
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/api/v3/index.php');
        preg_match_all("#->(post|put|patch)\\('([^']*(?:delete|undo|revoke|archive|merge|reset|purge|prune|retention|rules|remove|clear|wipe)[^']*)'#", $src, $m, PREG_SET_ORDER);
        self::assertGreaterThan(10, count($m));
        $patterns = array_merge(...array_values(RouteTool::REMOVING));
        foreach ($m as [, $method, $path]) {
            if (isset($notRemoving[$method . ' ' . $path])) {
                continue;
            }
            $concrete = (string) preg_replace('/\{[^}]+\}/', 'x1', $path);
            $found = false;
            // A route is registered inside its group, so its path is the end of the full one.
            foreach (RouteTool::REMOVING[strtoupper($method)] ?? [] as $pattern) {
                $literal = str_replace('[^/]+', 'x1', substr($pattern, 2, -3));
                if (str_ends_with($literal, $concrete) && preg_match($pattern, $literal) === 1) {
                    $found = true;
                }
            }
            self::assertTrue($found, strtoupper($method) . ' ' . $path . ' removes by its name: list it in RouteTool::REMOVING, or here with why it does not');
        }
        self::assertNotEmpty($patterns);
    }
}
