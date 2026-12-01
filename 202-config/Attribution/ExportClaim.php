<?php

declare(strict_types=1);

namespace Prosper202\Attribution;

/**
 * A runner's hold on one export job: the attempt its claim counted and the
 * start it stamped. Every write a run makes names both, so a run whose job
 * was reclaimed as stale and taken again writes nothing, even after a
 * person's retry has set the count back to the same attempt.
 */
final class ExportClaim
{
    public function __construct(
        public readonly int $exportId,
        public readonly int $attempt,
        public readonly int $startedAt,
    ) {
    }
}
