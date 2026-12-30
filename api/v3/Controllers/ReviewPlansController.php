<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\QueryInt;
use Prosper202\Database\Connection;
use Prosper202\Report\AccountZone;
use Prosper202\Report\ReviewPlan\AccountReports;
use Prosper202\Report\ReviewPlan\Cadence;
use Prosper202\Report\ReviewPlan\PlanBody;
use Prosper202\Report\ReviewPlan\PlanCatalog;
use Prosper202\Report\ReviewPlan\PlanInputException;
use Prosper202\Report\ReviewPlan\PlanSuggestion;
use Prosper202\Report\ReviewPlan\ReviewPlanRunner;
use Prosper202\Report\ReviewPlan\ReviewPlanStore;

/**
 * Saved review plans (Analyze › Review Plans): which reports to check, how
 * often, and the action points a row is flagged at, run on a schedule by
 * the hourly cron and on request. The routes ask for
 * access_to_campaign_data: a plan's runs carry cost and income.
 */
final class ReviewPlansController
{
    private const RUN_KEYS = ['check_id'];
    private const RUNS_PARAMS = ['check_id', 'limit'];

    private readonly Connection $conn;
    private readonly ReviewPlanStore $store;
    private readonly string $installRoot;

    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
        $this->conn = new Connection($db);
        $this->store = new ReviewPlanStore($this->conn);
        $this->installRoot = dirname(__DIR__, 3);
    }

    /**
     * A suggested plan for a few answers (PlanSuggestion::PARAMS), with a
     * body ready for POST.
     *
     * @param array<string, mixed> $queryParams
     * @return array<string, mixed>
     */
    public function suggest(array $queryParams): array
    {
        self::refuseUnknownParams($queryParams, PlanSuggestion::PARAMS);
        $zone = $this->zone();
        $year = (int) (new \DateTimeImmutable('now', $zone))->format('Y');
        [$answers, $errors, $fromData] = PlanSuggestion::answers($queryParams, $year);
        if ($errors !== []) {
            throw new ValidationException('Invalid review plan answers', $errors);
        }
        $filled = null;
        if ($fromData) {
            [$answers, $filled] = PlanSuggestion::fill($answers, new AccountReports($this->db, $this->userId), time(), $zone);
            if (!array_key_exists('currency', $queryParams) && isset($filled['currency'])) {
                $answers['currency'] = $filled['currency'];
            }
        }
        if ($answers['budget'] === null) {
            throw new ValidationException('Invalid review plan answers', [
                'budget' => $fromData
                    ? 'is required: the account had no cost in the last 30 days to read it from'
                    : 'is required: your monthly ad budget, or from_data=1 to read it from the last 30 days',
            ]);
        }
        try {
            $plan = PlanSuggestion::suggest($answers, PlanCatalog::available($this->installRoot), $this->installRoot);
        } catch (PlanInputException $e) {
            throw new ValidationException('Invalid review plan answers', [$e->field => $e->getMessage()], $e);
        }

        return ['data' => $plan + ['filled_from_data' => $filled]];
    }

    /**
     * @param array<string, mixed> $queryParams
     * @return array<string, mixed>
     */
    public function list(array $queryParams): array
    {
        self::refuseUnknownParams($queryParams, []);

        return ['data' => array_map($this->present(...), $this->store->plans($this->userId))];
    }

    /** @return array<string, mixed> */
    public function get(int $id): array
    {
        return ['data' => $this->present($this->found($id))];
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, PlanBody::PLAN_KEYS, 'a review plan');
        $body = $this->body($payload, true);
        $id = $this->store->create($this->userId, $body, time(), $this->zone());

        return ['data' => $this->present($this->found($id))];
    }

    /**
     * Replace the plan: every field, and the whole list of checks. A check
     * sent with its id keeps its runs and schedule; one left out is
     * deleted.
     *
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(int $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, PlanBody::PLAN_KEYS, 'a review plan');
        $body = $this->body($payload, false);
        try {
            $updated = $this->store->replace($this->userId, $id, $body, time(), $this->zone());
        } catch (PlanInputException $e) {
            throw new ValidationException('Invalid review plan', [$e->field => $e->getMessage()], $e);
        }
        if ($updated === null) {
            throw new NotFoundException('No review plan ' . $id . ' in this account');
        }

        return ['data' => $this->present($this->found($id))];
    }

    /**
     * What DELETE would remove, removing nothing (`?dry_run=1`).
     *
     * @return array<string, mixed>
     */
    public function deletePreview(int $id): array
    {
        $plan = $this->present($this->found($id));

        return ['data' => [
            'dry_run' => true,
            'action' => 'delete',
            'resource' => 'reports/review-plans',
            'mode' => 'hard',
            'record' => $plan,
            'cascade' => [
                ['resource' => 'review-plan-checks', 'count' => count($plan['checks'])],
                ['resource' => 'review-plan-runs', 'count' => $this->store->runCount($this->userId, $id)],
            ],
        ]];
    }

    public function delete(int $id): void
    {
        if (!$this->store->delete($this->userId, $id)) {
            throw new NotFoundException('No review plan ' . $id . ' in this account');
        }
    }

    /**
     * Run the plan's checks now ({"check_id": n} for one), recording each
     * run beside the scheduled ones. The schedule is left as it was.
     *
     * @param array<array-key, mixed> $payload
     * @return array<string, mixed>
     */
    public function run(int $id, array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, self::RUN_KEYS, 'a review plan run');
        $checkId = $payload['check_id'] ?? null;
        if ($checkId !== null && (!is_int($checkId) || $checkId < 1)) {
            throw new ValidationException('Invalid review plan run', ['check_id' => 'must be the id of one of this plan\'s checks, or left out to run them all']);
        }
        $runs = (new ReviewPlanRunner($this->conn, $this->db, $this->installRoot))->runNow($this->userId, $id, $checkId, time());
        if ($runs === null) {
            throw new NotFoundException($checkId === null
                ? 'No review plan ' . $id . ' in this account'
                : 'No check ' . $checkId . ' in review plan ' . $id . ' of this account');
        }

        return ['data' => $runs];
    }

    /**
     * @param array<string, mixed> $queryParams
     * @return array<string, mixed>
     */
    public function runs(int $id, array $queryParams): array
    {
        self::refuseUnknownParams($queryParams, self::RUNS_PARAMS);
        $checkId = array_key_exists('check_id', $queryParams)
            ? QueryInt::required($queryParams, 'check_id', 1, PHP_INT_MAX, 'one of this plan\'s check ids')
            : null;
        $limit = QueryInt::param($queryParams, 'limit', 50, 1, 500, 'runs to answer, newest first');
        $this->found($id);

        return ['data' => $this->store->runs($this->userId, $id, $checkId, $limit)];
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{name: string, target_mode: string, target: float, monthly_budget: ?float, checks: list<array<string, mixed>>}
     */
    private function body(array $payload, bool $creating): array
    {
        $errors = PayloadKeys::listErrors($payload, 'checks', PlanBody::CHECK_KEYS, 'a review check');
        $errors += PlanBody::errors($payload, PlanCatalog::available($this->installRoot), $creating);
        PayloadKeys::refuse($errors);

        return PlanBody::read($payload);
    }

    /** @return array<string, mixed> */
    private function found(int $id): array
    {
        $plan = $this->store->find($this->userId, $id);
        if ($plan === null) {
            throw new NotFoundException('No review plan ' . $id . ' in this account');
        }

        return $plan;
    }

    /**
     * A stored plan with what each check reads and where it is done.
     *
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private function present(array $plan): array
    {
        foreach ($plan['checks'] as &$check) {
            $kind = PlanCatalog::KINDS[$check['check']] ?? null;
            $check['title'] = $kind['title'] ?? $check['check'];
            $check['kind'] = $kind['kind'] ?? null;
            $check['where'] = $kind === null ? null : PlanCatalog::where($check['check'], $this->installRoot);
            if ($check['kind'] === PlanCatalog::KIND_ROWS && $check['lookback_days'] === null) {
                $check['lookback_days_default'] = Cadence::defaultLookback($check['cadence'], $check['check']);
            }
        }
        unset($check);

        return $plan;
    }

    private function zone(): \DateTimeZone
    {
        return new \DateTimeZone(AccountZone::read($this->conn, $this->userId));
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $accepted
     */
    private static function refuseUnknownParams(array $params, array $accepted): void
    {
        $errors = [];
        foreach (array_keys($params) as $key) {
            if (!in_array($key, $accepted, true)) {
                $errors[(string) $key] = $accepted === []
                    ? 'is not a parameter here: this takes none'
                    : 'is not a parameter here. Accepted: ' . implode(', ', $accepted);
            }
        }
        if ($errors !== []) {
            throw new ValidationException('Unknown parameter', $errors);
        }
    }
}
