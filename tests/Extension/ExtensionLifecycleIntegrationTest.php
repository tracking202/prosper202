<?php

declare(strict_types=1);

namespace Tests\Extension;

use Api\V3\Auth;
use Api\V3\AuthException;
use Api\V3\Controllers\ExtensionsController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Bridge\EventBridge;
use Prosper202\Database\Connection;
use Prosper202\Delivery\DeliveryLog;
use Prosper202\Extension\CompatibilitySweep;
use Prosper202\Extension\ExtensionCaller;
use Prosper202\Extension\ExtensionLifecycle;
use Prosper202\Extension\HealthSweep;
use Prosper202\Extension\UiSlots;
use Prosper202\Integrations\Connections;
use Prosper202\Ltv\LtvInputException;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Ltv\WebhookDispatcher;
use Prosper202\User\ApiKeyStore;
use Prosper202\User\UserDataPurge;
use Prosper202\Webhooks\StandardWebhook;

/**
 * An extension's whole life through the API's controller on a real server:
 * install, activate, events, quarantine, upgrade, rollback, uninstall. Only
 * the network is replaced, at WebhookSender's transport.
 *
 * @group integration
 */
final class ExtensionLifecycleIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const int OWNER = 9871;
    private const int OTHER = 9872;
    private const array GRANT = ['grant' => ['reports:read', 'conversions:read']];
    private const array FEATURES = ['learning' => true];

    /** @var list<array{url: string, headers: list<string>, body: string}> */
    private array $sent = [];
    private int $answer = 200;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
        if (!defined('PROSPER202_VERSION')) {
            define('PROSPER202_VERSION', '1.9.80');
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
        $this->clean();
        self::q("INSERT IGNORE INTO 202_roles SET role_id = 1, role_name = 'Super user'");
        foreach ([self::OWNER, self::OTHER] as $user) {
            self::user($user);
            self::q("UPDATE 202_users SET user_active = 1, user_deleted = 0 WHERE user_id = $user");
            self::q("INSERT INTO 202_user_role SET user_id = $user, role_id = 1");
        }
        $this->sent = [];
        $this->answer = 200;
    }

    protected function tearDown(): void
    {
        if (self::$db !== null) {
            $this->clean();
        }
    }

    public function testInstallingNeedsTheAcknowledgementAndTheGrant(): void
    {
        $manifest = ['manifest' => ManifestFixture::json()];
        $this->refused(ValidationException::class, 'acknowledge_unsigned', fn () => $this->api()->install($manifest + self::GRANT));
        $this->refused(ValidationException::class, 'grant', fn () => $this->api()->install($manifest + ['acknowledge_unsigned' => true]));
        $this->refused(ValidationException::class, 'grant.0', fn () => $this->api()->install($manifest + [
            'acknowledge_unsigned' => true, 'grant' => ['ltv:write'],
        ]));
        $this->refused(ValidationException::class, 'colour', fn () => $this->api()->install($manifest + ['colour' => 'red']));
        self::assertSame([], $this->api()->list()['data'], 'a refusal installs nothing');

        $view = $this->install()['data'];
        self::assertFalse($view['signed']);
        self::assertSame('installed', $view['status']);
        self::assertSame(['reports:read', 'conversions:read'], $view['granted']);
        self::assertSame(['token'], $view['missing_settings']);
        self::assertSame(0, $this->rowsIn('202_api_keys'), 'nothing is usable until it is activated');
        $this->refused(ConflictException::class, null, fn () => $this->install());
        $this->refused(NotFoundException::class, null, fn () => $this->api(self::OTHER)->get(ManifestFixture::ID));
    }

    public function testNobodyGrantsWhatTheirOwnKeyDoesNotHold(): void
    {
        $key = $this->key(self::OWNER, 'extensions:write,reports:read');
        $api = $this->controller(self::OWNER, $this->signIn($key));

        $this->refused(ValidationException::class, 'grant.1', fn () => $api->install([
            'manifest' => ManifestFixture::json(), 'acknowledge_unsigned' => true,
        ] + self::GRANT));

        // Nor turns on what someone else granted.
        $this->install();
        $this->setToken();
        $e = $this->refused(ConflictException::class, null, fn () => $api->activate(ManifestFixture::ID, []));
        self::assertStringContainsString('conversions:read', $e->getMessage());
    }

    public function testABadSignatureIsRefusedWhateverIsAcknowledged(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $package = ManifestFixture::signed(ManifestFixture::json(), $pair);
        $package['manifest'] .= ' ';
        $this->refused(ValidationException::class, 'signature', fn () => $this->api()->install(
            $package + self::GRANT + ['acknowledge_unsigned' => true]
        ));
    }

    public function testASignedExtensionStaysWithItsPublisher(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $package = ManifestFixture::signed(ManifestFixture::json(), $pair);
        $this->refused(ValidationException::class, 'trust_publisher_key', fn () => $this->api()->install($package + self::GRANT));
        $fingerprint = $this->api()->validate($package)['data']['publisher_key_fingerprint'];
        $view = $this->api()->install($package + self::GRANT + ['trust_publisher_key' => $fingerprint])['data'];
        self::assertTrue($view['signed']);
        self::assertSame($fingerprint, $view['publisher_key_fingerprint']);

        $next = ManifestFixture::json(['version' => '1.1.0']);
        $this->refused(ValidationException::class, 'signature', fn () => $this->api()->upgrade(ManifestFixture::ID, [
            'manifest' => $next, 'acknowledge_unsigned' => true,
        ]));
        $other = ManifestFixture::signed($next, sodium_crypto_sign_keypair());
        $this->refused(ValidationException::class, 'public_key', fn () => $this->api()->upgrade(ManifestFixture::ID, $other));
        self::assertSame('1.1.0', $this->api()->upgrade(ManifestFixture::ID, ManifestFixture::signed($next, $pair))['data']['version']);
    }

    public function testActivationGivesACredentialThatHoldsTheGrantAndEndsWithIt(): void
    {
        $this->install();
        $e = $this->refused(ConflictException::class, null, fn () => $this->api()->activate(ManifestFixture::ID, []));
        self::assertStringContainsString('token', $e->getMessage());
        $this->setToken();
        $credentials = $this->api()->activate(ManifestFixture::ID, [])['data']['credentials'];

        $auth = $this->signIn($credentials['api_key']);
        self::assertSame(ManifestFixture::ID, $auth->extension()?->id);
        self::assertSame(120, $auth->extension()->requestsPerMinute);
        self::assertTrue($auth->hasScope('reports:read'));
        self::assertFalse($auth->hasScope('campaigns:stage'), 'asked for and not granted');
        self::assertFalse($auth->hasScope('extensions:read'));
        $row = $this->one('SELECT * FROM 202_api_keys WHERE user_id = ' . self::OWNER);
        self::assertStringNotContainsString($credentials['api_key'], json_encode($row, JSON_THROW_ON_ERROR), 'only the hash is kept');
        self::assertSame(ApiKeyStore::hash($credentials['api_key']), $row['key_hash']);

        $self = $this->controller(self::OWNER, $auth)->self()['data'];
        self::assertSame('s3cret-token', ((array) $self['secrets'])['token']);
        ExtensionApiRecord::assertSelf($self);
        self::assertStringNotContainsString('s3cret-token', json_encode($this->api()->get(ManifestFixture::ID), JSON_THROW_ON_ERROR));
        $this->refused(AuthException::class, null, fn () => $this->api()->self());

        $rotated = $this->api()->rotateCredentials(ManifestFixture::ID, [])['data']['credentials'];
        $this->refused(AuthException::class, null, fn () => $this->signIn($credentials['api_key']));
        $this->signIn($rotated['api_key']);

        $this->api()->deactivate(ManifestFixture::ID, []);
        $this->refused(AuthException::class, null, fn () => $this->signIn($rotated['api_key']));
        self::assertSame(0, $this->rowsIn('202_api_keys'));
        self::assertSame(0, $this->rowsIn('202_ltv_webhooks'));
        self::assertSame('inactive', $this->api()->get(ManifestFixture::ID)['data']['status']);
    }

    public function testOnlyGrantedEventsAreQueuedAndOnlyForItsAccount(): void
    {
        $this->activate();
        $conn = new Connection(self::$db);
        EventBridge::emit($conn, self::OWNER, 'conversion.recorded', ['click_id' => 5]);
        EventBridge::emit($conn, self::OWNER, 'customer.updated', ['customer_id' => 5]);
        EventBridge::emit($conn, self::OTHER, 'conversion.recorded', ['click_id' => 6]);
        self::assertSame(['conversion.recorded'], $this->queued());

        $this->api()->deactivate(ManifestFixture::ID, []);
        EventBridge::emit($conn, self::OWNER, 'conversion.recorded', ['click_id' => 7]);
        self::assertSame([], $this->queued());

        $this->api()->uninstall(ManifestFixture::ID, []);
        $this->install(['grant' => []]);
        $this->setToken();
        $this->api()->activate(ManifestFixture::ID, []);
        EventBridge::emit($conn, self::OWNER, 'conversion.recorded', ['click_id' => 8]);
        self::assertSame([], $this->queued(), 'granted nothing is sent nothing');
    }

    public function testAnExtensionIsNotSentTheInstallsHostedIdentity(): void
    {
        $this->activate();
        self::q("UPDATE 202_users SET install_hash = 'hosted-identity' WHERE user_id = " . self::OWNER);
        $conn = new Connection(self::$db);
        (new MysqlWebhookRepository($conn))->create(self::OWNER, 'https://plain.example.com/hook', []);
        EventBridge::emit($conn, self::OWNER, 'conversion.recorded', ['click_id' => 5]);

        $data = [];
        $rows = self::$db->query('SELECT w.extension_id, d.payload FROM 202_outbox d
            JOIN 202_ltv_webhooks w ON w.webhook_id = d.endpoint_id AND w.user_id = d.user_id WHERE d.channel = \'webhook\' AND d.user_id = ' . self::OWNER);
        self::assertInstanceOf(\mysqli_result::class, $rows);
        foreach ($rows->fetch_all(MYSQLI_ASSOC) as $row) {
            $data[$row['extension_id'] === null ? 'account' : 'extension'] = json_decode((string) $row['payload'], true)['data'];
        }
        self::assertSame(['account', 'extension'], array_values(array_intersect(['account', 'extension'], array_keys($data))));
        self::assertSame('hosted-identity', $data['account']['install']['install_hash']);
        self::assertArrayNotHasKey('install_hash', $data['extension']['install']);
        self::assertSame(self::OWNER, $data['extension']['install']['user_id']);
        self::assertSame(['click_id' => 5], $data['extension']['payload']);
    }

    public function testAnEventOffForTheHostedBridgeStillReachesAnExtensionGrantedIt(): void
    {
        $this->install([
            'manifest' => ManifestFixture::json(['permissions' => ['ltv:read'], 'events' => ['engagement.recorded'], 'settings' => null]),
            'grant' => ['ltv:read'],
        ]);
        $this->api()->activate(ManifestFixture::ID, []);
        $hooks = new MysqlWebhookRepository(new Connection(self::$db));
        $hooks->create(self::OWNER, 'https://plain.example.com/hook', []);
        EventBridge::emitIfEnabled(new Connection(self::$db), self::OWNER, 'engagement.recorded', ['kind' => 'open']);
        self::assertSame(['engagement.recorded'], $this->queued(), 'the extension, and not the plain webhook');
    }

    public function testItsWebhookAndKeyAreChangedOnlyThroughTheExtension(): void
    {
        $credentials = $this->activate();
        $webhook = (int) $this->api()->get(ManifestFixture::ID)['data']['webhook_id'];
        $hooks = new MysqlWebhookRepository(new Connection(self::$db));
        $this->refused(LtvInputException::class, null, fn () => $hooks->delete(self::OWNER, $webhook));
        $this->refused(LtvInputException::class, null, fn () => $hooks->rotateSecret(self::OWNER, $webhook, 0, time()));
        $this->refused(\DomainException::class, null, fn () => ApiKeyStore::replace(
            self::$db,
            self::OWNER,
            ApiKeyStore::hash($credentials['api_key']),
            'k' . bin2hex(random_bytes(12)),
            time()
        ));
    }

    public function testACoreItWasNotMadeForQuarantinesItAndAVersionThatFitsEndsThat(): void
    {
        $credentials = $this->activate();
        self::q("UPDATE 202_extensions SET checked_for = '1.9.79/1.0'");
        $conn = new Connection(self::$db);
        $without = new CompatibilitySweep($conn, ['learning' => false]);
        self::assertSame(['quarantined' => 1, 'restored' => 0, 'unchanged' => 0, 'failed' => 0], $without->run(time()));
        self::assertSame(0, $without->run(time())['unchanged'], 'checked once per core');

        $view = $this->api()->get(ManifestFixture::ID)['data'];
        self::assertSame('quarantined', $view['status']);
        self::assertStringContainsString('learning', $view['status_reason']);
        $this->refused(AuthException::class, null, fn () => $this->signIn($credentials['api_key']));
        EventBridge::emit($conn, self::OWNER, 'conversion.recorded', ['click_id' => 5]);
        self::assertSame([], $this->queued());
        $hooks = new MysqlWebhookRepository($conn);
        $this->refused(LtvInputException::class, null, fn () => $hooks->revive(self::OWNER, (int) $view['webhook_id'], false, time()));
        self::assertStringContainsString('My Account › Extensions', $hooks->get(self::OWNER, (int) $view['webhook_id'])['status_reason']);

        $this->api()->upgrade(ManifestFixture::ID, $this->unsigned([
            'version' => '1.0.1', 'requires' => ['core_api' => 'v3', 'features' => []],
        ]));
        self::assertSame('active', $this->api()->get(ManifestFixture::ID)['data']['status']);
        $this->signIn($credentials['api_key']);
        EventBridge::emit($conn, self::OWNER, 'conversion.recorded', ['click_id' => 6]);
        self::assertSame(['conversion.recorded'], $this->queued());
    }

    public function testAManifestThisCoreCannotReadIsQuarantinedListedAndRemovable(): void
    {
        $this->activate();
        self::q("UPDATE 202_extension_versions SET manifest = REPLACE(manifest, 'conversion.recorded.v1', 'conversion.retired.v1')");
        self::q("UPDATE 202_extensions SET checked_for = ''");
        self::assertSame(1, (new CompatibilitySweep(new Connection(self::$db), self::FEATURES))->run(time())['quarantined']);
        $list = $this->api()->list()['data'];
        self::assertSame('quarantined', $list[0]['status']);
        self::assertNull($list[0]['manifest']);
        self::assertSame('unknown', $this->api()->uninstall(ManifestFixture::ID, [])['data']['service_records']['on_uninstall']);
        self::assertSame(0, $this->rowsIn('202_integration_secrets'));
    }

    public function testAnUpgradeAsksForNewPermissionsAndMovesTheServiceFirst(): void
    {
        $this->activate();
        $more = $this->unsigned(['version' => '1.1.0', 'permissions' => ['reports:read', 'conversions:read', 'campaigns:stage', 'clicks:read']]);
        $this->refused(ValidationException::class, 'grant', fn () => $this->api()->upgrade(ManifestFixture::ID, $more));

        $this->answer = 500;
        $e = $this->refused(UpstreamUnavailableException::class, null, fn () => $this->api()->upgrade(
            ManifestFixture::ID,
            $more + ['grant' => ['clicks:read']]
        ));
        self::assertStringContainsString('HTTP 500', $e->getMessage());
        self::assertSame('1.0.0', $this->api()->get(ManifestFixture::ID)['data']['version'], 'a refused migration changes nothing');

        $this->answer = 204;
        $this->sent = [];
        $view = $this->api()->upgrade(ManifestFixture::ID, $more + ['grant' => ['clicks:read']])['data'];
        self::assertSame(['1.1.0', ['clicks:read'], '1.0.0'], [$view['version'], $view['granted'], $view['rollback_to']]);
        self::assertSame('extension:self,clicks:read', $this->one('SELECT scope FROM 202_api_keys WHERE user_id = ' . self::OWNER)['scope']);
        self::assertSame([], $view['events_sent']);
        [$request] = $this->sent;
        self::assertSame('https://analytics.example.com/migrate', $request['url']);
        $this->assertSignedByTheExtensionsSecret($request);
        $data = json_decode($request['body'], true, 16, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"direction":"upgrade"', $request['body']);
        self::assertStringContainsString('extension.migrate', json_encode($data, JSON_THROW_ON_ERROR));
        ExtensionApiRecord::assertHook('extension.migrate', $request['body']);

        $this->refused(ConflictException::class, null, fn () => $this->api()->upgrade(ManifestFixture::ID, $this->unsigned(['version' => '1.0.5'])));
        $this->refused(ValidationException::class, 'manifest.id', fn () => $this->api()->upgrade(
            ManifestFixture::ID,
            $this->unsigned(['id' => 'com.example.other', 'version' => '2.0.0'])
        ));
    }

    public function testARollbackReturnsTheVersionBeforeWithItsGrant(): void
    {
        $credentials = $this->activate();
        $this->refused(ConflictException::class, null, fn () => $this->api()->returnToPrevious(ManifestFixture::ID, []));
        $this->api()->upgrade(ManifestFixture::ID, $this->unsigned(['version' => '1.1.0']) + ['grant' => ['reports:read']]);
        $this->sent = [];

        $view = $this->api()->returnToPrevious(ManifestFixture::ID, [])['data'];
        self::assertSame(['1.0.0', self::GRANT['grant'], null], [$view['version'], $view['granted'], $view['rollback_to']]);
        self::assertStringContainsString('"direction":"downgrade"', $this->sent[0]['body']);
        self::assertTrue($this->signIn($credentials['api_key'])->hasScope('conversions:read'), 'the same key, with the earlier grant');

        $this->api()->upgrade(ManifestFixture::ID, $this->unsigned(['version' => '1.2.0', 'migrations' => ['reversible' => false]]));
        $this->sent = [];
        $e = $this->refused(ConflictException::class, null, fn () => $this->api()->returnToPrevious(ManifestFixture::ID, []));
        self::assertStringContainsString('cannot be undone', $e->getMessage());
        self::assertSame([], $this->sent);
        self::assertSame('1.2.0', $this->api()->get(ManifestFixture::ID)['data']['version']);
    }

    public function testAPlanIsWhatTheWriteThenDoesAndIsRefusedAsItWouldBe(): void
    {
        $id = ManifestFixture::ID;
        $holds = function (array $plan) use ($id): void {
            $view = $this->api()->get($id)['data'];
            self::assertEquals($plan, array_intersect_key($view, $plan));
        };
        $this->refused(ValidationException::class, 'grant', fn () => $this->api()->planned('install', null, $this->unsigned()));
        $this->refused(ValidationException::class, 'acknowledge_unsigned', fn () => $this->api()->planned('install', null, ['manifest' => ManifestFixture::json()] + self::GRANT));
        $this->refused(ValidationException::class, 'colour', fn () => $this->api()->planned('deactivate', $id, ['colour' => 'red']));
        $package = $this->unsigned() + self::GRANT;
        $plan = $this->api()->planned('install', null, $package);
        self::assertSame(['installed', '1.0.0', false, self::GRANT['grant']], [$plan['status'], $plan['version'], $plan['signed'], $plan['granted']]);
        self::assertSame([], $this->api()->list()['data'], 'a plan installs nothing');
        $this->api()->install($package);
        $holds($plan);
        $this->refused(ConflictException::class, null, fn () => $this->api()->planned('install', null, $package));
        $this->refused(ConflictException::class, null, fn () => $this->api()->planned('deactivate', $id, []));
        $this->refused(ConflictException::class, null, fn () => $this->api()->planned('previous', $id, []));

        $this->setToken();
        $this->api()->activate($id, []);
        $this->sent = [];
        $next = $this->unsigned(['version' => '1.1.0', 'permissions' => ['reports:read', 'conversions:read', 'clicks:read']]);
        $this->refused(ValidationException::class, 'grant', fn () => $this->api()->planned('upgrade', $id, $next));
        $next['grant'] = ['clicks:read'];
        $plan = $this->api()->planned('upgrade', $id, $next);
        self::assertSame(['1.1.0', ['clicks:read'], []], [$plan['version'], $plan['granted'], $plan['events_sent']]);
        self::assertSame('1.0.0', $this->api()->get($id)['data']['version']);
        self::assertSame([], $this->sent, 'its service is not asked');
        $this->api()->upgrade($id, $next);
        $holds($plan);

        $this->sent = [];
        $plan = $this->api()->planned('previous', $id, []);
        self::assertSame(['1.0.0', self::GRANT['grant']], [$plan['version'], $plan['granted']]);
        self::assertSame([], $this->sent);
        $this->api()->returnToPrevious($id, []);
        $holds($plan);

        $plan = $this->api()->planned('deactivate', $id, []);
        self::assertSame(['status' => 'inactive'], $plan);
        self::assertSame('active', $this->api()->get($id)['data']['status']);
        $this->api()->deactivate($id, []);
        $holds($plan);
        $this->refused(NotFoundException::class, null, fn () => $this->api(self::OTHER)->planned('deactivate', $id, []));
    }

    public function testAPlanSaysThatAnUpgradeEndsAQuarantine(): void
    {
        $this->activate();
        self::q("UPDATE 202_extensions SET status = 'quarantined', status_reason = 'x' WHERE user_id = " . self::OWNER);
        $next = $this->unsigned(['version' => '1.1.0']);
        self::assertSame('active', $this->api()->planned('upgrade', ManifestFixture::ID, $next)['status']);
        self::assertSame('active', $this->api()->upgrade(ManifestFixture::ID, $next)['data']['status']);
        self::assertArrayNotHasKey('status', $this->api()->planned('upgrade', ManifestFixture::ID, $this->unsigned(['version' => '1.2.0'])));
    }

    /** What was waiting for it is held, and every place that says how to send it names the extension. */
    public function testAQuarantinedExtensionIsSentNothingFromTheLogOrTheConnections(): void
    {
        $this->activate();
        $conn = new Connection(self::$db);
        EventBridge::emit($conn, self::OWNER, 'conversion.recorded', ['click_id' => 5]);
        $webhook = (int) $this->api()->get(ManifestFixture::ID)['data']['webhook_id'];
        $connections = new Connections(self::$db, self::OWNER, static fn (string $permission): bool => true);
        $shown = $connections->get('webhook-' . $webhook);
        self::assertStringStartsWith('Extension at https://', $shown['name']);
        self::assertSame('202-account/extensions.php', $shown['settings']);
        self::assertNotNull($shown['test']);

        self::q("UPDATE 202_extensions SET checked_for = '1.9.79/1.0'");
        (new CompatibilitySweep($conn, ['learning' => false]))->run(time());
        $sent = 0;
        $report = (new WebhookDispatcher($conn, static function () use (&$sent): array {
            $sent++;

            return [true, 200, 'ok'];
        }))->run(time() + 20);
        self::assertSame([1, 0], [$report['held'], $sent]);
        $delivery = $this->one('SELECT delivery_id, status, last_response_body FROM 202_outbox WHERE user_id = ' . self::OWNER);
        self::assertSame(['failed', MysqlWebhookRepository::QUARANTINED_REASON], [$delivery['status'], $delivery['last_response_body']]);

        $log = new DeliveryLog(self::$db);
        $row = $log->find(self::OWNER, DeliveryLog::WEBHOOK, (int) $delivery['delivery_id']);
        self::assertFalse($row['can_replay']);
        self::assertStringContainsString('update the extension', $row['replay_note']);
        self::assertStringContainsString('update the extension', (string) $log->replay(self::OWNER, $row, time()));
        $shown = $connections->get('webhook-' . $webhook);
        self::assertSame('failing', $shown['status']);
        self::assertStringContainsString('Stopped with its extension', $shown['detail']);
        self::assertNull($shown['test'], 'a test would reach it');

        // A version that fits: it can be sent again, by hand.
        $this->api()->upgrade(ManifestFixture::ID, $this->unsigned([
            'version' => '1.0.1', 'requires' => ['core_api' => 'v3', 'features' => []],
        ]));
        $row = $log->find(self::OWNER, DeliveryLog::WEBHOOK, (int) $delivery['delivery_id']);
        self::assertTrue($row['can_replay']);
        self::assertNull($log->replay(self::OWNER, $row, time()));
    }

    /** disabled is a quarantine, which only an update ends; a service that said its address is gone can come back. */
    public function testAServiceThatAnswersGoneCanBeRevived(): void
    {
        $this->activate();
        $conn = new Connection(self::$db);
        EventBridge::emit($conn, self::OWNER, 'conversion.recorded', ['click_id' => 5]);
        $webhook = (int) $this->api()->get(ManifestFixture::ID)['data']['webhook_id'];
        (new WebhookDispatcher($conn, static fn (): array => [false, 410, 'gone']))->run(time() + 20);

        $hooks = new MysqlWebhookRepository($conn);
        self::assertSame('dead', $hooks->get(self::OWNER, $webhook)['status']);
        self::assertStringContainsString('revive the webhook', $hooks->get(self::OWNER, $webhook)['status_reason']);
        EventBridge::emit($conn, self::OWNER, 'conversion.recorded', ['click_id' => 6]);
        self::assertSame(['revived' => true, 'requeued' => 1, 'attempts_reset' => 0, 'held' => 0], $hooks->revive(self::OWNER, $webhook, true, time()));
        self::assertSame(2, (new WebhookDispatcher($conn, static fn (): array => [true, 200, 'ok']))->run(time() + 20)['delivered']);
    }

    public function testAnUninstallTellsTheServiceAndKeepsOnlyTheLog(): void
    {
        $this->activate();
        EventBridge::emit(new Connection(self::$db), self::OWNER, 'conversion.recorded', ['click_id' => 5]);
        self::q('INSERT INTO 202_ltv_webhook_deliveries (webhook_id, user_id, event_name, payload, status, attempts, next_attempt_at, created_at, updated_at)
            SELECT endpoint_id, user_id, event_name, payload, status, attempts, next_attempt_at, created_at, updated_at FROM 202_outbox WHERE user_id = ' . self::OWNER);
        self::assertSame([1, 1], [$this->rowsIn('202_outbox'), $this->rowsIn('202_ltv_webhook_deliveries')]);
        $preview = $this->api()->uninstallPreview(ManifestFixture::ID)['data'];
        self::assertSame(['token'], $preview['removed_here']['secrets']);
        self::assertSame('delete', $preview['service_records']['on_uninstall']);
        self::assertSame([], $this->sent, 'a preview sends nothing');

        $this->answer = 503;
        $this->refused(UpstreamUnavailableException::class, null, fn () => $this->api()->uninstall(ManifestFixture::ID, []));
        self::assertSame('active', $this->api()->get(ManifestFixture::ID)['data']['status']);

        $done = $this->api()->uninstall(ManifestFixture::ID, ['force' => true])['data'];
        self::assertFalse($done['service_records']['confirmed']);
        self::assertStringContainsString('"on_uninstall":"delete"', $this->sent[0]['body']);
        ExtensionApiRecord::assertHook('extension.uninstall', $this->sent[0]['body']);
        foreach (['202_extensions', '202_extension_versions', '202_api_keys', '202_ltv_webhooks', '202_outbox', '202_ltv_webhook_deliveries', '202_delivery_receivers', '202_integration_secrets'] as $table) {
            self::assertSame(0, $this->rowsIn($table), $table);
        }
        $log = self::$db->query('SELECT action FROM 202_extension_events WHERE user_id = ' . self::OWNER . ' ORDER BY event_id DESC');
        self::assertInstanceOf(\mysqli_result::class, $log);
        self::assertSame('uninstalled', $log->fetch_row()[0]);
    }

    public function testHealthIsWhatTheServiceAnswers(): void
    {
        $this->activate();
        self::assertSame('ok', $this->api()->healthCheck(ManifestFixture::ID, [])['data']['status']);
        $this->answer = 500;
        $this->api()->healthCheck(ManifestFixture::ID, []);
        $health = $this->api()->get(ManifestFixture::ID)['data']['health'];
        self::assertSame('failing', $health['status']);
        self::assertStringContainsString('HTTP 500', $health['message']);
    }

    public function testTheHourlyHealthChecksAskEachActiveExtensionOnceAnHour(): void
    {
        $this->activate();
        $this->sent = [];
        $this->answer = 503;
        $sweep = new HealthSweep(new Connection(self::$db), new ExtensionCaller($this->sender()));
        self::assertSame(['ok' => 0, 'failing' => 0, 'unknown' => 0], $sweep->run(time() - 1), 'past the deadline nothing is asked');
        self::assertSame(['ok' => 0, 'failing' => 1, 'unknown' => 0], $sweep->run(time() + 60));
        self::assertSame('https://analytics.example.com/health', $this->sent[0]['url']);
        self::assertSame(0, array_sum($sweep->run(time() + 60)), 'not due again');
        $view = $this->api()->get(ManifestFixture::ID)['data'];
        self::assertSame(['failing', 'active'], [$view['health']['status'], $view['status']]);

        self::q('UPDATE 202_extensions SET health_checked_at = 1');
        $this->api()->deactivate(ManifestFixture::ID, []);
        self::assertSame(0, array_sum($sweep->run(time() + 60)), 'one that is off is not asked');
    }

    public function testItsPagesAreShownToItsAccountWhileItWorksHere(): void
    {
        $conn = new Connection(self::$db);
        $this->install();
        $this->setToken();
        self::assertSame([], UiSlots::ofAccount($conn, self::OWNER, time()), 'not before it is active');
        $this->api()->activate(ManifestFixture::ID, []);
        $slots = UiSlots::ofAccount($conn, self::OWNER, time());
        self::assertSame(['navigation.extensions', 'campaign.sidebar'], array_column($slots, 'slot'));
        self::assertSame(
            ['https://analytics.example.com', '/ui/campaign', 240, false],
            [$slots[1]['origin'], $slots[1]['path'], $slots[1]['height'], $slots[1]['signed']]
        );
        self::assertSame([], UiSlots::ofAccount($conn, self::OTHER, time()), 'another account has none of them');

        // An upgraded core checks it before showing it, without waiting for the cron job.
        self::q("UPDATE 202_extension_versions SET manifest = REPLACE(manifest, '^1.0', '^9.0')");
        self::q("UPDATE 202_extensions SET checked_for = ''");
        self::assertSame([], UiSlots::ofAccount($conn, self::OWNER, time()));
        self::assertSame('quarantined', $this->api()->get(ManifestFixture::ID)['data']['status']);
    }

    public function testAnAccountsRemovalTakesItsExtensions(): void
    {
        $this->activate();
        (new UserDataPurge(self::$db))->deleteUser(self::OWNER);
        foreach (['202_extensions', '202_extension_versions', '202_extension_events'] as $table) {
            self::assertSame(0, $this->rowsIn($table), $table);
        }
    }

    private function api(int $user = self::OWNER): ExtensionsController
    {
        return $this->controller($user, Auth::forSignedInUser($user, self::$db));
    }

    private function controller(int $user, Auth $auth): ExtensionsController
    {
        return new ExtensionsController(self::$db, $user, $auth, 'api', new ExtensionCaller($this->sender()), self::FEATURES);
    }

    private function sender(): WebhookSender
    {
        return new WebhookSender(
            new WebhookGuard(static fn (): array => ['93.184.216.34'], ''),
            function (array $options): array {
                $this->sent[] = [
                    'url' => (string) $options[CURLOPT_URL],
                    'headers' => $options[CURLOPT_HTTPHEADER],
                    'body' => (string) ($options[CURLOPT_POSTFIELDS] ?? ''),
                ];

                return ['status' => $this->answer, 'error' => null, 'primary_ip' => '93.184.216.34', 'location' => null, 'body' => ''];
            }
        );
    }

    /**
     * @param array<string, mixed> $changes
     * @return array{data: array<string, mixed>}
     */
    private function install(array $changes = []): array
    {
        return $this->api()->install($changes + $this->unsigned() + self::GRANT);
    }

    /** @param array<string, mixed> $manifest */
    private function unsigned(array $manifest = []): array
    {
        return ['manifest' => ManifestFixture::json($manifest), 'acknowledge_unsigned' => true];
    }

    private function setToken(): void
    {
        $this->api()->configure(ManifestFixture::ID, ['settings' => ['token' => 's3cret-token']]);
    }

    /** @return array{api_key: string, signing_secret: string} */
    private function activate(): array
    {
        $this->install();
        $this->setToken();

        return $this->api()->activate(ManifestFixture::ID, [])['data']['credentials'];
    }

    private function signIn(string $key): Auth
    {
        return Auth::fromRequest(['Authorization' => 'Bearer ' . $key], self::$db);
    }

    private function key(int $user, string $scope): string
    {
        $key = bin2hex(random_bytes(16));
        ApiKeyStore::insert(self::$db, $user, $key, $scope, 'test', time());

        return $key;
    }

    /** @param array{url: string, headers: list<string>, body: string} $request */
    private function assertSignedByTheExtensionsSecret(array $request): void
    {
        $headers = [];
        foreach ($request['headers'] as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $headers[strtolower($name)] = trim($value);
        }
        $secret = (string) $this->one('SELECT webhook_secret FROM 202_ltv_webhooks WHERE user_id = ' . self::OWNER)['webhook_secret'];
        $want = 'v1,' . base64_encode(hash_hmac(
            'sha256',
            $headers['webhook-id'] . '.' . $headers['webhook-timestamp'] . '.' . $request['body'],
            StandardWebhook::keyFor($secret),
            true
        ));
        self::assertSame($want, $headers['webhook-signature']);
    }

    /**
     * @template E of \Throwable
     * @param class-string<E> $class
     * @return E
     */
    private function refused(string $class, ?string $field, callable $act): \Throwable
    {
        try {
            $act();
        } catch (\Throwable $e) {
            self::assertInstanceOf($class, $e, $e->getMessage());
            if ($field !== null) {
                self::assertInstanceOf(ValidationException::class, $e);
                self::assertSame([$field], array_keys($e->getFieldErrors()), json_encode($e->getFieldErrors(), JSON_THROW_ON_ERROR));
            }

            return $e;
        }
        self::fail('not refused; expected ' . $class);
    }

    /** @return list<string> */
    private function queued(): array
    {
        $rows = self::$db->query('SELECT event_name FROM 202_outbox WHERE channel = \'webhook\' AND user_id IN (' . self::OWNER . ',' . self::OTHER . ') ORDER BY delivery_id');
        self::assertInstanceOf(\mysqli_result::class, $rows);

        return array_column($rows->fetch_all(MYSQLI_ASSOC), 'event_name');
    }

    private function rowsIn(string $table): int
    {
        return (int) $this->one("SELECT COUNT(*) AS n FROM $table WHERE user_id = " . self::OWNER)['n'];
    }

    /** @return array<string, mixed> */
    private function one(string $sql): array
    {
        $found = self::$db->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $found, self::$db->error);
        $row = $found->fetch_assoc();
        self::assertIsArray($row, $sql);

        return $row;
    }

    private function clean(): void
    {
        $users = self::OWNER . ',' . self::OTHER;
        foreach (
            [
            '202_extensions', '202_extension_versions', '202_extension_events', '202_api_keys', '202_outbox', '202_delivery_receivers', '202_ltv_webhook_deliveries',
            '202_ltv_webhooks', '202_integration_secrets', '202_integration_secret_events', '202_user_role', '202_users',
            ] as $table
        ) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
    }
}
