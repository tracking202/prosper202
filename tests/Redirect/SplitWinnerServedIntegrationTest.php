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
    private const ADMIN = 5742;
    private const TRACKER = 5741;
    private const PUBLIC = 605741;
    private const A = 'https://a.example/';
    private const B = 'https://b.example/';

    /** A page asks Tracking202 for the newest version as it is drawn: nothing leaves this machine from here. */
    private const NO_OUTSIDE = ['HTTPS_PROXY' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9'];
    /** The browsing session's token. */
    private const TOKEN = 'swf-token';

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
        mkdir(self::$dir . '/served', 0700);
        self::$log = self::$dir . '/server.log';
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-d', 'session.save_path=' . self::$dir . '/served', '-S', "127.0.0.1:$port", '-t', $root],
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
        foreach (['202_api_keys', '202_user_role', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::ADMIN);
        }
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

    /**
     * @param list<string> $headers
     * @return array{int, array<string, mixed>}
     */
    private function api(string $method, string $path, ?array $body = null, string $scope = '*', array $headers = []): array
    {
        $ch = curl_init(self::$base . '/api/v3' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . self::$keys[$scope], 'Content-Type: application/json', ...$headers]]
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
            if (preg_match('/p202_split_winner_flash\|(a:[23]:\{.*?\})/s', (string) file_get_contents($file), $m) === 1) {
                $session = (array) unserialize($m[1], ['allowed_classes' => false]);
            }
        }
        ScratchDir::remove(self::$dir . '/sessions');
        mkdir(self::$dir . '/sessions', 0700);

        return [$out, $session];
    }

    /** @return string what the Redirector page puts in the rule's panel once it has drawn */
    private function panel(string $html, ?int $rule = null): string
    {
        $rule ??= $this->t['rule'];
        self::assertSame(1, preg_match('/data-p202-split-results="[^"?]*?(tracking202\/ajax\/split_test\.php)\?([^"]*rule_id=' . $rule . '(?:&amp;[^"]*)?)" data-p202-split-token="([^"]*)"/', $html, $m), $html);
        parse_str(html_entity_decode($m[2]), $get);

        $post = ['token' => $m[3]];

        // In the session that drew the page: browse()'s, or the page runner's own.
        return $m[3] === self::TOKEN
            ? $this->browse(substr($m[1], strlen('tracking202/')) . '?' . http_build_query($get), $post)[2]
            : $this->page($m[1], array_map(strval(...), $get), $post)[0];
    }

    /**
     * A signed-in browser at the served pages, one session kept between its requests.
     *
     * @param array<string, string> $post
     * @return array{int, string, string} status, where it is sent on to, body
     */
    private function browse(string $page, array $post = []): array
    {
        $id = 'swfserved' . self::USER;
        $file = self::$dir . '/served/sess_' . $id;
        if (!is_file($file)) {
            $held = ['user_id' => self::USER, 'user_own_id' => self::USER, 'user_name' => 'swf', 'user_timezone' => 'UTC', 'session_time' => time(),
                'session_fingerprint' => hash_hmac('sha256', 'session_fingerprint|swf', $id), 'valid_key' => true, 'token' => self::TOKEN];
            $out = '';
            foreach ($held as $key => $value) {
                $out .= $key . '|' . serialize($value);
            }
            file_put_contents($file, $out);
        }
        $ch = curl_init(self::$base . '/tracking202/' . $page);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'swf', CURLOPT_COOKIE => session_name() . '=' . $id]
            + ($post === [] ? [] : [CURLOPT_POSTFIELDS => http_build_query($post)]));
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL), $body];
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

    /** Whoever approves it reads what it would do, and nobody records one that would be refused. */
    public function testAProposalShowsWhoGetsEveryoneAndTheWeights(): void
    {
        [$status, $answer] = $this->api('POST', $this->path() . '?staged=1', $this->shown(), 'rotators:stage,reports:read');
        self::assertSame(202, $status, (string) json_encode($answer));
        [, $read] = $this->api('GET', '/staged-changes/' . $answer['data']['change_id']);
        foreach ([$answer, $read] as $seen) {
            $preview = $seen['data']['preview'];
            self::assertSame([true, 'b.example', $this->t['to'][self::B]], [$preview['dry_run'], $preview['winner'], $preview['winner_id']]);
            self::assertSame([['a.example', 50, 0], ['b.example', 50, 100]],
                array_map(static fn (array $w): array => [$w['name'], $w['from'], $w['to']], $preview['weights']));
        }
        $review = $this->api('GET', '/staged-changes/' . $answer['data']['change_id'] . '/review')[1]['data']['review'];
        self::assertSame(['Send everyone to the winner of', 'split test', 'swf redirector › swf split'], [$review['action'], $review['noun'], $review['record_name']]);
        self::assertStringContainsString('would go to b.example', (string) $review['note']);
        self::assertSame([['Weights', 'a.example 50, b.example 50', 'a.example 0, b.example 100']],
            array_map(static fn (array $row): array => [$row['label'], $row['old'], $row['new']], $review['changes']));

        $page = $this->pageTest();
        $offer = $this->api('GET', "/landing-pages/$page/split-test")[1]['data']['send_to_winner'];
        [$status, $answer] = $this->api('POST', "/landing-pages/$page/split-test/winner?staged=1", ['winner' => $offer['winner'], 'state' => $offer['state']]);
        self::assertSame(202, $status, (string) json_encode($answer));
        self::assertSame([['name' => 'swf-served-a', 'from' => 50, 'to' => 100], ['name' => 'swf-served-b', 'from' => 50, 'to' => 0]], $answer['data']['preview']['weights']);

        $recorded = count($this->api('GET', '/staged-changes')[1]['data']);
        [$status, $answer] = $this->api('POST', $this->path() . '?staged=1', $this->shown(), 'rotators:write');
        self::assertSame(403, $status);
        self::assertStringContainsString('reports:read', $answer['message']);
        [$status, $answer] = $this->api('POST', $this->path() . '?staged=1', ['winner' => $this->t['to'][self::A], 'state' => $this->shown()['state']]);
        self::assertSame([409, 'other_winner'], [$status, $answer['details']['reason']]);
        self::assertCount($recorded, $this->api('GET', '/staged-changes')[1]['data']);
    }

    /** The proposer's role sees no figures, and the admin who applies it is told what the versions earned. */
    public function testARefusedProposalKeepsWhatItsProposerMayRead(): void
    {
        $this->admin();
        $role = self::insert("INSERT INTO 202_roles SET role_name = 'swf setup only'");
        self::q("INSERT INTO 202_role_permission (role_id, permission_id) SELECT $role, permission_id FROM 202_permissions WHERE permission_description = 'access_to_setup_section'");
        self::assertSame(1, self::$db->affected_rows);
        try {
            $this->role('swf setup only');
            [$status, $answer] = $this->api('POST', $this->path() . '?staged=1', $this->shown());
            self::assertSame(202, $status, (string) json_encode($answer) . $this->log());
            $change = '/staged-changes/' . $answer['data']['change_id'];

            // a.example's sales turn out to be worth more.
            self::q('UPDATE 202_conversion_logs SET click_payout = 40 WHERE user_id = ' . self::USER . ' AND click_id <= 574002000');
            self::q('UPDATE 202_dataengine SET income = 40 WHERE income > 0 AND user_id = ' . self::USER . ' AND click_id <= 574002000');
            [$status, $answer] = $this->api('POST', $change . '/apply', [], 'admin');
            self::assertSame([409, 'earnings'], [$status, $answer['details']['reason'] ?? null], (string) json_encode($answer) . $this->log());
            self::assertStringContainsString('a.example has the better profit per visitor', $answer['message'], 'the applier\'s role sees figures');

            $read = $this->api('GET', $change)[1]['data'];
            self::assertSame('staged', $read['status']);
            self::assertStringContainsString('your role does not see that', $read['last_error']);
            self::assertStringNotContainsString('a.example', (string) json_encode($read['last_error']));
            self::assertSame(['50', '50'], array_values(self::weights($this->t['rule'])));
        } finally {
            self::q("DELETE FROM 202_user_role WHERE role_id = $role");
            self::q("DELETE FROM 202_role_permission WHERE role_id = $role");
            self::q("DELETE FROM 202_roles WHERE role_id = $role");
        }
    }

    /** An administrator with a key of its own. */
    private function admin(): void
    {
        self::user(self::ADMIN);
        self::q('INSERT INTO 202_user_role (user_id, role_id) SELECT ' . self::ADMIN . ", role_id FROM 202_roles WHERE role_name = 'Super user'");
        self::$keys['admin'] = bin2hex(random_bytes(32));
        self::row('202_api_keys', ['user_id' => self::ADMIN, 'api_key' => self::$keys['admin'], 'created_at' => time(), 'scope' => '*']);
    }

    public function testTheRedirectorPageSendsEveryoneToTheWinner(): void
    {
        [$html] = $this->page('tracking202/setup/rotator.php', ['rotator_id' => (string) $this->t['rotator']]);
        self::assertStringContainsString('Split test: swf split', $html);
        self::assertStringNotContainsString('Send everyone to', $html, 'the page does not wait for the results');
        $html = $this->panel($html);
        foreach (['Send everyone to b.example', 'b.example earns the most profit per visitor so far',
            'The weights change: a.example from 50 to 0, b.example from 50 to 100.', 'the results so far do not come back with them',
            'since its weights, destinations or criteria last changed, ' . gmdate('M j, Y', time() - 30 * 86400)] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringContainsString(' data-p202-once ', $html);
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

        $html = $this->panel($this->page('tracking202/setup/rotator.php', ['rotator_id' => (string) $this->t['rotator']])[0]);
        self::assertStringNotContainsString('Send everyone to b.example', $html);
        self::assertStringContainsString('Every visitor goes to b.example already.', $html);
    }

    public function testTheRedirectorPageSaysWhatARunningTestStillNeeds(): void
    {
        self::q('DELETE FROM 202_dataengine WHERE user_id = ' . self::USER . ' AND MOD(click_id, 7) <> 0');
        $html = $this->panel($this->page('tracking202/setup/rotator.php', ['rotator_id' => (string) $this->t['rotator']])[0]);
        self::assertMatchesRegularExpression('/About [0-9,]+ more visitors are needed/', $html);
        self::assertStringNotContainsString('Send everyone to', $html);

        [$html] = $this->page('tracking202/setup/rotator.php', ['rotator_id' => (string) $this->t['rotator'], 'split_from' => 'soon']);
        self::assertStringContainsString('That is not a day.', $html);
    }

    /** A second click on the button, or the form sent again from the browser's history. */
    public function testTheFormSentTwiceKeepsTheMessageWithTheOldWeights(): void
    {
        [$status, , $html] = $this->browse("setup/rotator.php?rotator_id={$this->t['rotator']}");
        self::assertSame(200, $status, $this->log());
        $post = self::form($this->panel($html), 'split-' . $this->t['rule'] . '-winner');
        $post['token'] = self::TOKEN;
        foreach ([1, 2] as $time) {
            [$status, $to] = $this->browse('setup/split_test_winner.php', $post);
            self::assertSame([303, true], [$status, str_contains($to, 'rotator.php?rotator_id=' . $this->t['rotator'])], "time $time" . $this->log());
        }
        [, , $html] = $this->browse("setup/rotator.php?rotator_id={$this->t['rotator']}");
        self::assertStringContainsString('The weights were: a.example 50, b.example 50.', $html);
        self::assertStringNotContainsString('Nothing was changed', $html);

        // Shown once; sent a third time, it says what is so.
        $this->browse('setup/split_test_winner.php', $post);
        [, , $html] = $this->browse("setup/rotator.php?rotator_id={$this->t['rotator']}");
        self::assertStringContainsString('goes to b.example already, so nothing needed changing. The weights are: a.example 0, b.example 100.', $html);
    }

    public function testARuleWithNoTimeSaysSoBesideItsResultsAndTheChosenDaySurvivesTheForm(): void
    {
        self::q("UPDATE 202_rotator_rules SET split_set_at = NULL WHERE id = {$this->t['rule']}");
        $get = ['rotator_id' => (string) $this->t['rotator']];
        $html = $this->panel($this->page('tracking202/setup/rotator.php', $get)[0]);
        self::assertSame(1, substr_count($html, 'may mix visitors that were split another way'));
        self::assertStringNotContainsString('Send everyone to', $html);

        $day = gmdate('Y-m-d', time() - 20 * 86400);
        $html = $this->panel($this->page('tracking202/setup/rotator.php', $get + ['split_from' => $day])[0]);
        self::assertStringNotContainsString('may mix visitors', $html);
        self::assertStringContainsString("since $day", $html);
        $post = ['token' => self::TOKEN] + self::form($html, 'split-' . $this->t['rule'] . '-winner');
        self::assertSame($day, $post['time_from']);
        foreach ([['state' => str_repeat('0', strlen($post['state']))] + $post, $post] as $sent) {
            [, $to] = $this->browse('setup/split_test_winner.php', $sent);
            self::assertStringContainsString("&split_from=$day", $to);
        }
        self::assertSame('100', self::weights($this->t['rule'])[$this->t['to'][self::B]]);
        [, $to] = $this->browse('setup/split_test_winner.php', ['time_from' => '2026-02-31'] + $post);
        self::assertStringNotContainsString('split_from', $to);
    }

    public function testThePanelsRequestAnswersItsFailureInTheStatus(): void
    {
        $ask = fn (array $get, string $token = self::TOKEN): array => $this->browse('ajax/split_test.php?' . http_build_query($get), ['token' => $token]);
        $rule = ['rotator_id' => $this->t['rotator'], 'rule_id' => $this->t['rule']];
        [$status, , $body] = $ask($rule);
        self::assertSame(200, $status, $this->log());
        self::assertStringContainsString('Send everyone to b.example', $body);
        self::assertSame([403, '', 'This page is out of date. Reload it.'], $ask($rule, 'other-token'));
        self::assertSame(422, $ask($rule + ['split_from' => 'soon'])[0]);
        self::assertSame(422, $ask($rule + ['split_from' => ['2026-09-01']])[0]);
        self::assertSame(404, $ask(['rule_id' => 999999991] + $rule)[0]);
        self::assertSame(404, $ask(['rule_id' => '12abc'] + $rule)[0]);

        self::q("UPDATE 202_rotators SET user_id = user_id + 1 WHERE id = {$this->t['rotator']}");
        try {
            self::assertSame(404, $ask($rule)[0], 'another account\'s');
        } finally {
            self::q("UPDATE 202_rotators SET user_id = user_id - 1 WHERE id = {$this->t['rotator']}");
        }

        self::q('RENAME TABLE 202_dataengine TO swf_dataengine_away');
        try {
            [$status, , $body] = $ask($rule);
            self::assertSame([500, 'This rule\'s results could not be read just now.'], [$status, $body]);
            self::assertSame(200, $this->browse("setup/rotator.php?rotator_id={$this->t['rotator']}")[0], 'the page does not need them');
        } finally {
            self::q('RENAME TABLE swf_dataengine_away TO 202_dataengine');
        }

        $this->role('Campaign viewer');
        [$status, , $body] = $ask($rule);
        self::assertSame(403, $status);
        self::assertStringNotContainsString('b.example', $body);
    }

    /** The split's results carry no money for a role that may not see it, and say so. */
    public function testARoleWithoutCampaignFiguresReadsNotShown(): void
    {
        $setup = self::insert("INSERT INTO 202_roles SET role_name = 'swf setup only'");
        try {
            self::q("INSERT INTO 202_role_permission (role_id, permission_id) SELECT $setup, permission_id FROM 202_permissions WHERE permission_description = 'access_to_setup_section'");
            $this->role('swf setup only');
            // A earns more a visitor than the version that converts best.
            self::q('UPDATE 202_dataengine SET income = income * 9, payout = payout * 9 WHERE user_id = ' . self::USER . ' AND rule_redirect_id = ' . $this->t['to'][self::A]);
            $html = $this->panel($this->page('tracking202/setup/rotator.php', ['rotator_id' => (string) $this->t['rotator']])[0]);
            self::assertStringContainsString('>not shown<', $html);
            self::assertStringNotContainsString('>not known<', $html);
            self::assertStringNotContainsString('a.example has', $html);
            self::assertStringNotContainsString('Send everyone to', $html);
        } finally {
            self::q('DELETE FROM 202_user_role WHERE role_id = ' . $setup);
            self::q('DELETE FROM 202_role_permission WHERE role_id = ' . $setup);
            self::q('DELETE FROM 202_roles WHERE role_id = ' . $setup);
        }
    }

    /**
     * A click whose destination was chosen by the split before a save is not
     * counted as the new split's, however long its own writes then take: held
     * here at its first write until the split has been saved.
     */
    public function testAClickSentByTheOldSplitIsNotCountedForTheNewOne(): void
    {
        $other = mysqli_connect((string) getenv('P202_TEST_DB_HOST'), (string) getenv('P202_TEST_DB_USER'), (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'), (int) getenv('P202_TEST_DB_PORT'));
        self::assertTrue($other->query('LOCK TABLES 202_last_ips WRITE'));
        $ch = curl_init(self::$base . '/tracking202/redirect/rtr.php?t202id=' . self::PUBLIC);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 40,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0 Safari/537.36',
            CURLOPT_HTTPHEADER => ['X-Forwarded-For: 198.51.100.251']]);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $ch);
        $waits = false;
        for ($i = 0; $i < 400 && !$waits; $i++) {
            curl_multi_exec($multi, $running);
            usleep(25000);
            foreach (self::$db->query('SHOW FULL PROCESSLIST') as $thread) {
                $waits = $waits || ($thread['db'] === getenv('P202_TEST_DB_NAME') && str_contains((string) $thread['Info'], '202_last_ips'));
            }
        }
        self::assertTrue($waits, 'the click waits at its first write' . $this->log());
        usleep(1_200_000);
        (new \Api\V3\Controllers\RotatorsController(self::$db, self::USER))->updateRule($this->t['rotator'], $this->t['rule'], ['redirects' => [
            ['id' => $this->t['to'][self::A], 'redirect_url' => 'https://new.example/', 'weight' => 50],
            ['id' => $this->t['to'][self::B], 'redirect_url' => 'https://newer.example/', 'weight' => 50],
        ]]);
        usleep(1_200_000);
        $other->query('UNLOCK TABLES');
        $other->close();
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
        } while ($running > 0);
        self::assertMatchesRegularExpression('~^Location:\s*https://[ab]\.example/~mi', (string) curl_multi_getcontent($ch), 'sent by the split before' . $this->log());

        $setAt = (int) self::$db->query("SELECT split_set_at FROM 202_rotator_rules WHERE id = {$this->t['rule']}")->fetch_row()[0];
        $clicked = self::$db->query('SELECT click_time FROM 202_clicks WHERE user_id = ' . self::USER)->fetch_all(MYSQLI_ASSOC);
        self::assertCount(1, $clicked);
        self::assertGreaterThanOrEqual((int) $clicked[0]['click_time'], $setAt, 'and it happened before that split ended');
    }

    /** @return array<string, array{'campaign'|'page', string}> */
    public static function addressWriters(): array
    {
        $writers = [];
        foreach (['PUT', 'bulk-upsert', 'a proposal applied', 'the Setup page'] as $by) {
            $writers["a campaign, $by"] = ['campaign', $by];
            $writers["a landing page, $by"] = ['page', $by];
        }

        return $writers + ['an advanced page, the WordPress plugin' => ['page', 'alp'], 'a simple page, the WordPress plugin' => ['page', 'slp']];
    }

    /**
     * The winning destination is a campaign or landing page of the account,
     * whose own URL is then edited: by every way there is, its next visitor
     * goes to the new address and the rule's results start again. The same
     * values sent again leave them, and so does a proposal nobody applied.
     *
     * @dataProvider addressWriters
     */
    public function testAnEditedCampaignOrLandingPageUrlRestartsTheRule(string $kind, string $by): void
    {
        $category = self::insert('INSERT INTO 202_aff_networks SET user_id = ' . self::USER . ", aff_network_name = 'swf', aff_network_time = 0");
        $campaign = self::insert('INSERT INTO 202_aff_campaigns SET user_id = ' . self::USER . ", aff_campaign_id_public = 95741, aff_network_id = $category, aff_campaign_name = 'swf c',"
            . " aff_campaign_url = 'https://first.example/', aff_campaign_payout = 1, aff_campaign_foreign_payout = 0, aff_campaign_time = 0");
        $page = self::insert('INSERT INTO 202_landing_pages SET user_id = ' . self::USER . ", landing_page_id_public = 85741, aff_campaign_id = 0, landing_page_nickname = '[WP] swf',"
            . " landing_page_url = 'https://first.example/', landing_page_time = 0, landing_page_type = 1");
        $id = $kind === 'campaign' ? $campaign : $page;
        $on = $kind === 'campaign' ? 'redirect_campaign' : 'redirect_lp';
        $rule = $this->t['rule'];
        self::q("UPDATE 202_rotator_rules_redirects SET redirect_url = NULL, $on = $id WHERE id = {$this->t['to'][self::B]}");
        self::q("UPDATE 202_rotator_rules_redirects SET weight = '50' WHERE rule_id = $rule");
        // Another account's rule that names the same record.
        self::q('DELETE FROM 202_rotators WHERE user_id = ' . (self::USER + 1));
        $theirs = self::splitRule(self::USER + 1, ['https://theirs.example/' => 50]);
        self::q("UPDATE 202_rotator_rules_redirects SET redirect_url = NULL, $on = $id WHERE rule_id = {$theirs['rule']}");
        $setAt = static fn (int $rule): int => (int) self::$db->query("SELECT split_set_at FROM 202_rotator_rules WHERE id = $rule")->fetch_row()[0];
        [$before, $theirsBefore] = [$setAt($rule), $setAt($theirs['rule'])];
        try {
            self::assertTrue($this->results()['send_to_winner']['available'], (string) json_encode($this->results()['send_to_winner']));

            $this->writeAddress($kind, $by, $id, $category, 'https://first.example/', $setAt, $rule);
            self::assertSame($before, $setAt($rule), 'the same values again');
            self::assertTrue($this->results()['send_to_winner']['available']);

            $this->writeAddress($kind, $by, $id, $category, 'https://second.example/', $setAt, $rule);
            self::assertEqualsWithDelta(time(), $setAt($rule), 30, 'another URL' . $this->log());
            self::assertSame($theirsBefore, $setAt($theirs['rule']), "another account's rule");
            $now = $this->results();
            self::assertSame([[0, 0], $setAt($rule) + 1, false, 'not_comparable'], [array_column($now['versions'], 'visitors'), $now['counted_from'],
                $now['send_to_winner']['available'], $now['send_to_winner']['reason_code']]);
            $seen = [];
            for ($i = 0; $i < 60 && count($seen) < 2; $i++) {
                $seen[$this->visit()] = true;
            }
            ksort($seen);
            self::assertSame([self::A, 'https://second.example/'], array_keys($seen));
        } finally {
            self::removeSplitTests(self::USER + 1);
            self::q('DELETE FROM 202_aff_networks WHERE user_id = ' . self::USER);
        }
    }

    /** @return array<string, mixed> the rule's split test as GET answers it */
    private function results(): array
    {
        [$status, $answer] = $this->api('GET', "/rotators/{$this->t['rotator']}/rules/{$this->t['rule']}/split-test");
        self::assertSame(200, $status, (string) json_encode($answer) . $this->log());

        return $answer['data'];
    }

    /** @param callable(int): int $setAt */
    private function writeAddress(string $kind, string $by, int $id, int $category, string $url, callable $setAt, int $rule): void
    {
        [$path, $body, $key] = $kind === 'campaign'
            ? ['/campaigns', ['aff_campaign_url' => $url, 'aff_campaign_name' => 'swf c', 'aff_campaign_payout' => 1, 'aff_network_id' => $category], 'aff_campaign_id']
            : ['/landing-pages', ['landing_page_url' => $url, 'landing_page_nickname' => '[WP] swf'], 'landing_page_id'];
        if ($by === 'the Setup page') {
            [$html] = $kind === 'campaign'
                ? $this->page('tracking202/setup/aff_campaigns.php', ['edit_aff_campaign_id' => (string) $id], array_map(strval(...), $body)
                    + ['token' => 'SESSION', 'aff_campaign_id' => (string) $id, 'aff_campaign_url_2' => '', 'aff_campaign_rotate' => '0', 'aff_campaign_cloaking' => '0'])
                : $this->page('tracking202/setup/landing_pages.php', ['edit_landing_page_id' => (string) $id], $body
                    + ['token' => 'SESSION', 'landing_page_id' => (string) $id, 'landing_page_type' => '1']);
            self::assertStringNotContainsString('class="error"', $html);
        } elseif (in_array($by, ['alp', 'slp'], true)) {
            $ch = curl_init(self::$base . '/api/v1/reports/index.php?' . http_build_query(['apikey' => self::$keys['*'], 'type' => 'wp_update_lp', 'page_type' => $by,
                'page_title' => 'swf', 'page_url' => $url, 'lp_pid' => 85741, 'slp_page_campaign' => 95741]));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
            self::assertSame(['error' => '0'], json_decode((string) curl_exec($ch), true), $this->log());
        } elseif ($by === 'a proposal applied') {
            $was = $setAt($rule);
            [$status, $proposed] = $this->api('PUT', "$path/$id?staged=1", $body);
            self::assertContains($status, [200, 201, 202], (string) json_encode($proposed));
            // These routes preview nothing, so a dry run is refused.
            self::assertSame(422, $this->api('PUT', "$path/$id?dry_run=1", $body)[0]);
            self::assertSame($was, $setAt($rule), 'a dry run and a proposal write nothing');
            [$status, $answer] = $this->api('POST', '/staged-changes/' . $proposed['data']['change_id'] . '/apply');
            self::assertSame(200, $status, (string) json_encode($answer) . $this->log());
        } elseif ($by === 'PUT') {
            [$status, $answer] = $this->api('PUT', "$path/$id", $body);
            self::assertSame(200, $status, (string) json_encode($answer) . $this->log());
        } else {
            [$status, $answer] = $this->api('POST', "$path/bulk-upsert", ['rows' => [[$key => $id] + $body]], '*', ['Idempotency-Key: ' . bin2hex(random_bytes(8))]);
            self::assertSame([200, 'updated'], [$status, $answer['data'][0]['status'] ?? null], (string) json_encode($answer) . $this->log());
        }
    }

    public function testReadingALandingPagesResultNeedsReportsReadToo(): void
    {
        $page = $this->pageTest();
        $offer = $this->api('GET', "/landing-pages/$page/split-test")[1]['data']['send_to_winner'];
        self::$keys['landing-pages:write'] = bin2hex(random_bytes(32));
        self::row('202_api_keys', ['user_id' => self::USER, 'api_key' => self::$keys['landing-pages:write'], 'created_at' => time(), 'scope' => 'landing-pages:write']);
        [$status, $answer] = $this->api('POST', "/landing-pages/$page/split-test/winner", ['winner' => $offer['winner'], 'state' => $offer['state']], 'landing-pages:write');
        self::assertSame(403, $status);
        self::assertStringContainsString('reports:read', $answer['message']);
        self::assertStringContainsString('"weight":50', self::variants($page));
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
