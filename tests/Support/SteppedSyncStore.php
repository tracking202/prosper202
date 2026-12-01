<?php

declare(strict_types=1);

namespace Tests\Support;

use Api\V3\Support\ServerStateStore;

/**
 * The real state store, with what a sequence test needs around it: each
 * read or write of a job or an Idempotency-Key is a step another actor may
 * be scheduled before (Interleavings), any write can be made to fail once,
 * before it or after it landed, and every write of a job is noted with the
 * status the file held before and after.
 */
final class SteppedSyncStore extends ServerStateStore
{
    /** @var array<string, \Throwable> thrown once by the method named, in place of its write */
    public array $failBefore = [];

    /** @var array<string, \Throwable> thrown once by the method named, after its write landed */
    public array $failAfter = [];

    /** @var list<array{id: string, from: mixed, to: mixed}> the status in the job's file around each changeJob() */
    public array $moves = [];

    /**
     * Locks this handle takes that no other handle sees, as on a host
     * sharing the state directory whose flock() does not reach this one:
     * the job and pair locks are taken and hold nothing.
     */
    public bool $locksUnseen = false;

    /**
     * @template T
     * @param callable(): T $do
     * @return T
     */
    private function around(string $method, callable $do, bool $step = true): mixed
    {
        if ($step) {
            Interleavings::step($method);
        }
        if (isset($this->failBefore[$method])) {
            $failure = $this->failBefore[$method];
            unset($this->failBefore[$method]);
            throw $failure;
        }
        $answer = $do();
        if (isset($this->failAfter[$method])) {
            $failure = $this->failAfter[$method];
            unset($this->failAfter[$method]);
            throw $failure;
        }

        return $answer;
    }

    /** The status in the job's file, read past every seam; null when there is no file or no status. */
    public function storedStatus(string $jobId): mixed
    {
        $raw = @file_get_contents($this->baseDir() . '/jobs/' . $jobId . '.json');
        $job = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($job) ? ($job['status'] ?? null) : null;
    }

    public function getJob(string $jobId): ?array
    {
        return $this->around(__FUNCTION__, fn (): ?array => parent::getJob($jobId));
    }

    public function changeJob(string $jobId, callable $change): ?array
    {
        return $this->around(__FUNCTION__, function () use ($jobId, $change): ?array {
            $from = $this->storedStatus($jobId);
            try {
                return parent::changeJob($jobId, $change);
            } finally {
                $this->moves[] = ['id' => $jobId, 'from' => $from, 'to' => $this->storedStatus($jobId)];
            }
        });
    }

    public function listJobs(array $states = [], int $limit = 50): array
    {
        return $this->around(__FUNCTION__, fn (): array => parent::listJobs($states, $limit));
    }

    public function createJob(array $payload, int $actorUserId, array $fields = []): array
    {
        return $this->around(__FUNCTION__, fn (): array => parent::createJob($payload, $actorUserId, $fields));
    }

    public function acquireJobLock(string $jobId): callable
    {
        return $this->around(
            __FUNCTION__,
            fn (): callable => $this->locksUnseen ? static function (): void {
            } : parent::acquireJobLock($jobId)
        );
    }

    public function acquirePairLock(string $sourceKey, string $targetKey): callable
    {
        return $this->locksUnseen ? static function (): void {
        } : parent::acquirePairLock($sourceKey, $targetKey);
    }

    public function reserveIdempotent(string $scope, string $key, string $fingerprint = ''): array
    {
        return $this->around(__FUNCTION__, fn (): array => parent::reserveIdempotent($scope, $key, $fingerprint));
    }

    public function putIdempotent(string $scope, string $key, array $response, string $fingerprint = ''): void
    {
        $this->around(__FUNCTION__, fn () => parent::putIdempotent($scope, $key, $response, $fingerprint));
    }

    public function releaseIdempotent(string $scope, string $key): void
    {
        $this->around(__FUNCTION__, fn () => parent::releaseIdempotent($scope, $key));
    }

    public function markIdempotentIndeterminate(string $scope, string $key): void
    {
        $this->around(__FUNCTION__, fn () => parent::markIdempotentIndeterminate($scope, $key));
    }

    public function appendAudit(array $record): void
    {
        // A step: a job's end and its audit record are two writes, and
        // another request may find the job between them.
        $this->around(__FUNCTION__, fn () => parent::appendAudit($record));
    }

    /**
     * The real lock, taken without waiting once the explorer schedules this
     * actor; until another actor lets it go, this one is not scheduled
     * (Interleavings::waitUntil()), as a process waits in flock().
     */
    public function acquirePairQueueLock(string $sourceUrl, string $targetUrl, bool $wait = true): ?callable
    {
        Interleavings::waitUntil(__FUNCTION__, function () use ($sourceUrl, $targetUrl): bool {
            $probe = parent::acquirePairQueueLock($sourceUrl, $targetUrl, false);
            if ($probe === null) {
                return false;
            }
            $probe();

            return true;
        });

        return parent::acquirePairQueueLock($sourceUrl, $targetUrl, false)
            ?? throw new \LogicException('the queue lock was held when this actor was scheduled');
    }

    public function appendJobEvent(string $jobId, string $level, string $message, array $data = []): void
    {
        $this->around(__FUNCTION__, fn () => parent::appendJobEvent($jobId, $level, $message, $data), false);
    }

    public function incrementMetric(string $name, int $delta = 1): void
    {
        $this->around(__FUNCTION__, fn () => parent::incrementMetric($name, $delta), false);
    }

    public function saveSyncManifest(string $pairKey, array $manifest): void
    {
        $this->around(__FUNCTION__, fn () => parent::saveSyncManifest($pairKey, $manifest), false);
    }
}
