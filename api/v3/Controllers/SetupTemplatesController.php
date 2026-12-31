<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Support\LookupOptions;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\StatementHelpers;
use Api\V3\Support\TrackingBaseLookup;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Database\Connection;
use Prosper202\Setup\SetupTemplates;

/**
 * The setup templates (SetupTemplates) with this account's postback URL for
 * each network: GET /setup/templates, and the `postback` a campaign setup
 * that names a network answers with.
 *
 * The URL carries the account's postback token only for a caller that may
 * write conversions, as GET /conversions/postback-code's do, and says why
 * when it does not.
 */
final class SetupTemplatesController
{
    use StatementHelpers;
    use TrackingBaseLookup;

    /** Why a URL has no token for a key that may not write conversions. */
    public const TOKEN_WITHHELD = SetupCodeController::TOKEN_WITHHELD;

    /** Why a preview's URL has no token. */
    public const PREVIEW = 'This is a preview, so the URL leaves out your postback token.';

    /** Why an approved proposal's URL has no token: the answer goes to who approved it. */
    public const PROPOSED = 'The URL leaves out the postback token, because this setup was proposed and then approved.'
        . ' Copy the whole URL from Setup › Start from a Template, or `p202 campaign templates`.';

    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $server the request ($_SERVER)
     * @return array{data: array<string, mixed>}
     */
    public function list(array $query, bool $withToken, ?array $server = null): array
    {
        PayloadKeys::refuseUnknown($query, [], 'GET /setup/templates');
        $urls = $this->urls($withToken ? null : self::TOKEN_WITHHELD, $server);
        $sources = [];
        foreach (SetupTemplates::sources() as $key => $source) {
            $sources[] = ['key' => $key] + $source;
        }
        $networks = [];
        foreach (SetupTemplates::networks() as $key => $network) {
            $networks[] = ['key' => $key] + $network + ['postback_url' => SetupTemplates::postbackUrl($key, $urls['root'], $urls['token'])];
        }

        return ['data' => [
            'sources' => $sources,
            'networks' => $networks,
            'postback_urls_incomplete' => $urls['incomplete'],
            'postback_auth_mode' => $urls['auth_mode'],
            'postback_auth_recovered' => $urls['recovered'],
        ]];
    }

    /**
     * A setup's answer with `postback`, the URL to give its network, or null
     * when its template names none. Added to an answer that is already
     * recorded for its Idempotency-Key, so the token is never kept there.
     *
     * The setup is stored by now: a URL that cannot be built is said in the
     * answer, never thrown.
     *
     * @param array<string, mixed> $answer
     * @param ?string $withheld why the token is left out, or null to include it
     * @param array<string, mixed>|null $server the request ($_SERVER)
     * @return array<string, mixed>
     */
    public function withPostback(array $answer, ?string $withheld, ?array $server = null): array
    {
        $network = $answer['data']['template']['network'] ?? null;
        if ($network === null) {
            $answer['data']['postback'] = null;

            return $answer;
        }
        $notes = SetupTemplates::networks()[$network]['notes'];
        try {
            $urls = $this->urls($withheld, $server);
            $answer['data']['postback'] = [
                'url' => SetupTemplates::postbackUrl($network, $urls['root'], $urls['token']),
                'incomplete' => $urls['incomplete'],
                'auth_mode' => $urls['auth_mode'],
                'recovered' => $urls['recovered'],
                'notes' => $notes,
            ];
        } catch (\Throwable $e) {
            error_log('p202: the postback URL of a campaign setup could not be built: ' . $e->getMessage());
            $answer['data']['postback'] = [
                'url' => null,
                'incomplete' => 'The postback URL could not be read just now; everything else in this answer stands.'
                    . ' Copy it from Setup › Start from a Template, or `p202 campaign templates`.',
                'auth_mode' => null,
                'recovered' => null,
                'notes' => $notes,
            ];
        }

        return $answer;
    }

    /**
     * @param array<string, mixed>|null $server
     * @return array{root: string, token: string, incomplete: ?string, auth_mode: string, recovered: ?string}
     */
    private function urls(?string $withheld, ?array $server): array
    {
        $store = new PostbackAuthStore(new Connection($this->db));
        $skip = LookupOptions::skipInitialization($server);
        if ($skip) {
            $withheld ??= 'This lookup skipped initialization, so the URL leaves out the postback token. Copy the whole URL from Setup › Start from a Template.';
        }
        $auth = $withheld === null ? $store->ensureCredentials($this->userId, time()) : null;

        return [
            'root' => $this->trackingBaseUrl($server) . 'tracking202/static/',
            'token' => (string) $auth?->token,
            'incomplete' => $withheld,
            'auth_mode' => ($auth?->mode ?? ($skip ? $store->storedMode($this->userId) : $store->mode($this->userId)))->value,
            'recovered' => $auth?->recoveryNotice(),
        ];
    }
}
