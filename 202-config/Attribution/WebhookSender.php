<?php

declare(strict_types=1);

namespace Prosper202\Attribution;

use Prosper202\Http\EgressProxy;
use Prosper202\Http\RetryAfter;
use Prosper202\Webhooks\StandardWebhook;

/**
 * Sends one export to its webhook, safely (plan §6.3 "Exports", §7.1), one
 * LTV webhook delivery (Ltv\DeliverySender) and one Slack notice
 * (Notifications\SlackWebhook, with a shorter timeout): all go through post().
 *
 * The URL is checked again here, at send time, by WebhookGuard — which
 * resolves the host and checks every address — and the connection is then
 * made to the address the guard approved, with the host pinned through
 * CURLOPT_RESOLVE, or tunnelled to it through the operator's egress proxy
 * (Http\EgressProxy::routeOptions()), so a DNS answer that changes after
 * the check cannot move the request. TLS is verified against the host
 * name, as a browser would. Nothing else is left to the environment either:
 * no proxy but that one (an inherited https_proxy would resolve the name
 * itself and undo the pin),
 * https only, redirects never followed, a connect and a total timeout, a
 * cap on the body sent and on the response read.
 *
 * After the transfer, the address curl actually connected to is compared
 * with the pinned one (the proxy's, through a proxy written as an address);
 * a difference is reported as a failure, because it would mean the pin did
 * not hold.
 *
 * The body is the export's CSV, signed the Standard Webhooks way
 * (StandardWebhook::headers(): webhook-id, webhook-timestamp,
 * webhook-signature), which a receiver checks with a library and which
 * refuses a timestamp more than a few minutes old, so a captured request
 * cannot be replayed; and, through StandardWebhook::LEGACY_SIGNATURE_LAST_RELEASE,
 * as before 1.9.81: `X-P202-Signature: sha256=<hex>`, the HMAC-SHA256 of
 * "<X-P202-Timestamp>.<body>" under the export's secret.
 *
 * @phpstan-type Posted array{
 *     refused: string|null, retryable: bool, strayed: string|null, pinned: string, status: int,
 *     error: string|null, location: string|null, body: string, retry_after: string|null
 * }
 */
final class WebhookSender
{
    public const CONNECT_TIMEOUT = 5;
    public const TIMEOUT = 15;
    /** Largest body sent; a larger export is downloaded instead. */
    public const MAX_BODY_BYTES = 5 * 1024 * 1024;
    /** Response bytes read before the transfer is cut off. */
    public const MAX_RESPONSE_BYTES = 65536;
    /** Response bytes kept: an LTV delivery's log stores them; an export's error quotes the first 300 characters. */
    private const KEEP_RESPONSE_BYTES = 1000;
    /** Largest answer read() keeps whole: a page of an API's list. */
    public const MAX_READ_BYTES = 2 * 1024 * 1024;
    private const MESSAGE_RESPONSE_CHARS = 300;

    private ?WebhookGuard $guard;
    private bool $ownTransport;
    /** @var callable(array<int, mixed>): array{status: int, error: string|null, primary_ip: string|null, location: string|null, body: string, retry_after?: string|null} */
    private $transport;

    /**
     * @param (callable(array<int, mixed>): array{status: int, error: string|null, primary_ip: string|null, location: string|null, body: string, retry_after?: string|null})|null $transport
     */
    public function __construct(?WebhookGuard $guard = null, ?callable $transport = null)
    {
        // Built at send time when not given: a malformed operator allowlist
        // must fail the webhook deliveries (loudly, per job), not the
        // construction of every export run.
        $this->guard = $guard;
        $this->transport = $transport ?? [self::class, 'curlTransport'];
        $this->ownTransport = $transport === null;
    }

    public static function signature(string $secret, int $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /**
     * An export's webhook-id: the same on every attempt at one job, and
     * another job's (on this install or another) never, since it is derived
     * under the job's own secret.
     */
    public static function exportMessageId(string $secret, int $exportId): string
    {
        return 'msg_export_' . $exportId . '_'
            . substr(hash_hmac('sha256', 'p202-export-message:' . $exportId, $secret), 0, 24);
    }

    /**
     * Deliver the body. Never throws for a delivery failure: the result says
     * what happened, and whether trying again could change it.
     */
    public function send(string $url, string $secret, string $body, int $exportId, int $attempt, ?int $timestamp = null): WebhookResult
    {
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return WebhookResult::failed(null, 'The export is ' . strlen($body) . ' bytes, more than the '
                . self::MAX_BODY_BYTES . ' a webhook carries; download it instead.', false);
        }

        $timestamp ??= time();
        try {
            $standard = StandardWebhook::headers([$secret], self::exportMessageId($secret, $exportId), $timestamp, $body);
        } catch (\InvalidArgumentException $e) {
            // A secret no receiver's library could check against (a whsec_
            // secret that is not base64) is not sent with a signature that
            // cannot match; trying again cannot change it.
            return WebhookResult::failed(null, 'Not sent: the export\'s webhook secret cannot sign: '
                . $e->getMessage() . '.', false);
        }
        $headers = [
            'Content-Type: text/csv; charset=utf-8',
            'User-Agent: Prosper202-Webhook/1',
            'X-P202-Event: attribution.export.completed',
            'X-P202-Export-Id: ' . $exportId,
            'X-P202-Delivery-Attempt: ' . $attempt,
            'X-P202-Timestamp: ' . $timestamp,
            'X-P202-Signature: ' . self::signature($secret, $timestamp, $body),
            ...$standard,
            // No "Expect: 100-continue" round trip.
            'Expect:',
        ];

        $response = $this->post($url, $body, $headers);
        if ($response['refused'] !== null) {
            // A host that did not resolve this time, or an allowlist or egress
            // proxy that does not parse, may be fine on a later run; a refused
            // address is not.
            return WebhookResult::failed(null, 'Not sent: ' . $response['refused'], $response['retryable']);
        }
        $status = $response['status'];

        if ($response['strayed'] !== null) {
            return WebhookResult::failed($status ?: null, 'The connection went to ' . $response['strayed']
                . ' instead of the checked address ' . $response['pinned'] . '; treated as not delivered.', false);
        }
        if ($response['error'] !== null && $status === 0) {
            return WebhookResult::failed(null, 'Not delivered: ' . $response['error'], true);
        }
        if ($status >= 300 && $status < 400) {
            return WebhookResult::failed($status, 'The receiver answered ' . $status . ' (a redirect'
                . ($response['location'] !== null ? ' to ' . mb_substr($response['location'], 0, 200) : '')
                . '). Redirects are not followed; point the webhook at the final URL.', false);
        }
        if ($status >= 200 && $status < 300) {
            return WebhookResult::delivered($status);
        }

        $snippet = trim(mb_substr(
            (string) preg_replace('/\s+/', ' ', $response['body']),
            0,
            self::MESSAGE_RESPONSE_CHARS
        ));

        return WebhookResult::failed(
            $status ?: null,
            'The receiver answered ' . $status . ($snippet !== '' ? ': ' . $snippet : '') . '.',
            $status >= 500 || $status === 408 || $status === 429,
            RetryAfter::seconds($response['retry_after'], time())
        );
    }

    /**
     * POST a body to a webhook URL, the one way this server does it (an
     * export through send(), an LTV delivery through Ltv\DeliverySender, a
     * Slack notice through Notifications\SlackWebhook):
     * WebhookGuard::check() at the moment of sending, the request made with
     * curlOptions() (pinned, through no proxy but the egress proxy, https only, no redirects, TLS
     * verified, timed out), at most MAX_BODY_BYTES sent and
     * MAX_RESPONSE_BYTES read, and the address curl connected to compared
     * with the pin. What the receiver's answer means is the caller's.
     *
     * refused is why nothing was sent; strayed is the address the
     * connection went to when it was not the pinned one.
     *
     * @param list<string> $headers
     * @param list<int> $ports the ports the URL may name (WebhookGuard::check()), any when empty
     * @param int $timeout seconds the request may take, the host's lookup included, at most TIMEOUT
     *        (a Slack notice's is shorter)
     * @return Posted
     */
    public function post(
        string $url,
        string $body,
        array $headers,
        array $ports = [],
        int $timeout = self::TIMEOUT,
        ?\Closure $beforeTransport = null,
    ): array {
        return $this->request($url, $body, $headers, $ports, $timeout, null, $beforeTransport);
    }

    /**
     * A request to an API whose answer is the point (a list a setup page
     * shows): a POST of $body, or a GET when it is null, made exactly as
     * post() makes one, with the answer kept whole up to MAX_READ_BYTES. A
     * longer answer is cut off there, which `error` then says.
     *
     * @param list<string> $headers
     * @param list<int> $ports
     * @return Posted
     */
    public function read(string $url, ?string $body, array $headers, array $ports = []): array
    {
        return $this->request($url, $body, $headers, $ports, self::TIMEOUT, self::MAX_READ_BYTES);
    }

    /**
     * @param list<string> $headers
     * @param list<int> $ports
     * @param int|null $keep answer bytes read and kept (read()); null keeps post()'s caps
     * @return Posted
     */
    private function request(string $url, ?string $body, array $headers, array $ports, int $timeout, ?int $keep, ?\Closure $beforeTransport = null): array
    {
        $none = [
            'refused' => null, 'retryable' => false, 'strayed' => null, 'pinned' => '', 'status' => 0,
            'error' => null, 'location' => null, 'body' => '', 'retry_after' => null,
        ];
        if ($body !== null && strlen($body) > self::MAX_BODY_BYTES) {
            return ['refused' => 'the body is ' . strlen($body) . ' bytes, more than the ' . self::MAX_BODY_BYTES
                . ' a webhook carries'] + $none;
        }
        $timeout = max(1, min(self::TIMEOUT, $timeout));
        $deadline = microtime(true) + $timeout;
        try {
            $this->guard ??= new WebhookGuard();
            $target = $this->guard->check($url, $ports, $deadline);
            $proxy = EgressProxy::configured();
        } catch (WebhookRefused | \UnexpectedValueException $e) {
            // A host that does not resolve now, or the operator's unparseable allowlist or proxy, may be fine on a later try.
            $retryable = $e instanceof WebhookUnresolved || $e instanceof \UnexpectedValueException;

            return ['refused' => $e->getMessage(), 'retryable' => $retryable] + $none;
        }

        $remaining = $deadline - microtime(true);
        if ($remaining < 0.001) {
            return ['refused' => 'looking up ' . $target->host . ' took all of the ' . $timeout
                . ' seconds the request may take', 'retryable' => true] + $none;
        }
        $left = (int) ceil($remaining);
        $options = self::curlOptions($target, $body ?? '', $headers, $left, $proxy);
        // The lookup came out of $timeout. curl keeps whichever of
        // CURLOPT_TIMEOUT and CURLOPT_TIMEOUT_MS is set last: this one, to the millisecond.
        $options[CURLOPT_TIMEOUT_MS] = max(1, (int) floor($remaining * 1000));
        if ($body === null) {
            unset($options[CURLOPT_POST], $options[CURLOPT_POSTFIELDS]);
            $options[CURLOPT_HTTPGET] = true;
        }
        $beforeTransport?->__invoke();
        $answer = $keep !== null && $this->ownTransport
            ? self::curlTransport($options, $keep, $keep)
            : ($this->transport)($options);
        $connected = $answer['primary_ip'];
        $peer = EgressProxy::expectedPeer($target, $proxy);

        return [
            'refused' => null,
            'retryable' => false,
            'strayed' => $peer !== null && $connected !== null && $connected !== '' && !self::sameAddress($connected, $peer)
                ? $connected
                : null,
            'pinned' => $peer ?? $target->pinned(),
            'status' => $answer['status'],
            'error' => $answer['error'],
            'location' => $answer['location'],
            'body' => $answer['body'],
            'retry_after' => $answer['retry_after'] ?? null,
        ];
    }

    /**
     * Every curl option the delivery uses, from the checked target. Pure, so
     * a test can read exactly what the connection is allowed to do.
     *
     * @param list<string> $headers
     * @param int $timeout seconds the transfer may take; it can only shorten TIMEOUT and CONNECT_TIMEOUT
     * @param EgressProxy|null $proxy the operator's egress proxy (EgressProxy::configured()), null to go direct
     * @return array<int, mixed>
     */
    public static function curlOptions(
        WebhookTarget $target,
        string $body,
        array $headers,
        int $timeout = self::TIMEOUT,
        ?EgressProxy $proxy = null
    ): array {
        $options = [
            CURLOPT_URL => $target->url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => max(1, min(self::CONNECT_TIMEOUT, $timeout)),
            CURLOPT_TIMEOUT => max(1, min(self::TIMEOUT, $timeout)),
            CURLOPT_NOSIGNAL => true,
        ];

        return array_replace($options, EgressProxy::routeOptions($target, $proxy));
    }

    /**
     * The real transfer. Reads at most $maxBytes of the answer, keeps its
     * first $keepBytes, and keeps the Location header of a redirect for the
     * message and the Retry-After header as sent.
     *
     * @param array<int, mixed> $options
     * @return array{status: int, error: string|null, primary_ip: string|null, location: string|null, body: string, retry_after?: string|null}
     */
    public static function curlTransport(
        array $options,
        int $maxBytes = self::MAX_RESPONSE_BYTES,
        int $keepBytes = self::KEEP_RESPONSE_BYTES
    ): array {
        $ch = curl_init();
        if ($ch === false) {
            return ['status' => 0, 'error' => 'curl could not be initialised', 'primary_ip' => null, 'location' => null, 'body' => ''];
        }
        $body = '';
        $read = 0;
        $location = null;
        $retryAfter = null;
        $options[CURLOPT_RETURNTRANSFER] = false;
        $options[CURLOPT_WRITEFUNCTION] = static function ($handle, string $chunk) use (&$body, &$read, $maxBytes, $keepBytes): int {
            $read += strlen($chunk);
            if ($read > $maxBytes) {
                return 0; // abort: the answer is larger than anything this server reads
            }
            if (strlen($body) < $keepBytes) {
                $body .= substr($chunk, 0, $keepBytes - strlen($body));
            }

            return strlen($chunk);
        };
        $options[CURLOPT_HEADERFUNCTION] = static function ($handle, string $line) use (&$location, &$retryAfter): int {
            if (stripos($line, 'location:') === 0) {
                $location = trim(substr($line, 9));
            } elseif (stripos($line, 'retry-after:') === 0) {
                $retryAfter = mb_substr(trim(substr($line, 12)), 0, 100);
            }

            return strlen($line);
        };
        try {
            \Prosper202\Http\CurlOptions::set($ch, $options);
        } catch (\Prosper202\Http\CurlOptionRefused $e) {
            curl_close($ch);

            return ['status' => 0, 'error' => $e->getMessage(), 'primary_ip' => null, 'location' => null, 'body' => ''];
        }
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $primary = curl_getinfo($ch, CURLINFO_PRIMARY_IP);
        $error = $ok === false ? curl_error($ch) : null;
        curl_close($ch);

        // A response cut off at the cap still carries its status line: the
        // receiver's answer is known, only its body was not read to the end.
        return [
            'status' => $status,
            'error' => $error,
            'primary_ip' => is_string($primary) && $primary !== '' ? $primary : null,
            'location' => $location,
            'body' => $body,
            'retry_after' => $retryAfter,
        ];
    }

    private static function sameAddress(string $a, string $b): bool
    {
        $x = @inet_pton($a);
        $y = @inet_pton($b);

        return $x !== false && $y !== false && $x === $y;
    }
}
