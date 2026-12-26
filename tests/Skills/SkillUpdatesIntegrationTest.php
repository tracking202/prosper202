<?php

declare(strict_types=1);

namespace Tests\Skills;

use Api\V3\Controllers\SkillsController;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\SchemaInstaller;
use Prosper202\Skills\SkillBundle;
use Prosper202\Skills\SkillUpdate;
use Prosper202\Skills\SkillUpdates;
use Prosper202\Skills\SkillUpdateStore;

/**
 * Skill updates end to end on a real server, the update service answered by
 * a stand-in: the check stores only a verified newer update, the skills are
 * served with it, a stored update is verified again where it is used, and
 * the modes (auto, pinned, off) do what they say. With the release's own
 * key ring, an update signed by any other key is refused.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and empties 202_skill_updates.
 *
 * @group integration
 */
final class SkillUpdatesIntegrationTest extends TestCase
{
    private static ?\mysqli $db = null;
    private string $secret = '';
    private string $public = '';
    /** @var list<string> */
    private array $asked = [];
    /** @var array{status: int, body: string|null, redirect: string|null, error: string} */
    private array $answer = ['status' => 200, 'body' => '{"data":{"envelope":null}}', 'redirect' => null, 'error' => ''];

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = @mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        if (!$db) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        self::$db = $db;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No scratch database (P202_TEST_DB_HOST).');
        }
        self::$db->query('DELETE FROM 202_skill_updates');
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        $this->public = base64_encode(sodium_crypto_sign_publickey($pair));
    }

    public function testWithNoKeyNothingIsFetched(): void
    {
        $updates = new SkillUpdates($this->store(), SkillBundle::load(), new SkillUpdate([]), '1.9.81', $this->hop());
        self::assertSame([], $updates->check(1_000_000));
        self::assertSame([], $this->asked);
        $status = $updates->status();
        self::assertFalse($status['ready']);
        self::assertSame('chatgpt-ads', $status['skills'][0]['skill']);
        self::assertSame('bundled', $status['skills'][0]['source']);
        self::assertCount(1, $status['skills'], 'only the skills that carry a version take updates');
    }

    public function testWithTheReleasesKeyRingAnUpdateSignedByAnotherKeyIsRefused(): void
    {
        $envelope = SkillUpdateTest::envelope(SkillUpdateTest::payload(), $this->secret, 'skill-2027a');
        $this->answer['body'] = json_encode(['data' => ['envelope' => $envelope]], JSON_THROW_ON_ERROR);
        $updates = new SkillUpdates($this->store(), SkillBundle::load(), new SkillUpdate(), '1.9.81', $this->hop());
        self::assertTrue($updates->status()['ready']);

        $results = $updates->check(1_000_000);
        self::assertCount(1, $this->asked);
        self::assertSame('refused', $results[0]['result']);
        self::assertStringContainsString('does not verify', $results[0]['problem']);
        self::assertSame('bundled', $updates->bundle()->summary('chatgpt-ads')['source']);
        self::assertNull($updates->status()['skills'][0]['stored_version']);
    }

    public function testACheckStoresAVerifiedNewerUpdateAndTheSkillsServeIt(): void
    {
        $envelope = SkillUpdateTest::envelope(SkillUpdateTest::payload(), $this->secret);
        $this->answer['body'] = json_encode(['data' => ['envelope' => $envelope]], JSON_THROW_ON_ERROR);
        $updates = $this->updates();

        $results = $updates->check(1_000_000);
        self::assertSame([['skill' => 'chatgpt-ads', 'result' => 'installed', 'version' => '1.1.0']], $results);
        self::assertCount(1, $this->asked);
        self::assertSame(
            'https://my.tracking202.com/api/v3/skill-updates/chatgpt-ads?after=1.0.0&prosper202=1.9.81',
            $this->asked[0],
            'the request names the skill, the version it has and the release, and nothing about the install'
        );

        $bundle = $updates->bundle();
        self::assertSame('update', $bundle->summary('chatgpt-ads')['source']);
        self::assertSame('1.1.0', $bundle->summary('chatgpt-ads')['version']);
        self::assertSame('bundled', $updates->bundle(true)->summary('chatgpt-ads')['source']);

        // The next check asks after the version in use, and a same-version answer changes nothing.
        $results = $updates->check(1_000_100);
        self::assertSame('none_newer', $results[0]['result']);
        self::assertStringContainsString('after=1.1.0', $this->asked[1]);

        // The cron's daily check skips a skill checked within the day.
        self::assertSame([], $updates->check(1_000_200, null, true));
        self::assertCount(2, $this->asked);
        self::assertSame('none_newer', $updates->check(1_000_100 + SkillUpdates::CHECK_EVERY, null, true)[0]['result']);
    }

    public function testARefusedOrFailedCheckKeepsTheSkillAsShippedAndSaysWhy(): void
    {
        $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->answer['body'] = json_encode(['data' => ['envelope' => SkillUpdateTest::envelope(SkillUpdateTest::payload(), $other)]], JSON_THROW_ON_ERROR);
        $updates = $this->updates();
        $results = $updates->check(1_000_000);
        self::assertSame('refused', $results[0]['result']);
        self::assertStringContainsString('does not verify', $results[0]['problem']);
        self::assertSame('bundled', $updates->bundle()->summary('chatgpt-ads')['source']);
        $status = $updates->status()['skills'][0];
        self::assertNull($status['stored_version']);
        self::assertStringContainsString('does not verify', (string) $status['last_problem']);

        $this->answer = ['status' => 503, 'body' => 'busy', 'redirect' => null, 'error' => ''];
        self::assertSame('failed', $updates->check(1_000_100)[0]['result']);
        $this->answer = ['status' => 200, 'body' => '{"data":{}}', 'redirect' => null, 'error' => ''];
        self::assertStringContainsString('no envelope', $updates->check(1_000_200)[0]['problem']);
        $this->answer = ['status' => 200, 'body' => null, 'redirect' => null, 'error' => 'timed out'];
        $previous = ini_set('error_log', '/dev/null');
        try {
            self::assertStringContainsString('could not be reached', $updates->check(1_000_300)[0]['problem']);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }
    }

    public function testAStoredUpdateIsVerifiedAgainWhereItIsUsed(): void
    {
        $this->answer['body'] = json_encode(['data' => ['envelope' => SkillUpdateTest::envelope(SkillUpdateTest::payload(), $this->secret)]], JSON_THROW_ON_ERROR);
        self::assertSame('installed', $this->updates()->check(1_000_000)[0]['result']);

        // A later release that no longer trusts the key serves the skill as shipped.
        $previous = ini_set('error_log', '/dev/null');
        try {
            $other = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
            $later = new SkillUpdates($this->store(), SkillBundle::load(), new SkillUpdate(['k-test' => $other]), '1.9.81', $this->hop());
            self::assertSame('bundled', $later->bundle()->summary('chatgpt-ads')['source']);
            $status = $later->status()['skills'][0];
            self::assertSame('1.1.0', $status['stored_version']);
            self::assertStringContainsString('does not verify', (string) $status['not_used']);

            // So does a stored envelope someone changed in the database.
            self::$db->query("UPDATE 202_skill_updates SET envelope = REPLACE(envelope, '\"key_id\":\"k-test\"', '\"key_id\":\"k-x\"')");
            self::assertSame('bundled', $this->updates()->bundle()->summary('chatgpt-ads')['source']);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }
    }

    public function testTheModes(): void
    {
        $this->answer['body'] = json_encode(['data' => ['envelope' => SkillUpdateTest::envelope(SkillUpdateTest::payload(), $this->secret)]], JSON_THROW_ON_ERROR);
        $updates = $this->updates();
        $updates->check(1_000_000);

        $this->store()->setMode('chatgpt-ads', 'pinned');
        self::assertSame('update', $updates->bundle()->summary('chatgpt-ads')['source'], 'pinned keeps the update in use');
        self::assertSame('skipped', $updates->check(1_000_100)[0]['result']);
        self::assertCount(1, $this->asked, 'pinned fetches nothing');

        $this->store()->setMode('chatgpt-ads', 'off');
        self::assertSame('bundled', $updates->bundle()->summary('chatgpt-ads')['source'], 'off serves the skill as shipped');
        self::assertSame('off', $updates->status()['skills'][0]['mode']);
        self::assertSame('skipped', $updates->check(1_000_200)[0]['result']);

        $this->store()->setMode('chatgpt-ads', 'auto');
        self::assertSame('update', $updates->bundle()->summary('chatgpt-ads')['source']);
        self::$db->query("UPDATE 202_skill_updates SET mode = 'later'");
        self::assertSame('bundled', $updates->bundle()->summary('chatgpt-ads')['source'], 'a mode this release does not know is off');
    }

    /** A response that arrives after an admin changed the mode cannot replace the retained version. */
    public function testPinningOrTurningOffDuringAFetchKeepsTheVersionTheAdminSaw(): void
    {
        $controller = new SkillsController(self::$db, 1, fn (): SkillUpdates => $this->updates());
        $this->offer('1.1.0');
        self::assertSame('installed', $this->updates()->check(1_000_000)[0]['result']);

        foreach (['pinned' => '1.1.0', 'off' => '1.0.0'] as $mode => $served) {
            $this->offer('1.2.0');
            $updates = $this->updatesDuring(static function () use ($controller, $mode): void {
                $controller->setUpdateMode('chatgpt-ads', ['mode' => $mode]);
            });
            $check = $updates->check(1_000_200)[0];
            $status = $controller->updates()['data']['skills'][0];
            self::assertSame('1.1.0', $status['stored_version']);
            self::assertSame($served, $controller->show('chatgpt-ads', [])['data']['version']);
            self::assertSame('skipped', $check['result']);
            self::assertSame(1_000_000, $status['checked_at']);
            $controller->setUpdateMode('chatgpt-ads', ['mode' => 'auto']);
        }
        self::assertSame('installed', $this->updates()->check(1_000_300)[0]['result']);
        self::assertSame('1.2.0', $controller->show('chatgpt-ads', [])['data']['version']);
    }

    /** An admin and cron can start with the same version in the same second. */
    public function testALateCheckCannotUndoANewerInstallOrItsStatus(): void
    {
        $this->offer('1.1.0');
        $first = $this->updatesDuring(function (): void {
            $this->offer('1.2.0');
            self::assertSame('installed', $this->updates()->check(1_000_000)[0]['result']);
        });
        $result = $first->check(1_000_000, null, true)[0];
        self::assertSame('1.2.0', $this->updates()->bundle()->version('chatgpt-ads'));
        self::assertSame('skipped', $result['result']);

        $this->answer = ['status' => 503, 'body' => 'busy', 'redirect' => null, 'error' => ''];
        $failed = $this->updatesDuring(function (): void {
            $this->offer('1.3.0');
            self::assertSame('installed', $this->updates()->check(1_000_200)[0]['result']);
        });
        $failed->check(1_000_100);
        $status = $this->updates()->status()['skills'][0];
        self::assertSame('1.3.0', $status['served_version']);
        self::assertSame(1_000_200, $status['checked_at']);
        self::assertNull($status['last_problem']);
    }

    /** Both install and status writes belong only to the checked playbook. */
    public function testCheckingOneSkillLeavesAnotherPinnedRowUnchanged(): void
    {
        $store = $this->store();
        $store->setMode('another-playbook', 'pinned');
        $other = $store->rows()['another-playbook'];
        $this->offer('1.1.0');
        $updates = $this->updates();
        self::assertSame('installed', $updates->check(1_000_000, 'chatgpt-ads')[0]['result']);
        self::assertSame('1.1.0', $updates->bundle()->version('chatgpt-ads'));
        self::assertSame($other, $store->rows()['another-playbook']);

        $this->answer = ['status' => 503, 'body' => 'busy', 'redirect' => null, 'error' => ''];
        self::assertSame('failed', $updates->check(1_000_100, 'chatgpt-ads')[0]['result']);
        self::assertNotNull($updates->status()['skills'][0]['last_problem']);
        self::assertSame('1.1.0', $updates->bundle()->version('chatgpt-ads'));
        self::assertSame($other, $store->rows()['another-playbook']);
    }

    /** A missing portal endpoint is an error. A later null envelope clears the problem. */
    public function testMissingEndpointAndNoNewerVersionKeepTheInstalledSkillWithDistinctStatus(): void
    {
        $this->offer('1.1.0');
        $updates = $this->updates();
        $updates->check(1_000_000);
        $this->answer = ['status' => 404, 'body' => 'Not Found', 'redirect' => null, 'error' => ''];
        self::assertSame('failed', $updates->check(1_000_100)[0]['result']);
        $status = $updates->status()['skills'][0];
        self::assertStringContainsString('offers no updates', $status['last_problem']);
        self::assertSame('1.1.0', $status['served_version']);
        self::assertSame(1_000_000, $status['installed_at']);

        $this->answer = ['status' => 200, 'body' => '{"data":{"envelope":null}}', 'redirect' => null, 'error' => ''];
        self::assertSame('none_newer', $updates->check(1_000_200)[0]['result']);
        $status = $updates->status()['skills'][0];
        self::assertNull($status['last_problem']);
        self::assertSame('1.1.0', $status['served_version']);
        self::assertSame(1_000_000, $status['installed_at']);
    }

    private function offer(string $version): void
    {
        $payload = SkillUpdateTest::payload();
        $payload['skill']['version'] = $version;
        $envelope = SkillUpdateTest::envelope($payload, $this->secret);
        $this->answer = [
            'status' => 200, 'body' => json_encode(['data' => ['envelope' => $envelope]], JSON_THROW_ON_ERROR),
            'redirect' => null, 'error' => '',
        ];
    }

    private function updatesDuring(callable $whileFetching): SkillUpdates
    {
        return new SkillUpdates(
            $this->store(),
            SkillBundle::load(),
            new SkillUpdate(['k-test' => $this->public]),
            '1.9.81',
            function (array $options) use ($whileFetching): array {
                $answer = ($this->hop())($options);
                $whileFetching();
                return $answer;
            }
        );
    }

    public function testTheControllerServesTheUpdateAndRefusesBadInput(): void
    {
        $this->answer['body'] = json_encode(['data' => ['envelope' => SkillUpdateTest::envelope(SkillUpdateTest::payload(), $this->secret)]], JSON_THROW_ON_ERROR);
        $controller = new SkillsController(self::$db, 1, fn (): SkillUpdates => $this->updates());

        $checked = $controller->checkUpdates([]);
        self::assertSame('installed', $checked['data']['results'][0]['result']);
        $shown = $controller->show('chatgpt-ads', []);
        self::assertSame('update', $shown['data']['source']);
        self::assertStringContainsString('Updated step.', $shown['data']['skill_md']);
        $bundled = $controller->show('chatgpt-ads', ['source' => 'bundled']);
        self::assertSame('bundled', $bundled['data']['source']);
        self::assertStringNotContainsString('Updated step.', $bundled['data']['skill_md']);
        $listed = $controller->list([]);
        $byId = array_column($listed['data']['skills'], null, 'id');
        self::assertSame('1.1.0', $byId['chatgpt-ads']['version']);
        self::assertSame(['destination_set_strategy', 'ad_campaign_set_target', 'ad_campaign_set_hints', 'ad_campaign_create_ad_group', 'ad_campaign_pause'], $byId['chatgpt-ads']['proposes']);

        $set = $controller->setUpdateMode('chatgpt-ads', ['mode' => 'off']);
        self::assertSame('off', $set['data']['skills'][0]['mode']);
        self::assertSame('bundled', $controller->show('chatgpt-ads', [])['data']['source']);

        $invalid = [
            static fn () => $controller->show('chatgpt-ads', ['source' => 'newest']),
            static fn () => $controller->setUpdateMode('chatgpt-ads', ['mode' => 'sometimes']),
            static fn () => $controller->setUpdateMode('chatgpt-ads', ['mode' => 'auto', 'also' => 1]),
            static fn () => $controller->checkUpdates(['skill' => 'ad-account-audit']),
        ];
        foreach ($invalid as $i => $call) {
            try {
                $call();
                self::fail("case $i was not refused");
            } catch (ValidationException) {
                self::assertTrue(true);
            }
        }
        $this->expectException(NotFoundException::class);
        $controller->setUpdateMode('ad-account-audit', ['mode' => 'off']);
    }

    private function store(): SkillUpdateStore
    {
        return new SkillUpdateStore(new Connection(self::$db));
    }

    private function updates(): SkillUpdates
    {
        return new SkillUpdates($this->store(), SkillBundle::load(), new SkillUpdate(['k-test' => $this->public]), '1.9.81', $this->hop());
    }

    /** @return callable(array<int, mixed>): array{status: int, body: string|null, redirect: string|null, error: string} */
    private function hop(): callable
    {
        return function (array $options): array {
            $this->asked[] = (string) $options[CURLOPT_URL];
            return $this->answer;
        };
    }
}
