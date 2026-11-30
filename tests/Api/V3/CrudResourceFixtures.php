<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controller;
use Api\V3\Controllers\AffNetworksController;
use Api\V3\Controllers\AppRegistrationsController;
use Api\V3\Controllers\CampaignsController;
use Api\V3\Controllers\ForecastEventsController;
use Api\V3\Controllers\LandingPagesController;
use Api\V3\Controllers\PpcAccountsController;
use Api\V3\Controllers\PpcNetworksController;
use Api\V3\Controllers\TextAdsController;
use Api\V3\Controllers\TrackersController;
use Api\V3\RequestContext;
use Prosper202\Database\SchemaInstaller;

/**
 * The CRUD resources on a scratch database (P202_TEST_DB_*), each with the
 * smallest body its create accepts, for tests that hold a rule to every one
 * of them. A test class names its own USER and clears that account's rows.
 */
trait CrudResourceFixtures
{
    private static ?\mysqli $db = null;

    private const CRUD_TABLES = [
        '202_trackers', '202_text_ads', '202_landing_pages', '202_aff_campaigns', '202_aff_networks',
        '202_ppc_accounts', '202_ppc_networks', '202_forecast_events', '202_app_registrations',
    ];

    private static function connectCrudDatabase(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        // The API's own error mode: index.php leaves PHP's default ERROR|STRICT.
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        try {
            $db = mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        $db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        self::$db = $db;
    }

    private static function clearCrudRows(): void
    {
        RequestContext::reset();
        foreach (self::CRUD_TABLES as $table) {
            self::$db->query("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    /**
     * Each resource's controller and the smallest body it creates a record
     * from, the records those bodies link to made first.
     *
     * @return array<class-string<Controller>, array{Controller, array<string, mixed>}>
     */
    private static function crudResources(): array
    {
        $new = static fn (string $class): Controller => new $class(self::$db, self::USER);
        $id = static fn (string $class, array $body, string $key): int => (int) $new($class)->create($body)['data'][$key];
        $category = $id(AffNetworksController::class, ['aff_network_name' => 'fixture category'], 'aff_network_id');
        $campaignBody = [
            'aff_campaign_name' => 'fixture offer', 'aff_campaign_url' => 'https://offer.example/',
            'aff_campaign_payout' => 1, 'aff_network_id' => $category,
        ];
        $campaign = $id(CampaignsController::class, $campaignBody, 'aff_campaign_id');
        $source = $id(PpcNetworksController::class, ['ppc_network_name' => 'fixture source'], 'ppc_network_id');

        $bodies = [
            AffNetworksController::class => ['aff_network_name' => 'category'],
            CampaignsController::class => $campaignBody,
            ForecastEventsController::class => ['event_name' => 'event', 'event_date' => '2026-01-01'],
            LandingPagesController::class => [
                'landing_page_url' => 'https://lp.example/', 'aff_campaign_id' => $campaign, 'landing_page_nickname' => 'page',
            ],
            PpcAccountsController::class => ['ppc_account_name' => 'account', 'ppc_network_id' => $source],
            PpcNetworksController::class => ['ppc_network_name' => 'source'],
            TextAdsController::class => [
                'text_ad_name' => 'ad', 'text_ad_headline' => 'headline', 'text_ad_description' => 'description',
                'text_ad_display_url' => 'offer.example',
            ],
            TrackersController::class => ['aff_campaign_id' => $campaign],
            AppRegistrationsController::class => ['platform' => 'android', 'app_key' => 'com.example.fixture' . self::USER, 'app_name' => 'app'],
        ];
        $out = [];
        foreach ($bodies as $class => $body) {
            $out[$class] = [$new($class), $body];
        }

        return $out;
    }

    /** @return mixed */
    private static function ask(Controller $controller, string $method, mixed ...$arguments)
    {
        return (new \ReflectionMethod($controller, $method))->invoke($controller, ...$arguments);
    }
}
