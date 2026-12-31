<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\PostbackAuth\PostbackAuthMode;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Conversion\PostbackAuth\PostbackCredential;
use Prosper202\Conversion\PostbackAuth\SavedPostback;
use Prosper202\Conversion\PostbackAuth\SavedPostbackStore;
use Prosper202\Database\Connection;
use Prosper202\InboundLog\Entry;
use Prosper202\InboundLog\InboundLog;
use Tests\Support\ScratchDir;

/**
 * Setup › Postback / Pixel's saved postbacks and what Inbound Log and Home
 * say of them, each page run as an account in a process of its own
 * (fixtures/page-runner.php). SavedPostbackIntegrationTest holds the store
 * and the endpoints.
 *
 * @group integration
 */
final class SavedPostbackPagesIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990561;
    /** May open Setup, not Account › API Integrations. */
    private const READER = 990562;
    private const ROLE = 990561;
    private const READER_ROLE = 990562;
    private const PAGE = 'tracking202/setup/get_postback.php';

    private static string $sessions = '';
    /** @var list<string>|null */
    private static ?array $versions = null;
    /** @var list<int> */
    private static array $addedPermissions = [];

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php: connect.php would exit before any page ran.'
                . ' tests/run-integration-suites.sh writes one.');
        }
        if (!self::connectScratch()) {
            return;
        }
        require_once $root . '/202-config/version.php';
        $found = self::$db->query('SELECT version FROM 202_version');
        self::$versions = array_column($found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [], 'version');
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => PROSPER202_VERSION]);
        self::cleanUp();
        foreach ([
            self::USER => [self::ROLE, ['access_to_setup_section', 'access_to_api_integrations']],
            self::READER => [self::READER_ROLE, ['access_to_setup_section']],
        ] as $user => [$role, $permissions]) {
            self::user($user);
            self::q("INSERT INTO 202_users_pref SET user_id = $user, user_account_currency = 'USD'");
            self::q("UPDATE 202_users SET p202_customer_api_key = 'page-runner', install_hash = 'h$user' WHERE user_id = $user");
            self::row('202_roles', ['role_id' => $role, 'role_name' => 'saved postback test ' . $role]);
            foreach ($permissions as $name) {
                $read = self::$db->query("SELECT permission_id FROM 202_permissions WHERE permission_description = '$name'");
                $permission = $read instanceof \mysqli_result ? ($read->fetch_row()[0] ?? null) : null;
                if ($permission === null) {
                    $permission = self::insert("INSERT INTO 202_permissions SET permission_description = '$name'");
                    self::$addedPermissions[] = $permission;
                }
                self::row('202_role_permission', ['role_id' => $role, 'permission_id' => (int) $permission]);
            }
            self::row('202_user_role', ['user_id' => $user, 'role_id' => $role]);
        }
        self::$sessions = sys_get_temp_dir() . '/p202-uo-saved-postbacks-' . getmypid();
        if (!is_dir(self::$sessions) && !mkdir(self::$sessions, 0700)) {
            throw new \RuntimeException('could not create ' . self::$sessions);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            foreach (self::$addedPermissions as $permission) {
                self::q('DELETE FROM 202_permissions WHERE permission_id = ' . $permission);
            }
            self::q('DELETE FROM 202_version');
            foreach (self::$versions ?? [] as $version) {
                self::row('202_version', ['version' => $version]);
            }
        }
        ScratchDir::remove(self::$sessions);
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanRows();
    }

    private static function cleanRows(): void
    {
        foreach (['202_postback_auth', '202_saved_postbacks', '202_integration_secrets', '202_integration_secret_events', '202_inbound_log', '202_inbound_log_prune'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::USER . ', ' . self::READER . ')');
        }
    }

    private static function cleanUp(): void
    {
        self::cleanRows();
        foreach ([self::USER, self::READER] as $u) {
            foreach (['202_user_role', '202_users_pref', '202_users'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $u");
            }
        }
        foreach ([self::ROLE, self::READER_ROLE] as $role) {
            self::q('DELETE FROM 202_role_permission WHERE role_id = ' . $role);
            self::q('DELETE FROM 202_roles WHERE role_id = ' . $role);
        }
    }

    private static function store(): SavedPostbackStore
    {
        return new SavedPostbackStore(new Connection(self::requireScratch()));
    }

    private static function make(string $name, ?PostbackAuthMode $mode = null, int $user = self::USER): SavedPostback
    {
        return self::store()->create($user, $name, $mode, $user, 'page', time());
    }

    /** @return array{0: string, 1: string} mode, and whose: own or account */
    private static function stored(int $id): array
    {
        $p = self::store()->find(self::USER, $id) ?? self::fail("postback $id is gone");

        return [$p->mode->value, $p->modeIsOwn ? 'own' : 'account'];
    }

    /**
     * Post the form as the browser would, the page opened first, and answer what the redirect will say.
     *
     * @param array<string, mixed> $post
     * @param array<string, string> $get
     */
    private static function post(array $post, array $get = [], int $user = self::USER, bool $opened = true): string
    {
        $before = glob(self::$sessions . '/sess_*') ?: [];
        self::page(self::PAGE, $post + ['token' => 'SESSION'], $user, $get, [], $opened);
        $said = '';
        foreach (array_diff(glob(self::$sessions . '/sess_*') ?: [], $before) as $file) {
            if (preg_match_all('/s:4:"text";s:\d+:"(.*?)";(?:s:4:"link"|})/s', (string) file_get_contents($file), $m) > 0) {
                $said .= implode("\n", $m[1]);
            }
        }

        return $said;
    }

    public function testAPostbackIsSavedAndItsUrlsNameItAndCarryItsOwnToken(): void
    {
        $said = self::post(['postback_action' => 'create', 'name' => 'Network <one>', 'mode' => 'account']);
        self::assertStringContainsString('Network <one> was saved', $said);
        $one = self::store()->all(self::USER)[0];
        self::assertSame(['token', 'account'], self::stored($one->id));
        $settings = self::store()->settings($one, PostbackCredential::cases(), time());

        $html = self::page(self::PAGE, [], self::USER, ['postback' => (string) $one->id]);
        $page = self::decoded($html);
        self::assertStringNotContainsString('<one>', $html, 'the name is escaped');
        self::assertStringContainsString('These URLs are for Network <one> only.', $page);
        $part = '&p202_postback=' . $one->publicId . '&p202_token=' . $settings->token;
        self::assertStringContainsString('gpb.php?amount=&subid=' . $part, $page);
        self::assertStringContainsString('data-postback-id="' . $one->publicId . '"', $page);
        self::assertStringContainsString((string) $settings->secret, $page);
        $account = (string) (new PostbackAuthStore(new Connection(self::$db)))->settings(self::USER)->token;
        self::assertStringNotContainsString($account, $page, 'the account\'s token is on none of them');

        $plain = self::decoded(self::page(self::PAGE));
        self::assertStringContainsString('gpb.php?amount=&subid=&p202_token=' . $account, $plain);
        self::assertStringNotContainsString((string) $settings->token, $plain, 'nor its token on the account\'s');
    }

    public function testAPostbackThatIsNotHereShowsNoUrls(): void
    {
        $theirs = self::make('Theirs', null, self::READER);
        foreach ([(string) $theirs->id, '999999999', '1x', ''] as $asked) {
            $page = self::decoded(self::page(self::PAGE, [], self::USER, ['postback' => $asked]));
            self::assertStringContainsString('That saved postback is not here', $page, $asked);
            self::assertStringNotContainsString('gpb.php?', $page, 'not the account\'s URLs in its place');
            self::assertStringNotContainsString('Theirs', $page);
        }
    }

    public function testSavingChangesTheModeOnlyWhenItWasChanged(): void
    {
        $one = self::make('One');
        (new PostbackAuthStore(new Connection(self::$db)))->setMode(self::USER, PostbackAuthMode::SIGNED, time());
        $get = ['postback' => (string) $one->id];
        $form = ['postback_action' => 'update', 'postback_id' => (string) $one->id];

        self::assertStringContainsString('Renamed was saved', self::post($form + ['name' => 'Renamed', 'mode' => 'account'], $get));
        self::assertSame(['token', 'account'], self::stored($one->id), 'a rename moves nothing');
        self::post($form + ['name' => 'Renamed', 'mode' => 'token'], $get);
        self::assertSame(['token', 'own'], self::stored($one->id), 'chosen, though it is the same');
        self::post($form + ['name' => 'Renamed', 'mode' => 'off'], $get);
        self::assertSame(['off', 'own'], self::stored($one->id));
        self::post($form + ['name' => 'Renamed', 'mode' => 'account'], $get);
        self::assertSame(['signed', 'account'], self::stored($one->id), 'it follows the account again');

        foreach (['', 'Token', null] as $bad) {
            self::assertStringContainsString('Choose what this postback must carry', self::post($form + ['name' => 'Renamed', 'mode' => $bad], $get));
        }
        self::assertStringContainsString('changed in another window', self::post($form + ['name' => 'Stale', 'mode' => 'off'], $get, opened: false));
        self::make('Taken');
        self::assertStringContainsString('already has this name', self::post($form + ['name' => 'taken', 'mode' => 'off'], $get));
        self::assertSame(['signed', 'account'], self::stored($one->id));
    }

    public function testARotationAndADeleteTouchOnePostback(): void
    {
        $one = self::make('One');
        $two = self::make('Two');
        $read = static fn (SavedPostback $p): array => (static fn ($s): array => [$s->token, $s->secret])(self::store()->settings($p, PostbackCredential::cases(), time()));
        [$token, $secret] = $read($one);
        $other = $read($two);
        $form = ['postback_id' => (string) $one->id];
        self::assertStringContainsString('One has a new token', self::post($form + ['postback_action' => 'rotate', 'credential' => 'token', 'grace_hours' => '24']));
        self::assertNotSame($token, $read($one)[0]);
        self::assertSame([$secret, $other], [$read($one)[1], $read($two)]);
        self::assertStringContainsString('Choose how long', self::post($form + ['postback_action' => 'rotate', 'credential' => 'token', 'grace_hours' => '5']));
        self::assertStringContainsString('was deleted', self::post($form + ['postback_action' => 'delete']));
        self::assertNull(self::store()->find(self::USER, $one->id));
        self::assertStringContainsString('not here any more', self::post($form + ['postback_action' => 'delete']));
        self::assertSame($other, $read($two));
    }

    public function testNothingIsSavedWithoutTheFormsTokenOrThePermission(): void
    {
        $theirs = self::make('Reader\'s', null, self::READER);
        $create = ['postback_action' => 'create', 'name' => 'New', 'mode' => 'account'];
        self::post($create + ['token' => 'not-the-token']);
        self::assertSame([], self::store()->all(self::USER));
        self::assertStringContainsString('Your role may not change postbacks', self::post($create, [], self::READER));
        self::post(['postback_action' => 'delete', 'postback_id' => (string) $theirs->id], [], self::READER);
        self::assertCount(1, self::store()->all(self::READER));

        $page = self::decoded(self::page(self::PAGE, [], self::READER, ['postback' => (string) $theirs->id]));
        self::assertStringContainsString('p202_postback=' . $theirs->publicId, $page, 'it may copy the URLs, as it may the account\'s');
        self::assertStringNotContainsString((string) self::store()->settings($theirs, PostbackCredential::cases(), time())->secret, $page);
        self::assertStringNotContainsString('name="postback_action"', $page);
        self::post(['postback_action' => 'delete', 'postback_id' => (string) $theirs->id]);
        self::assertCount(1, self::store()->all(self::READER), 'another account\'s is not reached');
    }

    public function testApplyToAllShowsWhatItLeavesAloneAndTakesOnlyWhatIsTicked(): void
    {
        $follows = self::make('Follows');
        $own = self::make('Own', PostbackAuthMode::OFF);
        $also = self::make('Also own', PostbackAuthMode::OFF);
        (new PostbackAuthStore(new Connection(self::$db)))->setMode(self::USER, PostbackAuthMode::SIGNED, time());
        $page = self::decoded(self::page(self::PAGE));
        self::assertStringContainsString('Would change to Signed postbacks only: Follows.', $page);
        self::assertStringContainsString('Set individually, so left alone unless you tick them', $page);
        self::assertSame(0, preg_match('/name="override\[\]"[^>]*checked/', $page), 'none is ticked for you');
        foreach ([$own, $also] as $p) {
            self::assertStringContainsString('name="override[]" value="' . $p->id . '"', $page);
        }

        self::assertStringContainsString('changed in another window', self::post(['postback_action' => 'apply'], opened: false));
        self::assertSame(['token', 'account'], self::stored($follows->id));
        $said = self::post(['postback_action' => 'apply', 'override' => [(string) $own->id]]);
        self::assertStringContainsString('now applies to Follows, Own. Left alone, set individually: Also own.', $said);
        self::assertSame([['signed', 'account'], ['signed', 'account'], ['off', 'own']],
            [self::stored($follows->id), self::stored($own->id), self::stored($also->id)]);
    }

    public function testTheInboundLogNamesThePostbackARequestCameInOn(): void
    {
        $one = self::make('Network one');
        $gone = self::make('Old network');
        self::store()->delete(self::USER, $gone->id, null, 'page', time());
        $log = new InboundLog(self::$db);
        foreach ([[$one->id, 'recorded', 'token', 200], [$gone->id, 'unauthenticated', 'invalid', 403], [0, 'unauthenticated', 'invalid', 403], [null, 'recorded', 'none', 200]] as [$postback, $outcome, $auth, $status]) {
            self::assertTrue($log->append(new Entry('gpb', 'GET', $status, $outcome, 'why', self::USER, null, null, null, [], $auth, null, $postback)));
        }
        $page = self::decoded(self::page('tracking202/setup/inbound_log.php'));
        self::assertStringContainsString('on Network one', $page);
        self::assertStringContainsString('on Old network (deleted)', $page);
        self::assertStringContainsString('on a saved postback that is not yours', $page);
        self::assertSame(3, substr_count($page, 'data-inbound-postback='), 'the fourth named none');
        self::assertSame(2, substr_count($page, 'Give the sender the URL of one it has'));
        $only = self::decoded(self::page('tracking202/setup/inbound_log.php', [], self::USER, ['postback_id' => (string) $one->id]));
        self::assertStringContainsString('Showing the requests that named Network one.', $only);
        self::assertSame(1, substr_count($only, 'data-inbound-postback='));
    }

    private static function page(string $page, array $post = [], int $user = self::USER, array $get = [], array $constants = [], bool $opened = false): string
    {
        self::requireScratch();
        $env = [
            'P202_TEST_CONSTANTS' => (string) json_encode((object) $constants),
            'P202_TEST_REPORT_USER' => (string) $user,
            'P202_TEST_SESSION_DIR' => self::$sessions,
            'P202_TEST_GET' => (string) json_encode((object) $get),
            'P202_TEST_POST' => (string) json_encode((object) $post),
            'P202_TEST_OPEN_FIRST' => $opened ? (string) json_encode((object) $get) : '',
        ] + getenv();
        $proc = proc_open(
            [
                PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=E_ALL & ~E_DEPRECATED',
                '-d', 'log_errors=0', __DIR__ . '/fixtures/page-runner.php', $page,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        self::assertNotSame(2, $code, "the runner could not set up: $err");
        self::assertStringNotContainsString('Fatal error', $out . $err, $err);
        self::assertStringNotContainsString('Warning:', $err, $err);

        return $out;
    }

    private static function decoded(string $html): string
    {
        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
