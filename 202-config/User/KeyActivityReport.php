<?php

declare(strict_types=1);

namespace Prosper202\User;

use Api\V3\Support\ServerStateStore;
use Prosper202\Conversion\Ledger\SourceRef;
use Prosper202\Database\Connection;

/**
 * What Account › Key activity says of one user's keys: the areas each used
 * (ApiKeyActivity), the single changes the change feed still holds of it,
 * and the proposals it made.
 */
final class KeyActivityReport
{
    /** The changes and the proposals listed of one key. */
    public const LISTED = 10;

    /** The records the change feed keeps one by one => their id and name fields. */
    public const FEED = [
        'campaigns' => ['aff_campaign_id', 'aff_campaign_name'],
        'aff-networks' => ['aff_network_id', 'aff_network_name'],
        'ppc-networks' => ['ppc_network_id', 'ppc_network_name'],
        'ppc-accounts' => ['ppc_account_id', 'ppc_account_name'],
        'landing-pages' => ['landing_page_id', 'landing_page_nickname'],
        'text-ads' => ['text_ad_id', 'text_ad_name'],
        'trackers' => ['tracker_id', null],
    ];

    /** An area of the API where its own word is not the pages'. */
    private const AREAS = [
        'aff-networks' => 'Categories',
        'ppc-networks' => 'Traffic sources',
        'ppc-accounts' => 'Traffic source accounts',
        'trackers' => 'Tracking links',
        'rotators' => 'Redirectors',
        'ltv' => 'Customers and lifetime value',
        'apps' => 'Mobile apps',
        'maxx' => 'Maxx page tests',
        'learning' => 'Learnings',
        'sync' => 'Sync and the change feed',
        'staged-changes' => 'Proposed changes',
        'agent-guard' => 'AI agent limits',
        'users' => 'Users and settings',
    ];

    public static function area(string $area): string
    {
        return self::AREAS[$area] ?? ucfirst(str_replace('-', ' ', $area));
    }

    /**
     * @param list<string> $refs ApiKeyStore::ref() of the user's keys
     * @return array<string, array{
     *     areas: array<string, array<string, array{first_at: int, last_at: int}>>,
     *     changes: list<array{entity: string, operation: string, at: int, user_id: int, id: string, name: ?string}>,
     *     proposals: list<array{method: string, path: string, at: int, status: string}>
     * }> by ref
     */
    public static function of(Connection $conn, ServerStateStore $store, int $userId, array $refs, int $now): array
    {
        $byKeyRef = [];
        $report = [];
        foreach ($refs as $ref) {
            $byKeyRef['apikey:' . SourceRef::hashDigest($ref)] = $ref;
            $report[$ref] = ['areas' => [], 'changes' => [], 'proposals' => []];
        }
        if ($report === []) {
            return [];
        }
        $written = [];
        foreach (array_intersect_key(ApiKeyActivity::ofUser($conn, $userId), $report) as $ref => $areas) {
            $report[$ref]['areas'] = $areas;
            $written += array_filter($areas, static fn (array $kinds): bool => isset($kinds[ApiKeyActivity::WRITE]));
        }
        // A feed file can be tens of megabytes: only those these keys wrote to are read.
        foreach ($store->changesByKey(array_intersect_key(self::FEED, $written), array_keys($byKeyRef), self::LISTED) as $keyRef => $changes) {
            $report[$byKeyRef[$keyRef]]['changes'] = $changes;
        }
        foreach ($store->listStagedChangesForUser($userId) as $change) {
            $ref = $byKeyRef[(string) ($change['staged_by_key_ref'] ?? '')] ?? null;
            if ($ref === null || count($report[$ref]['proposals']) >= self::LISTED) {
                continue;
            }
            $status = (string) ($change['status'] ?? '');
            $report[$ref]['proposals'][] = [
                'method' => (string) ($change['method'] ?? ''),
                'path' => (string) ($change['path'] ?? ''),
                'at' => (int) ($change['created_at_epoch'] ?? 0),
                'status' => $status === 'staged' && $now > (int) ($change['expires_at_epoch'] ?? 0) ? 'expired' : $status,
            ];
        }

        return $report;
    }
}
