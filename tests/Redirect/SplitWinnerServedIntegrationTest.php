<?php

declare(strict_types=1);

namespace Tests\Redirect;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;
use Tests\Support\ScratchDir;

/**
 * "Send everyone to the winner" as a person and an agent reach it: from
 * Setup › Redirector and Setup › Landing Pages, and through /api/v3, with
 * the redirects read afterwards. The pages run in a process of their own
 * (page-runner.php); the API and the redirects are served by `php -S` on
 * 127.0.0.1 over the scratch database.
 *
 * @group integration
 */
final class SplitWinnerServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;
    use \Tests\Report\SeedsSplitTests;

    private const USER = 5741;
    private const TRACKER = 5741;
    private const PUBLIC = 605741;
    private const A = 'https://a.example/';
    private const B = 'https://b.example/';

    /** A page asks Tracking202 for the newest version as it is drawn: nothing leaves this machine from here. */
    private const NO_OUTSIDE = ['HTTPS_PROXY' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9'];

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';
    private static string $dir = '';
    /** @var array<string, string> api key by scope */
    private static array $keys = [];
    /** @var list<string> */
    private static array $versions = [];
    private static int $visitor = 0;

    /** @var array{rotator: int, rule: int, to: array<string, int>} */
    private array $t;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php') || !self::connectScratch()) {
            return;
        }
        require_once $root . '/202-config/version.php';
        self::$versions = array_column(self::$db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC), 'version');
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => PROSPER202_VERSION]);
        $seeder = new DataSeeder(self::$db);
        $seeder->seedRoles();
        $seeder->seedPermissions();
        $seeder->seedRolePermissions();

        self::$dir = sys_get_temp_dir() . '/p202-split-winner-' . getmypid() . bin2hex(random_bytes(3));
        mkdir(self::$dir . '/state', 0700, true);
        mkdir(self::$dir . '/sessions', 0700);
        self::$log = self::$dir . '/server.log';
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['P202_TRUSTED_PROXIES' => '127.0.0.1', 'P202_SERVER_STATE_DIR' => self::$dir . '/state'] + self::NO_OUTSIDE + getenv()
        );
        self::$base = "http://127.0.0.1:$port";
        for ($i = 0; $i < 50 && ($socket = @fsockopen('127.0.0.1', $port)) === false; $i++) {
            usleep(100000);
        }
        if (is_resource($socket ?? null)) {
            fclose($socket);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        self::$server = null;
        ScratchDir::remove(self::$dir);
        if (self::$db !== null) {
            self::cleanUp();
            self::q('DELETE FROM 202_version');
            foreach (self::$versions as $version) {
                self::row('202_version', ['version' => $version]);
            }
            self::$db->close();
        }
        self::$db = null;
    }

    private static function cleanUp(): void
    {
        foreach (['202_api_keys', '202_user_role', '202_trackers', '202_last_ips', '202_clicks'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
        self::q("DELETE FROM 202_tracking_c4 WHERE c4 IN ('swf-served-a', 'swf-served-b')");
        self::removeSplitTests(self::USER);
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        self::$nextClick = 574000000;
        self::user(self::USER);
        self::q("UPDATE 202_users SET p202_customer_api_key = 'page-runner' WHERE user_id = " . self::USER);
        self::row('202_users_pref', ['user_id' => self::USER, 'user_account_currency' => 'USD', 'user_pref_privacy' => 'disabled']);
        $this->role('Super user');
        foreach (['*', 'rotators:write', 'rotators:write,reports:read', 'rotators:stage,reports:read'] as $scope) {
            self::$keys[$scope] = bin2hex(random_bytes(32));
            self::row('202_api_keys', ['user_id' => self::USER, 'api_key' => self::$keys[$scope], 'created_at' => time(), 'scope' => $scope]);
        }
        $this->t = self::splitRule(self::USER, [self::A => 50, self::B => 50]);
        foreach ([self::A => 100, self::B => 200] as $url => $sales) {
            self::arm(self::USER, ['rotator_id' => $this->t['rotator'], 'rule_id' => $this->t['rule'], 'rule_redirect_id' => $this->t['to'][$url]],
                2000, $sales, 10.0, 0.2);
        }
        self::row('202_trackers', [
            'tracker_id' => self::TRACKER, 'user_id' => self::USER, 'tracker_id_public' => self::PUBLIC, 'aff_campaign_id' => 0, 'text_ad_id' => 0,
            'ppc_account_id' => 0, 'landing_page_id' => 0, 'rotator_id' => $this->t['rotator'], 'click_cloaking' => 0, 'tracker_time' => time(),
        ]);
    }

    private function role(string $name): void
    {
        self::q('DELETE FROM 202_user_role WHERE user_id = ' . self::USER);
        self::q('INSERT INTO 202_user_role (user_id, role_id) SELECT ' . self::USER . ', role_id FROM 202_roles WHERE role_name = ' . self::str($name));
        self::assertSame(1, self::$db->affected_rows, "no role $name");
    }

    private function log(): string
    {
        return "\nserver log:\n" . (string) @file_get_contents(self::$log);
    }

    /** @return array{int, array<string, mixed>} */
    private function api(string $method, string $path, ?array $body = null, string $scope = '*'): array
    {
        $ch = curl_init(self::$base . '/api/v3' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . self::$keys[$scope], 'Content-Type: application/json']]
            + ($body === null ? [] : [CURLOPT_POSTFIELDS => (string) json_encode((object) $body)]));
        $raw = (string) curl_exec($ch);
        $answer = json_decode($raw, true);
        self::assertIsArray($answer, $raw . $this->log());

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $answer];
    }

    /** Where the next new visitor of the redirector's link goes. */
    private function visit(): string
    {
        $ch = curl_init(self::$base . '/tracking202/redirect/rtr.php?t202id=' . self::PUBLIC);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0 Safari/537.36',
            CURLOPT_HTTPHEADER => ['X-Forwarded-For: 198.51.100.' . (1 + self::$visitor++ % 250)]]);
        $out = (string) curl_exec($ch);
        self::assertSame(1, preg_match('~^Location:\s*(\S+)\s*$~mi', $out, $m), $out . $this->log());

        return strtok($m[1], '?');
    }

    /** @return array{winner: int, state: string} what the rule's split test offers now */
    private function shown(): array
    {
        [$status, $answer] = $this->api('GET', "/rotators/{$this->t['rotator']}/rules/{$this->t['rule']}/split-test");
        self::assertSame(200, $status, (string) json_encode($answer) . $this->log());

        return ['winner' => $answer['data']['send_to_winner']['winner_id'], 'state' => $answer['data']['send_to_winner']['state']];
    }

    private function path(): string
    {
        return "/rotators/{$this->t['rotator']}/rules/{$this->t['rule']}/split-test/winner";
    }

    /**
     * A page of the app, run as the account.
     *
     * @param array<string, string> $get
     * @param array<string, string> $post
     * @return array{string, array<string, mixed>} its output, the session it left
     */
    private function page(string $page, array $get = [], array $post = []): array
    {
        $env = ['P202_TEST_REPORT_USER' => (string) self::USER, 'P202_TEST_SESSION_DIR' => self::$dir . '/sessions',
            'P202_TEST_GET' => (string) json_encode((object) $get), 'P202_TEST_POST' => (string) json_encode((object) $post)] + self::NO_OUTSIDE + getenv();
        $proc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=E_ALL & ~E_DEPRECATED',
            dirname(__DIR__) . '/Setup/fixtures/page-runner.php', $page], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        self::assertNotSame(2, proc_close($proc), $err);
        self::assertDoesNotMatchRegularExpression('/(Fatal error|Warning|Notice):/', $out . $err);
        $session = [];
        foreach (glob(self::$dir . '/sessions/sess_*') ?: [] as $file) {
            if (preg_match('/p202_split_winner_flash\|(a:2:\{.*?\})/s', (string) file_get_contents($file), $m) === 1) {
                $session = (array) unserialize($m[1], ['allowed_classes' => false]);
            }
        }
        ScratchDir::remove(self::$dir . '/sessions');
        mkdir(self::$dir . '/sessions', 0700);

        return [$out, $session];
    }

    /** @return array<string, string> the hidden values of the form with id $id */
    private static function form(string $html, string $id): array
    {
        $at = strpos($html, ' id="' . $id . '"');
        self::assertNotFalse($at, "no form $id");
        $form = substr($html, $at, (int) strpos($html, '</form>', $at) - $at);
        self::assertSame(1, preg_match('/ data-p202-confirm="Send everyone to [^"]+"/', $form));
        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $form, $m);

        return array_combine($m[1], $m[2]);
    }

    /** @return int a landing page whose variant swf-served-a has won */
    private function pageTest(): int
    {
        $page = self::insert('INSERT INTO 202_landing_pages SET user_id = ' . self::USER . ", aff_campaign_id = 0, landing_page_nickname = 'swf page',"
            . " landing_page_url = 'https://lp.example/', landing_page_time = 0, landing_page_type = 1");
        self::row('202_landing_page_split_tests', ['landing_page_id' => $page, 'user_id' => self::USER, 'split_status' => 1, 'split_overwrite_c4' => 1,
            'split_variants' => '[{"name":"swf-served-a","weight":50},{"name":"swf-served-b","weight":50}]', 'split_updated_at' => time() - 30 * 86400]);
        foreach (['swf-served-a' => 200, 'swf-served-b' => 100] as $c4 => $sales) {
            self::arm(self::USER, ['landing_page_id' => $page, 'c4_id' => self::insert('INSERT INTO 202_tracking_c4 SET c4 = ' . self::str($c4))], 2000, $sales, 10.0, 0.2);
        }

        return $page;
    }

    public function testAfterTheApiCallTheRedirectGoesOnlyToTheWinner(): void
    {
        $seen = [];
        for ($i = 0; $i < 30; $i++) {
            $seen[$this->visit()] = true;
        }
        self::assertCount(2, $seen, 'both destinations take visitors while the test runs');

        [$status, $answer] = $this->api('POST', $this->path(), $this->shown());
        self::assertSame(200, $status, (string) json_encode($answer) . $this->log());
        self::assertSame(self::B, 'https://' . $answer['data']['winner'] . '/');
        for ($i = 0; $i < 30; $i++) {
            self::assertSame(self::B, $this->visit());
        }
    }

    public function testThePreviewAndTheRefusalsWriteNothing(): void
    {
        $shown = $this->shown();
        $before = self::weights($this->t['rule']);
        [$status, $answer] = $this->api('POST', $this->path() . '?dry_run=1', $shown);
        self::assertSame([200, true], [$status, $answer['data']['dry_run']]);

        [$status, $answer] = $this->api('POST', $this->path(), $shown, 'rotators:write');
        self::assertSame(403, $status);
        self::assertStringContainsString('reports:read', $answer['message']);

        self::q("UPDATE 202_rotator_rules_redirects SET weight = '49' WHERE id = " . $this->t['to'][self::A]);
        [$status, $answer] = $this->api('POST', $this->path(), $shown, 'rotators:write,reports:read');
        self::assertSame([409, 'split_changed'], [$status, $answer['details']['reason'] ?? $answer['reason'] ?? null], (string) json_encode($answer));
        self::assertSame([$this->t['to'][self::A] => '49'] + $before, self::weights($this->t['rule']));

        $this->role('Campaign viewer');
        [$status] = $this->api('POST', $this->path(), $this->shown());
        self::assertSame(403, $status, 'a role without setup');
    }

    /**
     * An edit that commits after the result was worked out and before the
     * write takes the lock: held open here until the request waits for it.
     *
     * @param list<string> $edits the first takes the row the write locks
     * @return array{int, array<string, mixed>} the request's answer
     */
    private function apiDuring(array $edits, string $path, array $body): array
    {
        $other = mysqli_connect((string) getenv('P202_TEST_DB_HOST'), (string) getenv('P202_TEST_DB_USER'), (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'), (int) getenv('P202_TEST_DB_PORT'));
        $other->begin_transaction();
        foreach ($edits as $sql) {
            self::assertNotFalse($other->query($sql));
        }
        $ch = curl_init(self::$base . '/api/v3' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POSTFIELDS => (string) json_encode($body),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . self::$keys['*'], 'Content-Type: application/json']]);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $ch);
        $waits = false;
        for ($i = 0; $i < 400 && !$waits; $i++) {
            curl_multi_exec($multi, $running);
            usleep(25000);
            foreach (self::$db->query('SHOW FULL PROCESSLIST') as $thread) {
                $waits = $waits || ($thread['db'] === getenv('P202_TEST_DB_NAME') && str_contains((string) $thread['Info'], 'FOR UPDATE'));
            }
        }
        self::assertTrue($waits, 'the write waits for the edit' . $this->log());
        $other->commit();
        $other->close();
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
        } while ($running > 0);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (array) json_decode((string) curl_multi_getcontent($ch), true)];
    }

    public function testAnEditWhileTheRequestRunsIsCaughtUnderTheLock(): void
    {
        [$status, $answer] = $this->apiDuring([
            'SELECT id FROM 202_rotators WHERE id = ' . $this->t['rotator'] . ' FOR UPDATE',
            "UPDATE 202_rotator_rules_redirects SET weight = '49' WHERE id = " . $this->t['to'][self::A],
        ], $this->path(), $this->shown());
        self::assertSame([409, 'split_changed'], [$status, $answer['details']['reason'] ?? $answer['reason'] ?? null], (string) json_encode($answer));
        self::assertSame([$this->t['to'][self::A] => '49', $this->t['to'][self::B] => '50'], self::weights($this->t['rule']));

        $page = $this->pageTest();
        $offer = $this->api('GET', "/landing-pages/$page/split-test")[1]['data']['send_to_winner'];
        self::assertTrue($offer['available']);
        $edited = '[{"name":"swf-served-a","weight":40},{"name":"swf-served-b","weight":60}]';
        [$status, $answer] = $this->apiDuring([
            "SELECT landing_page_id FROM 202_landing_pages WHERE landing_page_id = $page FOR UPDATE",
            'UPDATE 202_landing_page_split_tests SET split_variants = ' . self::str($edited) . " WHERE landing_page_id = $page",
        ], "/landing-pages/$page/split-test/winner", ['winner' => $offer['winner'], 'state' => $offer['state']]);
        self::assertSame([409, 'split_changed'], [$status, $answer['details']['reason'] ?? $answer['reason'] ?? null], (string) json_encode($answer));
        self::assertSame($edited, self::variants($page));
    }

    private static function variants(int $page): string
    {
        return (string) self::$db->query("SELECT split_variants FROM 202_landing_page_split_tests WHERE landing_page_id = $page")->fetch_row()[0];
    }

    public function testAProposalIsDecidedAgainWhenItIsApplied(): void
    {
        $shown = $this->shown();
        [$status, $first] = $this->api('POST', $this->path() . '?staged=1', $shown, 'rotators:stage,reports:read');
        self::assertContains($status, [200, 201, 202], (string) json_encode($first));
        [, $second] = $this->api('POST', $this->path() . '?staged=1', $shown);
        self::assertSame('50', self::weights($this->t['rule'])[$this->t['to'][self::A]], 'a proposal writes nothing');

        self::q("UPDATE 202_rotator_rules_redirects SET weight = '49' WHERE id = " . $this->t['to'][self::A]);
        [$status] = $this->api('POST', '/staged-changes/' . $first['data']['change_id'] . '/apply');
        self::assertSame(409, $status, 'the split it was proposed for is gone');
        self::assertSame('49', self::weights($this->t['rule'])[$this->t['to'][self::A]]);
        self::q("UPDATE 202_rotator_rules_redirects SET weight = '50' WHERE id = " . $this->t['to'][self::A]);
        [$status, $answer] = $this->api('POST', '/staged-changes/' . $second['data']['change_id'] . '/apply');
        self::assertSame(200, $status, (string) json_encode($answer) . $this->log());
        self::assertSame([$this->t['to'][self::A] => '0', $this->t['to'][self::B] => '100'], self::weights($this->t['rule']));
    }

    public function testTheRedirectorPageSendsEveryoneToTheWinner(): void
    {
        [$html] = $this->page('tracking202/setup/rotator.php', ['rotator_id' => (string) $this->t['rotator']]);
        foreach (['Split test: swf split', 'Send everyone to b.example', 'b.example earns the most profit per visitor so far',
            'The weights change: a.example from 50 to 0, b.example from 50 to 100.'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        $post = self::form($html, 'split-' . $this->t['rule'] . '-winner');
        self::assertSame((string) $this->t['to'][self::B], $post['winner']);
        $endpoint = 'tracking202/setup/split_test_winner.php';

        [, $flash] = $this->page($endpoint, [], ['token' => 'wrong'] + $post);
        self::assertSame('bad', $flash[0]);
        self::assertSame('50', self::weights($this->t['rule'])[$this->t['to'][self::A]], 'a form without the session\'s token does nothing');

        [, $flash] = $this->page($endpoint, [], ['state' => str_repeat('0', strlen($post['state']))] + $post);
        self::assertSame('warn', $flash[0]);
        self::assertStringContainsString('Nothing was changed', $flash[1]);
        self::assertSame('50', self::weights($this->t['rule'])[$this->t['to'][self::A]]);

        $this->role('Campaign viewer');
        $this->page($endpoint, [], $post);
        self::assertSame('50', self::weights($this->t['rule'])[$this->t['to'][self::A]], 'a role without setup does nothing');

        $this->role('Super user');
        [, $flash] = $this->page($endpoint, [], $post);
        self::assertSame('ok', $flash[0], (string) json_encode($flash));
        self::assertStringContainsString('The weights were: a.example 50, b.example 50.', $flash[1]);
        self::assertSame([$this->t['to'][self::A] => '0', $this->t['to'][self::B] => '100'], self::weights($this->t['rule']));

        [$html] = $this->page('tracking202/setup/rotator.php', ['rotator_id' => (string) $this->t['rotator']]);
        self::assertStringNotContainsString('Send everyone to b.example', $html);
        self::assertStringContainsString('Every visitor goes to b.example already.', $html);
    }

    public function testTheRedirectorPageSaysWhatARunningTestStillNeeds(): void
    {
        self::q('DELETE FROM 202_dataengine WHERE user_id = ' . self::USER . ' AND MOD(click_id, 7) <> 0');
        [$html] = $this->page('tracking202/setup/rotator.php', ['rotator_id' => (string) $this->t['rotator']]);
        self::assertMatchesRegularExpression('/About [0-9,]+ more visitors are needed/', $html);
        self::assertStringNotContainsString('Send everyone to', $html);

        [$html] = $this->page('tracking202/setup/rotator.php', ['rotator_id' => (string) $this->t['rotator'], 'split_from' => 'soon']);
        self::assertStringContainsString('That is not a day.', $html);
    }

    public function testOnlyTheFirstFewTestsAreReadWithThePage(): void
    {
        $rules = [];
        for ($i = 2; $i <= 5; $i++) {
            $rules[$i] = self::insert('INSERT INTO 202_rotator_rules SET rotator_id = ' . $this->t['rotator'] . ", rule_name = 'swf rule $i', status = 1, position = $i");
            foreach ([self::A, self::B] as $url) {
                self::row('202_rotator_rules_redirects', ['rule_id' => $rules[$i], 'redirect_url' => $url, 'weight' => '1', 'name' => $url]);
            }
        }
        $get = ['rotator_id' => (string) $this->t['rotator']];
        [$html] = $this->page('tracking202/setup/rotator.php', $get);
        self::assertSame(3, substr_count($html, 'Split test: '));
        self::assertStringNotContainsString('Split test: swf rule 5', $html);
        self::assertStringContainsString('split_rule=' . $rules[5], $html);
        [$html] = $this->page('tracking202/setup/rotator.php', $get + ['split_rule' => (string) $rules[5]]);
        self::assertStringContainsString('Split test: swf rule 5', $html);
    }

    public function testTheLandingPageSendsEveryoneToTheWinner(): void
    {
        $page = $this->pageTest();
        [$html] = $this->page('tracking202/setup/landing_pages.php', ['edit_landing_page_id' => (string) $page]);
        self::assertStringContainsString('swf-served-a earns the most profit per visitor so far', $html);
        self::assertStringContainsString('form="split-winner-form"', $html);
        // A form inside the edit form would be dropped by the browser.
        $edit = (int) strpos($html, 'id="landing_page_form"') ?: (int) strpos($html, '<form method="post"');
        self::assertGreaterThan((int) strpos($html, '</form>', $edit), (int) strpos($html, 'id="split-winner-form"'));

        [, $flash] = $this->page('tracking202/setup/split_test_winner.php', [], self::form($html, 'split-winner-form'));
        self::assertSame('ok', $flash[0] ?? null, (string) json_encode($flash));
        self::assertSame([['name' => 'swf-served-a', 'weight' => 100], ['name' => 'swf-served-b', 'weight' => 0]], json_decode(self::variants($page), true));
    }
}
