<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Auth;
use Api\V3\ErrorCode;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\GuardRefusedException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\WriteCommittedException;
use Api\V3\HttpException;
use Prosper202\AdPlatforms\AdPlatformUnavailable;
use Prosper202\AgentGuard\GuardEngine;
use Prosper202\AgentGuard\GuardState;
use Prosper202\AgentGuard\GuardStore;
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

    private ?array $caller = null;
    /** @var array<int, array<string, mixed>|null> */
    private array $guards = [];
    /** @var array<int, int> account id => how many holds of its lock this request has taken */
    private array $locks = [];
    /** @var array<int, true> the accounts whose kill switch the figures tripped in this request, with the pausing still to do */
    private array $tripped = [];
    /** When this request began, in milliseconds. */
    private readonly int $startedMs;

    /**
     * @param \Closure(int, string, array<string, string|int>): array{0: ?array, 1: ?string} $budgets reads the
     *     account's daily budgets for a policy currency and the turned-on object (AgentGuardBudgets)
     * @param \Closure(): int $clock milliseconds
     * @param int $lockWaitSeconds how long a held write waits for another held write to the same account to finish
     */
    public function __construct(
        private readonly \mysqli $db,
        private readonly string $bearerKey,
        private readonly int $callerUserId,
        private readonly bool $signedInBySession,
        private readonly \Closure $budgets,
        private readonly \Closure $clock,
        private readonly int $lockWaitSeconds = 15,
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
     * @param array<string, mixed> $body the request's body, which decides whether some writes remove (RouteTool::removes())
     * @throws GuardRefusedException when the write may not run
     */
    public function check(int $accountId, string $method, string $path, string $area, string $source, bool $stageable, array $body = []): ?int
    {
        $logId = $this->checkLogged($accountId, $method, $path, $area, $source, $stageable, $body);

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
     * @return list<int>
     * @throws GuardRefusedException when the write may not run
     */
    public function checkEach(int $accountId, string $method, string $path, array $areas, string $source, bool $stageable, array $body = []): array
    {
        $logIds = [];
        foreach ($areas as $area) {
            try {
                $logId = $this->checkLogged($accountId, $method, $path, $area, $source, $stageable, $body);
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
     */
    private function checkLogged(int $accountId, string $method, string $path, string $area, string $source, bool $stageable, array $body): ?int
    {
        if (!$this->covers($accountId)) {
            return null;
        }
        $held = $this->holds($accountId);
        if (!$held && ($source === self::STAGED || $this->pausable($accountId, $method, $path, $area, $source, $body) === null)) {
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
            unset($this->guards[$accountId]);
            if ($this->holds($accountId)) {
                $guard = $this->guard($accountId);
                $call = RouteTool::of($method, $path, $area, $guard['policy'], $body);
                $logId = $this->decideAndRecord($accountId, $guard, $call, $method, $path, $source, $stageable);
            } else {
                $logId = $source !== self::STAGED && $this->covers($accountId) ? $this->logUnlimited($accountId, $method, $path, $area, $source, $body) : null;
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
    private function pausable(int $accountId, string $method, string $path, string $area, string $source, array $body): ?array
    {
        $policy = $this->guard($accountId)['policy'] ?? [];
        $call = RouteTool::of($method, $path, $area, $policy, $body);
        [$kind, $object] = RouteTool::kindAndObject($call, $policy);

        return TouchedStore::objectOf($source, $path, $call['tool'], $kind, $object) === null ? null : $call;
    }

    /**
     * Notes a write of a covered key while the limits are off, so the kill
     * switch finds what it changed. Null when it could pause nothing about it.
     *
     * @param array<string, mixed> $body
     */
    private function logUnlimited(int $accountId, string $method, string $path, string $area, string $source, array $body): ?int
    {
        $call = $this->pausable($accountId, $method, $path, $area, $source, $body);

        return $call === null ? null : (new GuardStore(new Connection($this->db)))->recordUnlimited(
            $accountId,
            ($this->clock)(),
            $this->caller()['label'],
            $source,
            $method,
            $path,
            $call,
            $this->guard($accountId)['policy']
        );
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
                . 'Try it again once that one finishes.'))->coded(ErrorCode::CONFLICT);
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
        unset($this->locks[$accountId]);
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
     * @return list<int>
     * @throws ConflictException when the kill switch went on after this request began
     */
    public function approved(int $accountId, ?string $agent, string $method, string $path, array $areas, array $body): array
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
                    ? RouteTool::of($method, $path, $area, $guard['policy'], $body)
                    : $this->pausable($accountId, $method, $path, $area, GuardStore::APPROVED, $body);
                if ($call !== null) {
                    $logIds[] = $store->recordApproved($accountId, ($this->clock)(), $agent, $method, $path, $call, $guard['policy'], $killed);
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
     */
    private function decideAndRecord(int $accountId, array $guard, array $call, string $method, string $path, string $source, bool $stageable): ?int
    {
        $policy = $guard['policy'];
        $nowMs = ($this->clock)();
        $res = $this->decide($accountId, $guard, $call, $nowMs, onlyPauses: RouteTool::pauses($method, $path));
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
        $logId = $store->recordDecision($accountId, $nowMs, $agent, $source, $method, $path, $res, $call['args'], $runs, $policy);
        if (!$runs) {
            throw $this->refusal($res, $logId, $source, $stageable);
        }

        return $logId;
    }

    /**
     * Notes that a write check() let through did not run, so it no longer
     * counts as a change. Kept, and marked as not confirmed, when the write
     * may have landed: a WriteCommittedException, or a platform whose answer
     * did not show the change done or undone.
     */
    public function notRun(int $accountId, int $logId, \Throwable $why): void
    {
        $unsure = self::mayHaveRun($why);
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
                    . 'Try it again in a minute.', [], $e);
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
            $store = new GuardStore($conn);
            if ($decided === null) {
                if ($store->killSwitch($accountId) === null) {
                    return;
                }
                // A pause under way is written down first.
                $this->lock($accountId);
            }
            try {
                $switch = $store->killSwitch($accountId);
                if ($switch === null || ($decided !== null && $switch['killed_at'] !== $decided)) {
                    // Reset meanwhile, and perhaps turned on again: what that one pauses is not decided here.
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
                $touched->letRun($accountId, $path, $approval, $now);
            } finally {
                if ($decided === null) {
                    $this->release($accountId);
                }
            }
        } catch (\Throwable $e) {
            error_log('p202: the agents\' kill switch of account ' . $accountId . ($decided === null ? ' may have paused, and left running now, what ' : ' may still pause what ')
                . $path . ' turned on: ' . $e->getMessage());
        }
    }

    /**
     * Notes that the writes check() let through left everything as it was,
     * when what they answered says so (`data.unchanged`): not an agent's
     * change, whoever made it before.
     *
     * @param list<int> $logIds
     */
    public function answered(int $accountId, array $logIds, mixed $answer): void
    {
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
     * The engine's decision with the account's live state, an allow that
     * rested on something unknown turned into an ask, every write but a pause
     * refused while the kill switch is on, and a kill switch the figures
     * tripped kept on until a person resets it (enforce only).
     *
     * @param array<string, mixed> $guard
     * @param array{tool: string, args: array<string, mixed>} $call
     * @param array<string, float>|null $bids current bids, for a bid tool checked from elsewhere
     * @param bool $onlyPauses whether the write itself, whatever the policy calls its tool, only pauses something (RouteTool::pauses())
     * @return array<string, mixed>
     */
    public function decide(int $accountId, array $guard, array $call, int $nowMs, ?array $budgets = null, ?string $budgetsUnknown = null, ?array $bids = null, bool $onlyPauses = false): array
    {
        $policy = $guard['policy'];
        if ($guard['killed'] && !$guard['enabled']) {
            // A dry run is the limits', and they are off: the switch refuses what it refuses, and lets a pause run.
            $policy['mode'] = 'enforce';
        }
        $conn = new Connection($this->db);
        $rule = $policy['tools'][$call['tool']] ?? null;
        $named = $kind = is_array($rule) && is_string($rule['kind'] ?? null) ? $rule['kind'] : 'other';
        if ($onlyPauses && (is_array($rule) || $guard['killed'])) {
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
        $read = (new GuardState($conn, new GuardStore($conn)))->read($accountId, $policy, $guard['killed'], $nowMs, $budgets, $budgetsUnknown);
        if ($bids !== null) {
            $read['state']['bids'] = $bids;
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
        $unknown = GuardState::relevantUnknowns($policy, $kind, $read['unknown']);
        if ($res['decision'] === 'allow' && ($rule['action'] ?? null) === 'check' && $unknown !== []) {
            $res['decision'] = 'ask';
            foreach ($unknown as $why) {
                $res['reasons'][] = ['code' => self::UNKNOWN_REASON, 'text' => $why];
            }
        }
        $kill = GuardEngine::killStatus($judged, $read['state']);
        // The engine checks the kill switch only for tools it holds to the
        // limits; the switch's promise is that a held key may only pause.
        if ($kill['tripped'] && !in_array($kind, ['pause', 'read'], true) && !in_array($kill['code'], array_column($res['reasons'], 'code'), true)) {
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
