<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Auth;
use Api\V3\Controllers\AdCampaignsController;
use Api\V3\ErrorCode;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\GuardRefusedException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\HttpException;
use Prosper202\AdPlatforms\AdConnectionStore;
use Prosper202\AdPlatforms\AdPlatformUnavailable;
use Prosper202\AdPlatforms\OpenAiAds\OpenAiAdsConnections;
use Prosper202\AgentGuard\GuardEngine;
use Prosper202\AgentGuard\GuardState;
use Prosper202\AgentGuard\GuardStore;
use Prosper202\AgentGuard\Policy;
use Prosper202\AgentGuard\RouteTool;
use Prosper202\AgentGuard\TouchedStore;
use Prosper202\Database\Connection;
use Prosper202\User\ApiKeyStore;

/**
 * Holds the writes an agent sends with an API key to the account's spend
 * guard. A request signed in through the app is a person and is never held;
 * a key is held when the guard is on and covers it: every API key, or only
 * the keys made by connecting an AI assistant, which the starting limits do
 * until the account saves its own. A key whose kind cannot be read counts as
 * an AI connection's (CLAUDE.md #11).
 *
 * A direct write runs only when the guard allows it in enforce mode. In the
 * dry run every write is refused and logged with what the guard would have
 * decided. A staged write is a proposal, so it is recorded unless the policy
 * refuses it outright; applying one is held like a direct write when the key
 * applying it is held, and is a person's approval otherwise.
 *
 * The kill switch holds the keys the limits cover even while the limits are
 * off. For it, what such a key changes while they are off is logged when the
 * switch could pause it, and nothing else is.
 *
 * Every decision for an account is made under its lock, and the caps add up
 * the budgets read with each change logged as run in the last 24 hours laid
 * over them (GuardState::countedBudgets()), so two writes decided on one
 * stale read of the platform cannot pass a cap together.
 */
final class AgentGuardGate
{
    public const DIRECT = 'direct';
    public const STAGED = 'staged';
    public const APPLY = 'apply';
    /** The reason an allow that rested on something unknown became an ask: a decision's reason, not an error code. */
    private const UNKNOWN_REASON = 'state_unknown';
    /** details.reason of a 409 for the lock: nothing was sent, and the same request can be sent again. */
    public const BUSY = 'agent_limits_busy';
    /** How many copies of copies a bid is followed back through; beyond it, where the bid started is not known. */
    private const MAX_COPIES = 20;

    private ?array $caller = null;
    /** @var array<int, array<string, mixed>|null> */
    private array $guards = [];
    /** @var array<int, int> account id => how many holds of its lock this request has taken */
    private array $locks = [];
    /** @var array<int, true> the accounts whose kill switch the figures tripped in this request, with the pausing still to do */
    private array $tripped = [];
    /** When this request began, in milliseconds. */
    private readonly int $startedMs;
    /** @var array<int, array{connection_id: int, object_id: string, target_micros: int}> */
    private array $checkedTargets = [];
    /** @var array<int, string> log id => the ad group copied by a write let through that makes one */
    private array $making = [];

    /**
     * @param \Closure(int, string, array<string, string|int>): array{0: ?array, 1: ?string} $budgets reads the
     *     account's daily budgets for a policy currency and the turned-on object (AgentGuardBudgets)
     * @param \Closure(): int $clock milliseconds
     * @param int $lockWaitSeconds how long a held write waits for another held write to the same account to finish
     * @param (\Closure(int, string, array<string, mixed>): ?int)|null $targetBid reads a group's comparable Target CPA in micros
     * @param (\Closure(int, int, string): ?array{status: ?string, currency: ?string, bid: array<string, mixed>})|null $groupBid
     *     reads an ad group's status and the bid a copy of it would be sent with
     */
    public function __construct(
        private readonly \mysqli $db,
        private readonly string $bearerKey,
        private readonly int $callerUserId,
        private readonly bool $signedInBySession,
        private readonly \Closure $budgets,
        private readonly \Closure $clock,
        private readonly int $lockWaitSeconds = 15,
        private readonly ?\Closure $targetBid = null,
        private readonly ?\Closure $groupBid = null,
    ) {
        $this->startedMs = $clock();
    }

    public static function forRequest(\mysqli $db, string $bearerKey, int $callerUserId, bool $signedInBySession): self
    {
        return new self(
            $db,
            $bearerKey,
            $callerUserId,
            $signedInBySession,
            static fn (int $accountId, string $currency, array $args): array => (new AgentGuardBudgets($db, $accountId))->read($currency, $args),
            static fn (): int => (int) floor(microtime(true) * 1000),
        );
    }

    /**
     * Whether this request's caller is held to account $accountId's guard: a
     * key the limits cover, while they are on or the kill switch is.
     */
    public function holds(int $accountId): bool
    {
        return $this->covers($accountId) && self::inForce($this->guard($accountId));
    }

    /** Whether this request's caller is a key account $accountId's limits cover, on or off. */
    public function covers(int $accountId): bool
    {
        if ($this->signedInBySession) {
            return false;
        }
        $guard = $this->guard($accountId);

        return $guard !== null && ($guard['applies_to'] === 'api_keys' || $this->caller()['source'] !== ScopeRefusal::API_KEY);
    }

    /** @param array<string, mixed>|null $guard */
    private static function inForce(?array $guard): bool
    {
        return $guard !== null && ($guard['enabled'] || $guard['killed']);
    }

    /**
     * Checks one write to account $accountId before it runs. Answers the id of
     * the log entry of a write let through, for notRun() when it then fails;
     * null when the caller is not held or the write is only proposed. A write
     * let through (a log id answered) keeps the account's lock: the caller
     * calls release() once the write has run or failed.
     *
     * @param array<string, mixed> $body the request's body
     * @param array<string, mixed>|null $preview the saved preview on a staged write
     * @throws GuardRefusedException when the write may not run
     */
    public function check(int $accountId, string $method, string $path, string $area, string $source, bool $stageable, array $body = [], ?array $preview = null): ?int
    {
        $logId = $this->checkLogged($accountId, $method, $path, $area, $source, $stageable, $body, $preview);

        return $source === self::STAGED ? null : $logId;
    }

    /**
     * check() for a write that writes records of several areas: each is
     * decided and logged as its own write would be, and one that is refused
     * refuses them all, so nothing already let through counts as a change.
     * Answers a log id for each area let through; the caller calls release()
     * once for each, as for check(), and answered() with what the write answered.
     *
     * @param list<string> $areas
     * @param array<string, mixed> $body
     * @param array<string, mixed>|null $preview the saved preview on a staged write
     * @return list<int>
     * @throws GuardRefusedException when the write may not run
     */
    public function checkEach(int $accountId, string $method, string $path, array $areas, string $source, bool $stageable, array $body = [], ?array $preview = null): array
    {
        $logIds = [];
        foreach ($areas as $area) {
            try {
                $logId = $this->checkLogged($accountId, $method, $path, $area, $source, $stageable, $body, $preview);
            } catch (\Throwable $e) {
                foreach ($logIds as $passed) {
                    $this->notRun($accountId, $passed, $e);
                    if ($source !== self::STAGED) {
                        $this->release($accountId);
                    }
                }
                throw $e;
            }
            if ($logId !== null) {
                $logIds[] = $logId;
            }
        }

        return $source === self::STAGED ? [] : $logIds;
    }

    /**
     * check(), answering a proposal's log id too.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed>|null $preview
     */
    private function checkLogged(int $accountId, string $method, string $path, string $area, string $source, bool $stageable, array $body, ?array $preview): ?int
    {
        if (!$this->covers($accountId)) {
            return null;
        }
        $held = $this->holds($accountId);
        if (!$held && ($source === self::STAGED || $this->pausable($accountId, $method, $path, $area, $source, $body, $preview) === null)) {
            return null;
        }
        if ($area === 'agent-guard') {
            throw (new HttpException('An agent the AI agent limits hold cannot change them: a person changes them on Account › AI agent limits, '
                . 'or with a key the limits do not hold.', 403))->coded(ErrorCode::FORBIDDEN);
        }
        if ($source !== self::STAGED) {
            // Held until release(), after the write: no other held write to
            // this account reads the changes and spend this one is about to move.
            $this->lock($accountId);
        }
        try {
            // Read again under the lock: a person may have just switched them off or on the kill switch.
            unset($this->guards[$accountId], $this->checkedTargets[$accountId]);
            if ($this->holds($accountId)) {
                $guard = $this->guard($accountId);
                $call = RouteTool::of($method, $path, $area, $guard['policy'], $body, $preview);
                $bids = null;
                // With the kill switch on, no bid at OpenAI changes the answer, and pausing waits for this lock.
                if ($source !== self::STAGED && !$guard['killed']) {
                    [$call, $bids] = $this->withBidChange($accountId, $guard['policy'], $call, $method, $path, $body, $source === self::APPLY ? $preview ?? [] : null);
                }
                $logId = $this->decideAndRecord($accountId, $guard, $call, $method, $path, $source, $stageable, $bids, self::groupCopiedBy($method, $path, $body));
            } else {
                $logId = $source !== self::STAGED && $this->covers($accountId) ? $this->logUnlimited($accountId, $method, $path, $area, $source, $body, $preview) : null;
                if ($logId === null && $source !== self::STAGED) {
                    $this->release($accountId);
                }
            }
        } catch (\Throwable $e) {
            if ($source !== self::STAGED) {
                $this->release($accountId);
            }
            throw $e;
        } finally {
            if ($source === self::STAGED) {
                $this->pauseWhatTripped($accountId);
            }
        }

        return $logId;
    }

    /**
     * The call, when it changes something the kill switch could pause; null otherwise.
     *
     * @param array<string, mixed> $body
     * @return array{tool: string, args: array<string, mixed>}|null
     */
    private function pausable(int $accountId, string $method, string $path, string $area, string $source, array $body, ?array $preview): ?array
    {
        $policy = $this->guard($accountId)['policy'] ?? [];
        $call = RouteTool::of($method, $path, $area, $policy, $body, $preview);
        [$kind, $object] = RouteTool::kindAndObject($call, $policy);

        return TouchedStore::objectOf($source, $path, $call['tool'], $kind, $object) === null ? null : $call;
    }

    /**
     * Notes a write of a covered key while the limits are off, so the kill
     * switch finds what it changed. Null when it could pause nothing about it.
     *
     * @param array<string, mixed> $body
     */
    private function logUnlimited(int $accountId, string $method, string $path, string $area, string $source, array $body, ?array $preview): ?int
    {
        $call = $this->pausable($accountId, $method, $path, $area, $source, $body, $preview);

        if ($call === null) {
            return null;
        }
        $like = self::groupCopiedBy($method, $path, $body);
        $logId = (new GuardStore(new Connection($this->db)))->recordUnlimited(
            $accountId,
            ($this->clock)(),
            $this->caller()['label'],
            $source,
            $method,
            $path,
            $call,
            $this->guard($accountId)['policy'],
            $like
        );
        if ($like !== null) {
            $this->making[$logId] = $like;
        }

        return $logId;
    }

    /**
     * Takes account $accountId's guard lock for this request's connection,
     * waiting a while for another held write to it to finish. One lock per
     * account, so checks and their counted log rows run one at a time.
     *
     * @throws ConflictException when the lock could not be had in time
     */
    public function lock(int $accountId): void
    {
        if (($this->locks[$accountId] ?? 0) > 0) {
            $this->locks[$accountId]++;
            return;
        }
        $conn = new Connection($this->db);
        $stmt = $conn->prepareWrite('SELECT GET_LOCK(?, ?) AS got');
        $conn->bind($stmt, 'si', [$this->lockName($conn, $accountId), $this->lockWaitSeconds]);
        $got = $conn->fetchOne($stmt);
        if ($got === null || $got['got'] === null) {
            throw new \RuntimeException('The AI agent limits\' lock for account ' . $accountId . ' could not be taken.');
        }
        if ((int) $got['got'] !== 1) {
            throw (new ConflictException('Another write that the AI agent limits hold is still running for this account, so this one was not checked or run. '
                . 'Try it again once that one finishes.', ['reason' => self::BUSY]))->coded(ErrorCode::CONFLICT);
        }
        $this->locks[$accountId] = 1;
    }

    /** Gives back one hold of account $accountId's guard lock; a request that holds none does nothing. */
    public function release(int $accountId): void
    {
        if (($this->locks[$accountId] ?? 0) === 0) {
            return;
        }
        if (--$this->locks[$accountId] > 0) {
            return;
        }
        unset($this->locks[$accountId], $this->checkedTargets[$accountId]);
        try {
            $conn = new Connection($this->db);
            $stmt = $conn->prepareWrite('SELECT RELEASE_LOCK(?) AS released');
            $conn->bind($stmt, 's', [$this->lockName($conn, $accountId)]);
            $conn->fetchOne($stmt);
        } catch (\Throwable $e) {
            // The server lets the lock go when this connection closes, at the end of the request.
            error_log('p202: spend guard: the lock for account ' . $accountId . ' could not be released: ' . $e->getMessage());
        }
        $this->pauseWhatTripped($accountId);
    }

    /** After the figures tripped the switch: pauses what agents changed, once no lock is held. */
    private function pauseWhatTripped(int $accountId): void
    {
        if (isset($this->tripped[$accountId])) {
            unset($this->tripped[$accountId]);
            (new AgentPauses($this->db, $this))->tryRun($accountId);
        }
    }

    /**
     * Notes the writes of a proposal a covered key made, before the person
     * who applies it runs them, so the kill switch finds what they changed.
     * Answers their log ids, for notRun() when they then fail; with any, the
     * account's lock is held until release(), as for a held write, so the
     * switch waits for these too. Null $agent is a proposal no covered key
     * made.
     *
     * @param list<string> $areas
     * @param array<string, mixed> $body
     * @param array<string, mixed>|null $preview the proposal's saved preview
     * @return list<int>
     * @throws ConflictException when the kill switch went on after this request began
     */
    public function approved(int $accountId, ?string $agent, string $method, string $path, array $areas, array $body, ?array $preview = null): array
    {
        if ($agent === null || $areas === [] || $this->guard($accountId) === null) {
            return [];
        }
        $this->lock($accountId);
        $logIds = [];
        try {
            // Read again under the lock: the switch may have gone on while this waited.
            unset($this->guards[$accountId]);
            $guard = $this->guard($accountId);
            $killed = $guard !== null && $guard['killed'];
            if ($killed && ($guard['killed_at'] ?? 0) * 1000 + 999 >= $this->startedMs) {
                throw new ConflictException('The AI agent limits\' kill switch went on while this change was being applied, so it was not made. '
                    . 'Apply it again if you still want it.', ['reason' => 'kill_switch_on']);
            }
            $store = new GuardStore(new Connection($this->db));
            foreach ($guard === null ? [] : $areas as $area) {
                $call = self::inForce($guard)
                    ? RouteTool::of($method, $path, $area, $guard['policy'], $body, $preview)
                    : $this->pausable($accountId, $method, $path, $area, GuardStore::APPROVED, $body, $preview);
                if ($call !== null) {
                    $logIds[] = $logId = $store->recordApproved($accountId, ($this->clock)(), $agent, $method, $path, $call, $guard['policy'], $killed);
                    $like = self::groupCopiedBy($method, $path, $body);
                    if ($like !== null) {
                        $this->making[$logId] = $like;
                    }
                }
            }
        } catch (\Throwable $e) {
            foreach ($logIds as $logId) {
                $this->notRun($accountId, $logId, $e);
            }
            $this->release($accountId);
            throw $e;
        }
        if ($logIds === []) {
            $this->release($accountId);
        }

        return $logIds;
    }

    /**
     * GET_LOCK names are server-wide and at most 64 characters: the name
     * carries the database's SHA-1, as AndroidIntakeJob's does.
     */
    private function lockName(Connection $conn, int $accountId): string
    {
        $row = $conn->fetchOne($conn->prepareWrite('SELECT DATABASE() AS db'));
        $db = $row['db'] ?? null;
        if (!is_string($db) || $db === '') {
            throw new \RuntimeException('The AI agent limits need a selected database to name their lock.');
        }

        return 'p202_guard_' . sha1($db) . '_' . $accountId;
    }

    /**
     * @param array<string, mixed> $guard
     * @param array{tool: string, args: array<string, mixed>} $call
     * @param array<string, float>|null $bids
     * @param string|null $like the ad group copied, for a write that makes one
     */
    private function decideAndRecord(
        int $accountId,
        array $guard,
        array $call,
        string $method,
        string $path,
        string $source,
        bool $stageable,
        ?array $bids,
        ?string $like,
    ): ?int {
        $policy = $guard['policy'];
        $nowMs = ($this->clock)();
        $res = $this->decide($accountId, $guard, $call, $nowMs, bids: $bids, onlyPauses: RouteTool::pauses($method, $path));
        if ($call['tool'] === RouteTool::GOOGLE_ADS_GEO_BIDS && $res['decision'] !== 'deny') {
            // The generic route check sees no recomputed location changes, and
            // this route cannot stage the batch for approval.
            $res['decision'] = 'ask';
            $res['reasons'] = [RouteTool::GOOGLE_ADS_GEO_BIDS_REASON];
        }
        $res['campaign'] ??= RouteTool::objectOf($call);
        $store = new GuardStore(new Connection($this->db));
        $agent = $this->caller()['label'];
        $enforce = $res['mode'] === 'enforce';

        if ($source === self::STAGED) {
            $refused = $enforce && $res['decision'] === 'deny';
            $logId = $store->recordDecision(
                $accountId,
                $nowMs,
                $agent,
                $source,
                $method,
                $path,
                $res,
                $call['args'],
                false,
                $policy,
                $refused ? 'refused, not proposed' : 'proposed for a person to apply'
            );
            if ($refused) {
                throw $this->refusal($res, $logId, $source, $stageable);
            }

            return $logId;
        }
        $runs = $enforce && $res['decision'] === 'allow';
        $note = $runs && $like !== null ? GuardStore::madeNote($like) : null;
        $logId = $store->recordDecision($accountId, $nowMs, $agent, $source, $method, $path, $res, $call['args'], $runs, $policy, $note);
        if (!$runs) {
            throw $this->refusal($res, $logId, $source, $stageable);
        }
        if ($like !== null) {
            $this->making[$logId] = $like;
        }

        return $logId;
    }

    /**
     * Notes the ad group that a write check() let through made, so that its
     * bid counts as changed now, under its own id. Called while the lock is
     * held. When it cannot be noted the log still says that an ad group with
     * no known id was made, which holds what may be that one.
     *
     * @param mixed $response what the route answered
     */
    public function ran(int $accountId, int $logId, mixed $response): void
    {
        $like = $this->making[$logId] ?? null;
        if ($like === null) {
            return;
        }
        $id = is_array($response) ? $response['data']['id'] ?? null : null;
        try {
            if (!is_string($id) || $id === '') {
                throw new \RuntimeException('the answer names no ad group');
            }
            (new GuardStore(new Connection($this->db)))->nameMadeAdGroup($accountId, $logId, $id, $like);
        } catch (\Throwable $e) {
            error_log('p202: spend guard: the ad group made by log entry ' . $logId . ' could not be noted: ' . $e->getMessage());
        }
    }

    /**
     * Notes that a write check() let through did not run, so it no longer
     * counts as a change. Kept, and marked as not confirmed, when the write
     * may have landed: a WriteCommittedException, or a platform whose answer
     * did not show the change done or undone. A new ad group may have landed
     * unless the failure says that it did not
     * (OpenAiAdsCampaigns::sendAdGroupCreate()), and its note goes on saying
     * that one was made.
     */
    public function notRun(int $accountId, int $logId, \Throwable $why): void
    {
        $unsure = self::mayHaveRun($why);
        if (isset($this->making[$logId])) {
            $unsure = !$why instanceof HttpException || $why instanceof WriteCommittedException
                || ($why instanceof UpstreamUnavailableException && ($why->getDetails()['reason'] ?? null) === AdPlatformUnavailable::UNCONFIRMED);
            if ($unsure) {
                return;
            }
        }
        try {
            $store = new GuardStore(new Connection($this->db));
            if ($unsure) {
                $store->markUnsure($accountId, $logId, HttpException::forRecord($why));
            } else {
                $store->markNotRun($accountId, $logId, 'did not run: ' . HttpException::forRecord($why));
            }
        } catch (\Throwable $e) {
            error_log('p202: spend guard: log entry ' . $logId . ' could not be marked as ' . ($unsure ? 'not confirmed' : 'not run') . ': ' . $e->getMessage());
        }
    }

    private static function mayHaveRun(\Throwable $why): bool
    {
        return $why instanceof WriteCommittedException
            || (($why instanceof UpstreamUnavailableException || $why instanceof AdPlatformUnavailable) && !$why->nothingDone);
    }

    /**
     * Runs $write, and answers what it does. One that turns something on,
     * sent with the kill switch on by a person or a key the limits do not
     * cover, is theirs to decide: it holds the guard's lock, so no pause
     * comes in between, and what it turned on is not paused later. One the
     * switch overtook did not know of it, and is no decision: what was
     * paused while it ran is paused again.
     *
     * @param array<string, mixed> $body
     * @param callable(): mixed $write null when there was nothing to write to
     * @throws ConflictException when the lock is not free in time; nothing was sent then
     */
    public function run(int $accountId, string $path, array $body, callable $write): mixed
    {
        if (!TouchedStore::turnsOn($path) || $this->covers($accountId)) {
            return $write();
        }
        $switch = (new GuardStore(new Connection($this->db)))->killSwitch($accountId);
        $decided = $switch !== null && $switch['killed_at'] * 1000 + 999 < $this->startedMs ? $switch['killed_at'] : null;
        if ($decided !== null) {
            try {
                $this->lock($accountId);
            } catch (ConflictException $e) {
                throw new ConflictException('The AI agent limits\' kill switch, or another change, is busy with this account just now, so this was not turned on. '
                    . 'Try it again in a minute.', ['reason' => self::BUSY], $e);
            }
        }
        $ran = false;
        try {
            $answer = $write();
            $ran = $answer !== null;

            return $answer;
        } catch (\Throwable $e) {
            $ran = self::mayHaveRun($e);
            throw $e;
        } finally {
            if ($ran) {
                $this->turnedOn($accountId, $path, $body, $decided);
            }
            if ($decided !== null) {
                $this->release($accountId);
            }
        }
    }

    /**
     * Tells the kill switch's list what run() turned on.
     *
     * @param array<string, mixed> $body
     * @param ?int $decided when the switch it was turned on against went on; null when none was on yet
     */
    private function turnedOn(int $accountId, string $path, array $body, ?int $decided): void
    {
        try {
            $conn = new Connection($this->db);
            $switch = (new GuardStore($conn))->killSwitch($accountId);
            if ($switch === null || ($decided !== null && $switch['killed_at'] !== $decided)) {
                // None is on, or it was reset meanwhile and turned on again: that one lists what to pause
                // once this write has answered (answered()), and nothing is decided for it here.
                return;
            }
            $touched = new TouchedStore($conn);
            $now = intdiv(($this->clock)(), 1000);
            $approval = is_string($body['approval'] ?? null) ? $body['approval'] : null;
            if ($decided === null) {
                $touched->pauseAgain($accountId, $switch['killed_at'], $path, $approval, $now);

                return;
            }
            // Listed first when it is not yet: a person's own write is in no log the list is made from.
            $touched->begin($accountId, $switch, $now);
            $touched->letRun($accountId, $decided, $path, $approval, $now);
        } catch (\Throwable $e) {
            error_log('p202: the agents\' kill switch of account ' . $accountId . ' was not told that ' . $path . ' turned something on, so what it lists may be wrong: ' . $e->getMessage());
        }
    }

    /**
     * Notes that the writes check() let through left everything as it was,
     * when what they answered says so (`data.unchanged`): not an agent's
     * change, whoever made it before. Names the ad group one of them made.
     *
     * @param list<int> $logIds
     */
    public function answered(int $accountId, array $logIds, mixed $answer): void
    {
        foreach ($logIds as $logId) {
            $this->ran($accountId, $logId, $answer);
        }
        $data = is_array($answer) ? ($answer['data'] ?? null) : null;
        if (!is_array($data) || ($data['unchanged'] ?? null) !== true) {
            return;
        }
        foreach ($logIds as $logId) {
            try {
                (new GuardStore(new Connection($this->db)))->markUnchanged($accountId, $logId);
            } catch (\Throwable $e) {
                error_log('p202: spend guard: log entry ' . $logId . ' could not be marked as having changed nothing: ' . $e->getMessage());
            }
        }
    }

    /**
     * The policy a call is judged by. A policy saved before the bid and
     * active ad group writes existed does not list them: where it allows what
     * it does not list, they are still held to the starting rule. Where it
     * asks or denies, that answer stands, since the starting rule can allow.
     *
     * @param array<string, mixed> $policy
     * @param array{tool: string, args: array<string, mixed>} $call
     * @return array<string, mixed>
     */
    private static function policyFor(array $policy, array $call): array
    {
        $tool = $call['tool'];
        if (($policy['default_action'] ?? null) === 'allow' && !isset($policy['tools'][$tool])
            && ($tool === Policy::AD_GROUP_TARGET_TOOL || RouteTool::isActiveAdGroupCreate($call))
        ) {
            $policy['tools'][$tool] = Policy::starting((string) $policy['currency'])['tools'][$tool];
        }

        return $policy;
    }

    /**
     * The decision for one call. A new ad group with its own target is also
     * a bid change, from the bid of the ad group it copies, and so is one
     * whose bid withBidChange() found to differ: the stricter of the two
     * answers holds, and the answer carries the bid from and to.
     *
     * @param array<string, mixed> $guard
     * @param array{tool: string, args: array<string, mixed>} $call
     * @param array<string, float>|null $bids current bids, for a bid tool checked from elsewhere
     * @param ?bool $onlyPauses see decideOne()
     * @return array<string, mixed>
     */
    public function decide(int $accountId, array $guard, array $call, int $nowMs, ?array $budgets = null, ?string $budgetsUnknown = null, ?array $bids = null, ?bool $onlyPauses = null): array
    {
        $res = $this->decideOne($accountId, $guard, $call, $nowMs, $budgets, $budgetsUnknown, $bids, $onlyPauses);
        $target = RouteTool::newGroupTarget($call);
        if ($target === null) {
            return $res;
        }
        // With no Target CPA of its own there is nothing to compare a given bid with.
        $compared = array_key_exists('target_micros', $call['args']);
        $bid = $this->decideOne($accountId, $guard, $target, $nowMs, $budgets, $budgetsUnknown, $compared ? $bids : null, null);
        if (!$compared) {
            $bid['to'] = null;
        }
        $rank = ['allow' => 0, 'ask' => 1, 'deny' => 2];
        $both = $rank[$bid['decision']] > $rank[$res['decision']] ? [$bid, $res] : [$res, $bid];
        $res['decision'] = $both[0]['decision'];
        $res['reasons'] = [];
        foreach ($both as $one) {
            foreach ($one['decision'] === 'allow' && $res['decision'] !== 'allow' ? [] : $one['reasons'] as $reason) {
                if (!in_array($reason, $res['reasons'], true)) {
                    $res['reasons'][] = $reason;
                }
            }
        }
        // The log's `to` of a budget or a create is a daily budget the caps add up: a bid never goes there.
        if (!in_array($res['kind'], ['budget', 'create'], true)) {
            foreach (['from', 'to', 'change_pct'] as $field) {
                $res[$field] = $bid[$field] ?? null;
            }
        }

        return $res;
    }

    /**
     * The engine's decision with the account's live state, an allow that
     * rested on something unknown turned into an ask, every write but a pause
     * refused while the kill switch is on, and a kill switch the figures
     * tripped kept on until a person resets it (enforce only).
     *
     * @param array<string, mixed> $guard
     * @param array{tool: string, args: array<string, mixed>} $call
     * @param array<string, float>|null $bids current bids, for a bid tool checked from elsewhere
     * @param ?bool $onlyPauses whether the write itself, whatever the policy calls its tool, only pauses something (RouteTool::pauses()); null when that is not known
     * @return array<string, mixed>
     */
    private function decideOne(int $accountId, array $guard, array $call, int $nowMs, ?array $budgets, ?string $budgetsUnknown, ?array $bids, ?bool $onlyPauses): array
    {
        $policy = self::policyFor($guard['policy'], $call);
        if ($guard['killed'] && !$guard['enabled']) {
            // A dry run is the limits', and they are off: the switch refuses what it refuses, and lets a pause run.
            $policy['mode'] = 'enforce';
        }
        $conn = new Connection($this->db);
        $rule = $policy['tools'][$call['tool']] ?? null;
        $named = $kind = is_array($rule) && is_string($rule['kind'] ?? null) ? $rule['kind'] : 'other';
        if ($onlyPauses === true && (is_array($rule) || $guard['killed'])) {
            // With the switch on it runs whether or not the policy lists its tool.
            $kind = 'pause';
            $policy['tools'][$call['tool']] = ['kind' => $kind] + (is_array($rule) ? $rule : ['action' => 'check']);
        }
        $caps = $policy['caps']['daily_spend'] > 0 || $policy['caps']['monthly_spend'] > 0 || $policy['caps']['campaign_daily_budget'] > 0;
        if ($budgets === null && $budgetsUnknown === null && RouteTool::isAdActivate($call['tool']) && $kind === 'enable' && $caps) {
            [$budgets, $budgetsUnknown] = ($this->budgets)($accountId, (string) $policy['currency'], $call['args']);
        }
        if ($budgets === null && $budgetsUnknown === null) {
            $budgetsUnknown = 'The account\'s current daily budgets were not given, so what they add up to is not known.';
        }
        $about = is_string($rule['campaign_arg'] ?? null) ? $call['args'][$rule['campaign_arg']] ?? null : null;
        $about = is_string($about) || is_int($about) ? (string) $about : null;
        $store = new GuardStore($conn);
        $read = (new GuardState($conn, $store))->read($accountId, $policy, $guard['killed'], $nowMs, $budgets, $budgetsUnknown, $about);
        if ($bids !== null) {
            $read['state']['bids'] = $bids;
        }
        if (RouteTool::isActiveAdGroupCreate($call)) {
            // Creating an active ad group uses its campaign's existing spend
            // limit. It never activates a paused parent.
            unset($read['state']['paused_budgets'][(string) $call['args']['object_id']]);
        }
        $judged = GuardState::killPolicy($policy, $read['unknown']);
        $res = ['kind' => $named] + GuardEngine::evaluate($judged, $call, $read['state']);
        // The engine adds a turned-on or new campaign's budget to the caps
        // only when it has one; under a cap, a budget it does not have is
        // unknown, never nothing (CLAUDE.md #11).
        // An ad group or ad being turned on spends within its campaign's
        // budget, which is already counted; only a campaign adds one.
        if ($caps && $kind === 'enable' && !in_array($call['tool'], ['ad_group_activate', 'ad_activate'], true) && !isset($read['unknown']['budgets'])) {
            $campaign = $res['campaign'] ?? null;
            if ($campaign === null || (!array_key_exists($campaign, $read['state']['budgets'] ?? []) && !array_key_exists($campaign, $read['state']['paused_budgets'] ?? []))) {
                $read['unknown']['campaign_budget'] = 'The daily budget of ' . ($campaign ?? 'the campaign being turned on')
                    . ' was not among the budgets given, so what turning it on adds to the caps is not known.';
            }
        }
        if ($caps && $kind === 'create' && !(is_string($rule['value_arg'] ?? null) && $rule['value_arg'] !== '')) {
            $read['unknown']['campaign_budget'] = 'The policy names no argument of ' . $call['tool']
                . ' that holds the new daily budget (value_arg), so what it adds to the caps is not known.';
        }
        // The log keeps a campaign id to CAMPAIGN_WIDTH characters, so a longer
        // one never meets its earlier changes: its cooldown is not known.
        $campaign = $res['campaign'] ?? null;
        if (is_string($campaign) && mb_strlen($campaign) > GuardStore::CAMPAIGN_WIDTH && $policy['steps']['cooldown_hours'] > 0) {
            $read['unknown']['campaign_id'] = 'The campaign id is over ' . GuardStore::CAMPAIGN_WIDTH
                . ' characters, longer than the log keeps, so when it last changed is not known.';
        }
        // A held key's new ad group whose id was never answered may be the one this call raises, turns on or copies.
        $hours = max(24, $policy['steps']['cooldown_hours']);
        $adGroup = RouteTool::isActiveAdGroupCreate($call) ? $call['args']['like_ad_group'] ?? null : $about;
        $asks = $call['tool'] === 'ad_group_activate'
            || ($call['tool'] === Policy::AD_GROUP_TARGET_TOOL && $policy['steps']['cooldown_hours'] > 0 && ($res['to'] ?? 0) > ($res['from'] ?? 0));
        if ($asks && is_string($adGroup) && $store->madeUnnamedSince($accountId, $nowMs - (int) ($hours * 3600000), $adGroup)) {
            $read['unknown']['made_ad_group'] = 'An ad group was made in the last ' . GuardEngine::js($hours)
                . ' hours and OpenAI\'s answer did not give its id, so whether it is ' . $adGroup . ' is not known.';
        }
        $unknown = GuardState::relevantUnknowns($policy, $kind, $read['unknown']);
        if ($res['decision'] === 'allow' && ($rule['action'] ?? null) === 'check' && $unknown !== []) {
            $res['decision'] = 'ask';
            foreach ($unknown as $why) {
                $res['reasons'][] = ['code' => self::UNKNOWN_REASON, 'text' => $why];
            }
        }
        $kill = GuardEngine::killStatus($judged, $read['state']);
        // The engine checks the kill switch only for tools it holds to the
        // limits; the switch's promise is that a held key may only pause,
        // whatever kind the policy gives a write that does more.
        if ($kill['tripped'] && ($onlyPauses === false || !in_array($kind, ['pause', 'read'], true)) && !in_array($kill['code'], array_column($res['reasons'], 'code'), true)) {
            $res['decision'] = 'deny';
            array_unshift($res['reasons'], ['code' => (string) $kill['code'], 'text' => $kill['text'] . ' Only pausing is allowed until a person resets it.']);
        }
        if ($guard['enabled'] && $kill['tripped'] && !$guard['killed'] && $res['mode'] === 'enforce') {
            (new GuardStore($conn))->setKilled(
                $accountId,
                true,
                'guard: ' . (string) $kill['code'],
                intdiv($nowMs, 1000),
                automatic: true,
            );
            $this->tripped[$accountId] = true;
        }

        return $res;
    }

    /** The bid used by this request's check, while it holds the account lock. */
    public function checkedTargetBid(int $accountId, int $connectionId, string $groupId): ?int
    {
        $checked = $this->checkedTargets[$accountId] ?? null;

        return ($this->locks[$accountId] ?? 0) > 0 && $checked !== null
            && $checked['connection_id'] === $connectionId && $checked['object_id'] === $groupId
            ? $checked['target_micros'] : null;
    }

    /**
     * A write that makes or turns on an ad group, as the bid change it is
     * beside the call itself, and the current bids to check it from.
     *
     * A new ad group is judged from the ad group it copies. Applied from a
     * proposal, it is sent the bid saved then, so it is a bid change when the
     * same request would send another bid now. And a copy that a held key
     * made and that is not live may hold a bid its source no longer has:
     * turned on, or copied into one that is live, it is judged from the ad
     * group the copies started from, as that one bids now.
     *
     * The call then names where the bid comes from (`bid_from`) and its
     * Target CPA when it has one. Bids that differ in more than the Target
     * CPA, or that cannot be read, are given no current bid, so the limits
     * ask.
     *
     * @param array<string, mixed> $policy
     * @param array{tool: string, args: array<string, mixed>} $call
     * @param array<string, mixed> $body
     * @param array<string, mixed>|null $preview the saved preview when a proposal is applied, null for a direct write
     * @return array{0: array{tool: string, args: array<string, mixed>}, 1: array<string, float>|null}
     */
    private function withBidChange(int $accountId, array $policy, array $call, string $method, string $path, array $body, ?array $preview): array
    {
        $asSent = fn (): array => [$call, $this->checkedBidsForCall($accountId, $policy, RouteTool::newGroupTarget($call) ?? $call)];
        $connectionId = RouteTool::adGroupCreateConnection($method, $path);
        $goesLive = $call['tool'] === 'ad_group_activate';
        if ($connectionId === null && !$goesLive) {
            return $asSent();
        }
        $groupId = $connectionId === null ? (string) $call['args']['object_id'] : self::copiedGroup($body);
        $saved = $connectionId !== null && $preview !== null ? (array) ($preview['create']['bidding_config'] ?? []) : null;
        $connectionId ??= (int) $call['args']['connection_id'];
        $putAside = $goesLive && (new GuardStore(new Connection($this->db)))->adGroupMadeFrom($accountId, $groupId) !== null;
        $rule = self::policyFor($policy, ['tool' => Policy::AD_GROUP_TARGET_TOOL, 'args' => []])['tools'][Policy::AD_GROUP_TARGET_TOOL] ?? null;
        if (($saved === null && !$putAside) || ($rule['action'] ?? null) === 'allow') {
            return $asSent();
        }

        $read = $this->groupBid ?? $this->readGroupBid(...);
        $group = $read($accountId, $connectionId, $groupId);
        $now = $group['bid'] ?? null;
        if ($now !== null && isset($call['args']['target_micros'])) {
            unset($now['strategy'], $now['max_bid_micros']);
            $now = ['strategy' => 'target_cpa', 'target_micros' => $call['args']['target_micros']] + $now;
        }
        [$fromId, $from] = $putAside ? $this->copiesStartedFrom($accountId, $connectionId, $groupId, $group, $read) : [$groupId, $group];
        $to = $saved ?? $now;
        if ($fromId === $groupId && $group !== null && $to !== null && $now !== null && self::sameBid($to, $now)) {
            return $asSent();
        }
        if ($from !== null && $to !== null && !isset($call['args']['target_micros']) && self::sameBid($from['bid'], $to)) {
            return [$call, null];
        }

        $target = ($to['strategy'] ?? null) === 'target_cpa' && is_int($to['target_micros'] ?? null) ? $to['target_micros'] : null;
        $call['args']['bid_from'] = $fromId;
        if ($target !== null) {
            $call['args']['target_micros'] = $target;
        }
        $comparable = $from !== null && $target !== null && $from['currency'] === $policy['currency']
            && ($from['bid']['strategy'] ?? null) === 'target_cpa' && self::sameBid(['target_micros' => $target] + $from['bid'], $to);

        return [$call, $comparable ? [$fromId => $from['bid']['target_micros'] / 1_000_000] : null];
    }

    /**
     * The ad group a write that makes one copies; null for any other write.
     *
     * @param array<string, mixed> $body
     */
    private static function groupCopiedBy(string $method, string $path, array $body): ?string
    {
        return RouteTool::adGroupCreateConnection($method, $path) !== null ? self::copiedGroup($body) : null;
    }

    /** @param array<string, mixed> $body */
    private static function copiedGroup(array $body): string
    {
        return is_string($body['like_ad_group'] ?? null) ? $body['like_ad_group'] : '';
    }

    /**
     * The ad group whose bid a copy that is not live is judged from: the
     * first one back that is live or that no held key made. Its bid is null
     * when it cannot be read.
     *
     * @param array{status: ?string, currency: ?string, bid: array<string, mixed>}|null $group $groupId as read
     * @return array{0: string, 1: array{status: ?string, currency: ?string, bid: array<string, mixed>}|null}
     */
    private function copiesStartedFrom(int $accountId, int $connectionId, string $groupId, ?array $group, \Closure $read): array
    {
        $store = new GuardStore(new Connection($this->db));
        for ($copies = 0; $copies < self::MAX_COPIES; $copies++) {
            if ($group === null || $group['status'] === 'active') {
                return [$groupId, $group];
            }
            $source = $store->adGroupMadeFrom($accountId, $groupId);
            if ($source === null) {
                return [$groupId, $group];
            }
            $groupId = $source;
            $group = $read($accountId, $connectionId, $groupId);
        }

        return [$groupId, null];
    }

    /**
     * Whether two bids to send are the same, whatever order their fields and audiences are in.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function sameBid(array $a, array $b): bool
    {
        $sorted = static function (array $bid): array {
            $audiences = (array) ($bid['custom_audience_bid_multipliers'] ?? []);
            sort($audiences);

            return ['custom_audience_bid_multipliers' => $audiences] + $bid;
        };

        return $sorted($a) == $sorted($b);
    }

    /** @return array{status: ?string, currency: ?string, bid: array<string, mixed>}|null */
    private function readGroupBid(int $accountId, int $connectionId, string $groupId): ?array
    {
        try {
            $connection = (new AdConnectionStore(new Connection($this->db)))->get($accountId, $connectionId);

            return ($connection['platform'] ?? null) !== OpenAiAdsConnections::PLATFORM ? null
                : ['currency' => $connection['account']['currency'] ?? null] + (new AdCampaignsController($this->db, $accountId))->groupBid($connectionId, $groupId);
        } catch (\Throwable $e) {
            error_log('p202: spend guard: the bid of ad group ' . $groupId . ' could not be read: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Read live bids only for a routed write. Standalone policy checks and
     * unapproved proposals use only state supplied to the check.
     *
     * @param array<string, mixed> $policy
     * @param array{tool: string, args: array<string, mixed>} $call
     * @return array<string, float>|null
     */
    private function checkedBidsForCall(int $accountId, array $policy, array $call): ?array
    {
        $policy = self::policyFor($policy, $call);
        $rule = $policy['tools'][$call['tool']] ?? null;
        $args = $call['args'];
        if ($call['tool'] !== Policy::AD_GROUP_TARGET_TOOL || ($rule['kind'] ?? null) !== 'bid'
            || ($rule['action'] ?? null) !== 'check' || !isset($args['target_micros'])
        ) {
            return null;
        }
        $targetBid = $this->targetBid ?? $this->readTargetBid(...);
        $current = $targetBid($accountId, (string) $policy['currency'], $args);
        if ($current === null) {
            return null;
        }
        $objectId = (string) $args['object_id'];
        $this->checkedTargets[$accountId] = [
            'connection_id' => (int) $args['connection_id'],
            'object_id' => $objectId,
            'target_micros' => $current,
        ];

        return [$objectId => $current / 1_000_000];
    }

    /** @param array<string, mixed> $args The scoped connection and ad group. */
    private function readTargetBid(int $accountId, string $currency, array $args): ?int
    {
        $connectionId = (int) $args['connection_id'];
        $groupId = (string) $args['object_id'];
        try {
            $connection = (new AdConnectionStore(new Connection($this->db)))->get($accountId, $connectionId);
            if (($connection['platform'] ?? null) !== OpenAiAdsConnections::PLATFORM
                || ($connection['account']['currency'] ?? null) !== $currency
            ) {
                return null;
            }
            $record = (new AdCampaignsController($this->db, $accountId))->get($connectionId, 'ad-groups', $groupId)['data'];
            $config = $record['bidding_config'] ?? null;
            $micros = $config['target_micros'] ?? null;

            return ($record['id'] ?? null) === $groupId && ($config['target_strategy'] ?? null) === 'target_cpa'
                && is_int($micros) && $micros > 0 ? $micros : null;
        } catch (\Throwable $e) {
            error_log('p202: spend guard: the current Target CPA could not be read: ' . $e->getMessage());

            return null;
        }
    }

    /** The key's label, which the log keeps as the agent: an AI connection's names its assistant. */
    public function callerLabel(): string
    {
        return $this->caller()['label'];
    }

    /** @return array<string, mixed>|null */
    private function guard(int $accountId): ?array
    {
        if (!array_key_exists($accountId, $this->guards)) {
            $this->guards[$accountId] = (new GuardStore(new Connection($this->db)))->inForce($accountId);
        }

        return $this->guards[$accountId];
    }

    /** @return array{source: string, label: string} */
    private function caller(): array
    {
        if ($this->caller !== null) {
            return $this->caller;
        }
        $source = ScopeRefusal::UNKNOWN;
        $label = 'an API key whose label could not be read';
        try {
            if (Auth::apiKeyLabelColumnExists($this->db)) {
                $conn = new Connection($this->db);
                [$match, $types, $values] = ApiKeyStore::matchKey($this->db, $this->bearerKey);
                $stmt = $conn->prepareRead('SELECT label FROM 202_api_keys WHERE ' . $match . ' AND user_id = ? LIMIT 1');
                $conn->bind($stmt, $types . 'i', [...$values, $this->callerUserId]);
                $row = $conn->fetchOne($stmt);
                if ($row !== null) {
                    $stored = is_string($row['label'] ?? null) ? $row['label'] : null;
                    $source = AiConnect::isConnectionLabel($stored) ? ScopeRefusal::AI_CONNECTION : ScopeRefusal::API_KEY;
                    $label = $stored !== null && $stored !== '' ? $stored : 'an API key with no label';
                }
            } else {
                // Without the label column the key's kind is unknown, which holds it as an AI connection would be.
                $label = 'an API key (this install keeps no key labels)';
            }
        } catch (\Throwable $e) {
            error_log('p202: spend guard: the key\'s label could not be read: ' . $e->getMessage());
        }

        return $this->caller = ['source' => $source, 'label' => $label];
    }

    /** @param array<string, mixed> $res */
    private function refusal(array $res, int $logId, string $source, bool $stageable): GuardRefusedException
    {
        $why = implode(' ', array_map(static fn (array $r): string => $r['text'], $res['reasons']));
        $details = [
            'decision' => $res['decision'],
            'tool' => $res['tool'],
            'kind' => $res['kind'],
            'mode' => $res['mode'],
            'reasons' => $res['reasons'],
            'log_id' => $logId,
        ];
        if ($res['mode'] !== 'enforce') {
            return new GuardRefusedException('The AI agent limits are in their dry run, so this write was logged and not run. The limits would '
                . ($res['decision'] === 'allow' ? 'allow it' : ($res['decision'] === 'ask' ? 'ask a person first' : 'refuse it'))
                . ($why !== '' ? ': ' . $why : '.') . ' A person switches them to enforce on Account › AI agent limits.', ErrorCode::GUARD_DRY_RUN, $details);
        }
        if ($res['decision'] === 'deny') {
            return new GuardRefusedException('The AI agent limits refuse this write: ' . $why, ErrorCode::GUARD_DENIED, $details);
        }
        $next = match (true) {
            $source === self::APPLY => ' A key the limits hold cannot approve it: a person applies this change.',
            $stageable => ' Send it again with staged=1 to propose it for a person to apply.',
            default => ' This write cannot be proposed, so a person makes it, signed in or with a key the limits do not hold.',
        };

        return new GuardRefusedException('The AI agent limits want a person\'s yes for this write: ' . $why . $next, ErrorCode::GUARD_ASK, $details);
    }
}
