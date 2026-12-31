<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;

/**
 * POST /reports/fatigue/learn rewrites what the fatigue report reads with
 * (its bar, prior and ranges), so it asks for the permission the routes
 * that rewrite the reports' figures ask for (POST /spend-ledger, POST
 * /clicks/cpc: $updateSection, which asks access_to_update_section) before
 * anything else, and campaign data, which it reads to learn, after it
 * (CLAUDE.md #5).
 * A role with campaign data alone (the Campaign optimizer) is refused.
 * Read from the route that answers, as UpdateRoutesPermissionTest reads its
 * routes (ReadsRouteRegistrations).
 */
final class FatigueLearnRoutePermissionTest extends TestCase
{
    use ReadsRouteRegistrations;

    public function testTheLearningAsksForTheUpdateSectionFirstThenCampaignData(): void
    {
        $registrations = $this->registrations(self::indexSource());
        $main = $this->router($registrations, '$router');
        $match = $main->match('POST', '/reports/fatigue/learn');
        self::assertNotNull($match, 'POST /reports/fatigue/learn is served');
        $route = $registrations[($match['handler'])()];
        $first = "\$auth->requirePermission(\$db,'access_to_update_section');";
        self::assertSame($first, $this->firstStatement($route['handler']), "line {$route['line']}: the write permission is asked first");
        $body = substr($route['handler'], strpos($route['handler'], $first) + strlen($first));
        self::assertStringStartsWith("\$auth->requirePermission(\$db,'access_to_campaign_data');return", $body, "line {$route['line']}: then campaign data, then the learning");
        self::assertStringContainsString('FatigueController::class)->learn($payload)', $body);

        // The same gate as the routes that rewrite the reports' figures.
        foreach (['/spend-ledger', '/clicks/cpc'] as $path) {
            $write = $registrations[($main->match('POST', $path)['handler'])()];
            self::assertSame(['$updateSection'], $write['middleware'], "POST $path");
        }
        self::assertSame(1, preg_match_all('/\\$updateSection\s*=/', self::indexSource()), '$updateSection is assigned once');
        self::assertMatchesRegularExpression(
            '/\\$updateSection = static function \\(\\) use \\(\\$auth, \\$db\\): void \\{\\s*'
                . '\\$auth->requirePermission\\(\\$db, \'access_to_update_section\'\\);\\s*\\};/',
            self::indexSource(),
            '$updateSection asks access_to_update_section and nothing else'
        );
    }

    public function testACheckAfterTheWorkIsNotTheFirstStatement(): void
    {
        $src = <<<'PHP'
<?php
$router = new Router();
$router->group('/reports', function (Router $r) use ($crud) {
    $r->post('/fatigue/learn', function () use ($crud, $payload, $auth, $db) {
        $auth->requirePermission($db, 'access_to_campaign_data');
        $auth->requirePermission($db, 'access_to_update_section');
        return $crud(\Api\V3\Controllers\FatigueController::class)->learn($payload);
    });
});
PHP;
        $registrations = $this->registrations($src);
        $route = $registrations[($this->router($registrations, '$router')->match('POST', '/reports/fatigue/learn')['handler'])()];
        self::assertNotSame("\$auth->requirePermission(\$db,'access_to_update_section');", $this->firstStatement($route['handler']));
    }

    public function testTheCampaignOptimizerRoleHasCampaignDataButNotTheUpdateSection(): void
    {
        // The installer's mapping: role 4 (Campaign optimizer) is given permission 12 (access_to_campaign_data)
        // and not 15 (access_to_update_section), so it reads the report and is refused the learning.
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/202-config/Database/DataSeeder.php');
        self::assertSame(1, preg_match("/\\(4, 'Campaign optimizer'\\)/", $src));
        self::assertSame(1, preg_match("/\\(12, 'access_to_campaign_data'\\)/", $src));
        self::assertSame(1, preg_match("/\\(15, 'access_to_update_section'\\)/", $src));
        self::assertSame(1, preg_match('/function seedRolePermissions\\(\\): void\\s*\\{.*?VALUES(.*?)";/s', $src, $m));
        preg_match_all('/\\((\\d+), (\\d+)\\)/', $m[1], $pairs, PREG_SET_ORDER);
        $optimizer = array_map(static fn (array $p): int => (int) $p[2], array_filter($pairs, static fn (array $p): bool => $p[1] === '4'));
        self::assertContains(12, $optimizer);
        self::assertNotContains(15, $optimizer);
    }
}
