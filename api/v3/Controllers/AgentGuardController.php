<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\AgentGuardGate;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\QueryInt;
use Api\V3\Support\RequestFlag;
use Prosper202\AgentGuard\GuardEngine;
use Prosper202\AgentGuard\GuardState;
use Prosper202\AgentGuard\GuardStore;
use Prosper202\AgentGuard\Policy;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;

/**
 * The account's AI agent limits: the spend guard's settings and policy, its
 * kill switch, its log, and a check an agent asks before a write Prosper202
 * does not make itself (an ad platform's own budget or bid tool).
 */
final class AgentGuardController
{
    private const SETTINGS_KEYS = ['enabled', 'applies_to', 'policy'];
    private const CHECK_KEYS = ['tool', 'args', 'budgets', 'bids', 'paused_budgets', 'will_run'];

    private readonly Connection $conn;
    private readonly GuardStore $store;

    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly AgentGuardGate $gate,
        private readonly string $by,
        private readonly \Closure $clock,
    ) {
        $this->conn = new Connection($db);
        $this->store = new GuardStore($this->conn);
    }

    public function get(): array
    {
        $guard = $this->store->load($this->userId);
        $currency = $this->accountCurrency();
        $policy = $guard['policy'] ?? Policy::starting($currency !== RowCurrency::UNKNOWN ? $currency : 'USD');
        $nowMs = ($this->clock)();
        $read = (new GuardState($this->conn, $this->store))->read($this->userId, $policy, $guard['killed'] ?? false, $nowMs);
        $kill = GuardEngine::killStatus(GuardState::killPolicy($policy, $read['unknown']), $read['state']);

        return ['data' => [
            'saved' => $guard !== null,
            'enabled' => $guard['enabled'] ?? false,
            'applies_to' => $guard['applies_to'] ?? 'ai_connections',
            'policy' => $policy,
            'killed' => $guard['killed'] ?? false,
            'killed_at' => isset($guard['killed_at']) ? gmdate('c', $guard['killed_at']) : null,
            'killed_by' => $guard['killed_by'] ?? null,
            'updated_at' => isset($guard['updated_at']) ? gmdate('c', $guard['updated_at']) : null,
            'updated_by' => $guard['updated_by'] ?? null,
            'status' => [
                'kill_switch' => $kill,
                'spend_today' => $read['state']['spend_today'],
                'spend_month' => $read['state']['spend_month'],
                'changes_24h' => count(array_filter($read['state']['changes'], static fn (array $c): bool => $nowMs - $c['ts'] < 86400000)),
                'unknown' => $read['unknown'] === [] ? new \stdClass() : $read['unknown'],
            ],
        ]];
    }

    /** @param array<string, mixed> $payload */
    public function put(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, self::SETTINGS_KEYS, 'the AI agent limits');
        $errors = [];
        foreach (self::SETTINGS_KEYS as $k) {
            if (!array_key_exists($k, $payload)) {
                $errors[$k] = 'Required: the limits are saved whole, with enabled, applies_to and policy.';
            }
        }
        if (array_key_exists('enabled', $payload) && !is_bool($payload['enabled'])) {
            $errors['enabled'] = 'true or false.';
        }
        if (array_key_exists('applies_to', $payload) && !in_array($payload['applies_to'], GuardStore::APPLIES_TO, true)) {
            $errors['applies_to'] = 'ai_connections (the keys made by connecting an AI assistant) or api_keys (every API key).';
        }
        if (array_key_exists('policy', $payload)) {
            $errors += Policy::errors($payload['policy']);
        }
        $currency = $this->accountCurrency();
        if ($errors === [] && !array_key_exists('currency', $payload['policy']) && $currency === RowCurrency::UNKNOWN) {
            $errors['policy.currency'] = 'Required: the account has no currency set, so the caps need one.';
        }
        if ($errors !== []) {
            throw new ValidationException('The AI agent limits were not saved', $errors);
        }
        $policy = Policy::normalized($payload['policy'], $currency);
        $this->store->save($this->userId, $payload['enabled'], $payload['applies_to'], $policy, $this->by, intdiv(($this->clock)(), 1000));

        return $this->get();
    }

    /**
     * Saves the starting limits over whatever is stored, read or not: in a
     * dry run, holding every API key, so nothing a key sends runs until a
     * person looks again. For the page, when the stored limits do not read.
     */
    public function startOver(): array
    {
        $currency = $this->accountCurrency();
        $policy = Policy::starting($currency !== RowCurrency::UNKNOWN ? $currency : 'USD');
        $this->store->save($this->userId, true, 'api_keys', $policy, $this->by, intdiv(($this->clock)(), 1000));

        return $this->get();
    }

    /** @param array<string, mixed> $payload */
    public function kill(array $payload, bool $on): array
    {
        PayloadKeys::refuseUnknown($payload, [], $on ? 'turning the kill switch on' : 'resetting the kill switch');
        if (!$this->store->setKilled($this->userId, $on, $this->by, intdiv(($this->clock)(), 1000))) {
            throw new NotFoundException('This account has no AI agent limits saved yet: save them first (PUT /agent-guard, or p202 guard set).');
        }

        return $this->get();
    }

    /** @param array<string, mixed> $params */
    public function log(array $params): array
    {
        $unknown = array_diff(array_keys($params), ['limit', 'before']);
        if ($unknown !== []) {
            throw new ValidationException('Unknown parameter', [(string) reset($unknown) => 'Not a parameter of the log. Valid: limit, before']);
        }
        $limit = QueryInt::param($params, 'limit', 50, 1, 500);
        $before = array_key_exists('before', $params) && $params['before'] !== '' && $params['before'] !== null
            ? QueryInt::param($params, 'before', 1, 1, PHP_INT_MAX, 'a log entry\'s id')
            : null;
        $guard = $this->store->load($this->userId);
        $keep = $guard === null ? GuardEngine::AUDIT_FIELDS : GuardEngine::auditKept($guard['policy']);
        $rows = $this->store->entries($this->userId, $limit + 1, $before, $keep);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        return ['data' => $rows, 'meta' => ['has_more' => $more, 'before' => $more ? $rows[$limit - 1]['id'] : null]];
    }

    /**
     * What the limits decide for one call, with the account's live state and
     * the budgets or bids the caller read from the platform. Logged; with
     * will_run, an allowed call is logged as run and counts as a change.
     *
     * @param array<string, mixed> $payload
     */
    public function check(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, self::CHECK_KEYS, 'a check');
        $errors = [];
        $tool = $payload['tool'] ?? null;
        if (!is_string($tool) || preg_match('/^[A-Za-z0-9_.\-]{1,64}$/D', $tool) !== 1) {
            $errors['tool'] = 'Required: the tool\'s name as the policy lists it, letters, numbers, dots, underscores or hyphens.';
        }
        $args = $payload['args'] ?? [];
        if (!is_array($args) || ($args !== [] && array_is_list($args))) {
            $errors['args'] = 'An object of the tool\'s arguments.';
        }
        $amounts = [];
        foreach (['budgets', 'bids', 'paused_budgets'] as $k) {
            if (!array_key_exists($k, $payload)) {
                continue;
            }
            $v = $payload[$k];
            if (!is_array($v) || ($v !== [] && array_is_list($v))) {
                $errors[$k] = 'An object of campaign id to its current amount, in the policy\'s currency.';
                continue;
            }
            $read = [];
            foreach ($v as $id => $amount) {
                if (!((is_int($amount) || is_float($amount)) && is_finite((float) $amount) && $amount >= 0)) {
                    $errors[$k . '.' . $id] = 'A number of 0 or more.';
                    continue;
                }
                $read[(string) $id] = (float) $amount;
            }
            $amounts[$k] = $read;
        }
        $willRun = RequestFlag::param($payload, 'will_run', false);
        if ($errors !== []) {
            throw new ValidationException('The check was not made', $errors);
        }
        // Every check is made under the account's lock, as a held write is:
        // with will_run the logged row reserves the change, and the next
        // check lays it over the budgets it is given (GuardState::
        // countedBudgets()), so two callers reading the same budgets cannot
        // both be let through on the same count or the same cap.
        $this->gate->lock($this->userId);
        try {
            return $this->checkLocked($tool, $args, $amounts, $willRun);
        } finally {
            $this->gate->release($this->userId);
        }
    }

    /**
     * @param array<string, mixed> $args
     * @param array<string, array<string, float>> $amounts
     */
    private function checkLocked(string $tool, array $args, array $amounts, bool $willRun): array
    {
        $guard = $this->store->load($this->userId);
        if ($guard === null) {
            throw new NotFoundException('This account has no AI agent limits saved yet: save them first (PUT /agent-guard, or p202 guard set).');
        }
        $nowMs = ($this->clock)();
        $call = ['tool' => $tool, 'args' => $args];
        $budgets = isset($amounts['budgets']) || isset($amounts['paused_budgets'])
            ? ['budgets' => $amounts['budgets'] ?? [], 'paused_budgets' => $amounts['paused_budgets'] ?? []]
            : null;
        $res = $this->gate->decide($this->userId, $guard, $call, $nowMs, $budgets, null, $amounts['bids'] ?? null);
        // Switched off, the limits hold nobody; on, only an allow in enforce mode may run.
        $mayRun = !$guard['enabled'] || ($res['mode'] === 'enforce' && $res['decision'] === 'allow');
        $runs = $willRun && $mayRun;
        $logId = $this->store->recordDecision(
            $this->userId,
            $nowMs,
            $this->by,
            'check',
            'POST',
            '/agent-guard/check',
            $res,
            StagedChangesController::redactSecrets($args),
            $runs,
            $guard['policy'],
            $runs ? 'checked before running elsewhere' : null
        );

        return ['data' => [
            'decision' => $res['decision'],
            'may_run' => $mayRun,
            'logged_as_run' => $runs,
            'tool' => $res['tool'],
            'kind' => $res['kind'],
            'mode' => $res['mode'],
            'reasons' => $res['reasons'],
            'campaign' => $res['campaign'] ?? null,
            'from' => $res['from'] ?? null,
            'to' => $res['to'] ?? null,
            'change_pct' => $res['change_pct'] ?? null,
            'log_id' => $logId,
            'enabled' => $guard['enabled'],
        ]];
    }

    private function accountCurrency(): string
    {
        return RowCurrency::ofAccount($this->conn, $this->userId);
    }
}
