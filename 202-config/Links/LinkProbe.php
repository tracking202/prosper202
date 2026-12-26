<?php

declare(strict_types=1);

namespace Prosper202\Links;

use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookRefused;
use Prosper202\Attribution\WebhookUnresolved;
use Prosper202\Http\CurlOptionRefused;
use Prosper202\Http\CurlOptions;
use Prosper202\Http\EgressProxy;
use Prosper202\Notifications\PostbackSender;

/**
 * Checks one link from this server, two ways. connect() looks the host up,
 * connects and, for https, checks the certificate, then hangs up: no request
 * is sent, so nothing counts it as a click. open() fetches the link and
 * follows its redirects as a visitor's browser would.
 *
 * The URL is the user's, so every hop goes out as a postback does: checked by
 * WebhookGuard and pinned to the address it approved. A refusal there says
 * nothing about the link, so it answers unknown.
 *
 * @phpstan-type Reply array{status: int, errno: int, error: ?string, primary_ip: ?string, redirect_url: ?string}
 */
final class LinkProbe
{
    public const USER_AGENT = 'Mozilla/5.0 (compatible; Prosper202 link check)';
    /** Seconds for one link, redirects included. */
    public const TIMEOUT = 10;
    public const MAX_REDIRECTS = 10;
    /** What each [[token]] is filled with, the CLI's check-urls value. */
    public const STAND_IN = 'p202check';

    private const MAX_BYTES = 65536;
    /** Answers a site gives a robot, a visitor from this server's country or one asking too often. */
    private const NOT_A_VERDICT = [401, 403, 405, 406, 407, 408, 425, 429, 451, 999];
    /** curl's errors for a certificate that does not hold: 51 and 60 are one error since 7.62. */
    private const CERTIFICATE = [51, 60];

    private ?WebhookGuard $guard;
    /** @var callable(array<int, mixed>): Reply */
    private $transport;

    /** @param (callable(array<int, mixed>): Reply)|null $transport */
    public function __construct(?WebhookGuard $guard = null, ?callable $transport = null)
    {
        $this->guard = $guard;
        $this->transport = $transport ?? self::send(...);
    }

    public function connect(string $url): LinkAnswer
    {
        return $this->check($url, false);
    }

    public function open(string $url): LinkAnswer
    {
        return $this->check($url, true);
    }

    private function check(string $url, bool $open): LinkAnswer
    {
        $url = trim($url);
        $hop = preg_replace('/\[\[[^\[\]]*\]\]/', self::STAND_IN, str_replace(' ', '%20', $url));
        if ($hop === null) {
            return self::unknown('the URL could not be read: ' . preg_last_error_msg());
        }
        if (str_contains(PostbackSender::origin($hop), self::STAND_IN)) {
            return self::unknown('its host is filled in for each click, so there is nothing to check');
        }
        $sent = $open && str_contains($hop, self::STAND_IN);
        $hosts = [];
        $deadline = microtime(true) + self::TIMEOUT;
        try {
            $this->guard ??= new WebhookGuard();
            $proxy = EgressProxy::configured();
        } catch (\UnexpectedValueException $e) {
            return self::unknown($e->getMessage());
        }

        for ($redirects = 0;; $redirects++) {
            $where = self::hostOf($hop);
            $hosts[] = $where;
            $by = $redirects === 0 ? '' : ', where it redirects,';
            try {
                $target = $this->guard->checkPage($hop, $deadline);
            } catch (WebhookUnresolved) {
                return new LinkAnswer(
                    LinkAnswer::DOWN,
                    $where . $by . ' could not be looked up',
                    $redirects > 0,
                    false,
                    null,
                    $hosts
                );
            } catch (WebhookRefused $e) {
                return self::unknown(rtrim(str_replace('landing page URL', 'URL', $e->getMessage()), '.'));
            }
            $left = $deadline - microtime(true);
            if ($left < 0.001) {
                return self::slow($where . $by, $redirects > 0, $hosts);
            }
            $options = PostbackSender::curlOptions($target, (int) ceil($left), $proxy);
            $options[CURLOPT_TIMEOUT_MS] = max(1, (int) floor($left * 1000));
            $options[CURLOPT_USERAGENT] = self::USER_AGENT;
            if ($open) {
                $options[CURLOPT_HTTPHEADER] = ['Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.5'];
            } else {
                $options[CURLOPT_CONNECT_ONLY] = true;
            }
            $reply = ($this->transport)($options);

            if ($reply['errno'] !== 0 && $reply['status'] === 0) {
                if ($reply['errno'] === CURLE_OPERATION_TIMEDOUT) {
                    return self::slow($where . $by, $redirects > 0, $hosts);
                }
                $certificate = in_array($reply['errno'], self::CERTIFICATE, true);
                $why = $reply['errno'] === CURLE_COULDNT_CONNECT ? '' : ': ' . rtrim((string) $reply['error'], '.');

                return new LinkAnswer(
                    LinkAnswer::DOWN,
                    $where . $by . (
                        $certificate
                        ? ' has a certificate browsers refuse'
                        : ' could not be reached'
                    ) . $why,
                    $certificate || $redirects > 0,
                    $certificate,
                    null,
                    $hosts
                );
            }
            // An answer from an address that is not the approved one is not read.
            $peer = EgressProxy::expectedPeer($target, $proxy);
            if ($peer !== null && !self::sameAddress($reply['primary_ip'] ?? '', $peer)) {
                return self::unknown('the connection to ' . $where . ' went to another address than the one checked');
            }
            if (!$open) {
                return new LinkAnswer(LinkAnswer::OK, $where . ' answers', true);
            }

            $status = $reply['status'];
            $said = $where . $by . ' answered HTTP ' . $status;
            if ($status >= 300 && $status < 400) {
                $next = $reply['redirect_url'];
                if ($next === null || $next === '') {
                    return new LinkAnswer(
                        LinkAnswer::DOWN,
                        $said . ' without saying where to go',
                        true,
                        true,
                        $status,
                        $hosts
                    );
                }
                if ($redirects >= self::MAX_REDIRECTS) {
                    return new LinkAnswer(
                        LinkAnswer::DOWN,
                        'it redirects more than ' . self::MAX_REDIRECTS . ' times',
                        true,
                        true,
                        $status,
                        $hosts
                    );
                }
                $hop = $next;
                continue;
            }
            if ($status >= 200 && $status < 300) {
                return new LinkAnswer(
                    LinkAnswer::OK,
                    $said,
                    true,
                    false,
                    $status,
                    $hosts,
                    $sent ? str_contains($hop, self::STAND_IN) : null
                );
            }
            if (in_array($status, self::NOT_A_VERDICT, true)) {
                return new LinkAnswer(
                    LinkAnswer::UNKNOWN,
                    $said . ', which it may answer only this check',
                    true,
                    false,
                    $status,
                    $hosts
                );
            }

            return new LinkAnswer(LinkAnswer::DOWN, $said, true, $status >= 400 && $status < 500, $status, $hosts);
        }
    }

    /** @param list<string> $hosts */
    private static function slow(string $where, bool $reached, array $hosts): LinkAnswer
    {
        return new LinkAnswer(
            LinkAnswer::DOWN,
            $where . ' did not answer within ' . self::TIMEOUT . ' seconds',
            $reached,
            false,
            null,
            $hosts
        );
    }

    private static function unknown(string $why): LinkAnswer
    {
        return new LinkAnswer(LinkAnswer::UNKNOWN, $why, false);
    }

    /** A URL's host, with its port when it names one: never its path, which can carry a network's key. */
    public static function hostOf(string $url): string
    {
        return (string) preg_replace('~^[^:/?#]*://~', '', PostbackSender::origin($url));
    }

    /** What connect() asks of a URL: its scheme, host and port. */
    public static function originOf(string $url): string
    {
        return PostbackSender::origin($url);
    }

    private static function sameAddress(string $a, string $b): bool
    {
        $x = @inet_pton($a);
        $y = @inet_pton($b);

        return $x !== false && $y !== false && $x === $y;
    }

    /**
     * @param array<int, mixed> $options
     * @return Reply
     */
    public static function send(array $options): array
    {
        $none = [
            'status' => 0,
            'errno' => CURLE_FAILED_INIT,
            'error' => 'curl could not be initialised',
            'primary_ip' => null,
            'redirect_url' => null,
        ];
        $ch = curl_init();
        if ($ch === false) {
            return $none;
        }
        $read = 0;
        $options[CURLOPT_RETURNTRANSFER] = false;
        // A body cut off at the cap still came with its status line.
        $options[CURLOPT_WRITEFUNCTION] = static function ($handle, string $chunk) use (&$read): int {
            $read += strlen($chunk);

            return $read > self::MAX_BYTES ? 0 : strlen($chunk);
        };
        try {
            CurlOptions::set($ch, $options);
        } catch (CurlOptionRefused $e) {
            return ['error' => $e->getMessage()] + $none;
        }
        $done = curl_exec($ch);
        $primary = curl_getinfo($ch, CURLINFO_PRIMARY_IP);
        $redirect = curl_getinfo($ch, CURLINFO_REDIRECT_URL);

        return [
            'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'errno' => $done === false ? max(1, curl_errno($ch)) : 0,
            'error' => $done === false ? curl_error($ch) : null,
            'primary_ip' => is_string($primary) && $primary !== '' ? $primary : null,
            'redirect_url' => is_string($redirect) && $redirect !== '' ? $redirect : null,
        ];
    }
}
