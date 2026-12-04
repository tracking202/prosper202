<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * The shared benchmark a tool may blend in as a prior while the account's
 * own history is short: the stats of the tool's benchmark for the account's
 * group, or null with the reason there is none (ReadResult's reasons). The
 * tools decide how much weight it gets; nothing here changes them.
 */
final class BenchmarkPriorSource
{
    public function __construct(private readonly BenchmarkReader $reader)
    {
    }

    /** @return array{stats: ?array<string, mixed>, group_level: ?string, built_at: ?string, reason: ?string, words: string} */
    public function prior(int $userId, string $tool, int $now): array
    {
        $result = $this->reader->read($userId, $tool, $now);
        if ($result->benchmark === null) {
            return ['stats' => null, 'group_level' => null, 'built_at' => null, 'reason' => $result->reason, 'words' => $result->words];
        }

        return [
            'stats' => $result->benchmark['stats'],
            'group_level' => (string) $result->benchmark['group_level'],
            'built_at' => is_string($result->benchmark['built_at'] ?? null) ? $result->benchmark['built_at'] : null,
            'reason' => null,
            'words' => $result->words,
        ];
    }
}
