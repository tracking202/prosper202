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
    private const AD_OBJECT = '#^/ad-connections/([1-9][0-9]{0,9})/(campaigns|ad-groups|ads)/([^/]+)/(pause|activate|template|event-settings)$#D';

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $policy
     * @return array{tool: string, args: array<string, string|int>}
     */
    public static function of(string $method, string $path, string $area, array $policy): array
    {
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
        $candidates = $method === 'DELETE'
            ? [$area . '.delete', Policy::DELETE_TOOL]
            : [$area . '.write', Policy::SETUP_TOOL];
        foreach ($candidates as $name) {
            if (array_key_exists($name, $tools)) {
                return ['tool' => $name, 'args' => ['method' => $method, 'path' => $path]];
            }
        }

        return ['tool' => $candidates[0], 'args' => ['method' => $method, 'path' => $path]];
    }

    /** Whether the tool turns on something on a ChatGPT Ads account, which reads its budgets. */
    public static function isAdActivate(string $tool): bool
    {
        return in_array($tool, Policy::ENABLE_TOOLS, true);
    }
}
