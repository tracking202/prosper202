<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\CampaignFigures;
use Api\V3\Support\LtvAccess;
use PHPUnit\Framework\TestCase;
use Prosper202\Report\CampaignDataMask;

/**
 * Every route on the main router has a role decision, made where it can be
 * read: a permission (group middleware, or the handler's first statement), a
 * mask of the campaign figures a role without access_to_campaign_data may not
 * see, or a reason it needs neither, listed here. A route added without one
 * fails, naming it.
 *
 * Before this, reads asked for nothing: a Campaign viewer's key -- a role
 * whose pages hide Setup and print figures as '?' -- listed every campaign
 * with its payout, read every report's income and cost, recorded and deleted
 * conversions, and the older /system routes asked for Admin but not the
 * Settings page's own permission. UpdateRoutesPermissionTest,
 * SetupRoutesPermissionTest, AdministrationRoutesPermissionTest and
 * AppsRoutePermissionTest pin the families in detail; this one makes sure
 * nothing falls between them. SetupPermissionsInstanceTest proves the
 * behaviour over HTTP.
 */
final class RolePermissionTest extends TestCase
{
    use ReadsRouteRegistrations;

    /** Middleware that asks for a role permission (or Admin). */
    private const ROLE_MIDDLEWARE = '/requirePermission|requireAdmin|\$setupSection|\$setupRemove|\$updateSection'
        . '|\$settingsPage|\$integrationsPage|\$shopifyRefundsSeen|\$shopifyRefundsSettled/';

    /** A handler whose first statement asks for one. */
    private const ROLE_FIRST_STATEMENT = '/^\$(manage|view|setup)\(\);|^\$auth->require(Permission|Admin|MayManageUser|MayChangeRoles|MayDeleteUser|SelfOrMayManageUser|SelfOrAdmin|PersonalSettingsOf)\(/';

    /** Routes that pass their answer through $campaignFigures, and the key list they mask. */
    private const MASKED = [
        'GET /campaigns/overview' => '$reportFigures',
        'GET /clicks' => '$recordMoney',
        'GET /clicks/{id}' => '$recordMoney',
        'GET /clicks/{id}/conversions' => '$recordMoney',
        'GET /conversions' => '$recordMoney',
        'GET /conversions/{id}' => '$recordMoney',
        'GET /conversions/match-methods' => '$matchFigures',
        'GET /reports/summary' => '$summaryFigures',
        'GET /reports/breakdown' => '$breakdownFigures',
        'GET /reports/timeseries' => '$reportFigures',
        'GET /reports/daypart' => '$reportFigures',
        'GET /reports/weekpart' => '$reportFigures',
        'GET /reports/groups' => '$reportFigures',
        'GET /reports/late-sales' => '$lateSalesFigures',
        'GET /reports/payout' => '$payoutFigures',
        'GET /rotators/{id}/stats' => '$reportFigures',
        'GET /rotators/{id}/rules/{ruleId}/split-test' => '$splitTestFigures',
        'GET /landing-pages/{id}/split-test' => '$splitTestFigures',
        'GET /rotators/{id}/rules/{ruleId}/price-test' => '$priceTestFigures',
        'GET /landing-pages/{id}/price-test' => '$priceTestFigures',
        'GET /spend-ledger' => '$spendFigures',
        'GET /spend-ledger/conversions' => '$platformConversionFigures',
    ];

    /**
     * Routes that ask for a role permission AND mask the money a role
     * without access_to_campaign_data may not see: the goals, which are
     * Setup's (Setup › Campaigns and Setup › Mobile Apps edit them) and carry
     * payouts and outcome values. They answered every role, unmasked, and
     * let a Campaign viewer create paid goals and re-evaluate them. And a
     * Maxx experiment's split test results, Setup's like the rest of Maxx,
     * masked as the landing pages' split tests are.
     */
    private const GATED_AND_MASKED = [
        'GET /goals' => '$goalFigures',
        'POST /goals' => '$goalFigures',
        'GET /goals/{id}' => '$goalFigures',
        'PUT /goals/{id}' => '$goalFigures',
        'GET /goals/{id}/versions' => '$goalFigures',
        'GET /goals/{id}/versions/{version}' => '$goalFigures',
        'GET /goals/{id}/campaigns' => '$goalFigures',
        'PUT /goals/{id}/campaigns/{campaignId}' => '$goalFigures',
        'GET /goals/{id}/outcomes' => '$outcomeFigures',
        'GET /goals/{id}/reevaluation' => '$outcomeFigures',
        'POST /goals/{id}/reevaluation' => '$outcomeFigures',
        'GET /maxx/experiments/{key}/results' => '$splitTestFigures',
    ];

    /** [path pattern, why no role permission] for the rest. */
    private const NO_ROLE_CHECK = [
        ['#^/audit$#', 'the key\'s own account\'s entries: record ids and field names, no value; another account\'s asks for Admin in the controller'],
        ['#^/events$#', 'goal events, sent by the account\'s own sites; no page'],
        ['#^/staged-changes(/|$)#', 'a proposal; applying runs the target route, its checks included, as the applier'],
        ['#^/capabilities$#', 'what the server offers; no account data'],
        ['#^/agent-guard(/log|/check)?$#', 'the AI agent limits that hold the caller\'s own key, their log and a check against them; changing them asks access_to_personal_settings'],
        ['#^/me$#', 'who the caller is and what it may do; every role may read its own'],
        ['#^/$#', 'the API root'],
        ['#^/extensions/self$#', 'an extension\'s own grant and settings, for its own key alone (ExtensionsController::self()); its key holds no role page'],
        ['#^/reports/test-plan$#', 'a calculator over the figures the request gives; reads no account data but its zone'],
        ['#^/users/roles$#', 'the role catalogue (names), not an account\'s data'],
        ['#^/reports/skills(/|$)#', 'instructions for an AI assistant, written for the settings sent and the account\'s currency; no figure from the account (SkillsController)'],
        ['#^/dashboard/attention(/|$)#', 'Home, which every role opens; it leaves out each signal the role may not see (testTheAttentionListAsksWhatEachSignalsPageAsks)'],
        ['#^/apps/\{id\}/install-token$#', 'tracking plumbing a landing page\'s server fetches (AppsRoutePermissionTest)'],
    ];

    /**
     * What each seeded role may do with a traffic source's custom variables:
     * [read, add and change; remove]. SourceVariablesRolesServedIntegrationTest
     * asks the served page and API for every row.
     */
    public const SOURCE_VARIABLES = [
        1 => ['Super user', true, true],
        2 => ['Admin', true, true],
        3 => ['Campaign manager', true, false],
        4 => ['Campaign optimizer', false, false],
        5 => ['Campaign viewer', false, false],
        6 => ['Publisher', false, false],
    ];

    /** @return list<array<string, mixed>> */
    private function mainRoutes(): array
    {
        $routes = array_values(array_filter(
            $this->registrations(self::indexSource()),
            static fn (array $r): bool => $r['router'] === '$router'
        ));
        self::assertGreaterThan(150, count($routes), 'the scan reads the main router');

        return $routes;
    }

    private static function hasRoleCheck(array $route, string $first): bool
    {
        return preg_match(self::ROLE_MIDDLEWARE, implode(' ', $route['middleware'])) === 1
            || preg_match(self::ROLE_FIRST_STATEMENT, ltrim($first)) === 1;
    }

    /**
     * The Shopify refunds' two middlewares are RefundAccess, the rule the
     * Inbound Log page asks, refusing with a 403 when it says no, and
     * nothing else: ROLE_MIDDLEWARE trusts their names.
     */
    public function testTheShopifyRefundMiddlewaresAskRefundAccess(): void
    {
        $src = self::indexSource();
        $access = preg_quote('\\Prosper202\\PaymentNotification\\Shopify\\RefundAccess::', '/');
        $middlewares = [
            '$shopifyRefundsSeen' => ['maySee', 'SEE_REFUSED'],
            '$shopifyRefundsSettled' => ['maySettle', 'SETTLE_REFUSED'],
        ];
        foreach ($middlewares as $var => [$rule, $refusal]) {
            self::assertSame(1, preg_match_all('/' . preg_quote($var, '/') . '\s*=/', $src), "$var is assigned once");
            self::assertMatchesRegularExpression(
                '/' . preg_quote($var, '/') . ' = static function \(\) use \(\$refundAccess\): void \{\s*'
                    . 'if \(!' . $access . $rule . '\(\$refundAccess\)\) \{\s*'
                    . 'throw new AuthException\(' . $access . $refusal . ', 403\);\s*\}\s*\};/',
                $src,
                "$var refuses with 403 when RefundAccess::$rule() says no, and does nothing else"
            );
        }
        self::assertMatchesRegularExpression(
            '/\$refundAccess = static fn \(string \$permission\): bool'
                . ' => \$auth->hasPermission\(\$db, \$permission\);/',
            $src,
            'RefundAccess is asked about the key\'s own role'
        );
    }

    public function testEveryRouteHasARoleDecision(): void
    {
        $undecided = [];
        $seenMasked = [];
        $seenGatedMasked = [];
        foreach ($this->mainRoutes() as $route) {
            $key = $route['method'] . ' ' . $route['path'];
            if (str_contains($route['path'], '{crud}')) {
                continue; // the CRUD loop, below
            }
            $first = $this->firstStatement($route['handler']);
            if (isset(self::GATED_AND_MASKED[$key])) {
                $seenGatedMasked[] = $key;
                self::assertTrue(self::hasRoleCheck($route, $first), "$key (line {$route['line']}) asks for a role permission");
                self::assertMatchesRegularExpression(
                    '/^\s*\$campaignFigures\(.*,\s*' . preg_quote(self::GATED_AND_MASKED[$key], '/') . '\)\s*;?\s*$/s',
                    str_starts_with(ltrim($route['handler']), 'fn') ? $first : $this->returned($route['handler']),
                    "$key (line {$route['line']}) answers through \$campaignFigures(…, " . self::GATED_AND_MASKED[$key] . ')'
                );
                continue;
            }
            if (isset(self::MASKED[$key])) {
                $seenMasked[] = $key;
                self::assertMatchesRegularExpression(
                    '/^\s*\$campaignFigures\(.*,\s*' . preg_quote(self::MASKED[$key], '/') . '\)\s*;?\s*$/s',
                    str_starts_with(ltrim($route['handler']), 'fn') ? $first : $this->returned($route['handler']),
                    "$key (line {$route['line']}) answers through \$campaignFigures(…, " . self::MASKED[$key] . ')'
                );
                self::assertFalse(self::hasRoleCheck($route, $first), "$key is a page every role opens; it masks rather than refuses");
                continue;
            }
            if (self::hasRoleCheck($route, $first)) {
                continue;
            }
            $reason = null;
            foreach (self::NO_ROLE_CHECK as [$pattern, $why]) {
                if (preg_match($pattern, $route['path']) === 1) {
                    $reason = $why;
                    break;
                }
            }
            if ($reason === null) {
                $undecided[] = "$key (line {$route['line']})";
            }
        }
        self::assertSame([], $undecided, 'routes with no role permission, no mask, and no reason here');
        sort($seenMasked);
        $expected = array_keys(self::MASKED);
        sort($expected);
        self::assertSame($expected, $seenMasked, 'every masked route exists');
        sort($seenGatedMasked);
        $expected = array_keys(self::GATED_AND_MASKED);
        sort($expected);
        self::assertSame($expected, $seenGatedMasked, 'every gated and masked route exists');
    }

    /**
     * GET /dashboard/attention and its dismissals refuse no role: each signal
     * asks what the page that shows it asks (202-account/index.php's notices,
     * GET /reports/waste), and one the caller may not see is left out by name.
     * AttentionIntegrationTest holds what the list does with $refused.
     */
    public function testTheAttentionListAsksWhatEachSignalsPageAsks(): void
    {
        $list = (string) file_get_contents(dirname(__DIR__, 3) . '/202-config/Attention/AttentionList.php');
        $src = (string) preg_replace('/\s+/', '', $list);
        $lacks = static fn (string $p): string => "!\$auth->hasPermission(\$db,'$p')";
        foreach ([
            'if(' . $lacks('access_to_api_integrations') . ')' . '{$refused[AttentionSignals::POSTBACK_TOKEN]=',
            'if(' . $lacks('access_to_setup_section') . '||' . $lacks('access_to_campaign_data')
                . ')' . '{$refused[AttentionSignals::GOOGLE_FEED]=',
            'if(' . $lacks('access_to_campaign_data') . ')' . '{$refused[AttentionSignals::LOSING_CAMPAIGNS]=',
            "}elseif(!\$auth->hasScope('reports:read')){\$refused[AttentionSignals::LOSING_CAMPAIGNS]=",
        ] as $asked) {
            self::assertSame(1, substr_count($src, $asked), $asked);
        }
        self::assertSame(1, substr_count(
            (string) preg_replace('/\s+/', '', self::indexSource()),
            'new\Api\V3\Controllers\AttentionController($db,$actorUserId,'
                . '\Prosper202\Attention\AttentionList::refusedTo($auth,$db))'
        ));
        $home = (string) preg_replace('/\s+/', '', (string) file_get_contents(dirname(__DIR__, 3) . '/202-account/index.php'));
        self::assertMatchesRegularExpression("/p202_postback_auth_home_notice\(\\\$db,[^;]*hasPermission\('access_to_api_integrations'\)/", $home);
        self::assertMatchesRegularExpression(
            "/p202_old_google_feed_notice\(\\\$db,[^;]*hasPermission\('access_to_setup_section'\)&&[^;]*hasPermission\('access_to_campaign_data'\)/",
            $home
        );
        $seen = 0;
        foreach ($this->mainRoutes() as $route) {
            if (str_starts_with($route['path'], '/dashboard/')) {
                $seen++;
                self::assertStringContainsString('$make()->', $route['handler'], "{$route['method']} {$route['path']} asks through \$make");
            }
        }
        self::assertSame(3, $seen);
    }

    /**
     * LTV asks what its pages ask: every read access_to_campaign_data (the
     * customers' revenue, as the reports' money), and so does the incoming
     * data a site or integration sends (revenue, events, subscriptions,
     * next-offer impressions); the CRM
     * writes (customers, companies, products) Setup's permission; the
     * Settings writes (fields, webhooks, integrations, which hold secrets)
     * access_to_api_integrations, as Account › API Integrations does, which
     * the Settings reads (webhooks, deliveries, integrations) ask as well. Each
     * after the key's ltv scope.
     */
    public function testLtvRoutesAskTheirPagesPermissions(): void
    {
        $gate = static fn (string $p): string => "staticfunction()use(\$auth,\$db):void{\$auth->requirePermission(\$db,'$p');}";
        $scope = static fn (string $s): string => "staticfunction()use(\$auth):void{\$auth->requireScope('$s');}";
        $ltv = array_values(array_filter($this->mainRoutes(), static fn (array $r): bool => preg_match('#^/ltv(/|$)#', $r['path']) === 1));
        self::assertGreaterThan(40, count($ltv), 'the LTV routes were read');
        // The parts /capabilities answers from (principal.ltv): a route that
        // asked anything else would be offered or withheld wrongly there.
        $asks = static fn (string $part): array => [
            $scope(LtvAccess::PARTS[$part]['scope']),
            ...array_map($gate, LtvAccess::PARTS[$part]['permissions']),
        ];
        $seen = array_fill_keys(array_keys(LtvAccess::PARTS), 0);
        foreach ($ltv as $route) {
            $key = $route['method'] . ' ' . $route['path'];
            if (in_array($key, ['GET /ltv/offer-pools', 'POST /ltv/offer-pools/preview',
                'POST /ltv/offer-pools/compare',
                'GET /ltv/offer-tests', 'GET /ltv/offer-tests/report', 'POST /ltv/offer-tests/preview'], true)) {
                $kind = 'offer_pools_read';
            } elseif (in_array($key, ['PUT /ltv/offer-pools', 'POST /ltv/offer-tests/publish',
                'POST /ltv/offer-tests/shown', 'POST /ltv/offer-tests/pause'], true)) {
                $kind = 'offer_pools_write';
            } elseif (preg_match('#^GET /ltv/(integrations|webhooks)(/|$)#', $key) === 1) {
                $kind = 'settings_read';
            } elseif ($route['method'] === 'GET' || $key === 'POST /ltv/revenue/reconcile/preview') {
                $kind = 'read';
            } elseif (preg_match('#^/ltv/(fields|webhooks|integrations)(/|$)#', $route['path']) === 1) {
                $kind = 'settings_write';
            } elseif (preg_match('#^/ltv/(revenue|events|subscriptions)(/|$)|^/ltv/customers/\{id\}/next-offer/impression$#', $route['path']) === 1) {
                $kind = 'incoming';
            } else {
                $kind = 'crm_write';
            }
            $seen[$kind]++;
            // Where a write can be staged, a propose-only key passes for that alone.
            $expected = $asks($kind);
            if (in_array($kind, ['crm_write', 'offer_pools_write'], true)) {
                self::assertSame($scope('ltv:write'), $expected[0]);
                $expected[0] = '$requireLtvWrite';
            }
            self::assertSame($expected, $route['middleware'], "$key (line {$route['line']}) asks the $kind permission");
        }
        self::assertStringContainsString(
            "\$auth->requireScope(stagedWriteRequested('POST', \$queryParams) ? 'ltv:stage' : 'ltv:write');",
            (string) file_get_contents(dirname(__DIR__, 3) . '/api/v3/index.php'),
            '$requireLtvWrite asks for ltv:write unless the write is only proposed'
        );
        self::assertGreaterThan(0, min($seen), 'every LtvAccess part has its routes: ' . json_encode($seen));
    }

    /**
     * Every goal route answers behind Setup's permission, as the two pages
     * that edit goals do, and a write to a goal that is not a campaign's
     * (an app's, the account's) asks for manage_attribution_models first,
     * as Setup › Mobile Apps' writes do. What a campaign pays for a goal is
     * set on the campaign's page, so attaching and detaching ask for Setup
     * alone. Counting an account goal on every campaign is a write to the
     * account's goal. The two computations write nothing and echo their own input,
     * so they are gated but not masked.
     */
    public function testGoalsAreSetupsAndAppGoalWritesAskForTheModelsPermission(): void
    {
        $routes = $this->mainRoutes();
        $goals = array_values(array_filter($routes, static fn (array $r): bool => preg_match('#^/goals(/|$)#', $r['path']) === 1));
        self::assertCount(19, $goals, 'the goal routes were read');
        $byOwner = ['POST /goals', 'PUT /goals/{id}', 'DELETE /goals/{id}', 'POST /goals/{id}/reevaluation',
            'PUT /goals/{id}/every-campaign', 'DELETE /goals/{id}/every-campaign'];
        foreach ($goals as $route) {
            $key = $route['method'] . ' ' . $route['path'];
            if (str_starts_with($route['path'], '/goals/plan/')) {
                $check = implode(' ', $route['middleware']);
                foreach (['access_to_setup_section', 'access_to_campaign_data', 'goals:read'] as $grant) {
                    self::assertStringContainsString($grant, $check);
                }
                continue;
            }
            self::assertSame(['$setupSection'], $route['middleware'], "$key (line {$route['line']}) runs Setup's permission, and only it, as middleware");
            $first = $this->firstStatement($route['handler']);
            if (in_array($key, $byOwner, true)) {
                $expected = $key === 'POST /goals'
                    ? "\$appGoalWrite(is_string(\$payload['scope']??null)?\$payload['scope']:null);"
                    : '$appGoalWrite($crud($cls)->scopeOf(PathId::of($ctx)));';
                self::assertSame($expected, $first, "$key (line {$route['line']}) asks the goal's owner's permission before anything");
            } else {
                self::assertStringNotContainsString('$appGoalWrite', $route['handler'], "$key (line {$route['line']})");
            }
        }

        $src = self::indexSource();
        self::assertSame(1, preg_match('/\$appGoalWrite = static function \(\?string \$scope\) use \(\$auth, \$db\): void \{\s*if \(\$scope !== null && \$scope !== \'campaign\'\) \{\s*\$auth->requirePermission\(\$db, \'manage_attribution_models\'\);\s*\}\s*\};/', $src), '$appGoalWrite asks for manage_attribution_models of every owner but a campaign');
        self::assertSame(1, substr_count($src, '$appGoalWrite = '), '$appGoalWrite is bound once');
    }

    /**
     * The CRUD loop registers each resource's reads, writes and delete; a
     * Setup resource's reads and writes ask for access_to_setup_section and
     * its delete for its remove_* permission first. The one resource without
     * a Setup page (forecast events) asks for none.
     */
    public function testTheCrudLoopGatesSetupResourcesReadsIncluded(): void
    {
        $src = self::indexSource();
        $start = strpos($src, 'foreach ($crudMap as $resource => $class) {');
        self::assertNotFalse($start, 'the CRUD loop');
        $loop = substr($src, $start, (int) strpos($src, "\n        }\n", $start) - $start);
        self::assertSame(3, substr_count($loop, '$router->group("/$resource"'), 'reads, writes, delete');
        self::assertSame(2, substr_count($loop, '}, isset($setupRemove[$resource]) ? [$setupSection] : []);'), 'reads and writes ask for Setup');
        self::assertSame(1, substr_count($loop, '}, isset($setupRemove[$resource]) ? [$setupRemove[$resource], $setupSection] : []);'), 'the delete asks for remove_* first');
        $readsAt = strpos($loop, "\$r->get('',");
        $firstGate = strpos($loop, '? [$setupSection] : []);');
        self::assertNotFalse($readsAt);
        self::assertLessThan($firstGate, $readsAt, 'the reads are in the first gated group');

        preg_match('/\$crudMap = \[(.*?)\];/s', $src, $map);
        preg_match_all("/'([a-z\-]+)'\s*=>/", $map[1] ?? '', $crud);
        preg_match('/\$setupRemove = \[(.*?)\n        \];/s', $src, $remove);
        preg_match_all("/'([a-z\-]+)'\s*=>/", $remove[1] ?? '', $setup);
        self::assertSame(['forecast-events'], array_values(array_diff($crud[1], $setup[1])), 'only forecast events (no page) go ungated');
    }

    /** The routes' permissions and the seeded roles' give the table above, a row for every role. */
    public function testEveryRoleHasARowForASourcesVariables(): void
    {
        $seeder = (string) file_get_contents(dirname(__DIR__, 3) . '/202-config/Database/DataSeeder.php');
        $from = (int) strpos($seeder, 'function seedRoles()');
        $list = substr($seeder, $from, (int) strpos($seeder, ';', $from) - $from);
        self::assertGreaterThan(0, preg_match_all("/\((\d+), '([^']+)'\)/", $list, $roles, PREG_SET_ORDER), 'the seeded roles were read');
        preg_match_all("/\((\d+), '([a-z_]+)'\)/", $seeder, $permissions);
        $ids = array_combine($permissions[2], $permissions[1]);
        $holds = static fn (string $role, string $permission): bool => str_contains($seeder, "($role, {$ids[$permission]})");

        $asks = [];
        foreach ($this->mainRoutes() as $route) {
            if (str_starts_with($route['path'], '/ppc-networks/{id}/variables')) {
                $asks[$route['method']] = $route['middleware'];
            }
        }
        $section = ['$setupSection'];
        ksort($asks);
        self::assertSame(['DELETE' => ["\$setupRemove['ppc-networks']", '$setupSection'], 'GET' => $section, 'POST' => $section, 'PUT' => $section], $asks);

        $table = [];
        foreach ($roles as [, $id, $name]) {
            $setup = $holds($id, 'access_to_setup_section');
            $table[(int) $id] = [$name, $setup, $setup && $holds($id, 'remove_traffic_source')];
        }
        self::assertSame($table, self::SOURCE_VARIABLES);
    }

    /** The permissions this change added, pinned to the routes that answer. */
    public function testThePagesPermissionsOnReadsConversionsAndSystem(): void
    {
        $routes = $this->mainRoutes();
        $main = $this->router($routes, '$router');
        $expect = [
            ['GET', '/rotators', ['$setupSection']],
            ['GET', '/rotators/5', ['$setupSection']],
            ['GET', '/rotators/5/rules', ['$setupSection']],
            ['GET', '/trackers/5/url', ['$setupSection']],
            ['POST', '/conversions', ['$updateSection']],
            ['DELETE', '/conversions/5', ["staticfunction()use(\$auth,\$db):void{\$auth->requirePermission(\$db,'delete_individual_subids');}", '$updateSection']],
        ];
        foreach (['version', 'db-stats', 'partitions', 'cron', 'errors', 'dataengine', 'metrics'] as $page) {
            $expect[] = ['GET', "/system/$page", ['$auth->requireAdmin(...)', '$settingsPage']];
        }
        foreach ($expect as [$method, $path, $middleware]) {
            $match = $main->match($method, $path);
            self::assertNotNull($match, "$method $path is served");
            $route = $routes[($match['handler'])()];
            self::assertSame($middleware, $route['middleware'], "$method $path (line {$route['line']})");
        }
    }

    /**
     * A test's own plan is its traffic put through settings the caller
     * chooses (the lift, the window, the filters), so a masked plan would
     * still give the traffic back: both routes ask for campaign data, as the
     * Test Planner page does, and answer unmasked.
     */
    public function testATestsOwnPlanAsksForCampaignData(): void
    {
        $seen = 0;
        foreach ($this->mainRoutes() as $route) {
            if (!in_array($route['path'], ['/landing-pages/{id}/test-plan', '/rotators/{id}/rules/{ruleId}/test-plan'], true)) {
                continue;
            }
            $seen++;
            self::assertSame(
                "\$auth->requirePermission(\$db,'access_to_campaign_data');",
                ltrim($this->firstStatement($route['handler'])),
                "{$route['path']} (line {$route['line']}) asks for campaign data first"
            );
            self::assertStringNotContainsString('$campaignFigures', $route['handler'], "{$route['path']} is refused, not masked");
        }
        self::assertSame(2, $seen, 'both test-plan routes are read');
    }

    /** The mask hides what the pages hide: CampaignDataMask's metrics, as the reports name them. */
    public function testTheMaskHidesThePagesFiguresAndKeepsTheRatios(): void
    {
        $asNamed = ['clicks' => 'total_clicks', 'click_out' => 'total_click_throughs', 'leads' => 'total_leads',
            'income' => 'total_income', 'cost' => 'total_cost', 'net' => 'total_net'];
        self::assertSame(array_keys($asNamed), CampaignDataMask::METRICS);
        self::assertSame(array_values($asNamed), CampaignFigures::REPORT);
        self::assertSame('access_to_campaign_data', CampaignFigures::permission());

        $report = ['data' => [['id' => 3, 'name' => 'A', 'total_clicks' => 4, 'total_income' => 8.6, 'epc' => 2.15,
            'children' => [['total_cost' => 1.5, 'roi' => 10.0]]]], 'totals' => ['total_net' => 7.1, 'cpa' => 0.5]];
        $masked = CampaignFigures::mask($report, CampaignFigures::REPORT);
        self::assertTrue($masked['masked']);
        self::assertSame([null, null, 2.15], [$masked['data'][0]['total_clicks'], $masked['data'][0]['total_income'], $masked['data'][0]['epc']]);
        self::assertSame([null, 10.0], [$masked['data'][0]['children'][0]['total_cost'], $masked['data'][0]['children'][0]['roi']]);
        self::assertSame([null, 0.5], [$masked['totals']['total_net'], $masked['totals']['cpa']]);
        self::assertSame(['id' => 3, 'name' => 'A'], array_intersect_key($masked['data'][0], ['id' => 1, 'name' => 1]));

        $click = CampaignFigures::mask(['data' => ['click_id' => 9, 'click_cpc' => '0.5', 'click_payout' => '2', 'click_lead' => 1]], CampaignFigures::RECORD);
        self::assertSame(['click_id' => 9, 'click_cpc' => null, 'click_payout' => null, 'click_lead' => 1], $click['data']);
    }

    /**
     * A goal's mask hides its money and keeps its definition's conditions:
     * `value` is a predicate's compared value inside a definition, so the
     * definition-carrying answers mask `payout` and `amount` only, and the
     * outcome answers (which carry no definition) mask `value` as well.
     */
    public function testTheGoalMasksHideMoneyAndKeepConditions(): void
    {
        $goal = ['data' => [
            'goal_id' => 2,
            'definition' => ['trigger' => ['event' => 'purchase', 'where' => [['prop' => 'plan', 'op' => 'eq', 'value' => 'pro']]],
                'value' => ['type' => 'fixed', 'amount' => '3.25']],
            'campaigns' => [['campaign_id' => 3, 'payout' => '2.00000', 'payout_mode' => 'replace']],
        ]];
        $masked = CampaignFigures::mask($goal, CampaignFigures::GOAL);
        self::assertTrue($masked['masked']);
        self::assertNull($masked['data']['definition']['value']['amount'], "the goal's fixed value");
        self::assertSame('fixed', $masked['data']['definition']['value']['type']);
        self::assertSame('pro', $masked['data']['definition']['trigger']['where'][0]['value'], "a condition's value is not money");
        self::assertNull($masked['data']['campaigns'][0]['payout'], "a campaign's payout for it");
        self::assertSame('replace', $masked['data']['campaigns'][0]['payout_mode']);

        $outcomes = CampaignFigures::mask(['data' => [['outcome_id' => 1, 'value' => '4.99', 'value_source' => 'event']]], CampaignFigures::GOAL_OUTCOME);
        self::assertSame([null, 'event'], [$outcomes['data'][0]['value'], $outcomes['data'][0]['value_source']]);
    }

    /** The expression a closure handler returns (its body's last return). */
    private function returned(string $handler): string
    {
        // The scan's handler text has its whitespace removed: `return$x`.
        $at = strrpos($handler, 'return');
        self::assertNotFalse($at, 'the handler returns');
        $end = strrpos($handler, ';');
        self::assertNotFalse($end);

        return substr($handler, $at + 6, $end - $at - 6);
    }
}
