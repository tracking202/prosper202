<?php

declare(strict_types=1);

namespace Tests\Support;

use Prosper202\Database\DataSeeder;

/**
 * One browser's requests, each run as the web server runs it, in a process of
 * its own (tests/Auth/fixtures/session-user-runner.php), over PHP's own file
 * sessions, which are locked for as long as a request keeps one open. For a
 * suite on Tests\Report\ScratchReportDatabase; connect.php exits without a
 * 202-config.php, so the suite needs one too.
 */
trait BrowserRequests
{
    private static string $sessions = '';

    /** @var array<int, array{proc: resource, pipes: array<int, resource>}> */
    private array $running = [];

    /** The scratch database with an account every page answers, and a place for its sessions. */
    private static function openBrowsersOf(int $userId, string $name): void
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
        self::removeAccount($userId);
        (new DataSeeder(self::$db))->seed();
        $version = self::$db->query('SELECT version FROM 202_version');
        if ($version instanceof \mysqli_result && $version->num_rows === 0) {
            self::row('202_version', ['version' => PROSPER202_VERSION]);
        }
        self::user($userId);
        self::q("UPDATE 202_users SET p202_customer_api_key = 'scratch' WHERE user_id = $userId");
        self::row('202_users_pref', ['user_id' => $userId]);
        self::row('202_user_role', ['user_id' => $userId, 'role_id' => 1]);
        self::$sessions = sys_get_temp_dir() . '/p202-' . $name . '-' . getmypid();
        if (!is_dir(self::$sessions) && !mkdir(self::$sessions, 0700)) {
            throw new \RuntimeException('could not create ' . self::$sessions);
        }
    }

    private static function closeBrowsersOf(int $userId): void
    {
        if (self::$db !== null) {
            self::removeAccount($userId);
            self::$db->close();
            self::$db = null;
        }
        ScratchDir::remove(self::$sessions);
    }

    private static function removeAccount(int $userId): void
    {
        foreach (['202_user_role', '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = $userId");
        }
    }

    /** @after */
    protected function endRequests(): void
    {
        foreach ($this->running as $request) {
            proc_terminate($request['proc']);
            proc_close($request['proc']);
        }
        $this->running = [];
    }

    /**
     * A signed-in browser of $userId: its session id, with $more in the session.
     *
     * @param array<string, mixed> $more
     */
    private function browser(int $userId, array $more = []): string
    {
        $id = (string) $this->finish($this->request($userId, 'call:booted'))['session_id'];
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

    /** Whether the browser's next request could open its session now. */
    private function sessionIsFree(string $id): bool
    {
        $file = fopen(self::$sessions . '/sess_' . $id, 'r');
        self::assertIsResource($file);
        $free = flock($file, LOCK_EX | LOCK_NB);
        fclose($file);

        return $free;
    }

    /**
     * @param array<string, string> $env
     * @return array{proc: resource, pipes: array<int, resource>}
     */
    private function request(int $userId, string $target, string $session = '', array $env = []): array
    {
        $env += ['P202_SU_USER' => (string) $userId, 'P202_SU_SESSION_DIR' => self::$sessions,
            'P202_SU_GENERATION' => '0', 'P202_SU_SESSION_ID' => $session];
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
}
