<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

use Prosper202\Database\Connection;

/**
 * Deleting a user deletes what it shared: UserDataPurge::deleteUser() calls
 * this inside its transaction, with the user row already locked and before
 * the purge removes the account's benchmark rows. An account that ever got a
 * contributor id gets a queued delete of every tool, keyed by that id and the
 * install hash it sent under; the purge keeps delete rows, and the hourly
 * retry (BenchmarkDeletes::retryQueued()) sends it with the install's
 * identity, since the account is no longer one, until the service confirms
 * it. Nothing is sent here: the user's delete does not wait on the service.
 */
final class DeletedUserBenchmarks
{
    private function __construct()
    {
    }

    /** The queued delete's send id, or null when the account never had a contributor id. */
    public static function queueDelete(Connection $conn, int $userId, int $now): ?int
    {
        $store = new BenchmarkStore($conn, Registry::forDatabase($conn->writeConnection()));
        $contributorId = $store->settingsForUpdate($userId)['contributor_id'];
        if ($contributorId === null) {
            return null;
        }

        return $store->queueDelete($userId, BenchmarkStore::EVERY_TOOL, $contributorId, $store->installHashOf($userId),
            PayloadBuilder::deletion($contributorId, null), $now);
    }
}
