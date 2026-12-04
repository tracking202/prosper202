<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * The source of a tool that is not wired in yet: there is never anything to
 * send. The tools register their own sources (Registry::wire()).
 */
final class NullContributionSource implements ContributionSource
{
    public function monthStats(int $userId, string $month): ?array
    {
        return null;
    }
}
