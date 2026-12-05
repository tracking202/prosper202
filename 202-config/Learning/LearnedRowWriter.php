<?php

declare(strict_types=1);

namespace Prosper202\Learning;

/** Where LearningRun records what a check found (LearnedSettingStore::recordOutcome()). */
interface LearnedRowWriter
{
    /**
     * Write what $build answers for the row as it stands under lock; a held
     * row is never passed to $build or changed, and the answer is false.
     *
     * @param callable(?LearnedRow): ?LearnedRow $build
     */
    public function recordOutcome(int $userId, string $key, Subject $subject, int $now, callable $build): bool;
}
