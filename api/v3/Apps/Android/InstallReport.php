<?php

declare(strict_types=1);

namespace Api\V3\Apps\Android;

use Api\V3\Apps\Android\Integrity\IntegrityState;
use Api\V3\Controllers\AppPostbacksController;
use Api\V3\Controllers\UsersController;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\MysqliStatements;
use Api\V3\Support\ResponseSanitizer;
use Prosper202\Attribution\CountedAmount;
use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\LedgerReportSql;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;

/**
 * The Android half of GET /apps/report (plan §5.6): what the installs the
 * SDK reported, and the goals they reached, add up to.
 *
 * Android numbers are read by install — a cohort: an install's goal
 * outcomes count in the group its install falls in (the day it was
 * received, its app, its campaign), however much later they were reached.
 * Nothing here is delayed, aggregated or privacy-thresholded the way
 * Apple's postbacks are.
 *
 * Trust, as everywhere an aggregate reads rows a public endpoint writes
 * (CLAUDE.md #16): the app token that lets an SDK report an install ships
 * inside the app, so anyone can post an "organic" install. The headline
 * figures therefore count trusted installs only — `installs` is the
 * trusted (attributed) ones, and `events`, `goals_reached` and `revenue`
 * are the goals those installs reached — and every other class stays
 * visible beside them: `organic`, `refuted_count`, `unvouched_count`,
 * `test_count`, `pending` (and `pending_failing`, the pending clicks whose
 * last settle failed), and the full `match_states` and
 * `integrity_states` breakdowns. An explicit `trusted=` filter recomputes
 * the headline figures — `installs` included — over exactly that class, as
 * the iOS report's `signature=` does (`meta.trusted: as-filtered`).
 *
 * `installs` has one definition in every grouping: the number of distinct
 * installs, of the class the figures count, in the row. For the install
 * groupings (day, registration, platform, campaign, match-state,
 * integrity-state) the rows partition the installs, so their `installs`
 * sum to the totals'; for `goal`, a row's installs are those of that
 * class that reached the goal, each counted once however often it reached
 * it, so no row exceeds the totals'. InstallReportIntegrationTest holds
 * all of it on one dataset under every trust filter.
 *
 * `revenue` is what the campaigns were credited: for each payable outcome,
 * the counted amount of its ledger row (revenue()), so a conversion an
 * operator deleted or a network reversed stops counting here as it does in
 * the click's payout and in MTA. A goal reached but not paid on the
 * install's campaign counts in `events` and `goals_reached` with no
 * revenue.
 *
 * It is in the account's `currency` alone. A row, a total or an event whose
 * outcomes were also credited in another has `other_currencies`, in the shape
 * of the other reports' (ReportsController): each currency its ledger rows
 * recorded, null for none recorded, with its conversions and its amount.
 *
 * Abuse marks (plan §7.1), beside the figures rather than subtracted from
 * them: `ctit_measured`, `ctit_short` and `ctit_long` count the installs
 * whose click-to-install time was measured and fell in either tail
 * (ClickToInstallTime), grouped by `ctit-flag` and filtered by `ctit_flag`;
 * `fast_goals` counts the outcomes among `goals_reached` that came
 * implausibly soon after their install (FastGoalPolicy), and `fast_goals=1`
 * narrows the report to installs with one. Under a registration's `hold`
 * policy those outcomes carry no revenue; under `count` they do.
 *
 * group_by `goal` is the funnel's reading: one row per goal with the
 * installs that reached it (distinct, per trust class), the outcomes and
 * the revenue, plus the goal's name, owner and `after` so a caller can
 * order the steps.
 *
 * @phpstan-type Figures array{grp: mixed, metrics: array<string, int>,
 *     match_states: array<string, int>, integrity_states: array<string, int>,
 *     goals: array<int, list<array<string, mixed>>>}
 * @phpstan-type Goal array{name: string, scope: string, scope_id: int, builtin: string|null,
 *     archived: bool, after: list<int>}
 */
final class InstallReport
{
    use MysqliStatements;

    /**
     * The grouping modes: the expression grouped on, the response field it
     * is returned under, and how it renders. `goal` is not here: it groups
     * outcomes, not installs, and has its own query (goalGroups()).
     */
    private const GROUP_MODES = [
        'day'             => ['expr' => 'FLOOR(i.received_at / 86400) * 86400', 'key' => 'date', 'kind' => 'day'],
        'registration'    => ['expr' => 'i.registration_id', 'key' => 'registration_id', 'kind' => 'int'],
        'platform'        => ['expr' => "'android'", 'key' => 'platform', 'kind' => 'string'],
        'campaign'        => ['expr' => 'c.aff_campaign_id', 'key' => 'aff_campaign_id', 'kind' => 'nullable-int'],
        'match-state'     => ['expr' => 'i.match_state', 'key' => 'match_state', 'kind' => 'string'],
        'integrity-state' => ['expr' => 'i.integrity_state', 'key' => 'integrity_state', 'kind' => 'string'],
        'ctit-flag'       => ['expr' => "COALESCE(i.ctit_flag, 'unmeasured')", 'key' => 'ctit_flag', 'kind' => 'string'],
    ];

    /** Every grouping this report answers, `goal` included. */
    public const GROUPINGS = ['day', 'registration', 'platform', 'campaign', 'match-state', 'integrity-state', 'ctit-flag', 'goal'];

    /** The Android-only filters, beside the shared time/registration ones. */
    public const FILTERS = ['match_state', 'integrity_state', 'trusted', 'test', 'aff_campaign_id', 'ctit_flag', 'fast_goals'];

    /** The one filter that reads the click (clickJoin()). */
    private const CAMPAIGN_FILTER = 'c.aff_campaign_id = ?';

    /** IDs and timestamps are unsigned. NULL is a real campaign group, distinct from the omitted groups. */
    private const OTHER_GROUP = -1;

    /** A live outcome of the install reached implausibly fast (FastGoalPolicy): the fast_goals filter's test. */
    private const FAST_OUTCOME_EXISTS = "EXISTS (SELECT 1 FROM 202_goal_outcomes fo WHERE fo.subject_type = 'install' AND fo.subject_id = i.install_row_id"
        . ' AND fo.user_id = i.user_id AND fo.superseded_at IS NULL AND fo.too_fast = 1)';

    /**
     * The install-level metrics, alias => aggregate. One list, read by the
     * grouped query, the totals and the row builder, so the three cannot
     * disagree about what a column means.
     */
    private const METRICS = [
        'received' => 'COUNT(*)',
        // Counted under the report's trust gate (metricList()): trusted by
        // default, the filtered class under trusted=.
        'installs' => 'SUM(CASE WHEN {gate} THEN 1 ELSE 0 END)',
        'organic' => "SUM(CASE WHEN i.match_state = 'organic' THEN 1 ELSE 0 END)",
        'pending' => "SUM(CASE WHEN i.match_state IN ('pending_click', 'pending_integrity') THEN 1 ELSE 0 END)",
        // Of those, the pending clicks whose last settle failed (PendingClickSettler);
        // each is retried, and the server log says why.
        'pending_failing' => "SUM(CASE WHEN i.match_state = 'pending_click' AND i.settle_failures > 0
            THEN 1 ELSE 0 END)",
        'trusted_count' => 'SUM(CASE WHEN i.trusted = 1 THEN 1 ELSE 0 END)',
        'refuted_count' => 'SUM(CASE WHEN i.trusted = 0 THEN 1 ELSE 0 END)',
        'unvouched_count' => 'SUM(CASE WHEN i.trusted IS NULL THEN 1 ELSE 0 END)',
        'test_count' => 'SUM(CASE WHEN i.is_test = 1 THEN 1 ELSE 0 END)',
        // Click-to-install time (ClickToInstallTime), over every install in
        // the row whatever its class, like the state breakdowns: a short
        // tail is click injection's mark, a long one click spamming's.
        'ctit_measured' => 'SUM(CASE WHEN i.ctit_flag IS NOT NULL THEN 1 ELSE 0 END)',
        'ctit_short' => "SUM(CASE WHEN i.ctit_flag = 'short' THEN 1 ELSE 0 END)",
        'ctit_long' => "SUM(CASE WHEN i.ctit_flag = 'long' THEN 1 ELSE 0 END)",
    ];

    /** An outcome's ledger row, which its revenue is read from (revenue()). */
    private const LEDGER_JOIN =
        'LEFT JOIN 202_conversion_logs lc ON lc.conv_id = o.conversion_id AND lc.user_id = o.user_id';

    /**
     * What a payable outcome contributes to `revenue`: its ledger row's
     * counted amount (CountedAmount — net of live reversals, 0 once the row
     * is deleted, superseded or reversed away, and 0 for an outcome with no
     * ledger row, which no campaign was credited for), never the outcome's
     * own value. The outcome itself stays live and still counts in `events`
     * and `goals_reached`: the funnel is what the installs did; revenue is
     * what the ledger kept, the same figure the click's payout and the MTA
     * credits carry.
     */
    private static function revenue(): string
    {
        return CountedAmount::sql('lc');
    }

    /**
     * The outcomes of each goal in each group ($expr), once for each currency
     * their ledger rows recorded (NULL for an outcome with no row, which has
     * no revenue): how many, how many too fast, the revenue, and how many of
     * them are a sale the ledger counts, refunded since or not. $where names
     * the click only with a $clickJoin.
     *
     * @param list<string> $where
     * @param list<mixed> $binds
     * @return list<array<string, mixed>> grp, goal_id, currency, outcomes, fast, conversions, revenue
     */
    private function outcomes(string $expr, array $where, array $binds, string $types, string $clickJoin): array
    {
        $joins = CountedAmount::reversalsJoin('lc');
        return $this->fetchAll(
            'SELECT ' . $expr . ' AS grp, o.goal_id, lc.currency, COUNT(*) AS outcomes, SUM(o.too_fast) AS fast,'
            . ' SUM(CASE WHEN o.payable = 1 AND ' . LedgerReportSql::countedPredicate('lc') . ' THEN 1 ELSE 0 END) AS conversions,'
            . ' COALESCE(SUM(CASE WHEN o.payable = 1 THEN ' . self::revenue() . ' END), 0) AS revenue'
            . ' FROM 202_goal_outcomes o'
            . ' JOIN 202_app_installs i ON i.install_row_id = o.subject_id AND i.user_id = o.user_id '
            . $clickJoin . ' ' . self::LEDGER_JOIN . ' ' . $joins
            . " WHERE o.user_id = ? AND o.subject_type = 'install' AND o.superseded_at IS NULL"
            . ' AND ' . implode(' AND ', $where)
            . ' GROUP BY grp, o.goal_id, lc.currency',
            'i' . $types,
            [$this->userId, ...$binds]
        );
    }

    /** The account's currency, which every row's revenue is in, and what the ledger stores for it. */
    private string $currency = '';

    /** @var list<string> */
    private array $own = [];

    public function __construct(private readonly \mysqli $db, private readonly int $userId)
    {
    }

    /**
     * @param array<string, mixed> $params group_by, limit, time_from, time_to, registration_id(s), and FILTERS
     * @return array{groups: list<array<string, mixed>>, totals: array<string, mixed>, truncated: bool, trusted: string}
     */
    public function report(array $params): array
    {
        $groupBy = (string)($params['group_by'] ?? 'day');
        if (!in_array($groupBy, self::GROUPINGS, true)) {
            throw new ValidationException('Invalid group_by', [
                'group_by' => 'Must be one of: ' . implode(', ', self::GROUPINGS),
            ]);
        }
        $limit = AppPostbacksController::boundedInt($params, 'limit', 100, 1, 500);
        [$where, $binds, $types, $gate, $explicitTrust] = $this->buildFilters($params);
        $stored = RowCurrency::ofAccount(new Connection($this->db), $this->userId);
        $this->currency = UsersController::normalizeCurrency($stored);
        // An account with no preferences row has its rows stored with no currency: those are its own.
        $this->own = [$this->currency, $stored];
        $clickJoin = '';
        if ($groupBy === 'campaign' || in_array(self::CAMPAIGN_FILTER, $where, true)) {
            // An install on a re-clicked click is one row, at the latest visit;
            // one with no click row keeps its NULLs (NOT EXISTS over a NULL id).
            $clickJoin = $this->clickJoin();
            $where[] = LatestVisit::isLatest('c');
        }
        // The goal rows count outcomes, not installs, so only their totals
        // are read here, as one group.
        $grouping = $groupBy === 'goal' ? 'platform' : $groupBy;
        $expr = $this->groupExpression($grouping, $where, $binds, $types, $clickJoin, $limit);
        [$figures, $names] = $this->figures($expr, $where, $binds, $types, $gate, $clickJoin);

        if ($groupBy === 'goal') {
            [$groups, $truncated] = $this->goalGroups($where, $binds, $types, $gate, $clickJoin, $limit);
        } else {
            [$groups, $truncated] = $this->installGroups($groupBy, $figures, $names, $limit);
        }

        return [
            'groups' => $groups,
            'totals' => $this->row([], $figures, $names),
            'truncated' => $truncated,
            'trusted' => $explicitTrust ? 'as-filtered' : 'trusted-only',
        ];
    }

    /**
     * Campaigns, registrations and days can outnumber the page many times
     * over. Pick the page before reading its state and goal breakdowns.
     * Both reads still include every install: combine the rest into one
     * group for the totals, without building every omitted group in PHP.
     *
     * @param list<string> $where
     * @param list<mixed> $binds
     */
    private function groupExpression(
        string $groupBy,
        array $where,
        array $binds,
        string $types,
        string $clickJoin,
        int $limit
    ): string {
        $expr = self::GROUP_MODES[$groupBy]['expr'];
        if (!in_array($groupBy, ['campaign', 'registration', 'day'], true)) {
            return $expr;
        }
        $order = $groupBy === 'day' ? 'grp DESC' : 'COUNT(*) DESC, grp';
        $keys = $this->fetchAll(
            "SELECT $expr AS grp FROM 202_app_installs i $clickJoin WHERE " . implode(' AND ', $where)
            . " GROUP BY grp ORDER BY $order LIMIT ?",
            $types . 'i',
            [...$binds, $limit + 1]
        );
        if (count($keys) <= $limit) {
            return $expr;
        }
        $ids = [];
        $keep = [];
        foreach (array_slice($keys, 0, $limit) as $key) {
            if ($key['grp'] === null) {
                $keep[] = "$expr IS NULL";
            } else {
                $ids[] = (int) $key['grp'];
            }
        }
        if ($ids !== []) {
            $keep[] = "$expr IN (" . implode(', ', $ids) . ')';
        }

        return 'CASE WHEN ' . implode(' OR ', $keep) . " THEN CAST($expr AS SIGNED) ELSE " . self::OTHER_GROUP . ' END';
    }

    /**
     * Every group's figures, by group key in the key's order, and the names
     * of the goals they reached: one read of the installs and one of their
     * outcomes. An install is in one group and an outcome is one install's,
     * so the groups' sum is the totals, whatever a limit leaves out.
     *
     * @param list<string> $where
     * @param list<mixed> $binds
     * @return array{0: array<array-key, Figures>, 1: array<int, Goal>}
     */
    private function figures(
        string $expr,
        array $where,
        array $binds,
        string $types,
        string $gate,
        string $clickJoin
    ): array {
        $whereSql = implode(' AND ', $where);
        $installs = $this->fetchAll(
            'SELECT ' . $expr . ' AS grp, i.match_state, i.integrity_state, ' . self::metricList($gate)
            . ' FROM 202_app_installs i ' . $clickJoin . ' WHERE ' . $whereSql
            . ' GROUP BY grp, i.match_state, i.integrity_state ORDER BY grp, i.match_state, i.integrity_state',
            $types,
            $binds
        );
        $figures = [];
        foreach ($installs as $row) {
            $key = self::keyOf($row['grp']);
            $figures[$key] ??= [
                'grp' => $row['grp'],
                'metrics' => self::metricsOf([]),
                'match_states' => [],
                'integrity_states' => [],
                'goals' => [],
            ];
            foreach (self::metricsOf($row) as $metric => $n) {
                $figures[$key]['metrics'][$metric] += $n;
            }
            foreach (['match_states' => 'match_state', 'integrity_states' => 'integrity_state'] as $field => $column) {
                $state = (string)$row[$column];
                $figures[$key][$field][$state] = ($figures[$key][$field][$state] ?? 0) + (int)$row['received'];
            }
        }

        $goalIds = [];
        foreach ($this->outcomes($expr, [$gate, ...$where], $binds, $types, $clickJoin) as $row) {
            $key = self::keyOf($row['grp']);
            if (!isset($figures[$key])) {
                continue; // an install received since the first read
            }
            $goalIds[] = (int)$row['goal_id'];
            $figures[$key]['goals'][(int)$row['goal_id']][] = $row;
        }

        return [$figures, $this->goalNames($goalIds)];
    }

    /**
     * The groups a report returns: the newest days, oldest first, for `day`
     * (as the iOS report does), the busiest first otherwise.
     *
     * @param array<array-key, Figures> $figures
     * @param array<int, Goal> $names
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function installGroups(string $groupBy, array $figures, array $names, int $limit): array
    {
        $mode = self::GROUP_MODES[$groupBy];
        $truncated = isset($figures[self::OTHER_GROUP]) || count($figures) > $limit;
        unset($figures[self::OTHER_GROUP]);
        if ($mode['kind'] === 'day') {
            $figures = array_slice($figures, -$limit);
        } else {
            // A stable sort: ties stay in the key's order.
            uasort($figures, static fn (array $a, array $b): int
                => $b['metrics']['received'] <=> $a['metrics']['received']);
            $figures = array_slice($figures, 0, $limit);
        }

        $out = [];
        foreach ($figures as $figure) {
            $out[] = $this->row([$mode['key'] => self::render($mode['kind'], $figure['grp'])], [$figure], $names);
        }
        if ($groupBy === 'registration') {
            $this->attachRegistrations($out);
        } elseif ($groupBy === 'campaign') {
            $this->attachCampaigns($out);
        }

        return [$out, $truncated];
    }

    /**
     * One response row: $head, then the sum of $figures. Its states and its
     * goals are in their own order, whichever group each came from.
     *
     * @param array<string, mixed> $head
     * @param array<array-key, Figures> $figures
     * @param array<int, Goal> $names
     * @return array<string, mixed>
     */
    private function row(array $head, array $figures, array $names): array
    {
        $metrics = self::metricsOf([]);
        $states = ['match_states' => [], 'integrity_states' => []];
        $goals = [];
        foreach ($figures as $figure) {
            foreach ($figure['metrics'] as $metric => $n) {
                $metrics[$metric] += $n;
            }
            foreach (array_keys($states) as $field) {
                foreach ($figure[$field] as $state => $n) {
                    $states[$field][$state] = ($states[$field][$state] ?? 0) + $n;
                }
            }
            foreach ($figure['goals'] as $goalId => $goal) {
                $goals[$goalId] = [...$goals[$goalId] ?? [], ...$goal];
            }
        }
        ksort($states['match_states']);
        ksort($states['integrity_states']);
        ksort($goals);

        $row = $head + ['platform' => 'android'] + $metrics + $states
            + ['goals_reached' => 0, 'fast_goals' => 0, 'revenue' => 0.0, 'events' => []];
        foreach ($goals as $goalId => $goal) {
            $name = $names[$goalId]['name'] ?? ('goal ' . $goalId);
            foreach ($goal as $outcomes) {
                $this->addOutcome($row, $name, $outcomes);
            }
        }

        return $this->finish($row);
    }

    /**
     * One row per goal the matching installs reached: the funnel's reading.
     *
     * @param list<string> $where
     * @param list<mixed> $binds
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function goalGroups(
        array $where,
        array $binds,
        string $types,
        string $gate,
        string $clickJoin,
        int $limit
    ): array {
        // The trust classes are counted per install (DISTINCT), so an
        // install that reached a repeating goal three times is one install
        // at that step; `goals_reached` counts the outcomes.
        $rows = $this->fetchAll(
            'SELECT o.goal_id,'
            . ' COUNT(DISTINCT CASE WHEN ' . $gate . ' THEN o.subject_id END) AS installs,'
            . ' COUNT(DISTINCT CASE WHEN i.trusted = 1 THEN o.subject_id END) AS trusted_count,'
            . ' COUNT(DISTINCT CASE WHEN i.trusted = 0 THEN o.subject_id END) AS refuted_count,'
            . ' COUNT(DISTINCT CASE WHEN i.trusted IS NULL THEN o.subject_id END) AS unvouched_count,'
            . ' COUNT(DISTINCT CASE WHEN i.is_test = 1 THEN o.subject_id END) AS test_count'
            . ' FROM 202_goal_outcomes o'
            . ' JOIN 202_app_installs i ON i.install_row_id = o.subject_id AND i.user_id = o.user_id '
            . $clickJoin
            . " WHERE o.user_id = ? AND o.subject_type = 'install' AND o.superseded_at IS NULL"
            . ' AND ' . implode(' AND ', $where)
            . ' GROUP BY o.goal_id ORDER BY installs DESC, o.goal_id LIMIT ?',
            'i' . $types . 'i',
            [$this->userId, ...$binds, $limit + 1]
        );
        $truncated = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $ids = array_map(static fn (array $r): int => (int)$r['goal_id'], $rows);
        $names = $this->goalNames($ids);
        $reached = [];
        if ($ids !== []) {
            $in = 'o.goal_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')';
            foreach ($this->outcomes('o.goal_id', [$gate, ...$where, $in], [...$binds, ...$ids], $types . str_repeat('i', count($ids)), $clickJoin) as $row) {
                $reached[(int)$row['goal_id']][] = $row;
            }
        }

        $out = [];
        foreach ($rows as $row) {
            $goalId = (int)$row['goal_id'];
            $meta = $names[$goalId] ?? null;
            $name = $meta['name'] ?? ('goal ' . $goalId);
            $group = [
                'goal_id' => $goalId,
                'goal_name' => $name,
                'goal_scope' => $meta['scope'] ?? null,
                'goal_scope_id' => $meta['scope_id'] ?? null,
                'builtin' => $meta['builtin'] ?? null,
                'after' => $meta['after'] ?? [],
                'archived' => $meta['archived'] ?? false,
                'platform' => 'android',
                'installs' => (int)$row['installs'],
                'trusted_count' => (int)$row['trusted_count'],
                'refuted_count' => (int)$row['refuted_count'],
                'unvouched_count' => (int)$row['unvouched_count'],
                'test_count' => (int)$row['test_count'],
                'goals_reached' => 0,
                'fast_goals' => 0,
                'revenue' => 0.0,
                'events' => [],
            ];
            foreach ($reached[$goalId] ?? [['outcomes' => 0, 'fast' => 0, 'revenue' => '0']] as $of) {
                $this->addOutcome($group, $name, $of);
            }
            $out[] = $this->finish($group);
        }

        return [$out, $truncated];
    }

    /**
     * The filters, strictly: a value the report cannot use is a 422 naming
     * it, never a filter quietly dropped (error pattern #4). Returns the
     * WHERE parts over `i` (and `c`, for CAMPAIGN_FILTER), their binds, and
     * the trust gate the goal figures are counted under.
     *
     * @param array<string, mixed> $params
     * @return array{0: list<string>, 1: list<mixed>, 2: string, 3: string, 4: bool}
     */
    private function buildFilters(array $params): array
    {
        $where = ['i.user_id = ?'];
        $binds = [$this->userId];
        $types = 'i';

        foreach (['time_from' => 'i.received_at >= ?', 'time_to' => 'i.received_at <= ?'] as $param => $condition) {
            if (isset($params[$param]) && $params[$param] !== '') {
                $where[] = $condition;
                $binds[] = AppPostbacksController::strictInt($params[$param], $param, 'Invalid time filter', 'Must be a unix timestamp');
                $types .= 'i';
            }
        }
        foreach (['registration_id' => 'i.registration_id = ?', 'aff_campaign_id' => self::CAMPAIGN_FILTER] as $param => $condition) {
            if (isset($params[$param]) && $params[$param] !== '') {
                $where[] = $condition;
                $binds[] = AppPostbacksController::strictInt($params[$param], $param, 'Invalid filter value', 'Must be an integer');
                $types .= 'i';
            }
        }
        if (isset($params['registration_ids']) && $params['registration_ids'] !== '' && $params['registration_ids'] !== []) {
            $raw = $params['registration_ids'];
            if (!is_array($raw)) {
                if (!is_scalar($raw)) {
                    throw new ValidationException('Invalid filter value', ['registration_ids' => 'Must be a list of registration ids, or a comma-separated string of them']);
                }
                $raw = explode(',', (string)$raw);
            }
            $ids = [];
            foreach ($raw as $element) {
                if (!is_scalar($element)) {
                    throw new ValidationException('Invalid filter value', ['registration_ids' => 'Each registration id must be an integer']);
                }
                $ids[] = AppPostbacksController::strictInt(is_string($element) ? trim($element) : $element, 'registration_ids', 'Invalid filter value', 'Each registration id must be an integer');
            }
            if (count($ids) > 500) {
                throw new ValidationException('Invalid filter value', ['registration_ids' => 'At most 500 registration ids']);
            }
            $ids = array_values(array_unique($ids));
            $where[] = 'i.registration_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')';
            foreach ($ids as $id) {
                $binds[] = $id;
                $types .= 'i';
            }
        }
        foreach (['match_state' => [MatchState::values(), 'i.match_state = ?'], 'integrity_state' => [IntegrityState::values(), 'i.integrity_state = ?']] as $param => [$allowed, $condition]) {
            if (isset($params[$param]) && $params[$param] !== '') {
                $value = strtolower(trim((string)$params[$param]));
                if (!in_array($value, $allowed, true)) {
                    throw new ValidationException('Invalid filter value', [$param => 'Must be one of: ' . implode(', ', $allowed)]);
                }
                $where[] = $condition;
                $binds[] = $value;
                $types .= 's';
            }
        }
        if (isset($params['ctit_flag']) && $params['ctit_flag'] !== '') {
            $flag = strtolower(trim((string)$params['ctit_flag']));
            if (!in_array($flag, ClickToInstallTime::filterValues(), true)) {
                throw new ValidationException('Invalid filter value', ['ctit_flag' => 'Must be one of: ' . implode(', ', ClickToInstallTime::filterValues())]);
            }
            if ($flag === ClickToInstallTime::UNMEASURED) {
                $where[] = 'i.ctit_flag IS NULL';
            } else {
                $where[] = 'i.ctit_flag = ?';
                $binds[] = $flag;
                $types .= 's';
            }
        }
        if (isset($params['fast_goals']) && $params['fast_goals'] !== '') {
            $fast = (string)$params['fast_goals'];
            if ($fast !== '0' && $fast !== '1') {
                throw new ValidationException('Invalid filter value', ['fast_goals' => 'Must be 1 (installs with a goal reached implausibly fast) or 0 (installs without one)']);
            }
            $where[] = ($fast === '1' ? '' : 'NOT ') . self::FAST_OUTCOME_EXISTS;
        }
        if (isset($params['test']) && $params['test'] !== '') {
            $test = (string)$params['test'];
            if ($test !== '0' && $test !== '1') {
                throw new ValidationException('Invalid filter value', ['test' => 'Must be 1 (test installs only) or 0 (real ones only)']);
            }
            $where[] = 'i.is_test = ?';
            $binds[] = (int)$test;
            $types .= 'i';
        }

        // The trust class the goal figures count. Default: trusted installs
        // only. An explicit filter narrows the installs to one class AND
        // counts that class's goals, so what the figures describe is what
        // the filter selected — said in meta.trusted.
        $gate = 'i.trusted = 1';
        $explicit = false;
        if (isset($params['trusted']) && $params['trusted'] !== '') {
            $class = match (strtolower(trim((string)$params['trusted']))) {
                '1', 'trusted' => 'i.trusted = 1',
                '0', 'refuted' => 'i.trusted = 0',
                'unvouched' => 'i.trusted IS NULL',
                default => throw new ValidationException('Invalid filter value', ['trusted' => 'Must be trusted (1), refuted (0) or unvouched']),
            };
            $where[] = $class;
            $gate = $class;
            $explicit = true;
        }

        return [$where, $binds, $types, $gate, $explicit];
    }

    /**
     * The install's click, for the statements that group or filter by its
     * campaign and for no other: 202_clicks is partitioned by week, so the
     * join asks each partition for each install. The owner's own clicks only.
     *
     * The account has no click outside the range, which lets the server
     * leave out the partitions before its first click and after now (three
     * years of empty ones on a new install). The hour is for clicks made
     * while the report runs.
     */
    private function clickJoin(): string
    {
        $span = $this->fetchAll(
            'SELECT MIN(click_time) AS first_click, MAX(click_time) AS last_click FROM 202_clicks WHERE user_id = ?',
            'i',
            [$this->userId]
        )[0];
        $from = (int)$span['first_click'];
        $to = max((int)$span['last_click'], time()) + 3600;

        return 'LEFT JOIN 202_clicks c ON c.click_id = i.click_id AND c.user_id = i.user_id'
            . " AND c.click_time >= $from AND c.click_time <= $to";
    }

    private static function metricList(string $gate): string
    {
        $parts = [];
        foreach (self::METRICS as $alias => $expression) {
            $parts[] = str_replace('{gate}', $gate, $expression) . ' AS ' . $alias;
        }
        return implode(', ', $parts);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, int>
     */
    private static function metricsOf(array $row): array
    {
        $out = [];
        foreach (array_keys(self::METRICS) as $key) {
            $out[$key] = (int)($row[$key] ?? 0);
        }
        return $out;
    }

    /** A group key as a string; a NULL group (no campaign) is ''. */
    private static function keyOf(mixed $value): string
    {
        return $value === null ? '' : (string)$value;
    }

    private static function render(string $kind, mixed $value): mixed
    {
        return match ($kind) {
            'day' => gmdate('Y-m-d', (int)$value),
            'int' => (int)$value,
            'nullable-int' => $value === null ? null : (int)$value,
            'string' => (string)$value,
        };
    }

    /**
     * Fold one goal's outcomes in one currency (outcomes()) into a group.
     * Revenue is kept in integer units while folding (Amount's 5 decimal
     * places), so a sum over many goals does not drift in floating point,
     * and by currency, so none is added to another.
     *
     * @param array<string, mixed> $group
     * @param array<string, mixed> $row
     */
    private function addOutcome(array &$group, string $name, array $row): void
    {
        $outcomes = (int)$row['outcomes'];
        $group['goals_reached'] += $outcomes;
        $group['fast_goals'] += (int)$row['fast'];
        $group['events'][$name] ??= ['count' => 0];
        $group['events'][$name]['count'] += $outcomes;

        $units = Amount::toUnits((string)$row['revenue']);
        $conversions = (int)($row['conversions'] ?? 0);
        if ($units === 0 && $conversions === 0) {
            return;
        }
        $code = RowCurrency::read($row['currency'] ?? null);
        $code = in_array($code, $this->own, true) ? $this->currency : $code;
        self::earn($group, $code, $units, $conversions);
        self::earn($group['events'][$name], $code, $units, $conversions);
    }

    /** @param array<string, mixed> $of a group or one of its events */
    private static function earn(array &$of, string $code, int $units, int $conversions): void
    {
        $sum = $of['_earned'][$code] ?? ['units' => 0, 'conversions' => 0];
        $of['_earned'][$code] = ['units' => $sum['units'] + $units, 'conversions' => $sum['conversions'] + $conversions];
    }

    /**
     * What was folded in, by currency: the account's as `revenue`, the others
     * as `other_currencies` when there are any, the unrecorded last.
     *
     * @param array<string, array{units: int, conversions: int}> $earned
     * @return array{revenue: float, other_currencies?: list<array{currency: ?string, conversions: int, amount: float}>}
     */
    private function money(array $earned): array
    {
        $revenue = (float)Amount::fromUnits($earned[$this->currency]['units'] ?? 0);
        unset($earned[$this->currency]);
        uksort($earned, static fn (string $a, string $b): int => [$a === '', $a] <=> [$b === '', $b]);
        $others = [];
        foreach ($earned as $code => $sum) {
            $others[] = ['currency' => RowCurrency::forAnswer($code), 'conversions' => $sum['conversions'], 'amount' => (float)Amount::fromUnits($sum['units'])];
        }

        return ['revenue' => $revenue] + ($others === [] ? [] : ['other_currencies' => $others]);
    }

    /**
     * @param array<string, mixed> $group
     * @return array<string, mixed>
     */
    private function finish(array $group): array
    {
        $group = array_replace($group, $this->money($group['_earned'] ?? []), ['currency' => $this->currency]);
        unset($group['_earned']);
        $events = [];
        foreach ($group['events'] as $name => $event) {
            $events[(string)$name] = ['count' => (int)$event['count']] + $this->money($event['_earned'] ?? []);
        }
        // Objects, not lists: a numeric goal name or state would otherwise
        // encode as a JSON array and lose its key (the iOS report does the
        // same for its events).
        $group['events'] = (object)$events;
        foreach (['match_states', 'integrity_states'] as $field) {
            if (array_key_exists($field, $group)) {
                $group[$field] = (object)$group[$field];
            }
        }

        return $group;
    }

    /**
     * Each goal's name, owner, builtin marker, archived flag and `after`, by
     * current version. A goal an outcome names but that cannot be read is
     * left out, and its outcomes are labelled by id.
     *
     * @param list<int> $goalIds
     * @return array<int, Goal>
     */
    private function goalNames(array $goalIds): array
    {
        $goalIds = array_values(array_unique($goalIds));
        if ($goalIds === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($goalIds), '?'));
        $rows = $this->fetchAll(
            "SELECT g.goal_id, g.name, g.scope, g.scope_id, g.builtin, g.archived_at, v.definition
             FROM 202_goals g
             LEFT JOIN 202_goal_versions v ON v.goal_id = g.goal_id AND v.version = g.current_version
             WHERE g.user_id = ? AND g.goal_id IN ($marks)",
            'i' . str_repeat('i', count($goalIds)),
            [$this->userId, ...$goalIds]
        );
        $out = [];
        foreach ($rows as $row) {
            $after = [];
            if (is_string($row['definition'])) {
                $decoded = json_decode($row['definition'], true);
                if (is_array($decoded) && is_array($decoded['after'] ?? null)) {
                    foreach ($decoded['after'] as $id) {
                        if (is_int($id)) {
                            $after[] = $id;
                        }
                    }
                }
            }
            $out[(int)$row['goal_id']] = [
                'name' => ResponseSanitizer::cleanVisitorString((string)$row['name']),
                'scope' => (string)$row['scope'],
                'scope_id' => (int)$row['scope_id'],
                'builtin' => $row['builtin'] === null ? null : (string)$row['builtin'],
                'archived' => $row['archived_at'] !== null,
                'after' => $after,
            ];
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $groups */
    private function attachRegistrations(array &$groups): void
    {
        if ($groups === []) {
            return;
        }
        $ids = array_column($groups, 'registration_id');
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $rows = $this->fetchAll(
            "SELECT registration_id, app_name, app_key FROM 202_app_registrations
             WHERE user_id = ? AND registration_id IN ($marks)",
            'i' . str_repeat('i', count($ids)),
            [$this->userId, ...$ids]
        );
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int)$row['registration_id']] = $row;
        }
        foreach ($groups as &$group) {
            $registration = $byId[(int)$group['registration_id']] ?? null;
            $group['app_name'] = $registration === null ? null : ResponseSanitizer::cleanVisitorString((string)$registration['app_name']);
            $group['app_key'] = $registration === null ? null : (string)$registration['app_key'];
        }
        unset($group);
    }

    /** @param list<array<string, mixed>> $groups */
    private function attachCampaigns(array &$groups): void
    {
        $ids = array_values(array_filter(array_map(static fn (array $g): int => (int)($g['aff_campaign_id'] ?? 0), $groups)));
        $names = [];
        if ($ids !== []) {
            $marks = implode(', ', array_fill(0, count($ids), '?'));
            foreach ($this->fetchAll(
                "SELECT aff_campaign_id, aff_campaign_name FROM 202_aff_campaigns WHERE user_id = ? AND aff_campaign_id IN ($marks)",
                'i' . str_repeat('i', count($ids)),
                [$this->userId, ...$ids]
            ) as $row) {
                $names[(int)$row['aff_campaign_id']] = ResponseSanitizer::cleanVisitorString((string)$row['aff_campaign_name']);
            }
        }
        foreach ($groups as &$group) {
            $id = $group['aff_campaign_id'] ?? null;
            $group['aff_campaign_name'] = $id === null ? null : ($names[(int)$id] ?? null);
        }
        unset($group);
    }

    /**
     * @param list<mixed> $binds
     * @return list<array<string, mixed>>
     */
    private function fetchAll(string $sql, string $types, array $binds): array
    {
        $stmt = $this->prepare($sql);
        if ($types !== '') {
            $this->bind($stmt, $types, ...$binds);
        }
        $this->execute($stmt, 'Install report query failed');
        $result = $this->result($stmt);
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();

        return $rows;
    }
}
