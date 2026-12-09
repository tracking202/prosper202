<?php

declare(strict_types=1);

namespace Prosper202\Learning;

use DateTimeImmutable;
use DateTimeZone;
use Prosper202\Database\Connection;

/**
 * Everything a learner may read: one account, its zone, the time the run
 * treats as now, and the moment it must stop by. A learner reads only this
 * account's rows (#27).
 */
final class LearningContext
{
    public function __construct(
        public readonly Connection $db,
        public readonly int $userId,
        public readonly DateTimeZone $zone,
        public readonly DateTimeImmutable $now,
        public readonly float $deadline,
    ) {
        if ($userId < 1) {
            throw new \InvalidArgumentException("User id must be at least 1, got {$userId}");
        }
    }

    public function secondsLeft(): float
    {
        return $this->deadline - microtime(true);
    }
}
