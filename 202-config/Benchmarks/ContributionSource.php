<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * Where a tool's figures come from. Each tool ships one; the definition
 * says which keys it answers and PayloadBuilder buckets them.
 *
 * windowStats() answers the exact, un-bucketed figures of $userId's account
 * over the 12 months up to $asOf, keyed as the definition names them: each
 * group and value field's Field::$from, each of its gates(), and
 * days_of_data (the days of the window the account has data for, which
 * must be at least MINIMUM_DAYS). It answers null when the account
 * has nothing for the tool. A read that fails throws; it is never null
 * (CLAUDE.md #11), since null says "nothing to send".
 */
interface ContributionSource
{
    /** The common gate every source answers. */
    public const DAYS_OF_DATA = 'days_of_data';
    /** Days of data a contribution needs (the contract's 90). */
    public const MINIMUM_DAYS = 90;

    /** @return array<string, mixed>|null */
    public function windowStats(int $userId, int $asOf): ?array;
}
