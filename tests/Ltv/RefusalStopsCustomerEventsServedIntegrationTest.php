<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\MysqlPersonalizationRepository;

/**
 * A known customer who refuses is recorded nothing more: landing.php's script
 * drops the token an earlier visit left and sends no event with it
 * (customer-events-harness.js runs the script as served), and p13n_event.php
 * and p13n.php answer a request that carries a refusal with nothing, whichever
 * script sent it. Served by `php -S` over the integration job's 202-config.php.
 *
 * @group integration
 */
final class RefusalStopsCustomerEventsServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const TRACKED = 7751;
    private const HELD_BACK = 7752;
    private const PUBLIC = 100000;
    private const CLICK = 7751001;
    private const REFUSED_CLICK = 7751002;
    private const EVENTS = ['pricing_viewed', 'scroll_depth', 'scroll_depth', 'scroll_depth', 'scroll_depth', 'video_viewed',
        'time_on_page'];

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';
    private static int $customer = 0;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::$db = null;

            return;
        }
        self::seed();

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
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
        if (self::$log !== '') {
            @unlink(self::$log);
        }
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    private static function cleanUp(): void
    {
        $users = self::TRACKED . ', ' . self::HELD_BACK;
        self::q('DELETE FROM 202_click_consent_refusals WHERE click_id = ' . self::REFUSED_CLICK);
        foreach (['202_engagement_events', '202_personalization_tokens', '202_customer_aliases', '202_customers',
            '202_landing_pages', '202_aff_campaigns', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
    }

    private static function seed(): void
    {
        self::cleanUp();
        foreach ([self::TRACKED => 'disabled', self::HELD_BACK => 'all'] as $user => $privacy) {
            self::user($user);
            self::row('202_users_pref', [
                'user_id' => $user, 'user_pref_privacy' => $privacy, 'user_ltv_personalization_fields' => 'first_name',
            ]);
            self::row('202_aff_campaigns', [
                'aff_campaign_id' => $user, 'aff_campaign_id_public' => $user + self::PUBLIC, 'user_id' => $user,
                'aff_network_id' => 0, 'aff_campaign_name' => "offer $user", 'aff_campaign_url' => 'https://offer.example/',
                'aff_campaign_payout' => 1, 'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => time(),
            ]);
            self::row('202_landing_pages', [
                'landing_page_id' => $user, 'user_id' => $user, 'landing_page_id_public' => $user + self::PUBLIC,
                'aff_campaign_id' => $user, 'landing_page_nickname' => "page $user",
                'landing_page_url' => 'https://lp.example/', 'landing_page_type' => 0, 'landing_page_time' => time(),
            ]);
        }
        $conn = new Connection(self::$db);
        self::$customer = (new MysqlCustomerRepository($conn))
            ->resolveOrCreateByAlias(self::TRACKED, 'custom', 'known', [], null, time() - 60);
        self::q("UPDATE 202_customers SET first_name = 'Ada' WHERE customer_id = " . self::$customer);
        ConsentRefusal::record($conn, self::REFUSED_CLICK, time());
    }

    protected function setUp(): void
    {
        self::requireScratch();
        if (self::$base === '') {
            self::fail('the landing scripts could not be served');
        }
    }

    /**
     * @param array<string, string>|null $body posted when given
     * @param list<string> $headers
     */
    private static function answer(string $path, ?array $body = null, array $headers = []): string
    {
        $ch = curl_init(self::$base . '/tracking202/static/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $headers]);
        if ($body !== null) {
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($body)]);
        }
        $answer = (string) curl_exec($ch);
        self::assertSame(200, (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $answer . (string) file_get_contents(self::$log));

        return $answer;
    }

    private static function token(int $click): string
    {
        return (new MysqlPersonalizationRepository(new Connection(self::requireScratch())))
            ->mint(self::TRACKED, self::$customer, $click, time());
    }

    /** @return array{events: int, activity: int} what the customer's record holds */
    private static function customerRecord(): array
    {
        $row = self::requireScratch()->query('SELECT (SELECT COUNT(*) FROM 202_engagement_events WHERE customer_id = '
            . self::$customer . ') AS events, last_activity_time AS activity FROM 202_customers WHERE customer_id = '
            . self::$customer)->fetch_assoc();

        return array_map('intval', $row);
    }

    /** @return iterable<string, array{string, array<string, string>, list<string>, int}> query, body, headers, click */
    public static function refusedRequests(): iterable
    {
        yield 'Global Privacy Control' => ['', [], ['Sec-GPC: 1'], self::CLICK];
        yield 'Global Privacy Control over a yes' => ['', ['p202_consent' => '1'], ['Sec-GPC: 1'], self::CLICK];
        yield 'in the body' => ['', ['p202_consent' => '0'], [], self::CLICK];
        yield 'a value that is not a yes' => ['', ['p202_consent' => ''], [], self::CLICK];
        yield 'on the URL' => ['?p202_consent=0', [], [], self::CLICK];
    }

    /**
     * @dataProvider refusedRequests
     * @param array<string, string> $body
     * @param list<string> $headers
     */
    public function testARequestThatRefusesIsRecordedNowhereAndShownNothing(
        string $query,
        array $body,
        array $headers,
        int $click
    ): void {
        self::q('UPDATE 202_customers SET last_activity_time = 1 WHERE customer_id = ' . self::$customer);
        $token = ['token' => self::token($click)];
        $before = self::customerRecord();
        self::assertSame('{}', self::answer('p13n_event.php' . $query, $token + ['event' => 'pricing_viewed'] + $body, $headers));
        self::assertSame($before, self::customerRecord(), 'no event, and no activity');
        self::assertSame('{}', self::answer('p13n.php' . $query, $token + $body, $headers), 'no field of the customer');

        self::assertSame('{}', self::answer('p13n_event.php', $token + ['event' => 'pricing_viewed']));
        self::assertSame($before['events'] + 1, self::customerRecord()['events'], 'the same request without the refusal');
        self::assertSame('{"first_name":"Ada"}', self::answer('p13n.php', $token));
    }

    public function testATokenOfARefusedClickRecordsAndShowsNothing(): void
    {
        $before = self::customerRecord();
        $token = self::token(self::REFUSED_CLICK);
        self::answer('p13n_event.php', ['token' => $token, 'event' => 'pricing_viewed']);
        self::assertSame($before, self::customerRecord());
        self::assertSame('{}', self::answer('p13n.php', ['token' => $token]), 'no field of the customer');
        self::assertSame('0', self::requireScratch()->query('SELECT COUNT(redeemed_at) FROM 202_personalization_tokens WHERE click_id = '
            . self::REFUSED_CLICK)->fetch_row()[0], 'the token is not used up');
    }

    /**
     * @return iterable<string, array{int, array<string, mixed>, bool}> page, visit (the harness's case), refused
     */
    public static function visits(): iterable
    {
        yield 'no answer, none needed' => [self::TRACKED, [], false];
        yield 'a yes' => [self::TRACKED, ['answer' => true], false];
        yield 'held back and not asked yet' => [self::HELD_BACK, [], false];
        yield 'p202.consent(false)' => [self::TRACKED, ['answer' => false], true];
        yield 'p202.consent(false), held back' => [self::HELD_BACK, ['answer' => false], true];
        yield 'a token put back after the refusal' => [self::TRACKED, ['answer' => false, 'putBack' => true], true];
        yield 'refused on an earlier visit' => [self::TRACKED, ['stored' => '0'], true];
        yield 'refused before, and a token put back' => [self::TRACKED, ['stored' => '0', 'putBack' => true], true];
        yield 'on the URL' => [self::TRACKED, ['search' => '?p202_consent=0'], true];
        yield 'Global Privacy Control' => [self::TRACKED, ['gpc' => true], true];
        yield 'Global Privacy Control over a yes' => [self::TRACKED, ['gpc' => true, 'answer' => true], true];
    }

    /**
     * @dataProvider visits
     * @param array<string, mixed> $visit
     */
    public function testThePageSendsNoEventAndKeepsNoTokenAfterARefusal(int $page, array $visit, bool $refused): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::assertFalse(getenv('CI') === 'true', 'node is not on PATH, so the script was not run');
            self::markTestSkipped('node is not on PATH');
        }
        $file = (string) tempnam(sys_get_temp_dir(), 'p202lp');
        file_put_contents($file, self::answer('landing.php?lpip=' . ($page + self::PUBLIC)));
        try {
            exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/customer-events-harness.js') . ' ' . escapeshellarg($file)
                . ' ' . escapeshellarg(json_encode((object) $visit, JSON_THROW_ON_ERROR)) . ' 2>&1', $lines, $status);
        } finally {
            unlink($file);
        }
        self::assertSame(0, $status, implode("\n", $lines));
        $seen = json_decode(implode("\n", $lines), true, 8, JSON_THROW_ON_ERROR);

        self::assertSame($refused ? [] : self::EVENTS, $seen['events']);
        self::assertSame($refused ? '' : 'Ada', $seen['shown'], 'the customer\'s fields on the page');
        if (!isset($visit['putBack'])) {
            self::assertSame($refused ? ['other'] : ['tracking202p13n', 'tracking202p13nh', 'other'], $seen['kept']);
        }
        if (!isset($visit['answer'])) {
            self::assertSame($refused ? 0 : 1, $seen['fields'], 'the customer\'s fields are asked for');
            $has = $refused ? '0' : 'h:' . str_repeat('d', 64);
            self::assertSame([isset($visit['putBack']) ? '1' : $has], $seen['digest'], 'the pageview\'s p13n_have');
        }
    }
}
