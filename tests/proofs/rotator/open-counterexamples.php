<?php

/**
 * The counterexamples of documentation/invariants/rotator.md that are not
 * fixed, each run against the real code: ROTATOR-09 (a country the writer
 * renames), ROTATOR-11 (a wildcard in the middle of a range), ROTATOR-19
 * (trackers matched by a key go-cli does not use) and ROTATOR-21 (two
 * source campaigns of one name synced into one target campaign).
 *
 * Run: php tests/proofs/rotator/open-counterexamples.php
 *
 * It prints what the code does; nothing is asserted, and CI does not run
 * it. Each is the owner's decision (the catalogue lists them).
 */

declare(strict_types=1);

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Api\V3\Support\RemoteApiClient;
use Api\V3\Support\ServerStateStore;
use Api\V3\Support\SyncEngine;
use Prosper202\Rotator\Criterion;
use Prosper202\Rotator\CriterionMatcher;
use Prosper202\Rotator\IpRange;
use Prosper202\Rotator\VisitorFacts;

$state = sys_get_temp_dir() . '/p202-open-counterexamples-' . getmypid();
$profile = ['url' => 'http://unused.example', 'api_key' => 'key'];

// ROTATOR-09
$never = static fn (): ?bool => null;
$from = static fn (string $country, string $code): VisitorFacts
    => new VisitorFacts('203.0.113.5', ['country' => $country, 'country_code' => $code], null, '', 'desktop', '', [], '', null, $never, $never);
foreach ([['Germany', $from('Germany', 'DE')], ['UK', $from('United Kingdom', 'GB')]] as [$typed, $visitor]) {
    $stored = Criterion::stored('country', $typed);
    printf(
        "ROTATOR-09  country is %s: as a stored row it matches its visitor: %s; a writer stores it as %s, which matches: %s\n",
        $typed,
        var_export(CriterionMatcher::criterion('country', 'is', $typed, $visitor), true),
        $stored,
        var_export(CriterionMatcher::criterion('country', 'is', $stored, $visitor), true)
    );
}

// ROTATOR-11
printf(
    "ROTATOR-11  203.0.*.5 is accepted (refusal: %s) and holds 203.0.1.200: %s\n",
    var_export(IpRange::refusal('203.0.*.5'), true),
    var_export(IpRange::contains('203.0.*.5', '203.0.1.200'), true)
);

// ROTATOR-19
$planner = static fn (array $source, array $target): SyncEngine
    => new class (new ServerStateStore($state), $source, $target) extends SyncEngine {
        public function __construct(ServerStateStore $store, private readonly array $source, private readonly array $target)
        {
            parent::__construct($store);
        }

        protected function loadDataSets(array $sourceProfile, array $targetProfile, array $query = []): array
        {
            $none = array_fill_keys(SyncEngine::supportedEntities(), []);

            return [$this->source + $none, $this->target + $none];
        }
    };
$tracker = static fn (string $id, string $cpc): array
    => ['trackers' => [['tracker_id' => $id, 'tracker_id_public' => '555', 'click_cpc' => $cpc, 'aff_campaign_id' => null]]];
$plan = $planner($tracker('1', '0.10'), $tracker('9', '0.25'))->buildPlan($profile, $profile, 'trackers')['data']['trackers'];
printf(
    "ROTATOR-19  one tracker (public id 555) whose CPC differs: the server's plan counts only_in_source=%d only_in_target=%d changed=%d"
    . " (go-cli's count is the catalogue's Go snippet)\n",
    $plan['only_in_source_count'],
    $plan['only_in_target_count'],
    $plan['changed_count']
);

// ROTATOR-21
$install = static fn (string $name): RemoteApiClient => new class ($name) extends RemoteApiClient {
    /** @var array<string, array<string, mixed>> */
    public array $campaigns = [];

    private int $next = 100;

    public function __construct(string $name)
    {
        parent::__construct("http://$name.example", 'key');
    }

    protected function send(string $method, string $url, array $headers, ?string $body): array
    {
        $segments = explode('/', substr((string) parse_url($url, PHP_URL_PATH), strlen('/api/v3/')));
        $payload = $body === null ? [] : json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        if ($method === 'GET') {
            $rows = $segments === ['campaigns'] ? array_values($this->campaigns) : [];

            return [200, json_encode(['data' => $rows, 'pagination' => ['total' => count($rows)]], JSON_THROW_ON_ERROR)];
        }
        $id = $method === 'POST' ? (string) $this->next++ : $segments[1];
        $this->campaigns[$id] = ['aff_campaign_id' => $id] + $payload;

        return [200, json_encode(['data' => $this->campaigns[$id]], JSON_THROW_ON_ERROR)];
    }
};
$source = $install('source');
$target = $install('target');
$source->campaigns = [
    '1' => ['aff_campaign_id' => '1', 'aff_campaign_name' => 'Offer', 'aff_campaign_payout' => '1.00', 'aff_campaign_url' => 'https://one.example/'],
    '2' => ['aff_campaign_id' => '2', 'aff_campaign_name' => 'Offer', 'aff_campaign_payout' => '9.00', 'aff_campaign_url' => 'https://two.example/'],
];
for ($run = 1; $run <= 3; $run++) {
    $engine = new class (new ServerStateStore($state), $source, $target) extends SyncEngine {
        public function __construct(ServerStateStore $store, private readonly RemoteApiClient $from, private readonly RemoteApiClient $to)
        {
            parent::__construct($store);
        }

        protected function buildClients(array $sourceProfile, array $targetProfile): array
        {
            return [$this->from, $this->to];
        }
    };
    $result = $engine->execute($profile, $profile, 'campaigns', ['force_update' => true])['results']['campaigns'];
    printf(
        "ROTATOR-21  sync %d of two source campaigns named Offer (payouts 1.00 and 9.00): created=%d updated=%d failed=%d;"
        . " the target holds %d campaign, payout %s\n",
        $run,
        $result['created'],
        $result['updated'],
        $result['failed'],
        count($target->campaigns),
        implode(', ', array_column($target->campaigns, 'aff_campaign_payout'))
    );
}
