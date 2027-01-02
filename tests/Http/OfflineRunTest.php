<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Tests\Support\OfflineRun;
use Tests\Support\ProcessEnvironmentScan;
use Tests\Support\ScratchDir;
use Tests\Support\SourceScan;

/**
 * No test reaches a live service: this run, what it serves and what it
 * starts look no host name up (OfflineRun). The first half asks a served
 * page and every sender there is; the second holds every suite and shell
 * pass to the environment that makes it so.
 */
final class OfflineRunTest extends TestCase
{
    /** Resolves on the open internet, and is nobody's service. */
    private const PUBLIC_NAME = 'example.com';
    private const LIVE_HOST = 'my.prosper202.com';

    /** The names a file under tests/ may use only for a reason. */
    private const NAMES_THE_SWITCH = [
        'tests/Http/DnsLookupTest.php' => 'reads RES_OPTIONS as the resolver does, in this process, and puts it back',
        'tests/Http/OfflineRunTest.php' => 'this test',
        'tests/Report/ClickUpgradeIntegrationTest.php' => 'a PHP without curl: a copy of every scanned ini file but curl\'s, offline.ini included',
        'tests/Support/OfflineRun.php' => 'the switch',
        'tests/Support/offline.sh' => 'the switch, for the shell passes',
        'tests/fixtures/agent-eval/ci/install-instance.sh' => 'refuses to go online with the made-up key',
        'tests/browser/lib/offline.js' => 'the switch, for the browser passes',
        'tests/live/README.md' => 'its documentation',
        'tests/live/extension-survives-upgrade.sh' => 'adds an ini directory to the switch\'s',
        'tests/live/upgrade-baseline/baseline.py' => 'adds an ini directory to the switch\'s',
        'tests/live/whm-provision.sh' => 'adds an ini directory to the switch\'s',
    ];

    /** Shell passes that need the network, with why no test instance or made-up key is behind them. */
    private const MEANT_TO_BE_ONLINE = [
        'tests/live/cpanel-server.sh' => 'installs cPanel and a real Prosper202 on a rented server; its PHP runs there only, as root from the unpacked kit',
    ];

    public function testThisRunIsOffTheNetwork(): void
    {
        $why = 'run PHPUnit with phpunit.xml or phpunit.ci.xml, or --bootstrap tests/bootstrap.php';
        self::assertStringEndsWith('attempts:0', (string) getenv('RES_OPTIONS'), $why);
        foreach (OfflineRun::PROXIES as $name) {
            self::assertFalse(getenv($name), "$name is set: $why");
        }
        self::assertContains(gethostbynamel(self::LIVE_HOST), [false, ['127.0.0.1']], 'only /etc/hosts may name it. Found by'
            . ' this process and not by those it starts, the C library read its options before OfflineRun set them, and PHP'
            . ' has no pcntl or no /proc to start again with');
    }

    /** @return array<string, array{list<string>}> */
    public function entries(): array
    {
        $root = dirname(__DIR__, 2);

        return [
            'the bootstrap' => [['--no-configuration', '--bootstrap', $root . '/tests/bootstrap.php']],
            'the extension' => [['--configuration', $root . '/phpunit.ci.xml', '--no-logging', '--no-coverage',
                '--bootstrap', $root . '/vendor/autoload.php']],
        ];
    }

    /**
     * The C library reads RES_OPTIONS at a process's first lookup and keeps
     * it, and PHP's imap extension looks this machine up as it is loaded: on
     * the CI runner PHPUnit's own process still found every host. Here a
     * prepended file makes that lookup, in a process begun without the
     * environment, and only a process begun with it may run the tests.
     *
     * @dataProvider entries
     * @param list<string> $options
     */
    public function testAProcessThatLookedANameUpFirstStillFindsNoHost(array $options): void
    {
        $dir = sys_get_temp_dir() . '/p202-offline-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700));
        file_put_contents($dir . '/first.php', '<?php gethostbynamel("localhost");'
            . ' file_put_contents(__DIR__ . "/starts", getmypid() . " " . getenv("RES_OPTIONS") . "\n", FILE_APPEND);');
        file_put_contents($dir . '/EarlyTest.php', '<?php final class EarlyTest extends PHPUnit\Framework\TestCase { public function testIt(): void {'
            . ' self::assertSame("a b", ini_get("user_agent")); self::assertFalse(gethostbynamel("' . self::PUBLIC_NAME . '"));'
            . ' self::assertSame("http://192.0.2.1:3128", Tests\Support\OfflineRun::environmentBefore()["https_proxy"]);'
            . ' self::assertArrayNotHasKey("RES_OPTIONS", Tests\Support\OfflineRun::environmentBefore()); } }');
        // The environment of a shell that knows nothing of the run.
        $open = ['https_proxy' => 'http://192.0.2.1:3128'] + getenv();
        foreach (['RES_OPTIONS', 'SYSTEMD_NSS_RESOLVE_NETWORK', 'SYSTEMD_NSS_RESOLVE_CACHE', 'PHP_INI_SCAN_DIR', 'P202_OFFLINE_BEFORE'] as $name) {
            unset($open[$name]);
        }
        try {
            $process = proc_open(
                [PHP_BINARY, '-d', 'auto_prepend_file=' . $dir . '/first.php', '-d', 'user_agent=a b', (string) realpath($_SERVER['argv'][0]),
                    ...$options, '--cache-result-file=' . $dir . '/result', $dir . '/EarlyTest.php'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes,
                dirname(__DIR__, 2),
                $open
            );
            self::assertIsResource($process);
            $said = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($process);
            self::assertStringContainsString('OK (1 test, 4 assertions)', $said);
            $starts = file($dir . '/starts', FILE_IGNORE_NEW_LINES);
        } finally {
            ScratchDir::remove($dir);
        }
        self::assertIsArray($starts);
        self::assertCount(2, $starts, 'started once more, and only once');
        self::assertSame([(int) $starts[0] . ' ', (int) $starts[0] . ' attempts:0'], $starts, 'the same process, begun again with the environment');
    }

    /**
     * Asked of a page served the way the served suites serve theirs. In CI
     * the name resolves for a process outside the run, so each refusal below
     * is the run's.
     */
    public function testNoSenderOnAServedPageFindsAHost(): void
    {
        $dir = sys_get_temp_dir() . '/p202-offline-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700));
        file_put_contents($dir . '/index.php', <<<'PHP'
<?php
require getenv('P202_OFFLINE_ROOT') . '/vendor/autoload.php';
$host = getenv('P202_OFFLINE_HOST');
$curl = static function (string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    curl_exec($ch);
    return [curl_errno($ch), curl_getinfo($ch, CURLINFO_RESPONSE_CODE)];
};
$warned = static function (callable $send): string {
    error_clear_last();
    return @$send() === false ? (string) (error_get_last()['message'] ?? 'false') : 'SENT';
};
$run = static function (string $command): string {
    exec($command . ' 2>&1', $lines, $status);
    return $status === 0 ? 'SENT' : implode(' ', $lines);
};
$errno = $error = null;
$socket = @fsockopen('ssl://' . $host, 443, $errno, $error, 10);
try {
    $app = implode(',', \Prosper202\Attribution\WebhookGuard::systemResolve($host));
} catch (\Prosper202\Http\DnsLookupFailed $e) {
    $app = $e->getMessage();
}
echo json_encode([
    'curl' => $curl("https://$host/"),
    'curl, loopback' => $curl('http://' . $_SERVER['HTTP_HOST'] . '/up.txt'),
    'the app\'s own resolver' => $app,
    'file_get_contents' => $warned(static fn () => file_get_contents("https://$host/")),
    'stream_socket_client' => $warned(static fn () => stream_socket_client("tcp://$host:25", $a, $b, 10)),
    'fsockopen' => $socket === false ? (string) $error : 'SENT',
    'gethostbynamel' => gethostbynamel($host),
    'dns_get_record' => $warned(static fn () => dns_get_record($host, DNS_A)),
    'mail' => ini_get('sendmail_path') . ' ' . json_encode(@mail("nobody@$host", 's', 'b')),
    'git' => $run('git ls-remote ' . escapeshellarg("https://$host/x.git")),
    'php' => $run(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg("exit((int) (gethostbynamel('$host') === false));")),
]);
PHP);
        file_put_contents($dir . '/up.txt', 'up');
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-S', $address, '-t', $dir],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['P202_OFFLINE_ROOT' => dirname(__DIR__, 2), 'P202_OFFLINE_HOST' => self::PUBLIC_NAME, 'PHP_CLI_SERVER_WORKERS' => '2'] + getenv()
        );
        self::assertIsResource($server);
        try {
            for ($i = 0; $i < 100 && ($body = @file_get_contents("http://$address/up.txt")) === false; $i++) {
                usleep(50000);
            }
            self::assertSame('up', $body ?? false, 'the server answers on loopback');
            $said = json_decode((string) file_get_contents("http://$address/index.php"), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            proc_terminate($server);
            proc_close($server);
            ScratchDir::remove($dir);
        }

        self::assertSame([0, 200], $said['curl, loopback'], 'a stand-in on this machine still answers');
        self::assertSame([CURLE_COULDNT_RESOLVE_HOST, 0], $said['curl']);
        self::assertStringContainsString('was not looked up: no nameserver', $said['the app\'s own resolver']);
        foreach (['file_get_contents', 'stream_socket_client', 'fsockopen'] as $sender) {
            self::assertStringContainsString('getaddrinfo', $said[$sender], $sender);
        }
        self::assertFalse($said['gethostbynamel']);
        self::assertNotSame('SENT', $said['dns_get_record']);
        self::assertSame('false false', $said['mail'], 'sendmail_path delivers nothing');
        self::assertStringContainsString('Could not resolve host', $said['git']);
        self::assertNotSame('SENT', $said['php'], 'a program a page starts');
    }

    public function testBothConfigurationsTakeTheRunOffTheNetwork(): void
    {
        $root = SourceScan::repoRoot();
        $found = glob($root . '/phpunit*.xml*');
        self::assertCount(2, $found ?: []);
        foreach ($found as $file) {
            $xml = simplexml_load_file($file);
            self::assertNotFalse($xml);
            self::assertSame('tests/bootstrap.php', (string) $xml['bootstrap'], $file);
            self::assertSame(OfflineRun::class, (string) $xml->extensions->extension['class'], $file);
        }
        // Begun before anything a test file does, the first lookup included.
        self::assertMatchesRegularExpression('/\nTests\\\\Support\\\\OfflineRun::begin\(\);\n/', (string) file_get_contents($root . '/tests/bootstrap.php'));
    }

    /** @return array<string, array{array<string, string>}> */
    public function environments(): array
    {
        return [
            'nothing set' => [[]],
            'a proxy and options' => [['https_proxy' => 'http://192.0.2.1:3128', 'NO_PROXY' => 'x', 'RES_OPTIONS' => 'ndots:2 attempts:3', 'PHP_INI_SCAN_DIR' => '/a']],
            'no scanned files' => [['PHP_INI_SCAN_DIR' => '']],
        ];
    }

    /**
     * @dataProvider environments
     * @param array<string, string> $env
     */
    public function testTheShellPassesGoOfflineTheSameWay(array $env): void
    {
        $script = '. "$1/tests/Support/offline.sh"; for n in RES_OPTIONS SYSTEMD_NSS_RESOLVE_NETWORK SYSTEMD_NSS_RESOLVE_CACHE PHP_INI_SCAN_DIR "${@:2}"; do printf "%s=%s\n" "$n" "${!n-(unset)}"; done';
        $command = 'env -i PATH=' . escapeshellarg((string) getenv('PATH'));
        foreach ($env as $name => $value) {
            $command .= ' ' . escapeshellarg("$name=$value");
        }
        exec($command . ' bash -c ' . escapeshellarg($script) . ' - ' . escapeshellarg(SourceScan::repoRoot())
            . ' ' . implode(' ', OfflineRun::PROXIES), $lines, $status);
        self::assertSame(0, $status);
        $expected = [];
        foreach (OfflineRun::environment($env) as $name => $value) {
            $expected[] = $name . '=' . ($value ?? '(unset)');
        }
        self::assertSame($expected, $lines);
    }

    public function testEveryProcessATestStartsHasTheRunsEnvironment(): void
    {
        $calls = 0;
        $refused = [];
        foreach (self::testFiles('php') as $path => $source) {
            $read = ProcessEnvironmentScan::read($source);
            $calls += $read['calls'];
            foreach ($read['refused'] as $line) {
                $refused[$path][] = $line;
            }
        }
        self::assertGreaterThan(200, $calls, 'the scan read the suites');
        // Runs only when the person running it asks the live service (P202_LIVE_RATES=1).
        self::assertSame(['tests/User/ExchangeRatesLiveTest.php'], array_keys($refused), 'A process started with an environment of its'
            . ' own can reach a live service. Add `+ getenv()`, or `+ \Tests\Support\OfflineRun::variables()` when it must not'
            . ' see the rest: ' . json_encode($refused));
    }

    public function testNothingElseTouchesTheSwitch(): void
    {
        $naming = [];
        foreach (self::testFiles('php', 'sh', 'js', 'py', 'md') as $path => $source) {
            if (preg_match('/RES_OPTIONS|SYSTEMD_NSS_|PHP_INI_SCAN_DIR|P202_OFFLINE_BEFORE|P202_TESTS_ONLINE|environmentBefore|\benv\s+(?:-i|--ignore-environment|-u)\b/', $source) === 1) {
                $naming[] = $path;
            }
        }
        $expected = [...array_keys(self::NAMES_THE_SWITCH), 'tests/User/ExchangeRatesLiveTest.php'];
        sort($expected, SORT_STRING);
        self::assertSame($expected, $naming, 'a file that sets or drops these can put its processes back on the network');
    }

    public function testEveryShellPassThatRunsPhpIsOffTheNetworkFirst(): void
    {
        $read = 0;
        $open = [];
        foreach (self::testFiles('sh') as $path => $source) {
            $offline = self::isOffTheNetworkBeforePhp($source);
            $read += (int) ($offline !== null);
            if ($offline === false) {
                $open[] = $path;
            }
        }
        self::assertGreaterThan(30, $read, 'the scan read the passes');
        self::assertSame(array_keys(self::MEANT_TO_BE_ONLINE), $open, 'source tests/Support/offline.sh (or guard.sh, which does) at the top level, before the first PHP');
        self::assertMatchesRegularExpression('~^\. "\S.*/offline\.sh"$~m', (string) file_get_contents(SourceScan::repoRoot() . '/tests/live/guard.sh'));
    }

    /**
     * Whether the script sources the switch above the first PHP it runs; null
     * when it names no PHP. A PHP it names anywhere (in a function, behind
     * `timeout`) asks for the line; the order is read for a PHP at the start of a command.
     */
    private static function isOffTheNetworkBeforePhp(string $source): ?bool
    {
        $php = '(?:php(?:\d\.\d)?|"?\$\{?\w*PHP\w*(?:\[@\])?\}?"?)[ \t]+[-"$\w\/]';
        $source = (string) preg_replace('/^\s*#.*$/m', '', $source);
        if (preg_match('/(?<![\w.\/-])' . $php . '/', $source) !== 1) {
            return null;
        }
        if (preg_match('~^(?:\.|source) "\S.*/(?:guard|offline)\.sh"$~m', $source, $line, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }

        return preg_match('/(?:^|[(|&;!]|\b(?:exec|if|then|do|else)\b)[ \t]*(?:\w+=\S*[ \t]+)*' . $php . '/m', $source, $run, PREG_OFFSET_CAPTURE) !== 1
            || $line[0][1] < $run[0][1];
    }

    public function testTheShellScanReadsTheOrder(): void
    {
        $line = '. "$(dirname "${BASH_SOURCE[0]}")/guard.sh"';
        self::assertTrue(self::isOffTheNetworkBeforePhp("$line\nX=1 php -S 127.0.0.1:1\n"));
        self::assertTrue(self::isOffTheNetworkBeforePhp("PHP=\${P202_PHP-\"\$PHP bin/p202\"}\n$line\n(cd x && \"\$PHP\" a.php)\n"), 'naming one runs nothing');
        self::assertFalse(self::isOffTheNetworkBeforePhp("A=1 php -S 127.0.0.1:1 &\n$line\n"));
        self::assertFalse(self::isOffTheNetworkBeforePhp("k=\$(php -r 'x();')\n$line\n"));
        self::assertFalse(self::isOffTheNetworkBeforePhp("timeout 5 php7.4 a.php\n"));
        self::assertFalse(self::isOffTheNetworkBeforePhp("# $line\n\"\${PHPCLI[@]}\" x\n"));
        self::assertFalse(self::isOffTheNetworkBeforePhp("if true; then\n  $line\nfi\nphp a.php\n"), 'not on every path');
        self::assertNull(self::isOffTheNetworkBeforePhp("# php -S here\ncurl 127.0.0.1/a.php\n"));
    }

    /** @return array<string, array{string, bool}> a file's body and whether every child in it has the run's environment */
    public function processes(): array
    {
        return [
            'no environment' => ['proc_open($c, [], $p);', true],
            'null' => ['proc_open($c, [], $p, null, null);', true],
            'getenv()' => ['proc_open($c, [], $p, null, getenv());', true],
            'added to' => ['\proc_open($c, [], $p, null, ["A" => "1"] + getenv(),);', true],
            'merged' => ['proc_open($c, [], $p, null, array_merge(getenv(), ["A" => "1"]));', true],
            'the variables alone' => ['proc_open($c, [], $p, null, ["A" => "1"] + OfflineRun::variables());', true],
            'built above' => ['function f() { $env = getenv(); unset($env["A"]); $env["B"] = "{$x}("; proc_open($c, [], $p, null, $env); }', true],
            'built outside the closure' => ['function f() { $env = ["A" => "1"] + getenv(); $g = function () use ($env) { proc_open($c, [], $p, null, $env); }; }', true],
            'a property' => ['$s->environment = ["A" => "1"] + getenv(); proc_open($c, [], $p, $d, $s->environment);', true],
            'grown from itself' => ['function f($env) { $env = $env + ["A" => "1"] + getenv(); proc_open($c, [], $p, null, $env); }', true],
            'a method of that name' => ['$x->proc_open($c, [], $p, null, []);', true],
            'its own environment' => ['proc_open($c, [], $p, null, ["PATH" => getenv("PATH")]);', false],
            'an empty one' => ['proc_open($c, [], $p, null, []);', false],
            'by name' => ['proc_open($c, [], $p, env_vars: ["A" => "1"]);', false],
            'a parameter' => ['function f($env) { proc_open($c, [], $p, null, $env); }', false],
            'one of two assignments' => ['function f() { $env = getenv(); if ($a) { $env = ["A" => "1"]; } proc_open($c, [], $p, null, $env); }', false],
            'another function\'s' => ['function g() { $env = getenv(); } function f() { $env = []; proc_open($c, [], $p, null, $env); }', false],
            'getenv() inside a value' => ['proc_open($c, [], $p, null, ["A" => json_encode(getenv())]);', false],
            'filtered' => ['proc_open($c, [], $p, null, array_diff_key(getenv(), ["RES_OPTIONS" => 1]));', false],
            'unpacked' => ['proc_open(...$args);', false],
            'in capitals' => ['PROC_OPEN($c, [], $p, null, []);', false],
            'pcntl_exec' => ['pcntl_exec($c, [], ["A" => "1"]);', false],
        ];
    }

    /** @dataProvider processes */
    public function testTheScanReadsAnEnvironmentBackToWhereItWasBuilt(string $body, bool $runs): void
    {
        self::assertSame($runs, ProcessEnvironmentScan::read("<?php\n$body")['refused'] === []);
    }

    /** @return array<string, string> tracked or not, vendored packages aside */
    private static function testFiles(string ...$extensions): array
    {
        $root = SourceScan::repoRoot();
        $files = [];
        $tree = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            SourceScan::tree($root . '/tests'),
            static fn (\SplFileInfo $file): bool => $file->getFilename() !== 'node_modules'
        ));
        foreach ($tree as $file) {
            if ($file->isFile() && in_array($file->getExtension(), $extensions, true)) {
                $source = file_get_contents($file->getPathname());
                self::assertIsString($source);
                $files[substr($file->getPathname(), strlen($root) + 1)] = $source;
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }
}
