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

    public const NO_PROPOSALS_READ = 'The proposed changes could not be read, so none are shown here.';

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
     * The feed and the proposals are files: one that cannot be read is
     * logged and named in `unread`, and the rest is still told.
     *
     * @param list<string> $refs ApiKeyStore::ref() of the user's keys
     * @return array{keys: array<string, array{
     *     areas: array<string, array<string, array{first_at: int, last_at: int}>>,
     *     changes: list<array{entity: string, operation: string, at: int, user_id: int, id: string, name: ?string}>,
     *     proposals: list<array{id: string, method: string, path: string, at: int, status: string}>
     * }>, unread: list<string>} by ref
     * @throws \Prosper202\Database\Exceptions\QueryException when the recorded areas could not be read
     */
    public static function of(Connection $conn, ServerStateStore $store, int $userId, array $refs, int $now): array
    {
        $recorded = ApiKeyActivity::ofUser($conn, $userId);
        $byKeyRef = [];
        $keys = [];
        foreach ($refs as $ref) {
            $byKeyRef['apikey:' . SourceRef::hashDigest($ref)] = $ref;
            $keys[$ref] = ['areas' => $recorded[$ref] ?? [], 'changes' => [], 'proposals' => []];
        }
        $unread = [];
        foreach ($keys === [] ? [] : self::FEED as $entity => [$idField, $nameField]) {
            try {
                $found = $store->changesByKey($entity, $idField, $nameField, array_keys($byKeyRef), self::LISTED);
            } catch (\Throwable $failed) {
                error_log('Key activity: the changes of ' . $entity . ' could not be read: ' . $failed->getMessage());
                $unread[] = 'The changes to ' . self::area($entity) . ' could not be read, so they may be missing here.';
                continue;
            }
            foreach ($found as $keyRef => $feed) {
                $key = &$keys[$byKeyRef[$keyRef]];
                // The feed knows a change even where its request was not recorded.
                $write = $key['areas'][$entity][ApiKeyActivity::WRITE] ?? $feed;
                $key['areas'][$entity][ApiKeyActivity::WRITE] = [
                    'first_at' => min($write['first_at'], $feed['first_at']),
                    'last_at' => max($write['last_at'], $feed['last_at']),
                ];
                $key['changes'] = [...$key['changes'], ...$feed['changes']];
                unset($key);
            }
        }
        [$proposals, $failed] = $keys === [] ? [[], null] : self::proposals($store, $userId, $now);
        foreach ($keys as $ref => $key) {
            ksort($key['areas']);
            usort($key['changes'], static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
            $key['changes'] = array_slice($key['changes'], 0, self::LISTED);
            $key['proposals'] = array_values(array_filter(
                $proposals,
                static fn (array $proposal): bool => ($byKeyRef[$proposal['key_ref']] ?? null) === $ref
            ));
            $keys[$ref] = $key;
        }

        return ['keys' => $keys, 'unread' => $failed === null ? $unread : [...$unread, $failed]];
    }

    /**
     * The user's proposed changes, newest first, and the sentence to show
     * when they could not be read.
     *
     * @return array{0: list<array{id: string, key_ref: string, method: string, path: string, at: int, status: string}>, 1: ?string}
     */
    public static function proposals(ServerStateStore $store, int $userId, int $now): array
    {
        try {
            $changes = $store->listStagedChangesForUser($userId, true);
        } catch (\Throwable $failed) {
            error_log('Key activity: the proposed changes could not be read: ' . $failed->getMessage());

            return [[], self::NO_PROPOSALS_READ];
        }

        return [array_values(array_map(static function (array $change) use ($now): array {
            $status = (string) ($change['status'] ?? '');

            return [
                'id' => (string) ($change['change_id'] ?? ''),
                'key_ref' => (string) ($change['staged_by_key_ref'] ?? ''),
                'method' => (string) ($change['method'] ?? ''),
                'path' => (string) ($change['path'] ?? ''),
                'at' => (int) ($change['created_at_epoch'] ?? 0),
                'status' => $status === 'staged' && $now > (int) ($change['expires_at_epoch'] ?? 0) ? 'expired' : $status,
            ];
        }, $changes)), null];
    }

    /** @param list<array{status: string}> $proposals */
    public static function waiting(array $proposals): int
    {
        return count(array_filter($proposals, static fn (array $proposal): bool => $proposal['status'] === 'staged'));
    }
}
