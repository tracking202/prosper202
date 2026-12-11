<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback\Simulation;

use Prosper202\Database\Connection;
use Prosper202\Ltv\Payback\Learning\PaybackHistory;
use Prosper202\Ltv\Payback\Learning\PaybackLearner;
use Prosper202\Ltv\Payback\Learning\PaybackLearning;
use Prosper202\Ltv\Payback\Learning\Prior\PriorChain;
use Prosper202\Ltv\Payback\PaybackMeasures;
use Prosper202\Ltv\Payback\PaybackReport;

/**
 * Loads a simulated book into a scratch database and runs the payback
 * report on it twice: as the report measures it (PaybackMeasures and
 * PaybackReport, "before") and with the learned model applied
 * (PaybackHistory, PaybackLearner, PaybackLearning, "after"). Each source
 * row is set against the book's truth.
 */
final class SimulationHarness
{
    public const int USER = 1;
    public const string BY = 'ppc_account';

    public static function load(\mysqli $db, array $book): void
    {
        foreach (['202_clicks', '202_click_latest_visits', '202_customers', '202_subscriptions', '202_revenue_events',
            '202_ppc_accounts', '202_ppc_networks', '202_aff_campaigns'] as $table) {
            self::exec($db, "TRUNCATE TABLE $table");
        }
        $u = self::USER;
        $t = $book['config']['now'] - 1000 * 86400;
        self::exec($db, "INSERT INTO 202_ppc_networks (ppc_network_id, user_id, ppc_network_name, ppc_network_time)
            VALUES (1, $u, 'Network one', $t), (2, $u, 'Network two', $t)");
        $accounts = [];
        $campaigns = [];
        foreach ($book['config']['sources'] as $s) {
            $accounts[] = "({$s['id']}, $u, {$s['network']}, '{$s['name']}', $t)";
            $campaigns[] = "({$s['id']}, $u, 1, '{$s['name']}', '', 0, $t, 0)";
        }
        self::exec($db, 'INSERT INTO 202_ppc_accounts (ppc_account_id, user_id, ppc_network_id, ppc_account_name,
            ppc_account_time) VALUES ' . implode(', ', $accounts));
        self::exec($db, 'INSERT INTO 202_aff_campaigns (aff_campaign_id, user_id, aff_network_id, aff_campaign_name,
            aff_campaign_url, aff_campaign_payout, aff_campaign_time, aff_campaign_foreign_payout) VALUES '
            . implode(', ', $campaigns));
        $clicks = [];
        $latest = [];
        $customers = [];
        $subs = [];
        $events = [];
        $eventId = 0;
        $now = $book['config']['now'];
        foreach ($book['customers'] as $c) {
            $id = $c['id'];
            $clicks[] = "($id, $u, {$c['source']}, {$c['source']}, 0, {$c['acquired']})";
            $latest[] = "($id, {$c['acquired']})";
            $net = 0.0;
            foreach ($c['events'] as $e) {
                $net += $e['amount'];
            }
            $total = max(0.0, $net);
            $customers[] = "($id, $u, 'c$id', {$c['acquired']}, {$c['acquired']}, $id, $total, {$c['acquired']}, {$c['acquired']})";
            $subId = 'NULL';
            if ($c['subscription'] !== null) {
                $s = $c['subscription'];
                $subId = (string) $id;
                $canceled = $s['canceled_at'] ?? 'NULL';
                $subs[] = "($id, $u, $id, 's$id', 'USD', '{$s['interval']}', 1, '{$s['status']}', {$s['mrr']}, {$s['amount']},"
                    . " {$s['started_at']}, {$s['started_at']}, $now, $canceled, {$s['started_at']}, {$s['started_at']})";
            }
            foreach ($c['events'] as $e) {
                $eventId++;
                $sub = $e['sub'] ? $subId : 'NULL';
                $events[] = "($eventId, $u, $id, '{$e['type']}', {$e['amount']}, 'USD', {$e['at']}, 'api', $sub, {$e['at']})";
            }
        }
        foreach (array_chunk($clicks, 2000) as $chunk) {
            self::exec($db, 'INSERT INTO 202_clicks (click_id, user_id, ppc_account_id, aff_campaign_id, click_cpc,
                click_time) VALUES ' . implode(', ', $chunk));
        }
        foreach (array_chunk($latest, 2000) as $chunk) {
            self::exec($db, 'INSERT INTO 202_click_latest_visits (click_id, click_time) VALUES ' . implode(', ', $chunk));
        }
        foreach (array_chunk($customers, 2000) as $chunk) {
            self::exec($db, 'INSERT INTO 202_customers (customer_id, user_id, primary_ref, first_seen_time,
                last_activity_time, first_click_id, total_revenue, created_at, updated_at) VALUES ' . implode(', ', $chunk));
        }
        foreach (array_chunk($subs, 2000) as $chunk) {
            self::exec($db, 'INSERT INTO 202_subscriptions (subscription_id, user_id, customer_id, external_sub_id, currency,
                billing_interval, billing_interval_count, status, mrr, amount, started_at, current_period_start,
                current_period_end, canceled_at, created_at, updated_at) VALUES ' . implode(', ', $chunk));
        }
        foreach (array_chunk($events, 2000) as $chunk) {
            self::exec($db, 'INSERT INTO 202_revenue_events (event_id, user_id, customer_id, event_type, amount, currency,
                occurred_at, source, subscription_id, created_at) VALUES ' . implode(', ', $chunk));
        }
        // Fresh statistics, as a running install has, so the plans are its plans.
        $result = $db->query('ANALYZE TABLE 202_clicks, 202_click_latest_visits, 202_customers, 202_subscriptions,
            202_revenue_events, 202_ppc_accounts, 202_ppc_networks, 202_aff_campaigns');
        if (!$result instanceof \mysqli_result) {
            throw new \RuntimeException('ANALYZE failed: ' . $db->error);
        }
        $result->free();
    }

    /**
     * Before and after for each source row, against the truth.
     *
     * @param array<string, mixed> $options PaybackLearner options
     * @return array{rows: list<array<string, mixed>>, model: array<string, mixed>, seconds: float}
     */
    public static function run(\mysqli $db, array $book, array $options = []): array
    {
        $config = $book['config'];
        $now = $config['now'];
        $conn = new Connection($db);
        $measures = new PaybackMeasures($conn);
        $by = self::BY;
        $spend = [];
        $total = 0.0;
        foreach ($config['sources'] as $s) {
            $spend[] = ['id' => $s['id'], 'name' => $s['name'], 'cost' => $book['spend'][$s['id']]];
            $total += $book['spend'][$s['id']];
        }
        $from = $now - BookSimulator::WINDOW_DAYS * 86400;
        $settings = ['gross_margin' => $config['margin'], 'horizon_months' => BookSimulator::TRUTH_MONTHS,
            'other_spend' => 0.0, 'currency' => 'USD'];
        $report = PaybackReport::build(
            $spend,
            $total,
            $measures->newCustomers(self::USER, $by, $from, $now),
            $measures->subscriptions(self::USER, $by, 'USD', $now),
            $measures->revenueMovement(self::USER, $by, 'USD', 'UTC', $now)['rows'],
            $measures->refunds(self::USER, $by, 'USD', 'UTC', $now),
            $settings
        );
        $started = microtime(true);
        $history = (new PaybackHistory($conn))->read(self::USER, 'USD', 'UTC', $now);
        $model = PaybackLearner::fit($history, PriorChain::standard(), $now, $options);
        $seconds = microtime(true) - $started;
        $applied = PaybackLearning::apply(
            $report,
            ['status' => 'fitted', 'model' => $model, 'currency' => 'USD', 'fitted_at' => $now, 'message' => null],
            ['by' => $by, 'gross_margin' => $config['margin'], 'horizon_months' => BookSimulator::TRUTH_MONTHS,
                'payback_window_months' => 12, 'target_ltv_cac' => 3.0, 'currency' => 'USD', 'now' => $now]
        );
        $rows = [];
        $afterById = [];
        foreach ($applied['rows'] as $row) {
            $afterById[$row['id']] = $row;
        }
        foreach ($report['rows'] as $row) {
            $truth = $book['truth'][$row['id']];
            $after = $afterById[$row['id']];
            $rows[] = [
                'kind' => $config['kind'],
                'seed' => $config['seed'],
                'source' => $row['id'],
                'customers' => $row['new_customers'],
                'truth_ltv' => $truth['ltv'],
                'truth_ltv_cac' => $truth['ltv_cac'],
                'before' => self::figures($row),
                'after' => self::figures($after),
            ];
        }

        return ['rows' => $rows, 'model' => $model, 'seconds' => $seconds];
    }

    /** @return array<string, ?float|string> */
    private static function figures(array $row): array
    {
        return [
            'ltv' => $row['ltv'],
            'ltv_cac' => $row['ltv_cac'],
            'ltv_cac_low' => $row['ltv_cac_low'],
            'ltv_cac_high' => $row['ltv_cac_high'],
            'verdict' => $row['verdict'],
            'young' => isset($row['learning']['young']) && $row['learning']['young']['young'],
            // What the account can see of the row, for grouping results by it.
            'features' => isset($row['learning']['credibility']) ? array_map(
                static fn (array $c): array => ['credible' => $c['credible'], 'z' => $c['z'], 'k' => $c['k']],
                $row['learning']['credibility']
            ) : null,
        ];
    }

    private static function exec(\mysqli $db, string $sql): void
    {
        if ($db->query($sql) !== true) {
            throw new \RuntimeException('Simulation load failed: ' . $db->error . ' in ' . substr($sql, 0, 200));
        }
    }
}
