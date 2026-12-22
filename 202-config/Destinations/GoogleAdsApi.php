<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Attribution\WebhookSender;

/**
 * One connected Google Ads destination's calls to the Google Ads API, with
 * its own credentials: an access token minted from the stored grant, a
 * GAQL search and a mutate, each through WebhookSender::read(), so every
 * request is pinned and bounded as every other outbound call. Secrets are
 * redacted from every error it returns.
 *
 * Used by GoogleAdsAccounts (what can be picked) and GoogleAdsGeoBids
 * (location bids and exclusions).
 */
final class GoogleAdsApi
{
    private GoogleAdsOAuth $oauth;
    /** @var array<string, string> access tokens minted by this object, by client and grant */
    private array $tokens = [];

    public function __construct(private ?WebhookSender $sender = null, ?GoogleAdsOAuth $oauth = null)
    {
        $this->oauth = $oauth ?? new GoogleAdsOAuth($sender);
    }

    /**
     * An access token for the destination's Google user; `error` says why
     * there is none, with the fix when the grant was revoked. `retry` is true
     * when asking again later may succeed (no answer, Google's own failure,
     * its rate limit); `status` is the token endpoint's HTTP status, 0 when it
     * did not answer or was not asked.
     *
     * @param array<string, mixed> $credentials the destination's, opened (DestinationStore::forSending())
     * @return array{token: string, error: ?string, status: int, retry: bool}
     */
    public function accessToken(#[\SensitiveParameter] array $credentials): array
    {
        $grant = $credentials[AuthorisedDestination::GRANT] ?? null;
        if (!is_string($grant) || $grant === '') {
            return ['token' => '', 'error' => 'Google Ads is not connected yet; press Connect Google Ads.', 'status' => 0, 'retry' => false];
        }
        $key = hash('sha256', (string) ($credentials['oauth_client_id'] ?? '') . "\0" . $grant);
        if (isset($this->tokens[$key])) {
            return ['token' => $this->tokens[$key], 'error' => null, 'status' => 200, 'retry' => false];
        }
        $answer = $this->oauth->token([
            'grant_type' => 'refresh_token',
            'client_id' => (string) ($credentials['oauth_client_id'] ?? ''),
            'client_secret' => (string) ($credentials['oauth_client_secret'] ?? ''),
            'refresh_token' => $grant,
        ]);
        $token = $answer['json']['access_token'] ?? null;
        if ($answer['error'] === null && is_string($token) && $token !== '') {
            return ['token' => $this->tokens[$key] = $token, 'error' => null, 'status' => (int) $answer['status'], 'retry' => false];
        }
        $error = GoogleAdsOAuth::redact($answer['error'] ?? 'Google\'s token endpoint gave no access token', [$credentials['oauth_client_secret'] ?? null, $grant]);
        $fix = ($answer['json']['error'] ?? '') === 'invalid_grant'
            ? ' The Google authorisation was revoked or expired: connect Google Ads again.'
            : '';

        return ['token' => '', 'error' => rtrim($error, '. ') . '.' . $fix, 'status' => (int) $answer['status'], 'retry' => $answer['retry'] === true];
    }

    /**
     * A GAQL search of one account. `more` is true when Google holds a
     * further page, which is never read: a caller that needs every row
     * refuses rather than answer from part of them.
     *
     * @param array<string, mixed> $credentials
     * @return array{rows: list<array<string, mixed>>, more: bool, error: ?string, status: int}
     */
    public function search(string $customerId, ?string $loginCustomerId, string $query, #[\SensitiveParameter] array $credentials, #[\SensitiveParameter] string $token): array
    {
        $answer = $this->request(
            'POST',
            'customers/' . $customerId . '/googleAds:search',
            json_encode(['query' => $query], JSON_THROW_ON_ERROR),
            $credentials,
            $token,
            $loginCustomerId
        );
        if ($answer['error'] !== null) {
            return ['rows' => [], 'more' => false, 'error' => $answer['error'], 'status' => $answer['status']];
        }
        // Google omits results when there are no rows. A present value
        // must be a JSON list, and each row must be a JSON object.
        $json = $answer['json'];
        $results = property_exists($json, 'results') ? $json->results : [];
        $invalid = ['rows' => [], 'more' => false, 'error' => 'Google Ads answered a search with results that are not a list of rows.', 'status' => $answer['status']];
        if (!is_array($results)) {
            return $invalid;
        }
        $rows = [];
        foreach ($results as $row) {
            if (!$row instanceof \stdClass) {
                return $invalid;
            }
            $rows[] = self::associative($row);
        }
        $next = property_exists($json, 'nextPageToken') ? $json->nextPageToken : '';
        if (!is_string($next)) {
            return ['rows' => [], 'more' => false, 'error' => 'Google Ads answered a search with an invalid pagination token.', 'status' => $answer['status']];
        }

        return ['rows' => $rows, 'more' => $next !== '', 'error' => null, 'status' => $answer['status']];
    }

    /**
     * One Google Ads API request. `error` is null only for a 2xx whose body
     * is a JSON object. An error says nothing about whether a write landed:
     * a writer reads the account back to know.
     *
     * `status` is Google's HTTP status, 0 when none came back; `sent` is
     * false only when the request never left (refused by the guard, or the
     * connection went elsewhere).
     *
     * @param array<string, mixed> $credentials
     * @return array{json: array<string, mixed>, error: ?string, status: int, sent: bool}
     */
    public function call(string $method, string $path, ?string $body, #[\SensitiveParameter] array $credentials, #[\SensitiveParameter] string $token, ?string $loginCustomerId): array
    {
        $answer = $this->request($method, $path, $body, $credentials, $token, $loginCustomerId);
        $answer['json'] = self::associative($answer['json']);

        return $answer;
    }

    /**
     * Preserve the JSON shapes so a search can validate its list before normalizing its rows.
     *
     * @param array<string, mixed> $credentials
     * @return array{json: \stdClass, error: ?string, status: int, sent: bool}
     */
    private function request(string $method, string $path, ?string $body, #[\SensitiveParameter] array $credentials, #[\SensitiveParameter] string $token, ?string $loginCustomerId): array
    {
        $secrets = [$credentials['developer_token'] ?? null, $credentials['oauth_client_secret'] ?? null, $credentials[AuthorisedDestination::GRANT] ?? null, $token];
        $failed = static fn (string $why, int $status = 0, bool $sent = true): array => ['json' => new \stdClass(), 'error' => GoogleAdsOAuth::redact($why, $secrets), 'status' => $status, 'sent' => $sent];
        $headers = ['Authorization: Bearer ' . $token, 'developer-token: ' . (string) ($credentials['developer_token'] ?? ''), 'User-Agent: Prosper202-Destinations/1'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($loginCustomerId !== null) {
            $headers[] = 'login-customer-id: ' . $loginCustomerId;
        }
        $this->sender ??= new WebhookSender();
        $sent = $this->sender->read(
            'https://' . GoogleAdsDestination::HOST . '/' . GoogleAdsDestination::API_VERSION . '/' . $path,
            $method === 'GET' ? null : (string) $body,
            $headers,
            [443]
        );
        if ($sent['refused'] !== null) {
            return $failed('not sent: ' . $sent['refused'], 0, false);
        }
        if ($sent['strayed'] !== null) {
            // The sender learned the peer from the completed transport. Reject its
            // response, but keep the write uncertain because the request may have arrived.
            return $failed('the connection went to ' . $sent['strayed'] . ' instead of the checked address ' . $sent['pinned']);
        }
        if ($sent['status'] === 0) {
            return $failed('no answer from Google Ads: ' . ($sent['error'] ?? 'the request failed') . '. Try again in a minute');
        }
        if ($sent['status'] < 200 || $sent['status'] >= 300) {
            $text = GoogleAdsDestination::failureText($sent['body']);

            // Google's own failure or its rate limit is not the operator's to mend.
            $later = $sent['status'] >= 500 || $sent['status'] === 429 ? '. Try again in a minute' : '';

            return $failed('Google Ads answered ' . $sent['status'] . ($text !== '' ? ': ' . $text : '') . $later, $sent['status']);
        }
        if ($sent['error'] !== null) {
            return $failed('Google Ads\' answer was cut off (' . $sent['error'] . ')', $sent['status']);
        }
        try {
            $json = json_decode($sent['body'], false, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $json = null;
        }
        if (!$json instanceof \stdClass) {
            return $failed('Google Ads answered ' . $sent['status'] . ' with something that is not its JSON', $sent['status']);
        }

        return ['json' => $json, 'error' => null, 'status' => $sent['status'], 'sent' => true];
    }

    /**
     * @param \stdClass|array<array-key, mixed> $node
     * @return array<array-key, mixed>
     */
    private static function associative(\stdClass|array $node): array
    {
        $out = (array) $node;
        foreach ($out as $key => $value) {
            if (is_array($value) || $value instanceof \stdClass) {
                $out[$key] = self::associative($value);
            }
        }

        return $out;
    }
}
