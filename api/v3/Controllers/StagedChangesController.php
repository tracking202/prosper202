<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Auth;
use Api\V3\AuthException;
use Api\V3\InsufficientScopeException;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\Support\ServerStateStore;
use Api\V3\Support\StagedChangeStatus;
use Prosper202\Lifecycle\UnknownState;

/**
 * Staged writes: the model (or any caller) proposes an operator-surface
 * mutation; a person applies or discards it. Modeled on the staged-change
 * ledger in Anthropic's commerce-agents reference: server-issued change ids,
 * guardrails re-checked at apply time (here, the write handler re-runs in
 * full against current state and the applier's authorization), an
 * actor-stamped audit trail, and expiry so stale proposals cannot fire.
 *
 * The controller owns record lifecycle and authorization; the router owns
 * dispatch, so apply() takes the dispatcher as a callable.
 */
final class StagedChangesController
{
    public const STATUS_STAGED = StagedChangeStatus::Staged->value;
    public const STATUS_APPLYING = StagedChangeStatus::Applying->value;
    public const STATUS_APPLIED = StagedChangeStatus::Applied->value;
    public const STATUS_DISCARDED = StagedChangeStatus::Discarded->value;

    /**
     * Where a change whose apply process died mid-dispatch is closed. The
     * write may or may not have landed — nothing readable from here can say
     * which — so the record is never reopened; only the process that held
     * the claim, returning with its write landed, still records `applied`.
     */
    public const STATUS_APPLY_INTERRUPTED = StagedChangeStatus::ApplyInterrupted->value;

    public const DEFAULT_TTL_SECONDS = 86400;

    /**
     * How long a change may sit in `applying` before its claimant counts as
     * dead. Without a bound, a process killed mid-dispatch (fatal, execution
     * timeout, worker kill) strands the change in `applying` forever, since
     * apply and discard both require `staged`. Past this bound the record is
     * closed as apply_interrupted — never reopened for a second dispatch:
     * the process may have died *after* its handler committed, so re-running
     * could duplicate a create, and discarding could record that a write
     * which actually executed was abandoned.
     */
    public const STALE_APPLYING_SECONDS = 900;

    /**
     * Payload keys whose values are secrets. A staged change is persisted as
     * JSON and shown to every reviewer, so these must never be recorded;
     * staging such a write is refused rather than silently redacted, since a
     * redacted proposal could not be applied faithfully.
     */
    private const SECRET_PAYLOAD_KEYS = [
        'user_pass', 'verify_user_pass', 'password', 'passwd', 'pass',
        'api_key', 'apikey', 'secret', 'token', 'private_key',
    ];

    /**
     * Substrings that make a key a credential whatever its prefix. An
     * exact-name list cannot keep up with the fields that actually exist:
     * `202_users_pref` alone carries `ipqs_api_key` and
     * `user_slack_incoming_webhook`, neither of which matches a name above,
     * and both are writable through the stageable
     * `PUT /users/{id}/preferences`. Matching wrongly costs only "perform
     * this write directly", which is the safe direction to fail. The field
     * names the v3 write surface accepts were checked against this list when
     * it was written and the only matches were genuine credentials;
     * StagedChangesControllerTest guards that direction as fields are added.
     *
     * The needles are chosen against the real column sets in
     * `202-config/Database/Tables/`, not by shape alone, because the write
     * result of `PUT /users/{id}/preferences` is the whole row (served by
     * ServedPreferences, which answers a secret only as `{"stored": …}`, so
     * these needles are the second line) and a needle that matches an
     * ordinary column makes the applied write unreadable. Across all 605
     * columns defined there:
     *   'cb_key'          -> cb_key (the ClickBank secret key) only
     *   'site_key'        -> lpo_site_key only
     *   'api_signature'   -> zaxaa_api_signature only
     *   'bridge_config'   -> lpo_bridge_config only
     *   'revcontent_user' -> revcontent_user_id and revcontent_user_secret only
     * The broader forms were measured and rejected: '_key' also matches
     * export_keyword*, user_pref_keyword and user_keyword_searched_or_bidded;
     * 'signature' also matches attribution_signature and signature_state;
     * 'config' also matches config and weighting_config.
     *
     * `bridge_config` is the odd one out and is here on different grounds:
     * the *name* is not a credential, but the value is a JSON document whose
     * `ctx_key` member is the derived t202ctx signing key (see
     * `Prosper202\Lpo\CtxToken`). This matcher reads key names, so it can
     * only ever redact that column whole — parsing someone else's JSON to
     * redact a member is not something this class should be doing.
     * PreferenceSecretCoverageTest fails when a `202_users_pref` column
     * ServedPreferences does not serve is not matched here.
     */
    private const SECRET_KEY_SUBSTRINGS = [
        'api_key', 'apikey', 'password', 'passwd', 'secret',
        'token', 'private_key', 'webhook', 'credential',
        'cb_key', 'site_key', 'api_signature', 'bridge_config', 'revcontent_user',
    ];

    /**
     * Routes whose *path* carries a secret, mapped to the reason. A staged
     * change stores `path` verbatim and shows it — plus the `summary` built
     * from it — to every reviewer, so a credential in the path would sit in
     * the state file and in the queue while it is very likely still live.
     * `202_api_keys` has no surrogate id, so a key delete can only be
     * addressed by the key itself: this one is refused rather than rewritten.
     */
    private const SECRET_PATH_PATTERNS = [
        '#^/users/\d+/api-keys/.+$#'
            => 'the API key to delete is itself the last path segment',
    ];

    public function __construct(
        private readonly ServerStateStore $store,
        private readonly Auth $auth,
    ) {
    }

    public static function ttlSeconds(): int
    {
        $raw = getenv('P202_STAGED_CHANGE_TTL_SECONDS');
        if (is_string($raw) && trim($raw) !== '') {
            $parsed = (int)$raw;
            if ($parsed >= 60) {
                return $parsed;
            }
            // `1h` casts to 0 and `30` is under the floor; both used to fall
            // through in silence, leaving the operator sure that proposals
            // expire on their schedule while they actually expire on the
            // default. Error pattern #4: say the value was rejected.
            error_log(sprintf(
                'p202: ignoring P202_STAGED_CHANGE_TTL_SECONDS=%s — expected whole seconds >= 60; using %d.',
                $raw,
                self::DEFAULT_TTL_SECONDS
            ));
        }
        return self::DEFAULT_TTL_SECONDS;
    }

    /**
     * Record a proposed write. $preview is the delete dry-run preview when
     * the operation is a DELETE with one available, else null; for creates
     * and updates the payload itself is the preview.
     */
    public function stage(string $method, string $path, array $payload, ?array $preview): array
    {
        $secrets = self::secretKeysIn($payload);
        if ($secrets !== []) {
            throw new ValidationException('This write cannot be staged because it carries a secret', [
                'staged' => 'Staged changes are stored as JSON and shown to every reviewer, so '
                    . implode(', ', $secrets) . ' cannot be recorded. Perform this write directly '
                    . '(without staged), then stage follow-up changes that carry no secrets.',
            ]);
        }

        $pathSecret = self::secretPathReason($path);
        if ($pathSecret !== null) {
            throw new ValidationException('This write cannot be staged because it carries a secret', [
                'staged' => 'A staged change records the request path and shows it to every reviewer, and '
                    . $pathSecret . '. Perform this write directly (without staged); the credential would '
                    . 'otherwise be readable from the change queue while it is still live.',
            ]);
        }

        $now = time();
        $change = [
            'change_id' => 'chg_' . bin2hex(random_bytes(12)),
            'status' => StagedChangeStatus::Staged->value,
            'method' => strtoupper($method),
            'path' => $path,
            'payload' => $payload,
            'resource_area' => Auth::scopeAreaForPath($path),
            'summary' => strtoupper($method) . ' ' . $path,
            'preview' => $preview,
            'created_at' => gmdate('c'),
            'created_at_epoch' => $now,
            'created_by' => $this->auth->userId(),
            // Which key proposed it (SourceRef::apiKey(), a digest): only
            // that key may withdraw it without write access to the area.
            'staged_by_key_ref' => $this->auth->apiKeyRef(),
            'expires_at_epoch' => $now + self::ttlSeconds(),
            'applied_at' => null,
            'applied_by' => null,
            'discarded_at' => null,
            'discarded_by' => null,
            'last_error' => null,
        ];

        $this->store->stageWriteChange($this->auth->userId(), $change);

        return [
            'data' => $this->present($change),
            'hint' => 'Apply with POST /staged-changes/' . $change['change_id'] . '/apply, '
                . 'or discard with POST /staged-changes/' . $change['change_id'] . '/discard. '
                . 'The write re-validates against current state when applied.',
        ];
    }

    public function list(array $params): array
    {
        // A mistyped filter must not read as "nothing pending". `?all=true`
        // silently returned only the caller's own changes, so an approver
        // concluded the queue was empty while other users' proposals sat
        // unreviewed; `?status=aplied` returned an empty 200. The sibling
        // dry_run and staged parameters reject a typo for the same reason.
        $rawAll = trim((string)($params['all'] ?? ''));
        if ($rawAll !== '' && !in_array(strtolower($rawAll), ['0', '1'], true)) {
            throw new ValidationException('Invalid all value', [
                'all' => "Use all=1 to include every user's changes, or omit it (got '$rawAll').",
            ]);
        }
        $all = strtolower($rawAll) === '1';
        if ($all) {
            $this->auth->requireAdmin();
            $items = $this->store->listStagedChangesAllUsers();
        } else {
            $items = $this->store->listStagedChangesForUser($this->auth->userId());
        }

        $status = strtolower(trim((string)($params['status'] ?? '')));
        if ($status !== '') {
            $wanted = StagedChangeStatus::tryFrom($status);
            if ($wanted === null) {
                throw new ValidationException('Unknown status filter', [
                    'status' => "Valid statuses are " . implode(', ', StagedChangeStatus::values()) . " (got '$status').",
                ]);
            }
            $items = array_values(array_filter(
                $items,
                static fn(array $c): bool => StagedChangeStatus::ofChange($c) === $wanted
            ));
        }
        $items = array_values(array_filter($items, $this->keyReads(...)));

        return ['data' => array_map($this->present(...), $items)];
    }

    public function get(string $changeId): array
    {
        $change = $this->requireVisibleChange($changeId);
        if (!$this->keyReads($change)) {
            throw new NotFoundException('Staged change not found');
        }
        return ['data' => $this->present($change)];
    }

    /**
     * Whether this key may read what a change records. Its payload and
     * preview show the write, so a key that may not read the change's area
     * (one made for an AI connection reaches only its tools' areas) does not
     * see it; a change whose area cannot be told needs a key that reads every
     * area.
     */
    private function keyReads(array $change): bool
    {
        $area = self::changeArea($change);
        if ($area === '') {
            return $this->auth->hasFullScope()
                || in_array('read', $this->auth->scopes(), true)
                || in_array('write', $this->auth->scopes(), true);
        }
        return $this->auth->hasScope($area . ':read');
    }

    /** The area a change touches: as recorded, else read off its path; '' when neither tells. */
    private static function changeArea(array $change): string
    {
        $area = (string)($change['resource_area'] ?? '');
        if ($area === '') {
            $area = (string)Auth::scopeAreaForPath((string)($change['path'] ?? ''));
        }
        return $area;
    }

    /**
     * Requires `<area>:write` of this key for the change's area. A change
     * whose area cannot be told is not let through unchecked: it needs a key
     * that writes every area (`*` or `write`).
     */
    private function requireChangeWrite(array $change): void
    {
        $area = self::changeArea($change);
        if ($area !== '') {
            $this->auth->requireScope($area . ':write');
            return;
        }
        if (!$this->auth->hasFullScope() && !in_array('write', $this->auth->scopes(), true)) {
            throw new InsufficientScopeException('write', $this->auth->scopes(), sprintf(
                "Insufficient API key scope for this operation: the change's area cannot be told, so it requires "
                . "'write' for every area (key has: %s).",
                implode(',', $this->auth->scopes())
            ));
        }
    }

    /** Whether this request bears the key that staged the change (older records name none). */
    private function stagedByThisKey(array $change): bool
    {
        $ref = (string)($change['staged_by_key_ref'] ?? '');
        $mine = $this->auth->apiKeyRef();
        return $ref !== '' && $mine !== '' && hash_equals($ref, $mine);
    }

    /**
     * Apply a staged change: transition staged→applying atomically (so two
     * concurrent applies cannot both fire), re-dispatch the recorded write
     * through the router via $dispatch — which re-runs validation, route
     * authorization, and guardrails against *current* state and the
     * *applier's* credentials — then record the outcome. A failed dispatch
     * returns the change to staged with the error recorded, so it can be
     * corrected or discarded rather than silently lost.
     *
     * @param callable(string, string, array, int): mixed $dispatch
     *        Receives (method, path, recorded payload, proposer user id).
     *        The write is performed as the proposer so it lands in the
     *        account that proposed it; authorization still runs against the
     *        applier inside the dispatched route.
     */
    public function apply(string $changeId, callable $dispatch): array
    {
        $change = $this->requireVisibleChange($changeId);
        $ownerId = (int)$change['created_by'];

        // The applier needs write access to the area the change touches; a
        // propose-only (`stage`) key cannot apply its own proposals. Asked
        // first: a key that may not apply changes nothing and learns no
        // status from the refusal.
        $this->requireChangeWrite($change);
        self::refuseUnknownStatus($change, $changeId);

        if (self::isStaleApplying($change)) {
            $this->failInterrupted($ownerId, $changeId);
        }
        if (!self::isClaimable($change)) {
            throw new ConflictException(sprintf(
                "Change %s is %s, not staged — nothing to apply.",
                $changeId,
                self::statusText($change)
            ));
        }
        if (time() > (int)($change['expires_at_epoch'] ?? 0)) {
            throw new ConflictException(sprintf(
                'Change %s expired at %s — stage it again to retry.',
                $changeId,
                gmdate('c', (int)($change['expires_at_epoch'] ?? 0))
            ));
        }

        // Status and expiry are re-checked inside the locked transition so a
        // concurrent apply/discard or an expiry crossing between the read
        // above and this claim cannot slip through.
        $claimed = $this->store->moveStagedChange(
            $ownerId,
            $changeId,
            StagedChangeStatus::Applying,
            static function (array $current): ?array {
                if (time() > (int)($current['expires_at_epoch'] ?? 0)) {
                    return null;
                }
                $current['applying_since'] = time();
                return $current;
            }
        );
        if ($claimed === null) {
            throw new ConflictException("Change $changeId expired or was applied or discarded concurrently.");
        }

        // A stored payload that is not an array means the record is corrupt.
        // Applying it as an empty body would execute a different write than
        // the one that was reviewed, so fail loudly instead.
        $storedPayload = $change['payload'] ?? null;
        if (!is_array($storedPayload)) {
            $this->store->moveStagedChange(
                $ownerId,
                $changeId,
                StagedChangeStatus::Staged,
                static function (array $current): array {
                    $current['last_error'] = 'stored payload is malformed';
                    return $current;
                }
            );
            throw new ConflictException(sprintf(
                'Change %s has a malformed stored payload and cannot be applied — discard it and stage the write again.',
                $changeId
            ));
        }

        try {
            $response = $dispatch(
                (string)$change['method'],
                (string)$change['path'],
                $storedPayload,
                $ownerId
            );
        } catch (WriteCommittedException $e) {
            // The handler's write landed and a later step failed. Returning
            // the change to `staged` would invite an apply that performs the
            // write a second time, so it is closed the same way an
            // interrupted apply is: terminal, and honest that the outcome
            // needs checking.
            $closed = $this->store->moveStagedChange(
                $ownerId,
                $changeId,
                StagedChangeStatus::ApplyInterrupted,
                static function (array $current) use ($e): array {
                    $current['interrupted_at'] = gmdate('c');
                    $current['last_error'] = $e->getMessage();
                    return $current;
                }
            );
            if ($closed === null) {
                $this->noteOnInterrupted($ownerId, $changeId, $e->getMessage());
            }
            throw $e;
        } catch (\Throwable $e) {
            // Nothing was written, so the proposal is still applicable: put
            // it back with the error recorded so it can be corrected or
            // discarded. Unless this dispatch outran its claim and the
            // change was closed as interrupted meanwhile: whoever closed it
            // was told to check and stage again, so it stays closed.
            $restaged = $this->store->moveStagedChange(
                $ownerId,
                $changeId,
                StagedChangeStatus::Staged,
                static function (array $current) use ($e): array {
                    $current['last_error'] = $e->getMessage();
                    return $current;
                }
            );
            if ($restaged === null) {
                $this->noteOnInterrupted(
                    $ownerId,
                    $changeId,
                    'the apply finished after the change was closed, and failed with nothing written: ' . $e->getMessage()
                );
            }
            throw $e;
        }

        // From `applying`, or from `apply_interrupted` when this dispatch
        // outran its claim: the write landed either way, and is answered as
        // such whatever the ledger's write does (CLAUDE.md #13).
        $appliedBy = $this->auth->userId();
        try {
            $applied = $this->store->moveStagedChange(
                $ownerId,
                $changeId,
                StagedChangeStatus::Applied,
                static function (array $current) use ($appliedBy): array {
                    $current['applied_at'] = gmdate('c');
                    $current['applied_by'] = $appliedBy;
                    $current['last_error'] = null;
                    return $current;
                }
            );
            $why = 'its record was not there to mark';
        } catch (\Throwable $e) {
            $applied = null;
            $why = 'its ledger could not be written: ' . $e->getMessage();
        }
        $notRecorded = [];
        if ($applied === null) {
            // The change stays applying (closed as interrupted once stale)
            // or interrupted: neither is applied or discarded again. The
            // answer names the record as it is now, or else as this request
            // last wrote it, never the copy read before the claim.
            $notRecorded[] = 'staged_change_status';
            try {
                $now = $this->store->getStagedChangeForUser($ownerId, $changeId);
            } catch (\Throwable) {
                $now = null;
            }
            error_log(sprintf(
                'p202: staged change %s was applied, but was not marked applied: %s (it is %s).',
                $changeId,
                $why,
                $now === null ? 'not readable' : self::statusText($now)
            ));
            $applied = $now ?? $claimed;
        }

        $result = null;
        if (is_array($response)) {
            $result = $response['data'] ?? null;
        }
        if (is_array($result)) {
            // The write executes as the PROPOSER, but this response goes to a
            // different principal — often an admin with no other read path to
            // the proposer's resources — so a credential the handler returns
            // should not ride along. The proposer retrieves it through their
            // own scoped GET.
            //
            // What this actually guarantees, and no more: every value whose
            // *key name* isSecretKeyName() recognises, at any depth of an
            // array-shaped result, is replaced. A credential carried under a
            // name no needle matches, or embedded inside a string value
            // (JSON, a URL, a connection string) under an innocuous name, is
            // returned verbatim — key-name matching cannot see either.
            // PreferenceSecretCoverageTest holds the needle list level with
            // the one `SELECT *` read shape on the stageable surface
            // (`PUT /users/{id}/preferences` -> `202_users_pref`); a handler
            // that starts returning a credential under a new name is on the
            // person adding it.
            //
            // This is the same redactor present() uses on the stored payload,
            // deliberately: a private one-key copy that only knew
            // `app_token` left every other credential the write surface
            // can return exposed.
            $result = self::redactSecrets($result);
        } elseif ($result !== null) {
            // Fail closed on a shape this redactor cannot inspect: it judges
            // by key name and a scalar has no key, so nothing here can tell a
            // campaign name from a freshly minted token. No stageable handler
            // returns a scalar `data` today, which is exactly why the branch
            // is written before one does — a probe returning a raw token got
            // it back verbatim.
            $result = '[redacted: non-array result]';
        }

        return [
            'data' => [
                'change' => $this->present($applied),
                'result' => $result,
            ],
        ] + ($notRecorded !== [] ? ['not_recorded' => $notRecorded] : []);
    }

    public function discard(string $changeId): array
    {
        $change = $this->requireVisibleChange($changeId);
        $ownerId = (int)$change['created_by'];

        // Rejecting a proposal is for whoever could apply it (`<area>:write`,
        // including the documented `read,campaigns:write` approver key) and
        // for the key that proposed it, withdrawing its own proposal with
        // `<area>:stage`. Another propose-only key (an AI connection's
        // `campaigns:stage`) cannot discard the user's other proposals. The
        // router leaves this to the change's own area, not staged-changes.
        $area = self::changeArea($change);
        $stageScope = $area === '' ? 'stage' : $area . ':stage';
        $ownStage = $this->stagedByThisKey($change)
            && ($this->auth->hasFullScope() || $this->auth->hasScope($stageScope)
                || ($area === '' && in_array('write', $this->auth->scopes(), true)));
        if (!$ownStage) {
            $this->requireChangeWrite($change);
        }
        self::refuseUnknownStatus($change, $changeId);
        // Only after the scope check: a key that may not discard changes
        // nothing, a stale claim included.
        if (self::isStaleApplying($change)) {
            $this->failInterrupted($ownerId, $changeId);
        }

        $discardedBy = $this->auth->userId();
        $updated = $this->store->moveStagedChange(
            $ownerId,
            $changeId,
            StagedChangeStatus::Discarded,
            static function (array $current) use ($discardedBy): array {
                $current['discarded_at'] = gmdate('c');
                $current['discarded_by'] = $discardedBy;
                return $current;
            }
        );
        if ($updated === null) {
            throw new ConflictException(sprintf(
                "Change %s is %s, not staged — nothing to discard.",
                $changeId,
                self::statusText($change)
            ));
        }

        return ['data' => $this->present($updated)];
    }

    /**
     * The change, if the caller may see it: the staging user sees their own,
     * admins see everyone's.
     */
    private function requireVisibleChange(string $changeId): array
    {
        $changeId = trim($changeId);
        if ($changeId === '' || !preg_match('/^chg_[0-9a-f]{24}$/', $changeId)) {
            throw new ValidationException('Invalid change id', [
                'change_id' => 'Change ids look like chg_<24 hex chars> and come from staging a write or GET /staged-changes.',
            ]);
        }

        $own = $this->store->getStagedChangeForUser($this->auth->userId(), $changeId);
        if ($own !== null) {
            return $own;
        }
        if ($this->auth->isAdmin()) {
            $any = $this->store->findStagedChange($changeId);
            if ($any !== null) {
                return $any;
            }
        } elseif ($this->store->findStagedChange($changeId) !== null) {
            throw new AuthException('You can only access your own staged changes.', 403);
        }
        throw new NotFoundException('Staged change not found');
    }

    /**
     * A change may be claimed for apply or discard only while it is still
     * staged. A stale `applying` record is deliberately *not* claimable —
     * see failInterrupted().
     */
    private static function isClaimable(array $change): bool
    {
        return StagedChangeStatus::ofChange($change) === StagedChangeStatus::Staged;
    }

    /**
     * A change whose stored status no case names is neither applied nor
     * discarded: a 409 naming the value, asked after the caller's scope.
     *
     * @param array<string, mixed> $change
     */
    private static function refuseUnknownStatus(array $change, string $changeId): void
    {
        if (StagedChangeStatus::ofChange($change) !== null) {
            return;
        }
        throw ConflictException::unknownState(
            UnknownState::of(StagedChangeStatus::class, $change['status'] ?? null, 'Staged change ' . $changeId),
            'A change in a status this version does not name is neither applied nor discarded; GET /staged-changes/'
                . $changeId . ' shows it as stored.'
        );
    }

    /** The stored status, for a message; one that is no text (a hand-edited ledger) is said so, not cast. */
    private static function statusText(array $change): string
    {
        $status = $change['status'] ?? null;

        return is_string($status) && $status !== '' ? $status : 'unreadable';
    }

    /** A claim whose process is past STALE_APPLYING_SECONDS without resolving. */
    private static function isStaleApplying(array $change): bool
    {
        return StagedChangeStatus::ofChange($change) === StagedChangeStatus::Applying
            && time() - (int)($change['applying_since'] ?? 0) > self::STALE_APPLYING_SECONDS;
    }

    /**
     * Close a change whose apply process died mid-dispatch, and refuse the
     * transition the caller asked for.
     *
     * The claim is taken before dispatch and resolved after it, so a process
     * that dies in between may have committed its write or not — the record
     * cannot say which. Re-dispatching would duplicate a create that landed;
     * discarding would file an audit record saying a write that executed was
     * abandoned. Both are worse than stopping, so the record moves to a
     * terminal apply_interrupted and the caller is told to check state. That
     * still frees the ledger: nothing sits in `applying` forever.
     */
    private function failInterrupted(int $ownerId, string $changeId): never
    {
        // Guarded like every other transition: if the original process
        // resolved the change between the read and this write, leave it be.
        $this->store->moveStagedChange(
            $ownerId,
            $changeId,
            StagedChangeStatus::ApplyInterrupted,
            static function (array $current): ?array {
                if (!self::isStaleApplying($current)) {
                    return null;
                }
                $current['interrupted_at'] = gmdate('c');
                $current['last_error'] = 'the apply process did not finish; whether the write landed is unknown';
                return $current;
            }
        );

        throw new ConflictException(sprintf(
            'Change %s was claimed for apply by a process that never finished, so whether the write landed '
            . 'is unknown — it is now recorded as %s and can be neither applied nor discarded. Check current '
            . 'state; if the write did not land, stage it again.',
            $changeId,
            StagedChangeStatus::ApplyInterrupted->value
        ));
    }

    /**
     * What the process that held the claim learned, on a change closed as
     * interrupted while it ran. The status stays; anything else is left.
     */
    private function noteOnInterrupted(int $ownerId, string $changeId, string $learned): void
    {
        $this->store->updateStagedChange($ownerId, $changeId, static function (array $current) use ($learned): ?array {
            if (StagedChangeStatus::ofChange($current) !== StagedChangeStatus::ApplyInterrupted) {
                return null;
            }
            $current['last_error'] = $learned;
            return $current;
        });
    }

    /**
     * Payload keys that name a secret, in the order given. stage() refuses
     * such writes; present() redacts as defense in depth for records written
     * by an older build.
     */
    /** Whether this key name denotes a credential, by exact name or substring. */
    private static function isSecretKeyName(string $key): bool
    {
        $name = strtolower(trim($key));
        if (in_array($name, self::SECRET_PAYLOAD_KEYS, true)) {
            return true;
        }
        foreach (self::SECRET_KEY_SUBSTRINGS as $needle) {
            if (str_contains($name, $needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Credential-bearing keys anywhere in the payload, as dotted paths.
     *
     * Recursive, not top-level: a nested body (rotator rules carry a
     * `redirects` array, and any future stageable route may nest) would
     * otherwise walk straight past the guard and store the credential in the
     * ledger. ServerStateStore::sanitizeSensitive() already had the recursive
     * shape; this one did not, which is the whole finding.
     *
     * @return string[]
     */
    private static function secretKeysIn(array $payload): array
    {
        $found = [];
        $walk = static function (array $node, string $prefix) use (&$walk, &$found): void {
            foreach ($node as $key => $value) {
                $path = $prefix === '' ? (string)$key : $prefix . '.' . $key;
                if (self::isSecretKeyName((string)$key)) {
                    $found[] = $path;
                }
                if (is_array($value)) {
                    $walk($value, $path);
                }
            }
        };
        $walk($payload, '');
        return $found;
    }

    /**
     * A copy with every credential-bearing value replaced, at any depth.
     *
     * Two callers, for two reasons: present() uses it as defense in depth on
     * a stored record written before the stage-time guard was recursive, and
     * apply() uses it on the write's result, where it is the only guard —
     * that response is minted by the handler and never passed through
     * stage(). It replaces rather than removes so the shape the CLI renders
     * survives: an absent key reads as "no such value", a placeholder as
     * "withheld".
     */
    private static function redactSecrets(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (self::isSecretKeyName((string)$key)) {
                $payload[$key] = '[redacted]';
                continue;
            }
            if (is_array($value)) {
                $payload[$key] = self::redactSecrets($value);
            }
        }
        return $payload;
    }

    /**
     * Why this path may not be recorded in a staged change, or null when it
     * holds no secret. stage() refuses such writes; present() redacts as
     * defense in depth for records written by an older build.
     */
    private static function secretPathReason(string $path): ?string
    {
        foreach (self::SECRET_PATH_PATTERNS as $pattern => $reason) {
            if (preg_match($pattern, $path) === 1) {
                return $reason;
            }
        }
        return null;
    }

    /** Adds the derived expiry flag; never mutates the stored record. */
    private function present(array $change): array
    {
        // Which key staged it decides who may withdraw it; readers see the
        // user (created_by), not a digest of the key.
        unset($change['staged_by_key_ref']);
        $change['expired'] = StagedChangeStatus::ofChange($change) === StagedChangeStatus::Staged
            && time() > (int)($change['expires_at_epoch'] ?? 0);
        if (is_array($change['payload'] ?? null)) {
            $change['payload'] = self::redactSecrets($change['payload']);
        }
        // The preview is a handler-built dry-run of the record the write
        // would touch, so nothing in stage() ever inspected it; it is shown
        // to every reviewer alongside the payload and gets the same
        // treatment. Today's previews are already credential-free at the
        // source (AppRegistrationsController::deletePreview drops the schema
        // token, UsersController::get() never selects user_pass), which is
        // exactly the kind of per-site care that stops holding as previews
        // are added.
        if (is_array($change['preview'] ?? null)) {
            $change['preview'] = self::redactSecrets($change['preview']);
        }
        // Records staged before the path check existed can still hold a live
        // credential in their path. apply() reads the stored record, not this
        // one, so redacting here closes the display leak without breaking a
        // legacy change that is still applicable.
        $path = (string)($change['path'] ?? '');
        if ($path !== '' && self::secretPathReason($path) !== null) {
            $redacted = preg_replace('#/[^/]+$#', '/[redacted]', $path);
            if (is_string($redacted)) {
                $change['path'] = $redacted;
                $change['summary'] = str_replace($path, $redacted, (string)($change['summary'] ?? ''));
            }
        }
        return $change;
    }
}
