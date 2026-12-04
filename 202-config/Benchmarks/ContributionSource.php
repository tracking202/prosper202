<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * Where a tool's figures for a month come from. Each tool ships one; the
 * definition says which keys it answers and PayloadBuilder buckets them.
 *
 * monthStats() answers the exact, un-bucketed figures of $userId's account
 * for $month (YYYY-MM, in the account's own zone), keyed as the definition's
 * fields name them in Field::$from, or null when the account has nothing to
 * send for that month. A read that fails throws; it is never null (CLAUDE.md
 * #11), since null says "nothing to send".
 */
interface ContributionSource
{
    /** @return array<string, mixed>|null */
    public function monthStats(int $userId, string $month): ?array;
}
