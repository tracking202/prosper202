<?php

declare(strict_types=1);

namespace Tests\Support;

use Api\V3\Support\IdempotencyReply;
use Api\V3\Support\ServerStateStore;

/**
 * The real state store, with what a sequence test needs around it: each
 * read or write of an Idempotency-Key or a staged change is a step another
 * actor may be scheduled before (Interleavings), and any of them can be made
 * to fail once, before it or after its write landed.
 */
final class SteppedLedgerStore extends ServerStateStore
{
    /** @var array<string, \Throwable> thrown once by the method named, in place of its write */
    public array $failBefore = [];

    /** @var array<string, \Throwable> thrown once by the method named, after its write landed */
    public array $failAfter = [];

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

    public function lookupIdempotent(string $scope, string $key, string $fingerprint = ''): array
    {
        return $this->around(__FUNCTION__, fn (): array => parent::lookupIdempotent($scope, $key, $fingerprint));
    }

    public function claimIdempotent(string $scope, string $key, string $fingerprint = ''): IdempotencyReply
    {
        return $this->around(__FUNCTION__, fn (): IdempotencyReply => parent::claimIdempotent($scope, $key, $fingerprint));
    }

    public function releaseIdempotent(string $scope, string $key): void
    {
        $this->around(__FUNCTION__, fn () => parent::releaseIdempotent($scope, $key));
    }

    public function markIdempotentIndeterminate(string $scope, string $key): void
    {
        $this->around(__FUNCTION__, fn () => parent::markIdempotentIndeterminate($scope, $key));
    }

    public function putIdempotent(string $scope, string $key, array $response, string $fingerprint = ''): void
    {
        $this->around(__FUNCTION__, fn () => parent::putIdempotent($scope, $key, $response, $fingerprint));
    }

    public function stageWriteChange(int $userId, array $change): void
    {
        $this->around(__FUNCTION__, fn () => parent::stageWriteChange($userId, $change));
    }

    public function getStagedChangeForUser(int $userId, string $changeId): ?array
    {
        return $this->around(__FUNCTION__, fn (): ?array => parent::getStagedChangeForUser($userId, $changeId));
    }

    public function updateStagedChange(int $userId, string $changeId, callable $mutator): ?array
    {
        return $this->around(__FUNCTION__, fn (): ?array => parent::updateStagedChange($userId, $changeId, $mutator));
    }

    public function incrementMetric(string $name, int $delta = 1): void
    {
        $this->around(__FUNCTION__, fn () => parent::incrementMetric($name, $delta), false);
    }
}
