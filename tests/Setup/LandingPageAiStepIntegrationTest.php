<?php

declare(strict_types=1);

namespace Tests\Setup;

use Api\V3\Apps\Android\InstallTokenKey;
use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Setup\LandingPageAiStep;
use UnexpectedValueException;

/**
 * A landing page's step for AI ad visitors against a real database: saved
 * and read only by the page's account, and through the real files (served
 * by `php -S`): what landing.php prints for a page, and an answer posted to
 * ai-step.php with the proof the pageview's own record.php answer gave,
 * read back in the report grouped by its variable.
 *
 * @group integration
 */
final class LandingPageAiStepIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 7491;
    private const OTHER = 7492;
    private const PUBLIC = 7491 + 100000;
    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0 Safari/537.36';
    private const REVIEWER = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; OAI-AdsBot/1.0; +https://openai.com/adsbot';
    private const STEP = [
        'status' => 1,
        'questions' => [
            ['ask' => 'What for?', 'answers' => ['A gift', 'Für <mich> & "dich"'], 'variable' => 'c1'],
            ['ask' => 'When?', 'answers' => ['Now', 'Later'], 'variable' => 'c3'],
        ],
        'thanks' => 'Thanks',
        'themes' => [['theme' => 'gifts', 'part' => '', 'text' => '</script>Gifts']],
    ];

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            return;
        }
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
        $users = self::USER . ', ' . self::OTHER;
        foreach (['202_clicks_tracking', '202_click_consent_refusals'] as $table) {
            self::q("DELETE t FROM $table t JOIN 202_clicks c USING (click_id) WHERE c.user_id IN ($users)");
        }
        foreach (['202_landing_page_ai_steps', '202_dataengine', '202_clicks', '202_trackers', '202_ppc_accounts', '202_ppc_networks',
            '202_landing_pages', '202_aff_campaigns', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN ($users)");
        }
    }

    protected function setUp(): void
    {
        InstallTokenKey::ensure(self::requireScratch());
        self::cleanUp();
        foreach ([self::USER, self::OTHER] as $user) {
            self::user($user);
            self::q("INSERT INTO 202_users_pref SET user_id = $user, user_pref_privacy = 'disabled'");
            self::row('202_aff_campaigns', [
                'aff_campaign_id' => $user, 'aff_campaign_id_public' => $user + 200000, 'user_id' => $user,
                'aff_network_id' => 0, 'aff_campaign_name' => "offer $user",
                'aff_campaign_url' => 'https://offer.example/?s=[[subid]]', 'aff_campaign_payout' => 1,
                'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => time(), 'identity_signals' => 1,
            ]);
            self::row('202_landing_pages', [
                'landing_page_id' => $user, 'user_id' => $user, 'landing_page_id_public' => $user + 100000,
                'aff_campaign_id' => $user, 'landing_page_nickname' => "page $user",
                'landing_page_url' => 'https://lp.example/', 'landing_page_type' => 0, 'landing_page_time' => time(),
            ]);
            // Two sources, the first ChatGPT Ads, each with an account and a tracker.
            foreach ([$user * 10 => 'chatgpt_ads', $user * 10 + 1 => ''] as $id => $platform) {
                self::row('202_ppc_networks', ['ppc_network_id' => $id, 'user_id' => $user, 'ppc_network_name' => "source $id",
                    'ppc_network_time' => 1, 'ppc_network_platform' => $platform]);
                self::row('202_ppc_accounts', ['ppc_account_id' => $id, 'user_id' => $user, 'ppc_network_id' => $id,
                    'ppc_account_name' => "account $id", 'ppc_account_time' => 1]);
                self::row('202_trackers', ['tracker_id' => $id, 'user_id' => $user, 'tracker_id_public' => $id, 'aff_campaign_id' => $user,
                    'text_ad_id' => 0, 'ppc_account_id' => $id, 'landing_page_id' => $user, 'rotator_id' => 0, 'click_cpc' => 0,
                    'click_cloaking' => 0, 'tracker_time' => 1]);
            }
        }
    }

    private function store(): LandingPageAiStep
    {
        return new LandingPageAiStep(new Connection(self::requireScratch()));
    }

    private static function one(string $sql): ?string
    {
        $result = self::requireScratch()->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $result, (string) self::$db->error);

        return $result->fetch_row()[0] ?? null;
    }

    public function testAStepIsSavedAndReadOnlyByItsPagesAccount(): void
    {
        $store = $this->store();
        $store->save(self::USER, self::USER, self::STEP);
        $store->save(self::USER, self::OTHER, self::STEP);
        self::assertSame(self::STEP, $store->load(self::USER, self::USER));
        self::assertNull($store->load(self::OTHER, self::USER));
        self::assertSame((string) self::USER, self::one('SELECT GROUP_CONCAT(landing_page_id) FROM 202_landing_page_ai_steps'
            . ' WHERE landing_page_id IN (' . self::USER . ', ' . self::OTHER . ')'), 'another account\'s page gets no row');

        $off = ['status' => 0] + self::STEP;
        $store->save(self::USER, self::USER, $off);
        self::assertSame($off, $store->load(self::USER, self::USER));
        $store->save(self::OTHER, self::USER, LandingPageAiStep::defaults());
        self::assertSame($off, $store->load(self::USER, self::USER), 'another account cannot clear it');
        $store->save(self::OTHER, self::OTHER, LandingPageAiStep::defaults());
        self::assertNull($store->load(self::OTHER, self::OTHER), 'no step makes no row');
        $store->save(self::USER, self::USER, LandingPageAiStep::defaults());
        self::assertSame(LandingPageAiStep::defaults(), $store->load(self::USER, self::USER));
    }

    public function testThePageIsToldOfAChatGptAdsTrackerOrReviewerAndNoOther(): void
    {
        $known = fn (?int $tracker, mixed $agent = self::BROWSER): ?bool
            => $this->store()->forPage(self::PUBLIC, $tracker, ['HTTP_USER_AGENT' => $agent])['known'] ?? null;
        self::assertNull($known(self::USER * 10), 'no step');
        $this->store()->save(self::USER, self::USER, ['status' => 0] + self::STEP);
        self::assertNull($known(self::USER * 10), 'a step that is off');
        $this->store()->save(self::USER, self::USER, self::STEP);
        self::assertTrue($known(self::USER * 10));
        self::assertTrue($known(null, self::REVIEWER));
        self::assertFalse($known(self::USER * 10 + 1), 'a tracker on another source');
        self::assertFalse($known(self::OTHER * 10), 'another account\'s ChatGPT Ads tracker');
        self::assertFalse($known(null));
        self::assertFalse($known(null, ['OAI-AdsBot']));
        self::assertFalse($known(null, 'AdsBot-Google (+http://www.google.com/adsbot.html)'));
        // A row that names another account than its page's is not the page's.
        self::q('UPDATE 202_landing_page_ai_steps SET user_id = ' . self::OTHER . ' WHERE landing_page_id = ' . self::USER);
        self::assertNull($known(self::USER * 10));
    }

    public function testAStoredStepThatDoesNotReadLeavesThePageAsItIsAndSaysSo(): void
    {
        $this->store()->save(self::USER, self::USER, self::STEP);
        self::q("UPDATE 202_landing_page_ai_steps SET ai_step_config = '{\"questions\":' WHERE landing_page_id = " . self::USER);
        try {
            $this->store()->forPage(self::PUBLIC, null, []);
            self::fail('a row that does not read was answered');
        } catch (UnexpectedValueException $e) {
            self::assertStringContainsString('ai_step_config', $e->getMessage());
        }
        [$status, $body] = self::request('/tracking202/static/landing.php?lpip=' . self::PUBLIC);
        self::assertSame(200, $status, $body . self::serverLog());
        self::assertStringContainsString('var step = null;', $body);
        self::assertStringContainsString('could not read the AI ad step for lpip ' . self::PUBLIC, self::serverLog());
    }

    public function testAnAnswerIsInTheReportGroupedByItsVariable(): void
    {
        $this->store()->save(self::USER, self::USER, self::STEP);
        self::newLog();
        [$status, $body] = self::request('/tracking202/static/landing.php?lpip=' . self::PUBLIC . '&t202id=' . self::USER * 10);
        self::assertSame(200, $status, $body . self::serverLog());
        self::assertStringContainsString('var step = {"known":true,', $body);
        self::assertStringContainsString('"text":"<\/script>Gifts"', $body, 'the wording cannot close a script');
        [, $quiet] = self::request('/tracking202/static/landing.php?lpip=' . self::PUBLIC . '&p202_beacon=0');
        self::assertStringContainsString('var step = null;', $quiet, 'a page that records no click asks nothing');

        [$click, $proof] = $this->pageview();
        $answer = self::STEP['questions'][0]['answers'][1];
        self::assertSame([204, ''], self::answer($proof, 'c1', $answer));
        self::assertSame([204, ''], self::answer($proof, 'c3', 'Now'));
        self::assertSame([$answer, null, 'Now', null], self::variables($click));
        $report = (new ReportsController(self::requireScratch(), self::USER))->breakdown(['breakdown' => 'c1', 'period' => 'today']);
        self::assertSame([$answer], array_column($report['data'], 'name'), json_encode($report, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('AI ad step', self::newLog(), 'nothing was refused');
    }

    public function testOnlyTheOwnersAnswersOnTheProofsClickAreKept(): void
    {
        $this->store()->save(self::USER, self::USER, self::STEP);
        [$click, $proof] = $this->pageview();
        self::newLog();
        $refused = function (string $says, array $result) use ($click): void {
            self::assertSame([204, ''], $result, $says);
            self::assertStringContainsString('an answer was refused: ' . $says, self::newLog());
            self::assertSame([null, null, null, null], self::variables($click), $says);
        };
        $refused('the page asks no question with that answer', self::answer($proof, 'c1', '<img src=x onerror=alert(1)>'));
        $refused('the page asks no question with that answer', self::answer($proof, 'c1', 'Now'));
        $refused('the page asks no question with that answer', self::answer($proof, 'c1', 'a gift'));
        $refused('the page asks no question with that answer', self::answer($proof, 'c2', 'A gift'));
        $refused('the proof is invalid or expired', self::answer(str_replace(".$click.", '.' . ($click + 1) . '.', $proof), 'c1', 'A gift'));
        $refused('the proof is invalid or expired', self::answer('x', 'c1', 'A gift'));
        $refused('the visitor refused tracking', self::answer($proof, 'c1', 'A gift', ['p202_consent' => '0']));
        $refused('the visitor refused tracking', self::answer($proof, 'c1', 'A gift', ['p202_consent' => ['1']]));
        $refused('the visitor refused tracking', self::answer($proof, 'c1', 'A gift', ['p202_consent' => '1'], ['Sec-GPC: 1']));

        // The step turned off since the page was opened.
        $this->store()->save(self::USER, self::USER, ['status' => 0] + self::STEP);
        $refused('the page asks no question with that answer', self::answer($proof, 'c1', 'A gift'));
        $this->store()->save(self::USER, self::USER, self::STEP);

        // Held back by the account's privacy setting, until they say yes.
        self::q("UPDATE 202_users_pref SET user_pref_privacy = 'all' WHERE user_id = " . self::USER);
        $refused('the privacy setting holds the visitor back', self::answer($proof, 'c1', 'A gift'));
        self::assertSame([204, ''], self::answer($proof, 'c1', 'A gift', ['p202_consent' => '1']));
        self::assertSame(['A gift', null, null, null], self::variables($click));

        // A click that refused takes no more answers.
        ConsentRefusal::record(new Connection(self::requireScratch()), $click, time());
        self::newLog();
        self::assertSame([204, ''], self::answer($proof, 'c3', 'Now', ['p202_consent' => '1']));
        self::assertStringContainsString('the click\'s visitor refused tracking', self::newLog());
        self::assertSame(['A gift', null, null, null], self::variables($click));
    }

    public function testARequestThePageDoesNotSendIsRefusedByItsStatus(): void
    {
        [$status, $body] = self::answer('p', 'c1', 'A gift', ['keyword' => 'x']);
        self::assertSame(422, $status);
        self::assertStringContainsString('fields a page does not send: keyword', $body);
        self::assertSame(413, self::answer('p', 'c1', str_repeat('x', 3000))[0]);
        self::assertSame(405, self::request('/tracking202/static/ai-step.php')[0]);
    }

    /**
     * One pageview as the served script sends it: its click and the proof record.php answers with.
     *
     * @return array{int, string}
     */
    private function pageview(): array
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::assertFalse(getenv('CI') === 'true', 'node is not on PATH, so the script was not run');
            self::markTestSkipped('node is not on PATH');
        }
        $search = '?lpip=' . self::PUBLIC . '&t202id=' . self::USER * 10;
        [, $script] = self::request('/tracking202/static/landing.php' . $search);
        $file = (string) tempnam(sys_get_temp_dir(), 'p202lp');
        file_put_contents($file, $script);
        exec(implode(' ', array_map('escapeshellarg', [$node, __DIR__ . '/served-landing-beacon.js', $file, $search, '0.5'])) . ' 2>&1', $lines, $exit);
        @unlink($file);
        self::assertSame(0, $exit, implode("\n", $lines));
        $url = (string) json_decode(implode("\n", $lines), true, 4, JSON_THROW_ON_ERROR)['url'];
        [$status, $body] = self::request(substr($url, strlen(self::$base)));
        self::assertSame(200, $status, $body . self::serverLog());
        self::assertSame(1, preg_match('/consent\.(\d+)\.\d+\.\d+\.\d+\.[A-Za-z0-9_-]{43}/', $body, $m), $body . self::serverLog());

        return [(int) $m[1], $m[0]];
    }

    /** @return list<string|null> the click's C1 to C4 */
    private static function variables(int $click): array
    {
        $result = self::requireScratch()->query('SELECT NULLIF(t1.c1, \'\'), NULLIF(t2.c2, \'\'), NULLIF(t3.c3, \'\'), NULLIF(t4.c4, \'\')'
            . ' FROM 202_clicks_tracking ct LEFT JOIN 202_tracking_c1 t1 USING (c1_id) LEFT JOIN 202_tracking_c2 t2 USING (c2_id)'
            . ' LEFT JOIN 202_tracking_c3 t3 USING (c3_id) LEFT JOIN 202_tracking_c4 t4 USING (c4_id) WHERE ct.click_id = ' . $click);
        self::assertInstanceOf(\mysqli_result::class, $result, (string) self::$db->error);

        return $result->fetch_row() ?? [];
    }

    /**
     * @param array<string, mixed> $more
     * @param list<string> $headers
     * @return array{int, string}
     */
    private static function answer(string $proof, string $variable, string $answer, array $more = [], array $headers = []): array
    {
        return self::request(
            '/tracking202/static/ai-step.php',
            http_build_query(['proof' => $proof, 'variable' => $variable, 'answer' => $answer] + $more),
            $headers
        );
    }

    /**
     * @param list<string> $headers
     * @return array{int, string} status, body
     */
    private static function request(string $path, ?string $post = null, array $headers = []): array
    {
        if (self::$base === '') {
            self::fail('the landing scripts could not be served');
        }
        $ch = curl_init(self::$base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => self::BROWSER,
            CURLOPT_HTTPHEADER => $headers] + ($post === null ? [] : [CURLOPT_POSTFIELDS => $post]));
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body];
    }

    private static function serverLog(): string
    {
        return "\nserver log:\n" . (string) @file_get_contents(self::$log);
    }

    /** What the server logged since the last call. */
    private static function newLog(): string
    {
        $log = (string) file_get_contents(self::$log);
        file_put_contents(self::$log, '');

        return $log;
    }
}
