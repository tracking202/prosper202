<?php

declare(strict_types=1);

namespace Tests\User;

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
            self::q("DELETE FROM 202_aff_networks WHERE user_id = $user");
            self::q("DELETE FROM 202_api_key_activity WHERE user_id = $user");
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
        foreach (['made by a signed-in person, not a key', 'from version 1.9.82 on', 'the newest 5,000 of each', 'versions 1 and 2'] as $limit) {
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
