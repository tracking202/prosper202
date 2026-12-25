<?php

declare(strict_types=1);

namespace Tests\Update;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\DataSeeder;
use Prosper202\Update\ReleaseFeed;
use Tests\Support\ScratchDir;

/**
 * The update check (202-account/ajax/check-for-update.php), asked by every
 * page, holds the browser's session only to read and to write it, never while
 * it asks the release feed: PHP's file sessions are locked for one request, so
 * whatever else the browser asked waited up to five seconds for the feed.
 *
 * Each request runs as the web server runs it, in a process of its own
 * (tests/Auth/fixtures/session-user-runner.php). The feed is behind a proxy
 * named in the request's environment, which is this test: a connection to it
 * is the check asking, and it goes unanswered until the test hangs up.
 *
 * Needs a 202-config.php (connect.php exits without one) and P202_TEST_DB_*.
 *
 * @group integration
 */
final class UpdateCheckReleasesTheSessionIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990881;
    private const CHECK = '202-account/ajax/check-for-update.php';
    private const SNOOZE = '202-account/ajax/delay-alert.php';

    private static string $sessions = '';

    /** @var resource|null the proxy: a listening socket */
    private $proxy = null;

    /** @var list<array{proc: resource, pipes: array<int, resource>}> */
    private array $running = [];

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
        self::cleanUp();
        (new DataSeeder(self::$db))->seed();
        $version = self::$db->query('SELECT version FROM 202_version');
        if ($version instanceof \mysqli_result && $version->num_rows === 0) {
            self::row('202_version', ['version' => PROSPER202_VERSION]);
        }
        self::user(self::USER);
        self::q("UPDATE 202_users SET p202_customer_api_key = 'update-check' WHERE user_id = " . self::USER);
        self::row('202_users_pref', ['user_id' => self::USER]);
        self::row('202_user_role', ['user_id' => self::USER, 'role_id' => 1]);
        self::$sessions = sys_get_temp_dir() . '/p202-update-check-' . getmypid();
        if (!is_dir(self::$sessions) && !mkdir(self::$sessions, 0700)) {
            throw new \RuntimeException('could not create ' . self::$sessions);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
        ScratchDir::remove(self::$sessions);
    }

    protected function setUp(): void
    {
        self::requireScratch();
        $proxy = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($proxy);
        $this->proxy = $proxy;
    }

    protected function tearDown(): void
    {
        if (is_resource($this->proxy)) {
            fclose($this->proxy);
        }
        foreach ($this->running as $request) {
            proc_terminate($request['proc']);
            proc_close($request['proc']);
        }
        $this->running = [];
    }

    private static function cleanUp(): void
    {
        foreach (['202_user_role', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function howThePageAsks(): iterable
    {
        yield 'the page\'s script (X-Requested-With)' => ['1'];
        yield 'a script the browser cached before it sent the header' => ['fetch'];
    }

    /** @dataProvider howThePageAsks */
    public function testTheBrowsersNextRequestDoesNotWaitForTheFeed(string $ajax): void
    {
        $session = $this->browser();
        $check = $this->start(self::CHECK, $session, ['P202_SU_AJAX' => $ajax]);
        $feed = $this->feedAsked();

        // A second tab snoozes the banner while the feed is being asked.
        $this->finish($this->start(self::SNOOZE, $session, [
            'P202_SU_POST' => json_encode(['delay' => '1', 'token' => 'SESSION'], JSON_THROW_ON_ERROR),
        ]));
        self::assertTrue(proc_get_status($check['proc'])['running'], 'the check is still waiting for the feed');

        fclose($feed);
        $this->finish($check);
        $kept = $this->session($session);
        self::assertFalse($kept['show_update_check'], 'the snooze stands');
        self::assertGreaterThan(time() + 3000, $kept['next_update_check']);
        self::assertSame(0, $kept['update_needed'], 'no answer is no newer release');
        self::assertSame(self::USER, $kept['user_id'], 'and the session is otherwise as it was');
    }

    /** @dataProvider howThePageAsks */
    public function testASignOutMeanwhileStaysASignOut(string $ajax): void
    {
        $session = $this->browser();
        $check = $this->start(self::CHECK, $session, ['P202_SU_AJAX' => $ajax]);
        $feed = $this->feedAsked();

        $this->finish($this->start('call:sign_out', $session));
        self::assertFileDoesNotExist(self::$sessions . '/sess_' . $session, 'signed out while the check waits');
        $before = scandir(self::$sessions);

        fclose($feed);
        $this->finish($check);
        self::assertFileDoesNotExist(self::$sessions . '/sess_' . $session, 'and stays signed out');
        foreach (array_diff(scandir(self::$sessions), $before) as $begun) {
            self::assertSame(0, filesize(self::$sessions . '/' . $begun), 'the check stored nothing in a new session');
        }
    }

    public function testAKeptAnswerStandsInForTheFeedAndIsComparedAgain(): void
    {
        $newer = ['version' => '999.1', 'title' => 'A later release'];
        $session = $this->browser(['release_feed' => ['at' => time() - 5, 'release' => $newer]]);
        $this->finish($this->start(self::CHECK, $session));
        $this->feedNotAsked();
        $kept = $this->session($session);
        self::assertTrue($kept['show_update_check']);
        self::assertSame(1, $kept['update_needed']);
        self::assertSame($newer, $kept['premium_p202_details']);

        // The same answer, once this install runs the release it names.
        $session = $this->browser([
            'update_needed' => 1,
            'release_feed' => ['at' => time() - 5, 'release' => ['version' => PROSPER202_VERSION]],
        ]);
        $this->finish($this->start(self::CHECK, $session));
        $this->feedNotAsked();
        self::assertSame(0, $this->session($session)['update_needed'], 'upgraded: the notice ends at once');
    }

    public function testAnOldAnswerIsAskedForAgain(): void
    {
        $old = ['at' => time() - ReleaseFeed::KEEP_SECONDS - 5, 'release' => ['version' => '999.1']];
        $session = $this->browser(['release_feed' => $old]);
        $check = $this->start(self::CHECK, $session);
        fclose($this->feedAsked());
        $this->finish($check);
        $kept = $this->session($session);
        self::assertSame(0, $kept['update_needed']);
        self::assertNull($kept['release_feed']['release'], 'and the new answer, none, is the one kept');
    }

    public function testASnoozedCheckAsksNothing(): void
    {
        $session = $this->browser(['next_update_check' => time() + 600, 'update_needed' => 1]);
        $this->finish($this->start(self::CHECK, $session));
        $this->feedNotAsked();
        $kept = $this->session($session);
        self::assertFalse($kept['show_update_check']);
        self::assertSame(1, $kept['update_needed'], 'what the last check found stays for the footer');
        self::assertArrayNotHasKey('release_feed', $kept);
    }

    /**
     * A signed-in browser: its session id, with $more in the session.
     *
     * @param array<string, mixed> $more
     */
    private function browser(array $more = []): string
    {
        $id = (string) $this->finish($this->start('call:booted'))['session_id'];
        $file = self::$sessions . '/sess_' . $id;
        self::assertFileExists($file);
        foreach ($more as $key => $value) {
            file_put_contents($file, $key . '|' . serialize($value), FILE_APPEND);
        }

        return $id;
    }

    /** @return array<string, mixed> what the session holds on disk */
    private function session(string $id): array
    {
        $runner = 'session_save_path($argv[1]); session_id($argv[2]);'
            . ' session_start(["read_and_close" => true, "use_cookies" => 0]); echo serialize($_SESSION);';
        $proc = proc_open([PHP_BINARY, '-r', $runner, self::$sessions, $id], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        $data = unserialize((string) stream_get_contents($pipes[1]), ['allowed_classes' => false]);
        proc_close($proc);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * @param array<string, string> $env
     * @return array{proc: resource, pipes: array<int, resource>}
     */
    private function start(string $target, string $session = '', array $env = []): array
    {
        $proxy = 'http://' . stream_socket_get_name($this->proxy, false);
        $env += ['P202_SU_USER' => (string) self::USER, 'P202_SU_SESSION_DIR' => self::$sessions,
            'P202_SU_GENERATION' => '0', 'P202_SU_AJAX' => '1', 'P202_SU_SESSION_ID' => $session,
            'https_proxy' => $proxy, 'HTTPS_PROXY' => $proxy, 'no_proxy' => '', 'NO_PROXY' => ''];
        $runner = dirname(__DIR__) . '/Auth/fixtures/session-user-runner.php';
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', $runner, $target],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env + getenv()
        );
        self::assertIsResource($proc);
        $this->running[(int) $proc] = ['proc' => $proc, 'pipes' => $pipes];

        return $this->running[(int) $proc];
    }

    /**
     * @param array{proc: resource, pipes: array<int, resource>} $request
     * @return array<string, mixed> the runner's result line
     */
    private function finish(array $request): array
    {
        $read = [$request['pipes'][1]];
        $none = null;
        $output = '';
        $deadline = microtime(true) + 20;
        while (!feof($request['pipes'][1])) {
            $left = $deadline - microtime(true);
            self::assertGreaterThan(0, $left, 'the request is still waiting after 20 seconds: ' . $output);
            if (stream_select($read, $none, $none, (int) ceil($left)) > 0) {
                $output .= (string) fread($request['pipes'][1], 65536);
            }
            $read = [$request['pipes'][1]];
        }
        proc_close($request['proc']);
        unset($this->running[(int) $request['proc']]);
        $at = strrpos($output, "\n@@RESULT ");
        self::assertNotFalse($at, "the request left no result line:\n$output");
        $result = json_decode(substr($output, $at + strlen("\n@@RESULT ")), true, 8, JSON_THROW_ON_ERROR);
        self::assertNull($result['uncaught'], $output);
        self::assertFalse($result['status'], 'a 200, which the CLI has no status for: ' . $output);

        return $result;
    }

    /** @return resource the check's connection to the feed, held open until the test closes it */
    private function feedAsked()
    {
        $connection = @stream_socket_accept($this->proxy, 15);
        self::assertIsResource($connection, 'the check did not ask the feed');
        self::assertStringStartsWith('CONNECT my.tracking202.com:443 ', (string) fgets($connection));

        return $connection;
    }

    private function feedNotAsked(): void
    {
        self::assertFalse(@stream_socket_accept($this->proxy, 0), 'the feed was asked');
    }
}
