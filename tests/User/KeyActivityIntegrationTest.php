<?php

declare(strict_types=1);

namespace Tests\User;

use Api\V3\Auth;
use Api\V3\AuthException;
use Api\V3\Support\AiConnect;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\User\ApiKeyActivity;
use Prosper202\User\ApiKeyStore;
use Prosper202\User\UserDataPurge;
use Tests\Report\ScratchReportDatabase;
use Tests\Support\ServedInstall;

/**
 * Account › Key activity as served: what the API records of a key's
 * requests, what the page shows of it and to whom, and its Revoke.
 *
 * @group integration
 */
final class KeyActivityIntegrationTest extends TestCase
{
    use ScratchReportDatabase;
    use ServedInstall;

    private const ADMIN = 3971;
    private const OTHER = 3972;
    private const PAGE = '/202-account/key-activity.php';

    public static function setUpBeforeClass(): void
    {
        self::serve();
    }

    public static function tearDownAfterClass(): void
    {
        self::stopServing();
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireServed();
        self::cleanUp();
        self::served(self::ADMIN, 2);
        self::served(self::OTHER, 3);
    }

    private static function cleanUp(): void
    {
        foreach ([self::ADMIN, self::OTHER] as $user) {
            foreach (['202_aff_networks', '202_ppc_networks', '202_ppc_accounts', '202_api_key_activity', '202_api_key_revocations'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $user");
            }
            self::forget($user);
        }
    }

    /** @return array<string, list<string>> area => kinds */
    private static function recorded(int $userId, string $key): array
    {
        $areas = ApiKeyActivity::ofUser(new Connection(self::requireScratch()), $userId)[ApiKeyStore::hash($key)] ?? [];

        return array_map(static fn (array $kinds): array => array_keys($kinds), $areas);
    }

    private static function panel(string $page, string $key): string
    {
        $mark = 'data-key-activity="' . substr(ApiKeyStore::hash($key), 0, 16) . '"';
        self::assertSame(1, preg_match('#<section[^>]*' . preg_quote($mark, '#') . '.*?</section>#s', $page, $m), 'the key has a panel: ' . substr($page, 0, 400) . self::serverLog());

        return $m[0];
    }

    /** @return array<string, string> the revoke form's own fields */
    private static function revokeFields(string $panel): array
    {
        self::assertGreaterThan(0, preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $panel, $m));

        return array_combine($m[1], $m[2]);
    }

    private static function lives(string $key): bool
    {
        [$status] = self::api('GET', '/me', $key);

        return $status === 200;
    }

    public function testEachRequestIsRecordedByItsAreaAndKind(): void
    {
        $key = self::key(self::ADMIN, '*', 'Script');
        self::assertSame(200, self::api('GET', '/campaigns', $key)[0], self::serverLog());
        self::assertSame(['campaigns' => ['read']], self::recorded(self::ADMIN, $key), self::serverLog());

        [$status, $made, $raw] = self::api('POST', '/aff-networks', $key, ['aff_network_name' => 'Made']);
        self::assertSame(201, $status, $raw);
        $id = $made['data']['aff_network_id'];
        self::assertSame(404, self::api('DELETE', '/ppc-networks/999999?dry_run=1', $key)[0]);
        self::assertSame(200, self::api('DELETE', "/aff-networks/$id?dry_run=1", $key)[0]);
        [$status, $staged] = self::api('POST', '/text-ads?staged=1', $key, ['text_ad_name' => 'A']);
        self::assertSame(202, $status);
        self::assertSame(422, self::api('POST', '/trackers', $key, ['nope' => 1])[0]);
        self::assertSame(200, self::api('GET', '/me', $key)[0]);

        $recorded = self::recorded(self::ADMIN, $key);
        ksort($recorded);
        self::assertSame([
            'aff-networks' => ['read', 'write'],
            'campaigns' => ['read'],
            'text-ads' => ['propose'],
        ], $recorded, 'a refused request, one that found nothing and /me touched no area');

        self::assertSame(200, self::api('POST', '/staged-changes/' . $staged['data']['change_id'] . '/discard', $key)[0]);
        self::assertSame(['write'], self::recorded(self::ADMIN, $key)['staged-changes'] ?? []);
        self::assertSame([], self::recorded(self::OTHER, $key));
    }

    public function testApplyingIsAWriteOfTheKeyThatApplied(): void
    {
        $proposer = self::key(self::ADMIN, (string) AiConnect::scopeFor('propose'), 'AI: Helper');
        $applier = self::key(self::ADMIN, '*', 'Approver');
        [, $staged] = self::api('POST', '/aff-networks?staged=1', $proposer, ['aff_network_name' => 'Applied']);
        [$status, , $raw] = self::api('POST', '/staged-changes/' . $staged['data']['change_id'] . '/apply', $applier);
        self::assertSame(200, $status, $raw . self::serverLog());
        self::assertSame(['aff-networks' => ['propose']], self::recorded(self::ADMIN, $proposer));
        self::assertSame(['aff-networks' => ['write']], self::recorded(self::ADMIN, $applier));

        $asked = self::key(self::OTHER, (string) AiConnect::scopeFor('propose'), 'AI: Theirs');
        [, $staged] = self::api('POST', '/aff-networks?staged=1', $asked, ['aff_network_name' => 'Their secret plan']);
        [$status, , $raw] = self::api('POST', '/staged-changes/' . $staged['data']['change_id'] . '/apply', $applier);
        self::assertSame(200, $status, $raw . self::serverLog());
        [, , $page] = self::call('GET', self::PAGE, self::signIn(self::ADMIN));
        $panel = self::panel($page, $applier);
        self::assertStringContainsString('a record of another user', $panel);
        self::assertStringNotContainsString('Their secret plan', $page);
    }

    public function testAKeyInUseWritesOnceInAnInterval(): void
    {
        $db = self::requireScratch();
        $key = self::key(self::ADMIN, '*', null);
        $seen = static function () use ($key): array {
            $row = ApiKeyActivity::ofUser(new Connection(self::requireScratch()), self::ADMIN)[ApiKeyStore::hash($key)]['reports']['read'];
            return [$row['first_at'], $row['last_at']];
        };
        $at = 1_790_000_000;
        ApiKeyActivity::note($db, self::ADMIN, $key, 'reports', 'read', $at);
        self::assertSame([$at, $at], $seen());
        self::q('CREATE TRIGGER p202_hk7e_refuse BEFORE UPDATE ON 202_api_key_activity FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'written\'');
        $log = self::$dir . '/note.log';
        $was = ini_set('error_log', $log);
        try {
            ApiKeyActivity::note($db, self::ADMIN, $key, 'reports', 'read', $at + ApiKeyActivity::EVERY - 1);
            self::assertFileDoesNotExist($log, 'nothing is written within the interval');
            ApiKeyActivity::note($db, self::ADMIN, $key, 'reports', 'read', $at + ApiKeyActivity::EVERY);
            self::assertStringContainsString('was not recorded: ', (string) file_get_contents($log), 'a write that fails is logged, not thrown');
            self::assertStringNotContainsString($key, (string) file_get_contents($log));
        } finally {
            ini_set('error_log', (string) $was);
            self::q('DROP TRIGGER p202_hk7e_refuse');
        }
        ApiKeyActivity::note($db, self::ADMIN, $key, 'reports', 'read', $at + ApiKeyActivity::EVERY);
        self::assertSame([$at, $at + ApiKeyActivity::EVERY], $seen());
    }

    public function testARequestIsAnsweredWhenItsUseCannotBeRecorded(): void
    {
        $key = self::key(self::ADMIN, '*', null);
        self::q('RENAME TABLE 202_api_key_activity TO 202_api_key_activity_away');
        try {
            [$status, $answer] = self::api('GET', '/campaigns', $key);
            $log = self::serverLog();
        } finally {
            self::q('RENAME TABLE 202_api_key_activity_away TO 202_api_key_activity');
        }
        self::assertSame(200, $status);
        self::assertSame([], $answer['data'] ?? null);
        self::assertStringNotContainsString('was not recorded', $log, 'before its upgrade the missing table is no news');
    }

    public function testThePageShowsEachKeysAreasChangesAndProposalsAsText(): void
    {
        $script = self::key(self::ADMIN, '*', 'Night script');
        $ai = self::key(self::ADMIN, (string) AiConnect::scopeFor('propose'), 'AI: <b>Helper</b>');
        self::assertSame(201, self::api('POST', '/aff-networks', $script, ['aff_network_name' => '<img src=x>'])[0]);
        self::assertSame(202, self::api('POST', '/aff-networks?staged=1', $ai, ['aff_network_name' => 'Asked'])[0]);
        $theirs = self::key(self::OTHER, '*', 'Not mine');
        self::assertSame(201, self::api('POST', '/aff-networks', $theirs, ['aff_network_name' => 'Hidden name'])[0]);

        $jar = self::signIn(self::ADMIN);
        [$status, , $page] = self::call('GET', self::PAGE, $jar);
        self::assertSame(200, $status, self::serverLog());
        self::assertStringNotContainsString('Hidden name', $page);
        self::assertStringContainsString('P202_EGRESS_PROXY in 202-config.php', self::serverLog(), 'what the page sends out is refused here, before it leaves');
        self::assertStringNotContainsString($script, $page);
        self::assertStringNotContainsString('a record of another user', $page, 'nor is their change under one of these keys');
        foreach (['made by a signed-in person, not a key', 'from version 1.9.82 on', 'the newest 5,000 of each', 'versions 1 and 2', 'stays here for 30 days'] as $limit) {
            self::assertStringContainsString($limit, $page);
        }

        $panel = self::panel($page, $script);
        self::assertMatchesRegularExpression('#data-area="aff-networks">\s*<td>Categories</td>\s*<td data-kind="read"><span[^>]*>not recorded</span></td>\s*<td data-kind="write">\w{3} \d+, \d{4} #', $panel);
        self::assertStringContainsString('&lt;img src=x&gt;', $panel);
        self::assertStringNotContainsString('<img', $panel);
        self::assertStringNotContainsString('data-key-proposals', $panel);

        $panel = self::panel($page, $ai);
        self::assertStringContainsString('AI: &lt;b&gt;Helper&lt;/b&gt;', $panel);
        self::assertStringContainsString('AI connection ', $panel);
        self::assertStringContainsString('data-key-proposals', $panel);
        self::assertStringContainsString('Waiting', $panel);
        self::assertStringNotContainsString('data-key-changes', $panel, 'the script\'s change is not the connection\'s');
    }

    public function testAnotherUsersKeysAreAnAdminsToSee(): void
    {
        $theirs = self::key(self::OTHER, '*', 'Their key');
        $mine = self::key(self::ADMIN, '*', 'My key');
        self::assertSame(201, self::api('POST', '/aff-networks', $theirs, ['aff_network_name' => 'Theirs'])[0]);
        $jar = self::signIn(self::ADMIN);
        [, , $page] = self::call('GET', self::PAGE, $jar);
        self::assertStringContainsString('<option value="' . self::OTHER . '">served' . self::OTHER . '</option>', $page);
        self::assertStringNotContainsString('Their key', $page);
        [, , $page] = self::call('GET', self::PAGE . '?user=' . self::OTHER, $jar);
        self::assertStringContainsString('Theirs', self::panel($page, $theirs));
        self::assertStringNotContainsString('My key', $page);

        self::q('UPDATE 202_user_role SET role_id = 2 WHERE user_id = ' . self::OTHER); // an admin acts on no other admin
        [, , $page] = self::call('GET', self::PAGE . '?user=' . self::OTHER, $jar);
        self::assertStringContainsString('keys are not available to you.', $page);
        self::assertStringNotContainsString('Their key', $page);
        self::panel($page, $mine);
        foreach (['999999', 'x', '0'] as $nobody) {
            [, , $page] = self::call('GET', self::PAGE . '?user=' . $nobody, $jar);
            self::assertStringContainsString('keys are not available to you.', $page, $nobody);
        }

        self::q('UPDATE 202_user_role SET role_id = 3 WHERE user_id = ' . self::OTHER);
        $their = self::signIn(self::OTHER);
        [$status] = self::call('GET', self::PAGE, $their);
        self::assertSame(302, $status, 'a role without personal settings has no keys page either');
    }

    public function testRevokeAsksTheTokenAndWhoseKeyItIs(): void
    {
        $mine = self::key(self::ADMIN, '*', 'Mine');
        $kept = self::key(self::ADMIN, '*', 'Kept');
        $theirs = self::key(self::OTHER, '*', 'Theirs');
        $jar = self::signIn(self::ADMIN);
        [, , $page] = self::call('GET', self::PAGE, $jar);
        $fields = self::revokeFields(self::panel($page, $mine));

        [$status] = self::call('POST', self::PAGE, $jar, [], null, ['token' => 'wrong'] + $fields);
        self::assertSame(303, $status);
        self::assertTrue(self::lives($mine), 'refused without the session\'s token');
        self::call('POST', self::PAGE, $jar, [], null, ['api_key_ref' => ApiKeyStore::hash($theirs)] + $fields);
        self::assertTrue(self::lives($theirs), 'a key is revoked only of the user it is named with');
        self::q('UPDATE 202_user_role SET role_id = 2 WHERE user_id = ' . self::OTHER);
        self::call('POST', self::PAGE, $jar, [], null, ['user' => (string) self::OTHER, 'api_key_ref' => ApiKeyStore::hash($theirs)] + $fields);
        self::assertTrue(self::lives($theirs), 'an admin acts on no other admin');

        [$status, , , $to] = self::call('POST', self::PAGE, $jar, [], null, $fields);
        self::assertSame([303, self::PAGE], [$status, parse_url($to, PHP_URL_PATH)]);
        self::assertFalse(self::lives($mine));
        self::assertTrue(self::lives($kept));
        [, , $page] = self::call('GET', self::PAGE, $jar);
        self::assertStringContainsString('API key revoked.', $page);

        self::q('UPDATE 202_user_role SET role_id = 3 WHERE user_id = ' . self::OTHER);
        self::call('POST', self::PAGE, $jar, [], null, ['user' => (string) self::OTHER, 'api_key_ref' => ApiKeyStore::hash($theirs)] + $fields);
        self::assertFalse(self::lives($theirs), 'an admin revokes the key of a user they manage');
    }

    public function testActivityGoesWithItsKeyAndItsUser(): void
    {
        $db = self::requireScratch();
        // What other suites' deleted keys left in the table is not counted below.
        ApiKeyActivity::removeOrphans(new Connection($db));
        $kept = self::key(self::ADMIN, '*', null);
        $gone = self::key(self::ADMIN, '*', null);
        $old = str_repeat('a1', 32); // stored as it was before 1.9.78, in the clear
        self::row('202_api_keys', ['user_id' => self::ADMIN, 'api_key' => $old, 'created_at' => 1]);
        foreach ([$kept, $gone, $old] as $key) {
            ApiKeyActivity::note($db, self::ADMIN, $key, 'reports', 'read', time());
        }
        self::q('DELETE FROM 202_api_keys WHERE key_hash = ' . self::str(ApiKeyStore::hash($gone)));
        self::assertSame(1, ApiKeyActivity::removeOrphans(new Connection($db)));
        self::assertSame([[], ['reports'], ['reports']], [
            self::recorded(self::ADMIN, $gone),
            array_keys(self::recorded(self::ADMIN, $kept)),
            array_keys(self::recorded(self::ADMIN, $old)),
        ]);
        self::assertContains('DELETE FROM 202_api_key_activity WHERE user_id = ?', self::purged());
        self::assertContains('DELETE FROM 202_api_key_revocations WHERE user_id = ?', self::purged());
    }

    /** @return list<string> */
    private static function purged(): array
    {
        $constants = (new \ReflectionClass(UserDataPurge::class))->getConstants();
        $statements = [];
        array_walk_recursive($constants, static function (mixed $value) use (&$statements): void {
            if (is_string($value)) {
                $statements[] = $value;
            }
        });

        return $statements;
    }

    /** The one state file of that name, read, given to $edit and written back. */
    private static function editState(string $file, callable $edit): void
    {
        $found = glob(self::$dir . '/state/*/' . $file) ?: [];
        self::assertCount(1, $found, $file);
        $state = json_decode((string) file_get_contents($found[0]), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotFalse(file_put_contents($found[0], json_encode($edit($state), JSON_THROW_ON_ERROR)));
    }

    /** Runs $while with the one state file of that name unreadable as JSON. */
    private static function withBrokenState(string $file, callable $while): void
    {
        $found = glob(self::$dir . '/state/*/' . $file) ?: [];
        self::assertCount(1, $found, $file);
        $was = (string) file_get_contents($found[0]);
        self::assertNotFalse(file_put_contents($found[0], substr($was, 0, -3)));
        try {
            $while();
        } finally {
            self::assertNotFalse(file_put_contents($found[0], $was));
        }
    }

    public function testAnAreaSeenOnlyInTheChangeFeedHasARow(): void
    {
        $key = self::key(self::ADMIN, '*', 'Connector');
        [$status, , $raw] = self::api('POST', '/ppc-networks/chatgpt-ads', $key, []);
        self::assertContains($status, [200, 201], $raw);
        self::assertSame(['ppc-networks' => ['write']], self::recorded(self::ADMIN, $key), 'the request is recorded in its own area');
        $jar = self::signIn(self::ADMIN);
        [, , $page] = self::call('GET', self::PAGE, $jar);
        $panel = self::panel($page, $key);
        self::assertStringContainsString('Created in Traffic source accounts', $panel);
        self::assertMatchesRegularExpression('#data-area="ppc-accounts">.*?<td data-kind="write">\w{3} \d+, \d{4} #s', $panel);

        self::q('DELETE FROM 202_api_key_activity WHERE user_id = ' . self::ADMIN);
        [, , $page] = self::call('GET', self::PAGE, $jar);
        self::assertMatchesRegularExpression('#data-area="ppc-networks">.*?<td data-kind="write">\w{3} \d+, \d{4} #s', self::panel($page, $key), 'even with nothing recorded');
    }

    public function testTheNewestChangesAreListedFirstAndNoMoreThanTheLimit(): void
    {
        $key = self::key(self::ADMIN, '*', 'Busy');
        $made = 12;
        for ($i = 1; $i <= $made; $i++) {
            self::assertSame(201, self::api('POST', '/aff-networks', $key, ['aff_network_name' => sprintf('Made %02d', $i)])[0]);
        }
        self::assertSame(201, self::api('POST', '/ppc-networks', $key, ['ppc_network_name' => 'Between'])[0]);
        $now = time();
        self::editState('changes/aff-networks.json', static function (array $state) use ($now, $made): array {
            foreach ($state['items'] as &$item) {
                if (preg_match('/^Made (\d+)$/', (string) ($item['record']['aff_network_name'] ?? ''), $m) === 1) {
                    $item['changed_at_epoch'] = $now - 60 * ($made - (int) $m[1]);
                }
            }

            return $state;
        });
        self::editState('changes/ppc-networks.json', static function (array $state) use ($now): array {
            foreach ($state['items'] as &$item) {
                $item['changed_at_epoch'] = ($item['record']['ppc_network_name'] ?? '') === 'Between' ? $now - 90 : $item['changed_at_epoch'];
            }

            return $state;
        });
        [, , $page] = self::call('GET', self::PAGE, self::signIn(self::ADMIN));
        preg_match_all('#<bdi class="text-break">([^<]+)</bdi>#', self::panel($page, $key), $names);
        self::assertSame(['Made 12', 'Made 11', 'Between', 'Made 10', 'Made 09', 'Made 08', 'Made 07', 'Made 06', 'Made 05', 'Made 04'], $names[1]);
    }

    public function testAProposalPastItsTimeIsSaidToHaveExpired(): void
    {
        $key = self::key(self::ADMIN, (string) AiConnect::scopeFor('propose'), 'AI: Late');
        [, $staged] = self::api('POST', '/aff-networks?staged=1', $key, ['aff_network_name' => 'Too late']);
        self::editState('staged_changes/user-' . self::ADMIN . '.json', static function (array $state) use ($staged): array {
            foreach ($state['items'] as &$item) {
                $item['expires_at_epoch'] = $item['change_id'] === $staged['data']['change_id'] ? time() - 1 : $item['expires_at_epoch'];
            }

            return $state;
        });
        [, , $page] = self::call('GET', self::PAGE, self::signIn(self::ADMIN));
        $panel = self::panel($page, $key);
        self::assertStringContainsString('>Expired</span>', $panel);
        self::assertStringNotContainsString('>Waiting</span>', $panel);
    }

    public function testWhatCannotBeReadIsSaid(): void
    {
        $key = self::key(self::ADMIN, '*', 'Told');
        self::assertSame(201, self::api('POST', '/ppc-networks', $key, ['ppc_network_name' => 'Read well'])[0]);
        self::assertSame(201, self::api('POST', '/aff-networks', $key, ['aff_network_name' => 'Lost'])[0]);
        self::assertSame(202, self::api('POST', '/aff-networks?staged=1', $key, ['aff_network_name' => 'Asked'])[0]);
        $jar = self::signIn(self::ADMIN);

        self::withBrokenState('staged_changes/user-' . self::ADMIN . '.json', static function () use ($jar, $key): void {
            [, , $page] = self::call('GET', self::PAGE, $jar);
            self::assertStringContainsString('The proposed changes could not be read, so none are shown here.', $page);
            self::assertStringContainsString('Read well', self::panel($page, $key));
        });
        self::withBrokenState('changes/aff-networks.json', static function () use ($jar, $key): void {
            [, , $page] = self::call('GET', self::PAGE, $jar);
            self::assertStringContainsString('The changes to Categories could not be read, so they may be missing here.', $page);
            self::assertStringContainsString('Read well', self::panel($page, $key));
            self::assertStringContainsString('data-key-proposals', self::panel($page, $key));
        });
        [$dir] = glob(self::$dir . '/state/install-*') ?: [''];
        self::assertDirectoryExists($dir);
        self::assertTrue(chmod($dir, 0));
        try {
            [$status, , $page] = self::call('GET', self::PAGE, $jar);
        } finally {
            chmod($dir, 0700);
        }
        self::assertSame(200, $status);
        self::assertStringContainsString('What the keys did could not be read just now, so none of it is shown. Revoke still works.', $page);
        self::assertStringNotContainsString('Nothing recorded by area yet.', $page);
        self::revokeFields(self::panel($page, $key));
    }

    public function testThePickerListsWhomTheViewerMayManage(): void
    {
        self::key(self::ADMIN, '*', 'Mine');
        self::key(self::OTHER, '*', 'Theirs');
        $jar = self::signIn(self::ADMIN);
        $option = '<option value="' . self::OTHER . '"';
        self::q('UPDATE 202_user_role SET role_id = 2 WHERE user_id = ' . self::OTHER);
        [, , $page] = self::call('GET', self::PAGE, $jar);
        self::assertStringNotContainsString($option, $page, 'an admin acts on no other admin');
        self::q('UPDATE 202_user_role SET role_id = 3 WHERE user_id = ' . self::OTHER);
        [, , $page] = self::call('GET', self::PAGE, $jar);
        self::assertStringContainsString($option, $page);
        self::q('UPDATE 202_users SET user_deleted = 1 WHERE user_id = ' . self::OTHER);
        [, , $page] = self::call('GET', self::PAGE, $jar);
        self::assertStringNotContainsString($option, $page);
        [, , $page] = self::call('GET', self::PAGE . '?user=' . self::OTHER, $jar);
        self::assertStringContainsString('keys are not available to you.', $page, 'a deleted user is nobody');
        self::assertStringNotContainsString('Theirs', $page);

        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/202-account/key-activity.php');
        self::assertSame(2, substr_count($source, '$target('), 'the user is checked once for a POST and once for a GET, never once per user listed');
    }

    /** mayManageUsersSql() lists exactly the users requireMayManageUser() passes. */
    public function testTheListsRuleIsTheRuleOfOneUser(): void
    {
        $db = self::requireScratch();
        $first = (int) ($db->query('SELECT COUNT(*) FROM 202_users WHERE user_id = 1')->fetch_row()[0]) === 0;
        if ($first) {
            self::q("INSERT INTO 202_users SET user_id = 1, user_name = 'key-activity-first', user_email = 'first@example.com', user_dash_email = '', user_pass = 'x', user_time_register = 0, install_hash = '', user_hash = ''");
        }
        try {
            foreach ([1, 2, 3] as $mine) {
                foreach ([1, 2, 3] as $their) {
                    self::q("UPDATE 202_user_role SET role_id = $mine WHERE user_id = " . self::ADMIN);
                    self::q("UPDATE 202_user_role SET role_id = $their WHERE user_id = " . self::OTHER);
                    $viewer = Auth::forSignedInUser(self::ADMIN, $db);
                    $passed = [];
                    foreach ([1, self::ADMIN, self::OTHER] as $target) {
                        try {
                            $viewer->requireMayManageUser($db, $target);
                            $passed[] = $target;
                        } catch (AuthException $refused) {
                            self::assertSame(403, $refused->getCode());
                        }
                    }
                    $listed = $db->query('SELECT u.user_id FROM 202_users u WHERE u.user_id IN (1, ' . self::ADMIN . ', ' . self::OTHER . ') AND '
                        . $viewer->mayManageUsersSql($db) . ' ORDER BY u.user_id')->fetch_all();
                    self::assertSame($passed, array_map('intval', array_column($listed, 0)), "role $mine over role $their");
                }
            }
        } finally {
            if ($first) {
                self::q('DELETE FROM 202_users WHERE user_id = 1');
            }
        }
    }

    /** @return list<string> the panels of revoked keys */
    private static function revokedPanels(string $page): array
    {
        preg_match_all('#<section[^>]*data-revoked-key=.*?</section>#s', $page, $m);

        return $m[0];
    }

    /** Runs the cron's own PruneEndedApiKeys(). */
    private static function runTheCronsPrune(): void
    {
        $cron = (string) file_get_contents(dirname(__DIR__, 2) . '/202-cronjobs/index.php');
        self::assertSame(1, preg_match('/^function RunHourlyCronJob\(.*?^}/ms', $cron, $hourly));
        self::assertStringContainsString("\n        PruneEndedApiKeys();\n", $hourly[0]);
        if (!function_exists(__NAMESPACE__ . '\\PruneEndedApiKeys')) {
            self::assertSame(1, preg_match('/^function PruneEndedApiKeys\(.*?^}/ms', $cron, $prune));
            eval('namespace ' . __NAMESPACE__ . '; function getDatabaseConnection(): \mysqli { return KeyActivityIntegrationTest::cronDatabase(); } ' . $prune[0]);
        }
        (__NAMESPACE__ . '\\PruneEndedApiKeys')();
    }

    public static function cronDatabase(): \mysqli
    {
        return self::requireScratch();
    }

    public function testARevokedKeyStaysOnThePageForThirtyDaysWithNothingToTellTheKeyBy(): void
    {
        $key = self::key(self::ADMIN, '*', 'Night script');
        self::assertSame(201, self::api('POST', '/aff-networks', $key, ['aff_network_name' => 'Made at night'])[0]);
        $staged = [];
        foreach (['One', 'Two', 'Three'] as $name) {
            $staged[] = self::api('POST', '/aff-networks?staged=1', $key, ['aff_network_name' => $name])[1]['data']['change_id'];
        }
        $jar = self::signIn(self::ADMIN);
        $token = ['X-P202-CSRF: ' . self::csrf($jar)];
        [$status, , $raw] = self::call('POST', '/api/v3/staged-changes/' . $staged[0] . '/discard', $jar, $token);
        self::assertSame(200, $status, $raw . self::serverLog());
        [, , $page] = self::call('GET', self::PAGE, $jar);
        self::call('POST', self::PAGE, $jar, [], null, self::revokeFields(self::panel($page, $key)));

        [, , $page] = self::call('GET', self::PAGE, $jar);
        self::assertStringContainsString('API key revoked. Anything still using it is refused from now on.', $page);
        self::assertMatchesRegularExpression('#p202-flash__body">2 of its proposals still wait for an answer\. <a class="alert-link" href="[^"]*202-account/proposed-changes\.php">Open Proposed changes</a>#', $page);
        self::assertCount(1, $panels = self::revokedPanels($page), $page);
        foreach (['Night script', '>Revoked</span>', ' ' . substr($key, 0, 4) . '…', 'by <bdi>served' . self::ADMIN . '</bdi>', 'data-area="aff-networks"', 'Made at night',
            '>Discarded</span>', 'data-waiting="2"', 'proposed-changes.php'] as $shown) {
            self::assertStringContainsString($shown, $panels[0]);
        }
        self::assertStringNotContainsString('<form', $panels[0], 'there is nothing left to revoke');

        self::assertSame(200, self::call('POST', '/api/v3/staged-changes/' . $staged[1] . '/discard', $jar, $token)[0]);
        [, , $page] = self::call('GET', self::PAGE, $jar);
        self::assertStringContainsString('1 of its proposals still waits for an answer.', self::revokedPanels($page)[0], 'the count is of now, not of the revoke');

        $stored = '';
        foreach (['202_api_key_revocations', '202_api_key_activity', '202_api_keys'] as $table) {
            $stored .= json_encode(self::requireScratch()->query("SELECT * FROM $table WHERE user_id = " . self::ADMIN)->fetch_all(MYSQLI_ASSOC));
        }
        self::assertStringContainsString('Night script', $stored);
        foreach ([$key, ApiKeyStore::hash($key), substr($key, 0, 8), 'apikey:'] as $telling) {
            self::assertStringNotContainsString($telling, $stored);
        }

        $age = static fn (int $days) => self::q('UPDATE 202_api_key_revocations SET revoked_at = ' . (time() - $days * 86400) . ' WHERE user_id = ' . self::ADMIN);
        $left = static fn (): array => array_map(static fn (string $table): int => (int) self::requireScratch()
            ->query("SELECT COUNT(*) FROM $table WHERE user_id = " . self::ADMIN)->fetch_row()[0], ['202_api_key_revocations', '202_api_key_activity']);
        $age(29);
        $orphan = self::key(self::ADMIN, '*', null);
        ApiKeyActivity::note(self::requireScratch(), self::ADMIN, $orphan, 'reports', 'read', time());
        self::q('DELETE FROM 202_api_keys WHERE key_hash = ' . self::str(ApiKeyStore::hash($orphan)));
        self::runTheCronsPrune();
        self::assertSame([1, 2], $left(), 'the revoked key\'s two rows stay, a deleted key\'s goes');
        [, , $page] = self::call('GET', self::PAGE, $jar);
        self::assertCount(1, self::revokedPanels($page));
        $age(31);
        [, , $page] = self::call('GET', self::PAGE, $jar);
        self::assertCount(0, self::revokedPanels($page), 'not shown past its time, though the cron has not run');
        self::runTheCronsPrune();
        self::assertSame([0, 0], $left());
    }

    public function testRevokingAnothersLastKeyNamesThem(): void
    {
        $key = self::key(self::OTHER, '*', 'Only one');
        $jar = self::signIn(self::ADMIN);
        [, , $page] = self::call('GET', self::PAGE . '?user=' . self::OTHER, $jar);
        self::assertStringContainsString('Keys of <bdi class="text-break">served' . self::OTHER . '</bdi>', $page);
        [, , , $to] = self::call('POST', self::PAGE, $jar, [], null, self::revokeFields(self::panel($page, $key)));
        self::assertSame('user=' . self::OTHER, parse_url($to, PHP_URL_QUERY));
        self::q('DELETE FROM 202_api_key_revocations WHERE user_id = ' . self::OTHER); // as if it could not be kept
        [, , $page] = self::call('GET', self::PAGE . '?user=' . self::OTHER, $jar);
        self::assertStringContainsString('API key of served' . self::OTHER . ' revoked.', $page);
        self::assertStringContainsString('<option value="' . self::OTHER . '" selected>served' . self::OTHER . '</option>', $page);
        self::assertStringContainsString('<bdi class="text-break">served' . self::OTHER . '</bdi> has none.', $page);
    }

    public function testAKeyNobodyHoldsIsDeletedByItsRef(): void
    {
        $admins = self::key(self::ADMIN, '*', 'Admin script');
        $lost = self::key(self::OTHER, '*', 'Lost');
        $kept = self::key(self::OTHER, '*', 'Kept');
        $keys = '/users/' . self::OTHER . '/api-keys';
        [$status, $answer, $raw] = self::api('GET', $keys, $admins);
        self::assertSame(200, $status, $raw);
        $refs = array_column($answer['data'], 'ref', 'label');
        self::assertSame(ApiKeyStore::hash($lost), $refs['Lost']);
        self::assertStringNotContainsString($lost, $raw);

        // A ref signs in to nothing, and a key is not read as one.
        self::assertSame(401, self::api('GET', '/me', $refs['Lost'])[0]);
        foreach (
            [
            $lost => 404,
            strtoupper($refs['Lost']) => 422,
            substr($refs['Lost'], 1) => 422,
            ] as $wrong => $expected
        ) {
            [$status, $answer, $raw] = self::api('DELETE', "$keys/by-ref/$wrong", $admins);
            self::assertSame($expected, $status, $raw);
            self::assertSame($expected === 422, isset($answer['field_errors']['ref']), $raw);
        }
        self::assertSame(404, self::api('DELETE', "$keys/{$refs['Lost']}", $admins)[0], 'nor a ref as a key');
        self::assertSame(
            404,
            self::api('DELETE', '/users/' . self::ADMIN . "/api-keys/by-ref/{$refs['Lost']}", $admins)[0],
            'another user\'s'
        );
        $own = self::key(self::ADMIN, '*', null);
        self::assertSame(
            403,
            self::api('DELETE', '/users/' . self::ADMIN . '/api-keys/by-ref/' . ApiKeyStore::hash($own), $kept)[0]
        );

        [$status, $answer, $raw] = self::api('DELETE', "$keys/by-ref/{$refs['Lost']}?dry_run=1", $admins);
        self::assertSame([200, 'Lost'], [$status, $answer['data']['record']['label'] ?? null], $raw);
        self::assertTrue(self::lives($lost) && self::lives($kept) && self::lives($own));

        self::assertSame(204, self::api('DELETE', "$keys/by-ref/{$refs['Lost']}", $admins)[0], self::serverLog());
        self::assertSame([false, true], [self::lives($lost), self::lives($kept)]);
        self::assertSame(404, self::api('DELETE', "$keys/by-ref/{$refs['Lost']}", $admins)[0]);
        self::assertSame([['Lost', (string) self::ADMIN]], self::requireScratch()->query(
            'SELECT label, revoked_by FROM 202_api_key_revocations WHERE user_id = ' . self::OTHER
        )->fetch_all());
    }

    public function testEveryWayToRevokeKeepsWhatTheKeyDid(): void
    {
        $admins = self::key(self::ADMIN, '*', 'Admin script');
        $theirs = self::key(self::OTHER, '*', 'Theirs');
        $itself = self::key(self::OTHER, '*', 'AI: Leaver');
        [$status, , $raw] = self::api('DELETE', '/users/' . self::OTHER . '/api-keys/' . $theirs, $admins);
        self::assertSame(204, $status, $raw . self::serverLog());
        self::assertSame(200, self::api('POST', '/connect/revoke', $itself, [])[0]);
        self::assertSame([['AI: Leaver', self::OTHER], ['Theirs', self::ADMIN]], array_map(
            static fn (array $row): array => [$row[0], (int) $row[1]],
            self::requireScratch()->query('SELECT label, revoked_by FROM 202_api_key_revocations WHERE user_id = ' . self::OTHER . ' ORDER BY label')->fetch_all()
        ));
        self::assertFalse(self::lives($theirs));
        self::assertFalse(self::lives($itself));

        self::q('CREATE TRIGGER p202_hk7e_unkept BEFORE INSERT ON 202_api_key_revocations FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'refused\'');
        try {
            $jar = self::signIn(self::ADMIN);
            [, , $page] = self::call('GET', self::PAGE, $jar);
            self::call('POST', self::PAGE, $jar, [], null, self::revokeFields(self::panel($page, $admins)));
        } finally {
            self::q('DROP TRIGGER p202_hk7e_unkept');
        }
        self::assertFalse(self::lives($admins), 'a key is revoked though what it did cannot be kept');
        [, , $page] = self::call('GET', self::PAGE, $jar);
        self::assertStringContainsString('What it did could not be kept, so Key activity no longer shows it.', $page);
    }

    public function testTheFeedDoesNotServeWhichKeyMadeAChange(): void
    {
        $key = self::key(self::ADMIN, '*', null);
        self::assertSame(201, self::api('POST', '/aff-networks', $key, ['aff_network_name' => 'Fed'])[0]);
        [$status, $feed, $raw] = self::api('GET', '/changes/aff-networks', $key);
        self::assertSame(200, $status, $raw);
        self::assertStringContainsString('Fed', $raw);
        self::assertStringNotContainsString('key_ref', $raw);
        self::assertStringNotContainsString('apikey:', $raw);
    }
}
