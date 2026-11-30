<?php

declare(strict_types=1);

namespace Tests\Support;

use Api\V3\Support\ServerStateStore;
use Api\V3\Support\SyncEngine;

/**
 * A sync engine whose run is a test's closure and ends as it says: the
 * counts it returns (synced, skipped, failed) or what it throws. Each run is
 * a step another actor may be scheduled before (Interleavings).
 */
final class OutcomeSyncEngine extends SyncEngine
{
    public int $runs = 0;

    /** @param \Closure(): array{synced?: int, skipped?: int, failed?: int} $during */
    public function __construct(ServerStateStore $store, private readonly \Closure $during)
    {
        parent::__construct($store);
    }

    public function execute(
        array $sourceProfile,
        array $targetProfile,
        string $entityArg = 'all',
        array $options = [],
        ?callable $eventLogger = null
    ): array {
        $this->runs++;
        Interleavings::step('execute');
        $counts = ($this->during)() + ['synced' => 0, 'skipped' => 0, 'failed' => 0, 'pruned' => 0, 'errors' => []];
        Interleavings::step('executed');

        return ['entity' => $entityArg, 'results' => ['campaigns' => $counts], 'mappings' => []];
    }
}
