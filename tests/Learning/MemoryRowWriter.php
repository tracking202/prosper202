<?php

declare(strict_types=1);

namespace Tests\Learning;

use Prosper202\Learning\LearnedRow;
use Prosper202\Learning\LearnedRowWriter;
use Prosper202\Learning\Subject;

/** LearnedSettingStore::recordOutcome()'s contract in memory, for LearningRun's unit tests. */
final class MemoryRowWriter implements LearnedRowWriter
{
    /** @var array<string, LearnedRow> */
    public array $rows = [];

    public function recordOutcome(int $userId, string $key, Subject $subject, int $now, callable $build): bool
    {
        $id = "$userId:$key:{$subject->kind}:{$subject->id}";
        $prev = $this->rows[$id] ?? null;
        if ($prev !== null && $prev->isHeld()) {
            return false;
        }
        $next = $build($prev);
        if ($next === null) {
            return false;
        }
        LearnedRow::encode($next->default);
        $this->rows[$id] = $next;

        return true;
    }

    public function row(int $userId, string $key, Subject $subject): ?LearnedRow
    {
        return $this->rows["$userId:$key:{$subject->kind}:{$subject->id}"] ?? null;
    }
}
