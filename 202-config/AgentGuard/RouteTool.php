<?php

declare(strict_types=1);

namespace Prosper202\AgentGuard;

use Prosper202\AdPlatforms\AdConnectionInputException;
use Prosper202\AdPlatforms\OpenAiAds\OpenAiAdsCampaigns;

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
    private const AD_OBJECT = '#^/ad-connections/([1-9][0-9]*)/(campaigns|ad-groups|ads)/([^/]+)/(pause|activate|template|event-settings)$#D';
    private const AD_GROUP_TARGET = '#^/ad-connections/([1-9][0-9]*)/ad-groups/([^/]+)/target$#D';
    private const AD_GROUP_CREATE = '#^/ad-connections/([1-9][0-9]*)/campaigns/([^/]+)/ad-groups$#D';
    /**
     * Writes not sent as DELETE that remove what they name, or set what is
     * removed later: each is checked as a delete. A rule set replaces every
     * rule, so it is one whatever it keeps. RouteToolTest holds the list to
     * the routes.
     */
    public const REMOVING = [
        'POST' => [
            '#^/clicks/delete$#D',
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

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $policy
     * @param array<string, mixed> $body the request body
     * @param array<string, mixed>|null $preview the server's saved preview, when applying a staged write
     * @return array{tool: string, args: array<string, string|int>}
     */
    public static function of(string $method, string $path, string $area, array $policy, array $body = [], ?array $preview = null): array
    {
        $method = strtoupper($method);
        $tools = is_array($policy['tools'] ?? null) ? $policy['tools'] : [];
        if ($method === 'POST' && preg_match(self::AD_GROUP_TARGET, $path, $m) === 1) {
            $args = ['connection_id' => (int) $m[1], 'level' => 'ad-groups', 'object_id' => rawurldecode($m[2])];
            try {
                $args['target_micros'] = OpenAiAdsCampaigns::micros($body['target'] ?? null, 'target');
            } catch (AdConnectionInputException) {
                // The guard's bid check refuses a request with no usable amount.
            }

            return ['tool' => Policy::AD_GROUP_TARGET_TOOL, 'args' => $args];
        }
        if ($method === 'POST' && preg_match(self::AD_GROUP_CREATE, $path, $m) === 1) {
            // Anything but paused is held as active (#11): the handler refuses
            // an unknown status, and a saved preview without one is not paused.
            $status = $preview === null ? ($body['status'] ?? 'paused') : ($preview['create']['status'] ?? null);
            if ($status !== 'paused') {
                return [
                    'tool' => 'ad_group_activate',
                    'args' => ['connection_id' => (int) $m[1], 'level' => 'campaigns', 'object_id' => rawurldecode($m[2])],
                ];
            }
        }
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
        $candidates = $method === 'DELETE' || self::removes($method, $path, $body)
            ? [$area . '.delete', Policy::DELETE_TOOL]
            : [$area . '.write', Policy::SETUP_TOOL];
        foreach ($candidates as $name) {
            if (array_key_exists($name, $tools)) {
                return ['tool' => $name, 'args' => ['method' => $method, 'path' => $path]];
            }
        }

        return ['tool' => $candidates[0], 'args' => ['method' => $method, 'path' => $path]];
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

    /** @param array{tool: string, args: array<string, mixed>} $call */
    public static function isActiveAdGroupCreate(array $call): bool
    {
        return $call['tool'] === 'ad_group_activate' && ($call['args']['level'] ?? null) === 'campaigns';
    }

    /** Whether the tool turns on something on a ChatGPT Ads account, which reads its budgets. */
    public static function isAdActivate(string $tool): bool
    {
        return in_array($tool, Policy::ENABLE_TOOLS, true);
    }
}
