<?php

declare(strict_types=1);

/**
 * The executed counterexamples of API-13 and API-16
 * (documentation/invariants/api.md):
 *
 *  - API-13: a money field accepts a value finer than its column keeps and
 *    answers 201 with another number;
 *  - API-16: a record a GET answers is not the record docs/openapi.yaml
 *    describes for that GET: a type, a null the schema does not allow, a
 *    field one side has and the other does not.
 *
 *   P202_TEST_DB_HOST=127.0.0.1 P202_TEST_DB_PORT=3306 P202_TEST_DB_USER=… \
 *   P202_TEST_DB_PASS=… P202_TEST_DB_NAME=<scratch> php tests/proofs/api/record_contract_drift.php
 *
 * Exits 1 while either list is non-empty. CI does not run it. Writes user
 * 7106's rows in the scratch database and removes them.
 */

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

use Api\V3\Controllers as C;
use Tests\Support\OpenApiBlocks;

const USER = 7106;
$db = proofDatabase();
proofStateDir();
$tables = ['202_trackers', '202_text_ads', '202_landing_pages', '202_aff_campaigns', '202_aff_networks',
    '202_ppc_accounts', '202_ppc_networks', '202_forecast_events', '202_app_registrations'];
$clear = static function () use ($db, $tables): void {
    foreach ($tables as $table) {
        $db->query("DELETE FROM $table WHERE user_id = " . USER);
    }
};
$clear();
$new = static fn (string $class): Api\V3\Controller => new $class($db, USER);

$category = $new(C\AffNetworksController::class)->create(['aff_network_name' => 'category'])['data'];
$campaignBody = ['aff_campaign_name' => 'offer', 'aff_campaign_url' => 'https://offer.example/', 'aff_campaign_payout' => 1,
    'aff_network_id' => $category['aff_network_id']];
$campaign = $new(C\CampaignsController::class)->create($campaignBody)['data'];
$source = $new(C\PpcNetworksController::class)->create(['ppc_network_name' => 'source'])['data'];

echo "API-13: a payout finer than DECIMAL(8,2)\n";
$rounded = 0;
foreach ([0.004, 0.005, 1.005, 2.675, 19.999] as $sent) {
    $answered = $new(C\CampaignsController::class)->create(['aff_campaign_payout' => $sent] + $campaignBody)['data']['aff_campaign_payout'];
    echo "  sent $sent, answered 201 with " . json_encode($answered) . "\n";
    $rounded += $answered === $sent ? 0 : 1;
}

echo "API-16: GET answers against docs/openapi.yaml\n";
$records = [
    '/aff-networks' => $category,
    '/campaigns' => $campaign,
    '/ppc-networks' => $source,
    '/ppc-accounts' => $new(C\PpcAccountsController::class)->create(['ppc_account_name' => 'account', 'ppc_network_id' => $source['ppc_network_id']])['data'],
    '/landing-pages' => $new(C\LandingPagesController::class)->create(['landing_page_url' => 'https://lp.example/',
        'aff_campaign_id' => $campaign['aff_campaign_id'], 'landing_page_nickname' => 'page'])['data'],
    '/text-ads' => $new(C\TextAdsController::class)->create(['text_ad_name' => 'ad', 'text_ad_headline' => 'h',
        'text_ad_description' => 'd', 'text_ad_display_url' => 'offer.example'])['data'],
    '/trackers' => $new(C\TrackersController::class)->create(['aff_campaign_id' => $campaign['aff_campaign_id']])['data'],
    '/forecast-events' => $new(C\ForecastEventsController::class)->create(['event_name' => 'event', 'event_date' => '2026-01-01'])['data'],
    '/apps' => $new(C\AppRegistrationsController::class)->create(['platform' => 'android', 'app_key' => 'com.example.drift' . USER, 'app_name' => 'app'])['data'],
];
$spec = new OpenApiBlocks();
$jsonType = ['int' => 'integer', 'float' => 'number', 'string' => 'string', 'bool' => 'boolean'];
$drift = 0;
foreach ($records as $path => $record) {
    $properties = $spec->responseDataProperties('GET', "$path/{id}", '200');
    foreach ($record as $field => $value) {
        if (!isset($properties[$field])) {
            echo "  GET $path/{id} $field: answered, not in the schema\n";
            $drift++;
            continue;
        }
        $declared = $spec->typeOf($properties[$field]);
        if ($value === null) {
            if (!$declared['nullable']) {
                echo "  GET $path/{id} $field: answered null, the schema says {$declared['type']} and not nullable\n";
                $drift++;
            }
            continue;
        }
        $served = $jsonType[get_debug_type($value)] ?? get_debug_type($value);
        if ($served !== $declared['type'] && !($served === 'integer' && $declared['type'] === 'number')) {
            echo "  GET $path/{id} $field: answered $served " . json_encode($value) . ", the schema says {$declared['type']}\n";
            $drift++;
        }
    }
    foreach (array_keys($properties) as $field) {
        if (!array_key_exists($field, $record)) {
            echo "  GET $path/{id} $field: in the schema, never answered\n";
            $drift++;
        }
    }
}
echo "$rounded payouts answered as another number; $drift differences between the answers and the schema\n";
$clear();
exit($rounded + $drift === 0 ? 0 : 1);
