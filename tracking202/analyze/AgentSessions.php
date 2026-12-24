<?php

declare(strict_types=1);

namespace Tracking202\Analyze;

use Api\V3\Controllers\ReportsController;
use Prosper202\Click\AgentCatalog;

/**
 * Analyze › Bot Clicks' AI agents table: GET /reports/groups?by=agent_kind,
 * agent,agent_proof from the API's own controller, as one row per agent.
 * "Agent sessions" are the clicks of the agents that act for a person and of
 * the unknown ones; a crawler's are counted apart. One click is one session.
 */
final class AgentSessions
{
    private function __construct()
    {
    }

    /**
     * @param array<string, string> $params the page's window and filters
     * @return array{sessions: int, person: int, unknown: int, crawler: int,
     *   agents: list<array{name: string, kind: string, clicks: int, verified: int, leads: int}>}
     */
    public static function read(ReportsController $reports, array $params): array
    {
        return self::shape($reports->groups(['by' => 'agent_kind,agent,agent_proof'] + $params));
    }

    /**
     * @param array<string, mixed> $groups
     * @return array{sessions: int, person: int, unknown: int, crawler: int,
     *   agents: list<array{name: string, kind: string, clicks: int, verified: int, leads: int}>}
     */
    public static function shape(array $groups): array
    {
        $clicks = [AgentCatalog::PERSON => 0, AgentCatalog::UNKNOWN => 0, AgentCatalog::CRAWLER => 0];
        $agents = array_fill_keys(array_keys($clicks), []);
        foreach ($groups['data'] as $kind) {
            // The clicks from no agent.
            if ($kind['id'] === null) {
                continue;
            }
            $clicks[$kind['name']] = (int) $kind['total_clicks'];
            foreach ($kind['children'] as $agent) {
                $verified = array_filter(
                    $agent['children'],
                    static fn (array $proof): bool => $proof['name'] === AgentCatalog::PROOFS[2]
                );
                $agents[$kind['name']][] = [
                    'name' => (string) $agent['name'],
                    'kind' => (string) $kind['name'],
                    'clicks' => (int) $agent['total_clicks'],
                    'verified' => (int) array_sum(array_column($verified, 'total_clicks')),
                    'leads' => (int) $agent['total_leads'],
                ];
            }
        }
        foreach ($agents as &$rows) {
            usort($rows, static fn (array $a, array $b): int
                => $b['clicks'] <=> $a['clicks'] ?: $a['name'] <=> $b['name']);
        }
        unset($rows);

        return [
            'sessions' => $clicks[AgentCatalog::PERSON] + $clicks[AgentCatalog::UNKNOWN],
            'person' => $clicks[AgentCatalog::PERSON],
            'unknown' => $clicks[AgentCatalog::UNKNOWN],
            'crawler' => $clicks[AgentCatalog::CRAWLER],
            'agents' => array_merge(...array_values($agents)),
        ];
    }
}
