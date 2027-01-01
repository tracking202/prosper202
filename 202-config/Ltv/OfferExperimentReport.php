<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Database\Connection;
use Prosper202\Goals\GoalDefinition;
use Prosper202\Goals\GoalEngine;
use Prosper202\Goals\GoalEngineException;
use Prosper202\Goals\GoalEvent;
use Prosper202\Goals\MysqlGoalRepository;
use Prosper202\Goals\TrafficSourceNotifier;
use Prosper202\Identity\ConsentRefusal;

/** Recompute from authoritative outcomes and money. Re-evaluation and refunds never emit a second delivery. */
final class OfferExperimentReport
{
    public function __construct(private Connection $conn, private int $user)
    {
    }

    private function rows(string $sql, string $types, array $args): array
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, 'i' . $types, [$this->user, ...$args]);
        return $this->conn->fetchAll($stmt);
    }

    private static function roles(array $plan): array
    {
        $roles = [];
        foreach ($plan['goals'] as $mapping) {
            $roles[$mapping['id'] . '/' . $mapping['version']][] = $mapping['role'];
        }
        return $roles;
    }

    private function outcomes(int $customer, int $campaign, int $start, int $end, ?int $click): array
    {
        $filters = ['subject_type' => 'click', 'offer_window' => [
            'customer' => $customer, 'campaign' => $campaign, 'start' => $start, 'end' => $end,
        ]];
        if ($click !== null) {
            $filters['subject_id'] = $click;
        }

        return (new MysqlGoalRepository($this->conn))->liveOutcomes($this->user, $filters, PHP_INT_MAX);
    }

    /** Exclusions win. Every mapped prerequisite must hold before assignment. */
    public function signals(array $plan, int $customer, int $at, bool $beforeAssignment = false): array
    {
        $roles = self::roles($plan);
        $needed = array_filter($roles, static fn ($list) => in_array('qualification', $list, true));
        $hits = [];
        $through = $beforeAssignment ? $at - 1 : $at;
        foreach ($this->outcomes($customer, $plan['campaign'], $at - $plan['observation_days'] * 86400, $through, null) as $row) {
            $key = $row['goal_id'] . '/' . $row['goal_version'];
            foreach ($roles[$key] ?? [] as $role) {
                if (in_array($role, ['qualification', 'interest', 'exclusion'], true)) {
                    $hits[$role][$key] = (int) $row['outcome_id'];
                    unset($needed[$key]);
                }
            }
        }
        $reason = isset($hits['exclusion']) ? 'Exclusion goal reached.' : ($needed ? 'Qualification incomplete.' : null);
        return ['eligible' => $reason === null, 'reason' => $reason, 'signals' => $hits];
    }

    /** Several payable goals may represent one order. Require a matching product campaign,
     * customer, click, payment time and currency. A reused reference is not a tie-breaker. */
    private function order(array $plan, array $d, string $tx, array $evidence, int $deadline): ?array
    {
        $sales = $this->rows("SELECT r.customer_id, r.amount, r.occurred_at, r.currency, r.conv_id,
                r.source AS payment_source, r.idempotency_key, cl.click_id, cl.campaign_id, cl.source, cl.deleted, cl.payable, cl.consent_withheld,
                cl.superseded_by, cl.superseded_reason, cl.reverses_conv_id
            FROM 202_revenue_events r LEFT JOIN 202_conversion_logs cl ON cl.user_id = r.user_id AND cl.conv_id = r.conv_id
            WHERE r.user_id = ? AND r.transaction_id = BINARY ? AND r.amount >= 0
                AND r.event_type IN ('purchase','one_time','renewal')", 's', [$tx]);
        $gross = $currency = null;
        $saleTimes = $unassignedPayments = [];
        $providers = $differentPayout = [];
        foreach ($sales as $sale) {
            if ((int) $sale['customer_id'] !== (int) $d['customer_id']) {
                return null;
            }
            if ($sale['conv_id'] === null) {
                // A second channel cannot establish campaign attribution,
                // but may make a debit linked by order ID ambiguous.
                // The ledger reposts a revived sale without a conv_id. Only
                // discount that posting if its original is confirmed below.
                $original = $sale['payment_source'] === 'conversion'
                    && preg_match('/^reinstate:conv:([1-9][0-9]*):[1-9][0-9]*$/D', (string) $sale['idempotency_key'], $match)
                    ? (int) $match[1] : 0;
                $unassignedPayments[$sale['currency']][$original] = true;
                continue;
            }
            if ($sale['deleted'] || $sale['superseded_by'] || $sale['superseded_reason'] || !$sale['payable']) {
                continue;
            }
            if ((int) $sale['click_id'] !== (int) $d['click_id'] || (int) $sale['campaign_id'] !== $plan['campaign']
                || $sale['consent_withheld'] || $sale['reverses_conv_id'] || $sale['occurred_at'] < $d['shown_at']
                || $sale['occurred_at'] > $deadline || ($currency !== null && $currency !== $sale['currency'])) {
                return null;
            }
            $id = (int) $sale['conv_id'];
            $source = ConversionSource::tryFrom((string) $sale['source']);
            if ($source?->isPaymentProvider()) {
                $providers[$sale['source']] = true;
                $units = Amount::toUnits($sale['amount']);
            } elseif ($source === ConversionSource::GOAL && isset($evidence[$id])) {
                $units = $evidence[$id];
                if ($units !== Amount::toUnits($sale['amount'])) {
                    $differentPayout[$id] = true;
                }
            } else {
                continue;
            }
            if (count($providers) > 1 || ($gross !== null && $gross !== $units)) {
                return null;
            }
            $gross = $units;
            $currency = $sale['currency'];
            $saleTimes[$id] = (int) $sale['occurred_at'];
        }
        if (!$saleTimes || !$gross || !$currency) {
            return null;
        }
        $competing = array_diff_key($unassignedPayments[$currency] ?? [], $saleTimes);
        $ids = array_keys($saleTimes);
        $firstSale = min($saleTimes);
        // Native reversals belong to their confirmed sale, even if the refund names another contact.
        $adjustments = $this->rows("SELECT r.event_id, r.transaction_id, r.amount, r.occurred_at, r.currency,
                cl.reverses_conv_id, r.external_ref, cl.deleted, cl.superseded_by, cl.superseded_reason,
                cl.click_id, cl.consent_withheld
            FROM 202_revenue_events r LEFT JOIN 202_conversion_logs cl ON cl.user_id = r.user_id AND cl.conv_id = r.conv_id
            WHERE r.user_id = ? AND r.amount <= 0 AND r.occurred_at <= ?
              AND ((r.amount < 0 AND r.customer_id = ? AND r.external_ref = BINARY ?
                    AND (r.event_type IN ('refund','chargeback')
                      OR (r.event_type = 'adjustment' AND r.source IN ('api','import') AND r.conv_id IS NULL)))
                OR (r.event_type = 'adjustment' AND cl.reverses_conv_id IN (" . implode(',', $ids) . ')))
            ORDER BY r.event_id', 'iis', [time(), $d['customer_id'], $tx]);
        $net = $observed = $gross;
        $refunds = [];
        foreach ($adjustments as $row) {
            if ($row['deleted'] || $row['superseded_by'] || $row['superseded_reason'] || $row['consent_withheld']) {
                continue;
            }
            if (!$row['reverses_conv_id'] && $competing !== []) {
                return null;
            }
            // A native reversal is denominated in the conversion payout.
            // It cannot establish the refund of a different purchase amount.
            if (isset($differentPayout[(int) $row['reverses_conv_id']])) {
                return null;
            }
            $purchasedAt = $saleTimes[(int) $row['reverses_conv_id']] ?? $firstSale;
            if ($row['currency'] !== $currency || $row['occurred_at'] < $purchasedAt
                || ($row['click_id'] && (int) $row['click_id'] !== (int) $d['click_id'])) {
                return null;
            }
            // A zero string is a real refund reference. Only absent or
            // sale-level references need a per-event fallback.
            $identity = $row['transaction_id'] ?? '';
            $key = $identity === '' || $identity === $tx ? 'event:' . $row['event_id'] : 'refund:' . $identity;
            $units = Amount::toUnits($row['amount']);
            $late = $row['occurred_at'] > $d['shown_at'] + $plan['observation_days'] * 86400;
            if (isset($refunds[$key])) {
                // Disagreeing observations cannot be settled by delivery order.
                if ($refunds[$key]['amount'] !== Amount::fromUnits($units) || $refunds[$key]['late'] !== $late) {
                    return null;
                }
                continue;
            }
            $refunds[$key] = ['event_id' => (int) $row['event_id'], 'amount' => Amount::fromUnits($units), 'late' => $late];
            $net += $units;
            $observed += $late ? 0 : $units;
            if ($net < 0) {
                return null;
            }
        }
        return ['transaction_id' => $tx, 'conversion_ids' => $ids, 'currency' => $currency,
            'gross' => Amount::fromUnits($gross), 'net' => Amount::fromUnits($net),
            'observation_net' => Amount::fromUnits($observed), 'refunds' => array_values($refunds)];
    }

    private const array UNCOVERED = [0, 0, null, [], []];

    /**
     * Intersect the campaign membership and version windows of every pinned conversion goal.
     * A removed attachment leaves no history to justify an earlier start.
     *
     * @return array{int, ?int, ?int, list<string>, array<int, int>} start, exclusive end, shortest click
     *   window in seconds, trigger names and pinned conversion and prerequisite versions
     */
    private function conversionCoverage(array $plan): array
    {
        $versions = [];
        foreach ($plan['goals'] as $mapping) {
            if ($mapping['role'] === 'conversion') {
                $versions[(int) $mapping['id']] = (int) $mapping['version'];
            }
        }
        if ($versions === []) {
            return self::UNCOVERED;
        }
        $reviewed = array_column($plan['goals'], 'version', 'id')
            + array_column($plan['prerequisites'] ?? [], 'version', 'id');
        $repo = new MysqlGoalRepository($this->conn);
        $set = $repo->campaignSet($this->user, (int) $plan['campaign']);
        $starts = $ends = [];
        foreach ($versions as $id => $_) {
            if (!isset($set[$id])) {
                return self::UNCOVERED;
            }
            [$starts[$id], $ends[$id]] = $set[$id];
        }

        // The engine loads prerequisites even when the plan does not
        // name them. Follow only edges in the published definitions.
        $specs = array_column($repo->specsWithPrerequisites($this->user, $starts, $ends), null, 'goalId');
        $start = 0;
        $end = $clickWindow = null;
        $triggers = [];
        $pending = array_keys($versions);
        $pinned = [];
        while ($pending !== []) {
            $id = array_pop($pending);
            if (isset($pinned[$id])) {
                continue;
            }
            $spec = $specs[$id] ?? null;
            if ($spec === null) {
                return self::UNCOVERED;
            }
            $start = max($start, $spec->startsAt);
            if ($spec->endsAt !== null) {
                $end = min($end ?? PHP_INT_MAX, $spec->endsAt);
            }
            // Receipt timestamps cannot distinguish an edit in the
            // publication second. Only the approved version is evidence.
            $selected = null;
            if (!isset($reviewed[$id])) {
                return self::UNCOVERED;
            }
            foreach ($spec->versions as $v) {
                if ($v['version'] === $reviewed[$id]) {
                    $selected = $v;
                } elseif ($v['version'] > $reviewed[$id]) {
                    // A replacement trigger can unlock an earlier purchase
                    // on replay even if the purchase rule itself never changed.
                    try {
                        $replacement = GoalDefinition::parse($v['definition'], $id);
                    } catch (\Prosper202\Goals\InvalidGoalDefinition) {
                        return self::UNCOVERED;
                    }
                    if ($replacement->triggerEvent !== null) {
                        $triggers[] = $replacement->triggerEvent;
                    }
                    $end = min($end ?? PHP_INT_MAX, $v['effective_at']);
                }
            }
            if ($selected === null) {
                return self::UNCOVERED;
            }
            $pinned[$id] = $selected['version'];
            if (!isset($versions[$id])) {
                $start = max($start, $selected['effective_at']);
            }
            try {
                $definition = GoalDefinition::parse($selected['definition'], $id);
            } catch (\Prosper202\Goals\InvalidGoalDefinition) {
                return self::UNCOVERED;
            }
            if ($definition->triggerEvent !== null) {
                $triggers[] = $definition->triggerEvent;
            }
            array_push($pending, ...$definition->after);
            if ($definition->withinDays !== null) {
                if ($definition->withinFrom !== 'click') {
                    // A web visit has no install timestamp.
                    return self::UNCOVERED;
                }
                $clickWindow = min($clickWindow ?? PHP_INT_MAX, $definition->withinDays * 86400);
            }
        }

        return [$start, $end, $clickWindow, array_values(array_unique($triggers)), $pinned];
    }

    /**
     * Versions follow receipt time. The evaluator replays the whole click,
     * including prerequisite and threshold events before assignment. A
     * relevant event received under a new rule may leave no outcome.
     *
     * @param list<string> $triggers
     */
    private function crossedRuleChange(int $click, int $deadline, int $change, array $triggers): bool
    {
        if ($triggers === []) {
            return false;
        }
        $marks = implode(',', array_fill(0, count($triggers), '?'));
        return $this->rows("SELECT 1 FROM 202_goal_events
            WHERE user_id = ? AND subject_type = 'click' AND subject_id = ? AND received_at >= ?
            AND occurred_at <= ? AND name IN ($marks) LIMIT 1",
            'iii' . str_repeat('s', count($triggers)), [$click, $change, $deadline, ...$triggers]) !== [];
    }

    private function trace(array $plan, array $d, int $coverageStart, ?int $coverageEnd): array
    {
        $roles = self::roles($plan);
        $shown = (int) $d['shown_at'];
        $until = $shown + $plan['observation_days'] * 86400;
        $deadline = min(time(), $shown + $plan['attribution_hours'] * 3600);
        $outcomes = $transactions = $orders = $unmatched = [];
        $incomplete = $shown < $coverageStart || ($coverageEnd !== null && $coverageEnd <= $deadline);
        $conversionGoals = [];
        foreach ($plan['goals'] as $mapping) {
            if ($mapping['role'] === 'conversion') {
                $conversionGoals[$mapping['id']] = $mapping['version'];
            }
        }
        $events = $this->outcomes((int) $d['customer_id'], $plan['campaign'], $shown, min($until, time()), (int) $d['click_id']);
        foreach ($events as $e) {
            $key = $e['goal_id'] . '/' . $e['goal_version'];
            // A late receipt can have a newer version even when the
            // purchase itself fell within the attribution window.
            $pin = $conversionGoals[$e['goal_id']] ?? null;
            if ($pin !== null && (int) $e['goal_version'] !== $pin && $e['reached_at'] <= $deadline) {
                $incomplete = true;
            }
            if (!isset($roles[$key])) {
                continue;
            }
            $outcomes[] = ['id' => (int) $e['outcome_id'], 'goal' => $key, 'roles' => $roles[$key]];
            if (!in_array('conversion', $roles[$key], true) || $e['reached_at'] > $deadline) {
                continue;
            }
            $tx = $e['transaction_id'] ?? '';
            if ($tx === '') {
                $unmatched[] = ['outcome' => (int) $e['outcome_id'], 'reason' => 'No transaction reference'];
                continue;
            }
            $transactions[$tx] ??= [];
            $props = json_decode($e['properties'], true);
            if (($props[GoalEvent::API_MARKER] ?? false) === true && $e['revenue_trusted']
                && in_array(strtolower($e['name']), ['purchase', 'order_paid'], true)
                && $e['conversion_id'] && $e['revenue'] !== null) {
                // GoalEngine stores JSON numbers, including small amounts in exponent notation.
                $revenue = json_decode((string) $e['revenue'], true);
                if (!GoalDefinition::isNumber($revenue) || abs((float) $revenue) > GoalEvent::MAX_REVENUE) {
                    throw new \UnexpectedValueException('Unreadable purchase revenue for outcome ' . $e['outcome_id']);
                }
                $units = Amount::toUnits($revenue);
                if ($units > 0) {
                    $transactions[$tx][(int) $e['conversion_id']] = $units;
                }
            }
        }
        if ($incomplete) {
            $unmatched[] = ['reason' => 'The pinned conversion goals did not cover the full attribution window.'];
        }
        foreach ($transactions as $tx => $evidence) {
            $order = $this->order($plan, $d, (string) $tx, $evidence, $deadline);
            if ($order === null) {
                $unmatched[] = ['transaction_id' => (string) $tx, 'reason' => 'No unique confirmed payment for this exposure'];
                continue;
            }
            $orders[] = $order;
        }
        return ['decision' => $d['decision'], 'variant' => $d['variant'], 'rendered' => (bool) $d['rendered'],
            'shown_at' => $shown, 'mature' => $until <= time(), 'outcomes' => $outcomes,
            'orders' => $orders, 'unattributed' => $unmatched];
    }

    /** Totals are additive by page. Never rank a partial, mixed-currency or immature cohort. */
    public function page(array $test, ?string $decision, int $after, int $limit): array
    {
        $plan = $test['snapshot'];
        $filter = $decision !== null ? ' AND d.decision = ?' : '';
        $consent = ConsentRefusal::standsSql('d.click_id');
        $rows = $this->rows("SELECT d.*, t.recorded_count, gs.rebases FROM 202_offer_decisions d
            JOIN 202_offer_tests t ON t.user_id = d.user_id AND t.approval = d.approval
            LEFT JOIN 202_goal_subjects gs ON gs.user_id = d.user_id
                AND gs.subject_type = 'click' AND gs.subject_id = d.click_id
            WHERE d.user_id = ? AND d.approval = ?
            AND d.id > ? AND NOT {$consent} {$filter} ORDER BY d.id LIMIT ?", $decision !== null ? 'sisi' : 'sii',
            [$test['approval'], $after, ...($decision !== null ? [$decision] : []), $limit + 1]);
        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $next = (int) $rows[$limit - 1]['id'];
        }
        $traces = $groups = $currencies = [];
        $preliminary = $next !== null || $after !== 0 || $decision !== null;
        // Every page needs the approval-wide count for a caller combining
        // pages. An empty page has no joined row to carry the count.
        $recorded = (int) ($rows[0]['recorded_count'] ?? $this->rows(
            'SELECT recorded_count FROM 202_offer_tests WHERE user_id = ? AND approval = ?',
            's',
            [$test['approval']]
        )[0]['recorded_count']);
        $incomplete = !$preliminary && count($rows) !== $recorded;
        $preliminary = $preliminary || $incomplete;
        foreach ($plan['page']['variants'] as $variant) {
            $groups[$variant] = ['variant' => $variant, 'control' => $variant === $plan['page']['control'],
                'assigned' => 0, 'failed_render' => 0, 'mature' => 0, 'paid_orders' => 0, 'buyers' => 0,
                'unattributed' => 0, 'net_revenue' => [], 'observed_net_revenue' => [], 'role_visitors' => []];
        }
        [$coverageStart, $coverageEnd, $clickWindow, $triggers, $pinned] = $this->conversionCoverage($plan);
        $engine = new GoalEngine($this->conn, notifier: new TrafficSourceNotifier($this->conn));
        foreach ($rows as $row) {
            $start = $coverageStart;
            $end = $coverageEnd;
            // An exit can change the campaign without changing click_time.
            // Use the engine's actual subject even for a goal without an expiry.
            try {
                $visit = $engine->clickSubject($this->user, (int) $row['click_id']);
            } catch (GoalEngineException $failure) {
                if ($failure->reason !== GoalEngineException::NOT_FOUND) {
                    throw $failure;
                }
                $visit = null;
            }
            if ($visit === null || $visit->campaignId !== (int) $plan['campaign'] || $visit->clickAt === null) {
                $end = 0;
            } elseif ($clickWindow !== null) {
                $start = max($start, $visit->clickAt);
                $end = min($end ?? PHP_INT_MAX, $visit->clickAt + $clickWindow);
            }
            // Re-evaluation can retire an outcome without a new event
            // or replacement. A preview does not persist an override.
            foreach (GoalEngine::decodeRebases($row) as $goal => $version) {
                if (isset($pinned[$goal]) && $version > $pinned[$goal]) {
                    $end = 0;
                    break;
                }
            }
            $shown = (int) $row['shown_at'];
            $deadline = $shown + $plan['attribution_hours'] * 3600;
            if ($coverageEnd !== null && $coverageEnd > $deadline
                && $this->crossedRuleChange((int) $row['click_id'], $deadline, $coverageEnd, $triggers)) {
                $end = 0;
            }
            $trace = $this->trace($plan, $row, $start, $end);
            $traces[] = $trace;
            $group = &$groups[$row['variant']];
            ++$group['assigned'];
            $group['failed_render'] += (int) !$trace['rendered'];
            $group['mature'] += (int) $trace['mature'];
            $group['paid_orders'] += count($trace['orders']);
            $group['buyers'] += (int) (bool) $trace['orders'];
            $group['unattributed'] += count($trace['unattributed']);
            $signals = [];
            foreach ($trace['outcomes'] as $outcome) {
                foreach ($outcome['roles'] as $role) {
                    $signals[$role] = true;
                }
            }
            foreach ($signals as $role => $_) {
                $group['role_visitors'][$role] = ($group['role_visitors'][$role] ?? 0) + 1;
            }
            foreach ($trace['orders'] as $order) {
                $currency = $order['currency'];
                $currencies[$currency] = true;
                foreach (['net' => 'net_revenue', 'observation_net' => 'observed_net_revenue'] as $field => $target) {
                    $group[$target][$currency] = Amount::fromUnits(Amount::toUnits($group[$target][$currency] ?? 0)
                        + Amount::toUnits($order[$field]));
                }
            }
            unset($group);
        }
        $preliminary = $preliminary || count($currencies) > 1;
        $best = null;
        $leader = null;
        foreach ($groups as $variant => &$group) {
            $n = $group['assigned'];
            $preliminary = $preliminary || !$n || $group['mature'] < $n || $group['unattributed'] > 0;
            $orders = $plan['primary'] === 'paid_orders';
            $units = $orders ? $group['paid_orders']
                : (count($currencies) > 1 ? null : Amount::toUnits($group['observed_net_revenue'][array_key_first($currencies)] ?? 0));
            $group['primary_per_assigned'] = null;
            if (!$n || $units === null) {
                continue;
            }
            $group['primary_per_assigned'] = ($orders ? $units : (float) Amount::fromUnits($units)) / $n;
            // Compare per-assignment rates in exact ledger units. Divide
            // first so only remainders (page size at most 100) multiply.
            $whole = intdiv($units, $n);
            $remainder = $units % $n;
            $comparison = $best === null ? 1 : ($whole <=> $best['whole']);
            if ($comparison === 0) {
                $comparison = ($remainder * $best['count']) <=> ($best['remainder'] * $n);
            }
            if ($comparison > 0) {
                $best = ['whole' => $whole, 'remainder' => $remainder, 'count' => $n];
                $leader = (string) $variant;
            } elseif ($comparison === 0) {
                $leader = null;
            }
        }
        unset($group);
        return ['recorded_count' => $recorded, 'groups' => array_values($groups), 'traces' => $traces, 'next_after' => $next,
            'preliminary' => $preliminary, 'descriptive_leader' => $preliminary ? null : $leader,
            'totals' => $incomplete
                ? 'The assignment history is incomplete. No leader can be reported.'
                : 'This page only. No automatic promotion.'];
    }
}
