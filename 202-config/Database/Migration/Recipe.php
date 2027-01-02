<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

/** One step or part of a step of the upgrade, as Ladder lists it: what it does to any database it meets. */
final readonly class Recipe
{
    /**
     * @param string $id never given to anything else, and never changed
     * @param ?\Closure(Forecast): void $changes what it does to the schema; null where that is not written down
     * @param array<string, string> $rewrites the tables whose rows it may write, and what it writes in them
     * @param list<string> $reads the tables it reads from end to end
     * @param ?string $stopsOldVersion why the version before cannot go on beside it, where the changes do not show it
     * @param bool $loses whether something stored now is gone after it
     * @param bool $once whether a finished run is recorded and never repeated (_upgrade_once())
     * @param ?\Closure(Forecast): bool $applies null for always
     * @param ?string $remaining counts what it has left to do, 0 once it is done; null where no read can tell
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $revision,
        public bool $frozen = false,
        public ?\Closure $changes = null,
        public array $rewrites = [],
        public array $reads = [],
        public ?string $stopsOldVersion = null,
        public bool $loses = false,
        public bool $once = false,
        public ?\Closure $applies = null,
        public ?string $remaining = null,
    ) {
    }
}
