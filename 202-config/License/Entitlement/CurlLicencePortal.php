<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookRefused;
use Prosper202\Http\CurlOptionRefused;
use Prosper202\Http\CurlOptions;
use Prosper202\Http\EgressProxy;
use Prosper202\Notifications\PostbackSender;

/**
 * LicencePortal over HTTPS, through the outbound guard: the host is looked
 * up and approved by WebhookGuard, the connection pinned to that address,
 * TLS verified, no redirect followed. The ClickServer API key goes in the
 * body, never the URL, and no message here repeats what was sent. A partner's
 * service is asked the same way, and so never at a private address.
 *
 * P202_LICENCE_ORIGIN (tests only) names another origin for all of it, and only one
 * on this machine's loopback: a stray setting cannot send the key elsewhere,
 * and what a stand-in answers still has to be signed under a shipped root.
 */
final class CurlLicencePortal implements LicencePortal
{
    public const string ORIGIN = 'https://my.tracking202.com';
    public const string ENV_ORIGIN = 'P202_LICENCE_ORIGIN';
    public const string ENV_CA_FILE = 'P202_LICENCE_CA_FILE';
    public const int TIMEOUT = 10;
    public const int MAX_BYTES = 400000;

    private const string ISSUE = '/api/v2/entitlements/issue';
    private const string DOCUMENTS = '/api/v2/entitlements/documents';
    private const string TENANTS_RENEW = '/entitlements/v1/renew';
    private const string TENANTS_DOCUMENTS = '/entitlements/v1/documents';

    #[\Override]
    public function issue(
        #[\SensitiveParameter] string $key,
        string $installId,
        string $trackingDomain,
        string $version,
        bool $reissue = false,
    ): PortalAnswer {
        $answer = $this->send(self::ORIGIN, self::ISSUE, http_build_query([
            'key' => $key,
            'install_id' => $installId,
            'tracking_domain' => $trackingDomain,
            'p202_version' => $version,
        ] + ($reissue ? ['reissue' => '1'] : [])));

        return is_string($answer) ? PortalAnswer::noAnswer($answer) : PortalAnswer::toIssue(...$answer);
    }

    #[\Override]
    public function renew(string $issuer, #[\SensitiveParameter] string $entitlement): PortalAnswer
    {
        $answer = $this->send($issuer, self::TENANTS_RENEW, http_build_query(['entitlement' => $entitlement]));

        return is_string($answer) ? PortalAnswer::noAnswer($answer) : PortalAnswer::toIssue($answer[0], $answer[1], $issuer);
    }

    #[\Override]
    public function documents(?string $issuer = null): PortalAnswer
    {
        $answer = $issuer === null
            ? $this->send(self::ORIGIN, self::DOCUMENTS, null)
            : $this->send($issuer, self::TENANTS_DOCUMENTS, null);

        return is_string($answer) ? PortalAnswer::noAnswer($answer) : PortalAnswer::toDocuments($answer[0], $answer[1], $issuer);
    }

    /** @return array{int, string}|string [status, body], or why there is none */
    private function send(string $origin, string $path, #[\SensitiveParameter] ?string $form): array|string
    {
        $host = PortalAnswer::hostOf($origin);
        try {
            $options = self::options($path, getenv(self::ENV_ORIGIN) ?: null, getenv(self::ENV_CA_FILE) ?: null, $origin);
        } catch (WebhookRefused | \UnexpectedValueException $e) {
            return $host . ' was not asked: ' . $e->getMessage();
        }
        $body = '';
        $tooBig = false;
        $request = [
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $handle, string $chunk) use (&$body, &$tooBig): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    $tooBig = true;

                    return 0;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ];
        if ($form !== null) {
            $request[CURLOPT_POST] = true;
            $request[CURLOPT_POSTFIELDS] = $form;
            unset($options[CURLOPT_HTTPGET]);
        }
        $ch = curl_init();
        if ($ch === false) {
            return 'curl could not be started.';
        }
        try {
            // The pin last, so nothing the request sets can loosen it (CLAUDE.md #24).
            CurlOptions::set($ch, $request);
            CurlOptions::set($ch, $options);
        } catch (CurlOptionRefused $e) {
            return $host . ' was not asked: ' . $e->getMessage();
        }
        $done = curl_exec($ch);
        if ($tooBig) {
            return $host . ' sent more than a licence can be.';
        }
        if ($done === false) {
            $error = curl_error($ch);

            return $host . ' could not be reached' . ($error !== '' ? ' (' . $error . ')' : '') . '.';
        }

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body];
    }

    /**
     * Every option the request is pinned and hardened by.
     *
     * @return array<int, mixed>
     * @throws WebhookRefused|\UnexpectedValueException when the host may not be called
     */
    public static function options(
        string $path,
        ?string $loopbackOrigin = null,
        ?string $caFile = null,
        string $origin = self::ORIGIN,
    ): array {
        $guard = new WebhookGuard();
        $ports = [443];
        $proxy = null;
        $own = [
            CURLOPT_USERAGENT => 'Prosper202-Licence',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        ];
        if ($loopbackOrigin !== null) {
            if (preg_match('~^https://(?:127\.0\.0\.1|\[::1\])(?::[1-9][0-9]{0,4})?$~D', $loopbackOrigin) !== 1) {
                throw new \UnexpectedValueException(self::ENV_ORIGIN . ' is set, and only an https:// origin on'
                    . ' 127.0.0.1 or [::1] is taken there (it is for tests).');
            }
            $origin = $loopbackOrigin;
            $guard = new WebhookGuard(null, '127.0.0.0/8,::1/128');
            $ports = [];
            if ($caFile !== null) {
                $own[CURLOPT_CAINFO] = $caFile;
            }
        } else {
            $proxy = EgressProxy::configured();
        }
        $url = $origin . $path;

        return array_replace(PostbackSender::curlOptions($guard->check($url, $ports), self::TIMEOUT, $proxy), $own);
    }
}
