<?php

declare(strict_types=1);

namespace Tests\Click;

/**
 * A stand-in for the operators' list hosts under `php -S` on a free loopback
 * port (as Tests\User\ExchangeRateStub is for the exchange-rate service): no
 * test asks a real operator. The router is written to a temporary
 * directory, never kept under tests/. Each request's path, method and
 * headers are logged. The answer for a path is set with answer(): a body
 * served as JSON with 200, or 'status:NNN', or 'redirect:<location>'.
 */
final class AssistantListStub
{
    private const ROUTER = <<<'PHP'
<?php

declare(strict_types=1);
$dir = (string) getenv('ASSISTANT_STUB_DIR');
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$headers = [];
foreach ($_SERVER as $name => $value) {
    if (str_starts_with($name, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = $value;
    }
}
file_put_contents($dir . '/requests.log', json_encode([
    'method' => $_SERVER['REQUEST_METHOD'], 'path' => $path, 'headers' => $headers,
]) . "\n", FILE_APPEND | LOCK_EX);
$answers = json_decode((string) @file_get_contents($dir . '/answers.json'), true);
$answer = is_array($answers) && isset($answers[$path]) ? (string) $answers[$path] : 'status:404';
if (str_starts_with($answer, 'status:')) {
    http_response_code((int) substr($answer, 7));
    exit;
}
if (str_starts_with($answer, 'redirect:')) {
    header('Location: ' . substr($answer, 9), true, 302);
    exit;
}
header('Content-Type: application/json');
echo $answer;
PHP;

    /** @var resource|null */
    private $proc = null;

    public readonly string $dir;
    public readonly string $origin;

    public function __construct()
    {
        $dir = sys_get_temp_dir() . '/assistant-stub-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0700)) {
            throw new \RuntimeException('could not make ' . $dir);
        }
        $this->dir = $dir;
        if (file_put_contents($dir . '/router.php', self::ROUTER) === false) {
            throw new \RuntimeException('could not write the router');
        }
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($probe === false) {
            throw new \RuntimeException("no free port: $errstr");
        }
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        fclose($probe);
        $this->origin = 'http://127.0.0.1:' . $port;
        $env = getenv();
        $env['ASSISTANT_STUB_DIR'] = $dir;
        $proc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/router.php'],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $dir . '/server.log', 'a'],
                2 => ['file', $dir . '/server.log', 'a'],
            ],
            $pipes,
            null,
            $env
        );
        if (!is_resource($proc)) {
            throw new \RuntimeException('the stub did not start');
        }
        $this->proc = $proc;
        for ($i = 0; $i < 100; $i++) {
            $up = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($up !== false) {
                fclose($up);

                return;
            }
            usleep(50000);
        }
        throw new \RuntimeException('the stub did not answer on ' . $this->origin);
    }

    /** @param array<string, string> $answers path => answer */
    public function answers(array $answers): void
    {
        file_put_contents($this->dir . '/answers.json', json_encode($answers));
        @unlink($this->dir . '/requests.log');
    }

    /** @return list<array{method: string, path: string, headers: array<string, string>}> */
    public function requests(): array
    {
        $log = @file_get_contents($this->dir . '/requests.log');
        if ($log === false || $log === '') {
            return [];
        }

        return array_map(static fn (string $line): array => json_decode($line, true), explode("\n", trim($log)));
    }

    public function stop(): void
    {
        if ($this->proc !== null) {
            proc_terminate($this->proc);
            proc_close($this->proc);
            $this->proc = null;
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }
}
