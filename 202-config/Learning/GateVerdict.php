<?php

declare(strict_types=1);

namespace Prosper202\Learning;

final class GateVerdict
{
    public function __construct(
        public readonly bool $accepted,
        public readonly int $units,
        public readonly float $meanGain,
        public readonly float $standardError,
        public readonly string $reason,
    ) {
    }
}
