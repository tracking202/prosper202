<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

use Prosper202\Benchmarks\ContributionSource;

/** A source answering set figures per account, and recording what it was asked. */
final class FixtureContributionSource implements ContributionSource
{
    /** @var list<array{int, int}> */
    public array $asked = [];

    /** @param array<int, array<string, mixed>> $figures user id => figures */
    public function __construct(public array $figures = [])
    {
    }

    public function windowStats(int $userId, int $asOf): ?array
    {
        $this->asked[] = [$userId, $asOf];

        return $this->figures[$userId] ?? null;
    }
}
