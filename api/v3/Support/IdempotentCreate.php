<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\ErrorCode;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\RequestContext;

/**
 * Single-create idempotency: when a POST create carries an Idempotency-Key
 * header, the response is recorded and replayed on a retry with the same
 * key, so a retried create cannot duplicate the row. Which endpoint was
 * called and what body it carried are a fingerprint stored beside the
 * record, not part of the storage scope: reusing a key for anything else is
 * refused (422), where a scope that varied with the request would have filed
 * it separately and created a second row — the duplicate the key was sent
 * to prevent. Replays carry idempotent_replay: true. API-key creation is
 * deliberately not wrapped — its response contains the secret, which must
 * never persist in the server-state store.
 *
 * Whether a failed create spends its key is decided by what the handler
 * threw: WriteCommittedException (the row exists) spends it, anything else
 * (nothing was written) frees it for a corrected retry.
 */
final class IdempotentCreate
{
    /**
     * @param ServerStateStore|(\Closure(): ServerStateStore) $stateStore a closure is called only when a
     *        request sends an Idempotency-Key: building the store reads the install's id
     */
    public function __construct(
        private readonly ServerStateStore|\Closure $stateStore,
        private readonly int $actorUserId,
    ) {
    }

    private function store(): ServerStateStore
    {
        return $this->stateStore instanceof \Closure ? ($this->stateStore)() : $this->stateStore;
    }

    /**
     * @param array<string, mixed> $requestPayload
     * @param callable(): array<string, mixed> $op
     * @return array<string, mixed>
     */
    public function __invoke(string $operation, array $requestPayload, callable $op): array
    {
        $key = trim((string)(RequestContext::header('idempotency-key') ?? ''));
        if ($key === '') {
            return $op();
        }
        $scope = ServerStateStore::idempotencyScopeForUser($this->actorUserId);
        $fingerprint = ServerStateStore::idempotencyFingerprint('create:' . $operation, $requestPayload);
        // Claim the key atomically: a plain read-then-write left a
        // window where two concurrent retries both missed the record and
        // both created a row.
        $replay = self::claimOrReplay(
            $this->store(),
            $scope,
            $key,
            $fingerprint,
            'This Idempotency-Key was already used for a different request. Resend the original '
            . 'request — same endpoint, same body — to replay its recorded response, or send a '
            . 'new Idempotency-Key to create something different.',
            'A previous request with this Idempotency-Key did not finish, so whether it created '
            . 'the record is unknown and this key can be neither replayed nor reused. Check '
            . 'whether the record exists, then retry with a new Idempotency-Key if it does not.'
        );
        if ($replay !== null) {
            return $replay;
        }
        try {
            $response = $op();
        } catch (WriteCommittedException $e) {
            // The row exists; only the steps after it failed. Releasing
            // the claim would invite a retry that creates a second row,
            // so the key is marked spent — from the very next retry, not
            // once the claim ages out.
            $this->store()->markIdempotentIndeterminate($scope, $key);
            throw $e;
        } catch (\Throwable $e) {
            // Nothing was written, so free the key: the caller can
            // correct and retry rather than being told a request is in
            // flight.
            $this->store()->releaseIdempotent($scope, $key);
            throw $e;
        }
        $this->store()->putIdempotent($scope, $key, $response, $fingerprint);
        return $response;
    }

    /**
     * Claim $key for the caller's operation, before its first write: null
     * when the caller now holds it, or the response an earlier request
     * recorded, to answer with. The caller ends its claim with
     * putIdempotent(), or releaseIdempotent() when it wrote nothing, or
     * markIdempotentIndeterminate() when it cannot say what it wrote.
     *
     * @return ?array<string, mixed>
     * @throws ValidationException the key names a different request
     * @throws ConflictException another request holds the key, or one did not finish ($indeterminate says what to check)
     */
    public static function claimOrReplay(
        ServerStateStore $store,
        string $scope,
        string $key,
        string $fingerprint,
        string $mismatch,
        string $indeterminate
    ): ?array {
        $reservation = $store->reserveIdempotent($scope, $key, $fingerprint);

        return match ($reservation['state']) {
            'claimed' => null,
            'replay' => array_replace($reservation['response'] ?? [], ['idempotent_replay' => true]),
            'mismatch' => throw (new ValidationException(
                $mismatch,
                ['idempotency_key' => 'Already used for a different request']
            ))->coded(ErrorCode::IDEMPOTENCY_KEY_REUSED),
            'in_flight' => throw (new ConflictException(
                'A request with this Idempotency-Key is still in flight; retry once it completes '
                . 'to receive the recorded response.'
            ))->coded(ErrorCode::IDEMPOTENCY_IN_FLIGHT),
            // The holder died without recording a response. Running it again
            // could duplicate what the key exists to prevent, so it stays spent.
            'indeterminate' => throw (new ConflictException($indeterminate))
                ->coded(ErrorCode::IDEMPOTENCY_INDETERMINATE),
        };
    }
}
