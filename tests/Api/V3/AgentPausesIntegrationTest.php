<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\AgentGuardController;
use Api\V3\Controllers\MaxxController;
use Api\V3\Controllers\OfferTestsController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\GuardRefusedException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Support\AgentGuardGate;
use Api\V3\Support\AgentPauses;
use PHPUnit\Framework\TestCase;
use Prosper202\AdPlatforms\AdConnectionStore;
use Prosper202\AdPlatforms\OpenAiAds\AdvertiserApi;
use Prosper202\AdPlatforms\OpenAiAds\OpenAiAdsConnections;
use Prosper202\AgentGuard\GuardStore;
use Prosper202\AgentGuard\Policy;
use Prosper202\AgentGuard\TouchedStore;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Lpo\MaxxClient;
use Tests\Support\FreedLock;

/**
 * What the agents' kill switch pauses, against a real server with the ad
 * platform and Maxx stubbed at the transport: which logged changes are
 * found, that each is paused once and nothing is ever deleted or turned back
 * on, and what happens when a platform does not answer, the switch is reset
 * midway, two processes run it, or a write is still under way.
 *
 * Writes users 6194-6195's rows.
 *
 * @group integration
 */
final class AgentPausesIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 6194;
    private const OTHER = 6195;
    private const AI_KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa61940001';
    private const PLAIN_KEY = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb61940002';
    private const OPENAI_KEY = 'sk-ads-live-pauses-integration-1';
    private const TABLES = ['202_agent_guard', '202_agent_guard_log', '202_agent_guard_pauses', '202_ad_connections', '202_offer_tests', '202_spend_ledger', '202_conversion_logs'];

    private static int $connection = 0;
    /** @var list<string> "METHOD path" sent to either platform */
    private array $sent = [];
    /** @var array<string, string> what the ad platform holds, status by path */
    private array $ads = [];
    /** @var array<string, string> Maxx's experiments, status by key */
    private array $experiments = [];
    /** The status the ad platform answers everything with, when it is down. */
    private ?int $down = null;
    /** How many times more Maxx answers a write that its experiment was changed meanwhile. */
    private int $conflicts = 0;
    /** The address the ad platform's answer to a write came from. */
    private string $answeredFrom = '203.0.113.20';
    /** @var (\Closure(string): void)|null called with each request before it is answered */
    private ?\Closure $before = null;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::cleanUp();
        foreach ([self::USER, self::OTHER] as $user) {
            self::user($user);
            self::q("INSERT INTO 202_users_pref SET user_id = $user, user_account_currency = 'USD'");
        }
        self::q('INSERT INTO 202_api_keys (user_id, api_key, scope, label, created_at) VALUES (' . self::USER . ', '
            . self::str(self::AI_KEY) . ", NULL, 'AI: Claude', " . time() . '), (' . self::USER . ', ' . self::str(self::PLAIN_KEY) . ", NULL, 'a script', " . time() . ')');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        foreach (self::TABLES as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
        self::q('DO RELEASE_ALL_LOCKS()');
        $conn = new Connection(self::$db);
        self::$connection = (int) (new OpenAiAdsConnections(new AdConnectionStore($conn), $this->adsApi(), new DestinationStore($conn), str_repeat('a', 64)))
            ->connect(self::USER, self::OPENAI_KEY, null, 1)['connection_id'];
        $this->sent = [];
        $this->ads = ['campaigns/cmpn_1' => 'active', 'campaigns/cmpn_2' => 'active', 'campaigns/cmpn_3' => 'active', 'ads/ad_1' => 'active'];
        $this->experiments = ['exp_runningabcd1' => 'running', 'exp_draftabcd123' => 'draft'];
    }

    private static function cleanUp(): void
    {
        foreach ([...self::TABLES, '202_api_keys', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
    }

    private function adsApi(): AdvertiserApi
    {
        $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.20'], '203.0.113.0/24');

        return new AdvertiserApi(new WebhookSender($guard, function (array $options): array {
            $method = isset($options[CURLOPT_POSTFIELDS]) && !($options[CURLOPT_HTTPGET] ?? false) ? 'POST' : 'GET';
            $method = $options[CURLOPT_CUSTOMREQUEST] ?? $method;
            $path = ltrim((string) parse_url(substr((string) $options[CURLOPT_URL], strlen(AdvertiserApi::BASE) - 1), PHP_URL_PATH), '/');
            $this->sent[] = $method . ' ' . $path;
            if ($this->before !== null) {
                ($this->before)($method . ' ' . $path);
            }
            [$status, $body] = $this->adAnswer($method, $path);

            return ['status' => $status, 'body' => $body, 'error' => null, 'primary_ip' => $method === 'GET' ? '203.0.113.20' : $this->answeredFrom, 'location' => null];
        }));
    }

    /** @return array{0: int, 1: string} */
    private function adAnswer(string $method, string $path): array
    {
        if ($path === 'ad_account') {
            return [200, (string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/openai-ads/ad_account.json')];
        }
        if ($this->down !== null) {
            return [$this->down, '{"error":{"message":"The service is overloaded."}}'];
        }
        $object = (string) preg_replace('#/(pause|activate)$#', '', $path);
        if (!isset($this->ads[$object])) {
            return [404, '{"error":{"message":"Not found"}}'];
        }
        if ($object !== $path) {
            $this->ads[$object] = str_ends_with($path, '/pause') ? 'paused' : 'active';
        }
        [$level, $id] = explode('/', $object);
        $record = (array) json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/openai-ads/' . ($level === 'ads' ? 'ad' : 'campaign') . '.json'), true);

        return [200, (string) json_encode(['id' => $id, 'status' => $this->ads[$object]] + ($level === 'campaigns' ? ['end_time' => null] : []) + $record)];
    }

    private function maxx(): MaxxController
    {
        return new MaxxController(self::$db, self::USER, new MaxxClient('cust_key_1', 'https://maxx.example.test', function (string $method, string $url, ?string $body): array {
            $path = substr((string) parse_url($url, PHP_URL_PATH), strlen(MaxxClient::PATH));
            $this->sent[] = $method . ' maxx' . $path;
            $key = explode('/', $path)[2] ?? '';
            if (!isset($this->experiments[$key])) {
                return [404, '{"error":"x","message":"No such experiment.","code":"not_found"}'];
            }
            if ($method === 'POST' && $this->conflicts > 0) {
                $this->conflicts--;

                return [409, '{"error":"x","message":"The experiment changed.","code":"VERSION_CONFLICT","current_version":4}'];
            }
            if ($method === 'POST') {
                $this->experiments[$key] = (string) (json_decode((string) $body, true)['status'] ?? '');
            }

            return [200, (string) json_encode(['valid' => true, 'data' => ['experiment' => ['key' => $key, 'version' => 3, 'status' => $this->experiments[$key]]]])];
        }));
    }

    private static function gate(string $key = self::AI_KEY, int $hoursAgo = 0, int $lockWait = 15): AgentGuardGate
    {
        return new AgentGuardGate(
            self::$db,
            $key,
            self::USER,
            $key === '',
            static fn (int $account, string $currency, array $args): array => [['budgets' => [], 'paused_budgets' => []], null],
            static fn (): int => (time() - $hoursAgo * 3600) * 1000,
            $lockWait,
        );
    }

    private function pauses(int $lockWait = 15): AgentPauses
    {
        return new AgentPauses(self::$db, self::gate('', 0, $lockWait), $this->adsApi(), $this->maxx());
    }

    private function api(int $user = self::USER, int $lockWait = 15): AgentGuardController
    {
        return new AgentGuardController(self::$db, $user, self::gate('', 0, $lockWait), 'signed in', static fn (): int => time() * 1000, $this->pauses($lockWait));
    }

    /** Limits that let every change of the agent's run, so what is logged is what it changed. */
    private function letEverythingRun(array $killSwitch = []): void
    {
        $start = Policy::starting('USD');
        $this->api()->put(['enabled' => true, 'applies_to' => 'ai_connections', 'policy' => array_replace($start, [
            'steps' => ['max_changes_per_24h' => 0, 'cooldown_hours' => 0] + $start['steps'],
            'approval' => ['any_increase' => false, 'budget_increase_over' => 0, 'new_spend' => false],
            'anomaly' => ['spend_multiple' => 0, 'baseline_hours' => 24],
            'kill_switch' => $killSwitch + $start['kill_switch'],
            'tools' => $start['tools'] + ['google_ads.set_budget' => ['kind' => 'budget', 'action' => 'check', 'campaign_arg' => 'campaign_id', 'value_arg' => 'amount']],
        ])]);
    }

    /** One write the agent made, as the API logs it, $hoursAgo. */
    private function agentDid(string $method, string $path, string $area, int $hoursAgo = 1, array $body = []): int
    {
        $gate = self::gate(self::AI_KEY, $hoursAgo);
        $id = $gate->check(self::USER, $method, $path, $area, AgentGuardGate::DIRECT, true, $body);
        $gate->release(self::USER);
        self::assertIsInt($id);

        return $id;
    }

    private function turnedOn(string $object, int $hoursAgo = 1): int
    {
        return $this->agentDid('POST', '/ad-connections/' . self::$connection . "/$object/activate", 'ad-connections', $hoursAgo);
    }

    /** @return array<string, string> status by platform and id */
    private static function statuses(?array $pauses): array
    {
        self::assertNotNull($pauses);
        $by = [];
        foreach ($pauses['items'] as $i) {
            $by[$i['platform'] . ' ' . $i['level'] . ' ' . ($i['object_id'] ?? '-')] = $i['status'];
        }

        return $by;
    }

    private static function offerTest(int $user, string $approval): void
    {
        $account = (string) (new \ReflectionMethod(OfferTestsController::class, 'account'))->invoke(new OfferTestsController(self::$db, $user));
        self::q("INSERT INTO 202_offer_tests SET user_id = $user, approval = '$approval', campaign_id = 9, pool = 'homes', experiment = 'exp', revision = 1, active = 1, published_at = 1, snapshot = "
            . self::str((string) json_encode(['experiment' => 'exp', 'account' => $account])));
    }

    public function testTheSwitchPausesWhatAgentsChangedInItsWindowAndNothingElse(): void
    {
        $this->letEverythingRun();
        $approval = str_repeat('ab', 32);
        self::offerTest(self::USER, $approval);
        self::offerTest(self::OTHER, $approval);
        $this->ads += ['campaigns/cmpn_old' => 'active', 'campaigns/cmpn_failed' => 'active', 'campaigns/cmpn_mine' => 'active', 'campaigns/cmpn_off' => 'paused'];

        $this->turnedOn('campaigns/cmpn_1', 71);
        $this->turnedOn('campaigns/cmpn_1', 2);
        $this->turnedOn('campaigns/cmpn_old', 73);
        $this->turnedOn('campaigns/cmpn_off');
        $this->turnedOn('ads/ad_1');
        $this->agentDid('POST', '/ad-connections/' . self::$connection . '/campaigns/cmpn_2/template', 'ad-connections');
        $this->agentDid('POST', '/ad-connections/' . self::$connection . '/campaigns/cmpn_3/pause', 'ad-connections');
        self::gate()->notRun(self::USER, $this->turnedOn('campaigns/cmpn_failed'), new ValidationException('refused', []));
        $this->agentDid('POST', '/maxx/experiments/exp_runningabcd1/publish', 'maxx');
        $this->agentDid('PATCH', '/maxx/experiments/exp_draftabcd123', 'maxx');
        $this->agentDid('POST', '/ltv/offer-tests/publish', 'ltv', 1, ['approval' => $approval]);
        $this->agentDid('POST', '/campaigns', 'campaigns');
        $this->agentDid('PUT', '/landing-pages/4', 'landing-pages');

        $data = $this->api()->kill([], true)['data'];
        self::assertSame([true, true, false], [$data['killed'], $data['pauses']['listed'], $data['pauses']['has_more']]);
        self::assertSame([
            'chatgpt_ads ads ad_1' => 'paused',
            'chatgpt_ads campaigns cmpn_1' => 'paused',
            'chatgpt_ads campaigns cmpn_2' => 'paused',
            'chatgpt_ads campaigns cmpn_off' => 'paused',
            'maxx experiment exp_draftabcd123' => 'paused',
            'maxx experiment exp_runningabcd1' => 'paused',
            'prosper202 offer-test ' . $approval => 'paused',
        ], self::statusesSorted($data['pauses']));
        self::assertSame(['pending' => 0, 'paused' => 7, 'not_paused' => 0, 'by_hand' => 0, 'cancelled' => 0], self::keyed($data['pauses']['counts']));
        self::assertSame(['AI: Claude'], array_values(array_unique(array_column($data['pauses']['items'], 'agent'))));

        self::assertSame(
            ['campaigns/cmpn_1' => 'paused', 'campaigns/cmpn_2' => 'paused', 'campaigns/cmpn_3' => 'active', 'ads/ad_1' => 'paused',
                'campaigns/cmpn_old' => 'active', 'campaigns/cmpn_failed' => 'active', 'campaigns/cmpn_mine' => 'active', 'campaigns/cmpn_off' => 'paused'],
            $this->ads,
            'older than 72 hours, failed, only paused, or never touched by an agent: left alone'
        );
        self::assertSame(['exp_runningabcd1' => 'paused', 'exp_draftabcd123' => 'draft'], $this->experiments);
        $byId = array_column($data['pauses']['items'], 'detail', 'object_id');
        self::assertSame(['It was already paused.', 'It was not running (draft).', null], [$byId['cmpn_off'], $byId['exp_draftabcd123'], $byId['cmpn_1']]);
        $active = self::$db->query("SELECT user_id, active FROM 202_offer_tests WHERE approval = '$approval' ORDER BY user_id")->fetch_all();
        self::assertSame([[(string) self::USER, null], [(string) self::OTHER, '1']], array_map(static fn (array $r): array => [(string) $r[0], $r[1] === null ? null : (string) $r[1]], $active), 'another account\'s test of the same plan runs on');

        $writes = array_values(array_filter($this->sent, static fn (string $r): bool => !str_starts_with($r, 'GET ')));
        self::assertSame(['POST ads/ad_1/pause', 'POST maxx/experiments/exp_runningabcd1/status'], array_slice($writes, 2), 'a campaign, which stops everything under it, goes first');
        sort($writes);
        self::assertSame(['POST ads/ad_1/pause', 'POST campaigns/cmpn_1/pause', 'POST campaigns/cmpn_2/pause', 'POST maxx/experiments/exp_runningabcd1/status'], $writes, 'each paused once, and nothing deleted');

        $this->sent = [];
        $off = $this->api()->kill([], false)['data'];
        self::assertSame([false, 7, []], [$off['killed'], $off['pauses']['counts']['paused'], $this->sent], 'a reset sends nothing, and the list stays to be read');
        self::assertNull($this->api(self::OTHER)->get()['data']['pauses'], 'another account sees none of it');
    }

    /** @param array<string, int> $counts @return array<string, int> */
    private static function keyed(array $counts): array
    {
        return array_replace(array_fill_keys(['pending', 'paused', 'not_paused', 'by_hand', 'cancelled'], -1), $counts);
    }

    public function testAChangeOnAnotherPlatformIsForAPersonToPause(): void
    {
        $this->letEverythingRun();
        $check = fn (string $campaign, float $to, bool $willRun): array => $this->api()->check(['tool' => 'google_ads.set_budget', 'args' => ['campaign_id' => $campaign, 'amount' => $to], 'budgets' => [$campaign => 50], 'will_run' => $willRun])['data'];
        self::assertTrue($check('111', 55, true)['logged_as_run']);
        self::assertSame('ask', $check('222', 500, true)['decision']);
        self::assertSame('allow', $check('333', 55, false)['decision'], 'only looked at');

        $pauses = $this->api()->kill([], true)['data']['pauses'];
        self::assertSame(['google_ads campaign 111' => 'by_hand', 'google_ads campaign 222' => 'by_hand'], self::statusesSorted($pauses));
        $detail = array_column($pauses['items'], 'detail', 'object_id');
        self::assertNull($detail['111']);
        self::assertStringContainsString('asked about this change first', (string) $detail['222'], 'it may have been made after the yes');
        self::assertSame([], $this->sent, 'Prosper202 sends that platform nothing');
        self::assertSame([], (new TouchedStore(new Connection(self::$db)))->due(time()), 'and never tries');
    }

    /** @return array<string, string> */
    private static function statusesSorted(?array $pauses): array
    {
        $s = self::statuses($pauses);
        ksort($s);

        return $s;
    }

    public function testTheOwnerSetsHowFarBackItLooks(): void
    {
        $this->letEverythingRun(['pause_hours' => 6]);
        $this->turnedOn('campaigns/cmpn_1', 5);
        $this->turnedOn('campaigns/cmpn_2', 7);
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'paused'], self::statuses($this->api()->kill([], true)['data']['pauses']));

        self::q('DELETE FROM 202_agent_guard_pauses');
        $this->letEverythingRun(['pause_hours' => 0]);
        $this->sent = [];
        $data = $this->api()->kill([], true)['data'];
        self::assertSame([true, true, [], []], [$data['killed'], $data['pauses']['listed'], $data['pauses']['items'], $this->sent], '0 pauses nothing, and the switch is on all the same');
    }

    public function testWhatAPlatformDoesNotAnswerForIsTriedAgainLater(): void
    {
        $this->letEverythingRun();
        $this->turnedOn('campaigns/cmpn_1');
        $this->down = 503;
        $first = $this->api()->kill([], true)['data'];
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'pending'], self::statuses($first['pauses']));
        self::assertStringContainsString('tried again by the cron job', (string) $first['pauses']['items'][0]['detail']);
        $touched = new TouchedStore(new Connection(self::$db));
        self::assertSame([[], [self::USER]], [$touched->due(time() + 50), $touched->due(time() + 61)], 'in a minute, not at once');

        $this->sent = [];
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame([], $this->sent, 'its turn has not come');
        self::q('UPDATE 202_agent_guard_pauses SET next_try_at = ' . time() . ' WHERE user_id = ' . self::USER);
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertGreaterThan(110, (int) self::$db->query('SELECT next_try_at - ' . time() . ' FROM 202_agent_guard_pauses WHERE user_id = ' . self::USER)->fetch_row()[0], 'the second wait is twice the first');

        $this->down = null;
        self::q('UPDATE 202_agent_guard_pauses SET next_try_at = ' . time() . ' WHERE user_id = ' . self::USER);
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'paused'], self::statuses($this->api()->get()['data']['pauses']));
        self::assertSame('paused', $this->ads['campaigns/cmpn_1']);
        self::assertSame([], $touched->due(time() + 86400), 'done, it is not tried again');
    }

    public function testItGivesUpAfterAboutADayAndSaysSo(): void
    {
        $this->letEverythingRun();
        $this->turnedOn('campaigns/cmpn_1');
        $this->down = 503;
        $this->api()->kill([], true);
        self::q('UPDATE 202_agent_guard_pauses SET next_try_at = ' . time() . ', attempts = ' . (AgentPauses::MAX_TRIES - 1) . ' WHERE user_id = ' . self::USER);
        $this->pauses()->run(self::USER, microtime(true) + 5);
        $pauses = $this->api()->get()['data']['pauses'];
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'not_paused'], self::statuses($pauses));
        self::assertStringStartsWith('Not paused in 30 tries, the last one now, so pause it yourself: Could not read cmpn_1', (string) $pauses['items'][0]['detail']);
        self::assertSame([], (new TouchedStore(new Connection(self::$db)))->due(time() + 86400));
    }

    public function testARefusalIsNotTriedAgainAndLeavesTheRest(): void
    {
        $this->letEverythingRun();
        $this->turnedOn('campaigns/cmpn_gone');
        $this->turnedOn('campaigns/cmpn_1');
        $this->agentDid('POST', '/ad-connections/99999/campaigns/cmpn_1/activate', 'ad-connections');
        $pauses = $this->api()->kill([], true)['data']['pauses'];
        $byKey = [];
        foreach ($pauses['items'] as $i) {
            $byKey[$i['connection_id'] . ' ' . $i['object_id']] = [$i['status'], (string) $i['detail']];
        }
        self::assertSame('paused', $byKey[self::$connection . ' cmpn_1'][0]);
        self::assertSame('not_paused', $byKey[self::$connection . ' cmpn_gone'][0]);
        self::assertStringContainsString('cmpn_gone', $byKey[self::$connection . ' cmpn_gone'][1]);
        self::assertSame('not_paused', $byKey['99999 cmpn_1'][0]);
        self::assertStringContainsString('ad connection is removed', $byKey['99999 cmpn_1'][1]);
        self::assertSame('not_paused', $pauses['items'][0]['status'], 'what a person has to see to comes first');
    }

    public function testAResetLeavesWhatWasNotPausedRunningAndTheNextTurnOnPausesIt(): void
    {
        $this->letEverythingRun();
        $this->turnedOn('campaigns/cmpn_1');
        $this->down = 503;
        $this->api()->kill([], true);
        $this->down = null;
        $this->sent = [];
        $reset = $this->api()->kill([], false)['data']['pauses'];
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'cancelled'], self::statuses($reset));
        self::q('UPDATE 202_agent_guard_pauses SET next_try_at = 1 WHERE user_id = ' . self::USER);
        self::assertSame([], (new TouchedStore(new Connection(self::$db)))->due(time()));
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame([[], 'active'], [$this->sent, $this->ads['campaigns/cmpn_1']]);

        // In the same second as the first time, or later: a new turn on pauses it.
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'paused'], self::statuses($this->api()->kill([], true)['data']['pauses']));
        self::assertSame('paused', $this->ads['campaigns/cmpn_1']);
        $this->ads['campaigns/cmpn_1'] = 'active';
        $this->api()->kill([], false);
        // One list when both times were in the same second, else two.
        $lists = 'SELECT COUNT(*) FROM 202_agent_guard_pauses WHERE user_id = ' . self::USER;
        $before = (int) self::$db->query($lists)->fetch_row()[0];
        self::q('UPDATE 202_agent_guard_pauses SET killed_at = killed_at - 60 WHERE user_id = ' . self::USER);
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'paused'], self::statuses($this->api()->kill([], true)['data']['pauses']), 'turned back on by a person, and the switch goes on once more');
        self::assertSame('paused', $this->ads['campaigns/cmpn_1']);
        self::assertSame($before + 1, (int) self::$db->query($lists)->fetch_row()[0], 'each time has its own list');
    }

    public function testAResetWhileOneIsBeingPausedSaysWhatHappenedToIt(): void
    {
        $this->letEverythingRun();
        $this->turnedOn('campaigns/cmpn_1');
        $this->turnedOn('campaigns/cmpn_2');
        $this->before = function (string $request): void {
            if (str_ends_with($request, '/pause')) {
                (new GuardStore(new Connection(self::$db)))->setKilled(self::USER, false, 'a person', time());
                (new TouchedStore(new Connection(self::$db)))->cancel(self::USER, time());
            }
        };
        $counts = self::keyed($this->api()->kill([], true)['data']['pauses']['counts']);
        self::assertSame([1, 1, 0], [$counts['paused'], $counts['cancelled'], $counts['pending']], 'the one already sent is paused; the other is left running');
        self::assertCount(1, array_filter($this->sent, static fn (string $r): bool => str_ends_with($r, '/pause')));
    }

    public function testAResetDuringATryThatFailsIsNotTriedAgain(): void
    {
        $this->letEverythingRun();
        $this->turnedOn('campaigns/cmpn_1');
        $this->down = 503;
        $this->before = static function (): void {
            (new TouchedStore(new Connection(self::$db)))->cancel(self::USER, time());
        };
        $pauses = $this->api()->kill([], true)['data']['pauses'];
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'cancelled'], self::statuses($pauses));
        self::assertSame('The kill switch was reset before this was paused.', $pauses['items'][0]['detail']);
        self::assertSame([], (new TouchedStore(new Connection(self::$db)))->due(time() + 86400));
    }

    public function testAnExperimentTheAgentDeletedIsNotListed(): void
    {
        $this->letEverythingRun();
        $this->agentDid('POST', '/maxx/experiments/exp_runningabcd1/publish', 'maxx', 3);
        $this->agentDid('DELETE', '/maxx/experiments/exp_runningabcd1', 'maxx', 2);
        $this->agentDid('POST', '/maxx/experiments/exp_draftabcd123/publish', 'maxx', 1);
        self::assertSame(['maxx experiment exp_draftabcd123' => 'paused'], self::statuses($this->api()->kill([], true)['data']['pauses']));
    }

    public function testAProposalAPersonAppliedIsTheAgentsChange(): void
    {
        $this->letEverythingRun();
        $path = '/ad-connections/' . self::$connection . '/campaigns/cmpn_1/activate';
        self::assertNull(self::gate()->check(self::USER, 'POST', $path, 'ad-connections', AgentGuardGate::STAGED, true));
        self::assertSame([], self::statuses($this->api()->kill([], true)['data']['pauses']), 'proposed only: nothing was changed');
        $this->api()->kill([], false);
        self::assertSame([], self::gate('')->approved(self::USER, null, 'POST', $path, ['ad-connections'], []), 'a person\'s own staged change is not an agent\'s');
        $applying = self::gate('');
        $ids = $applying->approved(self::USER, 'AI: Claude', 'POST', $path, ['ad-connections'], []);
        self::assertCount(1, $ids);
        $other = self::otherConnection();
        try {
            $free = static fn (): string => (string) $other->query('SELECT IS_FREE_LOCK(' . self::str(self::lockName('p202_guard_')) . ')')->fetch_row()[0];
            self::assertSame('0', $free(), 'the switch waits for it, as for the agent\'s own writes');
            $applying->release(self::USER);
            self::assertSame('1', $free());
        } finally {
            $other->close();
        }
        self::assertSame(1, (int) self::$db->query('SELECT executed FROM 202_agent_guard_log WHERE log_id = ' . $ids[0])->fetch_row()[0]);
        self::assertSame(0, $this->api()->get()['data']['status']['changes_24h'], 'it does not count toward the agent\'s daily limit');
        $pauses = $this->api()->kill([], true)['data']['pauses'];
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'paused'], self::statuses($pauses));
        self::assertSame('AI: Claude', $pauses['items'][0]['agent']);
    }

    /** A second connection, as a request running at the same time has. */
    private static function otherConnection(): \mysqli
    {
        $db = mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::assertInstanceOf(\mysqli::class, $db);

        return $db;
    }

    private static function lockName(string $prefix): string
    {
        return $prefix . sha1((string) self::$db->query('SELECT DATABASE()')->fetch_row()[0]) . '_' . self::USER;
    }

    public function testAWriteLetThroughBeforeTheSwitchIsWaitedFor(): void
    {
        $this->letEverythingRun();
        $other = self::otherConnection();
        try {
            // The agent's write was allowed and is still running in its own request.
            $agent = new AgentGuardGate($other, self::AI_KEY, self::USER, false, static fn (): array => [['budgets' => [], 'paused_budgets' => []], null], static fn (): int => time() * 1000);
            self::assertIsInt($agent->check(self::USER, 'POST', '/ad-connections/' . self::$connection . '/campaigns/cmpn_1/activate', 'ad-connections', AgentGuardGate::DIRECT, true));
            $data = $this->api(self::USER, 0)->kill([], true)['data'];
            self::assertSame([true, false, []], [$data['killed'], $data['pauses']['listed'], $data['pauses']['items']], 'on at once, and the list waits for that write');
            self::assertSame([], $this->sent);
            self::assertSame([self::USER], (new TouchedStore(new Connection(self::$db)))->due(time()), 'the cron job goes on with it');

            $agent->release(self::USER);
            $this->pauses()->run(self::USER, microtime(true) + 5);
            self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'paused'], self::statuses($this->api()->get()['data']['pauses']));
        } finally {
            $other->close();
        }
    }

    public function testTwoProcessesDoNotPauseTheSameThingAtOnce(): void
    {
        $this->letEverythingRun();
        $this->turnedOn('campaigns/cmpn_1');
        $other = self::otherConnection();
        try {
            self::assertSame('1', (string) $other->query('SELECT GET_LOCK(' . self::str(self::lockName('p202_pauses_')) . ', 0)')->fetch_row()[0]);
            self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'pending'], self::statuses($this->api()->kill([], true)['data']['pauses']));
            self::assertSame([], $this->sent, 'the other one is on it');
            $other->query('DO RELEASE_ALL_LOCKS()');
            $this->pauses()->run(self::USER, microtime(true) + 5);
            self::assertSame('paused', $this->ads['campaigns/cmpn_1']);
            self::assertSame('1', (string) $other->query('SELECT GET_LOCK(' . self::str(self::lockName('p202_pauses_')) . ', 0)')->fetch_row()[0], 'and lets the next one in');
        } finally {
            $other->close();
            FreedLock::await(self::$db, self::lockName('p202_pauses_'));
        }
    }

    public function testItStopsWhenItsTimeIsUpAndTheRestIsDue(): void
    {
        $this->letEverythingRun();
        foreach (['cmpn_1', 'cmpn_2', 'cmpn_3'] as $id) {
            $this->turnedOn('campaigns/' . $id);
        }
        (new GuardStore(new Connection(self::$db)))->setKilled(self::USER, true, 'a person', time());
        $this->before = static function (string $request): void {
            if (str_ends_with($request, '/pause')) {
                usleep(300000);
            }
        };
        $this->pauses()->run(self::USER, microtime(true) + 0.2);
        $counts = self::keyed($this->api()->get()['data']['pauses']['counts']);
        self::assertSame([1, 2], [$counts['paused'], $counts['pending']]);
        self::assertSame([self::USER], (new TouchedStore(new Connection(self::$db)))->due(time()));
    }

    public function testAnIdNoPlatformGaveDoesNotKeepTheRestFromBeingPaused(): void
    {
        $this->letEverythingRun();
        $this->turnedOn('campaigns/cmpn_1', 2);
        $this->turnedOn('campaigns/' . str_repeat('x', 200));
        $this->turnedOn('campaigns/' . str_repeat('x', 201));
        $pauses = $this->api()->kill([], true)['data']['pauses'];
        self::assertTrue($pauses['listed']);
        self::assertSame('paused', self::statuses($pauses)['chatgpt_ads campaigns cmpn_1'] ?? null);
        self::assertSame([1, 2], [$pauses['counts']['paused'], $pauses['counts']['not_paused']], 'two that start alike stay two');
    }

    public function testAPolicyThatDoesNotReadStillPauses(): void
    {
        $this->letEverythingRun();
        $this->turnedOn('campaigns/cmpn_1', 71);
        $this->turnedOn('campaigns/cmpn_2', 73);
        self::q("UPDATE 202_agent_guard SET policy = '{\"mode\": 7}' WHERE user_id = " . self::USER);
        try {
            $this->api()->kill([], true);
            self::fail('the limits read');
        } catch (\Prosper202\AgentGuard\UnreadableGuardException) {
        }
        self::assertSame(['paused', 'active'], [$this->ads['campaigns/cmpn_1'], $this->ads['campaigns/cmpn_2']], 'the starting 72 hours');
    }

    public function testBeforeTheUpgradeTheSwitchTurnsAndPausesNothing(): void
    {
        $this->letEverythingRun();
        $this->turnedOn('campaigns/cmpn_1');
        $versions = array_column(self::$db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC), 'version');
        $store = static function (string $version): void {
            self::q('DELETE FROM 202_version');
            self::q('INSERT INTO 202_version (version) VALUES (' . self::str($version) . ')');
        };
        self::q('RENAME TABLE 202_agent_guard_pauses TO 202_agent_guard_pauses_away');
        self::q('ALTER TABLE 202_agent_guard CHANGE pauses_due pauses_away tinyint(1) unsigned NOT NULL DEFAULT 0');
        try {
            $store('1.9.79');
            $on = $this->api()->kill([], true)['data'];
            self::assertSame([true, null, []], [$on['killed'], $on['pauses'], $this->sent]);
            self::assertSame([], (new TouchedStore(new Connection(self::$db)))->due(time()));
            $off = $this->api()->kill([], false)['data'];
            self::assertSame([false, null], [$off['killed'], $off['pauses']]);

            $store('1.9.80');
            foreach ([fn () => $this->api()->kill([], true), fn () => (new TouchedStore(new Connection(self::$db)))->due(time()), fn () => $this->api()->get()] as $i => $call) {
                try {
                    $call();
                    self::fail("a missing table or column read as nothing to pause ($i)");
                } catch (\Prosper202\Database\Exceptions\QueryException $e) {
                    self::assertStringContainsString('pauses', $e->getMessage());
                }
            }
        } finally {
            self::q('RENAME TABLE 202_agent_guard_pauses_away TO 202_agent_guard_pauses');
            self::q("ALTER TABLE 202_agent_guard CHANGE pauses_away pauses_due tinyint(1) unsigned NOT NULL DEFAULT '0'");
            self::q('DELETE FROM 202_version');
            foreach ($versions as $version) {
                self::q('INSERT INTO 202_version (version) VALUES (' . self::str((string) $version) . ')');
            }
        }
    }

    public function testASwitchTurnedOnBeforeTheUpgradePausesNothingAfterIt(): void
    {
        $this->letEverythingRun();
        $this->turnedOn('campaigns/cmpn_1');
        self::q('UPDATE 202_agent_guard SET killed = 1, killed_at = ' . time() . ", killed_by = 'a person', pauses_due = 0 WHERE user_id = " . self::USER);
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame([[], null], [$this->sent, $this->api()->get()['data']['pauses']]);
        self::assertSame([], (new TouchedStore(new Connection(self::$db)))->due(time()));
    }

    /** @return array<string, mixed> the newest log entry, or [] */
    private static function lastLogged(): array
    {
        return self::$db->query('SELECT source, tool, kind, campaign, decision, executed, note, reasons FROM 202_agent_guard_log WHERE user_id = ' . self::USER . ' ORDER BY log_id DESC LIMIT 1')->fetch_assoc() ?? [];
    }

    /** The starting limits list no other platform's tool, so whatever it is called it may have started spend. */
    public function testAnyCallAskedAboutElsewhereIsListed(): void
    {
        $this->api()->put(['enabled' => true, 'applies_to' => 'ai_connections', 'policy' => array_replace_recursive(Policy::starting('USD'), ['tools' => [
            'x_ads.set' => ['kind' => 'budget', 'action' => 'allow', 'campaign_arg' => 'cid', 'value_arg' => 'v'],
            'x_ads.see' => ['kind' => 'read', 'action' => 'ask'],
            'x_ads.stop' => ['kind' => 'pause', 'action' => 'ask'],
            'x_ads.drop' => ['kind' => 'delete', 'action' => 'ask'],
            'x_ads.never' => ['kind' => 'create', 'action' => 'deny'],
        ]])]);
        $check = fn (string $tool, array $args, bool $willRun = true): string => (string) $this->api()->check(['tool' => $tool, 'args' => $args, 'will_run' => $willRun])['data']['decision'];
        self::assertSame('ask', $check('google_ads.update_budget', ['campaign_id' => 777, 'amount' => 5]));
        self::assertSame('ask', $check('meta_ads.update_adset', ['adset_id' => '9', 'daily_budget' => 5000]));
        self::assertSame('ask', $check('set_bid', []));
        self::assertSame('allow', $check('x_ads.set', ['cid' => 'abc', 'v' => 9]));
        foreach (['x_ads.see', 'x_ads.stop', 'x_ads.drop'] as $tool) {
            self::assertSame('ask', $check($tool, ['cid' => $tool]));
        }
        self::assertSame('deny', $check('x_ads.never', ['cid' => 'never']));
        self::assertSame('allow', $check(Policy::SETUP_TOOL, ['cid' => 'setup']));
        self::assertSame([
            'another campaign -' => 'by_hand',
            'google_ads campaign 777' => 'by_hand',
            'meta_ads call {"adset_id":"9","daily_budget":5000}' => 'by_hand',
            'x_ads campaign abc' => 'by_hand',
        ], self::statusesSorted($this->api()->kill([], true)['data']['pauses']));
    }

    /** Off, the limits check nothing; the switch still stops the agents and pauses what they changed. */
    public function testTheSwitchWorksWithTheLimitsOff(): void
    {
        $this->letEverythingRun();
        $early = self::gate(self::AI_KEY, 1);
        self::assertTrue($early->holds(self::USER));
        $this->api()->put(['enabled' => false, 'applies_to' => 'ai_connections', 'policy' => Policy::starting('USD')]);
        $ad = '/ad-connections/' . self::$connection . '/campaigns/';
        $write = static fn (AgentGuardGate $gate, string $method, string $path, string $area, string $source = AgentGuardGate::DIRECT): array
            => $gate->checkEach(self::USER, $method, $path, [$area], $source, true, []);

        self::assertSame([], $write($early, 'PUT', '/landing-pages/4', 'landing-pages'), 'switched off while it waited');
        self::assertSame('1', (string) self::$db->query('SELECT IS_FREE_LOCK(' . self::str(self::lockName('p202_guard_')) . ')')->fetch_row()[0]);
        // Figures read just before they were switched off stop nothing any more.
        (new GuardStore(new Connection(self::$db)))->setKilled(self::USER, true, 'guard: kill_cpa', time(), automatic: true);
        self::assertFalse($this->api()->get()['data']['killed']);
        $agent = self::gate(self::AI_KEY, 1);
        self::assertSame([false, true], [$agent->holds(self::USER), $agent->covers(self::USER)]);
        self::assertCount(1, $write($agent, 'POST', $ad . 'cmpn_1/activate', 'ad-connections'));
        $agent->release(self::USER);
        $logged = self::lastLogged();
        self::assertSame(['direct', 'ad_campaign_activate', 'enable', 'cmpn_1', 'allow', '1', 'the limits are off'],
            array_map('strval', array_values(array_diff_key($logged, ['reasons' => 1]))));
        self::assertStringContainsString('limits_off', (string) $logged['reasons']);
        self::assertSame([], $write($agent, 'PUT', '/landing-pages/4', 'landing-pages'), 'nothing the switch could pause is not logged');
        self::assertSame([], $write($agent, 'POST', $ad . 'cmpn_2/activate', 'ad-connections', AgentGuardGate::STAGED), 'proposed only');
        self::assertSame([], $write($agent, 'PUT', '/agent-guard', 'agent-guard'));
        self::assertSame([], $write(self::gate(self::PLAIN_KEY, 1), 'POST', $ad . 'cmpn_3/activate', 'ad-connections'), 'a key they do not cover');
        self::assertSame([], $write(self::gate('', 1), 'POST', $ad . 'cmpn_3/activate', 'ad-connections'), 'a person');
        $approving = self::gate('', 1);
        self::assertSame([], $approving->approved(self::USER, 'AI: Claude', 'PUT', '/landing-pages/4', ['landing-pages'], []));
        self::assertCount(1, $approving->approved(self::USER, 'AI: Claude', 'POST', $ad . 'cmpn_2/activate', ['ad-connections'], []));
        $approving->release(self::USER);
        self::assertSame('1', (string) self::$db->query('SELECT IS_FREE_LOCK(' . self::str(self::lockName('p202_guard_')) . ')')->fetch_row()[0], 'every hold given back');
        self::assertSame('2', (string) self::$db->query('SELECT COUNT(*) FROM 202_agent_guard_log WHERE user_id = ' . self::USER)->fetch_row()[0]);
        self::assertTrue($this->api()->check(['tool' => 'x', 'args' => []])['data']['may_run']);
        self::q("DELETE FROM 202_agent_guard_log WHERE source = 'check' AND user_id = " . self::USER);

        $data = $this->api()->kill([], true)['data'];
        self::assertSame([false, true], [$data['enabled'], $data['killed']]);
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'paused', 'chatgpt_ads campaigns cmpn_2' => 'paused'], self::statusesSorted($data['pauses']));
        self::assertFalse($this->api()->check(['tool' => 'x', 'args' => []])['data']['may_run']);
        $agent = self::gate();
        self::assertTrue($agent->holds(self::USER));
        try {
            $write($agent, 'POST', $ad . 'cmpn_1/activate', 'ad-connections');
            self::fail('an agent turned a campaign on with the kill switch on');
        } catch (GuardRefusedException $e) {
            self::assertStringContainsString('The kill switch is on.', $e->getMessage());
        }
        self::assertCount(1, $write($agent, 'POST', $ad . 'cmpn_1/pause', 'ad-connections'), 'it may pause');
        $agent->release(self::USER);
        self::assertFalse(self::gate(self::PLAIN_KEY)->holds(self::USER));

        $this->api()->kill([], false);
        self::assertFalse(self::gate()->holds(self::USER), 'reset, the limits are off again');
    }

    /**
     * An ad group an agent made and set running is paused by the id OpenAI's answer gave, with the limits on and off
     * and when a person applied the proposal; one whose id never came is left for a person to find. An ad group whose
     * hints or bid an agent changed is paused as one whose template it changed is.
     */
    public function testAnAdGroupAnAgentMadeRunningIsPaused(): void
    {
        $this->letEverythingRun();
        $start = Policy::starting('USD');
        $path = '/ad-connections/' . self::$connection . '/campaigns/cmpn_1/ad-groups';
        $body = ['name' => 'Trips', 'like_ad_group' => 'adgrp_src', 'status' => 'active'];
        $make = static function (AgentGuardGate $gate, array $body, ?string $id) use ($path): int {
            [$logId] = $gate->checkEach(self::USER, 'POST', $path, ['ad-connections'], AgentGuardGate::DIRECT, true, $body);
            if ($id === null) {
                $gate->notRun(self::USER, $logId, new \RuntimeException('the answer was lost'));
            } else {
                $gate->answered(self::USER, [$logId], ['data' => ['id' => $id]]);
            }
            $gate->release(self::USER);

            return $logId;
        };
        $make(self::gate(self::AI_KEY, 3), $body, 'adgrp_on');
        self::assertSame(['1', 'made ad group adgrp_on like adgrp_src'], [(string) self::lastLogged()['executed'], self::lastLogged()['note']]);
        $make(self::gate(self::AI_KEY, 3), ['status' => 'paused'] + $body, 'adgrp_put_aside');
        $make(self::gate(self::AI_KEY, 3), $body, null);
        $this->agentDid('POST', '/ad-connections/' . self::$connection . '/ad-groups/adgrp_hints/hints', 'ad-connections');

        $applying = self::gate('', 2);
        $logIds = $applying->approved(self::USER, 'AI: Claude', 'POST', $path, ['ad-connections'], $body, ['create' => ['status' => 'active']]);
        $applying->answered(self::USER, $logIds, ['data' => ['id' => 'adgrp_applied']]);
        $applying->release(self::USER);
        $store = new GuardStore(new Connection(self::$db));
        self::assertSame(['adgrp_src', null], [$store->adGroupMadeFrom(self::USER, 'adgrp_on'), $store->adGroupMadeFrom(self::USER, 'adgrp_applied')], 'the one a person applied is not a held key\'s');

        $this->api()->put(['enabled' => false, 'applies_to' => 'ai_connections', 'policy' => $start]);
        $make(self::gate(self::AI_KEY, 1), $body, 'adgrp_off');
        self::assertSame('made ad group adgrp_off like adgrp_src', self::lastLogged()['note']);
        self::assertSame([], self::gate(self::AI_KEY, 1)->checkEach(self::USER, 'POST', $path, ['ad-connections'], AgentGuardGate::DIRECT, true, ['status' => 'paused'] + $body), 'made paused, it runs nothing');

        foreach (['adgrp_on', 'adgrp_hints', 'adgrp_applied', 'adgrp_off'] as $id) {
            $this->ads["ad_groups/$id"] = 'active';
        }
        $pauses = $this->api()->kill([], true)['data']['pauses'];
        self::assertSame([
            'chatgpt_ads ad-groups adgrp_applied' => 'paused',
            'chatgpt_ads ad-groups adgrp_hints' => 'paused',
            'chatgpt_ads ad-groups adgrp_off' => 'paused',
            'chatgpt_ads ad-groups adgrp_on' => 'paused',
            'chatgpt_ads ad-groups new ad group in cmpn_1' => 'by_hand',
        ], self::statusesSorted($pauses));
        self::assertStringContainsString('Look for it in ChatGPT Ads Manager', (string) array_column($pauses['items'], 'detail', 'object_id')['new ad group in cmpn_1']);
        self::assertSame('active', $this->ads['campaigns/cmpn_1'], 'its campaign is not an agent\'s change');
    }

    /** A live ad group in a paused campaign turns no campaign on, so the caps do not count that campaign's budget. */
    public function testAnAdGroupMadeInAPausedCampaignAddsNoBudgetToTheCaps(): void
    {
        $this->letEverythingRun();
        $this->agentDid('POST', '/ad-connections/' . self::$connection . '/campaigns/cmpn_off/ad-groups', 'ad-connections', 1, ['name' => 'Trips', 'like_ad_group' => 'adgrp_src', 'status' => 'active']);
        self::assertSame([], (new GuardStore(new Connection(self::$db)))->budgetChangesSince(self::USER, time() * 1000));
        $this->turnedOn('campaigns/cmpn_off');
        self::assertSame(['cmpn_off'], array_column((new GuardStore(new Connection(self::$db)))->budgetChangesSince(self::USER, time() * 1000), 'campaign'));
    }

    /** A delete whose answer was lost may not have been made: the experiment is paused if it is still there. */
    public function testAWriteWhoseAnswerWasLostIsNotTakenAsMade(): void
    {
        $this->letEverythingRun();
        $delete = $this->agentDid('DELETE', '/maxx/experiments/exp_runningabcd1', 'maxx');
        self::gate()->notRun(self::USER, $delete, new WriteCommittedException('Maxx experiment exp_runningabcd1', null, 'its answer did not arrive'));
        self::assertSame(['1', GuardStore::UNSURE . 'its answer did not arrive'], [(string) self::lastLogged()['executed'], self::lastLogged()['note']]);
        $lost = $this->turnedOn('campaigns/cmpn_1');
        self::gate()->notRun(self::USER, $lost, new UpstreamUnavailableException('no answer', 60));
        self::assertSame(['1', GuardStore::UNSURE . 'no answer'], [(string) self::lastLogged()['executed'], self::lastLogged()['note']]);
        $never = $this->turnedOn('campaigns/cmpn_2');
        self::gate()->notRun(self::USER, $never, new UpstreamUnavailableException('not reached', 60, nothingDone: true));
        self::assertSame(['0', 'did not run: not reached'], [(string) self::lastLogged()['executed'], self::lastLogged()['note']]);
        self::assertSame(
            ['chatgpt_ads campaigns cmpn_1' => 'paused', 'maxx experiment exp_runningabcd1' => 'paused'],
            self::statusesSorted($this->api()->kill([], true)['data']['pauses'])
        );
    }

    /** What the platform says of a write it was never asked for, or took nothing of, and of one it may have made. */
    public function testAnOutageSaysWhetherAnythingWasSent(): void
    {
        $this->letEverythingRun();
        $ads = new \Prosper202\AdPlatforms\OpenAiAds\OpenAiAdsCampaigns(new AdConnectionStore(new Connection(self::$db)), $this->adsApi());
        $turnOn = static function () use ($ads): \Prosper202\AdPlatforms\AdPlatformUnavailable {
            try {
                $ads->setStatus(self::USER, self::$connection, 'campaigns', 'cmpn_4', 'activate', false);
            } catch (\Prosper202\AdPlatforms\AdPlatformUnavailable $e) {
                return $e;
            }
            self::fail('the platform answered');
        };
        $this->ads['campaigns/cmpn_4'] = 'paused';
        $this->down = 503;
        self::assertTrue($turnOn()->nothingDone, 'the read before the write failed');
        self::assertSame(['GET campaigns/cmpn_4'], $this->sent);
        $this->down = null;
        $this->before = function (string $request): void {
            $this->down = str_starts_with($request, 'POST ') ? 503 : $this->down;
        };
        $lost = $turnOn();
        self::assertSame([false, true], [$lost->nothingDone, str_contains($lost->getMessage(), 'may have been applied')]);
        self::assertFalse(UpstreamUnavailableException::forAdPlatform($lost, 'openai')->nothingDone);
        // An ad group whose hints or bid cannot be read is not written, so it is no change of the agent's to pause.
        $this->before = null;
        $this->down = null;
        $this->ads['ad_groups/adgrp_4'] = 'active';
        foreach ([
            static fn (): ?array => $ads->setHints(self::USER, self::$connection, 'adgrp_4', ['a'], ['b'], false),
            static fn (): ?array => $ads->setTarget(self::USER, self::$connection, 'adgrp_4', '12', false, false),
        ] as $write) {
            $this->sent = [];
            try {
                $write();
                self::fail('written without reading what is there');
            } catch (\Prosper202\AdPlatforms\AdPlatformUnavailable $e) {
                self::assertSame([true, ['GET ad_groups/adgrp_4']], [$e->nothingDone, $this->sent], $e->getMessage());
            }
        }
        // Taken by an address that was not checked: seen only once the request had gone out.
        $this->before = null;
        $this->down = null;
        $this->answeredFrom = '203.0.113.99';
        $strayed = $turnOn();
        self::assertStringContainsString('the connection went to 203.0.113.99 instead of the checked address 203.0.113.20', $strayed->getMessage());
        self::assertSame([false, true], [$strayed->nothingDone, str_contains($strayed->getMessage(), 'may have been applied')]);
    }

    public function testAWriteThatChangedNothingIsNotAnAgentsChange(): void
    {
        $this->letEverythingRun();
        foreach ([['data' => ['unchanged' => true]], ['data' => ['unchanged' => 1]], ['data' => 'unchanged'], null] as $i => $answer) {
            $gate = self::gate();
            $id = $this->turnedOn('campaigns/cmpn_' . ($i + 1));
            $gate->answered(self::USER, [$id], $answer);
        }
        $rows = self::$db->query('SELECT campaign, executed, note FROM 202_agent_guard_log WHERE user_id = ' . self::USER . ' ORDER BY log_id')->fetch_all();
        self::assertSame([['cmpn_1', '0', 'changed nothing: it was already so'], ['cmpn_2', '1', null], ['cmpn_3', '1', null], ['cmpn_4', '1', null]],
            array_map(static fn (array $r): array => [$r[0], (string) $r[1], $r[2]], $rows));
    }

    /** What a person turned back on after a reset, the figures alone do not pause again; what an agent changed since, they do. */
    public function testAfterAResetTheFiguresPauseOnlyWhatChangedSince(): void
    {
        $this->letEverythingRun();
        $this->turnedOn('campaigns/cmpn_1', 3);
        $this->turnedOn('campaigns/cmpn_2', 3);
        $this->turnedOn('campaigns/cmpn_3', 3);
        $check = fn (string $campaign): string => (string) $this->api()->check(['tool' => 'google_ads.set_budget', 'args' => ['campaign_id' => $campaign, 'amount' => 500], 'budgets' => [$campaign => 50], 'will_run' => true])['data']['decision'];
        self::assertSame('ask', $check('111'));
        $this->down = 503;
        self::assertSame(3, $this->api()->kill([], true)['data']['pauses']['counts']['pending']);
        $this->down = null;
        self::q('UPDATE 202_agent_guard_pauses SET next_try_at = ' . time() . ' WHERE object_id <> \'cmpn_3\' AND user_id = ' . self::USER);
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame('cancelled', self::statuses($this->api()->kill([], false)['data']['pauses'])['chatgpt_ads campaigns cmpn_3']);
        self::q('UPDATE 202_agent_guard_pauses SET killed_at = killed_at - 60 WHERE user_id = ' . self::USER);
        self::q('UPDATE 202_agent_guard_log SET created_ms = created_ms - 60000 WHERE user_id = ' . self::USER);
        $this->ads['campaigns/cmpn_1'] = $this->ads['campaigns/cmpn_2'] = 'active';
        $this->turnedOn('campaigns/cmpn_2', 0);
        self::assertSame('ask', $check('222'));

        $store = new GuardStore(new Connection(self::$db));
        self::assertTrue($store->setKilled(self::USER, true, 'guard: kill_cpa', time(), automatic: true));
        self::assertSame([self::USER], (new TouchedStore(new Connection(self::$db)))->due(time()), 'the cron job makes the list if the request does not');
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame(['chatgpt_ads campaigns cmpn_2' => 'paused', 'google_ads campaign 222' => 'by_hand'], self::statusesSorted($this->api()->get()['data']['pauses']));
        self::assertSame(['active', 'paused', 'active'], [$this->ads['campaigns/cmpn_1'], $this->ads['campaigns/cmpn_2'], $this->ads['campaigns/cmpn_3']]);

        // A person who turns it on wants it all.
        $this->api()->kill([], false);
        self::q('UPDATE 202_agent_guard_pauses SET killed_at = killed_at - 60 WHERE user_id = ' . self::USER);
        $all = self::statusesSorted($this->api()->kill([], true)['data']['pauses']);
        self::assertSame(['paused', 'paused', 'paused'], [$all['chatgpt_ads campaigns cmpn_1'], $all['chatgpt_ads campaigns cmpn_2'], $all['chatgpt_ads campaigns cmpn_3']]);
        self::assertSame('paused', $this->ads['campaigns/cmpn_3']);
    }

    public function testAChangeLetThroughAsTheSwitchGoesOnIsPausedToo(): void
    {
        $this->letEverythingRun();
        // Read and logged by its own request just before the switch was written, a moment after the switch's own time.
        $this->turnedOn('campaigns/cmpn_1', 0);
        (new GuardStore(new Connection(self::$db)))->setKilled(self::USER, true, 'a person', time() - 3);
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'paused'], self::statuses($this->api()->get()['data']['pauses']));
    }

    /** A person applying an agent's proposal: refused when the switch went on meanwhile, theirs to decide when it was on already. */
    public function testAProposalAppliedAroundTheSwitch(): void
    {
        $this->letEverythingRun();
        $path = '/ad-connections/' . self::$connection . '/campaigns/cmpn_1/activate';
        $apply = static fn (AgentGuardGate $gate): array => $gate->approved(self::USER, 'AI: Claude', 'POST', $path, ['ad-connections'], []);
        $applying = self::gate(self::PLAIN_KEY);
        self::assertFalse($applying->covers(self::USER), 'it has read the switch as off');
        $this->api()->kill([], true);
        try {
            $apply($applying);
            self::fail('applied as the switch went on');
        } catch (ConflictException $e) {
            self::assertSame(['reason' => 'kill_switch_on'], $e->getDetails());
        }
        self::assertSame([], self::lastLogged(), 'not made, so not logged');
        self::assertSame('1', (string) self::$db->query('SELECT IS_FREE_LOCK(' . self::str(self::lockName('p202_guard_')) . ')')->fetch_row()[0]);

        // Listed late, so it finds what was applied after the switch, and what the agent itself did before.
        $this->turnedOnBefore('campaigns/cmpn_1');
        $this->turnedOnBefore('campaigns/cmpn_2');
        self::q('UPDATE 202_agent_guard SET pauses_due = 1, killed_at = ' . (time() - 5) . ' WHERE user_id = ' . self::USER);
        $later = self::gate('');
        self::assertCount(1, $apply($later));
        $later->release(self::USER);
        self::assertSame(GuardStore::APPLIED_WHILE_KILLED, self::lastLogged()['note']);
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame(['chatgpt_ads campaigns cmpn_2' => 'paused'], self::statuses($this->api()->get()['data']['pauses']), 'the person wants cmpn_1 on');

        // For the next time, it is a change like the others.
        $this->api()->kill([], false);
        self::q('UPDATE 202_agent_guard_log SET created_ms = created_ms - 5000 WHERE user_id = ' . self::USER);
        self::assertSame(['chatgpt_ads campaigns cmpn_1', 'chatgpt_ads campaigns cmpn_2'], array_keys(self::statusesSorted($this->api()->kill([], true)['data']['pauses'])));
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> what came of it, the note it leaves, whether it is the person's decision */
    public static function outcomesOfAnApply(): array
    {
        return [
            'it ran' => ['ran', '', true],
            'it was on already' => ['unchanged', '; changed nothing: it was already so', true],
            'the answer was lost' => ['lost', '; ' . GuardStore::UNSURE . 'no answer', true],
            'the platform refused it' => ['refused', 'did not run: no payment method', false],
        ];
    }

    /** The switch went on a while ago, so an apply that starts now knew it. */
    private static function switchedOnEarlier(): void
    {
        foreach (['202_agent_guard', '202_agent_guard_pauses'] as $table) {
            self::q("UPDATE $table SET killed_at = killed_at - 5 WHERE user_id = " . self::USER);
        }
    }

    /** A person applies an agent's proposal, with the switch on. */
    private function personApplies(string $came, string $path, array $areas = ['ad-connections']): void
    {
        $gate = self::gate('');
        $ids = $gate->approved(self::USER, 'AI: Claude', 'POST', $path, $areas, []);
        self::assertCount(1, $ids);
        $why = ['lost' => new UpstreamUnavailableException('no answer', 60), 'refused' => new ValidationException('no payment method')][$came] ?? null;
        try {
            $gate->answered(self::USER, $ids, $gate->run(self::USER, $path, [], static fn (): array => $why === null ? ['data' => $came === 'unchanged' ? ['unchanged' => true] : []] : throw $why));
        } catch (UpstreamUnavailableException | ValidationException $e) {
            $gate->notRun(self::USER, $ids[0], $e);
        }
        $gate->release(self::USER);
    }

    /** A person's own write to $path, with $key ('' is signed in): what it answers, or what came of it. */
    private static function personDoes(string $path, string $key = '', array $body = [], ?\Throwable $why = null, mixed $answer = ['data' => []]): void
    {
        $sent = false;
        try {
            self::assertSame($answer, self::gate($key)->run(self::USER, $path, $body, static function () use (&$sent, $why, $answer): mixed {
                $sent = true;

                return $why === null ? $answer : throw $why;
            }));
            self::assertNull($why);
        } catch (\RuntimeException $e) {
            self::assertSame($why, $e);
        }
        self::assertTrue($sent);
    }

    /**
     * What a person turns on with the switch on stays on, whether the list
     * was made before or is made after, unless the platform did not take it.
     *
     * @dataProvider outcomesOfAnApply
     */
    public function testWhatAPersonAppliesWithTheSwitchOnIsLeftRunning(string $came, string $note, bool $theirs): void
    {
        $this->letEverythingRun();
        $path = '/ad-connections/' . self::$connection . '/campaigns/cmpn_1/activate';
        $this->turnedOn('campaigns/cmpn_1');
        $this->turnedOn('campaigns/cmpn_2');
        $this->down = 503;
        self::assertSame(2, $this->api()->kill([], true)['data']['pauses']['counts']['pending']);
        self::switchedOnEarlier();
        $this->down = null;
        $this->personApplies($came, $path);
        self::assertSame($theirs ? GuardStore::APPLIED_WHILE_KILLED . $note : $note, self::lastLogged()['note']);
        $left = $theirs ? 'cancelled' : 'pending';
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => $left, 'chatgpt_ads campaigns cmpn_2' => 'pending'], self::statusesSorted($this->api()->get()['data']['pauses']));
        self::q('UPDATE 202_agent_guard_pauses SET next_try_at = 1 WHERE next_try_at IS NOT NULL AND user_id = ' . self::USER);
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame([$theirs ? 'active' : 'paused', 'paused'], [$this->ads['campaigns/cmpn_1'], $this->ads['campaigns/cmpn_2']]);

        // The list was not made yet when the person applied it.
        self::q('DELETE FROM 202_agent_guard_pauses WHERE user_id = ' . self::USER);
        self::q("DELETE FROM 202_agent_guard_log WHERE source = 'approved' AND user_id = " . self::USER);
        $this->ads['campaigns/cmpn_1'] = $this->ads['campaigns/cmpn_2'] = 'active';
        self::q('UPDATE 202_agent_guard SET pauses_due = 1 WHERE user_id = ' . self::USER);
        $gate = self::gate('');
        $ids = $gate->approved(self::USER, 'AI: Claude', 'POST', $path, ['ad-connections'], []);
        match ($came) {
            'lost' => $gate->notRun(self::USER, $ids[0], new UpstreamUnavailableException('no answer', 60)),
            'refused' => $gate->notRun(self::USER, $ids[0], new ValidationException('no payment method')),
            default => $gate->answered(self::USER, $ids, ['data' => ['unchanged' => $came === 'unchanged']]),
        };
        $gate->release(self::USER);
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame([$theirs ? 'active' : 'paused', 'paused'], [$this->ads['campaigns/cmpn_1'], $this->ads['campaigns/cmpn_2']]);
    }

    /** With no proposal: on the page or with a key the limits do not cover. It is in no log, so the list is made first when it is not yet. */
    public function testWhatAPersonTurnsOnThemselvesIsLeftRunning(): void
    {
        $this->letEverythingRun();
        $path = '/ad-connections/' . self::$connection . '/campaigns/';
        foreach (['cmpn_1', 'cmpn_2', 'cmpn_3'] as $id) {
            $this->turnedOn('campaigns/' . $id);
        }
        $approval = str_repeat('e', 64);
        self::offerTest(self::USER, $approval);
        $this->agentDid('POST', '/ltv/offer-tests/publish', 'ltv', 1, ['approval' => $approval]);
        self::personDoes($path . 'cmpn_1/activate');
        self::assertNull($this->api()->get()['data']['pauses'], 'the switch is off');

        (new GuardStore(new Connection(self::$db)))->setKilled(self::USER, true, 'a person', time() - 5);
        self::personDoes($path . 'cmpn_1/activate', self::AI_KEY);
        self::assertFalse($this->api()->get()['data']['pauses']['listed'], 'an agent\'s own write lets nothing run');
        self::personDoes($path . 'cmpn_1/activate');
        self::assertSame(['listed' => true, 'pending' => 3, 'cancelled' => 1], array_intersect_key(
            $this->api()->get()['data']['pauses'] + $this->api()->get()['data']['pauses']['counts'],
            ['listed' => 1, 'pending' => 1, 'cancelled' => 1]
        ));
        self::personDoes('/ltv/offer-tests/publish', self::PLAIN_KEY, ['approval' => $approval]);
        self::personDoes($path . 'cmpn_2/template');
        self::personDoes($path . 'cmpn_2/pause');
        self::personDoes($path . 'cmpn_2/activate', '', [], null, null);
        self::personDoes($path . 'cmpn_2/activate', '', [], new UpstreamUnavailableException('not reached', 60, nothingDone: true));
        self::personDoes('/ad-connections/' . (self::$connection + 1) . '/campaigns/cmpn_2/activate');
        self::personDoes($path . 'cmpn_3/activate', '', [], new \Prosper202\AdPlatforms\AdPlatformUnavailable(\Prosper202\AdPlatforms\AdPlatformUnavailable::UNREACHABLE, 'no answer'));
        $this->pauses()->run(self::USER, microtime(true) + 5);
        $pauses = $this->api()->get()['data']['pauses'];
        self::assertSame([
            'chatgpt_ads campaigns cmpn_1' => 'cancelled', 'chatgpt_ads campaigns cmpn_2' => 'paused', 'chatgpt_ads campaigns cmpn_3' => 'cancelled',
            'prosper202 offer-test ' . $approval => 'cancelled',
        ], self::statusesSorted($pauses));
        self::assertStringContainsString('A person turned it on', (string) $pauses['items'][array_search('cmpn_1', array_column($pauses['items'], 'object_id'), true)]['detail']);
        self::assertSame('1', (string) self::$db->query('SELECT IS_FREE_LOCK(' . self::str(self::lockName('p202_guard_')) . ')')->fetch_row()[0]);
    }

    /** @return array<string, array{0: bool, 1: bool}> whether it applies an agent's proposal, and whether the switch goes on by itself */
    public static function writesUnderWay(): array
    {
        return ['applied, a person kills' => [true, false], 'applied, the figures trip it' => [true, true], 'the person\'s own' => [false, false]];
    }

    /**
     * Begun before the switch went on, so no decision against it: paused with the rest.
     *
     * @dataProvider writesUnderWay
     */
    public function testATurnOnUnderWayWhenTheSwitchGoesOnIsPaused(bool $applied, bool $automatic): void
    {
        $this->letEverythingRun();
        $path = '/ad-connections/' . self::$connection . '/campaigns/cmpn_1/activate';
        $this->turnedOn('campaigns/cmpn_1');
        $gate = self::gate('');
        $ids = $applied ? $gate->approved(self::USER, 'AI: Claude', 'POST', $path, ['ad-connections'], []) : [];
        $gate->run(self::USER, $path, [], static function () use ($automatic): array {
            self::assertTrue((new GuardStore(new Connection(self::$db)))->setKilled(self::USER, true, $automatic ? 'guard: kill_cpa' : 'a person', time(), $automatic));

            return ['data' => []];
        });
        $gate->answered(self::USER, $ids, ['data' => []]);
        $gate->release(self::USER);
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'paused'], self::statuses($this->api()->get()['data']['pauses']));

        // Nor is one whose request had begun when it went on, and only then wrote: the switch's time is a whole second, so any part of it may have been before.
        $this->api()->kill([], false);
        self::q('DELETE FROM 202_agent_guard_pauses WHERE user_id = ' . self::USER);
        $at = time();
        $begun = new AgentGuardGate(self::$db, '', self::USER, true, static fn (): array => [null, null], static fn (): int => $at * 1000 + 999);
        (new GuardStore(new Connection(self::$db)))->setKilled(self::USER, true, 'a person', $at);
        $begun->run(self::USER, $path, [], static fn (): array => ['data' => []]);
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'paused'], self::statuses($this->api()->get()['data']['pauses']));
    }

    /** The person's own write lands after the switch paused the same thing: it is paused once more, by the next run. */
    public function testWhatASwitchPausedUnderATurnOnUnderWayIsPausedAgain(): void
    {
        $this->letEverythingRun();
        $path = '/ad-connections/' . self::$connection . '/campaigns/cmpn_1/activate';
        $this->turnedOn('campaigns/cmpn_1');
        $this->turnedOn('campaigns/cmpn_2');
        $list = fn (): array => self::statusesSorted($this->api()->get()['data']['pauses']);
        $both = static fn (string $first): array => ['chatgpt_ads campaigns cmpn_1' => $first, 'chatgpt_ads campaigns cmpn_2' => 'paused'];
        $cases = ['ran' => [null, 'pending'], 'refused' => [new ValidationException('no payment method'), 'paused'], 'no answer' => [new UpstreamUnavailableException('no answer', 60), 'pending']];
        $earlier = time() - 3600;
        $changedAt = function (): array {
            $at = array_column($this->api()->get()['data']['pauses']['items'], 'changed_at', 'object_id');
            ksort($at);

            return $at;
        };
        foreach ($cases as $came => [$why, $then]) {
            $this->api()->kill([], false);
            self::q('DELETE FROM 202_agent_guard_pauses WHERE user_id = ' . self::USER);
            self::q('INSERT INTO 202_agent_guard_pauses (user_id, killed_at, platform, connection_id, level, object_id, changed_ms, status, updated_at) VALUES (' . self::USER
                . ", $earlier, 'chatgpt_ads', " . self::$connection . ", 'campaigns', 'cmpn_1', 1, 'paused', $earlier)");
            $agents = [];
            try {
                self::gate('')->run(self::USER, $path, [], function () use ($why, $list, $both, $changedAt, &$agents): array {
                    $this->api()->kill([], true);
                    self::assertSame($both('paused'), $list());
                    $agents = $changedAt();
                    $this->ads['campaigns/cmpn_1'] = 'active';

                    return $why === null ? ['data' => []] : throw $why;
                });
            } catch (UpstreamUnavailableException | ValidationException $e) {
                self::assertSame($why, $e);
            }
            self::assertSame($both($then), $list(), $came);
            self::assertCount(2, $agents);
            self::assertSame($agents, $changedAt(), 'the time shown is still that of the agent\'s change');
            self::assertSame([['paused']], self::$db->query('SELECT status FROM 202_agent_guard_pauses WHERE killed_at = ' . $earlier . ' AND user_id = ' . self::USER)->fetch_all(), 'an earlier list is history');
            self::assertSame('1', (string) self::$db->query('SELECT IS_USED_LOCK(' . self::str(self::lockName('p202_guard_')) . ') IS NULL')->fetch_row()[0]);
        }
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame([$both('paused'), 'paused'], [$list(), $this->ads['campaigns/cmpn_1']]);

        // The pause is still under way, and may have come before the turn-on: what it says is not written down.
        $this->api()->kill([], false);
        self::q('DELETE FROM 202_agent_guard_pauses WHERE user_id = ' . self::USER);
        $touched = new TouchedStore(new Connection(self::$db));
        $other = self::otherConnection();
        $at = time() * 1000;
        $gate = new AgentGuardGate(self::$db, '', self::USER, true, static fn (): array => [null, null], static fn (): int => $at, 0);
        try {
            $row = $gate->run(self::USER, $path, [], function () use ($other, $touched, $at): array {
                $this->down = 503;
                $this->api()->kill([], true);
                $this->down = null;
                // Changed by the agent in the very millisecond the turn-on ends.
                self::q("UPDATE 202_agent_guard_pauses SET next_try_at = 1, changed_ms = $at WHERE object_id = 'cmpn_1' AND user_id = " . self::USER);
                $other->query('SELECT GET_LOCK(' . self::str(self::lockName('p202_guard_')) . ', 0)');

                return (array) $touched->nextDue(self::USER, time() - 1);
            });
        } finally {
            $other->close();
            FreedLock::await(self::$db, self::lockName('p202_guard_'));
        }
        self::assertSame('cmpn_1', $row['object_id']);
        $touched->tried(self::USER, (int) $row['pause_id'], (int) $row['changed_ms'], TouchedStore::PAUSED, null, null, time());
        self::assertSame('pending', $list()['chatgpt_ads campaigns cmpn_1']);
        $this->ads['campaigns/cmpn_1'] = 'active';
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame(['paused', 'paused'], [$list()['chatgpt_ads campaigns cmpn_1'], $this->ads['campaigns/cmpn_1']]);
    }

    /** The first turn-on is still under way when the person, with the switch on, turns the same thing on again: the second is their decision. */
    public function testATurnOnWithTheSwitchOnStandsWhenAnOlderOneEndsAfterIt(): void
    {
        $this->letEverythingRun();
        $path = '/ad-connections/' . self::$connection . '/campaigns/cmpn_1/activate';
        $this->turnedOn('campaigns/cmpn_1');
        self::gate('')->run(self::USER, $path, [], function () use ($path): array {
            self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'paused'], self::statuses($this->api()->kill([], true)['data']['pauses']));
            self::switchedOnEarlier();
            self::personDoes($path);
            $this->ads['campaigns/cmpn_1'] = 'active';

            return ['data' => []];
        });
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame([['chatgpt_ads campaigns cmpn_1' => 'cancelled'], 'active'], [self::statuses($this->api()->get()['data']['pauses']), $this->ads['campaigns/cmpn_1']]);

        // The same for what could not be paused: nothing is left for the person to see to.
        self::q("UPDATE 202_agent_guard_pauses SET status = 'not_paused' WHERE user_id = " . self::USER);
        self::personDoes($path);
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'cancelled'], self::statuses($this->api()->get()['data']['pauses']));
    }

    /** Reset just as a turn-on that was under way is noted: what that switch paused is left as the reset left it. */
    public function testAResetSwitchPausesNothingAgain(): void
    {
        $this->letEverythingRun();
        $path = '/ad-connections/' . self::$connection . '/campaigns/cmpn_1/activate';
        $this->turnedOn('campaigns/cmpn_1');
        $touched = new TouchedStore(new Connection(self::$db));
        $first = strtotime($this->api()->kill([], true)['data']['pauses']['killed_at']);
        $row = static fn (int $killedAt): array => self::$db->query('SELECT status, changed_ms FROM 202_agent_guard_pauses WHERE user_id = ' . self::USER . ' AND killed_at = ' . $killedAt)->fetch_all();
        $paused = $row($first);
        self::assertSame('paused', $paused[0][0] ?? null);

        $this->api()->kill([], false);
        $touched->pauseAgain(self::USER, $first, $path, null, time());
        self::assertSame([$paused, []], [$row($first), $touched->due(time() + 60)], 'reset: nothing is due again');

        // On again, at another time: the first list is not this switch's.
        self::switchedOnEarlier();
        $this->api()->kill([], true);
        $touched->pauseAgain(self::USER, $first - 5, $path, null, time());
        self::assertSame($paused, $row($first - 5));
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'paused'], self::statuses($this->api()->get()['data']['pauses']));
    }

    /** Reset and turned on again while an apply that changes nothing is under way: the new switch lists once it has answered, and so does not list it. */
    public function testAnApplyThatChangedNothingIsNoChangeToASwitchTurnedOnMeanwhile(): void
    {
        $this->letEverythingRun();
        $path = '/ad-connections/' . self::$connection . '/campaigns/cmpn_1/activate';
        $this->api()->kill([], true);
        self::switchedOnEarlier();
        $gate = self::gate('');
        $ids = $gate->approved(self::USER, 'AI: Claude', 'POST', $path, ['ad-connections'], []);
        self::assertCount(1, $ids);
        // The apply began a minute before the second switch went on.
        self::q('UPDATE 202_agent_guard_log SET created_ms = created_ms - 60000 WHERE log_id = ' . $ids[0]);
        try {
            $answer = $gate->run(self::USER, $path, [], function (): array {
                $this->api()->kill([], false);
                (new GuardStore(new Connection(self::$db)))->setKilled(self::USER, true, 'a person', time());

                return ['data' => ['unchanged' => true]];
            });
            self::assertFalse($this->api()->get()['data']['pauses']['listed'], 'that switch lists once this write has answered');
            $gate->answered(self::USER, $ids, $answer);
        } finally {
            $gate->release(self::USER);
        }
        $this->pauses()->run(self::USER, microtime(true) + 5);
        $pauses = $this->api()->get()['data']['pauses'];
        self::assertSame([true, []], [$pauses['listed'], self::statuses($pauses)]);
    }

    /** Reset and turned on again while a person's write is under way: that switch's list is its own. */
    public function testASwitchTurnedOnAgainDuringATurnOnKeepsItsList(): void
    {
        $this->letEverythingRun();
        $this->turnedOn('campaigns/cmpn_1');
        $this->down = 503;
        $this->api()->kill([], true);
        $this->down = null;
        self::switchedOnEarlier();
        self::gate('')->run(self::USER, '/ad-connections/' . self::$connection . '/campaigns/cmpn_1/activate', [], function (): array {
            $this->api()->kill([], false);
            (new GuardStore(new Connection(self::$db)))->setKilled(self::USER, true, 'a person', time());

            return ['data' => []];
        });
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'paused'], self::statuses($this->api()->get()['data']['pauses']));
    }

    /** Turning on and pausing take turns, so neither undoes the other unseen; what cannot have its turn is not sent. */
    public function testAPersonsTurnOnTakesTurnsWithThePauses(): void
    {
        $this->letEverythingRun();
        $path = '/ad-connections/' . self::$connection . '/campaigns/cmpn_1/activate';
        $other = self::otherConnection();
        $free = static fn (): string => (string) $other->query('SELECT IS_FREE_LOCK(' . self::str(self::lockName('p202_guard_')) . ')')->fetch_row()[0];
        try {
            self::assertSame('1', self::gate('')->run(self::USER, $path, [], $free), 'the switch is off');
            $this->api()->kill([], true);
            self::switchedOnEarlier();
            self::assertSame('0', self::gate('')->run(self::USER, $path, [], $free));
            self::assertSame('1', self::gate('')->run(self::USER, str_replace('activate', 'pause', $path), [], $free), 'a pause waits for nobody');
            self::assertSame('1', $free());
            $failed = new ValidationException('no payment method');
            self::personDoes($path, '', [], $failed);
            self::assertSame('1', $free(), 'given back when it fails too');

            $other->query('SELECT GET_LOCK(' . self::str(self::lockName('p202_guard_')) . ', 0)');
            $sent = 0;
            try {
                self::gate('', 0, 0)->run(self::USER, $path, [], static function () use (&$sent): void {
                    $sent++;
                });
                self::fail('it did not wait for the pause');
            } catch (ConflictException $e) {
                self::assertSame(['conflict', 'agent_limits_busy', 0], [$e->errorCode(), $e->getDetails()['reason'] ?? null, $sent]);
                self::assertStringContainsString('so this was not turned on. Try it again in a minute.', $e->getMessage());
            }
        } finally {
            $other->close();
            FreedLock::await(self::$db, self::lockName('p202_guard_'));
        }
    }

    /** Turned on again without a reset (a second person, the command run twice): it stays the one that is on. */
    public function testTurningItOnTwiceIsOnce(): void
    {
        $this->letEverythingRun();
        $path = '/ad-connections/' . self::$connection . '/campaigns/';
        foreach (['cmpn_1', 'cmpn_2'] as $id) {
            $this->turnedOn('campaigns/' . $id);
        }
        $this->down = 503;
        $this->api()->kill([], true);
        $this->down = null;
        self::switchedOnEarlier();
        $before = $this->api()->get()['data'];
        $this->ads['campaigns/cmpn_1'] = 'active';
        self::personDoes($path . 'cmpn_1/activate');
        self::q('UPDATE 202_agent_guard_pauses SET next_try_at = 1 WHERE next_try_at IS NOT NULL AND user_id = ' . self::USER);
        $again = $this->api()->kill([], true)['data'];
        self::assertSame([$before['killed_at'], $before['pauses']['killed_at']], [$again['killed_at'], $again['pauses']['killed_at']]);
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'cancelled', 'chatgpt_ads campaigns cmpn_2' => 'paused'], self::statusesSorted($again['pauses']), 'it goes on with what is still to pause');
        self::assertSame('active', $this->ads['campaigns/cmpn_1']);

        // One from before 1.9.80 paused nothing, so turning it on again is what pauses.
        self::q('DELETE FROM 202_agent_guard_pauses WHERE user_id = ' . self::USER);
        self::q('UPDATE 202_agent_guard SET killed_at = killed_at - 60, pauses_due = 0 WHERE user_id = ' . self::USER);
        self::assertNull($this->api()->get()['data']['pauses']);
        $pauses = $this->api()->kill([], true)['data']['pauses'];
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'paused', 'chatgpt_ads campaigns cmpn_2' => 'paused'], self::statusesSorted($pauses));
    }

    /** A policy that lists no tool for a pause: with the switch on, an agent may make it all the same. */
    public function testWithTheSwitchOnAPauseThePolicyDoesNotListRuns(): void
    {
        $this->letEverythingRun();
        $policy = $this->api()->get()['data']['policy'];
        $policy['tools'] = array_intersect_key($policy['tools'], ['ad_campaign_pause' => 1, 'ad_campaign_activate' => 1]);
        $this->api()->put(['enabled' => true, 'applies_to' => 'ai_connections', 'policy' => $policy]);
        $ad = '/ad-connections/' . self::$connection;
        $pauses = [[$ad . '/campaigns/cmpn_1/pause', 'ad-connections'], [$ad . '/ad-groups/adg_1/pause', 'ad-connections'], [$ad . '/ads/ad_1/pause', 'ad-connections'],
            ['/maxx/experiments/exp_runningabcd1/pause', 'maxx'], ['/ltv/offer-tests/pause', 'ltv']];
        $refused = static function (string $path, string $area): ?string {
            $gate = self::gate();
            try {
                $gate->check(self::USER, 'POST', $path, $area, AgentGuardGate::DIRECT, true);
            } catch (GuardRefusedException $e) {
                return $e->errorCode();
            }
            $gate->release(self::USER);

            return null;
        };
        self::assertSame([null, 'guard_ask', 'guard_ask', 'guard_ask', 'guard_ask'], array_map(static fn (array $p): ?string => $refused(...$p), $pauses), 'off, the policy\'s default holds');
        $this->api()->kill([], true);
        self::assertSame([null, null, null, null, null], array_map(static fn (array $p): ?string => $refused(...$p), $pauses));
        self::assertSame('guard_denied', $refused($ad . '/ads/ad_1/activate', 'ad-connections'));
        // Asked first, the answer is the same, and a pause is no change to list.
        $check = $this->api()->check(['tool' => 'ad_pause', 'args' => ['object_id' => 'ad_1'], 'will_run' => true])['data'];
        self::assertSame(['allow', true, true], [$check['decision'], $check['may_run'], $check['logged_as_run']]);
        self::assertFalse($this->api()->check(['tool' => 'ad_activate', 'args' => ['object_id' => 'ad_1']])['data']['may_run']);
        $this->api()->kill([], false);
        self::assertSame([], $this->api()->kill([], true)['data']['pauses']['items']);
        // What the owner says to ask about, or never to do, stays so.
        $this->api()->put(['enabled' => true, 'applies_to' => 'ai_connections', 'policy' => ['tools' => ['ad_pause' => ['kind' => 'pause', 'action' => 'deny']] + $policy['tools']] + $policy]);
        self::assertSame('guard_denied', $refused($ad . '/ads/ad_1/pause', 'ad-connections'));
    }

    /** With the switch on it is what a write does that counts, not the kind the policy gives its tool. */
    public function testWithTheSwitchOnAPolicysKindLetsNothingElseThrough(): void
    {
        $this->letEverythingRun();
        $policy = $this->api()->get()['data']['policy'];
        foreach (['ad_campaign_activate' => 'pause', 'setup_change' => 'read', 'delete' => 'pause'] as $tool => $kind) {
            $policy['tools'][$tool] = ['kind' => $kind, 'action' => 'allow'];
        }
        $policy['tools']['google_ads.search'] = ['kind' => 'read', 'action' => 'allow'];
        $this->api()->put(['enabled' => true, 'applies_to' => 'ai_connections', 'policy' => $policy]);
        $writes = [['POST', '/ad-connections/' . self::$connection . '/campaigns/cmpn_1/activate', 'ad-connections'], ['POST', '/maxx/experiments/exp_runningabcd1/publish', 'maxx'],
            ['POST', '/campaigns', 'campaigns'], ['DELETE', '/campaigns/3', 'campaigns']];
        $answers = static fn (string $source): array => array_map(static function (array $w) use ($source): ?string {
            $gate = self::gate();
            try {
                $gate->check(self::USER, $w[0], $w[1], $w[2], $source, true);
                $gate->release(self::USER);

                return null;
            } catch (GuardRefusedException $e) {
                return $e->errorCode();
            }
        }, $writes);
        self::assertSame(array_fill(0, 4, null), $answers(AgentGuardGate::DIRECT));
        $this->api()->kill([], true);
        foreach ([AgentGuardGate::DIRECT, AgentGuardGate::STAGED, AgentGuardGate::APPLY] as $source) {
            self::assertSame(array_fill(0, 4, 'guard_denied'), $answers($source), $source);
        }
        self::assertTrue($this->api()->check(['tool' => 'google_ads.search', 'args' => []])['data']['may_run'], 'what a call elsewhere does is the policy\'s to say');
        self::assertFalse($this->api()->check(['tool' => 'ad_campaign_activate', 'args' => []])['data']['may_run'], 'a check of a write here is answered as the write is');
    }

    /** A change made and a later question about the same campaign are one line, at the later time, which a trip after a reset goes by. */
    public function testAQuestionAfterAChangeIsNoLaterChange(): void
    {
        $this->letEverythingRun();
        $check = fn (float $amount, array $more): string => (string) $this->api()->check(['tool' => 'google_ads.set_budget', 'args' => ['campaign_id' => '111', 'amount' => $amount], 'budgets' => ['111' => 50]] + $more)['data']['decision'];
        self::assertSame('allow', $check(51, ['will_run' => true]));
        self::q('UPDATE 202_agent_guard_log SET created_ms = created_ms - 60000 WHERE user_id = ' . self::USER);
        self::assertSame('ask', $check(500, []));
        $pauses = $this->api()->kill([], true)['data']['pauses'];
        self::assertSame([['google_ads campaign 111' => 'by_hand'], null], [self::statuses($pauses), $pauses['items'][0]['detail']]);
        $this->api()->kill([], false);
        self::q('UPDATE 202_agent_guard_pauses SET killed_at = killed_at - 60 WHERE user_id = ' . self::USER);
        (new GuardStore(new Connection(self::$db)))->setKilled(self::USER, true, 'guard: kill_cpa', time(), automatic: true);
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame([], $this->api()->get()['data']['pauses']['items'] ?? null);
    }

    /** Applying anything else with the switch on neither gives a reason to pause it nor takes away the agent's. */
    public function testAnotherChangeAPersonAppliesWithTheSwitchOnDecidesNothing(): void
    {
        $this->letEverythingRun();
        $ad = '/ad-connections/' . self::$connection . '/campaigns/';
        $this->turnedOn('campaigns/cmpn_1');
        $this->agentDid('POST', '/maxx/experiments/exp_runningabcd1/publish', 'maxx');
        (new GuardStore(new Connection(self::$db)))->setKilled(self::USER, true, 'a person', time() - 5);
        $this->personApplies('ran', $ad . 'cmpn_1/template');
        $this->personApplies('ran', $ad . 'cmpn_2/template');
        $delete = self::gate('');
        $ids = $delete->approved(self::USER, 'AI: Claude', 'DELETE', '/maxx/experiments/exp_runningabcd1', ['maxx'], []);
        $delete->notRun(self::USER, $ids[0], new WriteCommittedException('Maxx experiment exp_runningabcd1', null, 'its answer did not arrive'));
        $delete->release(self::USER);
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame(['chatgpt_ads campaigns cmpn_1' => 'paused', 'maxx experiment exp_runningabcd1' => 'paused'], self::statusesSorted($this->api()->get()['data']['pauses']));
        self::assertSame('active', $this->ads['campaigns/cmpn_2']);
    }

    /** What a person turned on during one switch, the figures do not pause at the next; what an agent changed after that, they do. */
    public function testTheFiguresLeaveWhatAPersonAppliedDuringAnEarlierSwitch(): void
    {
        $this->letEverythingRun();
        $ad = '/ad-connections/' . self::$connection . '/campaigns/';
        $this->api()->kill([], true);
        self::switchedOnEarlier();
        $this->personApplies('ran', $ad . 'cmpn_1/activate');
        $this->personApplies('ran', $ad . 'cmpn_2/activate');
        $this->personApplies('ran', $ad . 'cmpn_3/template');
        $this->api()->kill([], false);
        self::q('UPDATE 202_agent_guard_log SET created_ms = created_ms - 60000 WHERE user_id = ' . self::USER);
        $this->turnedOn('campaigns/cmpn_2', 0);
        self::assertTrue((new GuardStore(new Connection(self::$db)))->setKilled(self::USER, true, 'guard: kill_cpa', time(), automatic: true));
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame(['chatgpt_ads campaigns cmpn_2' => 'paused'], self::statuses($this->api()->get()['data']['pauses']));
        self::assertSame('active', $this->ads['campaigns/cmpn_1']);

        // A person who turns it on wants it all; what was on already when they applied it, no agent changed.
        self::switchedOnEarlier();
        $this->personApplies('unchanged', $ad . 'cmpn_4/activate');
        $this->api()->kill([], false);
        self::q('UPDATE 202_agent_guard_log SET created_ms = created_ms - 60000 WHERE user_id = ' . self::USER);
        self::assertSame(['chatgpt_ads campaigns cmpn_1', 'chatgpt_ads campaigns cmpn_2', 'chatgpt_ads campaigns cmpn_3'], array_keys(self::statusesSorted($this->api()->kill([], true)['data']['pauses'])));
    }

    /** One thing at a time, so what a person applies comes wholly before or after it. */
    public function testEachPauseHoldsTheLockAnApplyTakes(): void
    {
        $this->letEverythingRun();
        $this->turnedOn('campaigns/cmpn_1');
        $other = self::otherConnection();
        $held = [];
        $this->before = static function (string $request) use (&$held, $other): void {
            $held[] = $request . ' ' . (string) $other->query('SELECT IS_FREE_LOCK(' . self::str(self::lockName('p202_guard_')) . ')')->fetch_row()[0];
        };
        try {
            $this->api()->kill([], true);
            self::assertSame(['GET campaigns/cmpn_1 0', 'POST campaigns/cmpn_1/pause 0'], $held);
            self::assertSame('1', (string) $other->query('SELECT IS_FREE_LOCK(' . self::str(self::lockName('p202_guard_')) . ')')->fetch_row()[0]);
        } finally {
            $other->close();
        }
    }

    /** Limits saved as a dry run and then switched off: the switch still refuses, and still lets a pause run. */
    public function testASwitchedOffDryRunDoesNotStopThePauses(): void
    {
        $this->letEverythingRun();
        $policy = ['mode' => 'dry_run'] + $this->api()->get()['data']['policy'];
        $this->api()->put(['enabled' => false, 'applies_to' => 'ai_connections', 'policy' => $policy]);
        $this->api()->kill([], true);
        $agent = self::gate();
        $ad = '/ad-connections/' . self::$connection . '/campaigns/cmpn_1/';
        self::assertIsInt($agent->check(self::USER, 'POST', $ad . 'pause', 'ad-connections', AgentGuardGate::DIRECT, true));
        $agent->release(self::USER);
        try {
            self::gate()->check(self::USER, 'POST', $ad . 'activate', 'ad-connections', AgentGuardGate::DIRECT, true);
            self::fail('turned on with the kill switch on');
        } catch (GuardRefusedException $e) {
            self::assertStringContainsString('The kill switch is on.', $e->getMessage());
        }
        $check = fn (string $tool): array => array_intersect_key(
            $this->api()->check(['tool' => $tool, 'args' => ['object_id' => 'cmpn_1']])['data'],
            ['decision' => 1, 'may_run' => 1, 'mode' => 1]
        );
        self::assertSame(['decision' => 'allow', 'may_run' => true, 'mode' => 'enforce'], $check('ad_campaign_pause'));
        self::assertSame(['decision' => 'deny', 'may_run' => false, 'mode' => 'enforce'], $check('ad_campaign_activate'));
        // On, a dry run stays one: nothing runs, a pause included.
        $this->api()->put(['enabled' => true, 'applies_to' => 'ai_connections', 'policy' => $policy]);
        self::assertSame(['decision' => 'allow', 'may_run' => false, 'mode' => 'dry_run'], $check('ad_campaign_pause'));
    }

    /** @return array<string, array{0: array<string, array<string, string>>}> */
    public static function maxxRules(): array
    {
        return ['as saved first' => [[]], 'a rule of its own' => [['maxx.write' => ['kind' => 'other', 'action' => 'check'], 'ltv.write' => ['kind' => 'other', 'action' => 'check']]]];
    }

    /**
     * An experiment and an offer test are paused under their area's tool,
     * whose kind says nothing of pausing: the switch lets those run too.
     *
     * @dataProvider maxxRules
     */
    public function testAnAgentMayPauseAnExperimentAndAnOfferTestWithTheSwitchOn(array $rules): void
    {
        $this->letEverythingRun();
        $policy = $this->api()->get()['data']['policy'];
        $this->api()->put(['enabled' => true, 'applies_to' => 'ai_connections', 'policy' => ['tools' => $policy['tools'] + $rules] + $policy]);
        $this->api()->kill([], true);
        foreach ([['/maxx/experiments/exp_runningabcd1/pause', 'maxx'], ['/ltv/offer-tests/pause', 'ltv']] as [$path, $area]) {
            $gate = self::gate();
            self::assertIsInt($gate->check(self::USER, 'POST', $path, $area, AgentGuardGate::DIRECT, true), $path);
            $gate->release(self::USER);
            self::assertSame(['other', 'allow', '1'], array_map('strval', array_values(array_intersect_key(self::lastLogged(), ['kind' => 1, 'decision' => 1, 'executed' => 1]))));
        }
        foreach ([['/maxx/experiments/exp_draftabcd123/publish', 'maxx'], ['/ltv/offer-tests/publish', 'ltv'], ['/maxx/experiments/exp_draftabcd123/pause/x', 'maxx']] as [$path, $area]) {
            try {
                self::gate()->check(self::USER, 'POST', $path, $area, AgentGuardGate::DIRECT, true);
                self::fail($path . ' ran with the kill switch on');
            } catch (GuardRefusedException $e) {
                self::assertStringContainsString('The kill switch is on.', $e->getMessage());
            }
        }
    }

    /** The one Google Ads change Prosper202 makes, which it cannot take back: listed for a person. */
    public function testGoogleAdsLocationBidsAreListedForAPerson(): void
    {
        $this->letEverythingRun();
        $this->api()->put(['enabled' => false, 'applies_to' => 'ai_connections', 'policy' => Policy::starting('USD')]);
        $this->agentDid('POST', '/destinations/77/google-ads/geo-bids', 'destinations');
        $gate = self::gate();
        self::assertNull($gate->check(self::USER, 'POST', '/destinations/77/test', 'destinations', AgentGuardGate::DIRECT, true), 'nothing else of a destination is');
        self::assertSame(['google_ads location-bids 77' => 'by_hand'], self::statuses($this->api()->kill([], true)['data']['pauses']));
        self::assertSame([], $this->sent);
    }

    /** A write of the agent's from before the switch, which is on now. */
    private function turnedOnBefore(string $object): void
    {
        $policy = Policy::starting('USD');
        $path = '/ad-connections/' . self::$connection . "/$object/activate";
        (new GuardStore(new Connection(self::$db)))->recordUnlimited(self::USER, (time() - 3600) * 1000, 'AI: Claude', AgentGuardGate::DIRECT, 'POST', $path,
            \Prosper202\AgentGuard\RouteTool::of('POST', $path, 'ad-connections', $policy), $policy);
    }

    public function testAResetBeforeTheListIsMadeLeavesEverythingRunning(): void
    {
        $this->letEverythingRun();
        $this->turnedOn('campaigns/cmpn_1');
        $store = new GuardStore(new Connection(self::$db));
        $store->setKilled(self::USER, true, 'a person', time());
        $switch = $store->killSwitch(self::USER);
        self::assertNotNull($switch);
        // It waits for the guard's lock here, and a person resets it meanwhile.
        $this->api()->kill([], false);
        (new TouchedStore(new Connection(self::$db)))->begin(self::USER, $switch, time());
        $this->pauses()->run(self::USER, microtime(true) + 5);
        self::assertSame([null, [], 'active'], [$this->api()->get()['data']['pauses'], $this->sent, $this->ads['campaigns/cmpn_1']]);
    }

    public function testAnExperimentSomeoneIsChangingIsReadAgainAndThenTriedLater(): void
    {
        $this->letEverythingRun();
        $this->agentDid('POST', '/maxx/experiments/exp_runningabcd1/publish', 'maxx');
        $this->conflicts = 2;
        self::assertSame(['maxx experiment exp_runningabcd1' => 'paused'], self::statuses($this->api()->kill([], true)['data']['pauses']));
        self::assertSame('paused', $this->experiments['exp_runningabcd1']);

        $this->api()->kill([], false);
        self::q('DELETE FROM 202_agent_guard_pauses WHERE user_id = ' . self::USER);
        $this->experiments['exp_runningabcd1'] = 'running';
        $this->conflicts = 99;
        $pauses = $this->api()->kill([], true)['data']['pauses'];
        self::assertSame(['maxx experiment exp_runningabcd1' => 'pending'], self::statuses($pauses));
        self::assertStringContainsString('being changed at Maxx', (string) $pauses['items'][0]['detail']);
    }

    public function testOldListsGoWithTheLogTheyWereMadeFrom(): void
    {
        $this->letEverythingRun();
        $old = time() - 91 * 86400;
        foreach ([[self::USER, $old], [self::USER, $old + 2 * 86400], [self::OTHER, $old]] as [$user, $at]) {
            self::q("INSERT INTO 202_agent_guard_pauses (user_id, killed_at, platform, connection_id, level, object_id, changed_ms, status, updated_at) VALUES ($user, $at, 'another', 0, 'campaign', 'x', 1, 'by_hand', $at)");
        }
        $this->api()->kill([], true);
        $left = self::$db->query('SELECT user_id, killed_at FROM 202_agent_guard_pauses WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ') ORDER BY user_id')->fetch_all();
        self::assertSame([[self::USER, $old + 2 * 86400], [self::OTHER, $old]], array_map(static fn (array $r): array => [(int) $r[0], (int) $r[1]], $left));
    }
}
