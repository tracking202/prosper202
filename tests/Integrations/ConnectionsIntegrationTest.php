<?php

declare(strict_types=1);

namespace Tests\Integrations;

use Api\V3\Controllers\IntegrationsController;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Conversion\PostbackAuth\SavedPostbackStore;
use Prosper202\Database\Connection;
use Prosper202\Integrations\AccountSecret;
use Prosper202\Integrations\Registry;
use Tests\Report\ScratchReportDatabase;

/**
 * GET /integrations and its test on a real database: what each connection
 * says is what its log holds, the account's own and no other's, a role sees
 * what its pages show, no secret is answered, and a test records nothing.
 *
 * @group integration
 */
final class ConnectionsIntegrationTest extends TestCase
{
    use ScratchReportDatabase;

    private const USER = 990820;
    private const OTHER = 990821;
    private const CLICK = 99082001;
    private const OTHERS_CLICK = 99082101;
    private const NOW = 1790000000;
    /** One for each provider, as its secret must be shaped. */
    private const SECRETS = [
        'clickbank' => 'CBSECRETVALUE1', 'jvzoo' => 'JVSECRETVALUE1', 'paykickstart' => 'PKSECRETVALUE1,PKSECRETVALUE2',
        'shopify' => 'shpss_SECRETVALUE1234', 'zaxaa' => 'ZXSECRETVALUE1', 'slack' => 'https://hooks.example/services/SECRETVALUE1',
        'telegram' => '123456789:AASECRETVALUE_-SECRETVALUE_-SECRETVALUE 42',
        'ipqs' => 'IQSECRETVALUE1', 'stripe' => 'whsec_SECRETVALUE1234567890', 'digistore24' => 'DSSECRETVALUE1',
    ];
    private const TABLES = ['202_ltv_webhooks', '202_outbox', '202_notification_pending', '202_destination_deliveries', '202_destinations',
        '202_inbound_log', '202_slack_notices', '202_ipqs_progress', '202_app_registrations', '202_app_postbacks', '202_app_installs',
        '202_ad_connections', '202_dni_networks', '202_integration_secrets', '202_integration_secret_events', '202_postback_auth', '202_saved_postbacks',
        '202_clicks', '202_ppc_accounts', '202_users_pref', '202_users'];

    /** @var list<array<int, mixed>> */
    private array $posted = [];

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::clear();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::clear();
        foreach ([[self::USER, self::CLICK], [self::OTHER, self::OTHERS_CLICK]] as [$user, $click]) {
            self::user($user);
            self::row('202_users_pref', ['user_id' => $user]);
            self::row('202_clicks', ['click_id' => $click, 'user_id' => $user, 'aff_campaign_id' => 1, 'landing_page_id' => 0, 'ppc_account_id' => 0,
                'click_cpc' => 0, 'click_payout' => 0, 'click_lead' => 0, 'click_filtered' => 0, 'click_bot' => 0, 'click_alp' => 0, 'click_time' => self::NOW]);
        }
    }

    private static function clear(): void
    {
        self::q('DELETE FROM 202_ppc_account_pixels WHERE ppc_account_id IN (990820, 990821)');
        foreach (self::TABLES as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::OTHER . ')');
        }
    }

    public function testNothingSetUpReadsAsNotSetUp(): void
    {
        $list = $this->api()->list();
        self::assertSame([], $list['unread']);
        $status = array_column($list['data'], 'status', 'key');
        foreach (array_keys(Registry::all()) as $id) {
            self::assertSame('not_set_up', $status[$id], $id);
        }
        self::assertSame(['postbacks' => 'waiting', 'traffic-sources' => 'not_set_up'], array_diff_key($status, Registry::all()));
        try {
            $this->api()->test('clickbank');
            self::fail('an integration without its secret was tested');
        } catch (ValidationException $e) {
            self::assertStringContainsString('not saved yet', $e->getFieldErrors()['key']);
        }
    }

    public function testEachProvidersTestVerifiesASampleAndRecordsNothing(): void
    {
        $this->saveSecrets(self::USER);
        // Another account's secret, which must not answer for this one.
        self::save(self::OTHER, 'jvzoo', 'JVSECRETVALUE9');
        $before = self::everyRow();
        foreach (array_keys(Registry::inbound()) as $id) {
            $answer = $this->api()->test($id)['data'];
            self::assertTrue($answer['passed'], json_encode($answer, JSON_THROW_ON_ERROR));
            self::assertNull($answer['sends']);
            self::assertStringContainsString('click ' . self::CLICK, end($answer['steps'])['detail']);
            self::assertSame($id === 'jvzoo' ? 6 : 3, count($answer['steps']), $id . ': each URL is walked');
            self::assertStringNotContainsString('SECRETVALUE', json_encode($answer, JSON_THROW_ON_ERROR));
        }
        self::assertSame($before, self::everyRow(), 'a test wrote a row');
        self::assertSame([], $this->posted, 'a test of what comes in sent something out');
    }

    public function testAnAccountWithNoClicksIsToldTheClickWasNotLookedFor(): void
    {
        self::save(self::USER, 'zaxaa', self::SECRETS['zaxaa']);
        self::q('DELETE FROM 202_clicks WHERE user_id = ' . self::USER);
        $answer = $this->api()->test('zaxaa')['data'];
        self::assertTrue($answer['passed']);
        self::assertSame([true, true, null], array_column($answer['steps'], 'ok'));
    }

    public function testAKeyTwoAccountsStoreFailsWhereItWouldForARealNotification(): void
    {
        self::save(self::USER, 'clickbank', 'CBSECRETVALUE1');
        self::save(self::OTHER, 'clickbank', 'CBSECRETVALUE1');
        $answer = $this->api()->test('clickbank')['data'];
        self::assertFalse($answer['passed']);
        self::assertStringContainsString('more than one Prosper202 account', $answer['steps'][0]['detail']);
    }

    public function testThePostbackTestChecksTheAccountsOwnToken(): void
    {
        $answer = $this->api()->test('postbacks')['data'];
        self::assertFalse($answer['passed']);
        self::assertStringContainsString('none yet', $answer['steps'][0]['detail']);

        $store = new PostbackAuthStore(new Connection(self::requireScratch()));
        $token = (string) $store->ensureCredentials(self::USER, time())->token;
        $before = self::everyRow();
        foreach ([PostbackAuthMode::TOKEN, PostbackAuthMode::SIGNED, PostbackAuthMode::OFF] as $mode) {
            $store->setMode(self::USER, $mode, time());
            $answer = $this->api()->test('postbacks');
            self::assertTrue($answer['data']['passed'], $mode->value . json_encode($answer));
            self::assertStringNotContainsString($token, json_encode($answer, JSON_THROW_ON_ERROR));
        }
        self::assertSame(array_diff_key($before, ['202_postback_auth' => 0]), array_diff_key(self::everyRow(), ['202_postback_auth' => 0]));
    }

    public function testASavedPostbackIsSaidToHaveItsOwnSetting(): void
    {
        $conn = new Connection(self::requireScratch());
        (new PostbackAuthStore($conn))->ensureCredentials(self::USER, time());
        (new SavedPostbackStore($conn))->create(self::OTHER, 'Another account\'s', null, null, 'page', time());
        self::assertStringNotContainsString('saved postback', $this->seen()['postbacks']['secret']['does']);

        (new SavedPostbackStore($conn))->create(self::USER, 'MaxBounty', PostbackAuthMode::SIGNED, null, 'page', time());
        self::assertStringEndsWith('. A saved postback goes by its own setting', $this->seen()['postbacks']['secret']['does']);
        self::assertTrue($this->api()->test('postbacks')['data']['passed'], 'the account\'s own token is what is tested');
    }

    public function testHealthIsWhatTheInboundLogHoldsOfTheAccount(): void
    {
        $this->saveSecrets(self::USER);
        self::received('jvzoo', 'recorded', 100);
        self::received('jvzoo', 'unknown_click', 200, 'No click 5 here');
        self::received('zaxaa', 'recorded', 100);
        self::received('zaxaa', 'unknown_click', 110);
        self::received('zaxaa', 'recorded', 120);
        self::received('clickbank', 'no_click', 130);
        self::received('paykickstart', 'recorded', 100, '', self::OTHER);
        self::received('gpb', 'recorded', 100);
        self::received('pb', 'recorded', 101);
        self::received('gpx', 'unauthenticated', 102, 'add p202_token');
        $seen = $this->seen();

        self::assertSame(['failing', 200, ['tries' => 2, 'failed' => 1, 'error_rate' => 0.5, 'since' => 100]],
            [$seen['jvzoo']['status'], $seen['jvzoo']['last_in_at'], $seen['jvzoo']['recent']]);
        self::assertStringContainsString('No click 5 here', $seen['jvzoo']['detail']);
        self::assertSame(['working', 120], [$seen['zaxaa']['status'], $seen['zaxaa']['last_in_at']]);
        self::assertSame(['waiting', 130, null], [$seen['clickbank']['status'], $seen['clickbank']['last_in_at'], $seen['clickbank']['recent']]);
        self::assertStringContainsString('none named a click', $seen['clickbank']['detail']);
        self::assertSame(['waiting', null], [$seen['paykickstart']['status'], $seen['paykickstart']['last_in_at']], 'another account\'s notification was counted');
        self::assertSame(['some_failed', 102, 3], [$seen['postbacks']['status'], $seen['postbacks']['last_in_at'], $seen['postbacks']['recent']['tries']]);

        $events = $this->api()->get('postbacks', [])['data']['events'];
        self::assertSame(['gpx', 'pb', 'gpb'], array_column($events, 'event'));
        self::assertSame([false, true, true], array_column($events, 'ok'));
        self::assertSame(['jvzoo', 'jvzoo'], array_column($this->api()->get('jvzoo', [])['data']['events'], 'event'));
    }

    public function testHealthOfWhatIsSentIsTheDeliveryLogsPerEndpoint(): void
    {
        $good = self::webhook();
        $bad = self::webhook('https://bad.example/x?key=SECRETVALUE');
        $dead = self::webhook('https://dead.example/', 'dead');
        $gone = self::webhook('https://gone.example/', 'disabled');
        self::webhook('https://theirs.example/', 'active', self::OTHER);
        self::outbox($good, 100, 'delivered');
        self::outbox($good, 110, 'pending', ['attempts' => 0]);
        self::outbox($bad, 100, 'delivered');
        self::outbox($bad, 120, 'pending', ['attempts' => 3, 'last_response_body' => 'see https://bad.example/x?key=SECRETVALUE']);
        self::q("UPDATE 202_users_pref SET lpo_bridge_config = '{\"webhook_id\":$good}' WHERE user_id = " . self::USER);
        self::row('202_destinations', ['user_id' => self::USER, 'type' => 'ga4', 'name' => 'Store GA4', 'enabled' => 0, 'settings' => '{}',
            'credentials' => '', 'created_at' => 1, 'updated_at' => 1]);
        $destination = (int) self::requireScratch()->insert_id;
        foreach ([['conversion', 'sent', 100, 101], ['test', 'failed', 130, null]] as [$kind, $status, $at, $sent]) {
            self::row('202_destination_deliveries', ['user_id' => self::USER, 'destination_id' => $destination, 'kind' => $kind, 'status' => $status,
                'next_attempt_at' => $at, 'created_at' => $at, 'sent_at' => $sent]);
        }
        $seen = $this->seen();

        self::assertSame(['Landing Page Optimizer', 'working', 100, 1], [$seen["webhook-$good"]['name'], $seen["webhook-$good"]['status'],
            $seen["webhook-$good"]['last_out_at'], $seen["webhook-$good"]['recent']['tries']]);
        self::assertSame(['Webhook to https://bad.example', 'failing', 0.5], [$seen["webhook-$bad"]['name'], $seen["webhook-$bad"]['status'], $seen["webhook-$bad"]['recent']['error_rate']]);
        foreach ([$dead => 'kept failing', $gone => 'address is gone (410)'] as $id => $because) {
            self::assertSame('failing', $seen["webhook-$id"]['status']);
            self::assertStringContainsString($because, $seen["webhook-$id"]['detail']);
            self::assertStringContainsString('reviving it sends them', $seen["webhook-$id"]['detail']);
        }
        self::assertCount(4, array_filter(array_keys($seen), static fn (string $k): bool => str_starts_with($k, 'webhook-')));
        self::assertSame(['off', 101, 0], [$seen["destination-$destination"]['status'], $seen["destination-$destination"]['last_out_at'],
            $seen["destination-$destination"]['recent']['failed']], 'a test is no delivery');
        self::assertStringNotContainsString('SECRETVALUE', json_encode($seen, JSON_THROW_ON_ERROR));
        self::assertCount(2, $this->api()->get("webhook-$bad", [])['data']['events']);
        self::assertSame([], $this->posted, 'reading a connection sent something');
    }

    public function testABacklogDoesNotHideHowAWebhookWasDoing(): void
    {
        $busy = self::webhook();
        self::outbox($busy, 90, 'delivered');
        self::outbox($busy, 100, 'failed', ['attempts' => 5]);
        for ($i = 0; $i < 130; $i++) {
            self::outbox($busy, 200 + $i, 'pending', ['attempts' => 0]);
        }
        $new = self::webhook('https://new.example/');
        self::outbox($new, 100, 'pending', ['attempts' => 0]);
        $seen = $this->seen();

        self::assertSame(['failing', 90, ['tries' => 2, 'failed' => 1, 'error_rate' => 0.5, 'since' => 90]],
            [$seen["webhook-$busy"]['status'], $seen["webhook-$busy"]['last_out_at'], $seen["webhook-$busy"]['recent']]);
        self::assertSame('waiting', $seen["webhook-$new"]['status']);
        self::assertStringContainsString('are queued', $seen["webhook-$new"]['detail']);
    }

    public function testAProviderWhoseEventsTheLogNoLongerKeepsIsNotSaidToHaveSentNone(): void
    {
        self::save(self::USER, 'zaxaa', self::SECRETS['zaxaa']);
        self::received('gpx', 'recorded', 100);
        self::assertSame('waiting', $this->seen()['zaxaa']['status']);
        $values = implode(', ', array_fill(0, 1000, '(' . self::USER . ", 100, 'gpx', 'GET', 200, 'recorded', 1, '', '')"));
        for ($i = 0; $i < 5; $i++) {
            self::q('INSERT INTO 202_inbound_log (user_id, received_at, endpoint, method, http_status, outcome, accepted, reason, auth) VALUES ' . $values);
        }
        $zaxaa = $this->seen()['zaxaa'];
        self::assertSame('no_history', $zaxaa['status']);
        self::assertStringNotContainsString('has arrived yet', $zaxaa['detail']);
    }

    public function testASignedTestEventIsSentOnceAndNothingIsKeptOfIt(): void
    {
        $id = self::webhook();
        $before = self::everyRow();
        $answer = $this->api()->test("webhook-$id")['data'];
        self::assertTrue($answer['passed'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertCount(1, $this->posted);
        $body = json_decode((string) $this->posted[0][CURLOPT_POSTFIELDS], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(['webhook.test.v1', ['test' => true]], [$body['type'], $body['data']]);
        self::assertNotSame([], preg_grep('/^webhook-signature: v1,/i', $this->posted[0][CURLOPT_HTTPHEADER]));
        self::assertSame($before, self::everyRow());

        $answer = $this->api(status: 500, body: 'whsec_echo ' . self::WEBHOOK_SECRET)->test("webhook-$id")['data'];
        self::assertFalse($answer['passed']);
        self::assertStringContainsString('HTTP 500', $answer['steps'][0]['detail']);
        self::assertStringNotContainsString(self::WEBHOOK_SECRET, json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame($before, self::everyRow());
        try {
            $this->api(self::OTHER)->test("webhook-$id");
            self::fail('another account tested the webhook');
        } catch (NotFoundException) {
            self::assertCount(2, $this->posted);
        }
    }

    public function testSlacksTestPostsOneMessageToTheAccountsOwnWebhook(): void
    {
        self::save(self::USER, 'slack', self::SECRETS['slack']);
        self::save(self::OTHER, 'slack', 'https://hooks.example/services/OTHER');
        $answer = $this->api()->test('slack')['data'];
        self::assertTrue($answer['passed'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame([self::SECRETS['slack']], array_column($this->posted, CURLOPT_URL));
        self::assertSame('no_history', $this->seen()['slack']['status'], 'a log that forgets does not say that nothing was sent');
        $notice = ['channel' => 'slack', 'endpoint_id' => self::USER, 'user_id' => self::USER, 'event_name' => 'failed_login', 'payload' => 'buyer SECRETVALUE',
            'attempts' => 1, 'next_attempt_at' => 1, 'updated_at' => 100];
        self::row('202_outbox', $notice + ['message_id' => 'a', 'status' => 'delivered', 'created_at' => 100]);
        self::row('202_outbox', ['user_id' => self::OTHER, 'endpoint_id' => self::OTHER] + $notice + ['message_id' => 'b', 'status' => 'failed', 'created_at' => 101]);
        self::assertSame(['working', 100], [$this->seen()['slack']['status'], $this->seen()['slack']['last_out_at']]);
        self::row('202_outbox', $notice + ['message_id' => 'c', 'status' => 'pending', 'created_at' => 102, 'last_response_body' => 'the webhook answered 503']);
        $slack = $this->api()->get('slack', [])['data'];
        self::assertSame(['failing', 'The newest notice did not go through: the webhook answered 503'], [$slack['status'], $slack['detail']]);
        self::assertSame([['failed_login', null], ['failed_login', true]], array_map(static fn (array $e): array => [$e['event'], $e['ok']], $slack['events']));
        self::assertStringContainsString('channel=slack', $slack['log']['api']);
        self::assertStringNotContainsString('SECRETVALUE', json_encode($slack, JSON_THROW_ON_ERROR));
        $answer = $this->api(status: 404, body: 'no_service')->test('slack')['data'];
        self::assertFalse($answer['passed']);
        self::assertStringNotContainsString('SECRETVALUE', json_encode($answer, JSON_THROW_ON_ERROR));
    }

    public function testAppsAdAccountsAndNetworksAreListedAndAForgedPostbackDoesNotFailOne(): void
    {
        self::row('202_app_registrations', ['user_id' => self::USER, 'platform' => 'ios', 'app_key' => '990820', 'app_name' => 'My app', 'app_token' => 'SECRETVALUE', 'created_at' => 1, 'updated_at' => 1]);
        $app = (int) self::requireScratch()->insert_id;
        foreach (['valid' => 100, 'invalid' => 200] as $state => $at) {
            self::row('202_app_postbacks', ['user_id' => self::USER, 'registration_id' => $app, 'received_at' => $at, 'protocol' => 'skadnetwork', 'ad_network_id' => 'x',
                'transaction_id' => "t$at", 'app_id' => 990820, 'attribution_signature' => '', 'signature_state' => $state, 'dedupe_hash' => sha1("p$at"), 'raw_payload' => '', 'created_at' => $at]);
        }
        self::row('202_app_registrations', ['user_id' => self::USER, 'platform' => 'android', 'app_key' => 'com.x', 'app_name' => 'Other app', 'app_token' => 'SECRETVALUE2', 'created_at' => 1, 'updated_at' => 1]);
        $android = (int) self::requireScratch()->insert_id;
        self::row('202_ad_connections', ['user_id' => self::USER, 'platform' => 'openai_ads', 'account_ref' => 'a1', 'name' => 'Ads', 'currency' => 'USD', 'timezone' => 'UTC',
            'credentials' => '', 'setup' => '{}', 'status' => 'key_refused', 'last_error' => 'refused', 'checked_at' => 5, 'created_at' => 1, 'updated_at' => 1]);
        $ad = (int) self::requireScratch()->insert_id;
        self::row('202_dni_networks', ['user_id' => self::USER, 'networkId' => 'n', 'name' => 'Net', 'type' => 'Cake', 'apiKey' => 'DNISECRETVALUE', 'affiliateId' => '1',
            'processed' => 1, 'shortDescription' => '', 'favIcon' => '', 'time' => 1]);
        $network = (int) self::requireScratch()->insert_id;
        $seen = $this->seen();

        self::assertSame(['working', 200, 2, 1], [$seen["app-$app"]['status'], $seen["app-$app"]['last_in_at'], $seen["app-$app"]['recent']['tries'], $seen["app-$app"]['recent']['failed']]);
        self::assertSame('waiting', $seen["app-$android"]['status']);
        self::assertSame(['failing', false], [$seen["ad-$ad"]['status'], $seen["ad-$ad"]['secret']['stored']]);
        self::assertSame(['no_history', true, null], [$seen["network-$network"]['status'], $seen["network-$network"]['secret']['stored'], $seen["network-$network"]['test']]);
        self::assertStringNotContainsString('SECRETVALUE', json_encode($seen, JSON_THROW_ON_ERROR));
        foreach (["app-$app", "network-$network", 'traffic-sources'] as $untestable) {
            try {
                $this->api()->test($untestable);
                self::fail($untestable . ' was tested');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('key', $e->getFieldErrors());
            }
        }
    }

    public function testATrafficSourcePostbackIsSetUpOnceAnAccountHasOne(): void
    {
        self::row('202_ppc_accounts', ['ppc_account_id' => 990821, 'user_id' => self::OTHER, 'ppc_network_id' => 1, 'ppc_account_name' => 'theirs', 'ppc_account_deleted' => 0, 'ppc_account_time' => 1]);
        self::row('202_ppc_account_pixels', ['ppc_account_id' => 990821, 'pixel_type_id' => 4, 'pixel_code' => 'https://t.example/']);
        self::assertSame('not_set_up', $this->seen()['traffic-sources']['status']);
        self::row('202_ppc_accounts', ['ppc_account_id' => 990820, 'user_id' => self::USER, 'ppc_network_id' => 1, 'ppc_account_name' => 'mine', 'ppc_account_deleted' => 0, 'ppc_account_time' => 1]);
        self::row('202_ppc_account_pixels', ['ppc_account_id' => 990820, 'pixel_type_id' => 4, 'pixel_code' => 'https://t.example/']);
        self::assertSame('waiting', $this->seen()['traffic-sources']['status']);
    }

    public function testARoleSeesTheConnectionsOfItsOwnPages(): void
    {
        $this->saveSecrets(self::USER);
        self::received('jvzoo', 'unknown_click', 200, 'No click 5 here');
        $id = self::webhook();
        $integrations = $this->api(may: ['access_to_api_integrations']);
        $keys = array_column($integrations->list()['data'], null, 'key');
        self::assertArrayHasKey("webhook-$id", $keys);
        self::assertArrayNotHasKey('traffic-sources', $keys);
        self::assertSame('The newest IPN was refused.', $keys['jvzoo']['detail'], 'the reason is the inbound log\'s, which needs Setup');
        self::assertNull($keys['jvzoo']['log']);
        self::assertNull($integrations->get('jvzoo', [])['data']['events']);
        $setup = $this->api(may: ['access_to_setup_section']);
        self::assertSame([], $setup->list()['data'], 'sent conversions need campaign data');
        foreach (["webhook-$id", 'jvzoo', 'webhook-999999999', 'nonsense'] as $hidden) {
            try {
                $setup->test($hidden);
                self::fail($hidden . ' was tested');
            } catch (NotFoundException) {
                self::assertSame([], $this->posted);
            }
        }
    }

    public function testATestThatIsAnotherEndpointsAsksForThatEndpointsScope(): void
    {
        self::row('202_destinations', ['user_id' => self::USER, 'type' => 'ga4', 'name' => 'Store GA4', 'enabled' => 1, 'settings' => '{}', 'credentials' => '', 'created_at' => 1, 'updated_at' => 1]);
        $id = (int) self::requireScratch()->insert_id;
        $asked = [];
        $api = new IntegrationsController(self::requireScratch(), self::USER, static fn (): bool => true, static function (string $scope) use (&$asked): void {
            $asked[] = $scope;
            throw new \DomainException('refused');
        });
        try {
            $api->test("destination-$id");
            self::fail('the destination was tested without its scope');
        } catch (\DomainException $e) {
            self::assertSame('refused', $e->getMessage());
        }
        self::assertSame(['destinations:write'], $asked);
        self::assertSame([], self::everyRow()['202_destination_deliveries']);
    }

    public function testABodyIsRefusedAndAnUnreadGroupIsNamed(): void
    {
        self::save(self::USER, 'zaxaa', self::SECRETS['zaxaa']);
        try {
            $this->api()->test('zaxaa', ['real' => true]);
            self::fail('a body was ignored');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('real', $e->getFieldErrors());
        }
        self::q('RENAME TABLE 202_dni_networks TO 202_dni_networks_away');
        $log = ini_set('error_log', '/dev/null');
        try {
            $list = $this->api()->list();
        } finally {
            ini_set('error_log', (string) $log);
            self::q('RENAME TABLE 202_dni_networks_away TO 202_dni_networks');
        }
        self::assertSame(['network'], $list['unread']);
        self::assertNotSame([], $list['data']);
    }

    private const WEBHOOK_SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    /** @param list<string>|null $may */
    private function api(int $user = self::USER, ?array $may = null, int $status = 200, string $body = 'ok'): IntegrationsController
    {
        $sender = new WebhookSender(new WebhookGuard(static fn (): array => ['93.184.216.34'], ''), function (array $options) use ($status, $body): array {
            $this->posted[] = $options;

            return ['status' => $status, 'error' => null, 'primary_ip' => null, 'location' => null, 'body' => $body];
        });

        return new IntegrationsController(self::requireScratch(), $user, static fn (string $p): bool => $may === null || in_array($p, $may, true),
            static function (): void {
            }, $sender);
    }

    /** @return array<string, array<string, mixed>> the list by key, with no group unread */
    private function seen(): array
    {
        $list = $this->api()->list();
        self::assertSame([], $list['unread']);

        return array_column($list['data'], null, 'key');
    }

    private function saveSecrets(int $user): void
    {
        self::assertSame(array_keys(Registry::all()), array_values(array_intersect(array_keys(Registry::all()), array_keys(self::SECRETS))), 'a new integration needs a secret here');
        foreach (self::SECRETS as $id => $secret) {
            self::save($user, $id, $secret);
        }
    }

    private static function save(int $user, string $id, string $secret): void
    {
        $manifest = Registry::get($id)->secret;
        (new AccountSecret(new Connection(self::requireScratch()), $user, $manifest))->save($manifest->parse($secret), $user, 'api');
    }

    private static function received(string $endpoint, string $outcome, int $at, string $reason = '', int $user = self::USER): void
    {
        self::row('202_inbound_log', ['user_id' => $user, 'received_at' => $at, 'endpoint' => $endpoint, 'method' => 'POST', 'http_status' => 200,
            'outcome' => $outcome, 'accepted' => $outcome === 'recorded' ? 1 : 0, 'reason' => $reason, 'auth' => '']);
    }

    private static function webhook(string $url = 'https://hooks.example/p202?key=SECRETVALUE', string $status = 'active', int $user = self::USER): int
    {
        self::row('202_ltv_webhooks', ['user_id' => $user, 'webhook_url' => $url, 'webhook_secret' => self::WEBHOOK_SECRET, 'subscribed_events' => '',
            'status' => $status, 'created_at' => 1, 'updated_at' => 1]);

        return (int) self::requireScratch()->insert_id;
    }

    /** @param array<string, mixed> $more */
    private static function outbox(int $webhook, int $at, string $status, array $more = []): void
    {
        self::row('202_outbox', $more + ['channel' => 'webhook', 'endpoint_id' => $webhook, 'user_id' => self::USER, 'event_name' => 'customer.updated',
            'message_id' => bin2hex(random_bytes(12)), 'payload' => '{}', 'status' => $status, 'next_attempt_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
    }

    /** @return array<string, list<array<string, mixed>>> every row of both accounts, and of the ledger, by table */
    private static function everyRow(): array
    {
        $rows = [];
        foreach ([...self::TABLES, '202_conversion_logs', '202_held_payment_notifications'] as $table) {
            $rows[$table] = self::requireScratch()->query("SELECT * FROM $table WHERE user_id IN (0, " . self::USER . ', ' . self::OTHER . ')')->fetch_all(MYSQLI_ASSOC);
        }

        return $rows;
    }
}
