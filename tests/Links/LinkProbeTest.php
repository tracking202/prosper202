<?php

declare(strict_types=1);

namespace Tests\Links;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Links\LinkAnswer;
use Prosper202\Links\LinkProbe;

/** One check of a link: what each answer says of it, and that an offer checked by connecting is sent no request. */
final class LinkProbeTest extends TestCase
{
    private const PUBLIC = '93.184.216.34';
    private const LOOPBACK = '127.0.0.0/8';

    /** @var list<array<int, mixed>> */
    private array $sent = [];

    /** @var list<array{resource, resource, string}> */
    private array $listeners = [];

    protected function tearDown(): void
    {
        foreach ($this->listeners as [$proc, $pipe, $script]) {
            fclose($pipe);
            proc_terminate($proc);
            proc_close($proc);
            unlink($script);
        }
        $this->listeners = [];
    }

    /** @param list<array<string, mixed>> $answers one per transfer, in order */
    private function probe(array $answers): LinkProbe
    {
        $guard = new WebhookGuard(static fn (string $host): array => str_starts_with($host, 'gone.') ? []
            : [str_starts_with($host, 'inside.') ? '10.0.0.5' : self::PUBLIC]);

        return new LinkProbe($guard, function (array $options) use (&$answers): array {
            $this->sent[] = $options;
            $next = array_shift($answers);
            self::assertIsArray($next, 'no more transfers were expected');

            return $next + [
                'status' => 200,
                'errno' => 0,
                'error' => null,
                'primary_ip' => self::PUBLIC,
                'redirect_url' => null,
            ];
        });
    }

    public function testAnOfferIsConnectedToAndNothingElse(): void
    {
        $answer = $this->probe([['status' => 0]])->connect('https://Net.example.com/c?s=[[subid]]');
        self::assertSame([LinkAnswer::OK, 'net.example.com answers', true, null], [
            $answer->status, strtolower($answer->detail), $answer->reached, $answer->httpStatus,
        ]);
        self::assertTrue($this->sent[0][CURLOPT_CONNECT_ONLY]);
        self::assertCount(1, $this->sent);
    }

    public function testAnOpenedLinkIsFollowedWithItsTokensFilled(): void
    {
        $answer = $this->probe([
            ['status' => 302, 'redirect_url' => 'https://shop.example.net/p?sub=p202check'],
            ['status' => 200],
        ])->open(' https://net.example.com/c path?s=[[subid]]&k=[[t202kw]] ');
        self::assertSame('https://net.example.com/c%20path?s=p202check&k=p202check', $this->sent[0][CURLOPT_URL]);
        self::assertArrayNotHasKey(CURLOPT_CONNECT_ONLY, $this->sent[0]);
        self::assertSame(
            [LinkAnswer::OK, 200, ['net.example.com', 'shop.example.net'], true],
            [$answer->status, $answer->httpStatus, $answer->hosts, $answer->kept]
        );
        $dropped = $this->probe([
            ['status' => 301, 'redirect_url' => 'https://shop.example.net/p'],
            [],
        ])->open('https://net.example.com/c?s=[[subid]]');
        self::assertFalse($dropped->kept);
        self::assertNull($this->probe([[]])->open('https://net.example.com/c')->kept, 'no values to keep');
    }

    /** @return iterable<string, array{array<string, mixed>, string, bool, bool}> answer, status, certain, reached */
    public static function answers(): iterable
    {
        yield 'not found' => [['status' => 404], LinkAnswer::DOWN, true, true];
        yield 'gone' => [['status' => 410], LinkAnswer::DOWN, true, true];
        yield 'a server error' => [['status' => 503], LinkAnswer::DOWN, false, true];
        yield 'refused to a robot' => [['status' => 403], LinkAnswer::UNKNOWN, false, true];
        yield 'too many requests' => [['status' => 429], LinkAnswer::UNKNOWN, false, true];
        yield 'a redirect to nowhere' => [['status' => 302], LinkAnswer::DOWN, true, true];
        yield 'too slow' => [
            ['status' => 0, 'errno' => CURLE_OPERATION_TIMEDOUT, 'error' => 'x'],
            LinkAnswer::DOWN,
            false,
            false,
        ];
        yield 'nothing listening' => [
            ['status' => 0, 'errno' => CURLE_COULDNT_CONNECT, 'error' => 'x'],
            LinkAnswer::DOWN,
            false,
            false,
        ];
        yield 'a bad certificate' => [['status' => 0, 'errno' => 60, 'error' => 'x'], LinkAnswer::DOWN, true, true];
        yield 'an answer from another address' => [['primary_ip' => '192.0.2.1'], LinkAnswer::UNKNOWN, false, false];
        yield 'a body cut at the cap' => [
            ['status' => 200, 'errno' => CURLE_WRITE_ERROR, 'error' => 'x'],
            LinkAnswer::OK,
            false,
            true,
        ];
    }

    /**
     * @dataProvider answers
     * @param array<string, mixed> $reply
     */
    public function testWhatEachAnswerSays(array $reply, string $status, bool $certain, bool $reached): void
    {
        $answer = $this->probe([$reply])->open('https://net.example.com/secret-key?k=1');
        self::assertSame(
            [$status, $certain, $reached],
            [$answer->status, $answer->certain, $answer->reached],
            $answer->detail
        );
        self::assertStringNotContainsString('secret-key', $answer->detail);
        self::assertStringEndsNotWith('.', $answer->detail);
    }

    public function testWhatCannotBeAskedIsNoVerdict(): void
    {
        foreach (
            [
            'https://inside.example.com/x' => 'inside.example.com',
            'https://[[c1]].example.com/' => 'filled in for each click',
            'ftp://net.example.com/' => 'http', 'not a url' => 'URL',
            ] as $url => $why
        ) {
            foreach (['open', 'connect'] as $how) {
                $answer = $this->probe([])->$how($url);
                self::assertSame(LinkAnswer::UNKNOWN, $answer->status, $url);
                self::assertStringContainsString($why, $answer->detail);
                self::assertStringNotContainsString('landing page', $answer->detail);
            }
        }
        $gone = $this->probe([])->connect('https://gone.example.com/');
        self::assertSame(
            [LinkAnswer::DOWN, false, 'gone.example.com could not be looked up'],
            [$gone->status, $gone->reached, $gone->detail]
        );
        $later = $this->probe([[
            'status' => 302,
            'redirect_url' => 'https://gone.example.com/',
        ]])->open('https://net.example.com/');
        self::assertSame(
            [LinkAnswer::DOWN, true, 'gone.example.com, where it redirects, could not be looked up'],
            [$later->status, $later->reached, $later->detail]
        );
        $inside = $this->probe([[
            'status' => 302,
            'redirect_url' => 'http://inside.example.com/',
        ]])->open('https://net.example.com/');
        self::assertSame(LinkAnswer::UNKNOWN, $inside->status, 'a redirect inward is not followed');
        self::assertCount(2, $this->sent);
    }

    public function testRedirectsStopAfterTheLimit(): void
    {
        $answer = $this->probe(array_fill(
            0,
            11,
            ['status' => 302, 'redirect_url' => 'https://net.example.com/']
        ))->open('https://net.example.com/');
        self::assertSame([LinkAnswer::DOWN, 'it redirects more than 10 times'], [$answer->status, $answer->detail]);
        self::assertCount(11, $this->sent);
    }

    /**
     * A listener on 127.0.0.1 taking one connection, which prints what it was sent.
     *
     * @return array{int, resource}
     */
    private function listen(bool $tls): array
    {
        $script = tempnam(sys_get_temp_dir(), 'p202link');
        self::assertIsString($script);
        file_put_contents($script, <<<'PHP'
<?php
$context = stream_context_create();
if ($argv[1] === 'tls') {
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    $csr = openssl_csr_new(['commonName' => 'offer.example.com'], $key);
    openssl_x509_export(openssl_csr_sign($csr, null, $key, 1), $cert);
    openssl_pkey_export($key, $pem);
    file_put_contents($argv[0] . '.pem', $cert . $pem);
    stream_context_set_option($context, 'ssl', 'local_cert', $argv[0] . '.pem');
}
$server = stream_socket_server('tcp://127.0.0.1:0', $no, $why, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1), "\n";
$conn = stream_socket_accept($server, 20);
if ($argv[1] === 'tls') {
    @stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
    unlink($argv[0] . '.pem');
}
stream_set_timeout($conn, 3);
$got = (string) fread($conn, 4096);
if ($got !== '') { fwrite($conn, "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"); }
echo strlen($got), "\n";
PHP);
        $proc = proc_open(
            [PHP_BINARY, $script, $tls ? 'tls' : 'plain'],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        $port = trim((string) fgets($pipes[1]));
        $this->listeners[] = [$proc, $pipes[1], $script];
        self::assertTrue(ctype_digit($port), 'the listener started');

        return [(int) $port, $pipes[1]];
    }

    private static function real(): LinkProbe
    {
        return new LinkProbe(new WebhookGuard(
            static fn (string $host): array => $host === 'offer.example.com' ? ['127.0.0.1'] : [],
            self::LOOPBACK
        ));
    }

    public function testTheRealConnectionSendsTheOfferNothing(): void
    {
        [$port, $said] = $this->listen(false);
        $answer = self::real()->connect('http://offer.example.com:' . $port . '/click?id=1');
        self::assertSame(LinkAnswer::OK, $answer->status, $answer->detail);
        self::assertSame('0', trim((string) fgets($said)), 'no byte reached the offer');

        [$port, $said] = $this->listen(false);
        $answer = self::real()->open('http://offer.example.com:' . $port . '/click?id=1');
        self::assertSame([LinkAnswer::DOWN, 404], [$answer->status, $answer->httpStatus], $answer->detail);
        self::assertGreaterThan(20, (int) fgets($said));
    }

    public function testTheRealConnectionChecksTheCertificateAndFindsAClosedPort(): void
    {
        [$port] = $this->listen(true);
        $answer = self::real()->connect('https://offer.example.com:' . $port . '/');
        self::assertSame(
            [LinkAnswer::DOWN, true, true],
            [$answer->status, $answer->certain, $answer->reached],
            $answer->detail
        );
        self::assertStringContainsString('certificate', $answer->detail);

        $closed = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($closed);
        $free = substr((string) strrchr((string) stream_socket_get_name($closed, false), ':'), 1);
        fclose($closed);
        $answer = self::real()->connect('http://offer.example.com:' . $free . '/');
        self::assertSame(
            [LinkAnswer::DOWN, false, false],
            [$answer->status, $answer->certain, $answer->reached],
            $answer->detail
        );
    }
}
