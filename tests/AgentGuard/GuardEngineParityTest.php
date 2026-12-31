<?php

declare(strict_types=1);

namespace Tests\AgentGuard;

use PHPUnit\Framework\TestCase;
use Prosper202\AgentGuard\GuardEngine;

/**
 * The PHP guard decides every case as the reference engine (guard-engine.js)
 * does: the decision, every reason and its words, the change it read, the
 * kill switch, the spend-spike check, the log entry and the policy checks.
 * The cases are written ones at each edge and seeded random ones over every
 * kind and action, with amounts given as numbers and as text.
 */
final class GuardEngineParityTest extends TestCase
{
    private const NOW = 1767182400000; // 2025-12-31T12:00:00Z, a month's last day

    public function testRefundOnlyRevenueRequiresPositiveSpendToTripTheRoasFloor(): void
    {
        $policy = self::policy(['kill_switch' => ['target_cpa' => 0, 'min_spend' => 0, 'roas_floor' => 2]]);
        $refundOnly = ['kill_hours' => self::killHours(1, 0, 0, -12), 'sale_value_dispersion' => 25];
        self::assertSame(['tripped' => false], GuardEngine::killStatus($policy, $refundOnly));
        $withSpend = ['kill_hours' => self::killHours(6, 100, 0, -2), 'sale_value_dispersion' => 25];
        self::assertSame([
            'tripped' => true,
            'code' => 'kill_roas',
            'text' => 'Sales worth -12 where 1200 were expected at the 2x return floor, on 600 of spend over 6 hours of clicks old enough to judge:'
                . ' at that return so little comes by chance less than once in 2,400 checks.',
        ], GuardEngine::killStatus($policy, $withSpend));
    }

    /** @return array<string, mixed> */
    private static function policy(array $over = []): array
    {
        $p = [
            'version' => 3,
            'mode' => 'enforce',
            'default_action' => 'ask',
            'caps' => ['daily_spend' => 500, 'monthly_spend' => 12000, 'campaign_daily_budget' => 150],
            'steps' => ['max_budget_change_pct' => 20, 'max_bid_change_pct' => 15, 'max_changes_per_24h' => 5, 'cooldown_hours' => 24],
            'approval' => ['any_increase' => false, 'budget_increase_over' => 25, 'new_spend' => true],
            'kill_switch' => ['target_cpa' => 40, 'cpa_multiple' => 2, 'hours' => 6, 'min_spend' => 50, 'roas_floor' => 0],
            'anomaly' => ['spend_multiple' => 3, 'baseline_hours' => 4],
            'tools' => [
                'set_budget' => ['kind' => 'budget', 'action' => 'check', 'campaign_arg' => 'campaign_id', 'value_arg' => 'amount_micros', 'scale' => 1000000],
                'set_bid' => ['kind' => 'bid', 'action' => 'check', 'campaign_arg' => 'campaign_id', 'value_arg' => 'bid'],
                'pause' => ['kind' => 'pause', 'action' => 'check', 'campaign_arg' => 'campaign_id'],
                'enable' => ['kind' => 'enable', 'action' => 'check', 'campaign_arg' => 'campaign_id'],
                'create' => ['kind' => 'create', 'action' => 'check', 'value_arg' => 'daily_budget'],
                'remove' => ['kind' => 'delete', 'action' => 'check'],
                'report' => ['kind' => 'read', 'action' => 'check'],
                'rename' => ['kind' => 'other', 'action' => 'check'],
                'never' => ['kind' => 'budget', 'action' => 'deny'],
                'fine' => ['kind' => 'other', 'action' => 'allow'],
                'careful' => ['kind' => 'pause', 'action' => 'ask', 'campaign_arg' => 'campaign_id'],
            ],
        ];
        foreach ($over as $k => $v) {
            $p[$k] = is_array($v) && is_array($p[$k] ?? null) && !array_is_list($v) ? array_replace($p[$k], $v) : $v;
        }

        return $p;
    }

    /** @return list<array{spend: mixed, conv: mixed, value: mixed}> */
    private static function hours(int $n, float $spend, float $conv, float $value = 0.0, ?float $last = null): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = ['spend' => $spend, 'conv' => $conv, 'value' => $value];
        }
        if ($last !== null) {
            $out[] = ['spend' => $last, 'conv' => 0, 'value' => 0];
        }

        return $out;
    }

    /** @return list<array{spend: float, sales: float, value: float, arrived: float}> */
    private static function killHours(int $n, float $spend, float $sales, float $value = 0.0, float $arrived = 1.0): array
    {
        return array_fill(0, $n, ['spend' => $spend, 'sales' => $sales, 'value' => $value, 'arrived' => $arrived]);
    }

    /** @return list<array<string, mixed>> */
    private static function written(): array
    {
        $now = self::NOW;
        $state = ['now' => $now, 'budgets' => ['c1' => 50, 'c2' => 100], 'bids' => ['c1' => 2.0], 'spend_today' => 120, 'spend_month' => 4000];
        $c = static fn (array $policy, string $tool, array $args, array $st = []): array => [
            'policy' => $policy, 'call' => ['tool' => $tool, 'args' => $args], 'state' => $st + $state, 'executed' => true, 'agent' => 'Claude',
        ];
        $p = self::policy();
        $cuts = self::policy(['steps' => ['max_budget_cut_pct' => 20]]);

        return [
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 55000000]),
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 60000000]),
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 60000001]),
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => '58000000']),
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 40000000]),
            $c($p, 'set_budget', ['campaign_id' => 'c9', 'amount_micros' => 40000000]),
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 'lots']),
            $c($p, 'set_budget', ['campaign_id' => 'c1']),
            $c($p, 'set_budget', ['campaign_id' => 'c2', 'amount_micros' => 160000000]),
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 55000000], ['budgets' => ['c1' => 0, 'c2' => 100]]),
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 55000000], ['spend_today' => 500]),
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 55000000], ['budgets' => ['c1' => 50, 'c2' => 448]]),
            $c(self::policy(['caps' => ['daily_spend' => 0]]), 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 55000000], ['spend_month' => 11000]),
            // Every raise asks, however small, unless the policy says it does not; one that says nothing asks.
            $c(self::policy(['approval' => ['any_increase' => true]]), 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 50000001]),
            $c(['approval' => ['new_spend' => true]] + $p, 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.01]),
            $c(self::policy(['approval' => ['any_increase' => true]]), 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 50000000]),
            // Cuts: from the most the campaign had in the last 24 hours, whoever's campaign the other changes are.
            $c($cuts, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 40000000]),
            $c($cuts, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 39900000]),
            $c($cuts, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 0]),
            $c($cuts, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 48000000], ['changes' => [['ts' => $now - 3600000, 'campaign' => 'c1', 'budget_from' => 61]]]),
            $c($cuts, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 48000000], ['changes' => [['ts' => $now - 90000000, 'campaign' => 'c1', 'budget_from' => 61], ['ts' => $now - 3600000, 'campaign' => 'c2', 'budget_from' => 61], ['ts' => $now - 3600000, 'tool' => 'create']]]),
            $c($cuts, 'set_bid', ['campaign_id' => 'c1', 'bid' => 0.1]),
            $c($p, 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.3]),
            $c($p, 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.31]),
            $c($p, 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.31], ['spend_today' => 999]),
            $c($p, 'pause', ['campaign_id' => 'c1'], ['killed' => true]),
            $c($p, 'enable', ['campaign_id' => 'c1'], ['killed' => true]),
            $c($p, 'enable', ['campaign_id' => 'c3'], ['paused_budgets' => ['c3' => 400]]),
            $c(self::policy(['approval' => ['new_spend' => false]]), 'enable', ['campaign_id' => 'c3'], ['paused_budgets' => ['c3' => 40]]),
            $c(self::policy(['approval' => ['new_spend' => false], 'caps' => ['daily_spend' => 0, 'monthly_spend' => 0, 'campaign_daily_budget' => 150]]), 'enable', ['campaign_id' => 'c3'], ['paused_budgets' => ['c3' => 151]]),
            $c(self::policy(['approval' => ['new_spend' => false], 'caps' => ['daily_spend' => 0, 'monthly_spend' => 0, 'campaign_daily_budget' => 150]]), 'enable', ['campaign_id' => 'c3'], ['paused_budgets' => ['c3' => 150]]),
            $c($p, 'create', ['daily_budget' => 200]),
            $c($p, 'create', ['daily_budget' => 'x']),
            $c($p, 'create', []),
            $c($p, 'remove', ['id' => 4]),
            $c($p, 'report', []),
            $c(self::policy(['tools' => ['report' => ['kind' => 'read', 'action' => 'ask']]]), 'report', []),
            $c($p, 'rename', []),
            $c($p, 'never', []),
            $c($p, 'fine', []),
            $c($p, 'careful', ['campaign_id' => 'c1']),
            $c($p, 'not_listed', []),
            $c(self::policy(['default_action' => 'deny']), 'not_listed', []),
            $c(self::policy(['default_action' => 'allow']), 'not_listed', []),
            $c(self::policy(['default_action' => 'check']), 'not_listed', []),
            $c(self::policy(['mode' => 'shadow']), 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.1]),
            // the kill switch: too few sales to be chance, none where 7.5 were expected (chance once in 1,800),
            // a shortfall chance explains, too little spend to judge,
            // half the sales still to come, sales value under the return floor, and pausing while it trips
            $c($p, 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.1], ['kill_hours' => self::killHours(6, 150, 0)]),
            $c($p, 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.1], ['kill_hours' => self::killHours(6, 100, 0)]),
            $c($p, 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.1], ['kill_hours' => self::killHours(6, 100, 1)]),
            $c($p, 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.1], ['kill_hours' => self::killHours(6, 8, 0)]),
            $c($p, 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.1], ['kill_hours' => self::killHours(6, 100, 0, 0, 0.5)]),
            $c(self::policy(['kill_switch' => ['cpa_multiple' => 1]]), 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.1], ['kill_hours' => self::killHours(6, 100, 1)]),
            $c(self::policy(['kill_switch' => ['cpa_multiple' => 1]]), 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.1], ['kill_hours' => self::killHours(6, 100, 0.5)]),
            $c(self::policy(['kill_switch' => ['target_cpa' => 0, 'roas_floor' => 1.5]]), 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.1],
                ['kill_hours' => self::killHours(9, 20, 1, 0), 'sale_value_dispersion' => 25]),
            $c(self::policy(['kill_switch' => ['target_cpa' => 0, 'roas_floor' => 1.5]]), 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.1],
                ['kill_hours' => self::killHours(9, 20, 1, 0)]),
            $c(self::policy(['kill_switch' => ['target_cpa' => 0, 'roas_floor' => 1.5]]), 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.1],
                ['kill_hours' => self::killHours(6, 0.5, 0, 0), 'sale_value_dispersion' => 25]),
            // a refund with no spend cannot trip the return floor; with spend it is judged
            $c(self::policy(['kill_switch' => ['target_cpa' => 0, 'min_spend' => 0, 'roas_floor' => 2]]), 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.1],
                ['kill_hours' => self::killHours(1, 0, 0, -12), 'sale_value_dispersion' => 25]),
            $c(self::policy(['kill_switch' => ['target_cpa' => 0, 'min_spend' => 0, 'roas_floor' => 2]]), 'set_bid', ['campaign_id' => 'c1', 'bid' => 2.1],
                ['kill_hours' => self::killHours(6, 100, 0, -12), 'sale_value_dispersion' => 25]),
            $c($p, 'pause', ['campaign_id' => 'c1'], ['kill_hours' => self::killHours(6, 100, 0)]),
            // the caps add up the budgets with the changes logged as run laid over them, in the account's month
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 55000000], ['counted_budgets' => ['c1' => 60, 'c2' => 448]]),
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 55000000], ['counted_budgets' => ['c1' => 50, 'c2' => 100, 'c4' => 340]]),
            $c($p, 'enable', ['campaign_id' => 'c3'], ['paused_budgets' => ['c3' => 40], 'counted_budgets' => ['c1' => 50, 'c2' => 100, 'c3' => 40]]),
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 55000000], ['month_days_left' => 0]),
            // the spend spike, and a window too short to judge
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 55000000], ['hours' => self::hours(4, 10, 1, 0, 31)]),
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 55000000], ['hours' => self::hours(3, 10, 1, 0, 31)]),
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 55000000], ['hours' => self::hours(4, 10, 1, 0, 30)]),
            // changes in the last day, the cooldown, and an old change
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 55000000], ['changes' => [
                ['ts' => $now - 3600000, 'campaign' => 'c1'], ['ts' => '2025-12-30T13:00:00Z', 'campaign' => 'c2'],
            ]]),
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 55000000], ['changes' => array_fill(0, 5, ['ts' => $now - 7200000, 'campaign' => 'c2'])]),
            $c($p, 'pause', ['campaign_id' => 'c1'], ['changes' => array_fill(0, 5, ['ts' => $now - 7200000, 'campaign' => 'c2'])]),
            $c($p, 'set_budget', ['campaign_id' => 'c1', 'amount_micros' => 55000000], ['changes' => [['ts' => $now - 90000000, 'campaign' => 'c1']]]),
            // a numeric campaign id and its text form
            $c($p, 'set_budget', ['campaign_id' => 123, 'amount_micros' => 55000000], ['budgets' => ['123' => 50], 'changes' => [['ts' => $now - 60000, 'campaign' => 123]]]),
            // a policy with missing groups and a date given as text
            $c(['mode' => 'enforce', 'tools' => ['set_budget' => ['kind' => 'budget', 'action' => 'check', 'campaign_arg' => 'id', 'value_arg' => 'v']]], 'set_budget', ['id' => 'a', 'v' => 999], ['now' => '2026-02-28T23:30:00Z', 'budgets' => ['a' => 1]]),
            $c(self::policy(['audit' => ['ts', 'decision', 'reasons']]), 'remove', []),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function seeded(int $n): array
    {
        mt_srand(20261202);
        $tools = array_merge(array_keys(self::policy()['tools']), ['not_listed']);
        $pick = static fn (array $a): mixed => $a[mt_rand(0, count($a) - 1)];
        $amount = static fn (float $max): float => round(mt_rand(0, (int) ($max * 100)) / 100, 2);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $policy = self::policy([
                'mode' => $pick(['enforce', 'dry_run']),
                'default_action' => $pick(['allow', 'ask', 'deny']),
                'caps' => ['daily_spend' => $pick([0, 300, 500]), 'monthly_spend' => $pick([0, 9000, 15000]), 'campaign_daily_budget' => $pick([0, 80, 150])],
                'steps' => ['max_budget_change_pct' => $pick([0, 10, 20]), 'max_bid_change_pct' => $pick([0, 15]), 'max_budget_cut_pct' => $pick([0, 20, 50]), 'max_changes_per_24h' => $pick([0, 3]), 'cooldown_hours' => $pick([0, 6, 24])],
                'approval' => ['any_increase' => $pick([true, false, false]), 'budget_increase_over' => $pick([0, 10]), 'new_spend' => $pick([true, false])],
                'kill_switch' => ['target_cpa' => $pick([0, 20, 40]), 'cpa_multiple' => $pick([0, 1, 1.5, 2]), 'hours' => $pick([3, 6]), 'min_spend' => $pick([0, 30]), 'roas_floor' => $pick([0, 1.2, 3])],
                'anomaly' => ['spend_multiple' => $pick([0, 2, 3]), 'baseline_hours' => $pick([3, 4])],
            ]);
            $ids = ['c1', 'c2', 'c3'];
            $id = $pick($ids);
            $hours = [];
            for ($h = 0, $len = mt_rand(0, 8); $h < $len; $h++) {
                $hours[] = ['spend' => $amount(40), 'conv' => mt_rand(0, 2), 'value' => $amount(120)];
            }
            $killHours = [];
            for ($h = 0, $len = mt_rand(0, 8); $h < $len; $h++) {
                $killHours[] = ['spend' => $amount(400), 'sales' => mt_rand(0, 6), 'value' => $amount(600), 'arrived' => mt_rand(30, 100) / 100];
            }
            $changes = [];
            for ($k = 0, $len = mt_rand(0, 4); $k < $len; $k++) {
                $changes[] = ['ts' => self::NOW - mt_rand(0, 40) * 3600000, 'campaign' => $pick($ids)] + (mt_rand(0, 1) === 0 ? ['budget_from' => $amount(200)] : []);
            }
            $value = mt_rand(0, 9) === 0 ? 'n/a' : $amount(200);
            $out[] = [
                'policy' => $policy,
                'call' => ['tool' => $pick($tools), 'args' => [
                    'campaign_id' => $id,
                    'amount_micros' => mt_rand(0, 1) === 0 ? $value : (is_float($value) ? (string) ($value * 1000000) : $value),
                    'bid' => is_float($value) ? round($value / 50, 2) : $value,
                    'daily_budget' => $value,
                ]],
                'state' => [
                    'now' => self::NOW + mt_rand(-20, 20) * 86400000,
                    'budgets' => ['c1' => $amount(120), 'c2' => $amount(120)],
                    'bids' => ['c1' => $amount(3), 'c3' => $amount(3)],
                    'paused_budgets' => ['c3' => $amount(90)],
                    'spend_today' => $amount(520),
                    'spend_month' => $amount(14000),
                    'hours' => $hours,
                    'kill_hours' => $killHours,
                    'sale_value_dispersion' => $pick([null, 20, 55.5]),
                    'changes' => $changes,
                    'killed' => mt_rand(0, 12) === 0,
                ] + (mt_rand(0, 2) === 0 ? ['counted_budgets' => ['c1' => $amount(160), 'c2' => $amount(120), 'c4' => $amount(200)]] : [])
                  + (mt_rand(0, 2) === 0 ? ['month_days_left' => mt_rand(0, 30)] : []),
                'executed' => (bool) mt_rand(0, 1),
                'agent' => 'agent ' . $i,
            ];
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $cases @return list<array<string, mixed>> */
    private static function reference(array $cases): array
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::markTestSkipped('Node is required to run the reference engine.');
        }
        $proc = proc_open([$node, __DIR__ . '/guard-harness.js'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        fwrite($pipes[0], json_encode($cases, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), 'the reference engine failed: ' . $err);

        return json_decode((string) $out, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $case @return array<string, mixed> */
    private static function port(array $case): array
    {
        $state = $case['state'] ?? [];
        $res = GuardEngine::evaluate($case['policy'], $case['call'], $state);

        return [
            'result' => $res,
            'kill' => GuardEngine::killStatus($case['policy'], $state),
            'anomaly' => GuardEngine::anomaly($case['policy'], $state),
            'log' => GuardEngine::logEntry($case['policy'], $case['call'], $res, $case['executed'], $case['agent'], $state['now'] ?? self::NOW),
            'errors' => GuardEngine::validatePolicy($case['policy']),
        ];
    }

    /** Numbers compared as numbers (JSON has one kind), everything else exactly. */
    private static function same(mixed $want, mixed $got, string $where): void
    {
        if ((is_int($want) || is_float($want)) && (is_int($got) || is_float($got))) {
            self::assertEqualsWithDelta((float) $want, (float) $got, 1e-9 * max(1.0, abs((float) $want)), $where);

            return;
        }
        if (is_array($want) && is_array($got)) {
            self::assertSame(array_keys($want), array_keys($got), $where . ': keys');
            foreach ($want as $k => $v) {
                self::same($v, $got[$k], $where . '.' . $k);
            }

            return;
        }
        self::assertSame($want, $got, $where);
    }

    public function testThePortDecidesAsTheReferenceEngine(): void
    {
        $cases = array_merge(self::written(), self::seeded(400));
        $want = self::reference($cases);
        self::assertCount(count($cases), $want);
        $decisions = [];
        foreach ($cases as $i => $case) {
            $got = json_decode(json_encode(self::port($case), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true);
            self::same($want[$i], $got, 'case ' . $i . ' (' . $case['call']['tool'] . ')');
            $decisions[$got['result']['decision']] = true;
            foreach ($got['result']['reasons'] as $r) {
                $decisions[$r['code']] = true;
            }
        }
        // The cases reach every decision and every reason the engine gives.
        foreach (
            [
            'allow', 'ask', 'deny', 'unknown_tool', 'tool_denied', 'kill_manual', 'kill_cpa', 'kill_roas', 'too_many_changes',
            'bad_value', 'unknown_current', 'any_increase', 'step_too_big', 'cut_too_big', 'campaign_cap', 'big_increase', 'new_spend', 'daily_cap_spent',
            'daily_cap', 'monthly_cap', 'anomaly', 'cooldown', 'delete', 'other', 'tool_ask',
            ] as $reached
        ) {
            self::assertArrayHasKey($reached, $decisions, $reached . ' is never reached');
        }
    }

    /**
     * A served install runs with opcache's optimizer on, and often its JIT,
     * while the CLI runs without either, so one file can decide differently
     * there (an unknown current budget was once read as known). The port is
     * run again in a process with opcache on, without and with the JIT, and
     * held to the reference engine.
     */
    public function testThePortDecidesAsTheReferenceEngineWithOpcacheOn(): void
    {
        if (!extension_loaded('Zend OPcache')) {
            if (getenv('CI') !== false && getenv('CI') !== '') {
                self::fail('opcache is not loaded, so the guard cannot be run as a served install runs it.');
            }
            self::markTestSkipped('opcache is not loaded.');
        }
        $cases = array_merge(self::written(), self::seeded(400));
        $want = self::reference($cases);
        $jitRefused = false;
        foreach (['optimizer' => ['opcache.jit=disable'], 'jit' => ['opcache.jit=tracing', 'opcache.jit_buffer_size=32M']] as $run => $ini) {
            // file_update_protection=0: opcache leaves a file changed in the
            // last 2 seconds uncached and unoptimized, which hid the defect.
            $command = [PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0'];
            foreach ($ini as $setting) {
                array_push($command, '-d', $setting);
            }
            array_push($command, __DIR__ . '/guard-port-harness.php', (string) self::NOW);
            $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($proc);
            fwrite($pipes[0], json_encode($cases, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            fclose($pipes[0]);
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($proc), 'the port under opcache (' . $run . ') failed: ' . $err);
            $got = json_decode((string) $out, true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($got['opcache'], 'the child process (' . $run . ') ran without opcache');
            if ($run === 'optimizer') {
                self::assertFalse($got['jit'], 'the child process (optimizer) ran with the JIT on');
            } elseif (!$got['jit']) {
                // A build or an extension (a coverage driver) can refuse the
                // JIT; the run is still the optimizer's, so it is compared.
                $jitRefused = true;
            }
            self::assertCount(count($cases), $got['cases']);
            foreach ($cases as $i => $case) {
                self::same($want[$i], $got['cases'][$i], 'opcache ' . $run . ' case ' . $i . ' (' . $case['call']['tool'] . ')');
            }
        }
        if ($jitRefused) {
            self::markTestIncomplete('this PHP refused the JIT, so the port was compared under the optimizer only.');
        }
    }

    public function testThePolicyChecksAnswerAsTheReferenceEngine(): void
    {
        $policies = [
            self::policy(),
            ['mode' => 'loose', 'caps' => ['daily_spend' => -1, 'monthly_spend' => '9'], 'approval' => ['new_spend' => 'yes'],
                'tools' => ['a' => ['kind' => 'spend', 'action' => 'maybe'], 'b' => ['kind' => 'budget', 'action' => 'check'], 'c' => ['kind' => 'bid', 'action' => 'check', 'value_arg' => 'v']]],
            ['mode' => 'dry_run', 'anomaly' => ['spend_multiple' => 1e308]],
        ];
        $cases = array_map(static fn (array $p): array => [
            'policy' => $p, 'call' => ['tool' => 'x', 'args' => []], 'state' => ['now' => self::NOW], 'executed' => false, 'agent' => '',
        ], $policies);
        $want = self::reference($cases);
        foreach ($cases as $i => $case) {
            self::assertSame($want[$i]['errors'], GuardEngine::validatePolicy($case['policy']), 'policy ' . $i);
        }
        self::assertCount(8, $want[1]['errors']);
    }
}
