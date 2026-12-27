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
use Prosper202\AdPlatforms\OpenAiAds\OpenAiAdsConnections;
use Prosper202\AgentGuard\GuardEngine;
use Prosper202\AgentGuard\GuardState;
use Prosper202\AgentGuard\GuardStore;
use Prosper202\AgentGuard\Policy;
use Prosper202\AgentGuard\RouteTool;
use Prosper202\Database\Connection;
use Prosper202\User\ApiKeyStore;

/**
 * Holds the writes an agent sends with an API key to the account's spend
 * guard. A request signed in through the app is a person and is never held;
 * a key is held when the guard is on and covers it: every API key, or only
 * the keys made by connecting an AI assistant. A key whose kind cannot be
 * read counts as an AI connection's (CLAUDE.md #11).
 *
 * A direct write runs only when the guard allows it in enforce mode. In the
 * dry run every write is refused and logged with what the guard would have
 * decided. A staged write is a proposal, so it is recorded unless the policy
 * refuses it outright; applying one is held like a direct write when the key
 * applying it is held, and is a person's approval otherwise.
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
    /** @var array<int, array{connection_id: int, object_id: string, target_micros: int}> */
    private array $checkedTargets = [];

    /**
     * @param \Closure(int, string, array<string, string|int>): array{0: ?array, 1: ?string} $budgets reads the
     *     account's daily budgets for a policy currency and the turned-on object (AgentGuardBudgets)
     * @param \Closure(): int $clock milliseconds
     * @param int $lockWaitSeconds how long a held write waits for another held write to the same account to finish
     * @param (\Closure(int, string, array<string, mixed>): ?int)|null $targetBid reads a group's comparable Target CPA in micros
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
    ) {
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
     * Whether this request's caller is held to account $accountId's guard.
     */
    public function holds(int $accountId): bool
    {
        if ($this->signedInBySession) {
            return false;
        }
        $guard = $this->guard($accountId);
        if ($guard === null || !$guard['enabled']) {
            return false;
        }

        return $guard['applies_to'] === 'api_keys' || $this->caller()['source'] !== ScopeRefusal::API_KEY;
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
    public function check(
        int $accountId,
        string $method,
        string $path,
        string $area,
        string $source,
        bool $stageable,
        array $body = [],
        ?array $preview = null,
    ): ?int {
        if (!$this->holds($accountId)) {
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
            if (!$this->holds($accountId)) {
                if ($source !== self::STAGED) {
                    $this->release($accountId);
                }

                return null;
            }
            $guard = $this->guard($accountId);
            $call = RouteTool::of($method, $path, $area, $guard['policy'], $body, $preview);
            $bids = $source === self::STAGED ? null : $this->checkedBidsForCall($accountId, $guard['policy'], RouteTool::newGroupTarget($call) ?? $call);

            return $this->decideAndRecord($accountId, $guard, $call, $method, $path, $source, $stageable, $bids);
        } catch (\Throwable $e) {
            if ($source !== self::STAGED) {
                $this->release($accountId);
            }
            throw $e;
        }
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
    ): ?int {
        $policy = $guard['policy'];
        $nowMs = ($this->clock)();
        $res = $this->decide($accountId, $guard, $call, $nowMs, bids: $bids);
        if ($call['tool'] === RouteTool::GOOGLE_ADS_GEO_BIDS && $res['decision'] !== 'deny') {
            // The generic route check sees no recomputed location changes, and
            // this route cannot stage the batch for approval.
            $res['decision'] = 'ask';
            $res['reasons'] = [RouteTool::GOOGLE_ADS_GEO_BIDS_REASON];
        }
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

            return null;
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
     * counts as a change. Kept when the write may have landed: a
     * WriteCommittedException, or an ad platform whose answer did not show
     * the change done or undone.
     */
    public function notRun(int $accountId, int $logId, \Throwable $why): void
    {
        if ($why instanceof WriteCommittedException || $why instanceof UpstreamUnavailableException) {
            return;
        }
        try {
            (new GuardStore(new Connection($this->db)))->markNotRun($accountId, $logId, 'did not run: ' . $why->getMessage());
        } catch (\Throwable $e) {
            error_log('p202: spend guard: log entry ' . $logId . ' could not be marked as not run: ' . $e->getMessage());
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
     * a bid change, from the bid of the ad group it copies: the stricter of
     * the two answers holds, and the answer carries the bid from and to.
     *
     * @param array<string, mixed> $guard
     * @param array{tool: string, args: array<string, mixed>} $call
     * @param array<string, float>|null $bids current bids, for a bid tool checked from elsewhere
     * @return array<string, mixed>
     */
    public function decide(int $accountId, array $guard, array $call, int $nowMs, ?array $budgets = null, ?string $budgetsUnknown = null, ?array $bids = null): array
    {
        $res = $this->decideOne($accountId, $guard, $call, $nowMs, $budgets, $budgetsUnknown, $bids);
        $target = RouteTool::newGroupTarget($call);
        if ($target === null) {
            return $res;
        }
        $bid = $this->decideOne($accountId, $guard, $target, $nowMs, $budgets, $budgetsUnknown, $bids);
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
     * @param array<string, float>|null $bids
     * @return array<string, mixed>
     */
    private function decideOne(int $accountId, array $guard, array $call, int $nowMs, ?array $budgets, ?string $budgetsUnknown, ?array $bids): array
    {
        $policy = self::policyFor($guard['policy'], $call);
        $conn = new Connection($this->db);
        $rule = $policy['tools'][$call['tool']] ?? null;
        $kind = is_array($rule) && is_string($rule['kind'] ?? null) ? $rule['kind'] : 'other';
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
        if (RouteTool::isActiveAdGroupCreate($call)) {
            // Creating an active ad group uses its campaign's existing spend
            // limit. It never activates a paused parent.
            unset($read['state']['paused_budgets'][(string) $call['args']['object_id']]);
        }
        $judged = GuardState::killPolicy($policy, $read['unknown']);
        $res = GuardEngine::evaluate($judged, $call, $read['state']);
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
            $this->guards[$accountId] = (new GuardStore(new Connection($this->db)))->load($accountId);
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
