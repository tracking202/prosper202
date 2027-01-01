<?php

declare(strict_types=1);

namespace Prosper202\Learning;

/**
 * A value fitted on the account's own data, before the backtest has judged
 * it. $value has the same shape as the setting's expert default.
 *
 * @phpstan-type Json array<string, mixed>
 */
final class Candidate
{
    /**
     * @param array<string, mixed> $value
     * @param array<string, mixed> $evidence a short summary for people: counts, windows, fit quality
     */
    public function __construct(
        public readonly array $value,
        public readonly int $evidenceCount,
        public readonly array $evidence = [],
    ) {
        if ($evidenceCount < 0) {
            throw new \InvalidArgumentException("Evidence count must not be negative, got {$evidenceCount}");
        }
    }
}
