<?php

declare(strict_types=1);

/**
 * How much longer the candidate keeps a visitor or a pixel waiting than the
 * base does, measured in turns on one machine. Run by tests/live/hot-path.sh;
 * tests/live/README.md says how to read it.
 *
 *   php latency.php --base=REF|DIR --candidate=DIR|REF [--samples=N] [--only=dl.php]
 *
 * 0: every script is within its budget. 1: one is over. 2: it did not run, or
 * the machine is too noisy to tell.
 */

namespace HotPath;

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (\PHP_SAPI !== 'cli') {
    \http_response_code(404);
    exit;
}

require __DIR__ . '/lib.php';
require __DIR__ . '/traffic.php';

/** What the candidate may add to the 99th percentile, in ms: a redirect, and a pixel or postback. */
const REDIRECT_BUDGET = 5.0;
const PIXEL_BUDGET = 10.0;

/** One copy of the code behind something that runs it. Answers how long the visitor waited, in ms. */
interface Server
{
    /** @param array<string, string> $headers */
    public function request(string $target, array $headers): float;

    public function stop(): void;
}

/** `php -S`: what the script does after the redirect is part of the wait. */
final class BuiltIn implements Server
{
    public function __construct(private readonly Tree $tree)
    {
        $tree->serve();
    }

    public function request(string $target, array $headers): float
    {
        $flight = new Flight();
        $flight->send(0, $this->tree->port(), wire('GET', $target, $headers));
        if (!$flight->wait(30) || ($flight->answers[0] ?? null) === null || $flight->answers[0]->status >= 400) {
            throw new CannotRun("{$this->tree->name} answered $target with " . ($flight->answers[0]->status ?? 'nothing') . ': '
                . $this->tree->tail($this->tree->log));
        }

        return $flight->answers[0]->total * 1000;
    }

    public function stop(): void
    {
        $this->tree->stop();
    }
}

/** PHP-FPM with one worker, spoken to as a web server does: fastcgi_finish_request() ends the visitor's wait. */
final class Fpm implements Server
{
    private readonly string $socket;
    /** @var resource */
    private $process;

    public function __construct(private readonly Tree $tree, string $binary)
    {
        $this->socket = "$tree->dir.sock";
        $environment = $tree->environment();
        file_put_contents("$tree->dir/hot-path-idle.php", '<?php');
        $config = "[global]\nerror_log = $tree->dir.access\ndaemonize = no\n[p202]\nlisten = $this->socket\npm = static\npm.max_children = 1\n"
            . "clear_env = no\ncatch_workers_output = yes\nphp_admin_value[error_log] = $tree->log\nphp_admin_flag[display_errors] = off\n"
            . "php_admin_flag[log_errors] = on\nphp_admin_value[memory_limit] = 128M\n";
        $root = function_exists('posix_geteuid') && posix_geteuid() === 0;
        file_put_contents("$tree->dir.fpm.conf", $config . ($root ? "user = root\ngroup = root\n" : ''));
        @unlink($this->socket);
        $process = proc_open(['setpriv', '--pdeathsig', 'TERM', $binary, '-F', '-y', "$tree->dir.fpm.conf", '-d', 'opcache.enable=1', ...($root ? ['-R'] : [])],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', "$tree->dir.access", 'a']], $pipes, $tree->dir, $environment + getenv());
        if ($process === false) {
            throw new CannotRun("could not start $binary");
        }
        $this->process = $process;
        for ($i = 0; !file_exists($this->socket); $i++) {
            if ($i > 100) {
                throw new CannotRun("$binary did not start: " . $tree->tail("$tree->dir.access"));
            }
            usleep(50_000);
        }
    }

    public function request(string $target, array $headers): float
    {
        [$took, $out] = $this->ask($target, $headers);
        if (preg_match('/^Status: ([45]\d\d.*)/m', $out, $m) === 1) {
            throw new CannotRun("{$this->tree->name} answered $target with $m[1]: " . $this->tree->tail($this->tree->log));
        }
        // The one worker takes this only when it is done with what it left for after the answer.
        $this->ask('/hot-path-idle.php', []);

        return $took;
    }

    /** @return array{float, string} */
    private function ask(string $target, array $headers): array
    {
        [$path, $query] = explode('?', $target, 2) + ['', ''];
        $params = ['REQUEST_METHOD' => 'GET', 'SCRIPT_FILENAME' => $this->tree->dir . $path, 'SCRIPT_NAME' => $path, 'PHP_SELF' => $path,
            'REQUEST_URI' => $target, 'QUERY_STRING' => $query, 'DOCUMENT_ROOT' => $this->tree->dir, 'SERVER_PROTOCOL' => 'HTTP/1.1',
            'GATEWAY_INTERFACE' => 'CGI/1.1', 'REMOTE_ADDR' => '127.0.0.1', 'SERVER_NAME' => HOST, 'SERVER_PORT' => '80', 'HTTP_HOST' => HOST];
        foreach ($headers as $name => $value) {
            $params['HTTP_' . strtoupper(strtr($name, '-', '_'))] = $value;
        }
        $length = static fn (string $s): string => strlen($s) < 128 ? chr(strlen($s)) : pack('N', strlen($s) | 0x80000000);
        $pairs = '';
        foreach ($params as $name => $value) {
            $pairs .= $length($name) . $length($value) . $name . $value;
        }
        $record = static fn (int $type, string $content): string => pack('CCnnCC', 1, $type, 1, strlen($content), 0, 0) . $content;
        $wire = $record(1, pack('nCx5', 1, 0)) . $record(4, $pairs) . $record(4, '') . $record(5, '');

        $started = hrtime(true);
        $socket = stream_socket_client("unix://$this->socket", $code, $error, 10);
        if ($socket === false || fwrite($socket, $wire) !== strlen($wire)) {
            throw new CannotRun("could not reach PHP-FPM: $error");
        }
        stream_set_timeout($socket, 30);
        $out = '';
        while (true) {
            $head = (string) stream_get_contents($socket, 8);
            if (strlen($head) !== 8) {
                throw new CannotRun("PHP-FPM ended $target without an answer: " . $this->tree->tail($this->tree->log));
            }
            ['type' => $type, 'length' => $size, 'padding' => $padding] = unpack('Cversion/Ctype/nid/nlength/Cpadding', $head);
            $content = $size + $padding > 0 ? (string) stream_get_contents($socket, $size + $padding) : '';
            if ($type === 6) {
                $out .= substr($content, 0, $size);
            } elseif ($type === 3) {
                break;
            }
        }
        $took = (hrtime(true) - $started) / 1e6;
        fclose($socket);

        return [$took, $out];
    }

    public function stop(): void
    {
        // The master ends its worker on SIGTERM; a killed master would leave it.
        proc_terminate($this->process);
        proc_close($this->process);
        $this->tree->stop();
    }
}

final class Latency
{
    private int $n = 0;

    /** @param array<string, Server> $arms 'base', 'again' (the base a second time) and 'candidate' */
    public function __construct(private readonly array $arms, private readonly array $trees)
    {
    }

    /** @return array<string, array{float, \Closure(Tree): string}> script => its budget and the request each arm gets, about its own clicks */
    private static function scripts(): array
    {
        $id = Traffic::publicId(...);
        $values = '&t202kw=k&c1=a&c2=b&utm_source=s&gclid=G{n}&adset=z';
        $last = static fn (Tree $tree, string $column): string => (string) $tree->db()
            ->query("SELECT $column FROM 202_clicks_record ORDER BY click_id DESC LIMIT 1")->fetch_row()[0];
        $dl = "/tracking202/redirect/dl.php?t202id={$id(Traffic::DIRECT['plain'])}$values";
        $simple = "/tracking202/static/record_simple.php?lpip={$id(Traffic::LANDING['simple'])}&t202id={$id(Traffic::PAGE['simple'])}$values";
        $advanced = "/tracking202/static/record_adv.php?lpip={$id(Traffic::ADVANCED['advanced'])}&t202id={$id(Traffic::PAGE['advanced'])}$values";

        // Each after the one that records the click it is about.
        return [
            'dl.php' => [REDIRECT_BUDGET, static fn (): string => $dl],
            'gpb.php' => [PIXEL_BUDGET, static fn (Tree $t): string => "/tracking202/static/gpb.php?subid={$last($t, 'click_id')}&amount=5&t202txid=P{n}"],
            'gpx.php' => [PIXEL_BUDGET, static fn (Tree $t): string => "/tracking202/static/gpx.php?subid={$last($t, 'click_id')}&amount=5&t202txid=X{n}"],
            'upx.php' => [PIXEL_BUDGET, static fn (Tree $t): string => "/tracking202/static/upx.php?subid={$last($t, 'click_id')}&amount=5&t202txid=U{n}"],
            'dl.php, cloaked' => [REDIRECT_BUDGET, static fn (): string => "/tracking202/redirect/dl.php?t202id={$id(Traffic::DIRECT['cloaked'])}$values"],
            'pci.php' => [REDIRECT_BUDGET, static fn (Tree $t): string => "/tracking202/redirect/pci.php?pci={$last($t, 'click_id_public')}"],
            'rtr.php' => [REDIRECT_BUDGET, static fn (): string => "/tracking202/redirect/rtr.php?t202id={$id(Traffic::REDIRECTOR['rules'])}$values"],
            'record_simple.php' => [PIXEL_BUDGET, static fn (): string => $simple],
            'lp.php' => [REDIRECT_BUDGET, static fn (): string => "/tracking202/redirect/lp.php?lpip={$id(Traffic::LANDING['simple'])}"],
            'record_adv.php' => [PIXEL_BUDGET, static fn (): string => $advanced],
            'off.php' => [REDIRECT_BUDGET, static fn (Tree $t): string => "/tracking202/redirect/off.php?acip={$id(Traffic::OFFER['plain'])}&pci={$last($t, 'click_id_public')}"],
        ];
    }

    /** @return array<string, array<string, list<float>>> script => arm => ms, the same place in each list measured together */
    public function measure(int $samples): array
    {
        $took = [];
        $warm = max(5, intdiv($samples, 10));
        for ($round = -$warm; $round < $samples; $round++) {
            foreach (self::scripts() as $script => [, $target]) {
                $this->n++;
                $headers = ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                    'X-Forwarded-For' => '198.' . (18 + intdiv($this->n, 62_500) % 2) . '.' . intdiv($this->n, 250) % 250 . '.' . ($this->n % 250 + 1)];
                $order = array_keys($this->arms);
                shuffle($order);
                foreach ($order as $arm) {
                    $path = str_replace('{n}', (string) $this->n, $target($this->trees[$arm]));
                    $ms = $this->arms[$arm]->request($path, $headers);
                    if ($round >= 0) {
                        $took[$script][$arm][] = $ms;
                    }
                }
            }
            if ($round > 0 && $round % 100 === 0) {
                say("  $round of $samples rounds");
            }
        }

        return $took;
    }

    public static function budget(string $script): float
    {
        return self::scripts()[$script][0];
    }

    /** @param list<float> $of */
    public static function percentile(array $of, float $p): float
    {
        sort($of);

        return $of[max(0, (int) ceil($p * count($of)) - 1)];
    }

    /**
     * The 95% interval of how far $b's percentile is above $a's: rounds drawn
     * again at random, whole, so what slowed one round slows both.
     *
     * @return array{float, float}
     */
    public static function interval(array $a, array $b, float $p, int $draws = 1000): array
    {
        $apart = [];
        for ($d = 0, $last = count($a) - 1; $d < $draws; $d++) {
            $x = $y = [];
            for ($i = 0; $i <= $last; $i++) {
                $at = mt_rand(0, $last);
                $x[] = $a[$at];
                $y[] = $b[$at];
            }
            $apart[] = self::percentile($y, $p) - self::percentile($x, $p);
        }
        sort($apart);

        return [$apart[(int) ($draws * 0.025)], $apart[(int) ($draws * 0.975)]];
    }

    /** Within only when the whole interval is, over only when none of it is, and neither when two runs of the base disagree by the budget. */
    public static function verdict(array $interval, array $noise, float $budget): string
    {
        return match (true) {
            max(abs($noise[0]), abs($noise[1])) >= $budget => 'cannot tell',
            $interval[1] <= $budget => 'within',
            $interval[0] > $budget => 'OVER',
            default => 'cannot tell',
        };
    }
}

/** The verdict against made-up times: a slower candidate, an equal one, and a machine whose noise hides both. */
function prove(): int
{
    mt_srand(202);
    $times = static fn (float $added, float $spread): array => array_map(
        static fn (): float => 20.0 + $added + mt_rand(0, 1000) / 1000 * $spread,
        range(1, 500)
    );
    $failed = 0;
    foreach ([['20 ms slower', 20.0, 3.0, 'OVER'], ['as fast', 0.0, 3.0, 'within'], ['20 ms slower for one request in 25', null, 3.0, 'OVER']] as
        [$what, $added, $spread, $expected]) {
        $base = $times(0.0, $spread);
        $candidate = $added !== null ? $times($added, $spread)
            : array_map(static fn (float $ms, int $i): float => $ms + ($i % 25 === 0 ? 20.0 : 0.0), $times(0.0, $spread), range(1, 500));
        $verdict = Latency::verdict(Latency::interval($base, $candidate, 0.99), Latency::interval($base, $times(0.0, $spread), 0.99), REDIRECT_BUDGET);
        say(($verdict === $expected ? 'proven      ' : 'NOT PROVEN  ') . "$what reads as $verdict");
        $failed += $verdict === $expected ? 0 : 1;
    }
    $rough = static fn (): array => array_map(static fn (float $ms): float => $ms + (mt_rand(1, 60) === 1 ? mt_rand(10, 200) : 0), $times(0.0, 3.0));
    $base = $rough();
    $verdict = Latency::verdict(Latency::interval($base, $rough(), 0.99), Latency::interval($base, $rough(), 0.99), REDIRECT_BUDGET);
    say(($verdict === 'cannot tell' ? 'proven      ' : 'NOT PROVEN  ') . "an equal one on a machine that stalls reads as $verdict");

    return $failed + ($verdict === 'cannot tell' ? 0 : 1) === 0 ? 0 : 1;
}

$options = getopt('', ['base:', 'candidate:', 'samples:', 'repo:', 'work:', 'prove']);
if (isset($options['prove'])) {
    exit(prove());
}
$samples = max(20, (int) ($options['samples'] ?? 500));
$binary = getenv('P202_PHP_FPM') ?: trim((string) shell_exec('command -v php-fpm' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ' || command -v php-fpm'));
$arms = $trees = [];
$claimed = null;
try {
    $claimed = claim();
    foreach (['base' => 'base', 'again' => 'base', 'candidate' => 'candidate'] as $arm => $from) {
        $trees[$arm] = (new Tree((string) $options['work'], 'l' . $arm[0]))->copyCode((string) $options[$from], (string) $options['repo']);
        $trees[$arm]->install(false);
        $arms[$arm] = $binary === '' ? new BuiltIn($trees[$arm]) : new Fpm($trees[$arm], $binary);
    }
    say($binary === ''
        ? 'No php-fpm here (P202_PHP_FPM names one), so php -S: a redirect\'s time includes the click written after it, which a visitor on PHP-FPM does not wait for.'
        : "Served by $binary, one worker each: the time is until the visitor has the answer.");
    say(sprintf('%d rounds; load %s on %d processors', $samples, implode(' ', array_map(static fn (float $l): string => sprintf('%.1f', $l),
        sys_getloadavg() ?: [])), (int) trim((string) shell_exec('nproc'))));
    $took = (new Latency($arms, $trees))->measure($samples);

    say(sprintf("\n%-18s %17s %17s  %-26s %-20s %6s", 'ms', 'base p50 / p99', 'cand. p50 / p99', 'p99 added (95% interval)', 'base against itself', 'budget'));
    $verdicts = [];
    foreach ($took as $script => ['base' => $base, 'again' => $again, 'candidate' => $candidate]) {
        $budget = Latency::budget($script);
        $noise = Latency::interval($base, $again, 0.99);
        $interval = Latency::interval($base, $candidate, 0.99);
        $verdicts[$script] = Latency::verdict($interval, $noise, $budget);
        $two = static fn (array $of): string => sprintf('%.1f / %.1f', Latency::percentile($of, 0.5), Latency::percentile($of, 0.99));
        say(sprintf('%-18s %17s %17s  %+.1f (%+.1f to %+.1f)%s %+.1f to %+.1f%s %5.0f  %s', $script, $two($base), $two($candidate),
            Latency::percentile($candidate, 0.99) - Latency::percentile($base, 0.99), $interval[0], $interval[1], '   ', $noise[0], $noise[1], '   ',
            $budget, $verdicts[$script]));
    }
    say('');
    $over = array_keys($verdicts, 'OVER', true);
    $unknown = array_keys($verdicts, 'cannot tell', true);
    if ($over !== []) {
        say('Over budget: ' . implode('; ', $over));
    }
    if ($unknown !== []) {
        say('This machine cannot tell for: ' . implode('; ', $unknown) . '. Its noise is as large as the budget: use a quiet machine, or more --samples.');
    }
    say('These are differences between two trees on this machine, not how fast the product is.');
    $code = $over !== [] ? 1 : ($unknown !== [] ? 2 : 0);
} catch (CannotRun | \mysqli_sql_exception $e) {
    fwrite(STDERR, 'The latency run did not finish: ' . $e->getMessage() . "\n");
    $code = 2;
} finally {
    foreach ($trees as $arm => $tree) {
        isset($arms[$arm]) ? $arms[$arm]->stop() : $tree->stop();
    }
}
exit($code);
