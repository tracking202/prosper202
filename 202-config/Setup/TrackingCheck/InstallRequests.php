<?php

declare(strict_types=1);

namespace Prosper202\Setup\TrackingCheck;

use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookRefused;
use Prosper202\Click\TrackingBaseUrl;
use Prosper202\Click\TrackingDomain;
use Prosper202\DataEngine\SelfCall;
use Prosper202\Http\CurlOptions;
use Prosper202\Http\EgressProxy;
use Prosper202\Notifications\PostbackSender;

/**
 * The tracking check's requests to this install's own endpoints. They go to
 * the account's stored tracking domain, held to WebhookGuard and pinned as a
 * postback is. When the domain is not set, is refused (a private address) or
 * does not answer this server, they go to the listener that served the
 * request (SelfCall's pin), and the answer says why. No redirect is followed.
 */
final class InstallRequests
{
    public const TIMEOUT = 10;
    public const CONNECT_TIMEOUT = 5;
    public const MAX_BODY = 16384;
    public const USER_AGENT = 'Mozilla/5.0 (compatible; Prosper202 tracking check)';

    /** @var callable(array<int, mixed>): array{status: int, location: ?string, body: string, error: ?string} */
    private $transport;
    private ?string $domainProblem = null;
    private bool $useListener;

    /**
     * @param string $storedDomain the account's user_tracking_domain, as stored
     * @param array<string, mixed> $server normally $_SERVER
     * @param (callable(array<int, mixed>): array{status: int, location: ?string, body: string, error: ?string})|null $transport
     */
    public function __construct(
        private readonly string $storedDomain,
        private readonly array $server,
        private readonly string $installRoot,
        private readonly ?WebhookGuard $guard = null,
        ?callable $transport = null,
    ) {
        $this->transport = $transport ?? self::curl(...);
        $this->useListener = TrackingDomain::normalize($storedDomain) === '';
    }

    /** The tracking domain as `host[:port]`, '' when the account has none. */
    public function domain(): string
    {
        return TrackingDomain::normalize($this->storedDomain);
    }

    /**
     * @param string $path from the install's directory, with no leading slash
     * @param string|null $cookie the `name=value` a visitor's browser would send
     */
    public function get(string $path, ?string $cookie = null): InstallAnswer
    {
        $sentCookie = $cookie === null ? [] : [CURLOPT_COOKIE => $cookie];
        if (!$this->useListener) {
            $answer = $this->byDomain($path, $sentCookie);
            if ($answer !== null) {
                return $answer;
            }
            $this->useListener = true;
        }
        $options = array_replace(SelfCall::curlOptions('', $this->server), [
            CURLOPT_URL => SelfCall::base('', $this->server, $this->installRoot) . $path,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_USERAGENT => self::USER_AGENT,
        ] + $sentCookie);
        $sent = ($this->transport)($options);

        return new InstallAnswer(
            $sent['status'],
            $sent['location'],
            $sent['body'],
            $sent['error'],
            InstallAnswer::BY_LISTENER,
            $this->domainProblem
        );
    }

    /**
     * The answer by the tracking domain, or null when this server could not reach it there.
     *
     * @param array<int, mixed> $sentCookie
     */
    private function byDomain(string $path, array $sentCookie): ?InstallAnswer
    {
        $url = TrackingBaseUrl::build($this->storedDomain, $this->server, $this->installRoot) . $path;
        try {
            $target = ($this->guard ?? new WebhookGuard())->checkPostback($url, microtime(true) + self::CONNECT_TIMEOUT);
            $proxy = EgressProxy::configured();
            $options = array_replace(
                PostbackSender::curlOptions($target, self::TIMEOUT, $proxy),
                [CURLOPT_USERAGENT => self::USER_AGENT] + $sentCookie
            );
        } catch (WebhookRefused | \UnexpectedValueException $e) {
            $this->domainProblem = $e->getMessage();

            return null;
        }
        $sent = ($this->transport)($options);
        if ($sent['error'] !== null) {
            $this->domainProblem = $sent['error'];

            return null;
        }

        return new InstallAnswer($sent['status'], $sent['location'], $sent['body'], null, InstallAnswer::BY_DOMAIN);
    }

    /**
     * @param array<int, mixed> $options
     * @return array{status: int, location: ?string, body: string, error: ?string}
     */
    private static function curl(array $options): array
    {
        $ch = curl_init();
        if ($ch === false) {
            return ['status' => 0, 'location' => null, 'body' => '', 'error' => 'curl could not be initialised'];
        }
        $body = '';
        $full = false;
        try {
            CurlOptions::set($ch, $options);
            CurlOptions::set($ch, [
                CURLOPT_WRITEFUNCTION => static function (\CurlHandle $ch, string $chunk) use (&$body, &$full): int {
                    $body .= $chunk;
                    if (strlen($body) > self::MAX_BODY) {
                        $body = substr($body, 0, self::MAX_BODY);
                        $full = true;

                        return 0;
                    }

                    return strlen($chunk);
                },
            ]);
        } catch (\Prosper202\Http\CurlOptionRefused $e) {
            return ['status' => 0, 'location' => null, 'body' => '', 'error' => $e->getMessage()];
        }
        $ok = curl_exec($ch);
        $location = curl_getinfo($ch, CURLINFO_REDIRECT_URL);

        return [
            'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'location' => is_string($location) && $location !== '' ? $location : null,
            'body' => $body,
            'error' => $ok === false && !$full ? curl_error($ch) : null,
        ];
    }
}
