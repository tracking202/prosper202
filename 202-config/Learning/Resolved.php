<?php

declare(strict_types=1);

namespace Prosper202\Learning;

use DateTimeImmutable;

/**
 * The value a reader should use: the learned one when it passed the gate and
 * is current, the expert default otherwise. $source says which.
 */
final class Resolved
{
    public const string LEARNED = 'learned';
    public const string DEFAULT = 'default';

    /**
     * @param array<string, mixed> $value
     * @param array<string, mixed>|null $evidence
     */
    public function __construct(
        public readonly array $value,
        public readonly string $source,
        public readonly ?array $evidence = null,
        public readonly ?DateTimeImmutable $fittedAt = null,
        public readonly ?GateVerdict $verdict = null,
    ) {
        if ($source !== self::LEARNED && $source !== self::DEFAULT) {
            throw new \InvalidArgumentException("Resolved source must be learned or default, got '{$source}'");
        }
    }

    public function isLearned(): bool
    {
        return $this->source === self::LEARNED;
    }
}
