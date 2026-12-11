<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

use Prosper202\Benchmarks\Rule\Rule;

/**
 * One field of a contribution: the payload key it is sent under, the
 * provider figure it is made from, the rule that buckets it, and what it
 * means in plain words (shown beside the preview).
 */
final class Field
{
    public function __construct(
        public readonly string $name,
        public readonly string $from,
        public readonly Rule $rule,
        public readonly string $label
    ) {
    }
}
