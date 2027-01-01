<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Support\AiConnect;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\DataSeeder;
use Tests\Support\ScratchDir;

/**
 * AgentRemovals through api/v3/index.php itself, served by `php -S` over the
 * scratch database, with the AI agent limits never turned on: what a
 * connected AI app and a request that names itself an agent are refused, what
 * each may still do, and what a script's key goes on doing.
 *
 * Skips without a scratch database or a 202-config.php for the served tree.
 *
 * @group integration
 */
final class AgentRemovalsServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 6197;
    private const CLICK = 619700001;

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';
    private static string $state = '';
    private static string $prepend = '';
    /** @var array<string, string> */
    private static array $keys = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $root = dirname(__DIR__, 3);
        if (!is_file($root . '/202-config.php')) {
            self::$db = null;

            return;
        }
        self::seed();
        self::$state = sys_get_temp_dir() . '/p202-removals-served-' . bin2hex(random_bytes(6));
        mkdir(self::$state, 0700);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        // `php -S` answers 501 to a method in lower case, which Apache hands
        // PHP as sent; the header stands in for that spelling.
        self::$prepend = (string) tempnam(sys_get_temp_dir(), 'p202method');
        file_put_contents(self::$prepend, '<?php if (isset($_SERVER[\'HTTP_X_P202_TEST_METHOD\'])) { $_SERVER[\'REQUEST_METHOD\'] = $_SERVER[\'HTTP_X_P202_TEST_METHOD\']; }');
        $env = getenv();
        $env['P202_SERVER_STATE_DIR'] = self::$state;
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-d', 'auto_prepend_file=' . self::$prepend, '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env
        );
        self::$base = "http://127.0.0.1:$port";
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $port);
            if ($socket !== false) {
                fclose($socket);
                break;
            }
            usleep(100000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        foreach ([self::$log, self::$prepend] as $file) {
            if ($file !== '') {
                @unlink($file);
            }
        }
        if (self::$state !== '') {
            ScratchDir::remove(self::$state);
        }
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    private static function cleanUp(): void
    {
        self::q('DELETE r FROM 202_rotator_rules_redirects r JOIN 202_rotator_rules u ON u.id = r.rule_id JOIN 202_rotators t ON t.id = u.rotator_id WHERE t.user_id = ' . self::USER);
        self::q('DELETE c FROM 202_rotator_rules_criteria c JOIN 202_rotators t ON t.id = c.rotator_id WHERE t.user_id = ' . self::USER);
        self::q('DELETE u FROM 202_rotator_rules u JOIN 202_rotators t ON t.id = u.rotator_id WHERE t.user_id = ' . self::USER);
        foreach (
            ['202_agent_guard', '202_agent_guard_log', '202_rotators', '202_review_plans', '202_customer_aliases', '202_customers',
            '202_companies', '202_offer_pools', '202_aff_campaigns', '202_aff_networks', '202_conversion_logs', '202_conversion_uploads', '202_clicks', '202_clicks_spy', '202_dataengine',
            '202_api_keys', '202_user_role', '202_users_pref', '202_ppc_networks', '202_users'] as $table
        ) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    private static function seed(): void
    {
        self::cleanUp();
        $seeder = new DataSeeder(self::requireScratch());
        $seeder->seedRoles();
        $seeder->seedPermissions();
        $seeder->seedRolePermissions();
        self::user(self::USER);
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::USER . ", user_account_currency = 'USD'");
        self::q('INSERT INTO 202_user_role (user_id, role_id) VALUES (' . self::USER . ', 1)');
        $full = (string) AiConnect::scopeFor('write');
        self::assertNotSame('', $full);
        // `every` is what a label alone decides: no connection is given it.
        foreach (
            ['ai' => ['AI: Claude', $full], 'every' => ['AI: Claude', '*'], 'plain' => ['cleanup script', '*'],
            'stager' => ['shell agent', 'read,stage']] as $name => [$label, $scope]
        ) {
            $key = bin2hex(random_bytes(32));
            self::q('INSERT INTO 202_api_keys (user_id, api_key, scope, label, created_at) VALUES (' . self::USER . ', '
                . self::str($key) . ', ' . self::str($scope) . ', ' . self::str($label) . ', ' . time() . ')');
            self::$keys[$name] = $key;
        }
    }

    /**
     * @param array<array-key, mixed>|null $body
     * @param list<string> $headers
     * @return array{0: int, 1: array<string, mixed>, 2: string}
     */
    private static function request(string $method, string $path, string $key, ?array $body = null, array $headers = []): array
    {
        $ch = curl_init(self::$base . '/api/v3' . $path);
        $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . self::$keys[$key], ...$headers];
        if ($method !== strtoupper($method)) {
            $headers[] = 'X-P202-Test-Method: ' . $method;
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_HTTPHEADER => $headers]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body === [] ? '{}' : (string) json_encode($body));
        }
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $decoded = json_decode($raw, true);

        return [$status, is_array($decoded) ? $decoded : [], $raw . "\nserver log:\n" . (string) @file_get_contents(self::$log)];
    }

    /** @param array{0: int, 1: array<string, mixed>, 2: string} $answer */
    private static function assertWaits(array $answer, bool $stageable, string $what): void
    {
        [$status, $body, $raw] = $answer;
        self::assertSame(
            [403, 'person_approval_required', $stageable],
            [$status, $body['code'] ?? null, $body['details']['stageable'] ?? null],
            $what . ': ' . $raw
        );
    }

    /**
     * @param array<array-key, mixed> $body
     * @param list<string> $headers
     */
    private static function made(string $path, array $body, string $idKey): int
    {
        [$status, $answer, $raw] = self::request('POST', $path, 'plain', $body);
        self::assertSame(201, $status, $raw);
        $id = (int) ($answer['data'][$idKey] ?? 0);
        self::assertGreaterThan(0, $id, $raw);

        return $id;
    }

    /**
     * Proposed by the AI key, which cannot apply it; still waiting after that,
     * and applied by the script's key.
     *
     * @param array<array-key, mixed>|null $body
     */
    private static function proposeAndApply(string $method, string $path, ?array $body, callable $stillThere): void
    {
        self::assertTrue($stillThere(), $path . ' names something that is there');
        self::assertWaits(self::request($method, $path, 'ai', $body), true, 'direct ' . $path);
        self::assertTrue($stillThere(), 'the refusal removed nothing');

        [$status, $answer, $raw] = self::request($method, $path . '?staged=1', 'ai', $body);
        self::assertSame(202, $status, $raw);
        $change = (string) ($answer['data']['change_id'] ?? '');
        self::assertNotSame('', $change, $raw);
        foreach (['ai' => [], 'every' => [], 'plain' => ['X-P202-Agent: mcp']] as $key => $headers) {
            self::assertWaits(self::request('POST', '/staged-changes/' . $change . '/apply', $key, [], $headers), true, 'apply by ' . $key);
        }
        self::assertTrue($stillThere(), 'an agent applied ' . $path);
        [, $kept] = self::request('GET', '/staged-changes/' . $change, 'plain');
        self::assertSame('staged', $kept['data']['status'] ?? null);

        [$status, , $raw] = self::request('POST', '/staged-changes/' . $change . '/apply', 'plain', []);
        self::assertSame(200, $status, $raw);
        self::assertFalse($stillThere(), 'the applied change removed it: ' . $path);
    }

    private static function tally(string $sql): int
    {
        return (int) self::requireScratch()->query($sql)->fetch_row()[0];
    }

    private static function sourceLives(int $id): bool
    {
        return self::tally("SELECT COUNT(*) FROM 202_ppc_networks WHERE ppc_network_id = $id AND ppc_network_deleted = 0") === 1;
    }

    public function testNoSpellingOfADirectDeleteRunsForAnAgent(): void
    {
        $id = self::made('/ppc-networks', ['ppc_network_name' => 'Kept source'], 'ppc_network_id');
        $path = '/ppc-networks/' . $id;
        foreach (
            [['DELETE', $path, []], ['delete', $path, []], ['DeLeTe', $path, []], ['DELETE', $path . '/', []],
            ['DELETE', $path . '?staged=0', []], ['DELETE', $path . '?dry_run=0', []], ['DELETE', $path . '?force=1', []],
            ['DELETE', $path, ['X-P202-Agent:;', 'X-P202-Agent: no']]] as [$method, $sent, $headers]
        ) {
            foreach (['ai', 'every'] as $key) {
                self::assertWaits(self::request($method, $sent, $key, null, $headers), true, "$method $sent by $key");
            }
        }
        foreach (['X-P202-Agent: mcp', 'x-p202-agent: 0', 'X-P202-Agent: false'] as $header) {
            self::assertWaits(self::request('DELETE', $path, 'plain', null, [$header]), true, $header);
        }
        self::assertTrue(self::sourceLives($id));

        // A POST that asks for a DELETE some other way is no DELETE.
        self::request('POST', $path, 'ai', [], ['X-HTTP-Method-Override: DELETE']);
        self::request('POST', $path . '?_method=DELETE', 'ai', []);
        self::assertTrue(self::sourceLives($id));

        [$status, $body, $raw] = self::request('DELETE', $path . '?dry_run=1', 'ai');
        self::assertSame(200, $status, 'a preview is not a removal: ' . $raw);
        self::assertTrue($body['data']['dry_run'] ?? null, $raw);

        [$status, , $raw] = self::request('DELETE', $path, 'plain');
        self::assertContains($status, [200, 204], 'a script\'s delete runs: ' . $raw);
        self::assertFalse(self::sourceLives($id));
    }

    public function testADeleteIsProposedByAnAgentAndAppliedByAPerson(): void
    {
        $id = self::made('/ppc-networks', ['ppc_network_name' => 'Proposed source'], 'ppc_network_id');
        self::proposeAndApply('DELETE', '/ppc-networks/' . $id, null, static fn (): bool => self::sourceLives($id));
    }

    public function testAnAgentStillWritesAndAppliesWhatRemovesNothing(): void
    {
        $id = self::made('/ppc-networks', ['ppc_network_name' => 'Renamed source'], 'ppc_network_id');
        [$status, , $raw] = self::request('PUT', '/ppc-networks/' . $id, 'ai', ['ppc_network_name' => 'Renamed once']);
        self::assertSame(200, $status, $raw);
        [$status, $body, $raw] = self::request('PUT', '/ppc-networks/' . $id . '?staged=1', 'ai', ['ppc_network_name' => 'Renamed twice']);
        self::assertSame(202, $status, $raw);
        [$status, , $raw] = self::request('POST', '/staged-changes/' . $body['data']['change_id'] . '/apply', 'ai', []);
        self::assertSame(200, $status, $raw);
        self::assertSame(1, self::tally("SELECT COUNT(*) FROM 202_ppc_networks WHERE ppc_network_id = $id AND ppc_network_name = 'Renamed twice'"));
        [, $body] = self::request('DELETE', '/ppc-networks/' . $id . '?staged=1', 'ai');
        [$status, , $raw] = self::request('POST', '/staged-changes/' . $body['data']['change_id'] . '/discard', 'ai', []);
        self::assertSame(200, $status, 'an agent may take its own proposal back: ' . $raw);
        self::assertTrue(self::sourceLives($id));
    }

    public function testARuleSetWaitsOnlyWhenItLeavesARuleOut(): void
    {
        $id = self::made('/rotators', ['name' => 'Agent rules', 'default_url' => 'https://offer.example/'], 'id');
        $rule = static fn (string $name, ?int $rule = null): array => ($rule === null ? [] : ['id' => $rule]) + [
            'rule_name' => $name,
            'criteria' => [['type' => 'country', 'statement' => 'is', 'value' => 'US']],
            'redirects' => [['redirect_url' => 'https://offer.example/' . rawurlencode($name)]],
        ];
        $rules = static fn (): int => self::tally("SELECT COUNT(*) FROM 202_rotator_rules WHERE rotator_id = $id");
        $path = '/rotators/' . $id . '/rules';
        [$status, $body, $raw] = self::request('PUT', $path, 'ai', ['rules' => [$rule('one'), $rule('two')]]);
        self::assertSame(200, $status, 'a set that removes nothing runs: ' . $raw);
        self::assertSame(2, $rules());
        $first = (int) self::requireScratch()->query("SELECT MIN(id) FROM 202_rotator_rules WHERE rotator_id = $id")->fetch_row()[0];

        $one = ['rules' => [$rule('one', $first)]];
        [$status, $body, $raw] = self::request('PUT', $path . '?dry_run=1', 'ai', $one);
        self::assertSame([200, 1], [$status, $body['data']['changes']['removed'] ?? null], $raw);
        self::proposeAndApply('PUT', $path, $one, static fn (): bool => $rules() === 2);
        self::assertSame(1, $rules());
        self::assertWaits(self::request('PUT', $path, 'ai', ['rules' => []]), true, 'an empty set');
        self::assertSame(1, $rules());

        // The proposal says what goes, and applying it takes nothing else.
        [$status, $body, $raw] = self::request('PUT', $path . '?staged=1', 'ai', ['rules' => []]);
        self::assertSame([202, [$first]], [$status, $body['data']['preview']['removes'] ?? null], $raw);
        self::assertSame(200, self::request('PUT', $path, 'plain', ['rules' => [$rule('one', $first), $rule('later')]])[0]);
        $apply = '/staged-changes/' . $body['data']['change_id'] . '/apply';
        $review = self::reviewOf((string) $body['data']['change_id'], 'It would also remove what was added since it was proposed. Propose it again.')['review'];
        self::assertSame(['rules', 2, 'removed'], [$review['also'][0]['what'], $review['also'][0]['count'], $review['also'][0]['effect']]);
        self::assertContains('one (#' . $first . ')', $review['also'][0]['names']);
        self::assertSame(200, self::request('GET', '/staged-changes/' . $body['data']['change_id'] . '/review', 'ai')[0], 'an agent may read what waits');
        [$status, $body, $raw] = self::request('POST', $apply, 'plain', []);
        self::assertSame(409, $status, $raw);
        self::assertStringContainsString('proposed before', (string) $body['message']);
        self::assertSame(2, $rules());
        // Without the rule that came later it is what was approved.
        self::assertSame(200, self::request('PUT', $path, 'plain', ['rules' => [$rule('one', $first)]])[0]);
        self::assertSame(200, self::request('POST', $apply, 'plain', [])[0]);
        self::assertSame(0, $rules());

        // A set that leaves nothing out is an agent's to apply; a bad one is
        // refused when it is proposed.
        [$status, $body, $raw] = self::request('PUT', $path . '?staged=1', 'ai', ['rules' => [$rule('three')]]);
        self::assertSame([202, []], [$status, $body['data']['preview']['removes'] ?? null], $raw);
        [$status, , $raw] = self::request('POST', '/staged-changes/' . $body['data']['change_id'] . '/apply', 'ai', []);
        self::assertSame(200, $status, $raw);
        self::assertSame(1, $rules());
        self::assertSame(422, self::request('PUT', $path . '?staged=1', 'ai', ['rules' => [['rule_name' => '']]])[0]);
    }

    public function testAnOfferPolicyWaitsOnlyWhenItLeavesSomethingOut(): void
    {
        $category = self::made('/aff-networks', ['aff_network_name' => 'Agent pools'], 'aff_network_id');
        $campaign = self::made('/campaigns', ['aff_campaign_name' => 'Agent offer', 'aff_network_id' => $category,
            'aff_campaign_url' => 'https://offer.example/', 'aff_campaign_payout' => 5], 'aff_campaign_id');
        $path = '/ltv/offer-pools';
        $send = static fn (string $key, int $revision, array $pools, array $offers, string $query = '', array $headers = []): array
            => self::request('PUT', $path . $query, $key, ['revision' => $revision, 'policy' => ['pools' => $pools, 'offers' => $offers]], $headers);
        $stored = static function () use ($path): array {
            $policy = self::request('GET', $path, 'plain')[1]['data']['policy'] ?? ['pools' => [], 'offers' => []];

            return [count($policy['pools']), count($policy['offers'])];
        };
        [$shop, $club, $offer] = [['id' => 'shop', 'name' => 'Shop'], ['id' => 'club', 'name' => 'Club'], ['campaign' => $campaign]];

        [$status, , $raw] = $send('every', 0, [$shop], []);
        self::assertSame(200, $status, 'the first save leaves nothing out: ' . $raw);
        [$status, , $raw] = $send('every', 1, [$shop, $club], [$offer]);
        self::assertSame(200, $status, 'so does one that adds: ' . $raw);
        foreach ([[[], []], [[$shop], [$offer]], [[$shop, $club], []]] as [$pools, $offers]) {
            self::assertWaits($send('every', 2, $pools, $offers), true, 'a policy that leaves something out');
            self::assertWaits($send('plain', 2, $pools, $offers, '', ['X-P202-Agent: mcp']), true, 'the same from p202 mcp');
        }
        self::assertSame([2, 1], $stored());

        [$status, $body, $raw] = $send('every', 2, [$shop], [], '?staged=1');
        self::assertSame(202, $status, $raw);
        self::assertSame(['pool club', 'offer rule for campaign ' . $campaign], $body['data']['preview']['removes'] ?? null, $raw);
        $apply = '/staged-changes/' . $body['data']['change_id'] . '/apply';
        self::assertWaits(self::request('POST', $apply, 'every', []), true, 'an agent applies it');
        self::assertSame([2, 1], $stored());
        $review = self::reviewOf((string) $body['data']['change_id'])['review'];
        self::assertSame([['what' => 'offer pools and rules', 'count' => 2, 'effect' => 'removed', 'names' => ['pool club', 'offer rule for campaign ' . $campaign]]], $review['also']);
        self::assertSame(409, $send('every', 1, [], [], '?staged=1')[0], 'a proposal from an older revision');
        self::assertSame(200, self::request('POST', $apply, 'plain', [])[0]);
        self::assertSame([1, 0], $stored());

        [, $body] = $send('every', 3, [], [], '?staged=1');
        self::assertSame(200, $send('plain', 3, [$shop, $club], [])[0], 'a script saves as before');
        self::assertSame(409, self::request('POST', '/staged-changes/' . $body['data']['change_id'] . '/apply', 'plain', [])[0], 'the policy changed since');
        [, $answer] = self::request('GET', '/staged-changes/' . $body['data']['change_id'] . '/review', 'plain');
        self::assertIsString($answer['data']['review']['refused'], 'the review says so too');
        self::assertSame([2, 0], $stored());
        self::assertSame(200, $send('plain', 4, [], [])[0]);
        self::assertSame([0, 0], $stored());
    }

    public function testMergesUndosAndReviewPlansCanBeProposed(): void
    {
        $customer = static function (string $ref): int {
            [$status, $body, $raw] = self::request('POST', '/ltv/customers', 'plain', ['customer_ref' => $ref]);
            self::assertSame(201, $status, $raw);

            return (int) ($body['data']['customer_id'] ?? $body['data']['customer']['customer_id'] ?? 0);
        };
        [$keep, $merged] = [$customer('agent-keep'), $customer('agent-merged')];
        $live = static fn (): bool => self::tally('SELECT COUNT(*) FROM 202_customers WHERE user_id = ' . self::USER . " AND customer_id = $merged AND merged_into_customer_id IS NULL") === 1;
        // The connection's own areas leave the customers out, so the label
        // alone is what holds this one.
        self::assertWaits(self::request('POST', "/ltv/customers/$keep/merge", 'every', ['source_customer_id' => $merged]), true, 'customer merge');
        $review = self::proposeAs('every', 'POST', "/ltv/customers/$keep/merge", ['source_customer_id' => $merged], $live)['reviewed'];
        self::assertSame(['agent-keep', 'agent-merged (#' . $merged . ')'], [$review['record_name'], $review['changes'][0]['new']]);
        self::assertStringContainsString('no way to split them again', (string) $review['note']);

        [$to, $from] = [self::made('/ltv/companies', ['name' => 'Agent keep'], 'company_id'), self::made('/ltv/companies', ['name' => 'Agent merged'], 'company_id')];
        $review = self::proposeAs(
            'every',
            'POST',
            "/ltv/companies/$to/merge",
            ['source_company_id' => $from],
            static fn (): bool => self::tally("SELECT COUNT(*) FROM 202_companies WHERE company_id = $from") === 1
        )['reviewed'];
        self::assertSame(['Agent keep', 'Agent merged (#' . $from . ')'], [$review['record_name'], $review['changes'][0]['new']]);
        [$status, $body, $raw] = self::request('POST', "/ltv/companies/$to/merge?staged=1", 'every', ['source_company_id' => $from]);
        self::assertSame(202, $status, $raw);
        self::reviewOf((string) $body['data']['change_id'], 'source_company_id: No such company in this account.');

        $plan = self::made('/reports/review-plans', ['name' => 'Weekly review', 'target_mode' => 'cpa', 'target' => 40,
            'checks' => [['check' => 'wasted_spend', 'cadence' => 'weekly']]], 'id');
        $review = self::proposeAs(
            'every',
            'DELETE',
            '/reports/review-plans/' . $plan,
            null,
            static fn (): bool => self::request('GET', '/reports/review-plans/' . $plan, 'plain')[0] === 200
        )['reviewed'];
        self::assertSame(['Delete', 'Weekly review'], [$review['action'], $review['record_name']]);

        foreach (['202_clicks', '202_clicks_spy'] as $table) {
            self::q("SET SESSION sql_mode=''");
            self::q("INSERT INTO $table SET click_id = " . self::CLICK . ', user_id = ' . self::USER . ', aff_campaign_id = 0, click_payout = 0, click_cpc = 0, click_lead = 0, click_time = ' . (time() - 3600));
            self::q(self::$strict);
        }
        \Prosper202\DataEngine\ClickRollupSql::rollUpClick(new Connection(self::requireScratch()), self::CLICK);
        [$status, $body, $raw] = self::request('POST', '/conversions/uploads', 'plain', ['csv' => "subid,payout\n" . self::CLICK . ",3.5\n"]);
        self::assertSame(200, $status, $raw);
        $batch = (int) $body['data']['batch_id'];
        $change = self::proposeAs(
            'every',
            'POST',
            "/conversions/uploads/$batch/undo",
            [],
            static fn (): bool => self::tally('SELECT COUNT(*) FROM 202_conversion_logs WHERE deleted = 0 AND click_id = ' . self::CLICK) === 1
        );
        self::assertSame(1, $change['preview']['would_remove'] ?? null, 'the proposal says what it would delete');
        self::assertArrayNotHasKey('rows', $change['preview']);
        self::assertSame(['conversions', 1, 'removed'], [$change['reviewed']['also'][0]['what'], $change['reviewed']['also'][0]['count'], $change['reviewed']['also'][0]['effect']]);
        self::assertStringContainsString('worth 3.5', (string) $change['reviewed']['note']);
        self::assertSame(404, self::request('POST', '/conversions/uploads/999999999/undo?staged=1', 'every', [])[0], 'a batch that is not there is refused at the proposal');
    }

    /**
     * @param array<array-key, mixed>|null $body
     * @return array<string, mixed> the change as it was staged
     */
    private static function proposeAs(string $key, string $method, string $path, ?array $body, callable $stillThere): array
    {
        self::assertTrue($stillThere(), $path);
        self::assertWaits(self::request($method, $path, $key, $body), true, 'direct ' . $path);
        [$status, $answer, $raw] = self::request($method, $path . '?staged=1', $key, $body);
        self::assertSame(202, $status, $raw);
        $change = (string) $answer['data']['change_id'];
        self::assertWaits(self::request('POST', '/staged-changes/' . $change . '/apply', $key, []), true, 'apply ' . $path);
        self::assertTrue($stillThere(), 'an agent ran ' . $path);
        // As the approval page does it: read what it would do, then approve that.
        $read = self::reviewOf($change);
        [$status, , $raw] = self::request('POST', '/staged-changes/' . $change . '/apply', 'plain', ['shown' => $read['shown']]);
        self::assertSame(200, $status, $raw);
        self::assertFalse($stillThere(), 'the applied change ran: ' . $path);

        return $answer['data'] + ['reviewed' => $read['review']];
    }

    /** @return array<string, mixed> what the approval page is told of a change, with nothing in the way of approving it */
    private static function reviewOf(string $change, ?string $refused = null): array
    {
        [$status, $body, $raw] = self::request('GET', '/staged-changes/' . $change . '/review', 'plain');
        self::assertSame([200, 'read'], [$status, $body['data']['review']['record_state'] ?? null], $raw);
        self::assertSame($refused, $body['data']['review']['refused'], $raw);

        return $body['data'];
    }

    public function testWhatCannotBeProposedIsRefusedAndSaysSo(): void
    {
        foreach (
            [
            ['POST', '/clicks/delete', ['subids' => [1]]],
            ['POST', '/conversions/subids/delete', ['subids' => '1']],
            ['POST', '/conversions/subids/reset', ['subids' => '1']],
            ['PUT', '/system/retention', ['days' => 30]],
            ['POST', '/system/retention/delete-before', ['before' => '2020-01-01']],
            ['POST', '/sync/jobs', ['prune' => true]],
            ['DELETE', '/ltv/customers/1', null],
            ['POST', '/privacy/delete', ['subids' => '1']],
            ['PUT', '/audit/settings', ['retention_days' => 365]],
            ['POST', '/privacy/requests/dismiss', ['request' => 1]],
            ['DELETE', '/system/edge/key', null],
            ['DELETE', '/extensions/example-none', null],
            // Its path is the key, which a proposal would keep.
            ['DELETE', '/users/1/api-keys/' . str_repeat('a', 64), null],
            ['DELETE', '/users/1', null],
            ] as [$method, $path, $body]
        ) {
            $answer = self::request($method, $path, 'every', $body);
            self::assertWaits($answer, $stageable = in_array($path, ['/users/1', '/extensions/example-none'], true), $method . ' ' . $path);
            if (!$stageable) {
                self::assertStringNotContainsString('staged=1', (string) $answer[1]['message']);
            }
        }
    }

    public function testAKeyLimitedToReadAndStageRemovesNothing(): void
    {
        $id = self::made('/ppc-networks', ['ppc_network_name' => 'Shell source'], 'ppc_network_id');
        self::assertSame(403, self::request('DELETE', '/ppc-networks/' . $id, 'stager')[0]);
        [$status, $body, $raw] = self::request('DELETE', '/ppc-networks/' . $id . '?staged=1', 'stager');
        self::assertSame(202, $status, $raw);
        self::assertSame(403, self::request('POST', '/staged-changes/' . $body['data']['change_id'] . '/apply', 'stager', [])[0]);
        self::assertTrue(self::sourceLives($id));

        $made = static fn (string $name): int => self::made('/ltv/companies', ['name' => $name], 'company_id');
        [$to, $from] = [$made('Shell keep'), $made('Shell merged')];
        $merge = ['source_company_id' => $from];
        self::assertSame(403, self::request('POST', "/ltv/companies/$to/merge", 'stager', $merge)[0]);
        [$status, , $raw] = self::request('POST', "/ltv/companies/$to/merge?staged=1", 'stager', $merge);
        self::assertSame(202, $status, $raw);
        self::assertSame(403, self::request('DELETE', "/ltv/companies/$from?staged=0", 'stager')[0]);
        self::assertSame(2, self::tally("SELECT COUNT(*) FROM 202_companies WHERE company_id IN ($to, $from)"));
    }
}
