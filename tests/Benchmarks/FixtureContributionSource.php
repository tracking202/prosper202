<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

use Prosper202\Benchmarks\ContributionSource;

/** A source answering set figures per account and month, and recording what it was asked. */
final class FixtureContributionSource implements ContributionSource
{
    /** @var list<array{int, string}> */
    public array $asked = [];

    /** @param array<int, array<string, array<string, mixed>>> $figures user id => month => figures */
    public function __construct(public array $figures = [])
    {
    }

    public function monthStats(int $userId, string $month): ?array
    {
        $this->asked[] = [$userId, $month];

        return $this->figures[$userId][$month] ?? null;
    }
}
