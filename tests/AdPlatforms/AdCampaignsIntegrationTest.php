<?php

declare(strict_types=1);

namespace Tests\AdPlatforms;

use Api\V3\Controllers\AdCampaignsController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\TooManyRequestsException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use Api\V3\HttpException;
use PHPUnit\Framework\TestCase;
use Prosper202\AdPlatforms\AdConnectionInputException;
use Prosper202\AdPlatforms\AdConnectionStore;
use Prosper202\AdPlatforms\AdPlatformUnavailable;
use Prosper202\AdPlatforms\OpenAiAds\AdvertiserApi;
use Prosper202\AdPlatforms\OpenAiAds\OpenAiAdsCampaigns;
use Prosper202\AdPlatforms\OpenAiAds\OpenAiAdsConnections;
use Prosper202\AdPlatforms\OpenAiAds\TrackingTemplate;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Setup\ChatGptAdsSource;
use Tests\Apps\Android\AndroidDatabase;

/**
 * A ChatGPT Ads connection's campaigns against a real server, with OpenAI's
 * Advertiser API stubbed at the transport (tests/fixtures/openai-ads): what
 * a read shows, that every write sends what it says and a dry run sends
 * nothing, the event settings merge, spend by the account's own days, and
 * OpenAI's failures answered as the ad connections answer them.
 *
 * @group integration
 */
final class AdCampaignsIntegrationTest extends TestCase
{
    use AndroidDatabase {
        setUp as private databaseSetUp;
    }

    private const KEY = 'sk-ads-live-Z9q7Xc2Vb8Nm4Lk1';

    /** @var list<array{method: string, url: string, route: string, body: mixed}> */
    private array $requests = [];
    /** @var array<string, array<string, mixed>|callable(): array<string, mixed>> answers by "METHOD path", before the model */
    private array $routes = [];
    /** @var array<string, mixed> cmpn_101 as the stand-in holds it: a write changes it, a read answers it */
    private array $campaign = [];
    /** @var array<string, array<string, mixed>> ad groups by id, each with the campaign it is in under _campaign */
    private array $adGroups = [];
    /** @var list<list<string>> the headers of each request */
    private array $headers = [];

    protected function setUp(): void
    {
        $this->databaseSetUp();
        self::$db->query('TRUNCATE TABLE 202_ad_connections');
        self::fixture('DELETE FROM 202_users_pref WHERE user_id IN (1, 2)');
        self::fixture("INSERT INTO 202_users_pref SET user_id=1, user_account_currency='USD'");
        $this->requests = [];
        $this->headers = [];
        $this->adGroups = [
            'adgrp_1' => self::adGroup('adgrp_1', 'cmpn_101', ['billing_event_type' => 'click', 'target_strategy' => 'target_cpa', 'target_micros' => 30_000_000,
                'custom_audience_bid_multipliers' => [['custom_audience_id' => 'aud_9', 'bid_multiplier_micros' => 1_500_000]]], ['budget trips', 'cheap flights']),
            'adgrp_2' => self::adGroup('adgrp_2', 'cmpn_101', ['billing_event_type' => 'click', 'strategy' => 'fixed_bid', 'max_bid_micros' => 900_000], ['family travel']),
            'adgrp_9' => self::adGroup('adgrp_9', 'cmpn_999', ['billing_event_type' => 'impression', 'strategy' => 'automated_bid'], ['other']),
        ];
        $this->campaign = (array) json_decode(self::answer('campaign.json'), true);
        $this->campaign['end_time'] = null;
        $this->routes = [
            'GET ad_account' => ['body' => self::answer('ad_account.json')],
            'GET campaigns' => ['body' => self::answer('campaigns_list.json')],
            'GET ads/ad_301' => ['body' => self::answer('ad.json')],
            'GET ad_account/insights' => ['body' => self::answer('insights_campaigns.json')],
        ];
    }

    private static function answer(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/fixtures/openai-ads/' . $name);
    }

    private function api(): AdvertiserApi
    {
        $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.20'], '203.0.113.0/24');
        $transport = function (array $options): array {
            $url = (string) $options[CURLOPT_URL];
            $method = isset($options[CURLOPT_POSTFIELDS]) && !($options[CURLOPT_HTTPGET] ?? false) ? 'POST' : 'GET';
            $route = $method . ' ' . ltrim((string) parse_url(substr($url, strlen(AdvertiserApi::BASE) - 1), PHP_URL_PATH), '/');
            $this->requests[] = ['method' => $method, 'url' => $url, 'route' => $route, 'body' => $method === 'POST' ? json_decode((string) $options[CURLOPT_POSTFIELDS], true) : null];
            $this->headers[] = (array) ($options[CURLOPT_HTTPHEADER] ?? []);
            if (str_starts_with($route, 'GET ad_groups') || str_starts_with($route, 'POST ad_groups')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $answer = $this->routes[$route] ?? $this->adGroupModel($route, $this->requests[array_key_last($this->requests)]['body'], $query);

                return (is_callable($answer) ? $answer() : $answer) + ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.20', 'location' => null, 'body' => '{}'];
            }
            $answer = $this->routes[$route] ?? $this->model($route, $this->requests[array_key_last($this->requests)]['body']);
            if (is_callable($answer)) {
                $answer = $answer();
            }

            return $answer + ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.20', 'location' => null, 'body' => '{}'];
        };

        return new AdvertiserApi(new WebhookSender($guard, $transport));
    }

    /**
     * cmpn_101 as OpenAI keeps it: pause and activate set its status, an update takes the fields sent.
     *
     * @return array<string, mixed>
     */
    private function model(string $route, mixed $body): array
    {
        if ($route === 'POST campaigns/cmpn_101/pause' || $route === 'POST campaigns/cmpn_101/activate') {
            $this->campaign['status'] = str_ends_with($route, 'pause') ? 'paused' : 'active';
        } elseif ($route === 'POST campaigns/cmpn_101' && is_array($body)) {
            // As the live API answered on 2026-11-17: OpenAI adds oppref itself and refuses a template that sets it.
            parse_str((string) ($body['landing_page_configuration']['query_string_template'] ?? ''), $query);
            if (array_key_exists('oppref', $query)) {
                return ['status' => 400, 'body' => '{"error":{"message":"Invalid landing_page_configuration.query_string_template: landing page query string template contains reserved query parameter(s): [\'oppref\']"}}'];
            }
            $this->campaign = array_replace($this->campaign, $body);
        } elseif ($route !== 'GET campaigns/cmpn_101') {
            return ['status' => 404, 'body' => '{"error":{"message":"Not found"}}'];
        }

        return ['body' => (string) json_encode($this->campaign)];
    }

    /**
     * @param array<string, mixed> $bidding
     * @param list<string> $hints
     * @return array<string, mixed>
     */
    private static function adGroup(string $id, string $campaign, array $bidding, array $hints): array
    {
        return ['id' => $id, '_campaign' => $campaign, 'name' => 'Group ' . $id, 'status' => 'active', 'context_hints' => $hints, 'bidding_config' => $bidding,
            'landing_page_configuration' => ['query_string_template' => 'utm_source=chatgpt&utm_content={ad_id}'], 'serving_issues' => []];
    }

    /**
     * Ad groups as OpenAI keeps them: an update takes the fields sent (bidding_config whole, as target_strategy
     * once a target strategy is sent), a list filters by campaign, a create makes adgrp_new.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function adGroupModel(string $route, mixed $body, array $query): array
    {
        $public = static fn (array $g): array => array_diff_key($g, ['_campaign' => true]);
        if ($route === 'GET ad_groups') {
            $rows = array_values(array_filter($this->adGroups, static fn (array $g): bool => $g['_campaign'] === ($query['campaign_id'] ?? null)));

            return ['body' => (string) json_encode(['data' => array_map($public, $rows), 'has_more' => false, 'last_id' => null])];
        }
        if ($route === 'POST ad_groups' && is_array($body)) {
            $bidding = $body['bidding_config'];
            if (in_array($bidding['strategy'] ?? null, ['target_cpa', 'target_cpc'], true)) {
                $bidding['target_strategy'] = $bidding['strategy'];
                unset($bidding['strategy']);
            }
            $this->adGroups['adgrp_new'] = ['id' => 'adgrp_new', '_campaign' => $body['campaign_id'], 'serving_issues' => []] + array_diff_key($body, ['campaign_id' => true]);
            $this->adGroups['adgrp_new']['bidding_config'] = $bidding;

            return ['body' => (string) json_encode($public($this->adGroups['adgrp_new']))];
        }
        $id = explode('/', $route)[1] ?? '';
        if (!isset($this->adGroups[$id])) {
            return ['status' => 404, 'body' => '{"error":{"message":"Not found"}}'];
        }
        if (str_starts_with($route, 'POST') && is_array($body)) {
            if (isset($body['bidding_config'])) {
                $bidding = $body['bidding_config'];
                $bidding['target_strategy'] = $bidding['strategy'];
                unset($bidding['strategy']);
                $body['bidding_config'] = $bidding;
            }
            $this->adGroups[$id] = array_replace($this->adGroups[$id], $body);
        }

        return ['body' => (string) json_encode($public($this->adGroups[$id]))];
    }

    private function campaigns(): OpenAiAdsCampaigns
    {
        return new OpenAiAdsCampaigns(new AdConnectionStore(new Connection(self::$db)), $this->api());
    }

    private function connect(): int
    {
        $store = new AdConnectionStore(new Connection(self::$db));
        $id = (int) (new OpenAiAdsConnections($store, $this->api(), new DestinationStore(new Connection(self::$db)), str_repeat('a', 64)))
            ->connect(1, self::KEY, null, 1)['connection_id'];
        $this->requests = [];

        return $id;
    }

    /** @return list<array{method: string, url: string, route: string, body: mixed}> */
    private function writes(): array
    {
        return array_values(array_filter($this->requests, static fn (array $r): bool => $r['method'] === 'POST'));
    }

    public function testAListShowsStatusBudgetAndServingIssuesAndPages(): void
    {
        $id = $this->connect();
        $page = $this->campaigns()->list(1, $id, 'campaigns', null, 50, null);

        self::assertStringContainsString('campaigns?include[]=serving_issues&limit=50', $this->requests[0]['url']);
        self::assertSame(['cmpn_101', 'cmpn_102'], array_column($page['data'], 'id'));
        self::assertSame(['active', 'paused'], array_column($page['data'], 'status'));
        self::assertSame(['campaign_not_active'], $page['data'][1]['serving_issues']);
        self::assertSame(25000000, $page['data'][0]['budget']['daily_spend_limit_micros']);
        self::assertSame([true, 'cmpn_102'], [$page['has_more'], $page['after']]);

        $this->routes['GET ad_groups'] = ['body' => '{"object":"list","data":[],"first_id":null,"last_id":null,"has_more":false}'];
        self::assertSame([], $this->campaigns()->list(1, $id, 'ad-groups', 'cmpn_101', 10, 'adgrp_9')['data']);
        self::assertStringContainsString('ad_groups?include[]=serving_issues&limit=10&campaign_id=cmpn_101&after=adgrp_9', $this->requests[1]['url']);
        self::assertNull($this->campaigns()->list(2, $id, 'campaigns', null, 10, null), 'another account\'s connection');
    }

    public function testAnAdShowsItsReviewStatusAndReason(): void
    {
        $ad = $this->campaigns()->get(1, $this->connect(), 'ads', 'ad_301');

        self::assertSame(['rejected', 'landing_page_unavailable', ['review_not_approved']], [$ad['review_status'], $ad['review_reason'], $ad['serving_issues']]);
    }

    public function testPauseSendsTheActionAndADryRunSendsNothing(): void
    {
        $id = $this->connect();
        $preview = $this->campaigns()->setStatus(1, $id, 'campaigns', 'cmpn_101', 'pause', true);
        self::assertSame(['from' => 'active', 'to' => 'paused'], $preview['change']['status']);
        self::assertTrue($preview['dry_run']);
        self::assertSame([], $this->writes(), 'a dry run writes nothing');

        $done = $this->campaigns()->setStatus(1, $id, 'campaigns', 'cmpn_101', 'pause', false);
        self::assertSame(['POST campaigns/cmpn_101/pause'], array_column($this->writes(), 'route'));
        self::assertSame('paused', $done['record']['status']);
    }

    public function testTheTemplateDefaultsToTheGetLinksOneAndIsChecked(): void
    {
        $id = $this->connect();
        $this->campaigns()->setTemplate(1, $id, 'campaigns', 'cmpn_101', null, false);

        self::assertSame(['landing_page_configuration' => ['query_string_template' => TrackingTemplate::default()]], $this->writes()[0]['body']);
        self::assertSame(ChatGptAdsSource::TEMPLATE, TrackingTemplate::default(), 'the push and Get Links hand out one template');
        self::assertSame([], ChatGptAdsSource::reservedKeysIn(TrackingTemplate::default()), 'OpenAI refuses a template that sets oppref');
        self::assertSame(TrackingTemplate::default(), $this->campaign['landing_page_configuration']['query_string_template'], 'the stand-in took it');
        foreach (['a b=1', str_repeat('a', 2049), "x=1\ty=2", 'x=1#frag'] as $bad) {
            try {
                $this->campaigns()->setTemplate(1, $id, 'campaigns', 'cmpn_101', $bad, false);
                self::fail('a template OpenAI would refuse was sent: ' . substr($bad, 0, 20));
            } catch (AdConnectionInputException $e) {
                self::assertSame('template', $e->field);
            }
        }
        self::assertCount(1, $this->writes());
    }

    /**
     * OpenAI adds its click id, oppref, to the ad's URL and answers 400 to a template that sets it, so a template
     * naming it as a key is refused here, naming why, before OpenAI is asked; {oppref} as another key's value is
     * not a reserved key.
     */
    public function testATemplateSettingOpprefIsRefusedBeforeOpenAiIsAsked(): void
    {
        $id = $this->connect();
        foreach (['utm_source=chatgpt&oppref={oppref}', 'oppref', '?oppref=1', 'a=1&%6Fppref=x', 'oppref=1&b=2&oppref=3'] as $bad) {
            try {
                $this->campaigns()->setTemplate(1, $id, 'campaigns', 'cmpn_101', $bad, false);
                self::fail('a template setting oppref was sent: ' . $bad);
            } catch (AdConnectionInputException $e) {
                self::assertSame('template', $e->field);
                self::assertSame('', $e->platform, 'refused for the request, not by OpenAI: ' . $bad);
                self::assertStringContainsString('must not set oppref: OpenAI adds its click id (oppref)', $e->getMessage());
            }
            try {
                $this->campaigns()->setTemplate(1, $id, 'campaigns', 'cmpn_101', $bad, true);
                self::fail('a dry run previewed a template setting oppref: ' . $bad);
            } catch (AdConnectionInputException $e) {
                self::assertSame('template', $e->field);
            }
        }
        self::assertSame([], $this->requests, 'nothing reached OpenAI, not even a read');

        foreach (['ref={oppref}', 'xoppref=1', 'oppref_x=1', 'a=oppref'] as $good) {
            $done = $this->campaigns()->setTemplate(1, $id, 'campaigns', 'cmpn_101', $good, false);
            self::assertSame($good, $done['record']['query_string_template']);
        }
    }

    public function testEventSettingsAreAddedToTheOnesTheCampaignHas(): void
    {
        $id = $this->connect();
        $preview = $this->campaigns()->attachEventSettings(1, $id, 'cmpn_101', ['ces_200', 'ces_100'], true);
        self::assertSame(['from' => ['ces_100'], 'to' => ['ces_100', 'ces_200']], $preview['change']['conversion_event_setting_ids']);
        self::assertSame([], $this->writes());

        $this->campaigns()->attachEventSettings(1, $id, 'cmpn_101', ['ces_200'], false);
        self::assertSame([['conversion_event_setting_ids' => ['ces_100', 'ces_200']]], array_column($this->writes(), 'body'), 'read, merge, write: the one it had is kept');

        $same = $this->campaigns()->attachEventSettings(1, $id, 'cmpn_101', ['ces_100'], false);
        self::assertTrue($same['unchanged']);
        self::assertFalse($same['dry_run'], 'nothing to send is not a dry run');
        self::assertCount(1, $this->writes(), 'nothing to add: nothing sent');

        try {
            $this->campaigns()->attachEventSettings(1, $id, 'cmpn_101', [], false);
            self::fail('attached nothing without saying so');
        } catch (AdConnectionInputException $e) {
            self::assertStringContainsString('Setup has made no event settings', $e->getMessage());
        }
        (new AdConnectionStore(new Connection(self::$db)))->mergeSetup(1, $id, ['event_settings' => ['lead_created' => ['id' => 'ces_300', 'name' => 'Leads', 'how' => 'created']]], 2);
        $this->campaigns()->attachEventSettings(1, $id, 'cmpn_101', [], false);
        self::assertSame(['conversion_event_setting_ids' => ['ces_100', 'ces_200', 'ces_300']], $this->writes()[1]['body'], 'the ones setup made, besides what it has');
    }

    public function testIdsThatAreNotOpenAisNeverReachARequestPath(): void
    {
        $id = $this->connect();
        foreach (['../ad_account', 'cmpn_1/archive', 'cmpn_1?x=1', '', 'CMPN_1'] as $bad) {
            try {
                $this->campaigns()->setStatus(1, $id, 'campaigns', $bad, 'pause', false);
                self::fail('sent ' . $bad);
            } catch (AdConnectionInputException $e) {
                self::assertSame('id', $e->field);
            }
        }
        self::assertSame([], $this->requests);
    }

    /**
     * What the API answers for each of OpenAI's failures, read and write alike: an object the account does not have
     * is a 404 and a refused key a 422 naming api_key; OpenAI not reached is a 503 and its limit a 429, both with
     * Retry-After, and an answer that is not OpenAI's documented shape a 502, as the connection's own calls answer.
     */
    public function testOpenAisFailuresAnswerAsTheConnectionsDo(): void
    {
        $id = $this->connect();
        $controller = new AdCampaignsController(self::$db, 1, $this->api());
        $calls = [
            'get' => fn () => $controller->get($id, 'campaigns', 'cmpn_101'),
            'pause preview' => fn () => $controller->setStatus($id, 'campaigns', 'cmpn_101', 'pause', [], true),
            'events' => fn () => $controller->attachEventSettings($id, 'cmpn_101', ['event_setting_ids' => ['ces_200']], false),
        ];
        foreach ([[404, 404, null], [401, 422, null], [400, 409, null], [409, 409, null], [429, 429, 60], [503, 503, 60], [500, 503, 60]] as [$openai, $want, $retry]) {
            $this->routes['GET campaigns/cmpn_101'] = ['status' => $openai, 'body' => '{"error":{"message":"said ' . self::KEY . '"}}'];
            foreach ($calls as $what => $call) {
                try {
                    $call();
                    self::fail($what . ': OpenAI\'s ' . $openai . ' was answered as a success');
                } catch (HttpException $e) {
                    self::assertSame($want, $e->getHttpStatus(), $what . ' after OpenAI\'s ' . $openai);
                    self::assertStringNotContainsString(self::KEY, $e->getMessage());
                    $after = $e instanceof TooManyRequestsException || $e instanceof UpstreamUnavailableException ? $e->retryAfter : null;
                    self::assertSame($retry, $after, $what . ' after OpenAI\'s ' . $openai . ': Retry-After');
                    if ($want === 409) {
                        self::assertInstanceOf(ConflictException::class, $e);
                        self::assertSame(['upstream' => 'openai_ads', 'reason' => 'refused'], $e->getDetails(), $what);
                        self::assertStringContainsString('sending it again unchanged will not change the answer', $e->getMessage(), $what);
                    }
                    if ($want === 422) {
                        self::assertInstanceOf(ValidationException::class, $e);
                        self::assertSame(['api_key'], array_keys($e->getFieldErrors()), $what);
                    }
                }
            }
        }
        self::assertSame([], $this->writes(), 'nothing was written after a failed read');

        $this->routes['GET campaigns/cmpn_101'] = ['body' => self::answer('campaign.json')];
        $this->routes['POST campaigns/cmpn_101/pause'] = ['status' => 503, 'body' => '{"error":{"message":"overloaded"}}'];
        try {
            $controller->setStatus($id, 'campaigns', 'cmpn_101', 'pause', [], false);
            self::fail('a pause OpenAI did not take was answered as done');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame([503, 60], [$e->getHttpStatus(), $e->retryAfter]);
        }
        foreach (['GET campaigns' => fn () => $controller->list($id, 'campaigns', []), 'GET ad_account/insights' => fn () => $controller->spend($id, [])] as $route => $call) {
            $this->routes[$route] = ['body' => '{"object":"list"}'];
            try {
                $call();
                self::fail($route . ': an answer with no data was read as an empty account');
            } catch (UpstreamUnavailableException $e) {
                self::assertSame([502, null], [$e->getHttpStatus(), $e->retryAfter], $route);
            }
        }
    }

    /** A write is done only when OpenAI shows it: an answer that does not show it is checked by reading the object. */
    public function testAWriteIsDoneOnlyWhenOpenAiShowsItDone(): void
    {
        $id = $this->connect();
        $cases = [
            'an empty record' => '{}',
            'a record of another object' => '{"id":"cmpn_999","status":"paused"}',
            'the status it had' => '{"id":"cmpn_101","status":"active"}',
        ];
        foreach ($cases as $what => $body) {
            $this->campaign['status'] = 'active';
            // OpenAI answers that, and the campaign is still active when read back: not done.
            $this->routes['POST campaigns/cmpn_101/pause'] = ['body' => $body];
            try {
                $this->campaigns()->setStatus(1, $id, 'campaigns', 'cmpn_101', 'pause', false);
                self::fail($what . ' was answered as a pause');
            } catch (AdPlatformUnavailable $e) {
                self::assertSame(AdPlatformUnavailable::UNCONFIRMED, $e->reason, $what);
                self::assertStringContainsString('cmpn_101 does not show it at OpenAI now (status active', $e->getMessage(), $what);
                self::assertSame('active', $e->context['record']['status'] ?? null, $what);
            }
        }
        // The same answer, with the campaign paused when read back: the read decides, and it is done.
        $this->routes['POST campaigns/cmpn_101/pause'] = function (): array {
            $this->campaign['status'] = 'paused';

            return ['body' => '{}'];
        };
        $this->campaign['status'] = 'active';
        $done = $this->campaigns()->setStatus(1, $id, 'campaigns', 'cmpn_101', 'pause', false);
        self::assertSame(['paused', 'active'], [$done['record']['status'], $done['previous']['status']]);

        // A template push answered without the template is not done either.
        $this->routes['POST campaigns/cmpn_101'] = ['body' => '{"id":"cmpn_101"}'];
        try {
            $this->campaigns()->setTemplate(1, $id, 'campaigns', 'cmpn_101', 'a={ad_id}', false);
            self::fail('a template push OpenAI did not show was answered as done');
        } catch (AdPlatformUnavailable $e) {
            self::assertSame(AdPlatformUnavailable::UNCONFIRMED, $e->reason);
        }
    }

    /**
     * A write whose answer could be a landed write is never answered "try again": a 2xx OpenAI's JSON is not is read
     * back; when the read fails too it is UNCONFIRMED and says it may have been applied (CLAUDE.md #13).
     */
    public function testAnUnreadableAnswerToAWriteIsReadBackNotRetried(): void
    {
        $id = $this->connect();
        $this->routes['POST campaigns/cmpn_101/pause'] = function (): array {
            $this->campaign['status'] = 'paused';

            return ['body' => 'ok'];
        };
        try {
            self::assertSame('paused', $this->campaigns()->setStatus(1, $id, 'campaigns', 'cmpn_101', 'pause', false)['record']['status'], 'read back: done');
        } catch (AdPlatformUnavailable $e) {
            self::fail('a pause that landed, its answer not JSON, was answered ' . $e->reason . ' instead of read back');
        }

        $this->campaign['status'] = 'active';
        $reads = 0;
        $this->routes['GET campaigns/cmpn_101'] = function () use (&$reads): array {
            // The read before the write answers; the read after it does not.
            return ++$reads === 1 ? ['body' => (string) json_encode($this->campaign)] : ['status' => 503, 'body' => '{"error":{"message":"overloaded"}}'];
        };
        try {
            $this->campaigns()->setStatus(1, $id, 'campaigns', 'cmpn_101', 'pause', false);
            self::fail('an unconfirmed pause was answered');
        } catch (AdPlatformUnavailable $e) {
            self::assertSame(AdPlatformUnavailable::UNCONFIRMED, $e->reason, 'not "unreachable": never a 503 to retry');
            self::assertStringContainsString('it may have been applied', $e->getMessage());
            self::assertStringContainsString('before sending it again', $e->getMessage());
        }

        // No answer at all (OpenAI's 500) is a 503, and says the write may have been applied.
        unset($this->routes['GET campaigns/cmpn_101']);
        $this->campaign['status'] = 'active';
        $this->routes['POST campaigns/cmpn_101/pause'] = ['status' => 500, 'body' => '{"error":{"message":"internal"}}'];
        try {
            $this->campaigns()->setStatus(1, $id, 'campaigns', 'cmpn_101', 'pause', false);
            self::fail('a pause OpenAI failed was answered');
        } catch (AdPlatformUnavailable $e) {
            self::assertSame(AdPlatformUnavailable::UNREACHABLE, $e->reason);
            self::assertStringContainsString('It may have been applied all the same', $e->getMessage());
        }
    }

    /** An archived object is not paused or activated, an ended campaign not activated, and one already there is left. */
    public function testAStatusChangeAsksWhatTheObjectIsFirst(): void
    {
        $id = $this->connect();
        $this->campaign['status'] = 'paused';
        $same = $this->campaigns()->setStatus(1, $id, 'campaigns', 'cmpn_101', 'pause', false);
        self::assertSame([true, 'paused'], [$same['unchanged'], $same['record']['status']]);
        self::assertSame([], $this->writes(), 'already paused: nothing sent');

        $this->campaign['end_time'] = time() - 60;
        foreach (['archived' => ['archived', 'pause'], 'ended' => ['paused', 'activate']] as $what => [$status, $action]) {
            $this->campaign['status'] = $status;
            try {
                $this->campaigns()->setStatus(1, $id, 'campaigns', 'cmpn_101', $action, false);
                self::fail($what . ': ' . $action . ' was sent');
            } catch (AdConnectionInputException $e) {
                self::assertSame('id', $e->field, $what);
            }
        }
        self::assertSame([], $this->writes(), 'nothing sent');
    }

    /** A template push answers the template it replaced, in the preview and after. */
    public function testATemplatePushSaysWhatItReplaced(): void
    {
        $id = $this->connect();
        $preview = $this->campaigns()->setTemplate(1, $id, 'campaigns', 'cmpn_101', 'a={ad_id}', true);
        self::assertSame('utm_source=openai&utm_campaign={campaign_id}', $preview['previous']['query_string_template']);
        $done = $this->campaigns()->setTemplate(1, $id, 'campaigns', 'cmpn_101', 'a={ad_id}', false);
        self::assertSame(['a={ad_id}', 'utm_source=openai&utm_campaign={campaign_id}'], [$done['record']['query_string_template'], $done['previous']['query_string_template']]);
    }

    /** OpenAI replaces the list: one it did not answer is not "none", or the write would remove the campaign's own. */
    public function testEventSettingsAreNeverWrittenOverAListThatWasNotRead(): void
    {
        $id = $this->connect();
        foreach (['missing' => null, 'null' => 'null', 'not a list' => '"ces_100"'] as $what => $value) {
            unset($this->campaign['conversion_event_setting_ids']);
            if ($value !== null) {
                $this->campaign['conversion_event_setting_ids'] = json_decode($value);
            }
            try {
                $this->campaigns()->attachEventSettings(1, $id, 'cmpn_101', ['ces_9'], false);
                self::fail($what . ': the list was written over');
            } catch (AdPlatformUnavailable $e) {
                self::assertSame(AdPlatformUnavailable::UNREADABLE, $e->reason, $what);
            }
        }
        self::assertSame([], $this->writes(), 'nothing sent');

        $this->campaign['conversion_event_setting_ids'] = [];
        $this->campaigns()->attachEventSettings(1, $id, 'cmpn_101', ['ces_9'], false);
        self::assertSame([['conversion_event_setting_ids' => ['ces_9']]], array_column($this->writes(), 'body'), 'an answered [] is none');
    }

    /** A spend figure that is not a number, a row naming no campaign, or a cursor that does not move on is refused. */
    public function testSpendIsNeverCountedFromWhatCannotBeRead(): void
    {
        $id = $this->connect();
        $row = ['campaign_id' => 'cmpn_101', 'campaign_name' => 'Spring launch', 'impressions' => 1200, 'clicks' => 36, 'spend' => 18.42];
        $page = static fn (array $rows, bool $more = false, string $last = 'y'): array => ['body' => (string) json_encode(['object' => 'list', 'data' => $rows, 'last_id' => $last, 'has_more' => $more])];
        $bad = [
            'spend as text' => [$page([['spend' => '18.42'] + $row])],
            'spend null' => [$page([['spend' => null] + $row])],
            'impressions as text' => [$page([['impressions' => '1200'] + $row])],
            'no campaign_id' => [$page([array_diff_key($row, ['campaign_id' => 1])])],
            'one campaign twice' => [$page([$row, $row])],
            'a cursor that repeats' => 'repeat',
            'more without a cursor' => [$page([$row], true, '')],
        ];
        foreach ($bad as $what => $pages) {
            $n = 0;
            $this->routes['GET ad_account/insights'] = function () use (&$pages, &$n, $page, $row): array {
                if ($pages === 'repeat') {
                    // A new campaign on every page, and the same cursor every time.
                    return $page([['campaign_id' => 'cmpn_r' . ++$n] + $row], true, 'p1');
                }

                return count($pages) > 1 ? array_shift($pages) : $pages[0];
            };
            $refused = null;
            try {
                $this->campaigns()->spend(1, $id, null, null, 1777172400);
            } catch (\RuntimeException $e) {
                $refused = $e;
            }
            self::assertInstanceOf(AdPlatformUnavailable::class, $refused, $what . ' was not refused as unreadable: ' . ($refused?->getMessage() ?? 'counted'));
            self::assertSame(AdPlatformUnavailable::UNREADABLE, $refused->reason, $what);
        }
        $pages = [$page([$row], true, 'p1'), $page([['campaign_id' => 'cmpn_102', 'spend' => 3] + $row], false, 'p2')];
        $this->routes['GET ad_account/insights'] = function () use (&$pages): array {
            return array_shift($pages);
        };
        $spend = $this->campaigns()->spend(1, $id, null, null, 1777172400);
        self::assertSame(21.42, $spend['total']['spend'], 'two pages, each counted once; spend in major units');
    }

    public function testSpendIsYesterdayInTheAccountsZoneByCampaign(): void
    {
        $id = $this->connect();
        // 2026-04-26 03:00 UTC is still the 25th in New York.
        $spend = $this->campaigns()->spend(1, $id, null, null, 1777172400);

        self::assertSame(['2026-04-24', '2026-04-24', 'America/New_York', 'USD'], [$spend['since'], $spend['until'], $spend['timezone'], $spend['currency']]);
        $url = rawurldecode($this->requests[0]['url']);
        self::assertStringContainsString('time_ranges[]={"type":"date_range","since":"2026-04-24","until":"2026-04-24"}', $url);
        self::assertStringContainsString('aggregation_level=campaign', $url);
        self::assertSame(['cmpn_101', 'cmpn_102'], array_column($spend['campaigns'], 'campaign_id'));
        self::assertSame(['impressions' => 2180, 'clicks' => 65, 'spend' => 33.28], $spend['total']);

        foreach ([['2026-04-30', '2026-04-20', 'since'], ['2026-02-30', '2026-03-01', 'since'], ['2026-04-01', null, 'until'], ['2026-04-01', '2026-04-27', 'until'], ['2024-01-01', '2026-04-01', 'since']] as [$since, $until, $field]) {
            try {
                $this->campaigns()->spend(1, $id, $since, $until, 1777172400);
                self::fail("$since..$until was read");
            } catch (AdConnectionInputException $e) {
                self::assertSame($field, $e->field, "$since..$until");
            }
        }
    }
    public function testHintsAreReplacedOnlyOverTheListTheChangeWasMadeAgainst(): void
    {
        $id = $this->connect();
        $preview = $this->campaigns()->setHints(1, $id, 'adgrp_1', [' budget trips ', 'weekend getaways'], null, true);
        self::assertSame([], $this->writes(), 'a dry run writes nothing');
        self::assertSame([['weekend getaways'], ['cheap flights'], 1], [$preview['change']['context_hints']['added'], $preview['change']['context_hints']['removed'], $preview['change']['context_hints']['kept']]);
        self::assertSame(['budget trips', 'cheap flights'], $preview['expected']);

        $refusals = [
            'no expected' => [null, 'expected is required'],
            'stale' => [['budget trips'], 'changed at OpenAI since'],
        ];
        foreach ($refusals as $what => [$expected, $words]) {
            try {
                $this->campaigns()->setHints(1, $id, 'adgrp_1', ['budget trips', 'weekend getaways'], $expected, false);
                self::fail($what);
            } catch (AdConnectionInputException $e) {
                self::assertSame('expected', $e->field, $what);
                self::assertStringContainsString($words, $e->getMessage(), $what);
            }
        }
        self::assertSame([], $this->writes(), 'a refused change sends nothing');
        try {
            (new AdCampaignsController(self::$db, 1, $this->api()))->setHints($id, 'adgrp_1', ['hints' => ['a b'], 'expected' => ['budget trips']], false);
            self::fail('stale through the API');
        } catch (ConflictException $e) {
            self::assertSame(['field' => 'expected', 'reason' => 'stale'], $e->getDetails());
        }

        $done = $this->campaigns()->setHints(1, $id, 'adgrp_1', ['budget trips', 'weekend getaways'], $preview['expected'], false);
        self::assertSame(['POST ad_groups/adgrp_1'], array_column($this->writes(), 'route'));
        self::assertSame(['context_hints' => ['budget trips', 'weekend getaways']], $this->writes()[0]['body'], 'only the hints are sent');
        self::assertSame(['budget trips', 'weekend getaways'], $done['record']['context_hints']);
        self::assertSame(['context_hints' => ['budget trips', 'cheap flights']], $done['previous'], 'the list before, to put back');

        foreach ([['a', 'a'], [''], ["tab\there"], [str_repeat('x', 501)], array_fill(0, 2001, 'x'), [3]] as $bad) {
            try {
                $this->campaigns()->setHints(1, $id, 'adgrp_1', $bad, null, true);
                self::fail('refused: ' . json_encode(array_slice($bad, 0, 2)));
            } catch (AdConnectionInputException $e) {
                self::assertSame('hints', $e->field);
            }
        }
    }

    public function testReorderingNumericAndTextHintsDoesNotMakeTheSnapshotStale(): void
    {
        $id = $this->connect();
        $this->adGroups['adgrp_1']['context_hints'] = ['1099', '401k', '529'];
        $expected = ['529', '1099', '401k'];
        $done = $this->campaigns()->setHints(1, $id, 'adgrp_1', ['savings'], $expected, false);
        self::assertSame(['savings'], $done['record']['context_hints']);
        self::assertCount(1, $this->writes());
    }

    /** An empty list is allowed as the snapshot of a new group, never as a replacement. */
    public function testReplacingHintsNeedsOneHintEvenWhenTheOldListIsEmpty(): void
    {
        $id = $this->connect();
        $controller = new AdCampaignsController(self::$db, 1, $this->api());
        foreach ([true, false] as $dryRun) {
            try {
                $controller->setHints($id, 'adgrp_2', ['hints' => [], 'expected' => ['family travel']], $dryRun);
                self::fail('An empty replacement was accepted.');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('hints', $e->getFieldErrors());
            }
        }
        self::assertSame([], $this->writes());
        $this->adGroups['adgrp_2']['context_hints'] = [];
        $body = ['hints' => ['weekend trips'], 'expected' => []];
        $saved = $controller->setHints($id, 'adgrp_2', $body, false)['data'];
        self::assertSame($body['hints'], $saved['record']['context_hints']);
        self::assertCount(1, $this->writes());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unreadableMultipliers(): iterable
    {
        yield 'unreadable amount' => [['bid_multiplier_micros' => 'unknown']];
        yield 'unsupported cap' => [['bid_multiplier_micros' => 1_500_000, 'max_bid_micros' => 700_000]];
    }

    /**
     * @dataProvider unreadableMultipliers
     * @param array<string, mixed> $settings
     */
    public function testAnUnreadableAudienceMultiplierCannotBeDroppedByAnExplicitTarget(array $settings): void
    {
        $id = $this->connect();
        $this->adGroups['adgrp_1']['bidding_config']['custom_audience_bid_multipliers'] = [
            ['custom_audience_id' => 'aud_9'] + $settings,
        ];
        $spec = [
            'like' => 'adgrp_1', 'name' => 'Weekend trips', 'hints' => ['weekend trips'],
            'theme' => 'weekend', 'target' => '20',
        ];
        foreach ([true, false] as $dryRun) {
            foreach (['create', 'edit'] as $action) {
                try {
                    if ($action === 'create') {
                        $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $spec, $dryRun);
                    } else {
                        $this->campaigns()->setTarget(1, $id, 'adgrp_1', '20', false, $dryRun);
                    }
                    self::fail("The $action dropped an audience bid multiplier.");
                } catch (AdPlatformUnavailable $e) {
                    self::assertSame(AdPlatformUnavailable::UNREADABLE, $e->reason);
                }
            }
        }
        self::assertSame([], $this->writes());
    }

    public function testATargetIsSentInExactMicrosAndKeepsTheBillingEventAndMultipliers(): void
    {
        $id = $this->connect();
        $preview = $this->campaigns()->setTarget(1, $id, 'adgrp_1', '42.50', false, true);
        self::assertSame(['from' => 30_000_000, 'to' => 42_500_000], $preview['change']['target_micros']);
        self::assertSame([], $this->writes());

        $done = $this->campaigns()->setTarget(1, $id, 'adgrp_1', '42.50', false, false);
        self::assertSame(['bidding_config' => ['billing_event_type' => 'click', 'strategy' => 'target_cpa', 'target_micros' => 42_500_000,
            'custom_audience_bid_multipliers' => [['custom_audience_id' => 'aud_9', 'bid_multiplier_micros' => 1_500_000]]]], $this->writes()[0]['body']);
        self::assertSame(42_500_000, $done['record']['bidding_config']['target_micros']);
        self::assertSame(30_000_000, $done['previous']['bidding_config']['target_micros']);

        try {
            $this->campaigns()->setTarget(1, $id, 'adgrp_2', '12', false, false);
            self::fail('a fixed bid is not moved to Target CPA unasked');
        } catch (AdConnectionInputException $e) {
            self::assertSame('switch_strategy', $e->field);
            self::assertStringContainsString('fixed_bid', $e->getMessage());
        }
        self::assertCount(1, $this->writes());
        $switched = $this->campaigns()->setTarget(1, $id, 'adgrp_2', '12.000001', true, false);
        self::assertSame(12_000_001, $switched['record']['bidding_config']['target_micros']);
        self::assertArrayNotHasKey('max_bid_micros', $this->writes()[1]['body']['bidding_config'], 'a target goes without a bid');

        foreach (['0', '0.0000001', '42.5x', '-1', '1e3', '10000001', ' 5'] as $bad) {
            try {
                $this->campaigns()->setTarget(1, $id, 'adgrp_1', $bad, false, true);
                self::fail('refused: ' . $bad);
            } catch (AdConnectionInputException $e) {
                self::assertSame('target', $e->field, $bad);
            }
        }
    }

    public function testATargetThatChangedAfterTheGuardCheckIsNotWritten(): void
    {
        $id = $this->connect();
        $controller = new AdCampaignsController(self::$db, 1, $this->api());
        $this->adGroups['adgrp_1']['bidding_config']['target_micros'] = 25_000_000;
        try {
            $controller->setTarget($id, 'adgrp_1', ['target' => '31'], false, 30_000_000);
            self::fail('the guard checked a different starting target');
        } catch (ConflictException $e) {
            self::assertSame(['field' => 'target', 'reason' => 'stale'], $e->getDetails());
        }
        self::assertSame([], $this->writes());
        self::assertSame(31_000_000, $controller->setTarget($id, 'adgrp_1', ['target' => '31'], false, 25_000_000)['data']['record']['bidding_config']['target_micros']);
        self::assertCount(1, $this->writes());
    }

    public function testANewAdGroupCopiesTheBiddingOfOneOfItsCampaignsAndCarriesTheTheme(): void
    {
        $id = $this->connect();
        $spec = ['name' => 'Budget trips', 'hints' => ['budget trips', 'cheap weekend flights'], 'theme' => 'budget', 'like' => 'adgrp_1'];
        $preview = $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $spec, true);
        self::assertSame([], $this->writes());
        self::assertSame('utm_source=chatgpt&utm_content={ad_id}&p202_theme=budget', $preview['create']['landing_page_configuration']['query_string_template']);
        self::assertSame(['billing_event_type' => 'click', 'strategy' => 'target_cpa', 'target_micros' => 30_000_000,
            'custom_audience_bid_multipliers' => [['custom_audience_id' => 'aud_9', 'bid_multiplier_micros' => 1_500_000]]], $preview['create']['bidding_config']);
        self::assertSame('paused', $preview['create']['status']);

        $done = $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $spec + ['target' => '25', 'template' => 'utm_source=x&p202_theme=old'], false);
        self::assertSame(['POST ad_groups'], array_column($this->writes(), 'route'));
        $body = $this->writes()[0]['body'];
        self::assertSame(['cmpn_101', 25_000_000, 'utm_source=x&p202_theme=budget'], [$body['campaign_id'], $body['bidding_config']['target_micros'], $body['landing_page_configuration']['query_string_template']]);
        $header = array_values(array_filter($this->headers[array_key_last($this->headers)], static fn (string $h): bool => str_starts_with($h, 'Idempotency-Key: ')));
        self::assertCount(1, $header, 'a create carries an idempotency key');
        self::assertSame(['adgrp_new', true], [$done['record']['id'], $done['created']]);

        try {
            $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', ['like' => 'adgrp_9'] + $spec, true);
            self::fail('bidding is copied only from the same campaign');
        } catch (AdConnectionInputException $e) {
            self::assertSame('like_ad_group', $e->field);
        }
        foreach (['theme' => 'Budget Trips', 'name' => 'ab', 'hints' => []] as $field => $bad) {
            try {
                $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', [$field => $bad] + $spec, true);
                self::fail('refused: ' . $field);
            } catch (AdConnectionInputException $e) {
                self::assertSame($field, $e->field);
            }
        }
        self::assertCount(1, $this->writes());
    }

    /** Source bids that cannot safely be copied to a new group. */
    public static function incompleteBidCases(): iterable
    {
        yield 'fixed bid without cap' => [['strategy' => 'fixed_bid']];
        yield 'fixed bid with an unreadable cap' => [['strategy' => 'fixed_bid', 'max_bid_micros' => '900000']];
        yield 'fixed bid with a zero cap' => [['strategy' => 'fixed_bid', 'max_bid_micros' => 0]];
        yield 'target bid without amount' => [['target_strategy' => 'target_cpa']];
        yield 'target bid with an unreadable amount' => [
            ['target_strategy' => 'target_cpc', 'target_micros' => '25000000'],
        ];
        yield 'unsupported target bid' => [['target_strategy' => 'another_target', 'target_micros' => 25_000_000]];
        yield 'unknown strategy' => [['strategy' => 'unknown_bid']];
        yield 'strategy field could not be decoded' => [['strategy' => false]];
        yield 'a cap in a field not known here' => [['strategy' => 'maximize_conversions', 'bid_cap_micros' => 700_000]];
        yield 'a field not known here beside a target' => [['target_strategy' => 'target_cpa', 'target_micros' => 25_000_000, 'pacing' => 'even']];
    }

    /** @dataProvider incompleteBidCases */
    public function testCopyRefusesAnIncompleteBidBeforePreviewOrCreateUnlessExplicitlyOverridden(array $bid): void
    {
        $id = $this->connect();
        $this->adGroups['adgrp_2']['bidding_config'] = ['billing_event_type' => 'click'] + $bid;
        $spec = [
            'name' => 'Budget trips', 'hints' => ['budget trips'], 'theme' => 'budget',
            'like' => 'adgrp_2', 'status' => 'active',
        ];
        foreach ([true, false] as $dryRun) {
            try {
                $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $spec, $dryRun);
                self::fail('a partial or unsupported source bid was treated as AutoBid');
            } catch (AdPlatformUnavailable $e) {
                self::assertSame(AdPlatformUnavailable::UNREADABLE, $e->reason);
                self::assertStringContainsString('Nothing was sent', $e->getMessage());
            }
        }
        self::assertSame([], $this->writes());

        $expected = ['billing_event_type' => 'click', 'strategy' => 'target_cpa', 'target_micros' => 25_000_000];
        $override = $spec + ['target' => '25'];
        $preview = $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $override, true);
        self::assertSame($expected, $preview['create']['bidding_config']);
        $done = $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $override, false);
        self::assertTrue($done['verified']);
        self::assertSame([$expected], array_column(array_column($this->writes(), 'body'), 'bidding_config'));
    }

    /** Complete, supported bids keep their strategy in both preview and submission. */
    public function testCompleteBidsAreCopiedWithoutChangingTheAmountOrStrategy(): void
    {
        $id = $this->connect();
        $spec = ['hints' => ['budget trips'], 'theme' => 'budget', 'like' => 'adgrp_2'];
        $bids = [
            ['strategy' => 'fixed_bid', 'max_bid_micros' => 900_001],
            ['strategy' => 'maximize_clicks'],
            ['strategy' => 'maximize_conversions'],
            ['strategy' => 'target_cpc', 'target_micros' => 200_001],
        ];
        foreach ($bids as $index => $bid) {
            $source = $bid;
            if ($bid['strategy'] === 'target_cpc') {
                $source = ['target_strategy' => 'target_cpc', 'target_micros' => $bid['target_micros']];
            }
            $this->adGroups['adgrp_2']['bidding_config'] = ['billing_event_type' => 'click'] + $source;
            $expected = ['billing_event_type' => 'click'] + $bid;
            $spec['name'] = 'Budget trips ' . $index;
            $preview = $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $spec, true);
            self::assertSame($expected, $preview['create']['bidding_config']);
            self::assertCount($index, $this->writes());
            $done = $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $spec, false);
            self::assertTrue($done['verified']);
            self::assertSame($expected, $this->writes()[$index]['body']['bidding_config']);
        }
    }

    /** Automatic bidding omits the strategy and amount on the wire. */
    public function testCopyKeepsIntentionalAutomaticBidding(): void
    {
        $id = $this->connect();
        $spec = ['name' => 'Budget trips', 'hints' => ['budget trips'], 'theme' => 'budget', 'like' => 'adgrp_2'];
        foreach ([[], ['strategy' => 'automated_bid', 'bid_cap_micros' => null]] as $source) {
            $this->adGroups['adgrp_2']['bidding_config'] = ['billing_event_type' => 'click'] + $source;
            $preview = $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $spec, true);
            self::assertSame(['billing_event_type' => 'click'], $preview['create']['bidding_config']);
        }
        self::assertSame([], $this->writes());
        $done = $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $spec, false);
        self::assertTrue($done['verified']);
        self::assertSame(['billing_event_type' => 'click'], $this->writes()[0]['body']['bidding_config']);
    }

    public function testACopyKeepsEveryFieldOfAnAudienceMultiplierOrIsRefused(): void
    {
        $id = $this->connect();
        $spec = ['name' => 'Budget trips', 'hints' => ['budget trips'], 'theme' => 'budget', 'like' => 'adgrp_1'];
        $this->adGroups['adgrp_1']['bidding_config']['custom_audience_bid_multipliers'][0]['max_bid_micros'] = null;
        $copied = $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $spec, true)['create']['bidding_config'];
        self::assertSame([['custom_audience_id' => 'aud_9', 'bid_multiplier_micros' => 1_500_000]], $copied['custom_audience_bid_multipliers']);

        $this->adGroups['adgrp_1']['bidding_config']['custom_audience_bid_multipliers'][0]['max_bid_micros'] = 700_000;
        try {
            $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $spec, false);
            self::fail('a cap on an audience was left out of the copy');
        } catch (AdPlatformUnavailable $e) {
            self::assertSame(AdPlatformUnavailable::UNREADABLE, $e->reason);
        }
        self::assertSame([], $this->writes());
    }

    public function testAStagedCreateKeepsItsPreviewAndKeyOnRetry(): void
    {
        $id = $this->connect();
        $controller = new AdCampaignsController(self::$db, 1, $this->api());
        $payload = ['name' => 'Budget trips', 'hints' => ['weekend trips', 'budget trips'], 'theme' => 'budget', 'like_ad_group' => 'adgrp_1'];
        $preview = $controller->createAdGroup($id, 'cmpn_101', $payload, true)['data'];
        self::assertSame(30_000_000, $preview['create']['bidding_config']['target_micros']);
        self::assertSame(['budget trips', 'weekend trips'], $preview['create']['context_hints']);
        self::assertSame([], $this->writes());

        $approval = ['preview' => $preview, 'change_id' => 'chg_a'];
        $this->adGroups['adgrp_1']['bidding_config']['target_micros'] = 65_000_000;
        $this->adGroups['adgrp_1']['landing_page_configuration']['query_string_template'] = 'utm_source=changed';
        $this->routes['POST ad_groups'] = ['status' => 502, 'error' => 'HTTP 502', 'body' => ''];
        try {
            $controller->applyAdGroupPreview($id, 'cmpn_101', $approval);
            self::fail('the uncertain write must be reported');
        } catch (UpstreamUnavailableException $e) {
            self::assertSame(AdPlatformUnavailable::UNCONFIRMED, $e->getDetails()['reason']);
            self::assertSame('create-ad-group', $e->getDetails()['action']);
            self::assertSame($id, $e->getDetails()['connection_id']);
            self::assertSame('cmpn_101', $e->getDetails()['campaign_id']);
            self::assertStringContainsString(
                "p202 ad-campaign list $id --level ad-groups --campaign-id cmpn_101 --json",
                $e->getMessage()
            );
        }
        $first = $this->createIdempotencyHeader();
        unset($this->routes['POST ad_groups'], $this->adGroups['adgrp_1']);

        $done = $controller->applyAdGroupPreview($id, 'cmpn_101', $approval)['data'];
        self::assertTrue($done['created']);
        self::assertTrue($done['verified']);
        self::assertSame('adgrp_new', $done['id']);
        self::assertSame($first, $this->createIdempotencyHeader());
        self::assertSame([$preview['create'], $preview['create']], array_column($this->writes(), 'body'));
        self::assertSame(['GET ad_groups', 'POST ad_groups', 'POST ad_groups'], array_column($this->requests, 'route'));
    }

    public function testAStagedCreateCannotSendAnAbsentOrDifferentlyScopedPreview(): void
    {
        $id = $this->connect();
        $controller = new AdCampaignsController(self::$db, 1, $this->api());
        $spec = ['name' => 'Budget trips', 'hints' => ['budget trips'], 'theme' => 'budget', 'like_ad_group' => 'adgrp_1'];
        $preview = $controller->createAdGroup($id, 'cmpn_101', $spec, true)['data'];
        foreach ([null, ['connection_id' => $id + 1] + $preview, ['account_ref' => 'another-account'] + $preview] as $candidate) {
            try {
                $controller->applyAdGroupPreview($id, 'cmpn_101', ['preview' => $candidate, 'change_id' => 'chg_a']);
                self::fail('a missing or wrongly scoped approval was sent');
            } catch (ConflictException $e) {
                self::assertSame(['field' => 'preview', 'reason' => 'stale'], $e->getDetails());
            }
        }
        self::assertSame([], $this->writes());
    }

    public function testDirectRetryKeepsTheSameKeyWhenItsModelChanges(): void
    {
        $id = $this->connect();
        $byKey = [];
        $this->routes['POST ad_groups'] = function () use (&$byKey): array {
            $header = $this->createIdempotencyHeader();
            $body = end($this->requests)['body'];
            if (isset($byKey[$header])) {
                self::assertNotSame($byKey[$header], $body);
                return ['status' => 409, 'body' => '{"error":{"message":"the key was used with a different body"}}'];
            }
            $byKey[$header] = $body;
            $this->adGroupModel('POST ad_groups', $body, []);
            return ['status' => 502, 'error' => 'HTTP 502', 'body' => ''];
        };
        $spec = ['name' => 'Budget trips', 'hints' => ['budget trips'], 'theme' => 'budget', 'like' => 'adgrp_1'];
        try {
            $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $spec, false);
            self::fail('fake upstream applied the first write but did not return its response');
        } catch (AdPlatformUnavailable $e) {
            self::assertSame(AdPlatformUnavailable::UNCONFIRMED, $e->reason);
        }
        $this->adGroups['adgrp_1']['bidding_config']['target_micros'] = 65_000_000;
        try {
            $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $spec, false);
            self::fail('the fake upstream must refuse a different body under the original key');
        } catch (AdConnectionInputException $e) {
            self::assertStringContainsString('different body', $e->getMessage());
        }
        self::assertCount(1, $byKey);
    }

    public function testTheCreatedIdIsKeptWhenOpenAiChangesTheBidOrStatus(): void
    {
        $id = $this->connect();
        $this->routes['POST ad_groups'] = function (): array {
            $body = end($this->requests)['body'];
            $body['status'] = 'active';
            $body['bidding_config']['target_micros'] = 65_000_000;
            return $this->adGroupModel('POST ad_groups', $body, []);
        };
        $spec = ['name' => 'Budget trips', 'hints' => ['budget trips'], 'theme' => 'budget', 'like' => 'adgrp_1'];
        $done = $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $spec, false);
        self::assertTrue($done['created']);
        self::assertFalse($done['verified']);
        self::assertSame('adgrp_new', $done['id']);
        self::assertSame(['status', 'bidding_config'], $done['unverified_fields']);
        self::assertStringContainsString('adgrp_new', $done['warning']);
        self::assertCount(1, $this->writes());
    }

    public function testReorderingHintsKeepsTheExactBodyAndKey(): void
    {
        $id = $this->connect();
        $spec = ['name' => 'Budget trips', 'theme' => 'budget', 'like' => 'adgrp_1'];
        $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $spec + ['hints' => ['budget trips', 'cheap trips']], false);
        $first = $this->createIdempotencyHeader();
        $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', $spec + ['hints' => ['cheap trips', 'budget trips']], false);
        self::assertSame($first, $this->createIdempotencyHeader());
        self::assertSame($this->writes()[0]['body'], $this->writes()[1]['body']);
    }

    private function createIdempotencyHeader(): string
    {
        $matches = array_values(array_filter(end($this->headers), static fn (string $header): bool => str_starts_with($header, 'Idempotency-Key: ')));
        self::assertCount(1, $matches);

        return $matches[0];
    }

    public function testACreateWhoseAnswerIsLostIsNeverAnsweredTryAgain(): void
    {
        $id = $this->connect();
        $this->routes['POST ad_groups'] = ['status' => 502, 'error' => 'HTTP 502', 'body' => ''];
        try {
            $this->campaigns()->createAdGroup(1, $id, 'cmpn_101', ['name' => 'Budget trips', 'hints' => ['budget trips'], 'theme' => 'budget', 'like' => 'adgrp_2'], false);
            self::fail('a lost answer is not a failure to retry');
        } catch (AdPlatformUnavailable $e) {
            self::assertSame(AdPlatformUnavailable::UNCONFIRMED, $e->reason);
            self::assertStringContainsString('may have been created', $e->getMessage());
        }
    }
}
