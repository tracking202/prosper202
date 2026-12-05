<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

use Prosper202\Http\FixedHostRoute;

/**
 * HTTP transport to the shared benchmarks service (BENCHMARKS_API_URL,
 * defined in connect.php with an environment override). Every request is a
 * POST of a JSON body that carries the install's key, so the transport rules
 * are MessagingClient's (MessagingClient::transportOptions()): https only,
 * plain http only to loopback and never through a proxy, no redirects,
 * certificates checked. The contract is the shared benchmarks wire contract
 * (v2): success is 200 with ok:true, a failure a 4xx or 5xx status with
 * ok:false and the words; a 200 without ok:true is not read as success.
 */
final class BenchmarksClient
{
    public const DEFAULT_URL = 'https://my.tracking202.com/api/v3/benchmarks';

    private readonly string $baseUrl;
    /** @var array<int, mixed> */
    private readonly array $transport;

    /** @throws \RuntimeException when the URL would send the key in cleartext */
    public function __construct(?string $url = null, private readonly int $timeout = 15)
    {
        require_once dirname(__DIR__) . '/Messaging/MessagingClient.class.php';
        $configured = trim($url ?? (defined('BENCHMARKS_API_URL') ? (string) constant('BENCHMARKS_API_URL') : self::DEFAULT_URL));
        $transport = \MessagingClient::transportOptions($configured);
        if ($transport === null) {
            throw new \RuntimeException('BENCHMARKS_API_URL must be an https:// URL (http:// is allowed only for loopback);'
                . ' refusing to send the install key in cleartext.');
        }
        $this->baseUrl = rtrim($configured, '/');
        $this->transport = $transport;
    }

    public function contribute(string $body): ServiceAnswer
    {
        return $this->post('contribute', $body);
    }

    public function delete(string $body): ServiceAnswer
    {
        return $this->post('delete', $body);
    }

    public function read(string $body): ServiceAnswer
    {
        return $this->post('read', $body);
    }

    public function accepted(string $body): ServiceAnswer
    {
        return $this->post('accepted', $body);
    }

    /**
     * One POST, tried a second time only when nothing came back (every
     * endpoint is idempotent: a repeated contribution is already_stored, a
     * repeated delete deletes nothing more).
     */
    private function post(string $endpoint, string $body): ServiceAnswer
    {
        if (strlen($body) > PayloadBuilder::MAX_BODY_BYTES) {
            return ServiceAnswer::unreachable('the body is over the 64KB limit; not sent');
        }
        $answer = $this->request($this->baseUrl . '/' . $endpoint, $body);
        if ($answer->status === null) {
            $answer = $this->request($this->baseUrl . '/' . $endpoint, $body);
        }

        return $answer;
    }

    private function request(string $url, string $body): ServiceAnswer
    {
        $ch = curl_init();
        if ($ch === false) {
            return ServiceAnswer::unreachable('curl could not start');
        }
        // The transport options on the left: in `+` the left side wins, so
        // nothing listed here can replace them (CLAUDE.md #24).
        $response = FixedHostRoute::exec($ch, $this->transport + [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'Prosper202-Benchmarks/1.0',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
        ], 1024 * 1024);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if (!is_string($response) || $error !== '') {
            error_log('BenchmarksClient: ' . $url . ' not reached: ' . ($error !== '' ? $error : 'not sent'));

            return ServiceAnswer::unreachable('the service could not be reached' . ($error !== '' ? ': ' . $error : ''));
        }
        $json = json_decode($response, true);
        if (!is_array($json)) {
            return ServiceAnswer::unreachable('HTTP ' . $status . ' with an answer that is not JSON');
        }
        if ($status === 200 && ($json['ok'] ?? null) !== true) {
            // A failure inside a 200 breaks the contract; nothing is known to have landed.
            return ServiceAnswer::unreachable('HTTP 200 without ok:true');
        }
        if ($status !== 200 && ($status < 400 || $status > 599)) {
            return ServiceAnswer::unreachable('HTTP ' . $status . ' (a redirect or other answer is not followed)');
        }

        return ServiceAnswer::answered($status, $json);
    }
}
