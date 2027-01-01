<?php

declare(strict_types=1);

namespace Prosper202\Backup;

use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookRefused;
use Prosper202\Http\CurlOptionRefused;
use Prosper202\Http\CurlOptions;
use Prosper202\Http\EgressProxy;
use Prosper202\Notifications\PostbackSender;

/**
 * Requests to one bucket of S3 or a service that speaks it, signed with AWS
 * Signature Version 4 and addressed by path (https://endpoint/bucket/key).
 * Every request's body is part of what is signed, so the service refuses one
 * that changed on the way.
 *
 * The endpoint goes through the outbound guard like any address typed into
 * Settings: https only, and a private address only where
 * P202_WEBHOOK_ALLOW_NETWORKS allows it. Messages carry the service's error
 * code, never its text, which can repeat the access key.
 */
final class S3Client
{
    private const TIMEOUT = 900;
    private const LOW_SPEED_LIMIT = 1024;
    private const LOW_SPEED_TIME = 60;
    private const MAX_ANSWER = 1048576;
    private const ATTEMPTS = 3;

    /**
     * @param string|null $allowNetworks the guard's allowlist; null reads the operator's
     * @param string|null $caFile a CA for a test's endpoint
     */
    public function __construct(
        public readonly string $endpoint,
        public readonly string $region,
        public readonly string $bucket,
        #[\SensitiveParameter] private readonly string $accessKey,
        #[\SensitiveParameter] private readonly string $secretKey,
        private readonly ?string $allowNetworks = null,
        private readonly ?string $caFile = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['endpoint' => $this->endpoint, 'region' => $this->region, 'bucket' => $this->bucket];
    }

    /**
     * One request, tried again when the service or the network failed.
     *
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @param list<int> $expected
     * @return array{status: int, headers: array<string, string>, body: string}
     * @throws BackupFailed for any other answer
     */
    public function send(
        string $method,
        string $key,
        array $query,
        string $body,
        array $headers,
        string $doing,
        array $expected = [200]
    ): array {
        $why = '';
        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            if ($attempt > 1) {
                sleep($attempt - 1);
            }
            $answer = $this->once($method, $key, $query, $body, $headers, time());
            if ($answer['error'] !== null) {
                $why = $answer['error'];
                continue;
            }
            if (in_array($answer['status'], $expected, true)) {
                return ['status' => $answer['status'], 'headers' => $answer['headers'], 'body' => $answer['body']];
            }
            $code = preg_match('#<Code>([A-Za-z0-9.]{1,64})</Code>#', $answer['body'], $m) === 1 ? ' ' . $m[1] : '';
            $why = 'it answered ' . $answer['status'] . $code . self::advice($answer['status'], $code);
            if ($answer['status'] < 500 && $answer['status'] !== 429) {
                break;
            }
        }
        throw new BackupFailed($doing . ' on ' . $this->host() . ' failed: ' . $why . '.');
    }

    public function host(): string
    {
        return (string) parse_url($this->endpoint, PHP_URL_HOST);
    }

    /**
     * The signed headers of a request.
     *
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public function signed(
        string $method,
        string $path,
        array $query,
        array $headers,
        string $bodyHash,
        int $now
    ): array {
        $day = gmdate('Ymd', $now);
        $port = parse_url($this->endpoint, PHP_URL_PORT);
        $headers = array_change_key_case($headers) + [
            'host' => $this->host() . (is_int($port) && $port !== 443 ? ':' . $port : ''),
            'x-amz-content-sha256' => $bodyHash,
            'x-amz-date' => gmdate('Ymd\THis\Z', $now),
        ];
        ksort($headers);
        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= $name . ':' . trim($value) . "\n";
        }
        $names = implode(';', array_keys($headers));
        $scope = $day . '/' . $this->region . '/s3/aws4_request';
        $request = implode("\n", [$method, $path, self::queryString($query), $lines, $names, $bodyHash]);
        $toSign = "AWS4-HMAC-SHA256\n" . $headers['x-amz-date'] . "\n" . $scope . "\n" . hash('sha256', $request);
        $signing = 'AWS4' . $this->secretKey;
        foreach ([$day, $this->region, 's3', 'aws4_request', $toSign] as $part) {
            $signing = hash_hmac('sha256', $part, $signing, true);
        }
        $headers['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $this->accessKey . '/' . $scope
            . ', SignedHeaders=' . $names . ', Signature=' . bin2hex($signing);

        return $headers;
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string, error: string|null}
     */
    private function once(string $method, string $key, array $query, string $body, array $headers, int $now): array
    {
        $path = '/' . $this->bucket . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
        $url = $this->endpoint . $path . ($query === [] ? '' : '?' . self::queryString($query));
        $lines = ['Expect:'];
        foreach ($this->signed($method, $path, $query, $headers, hash('sha256', $body), $now) as $name => $value) {
            if ($name !== 'host') {
                $lines[] = $name . ': ' . $value;
            }
        }
        $pinned = $this->pinnedOptions($url);
        $failed = static fn (string $why): array => ['status' => 0, 'headers' => [], 'body' => '', 'error' => $why];
        $ch = curl_init();
        if ($ch === false) {
            return $failed('curl could not be started');
        }
        $status = 0;
        $answered = [];
        $text = '';
        $request = [
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $ch, string $line) use (&$status, &$answered): int {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                    $status = (int) $m[1];
                    $answered = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $answered[strtolower($name)] = trim($value);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $handle, string $data) use (&$text): int {
                $text .= $data;

                return strlen($text) > self::MAX_ANSWER ? 0 : strlen($data);
            },
            CURLOPT_HTTPHEADER => $lines,
        ];
        if ($method === 'HEAD') {
            $request[CURLOPT_NOBODY] = true;
        } elseif ($method !== 'GET') {
            $request[CURLOPT_CUSTOMREQUEST] = $method;
            $request[CURLOPT_POSTFIELDS] = $body;
        }
        try {
            CurlOptions::set($ch, $request);
            // Last, so nothing above can loosen the pin.
            CurlOptions::set($ch, $pinned);
        } catch (CurlOptionRefused $e) {
            curl_close($ch);

            return $failed($e->getMessage());
        }
        $done = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);
        if ($done === false) {
            return $failed($error !== '' ? $error : 'no answer');
        }

        return ['status' => $status, 'headers' => $answered, 'body' => $text, 'error' => null];
    }

    /**
     * @return array<int, mixed>
     * @throws BackupFailed when the guard refuses the endpoint
     */
    public function pinnedOptions(string $url): array
    {
        $timeout = self::TIMEOUT;
        $limits = [
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_LOW_SPEED_LIMIT => self::LOW_SPEED_LIMIT,
            CURLOPT_LOW_SPEED_TIME => self::LOW_SPEED_TIME,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'Prosper202-Backup',
        ];
        if ($this->caFile !== null) {
            $limits[CURLOPT_CAINFO] = $this->caFile;
        }
        try {
            $guard = new WebhookGuard(null, $this->allowNetworks);
            $proxy = EgressProxy::configured();
            $options = PostbackSender::curlOptions($guard->check($url), $timeout, $proxy);
        } catch (WebhookRefused $e) {
            // The URL in the guard's words carries the key's name and an upload id.
            throw new BackupFailed('The backup storage address was'
                . ' refused: ' . str_replace($url, $this->endpoint, $e->getMessage())
                . '. A server on a private network needs P202_WEBHOOK_ALLOW_NETWORKS in 202-config.php.');
        } catch (\UnexpectedValueException $e) {
            throw new BackupFailed('Nothing was sent to the backup storage: ' . $e->getMessage());
        }
        // The method is the request's.
        unset($options[CURLOPT_HTTPGET]);

        return array_replace($options, $limits);
    }

    /** @param array<string, string> $query */
    private static function queryString(array $query): string
    {
        ksort($query);
        $pairs = [];
        foreach ($query as $name => $value) {
            $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode($value);
        }

        return implode('&', $pairs);
    }

    private static function advice(int $status, string $code): string
    {
        return match (true) {
            $status === 403 => ': check the access key, its secret, and that it may write to the bucket',
            $status === 404 => ': check the bucket\'s name',
            in_array($status, [301, 307, 308], true), trim($code) === 'AuthorizationHeaderMalformed' =>
                ': check the region and the endpoint',
            default => '',
        };
    }
}
