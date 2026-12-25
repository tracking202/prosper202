<?php

declare(strict_types=1);

namespace Prosper202\AgentGuard;

/**
 * The tool an API write is, as the guard's policy names it, with the
 * arguments the guard reads from it. A write to an area may be named for
 * that area (`campaigns.write`, `rotators.delete`) or by the general name
 * (`setup_change`, `delete`); the first one the policy lists is used, and
 * when it lists neither the area's own name is checked, so the policy's
 * default_action answers for it.
 */
final class RouteTool
{
    /** This batch has no approval flow for a covered key. */
    public const GOOGLE_ADS_GEO_BIDS = 'google_ads_geo_bids';
    /** Why a covered key's apply waits for a person: the route cannot stage it for approval. */
    public const GOOGLE_ADS_GEO_BIDS_REASON = ['code' => 'geo_bids_require_approval',
        'text' => 'A person must apply the Google Ads location changes from the Geo Confidence report.'];
    private const GOOGLE_ADS_GEO_BIDS_ROUTE = '#^/destinations/[^/]+/google-ads/geo-bids$#D';
    public const OFFER_TEST_PUBLISH = '/ltv/offer-tests/publish';
    private const AD_OBJECT = '#^/ad-connections/([1-9][0-9]*)/(campaigns|ad-groups|ads)/([^/]+)/(pause|activate|template|event-settings)$#D';
    /**
     * Writes not sent as DELETE that remove what they name, or set what is
     * removed later: each is checked as a delete. A rule set replaces every
     * rule, so it is one whatever it keeps. RouteToolTest holds the list to
     * the routes.
     */
    public const REMOVING = [
        'POST' => [
            '#^/clicks/delete$#D',
            '#^/privacy/delete$#D',
            '#^/privacy/requests/dismiss$#D',
            '#^/conversions/subids/delete$#D',
            '#^/conversions/subids/reset$#D',
            '#^/conversions/uploads/[^/]+/undo$#D',
            '#^/ltv/customers/[^/]+/merge$#D',
            '#^/ltv/companies/[^/]+/merge$#D',
            '#^/maxx/sites/[^/]+/revoke$#D',
            '#^/maxx/experiments/[^/]+/archive$#D',
            '#^/system/retention/delete-before$#D',
        ],
        'PUT' => ['#^/system/retention$#D', '#^/rotators/[^/]+/rules$#D'],
        'PATCH' => ['#^/system/retention$#D', '#^/rotators/[^/]+/rules$#D'],
    ];
    /** Writes that remove only when their body asks to: a sync that prunes the target. */
    private const PRUNING = ['#^/sync/jobs$#D', '#^/sync/re-sync$#D'];

    /** Writes that only pause something: an experiment's and an offer test's area's tool says no such thing, and a policy may list no ad's. */
    private const PAUSING = '#^(?:/ad-connections/[^/]+/(?:campaigns|ad-groups|ads)/[^/]+/pause|/maxx/experiments/[^/]+/pause|/ltv/offer-tests/pause)$#D';

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $policy
     * @param array<string, mixed> $body the request's body, for a write whose body decides whether it removes
     * @return array{tool: string, args: array<string, string|int>}
     */
    public static function of(string $method, string $path, string $area, array $policy, array $body = []): array
    {
        $method = strtoupper($method);
        $tools = is_array($policy['tools'] ?? null) ? $policy['tools'] : [];
        if ($method === 'POST' && preg_match(self::AD_OBJECT, $path, $m) === 1) {
            $level = ['campaigns' => 'campaign', 'ad-groups' => 'group', 'ads' => ''][$m[2]];
            $tool = match ($m[4]) {
                'pause' => 'ad_' . ($level === '' ? '' : $level . '_') . 'pause',
                'activate' => 'ad_' . ($level === '' ? '' : $level . '_') . 'activate',
                'template' => Policy::TEMPLATE_TOOL,
                default => Policy::EVENT_SETTINGS_TOOL,
            };

            return ['tool' => $tool, 'args' => ['connection_id' => (int) $m[1], 'level' => $m[2], 'object_id' => rawurldecode($m[3])]];
        }
        if ($method === 'POST' && preg_match(self::GOOGLE_ADS_GEO_BIDS_ROUTE, $path) === 1) {
            return ['tool' => self::GOOGLE_ADS_GEO_BIDS, 'args' => ['method' => $method, 'path' => $path]];
        }
        $args = ['method' => $method, 'path' => $path];
        if ($method === 'POST' && $path === self::OFFER_TEST_PUBLISH && is_string($body['approval'] ?? null)) {
            // The path does not say which test: the kill switch needs to know.
            $args['approval'] = mb_substr($body['approval'], 0, GuardStore::CAMPAIGN_WIDTH);
        }
        $candidates = $method === 'DELETE' || self::removes($method, $path, $body)
            ? [$area . '.delete', Policy::DELETE_TOOL]
            : [$area . '.write', Policy::SETUP_TOOL];
        foreach ($candidates as $name) {
            if (array_key_exists($name, $tools)) {
                return ['tool' => $name, 'args' => $args];
            }
        }

        return ['tool' => $candidates[0], 'args' => $args];
    }

    /**
     * What a write changed, for the log's campaign column, where the path
     * does not say and the policy names no argument that does.
     *
     * @param array{tool: string, args: array<string, mixed>} $call
     */
    public static function objectOf(array $call): ?string
    {
        return ($call['args']['path'] ?? null) === self::OFFER_TEST_PUBLISH && is_string($call['args']['approval'] ?? null) ? $call['args']['approval'] : null;
    }

    /**
     * The kind the policy gives a call's tool, and what it changes, as the
     * log's columns hold them.
     *
     * @param array{tool: string, args: array<string, mixed>} $call
     * @param array<string, mixed> $policy
     * @return array{0: string, 1: ?string}
     */
    public static function kindAndObject(array $call, array $policy): array
    {
        $rule = is_array($policy['tools'][$call['tool']] ?? null) ? $policy['tools'][$call['tool']] : [];
        $object = $call['args'][$rule['campaign_arg'] ?? ''] ?? self::objectOf($call);

        return [is_string($rule['kind'] ?? null) ? $rule['kind'] : 'other', $object === null ? null : (string) $object];
    }

    /** Whether the write only pauses something, by its route: for the kill switch, which allows that. */
    public static function pauses(string $method, string $path): bool
    {
        return strtoupper($method) === 'POST' && preg_match(self::PAUSING, $path) === 1;
    }

    /**
     * pauses() for a tool that only routes here carry, so that a check of it
     * is answered as its write is; null for any other name, which does not
     * say what its call does. RouteToolTest holds it to of().
     */
    public static function namedToolPauses(string $tool): ?bool
    {
        if (in_array($tool, Policy::PAUSE_TOOLS, true)) {
            return true;
        }

        return in_array($tool, [...Policy::ENABLE_TOOLS, Policy::TEMPLATE_TOOL, Policy::EVENT_SETTINGS_TOOL, self::GOOGLE_ADS_GEO_BIDS], true) ? false : null;
    }

    /**
     * Whether a write not sent as DELETE removes something. A sync's prune
     * counts unless the body says plainly that it does not: the handler
     * refuses a value it cannot read, and until then it is not known.
     *
     * @param array<string, mixed> $body
     */
    public static function removes(string $method, string $path, array $body): bool
    {
        $method = strtoupper($method);
        foreach (self::REMOVING[$method] ?? [] as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return true;
            }
        }
        if ($method === 'POST') {
            foreach (self::PRUNING as $pattern) {
                if (preg_match($pattern, $path) === 1) {
                    return array_key_exists('prune', $body) && !in_array($body['prune'], [false, 0, '0', 'false', null], true);
                }
            }
        }

        return false;
    }

    /** Whether the tool turns on something on a ChatGPT Ads account, which reads its budgets. */
    public static function isAdActivate(string $tool): bool
    {
        return in_array($tool, Policy::ENABLE_TOOLS, true);
    }
}
