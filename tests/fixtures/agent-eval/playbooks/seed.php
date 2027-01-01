<?php

declare(strict_types=1);

/*
 * Writes the playbook tasks' traffic (World.php) into the account seed.sh
 * made, on a throwaway install: the clicks as rows of the click tables, the
 * sales and refunds through the conversion writer, then the report rows by the
 * app's own roll-up. Run again, it takes the account's traffic out first.
 *
 *     php seed.php [seed]
 *
 * P202_EVAL_PLAYBOOK_DB_HOST, _PORT, _NAME, _USER and _PASS name the
 * database; seed.sh checks that it may be written to.
 */

namespace Tests\AgentEval;

use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickRollupSql;

if (\PHP_SAPI !== 'cli') {
    \http_response_code(404);
    exit;
}

require __DIR__ . '/../../../../vendor/autoload.php';
require_once __DIR__ . '/World.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$world = new World();
$seed = (int) ($argv[1] ?? World::SEED);
$end = intdiv(time(), 86400) * 86400;

$db = new \mysqli(
    getenv('P202_EVAL_PLAYBOOK_DB_HOST') ?: '127.0.0.1',
    getenv('P202_EVAL_PLAYBOOK_DB_USER') ?: 'root',
    getenv('P202_EVAL_PLAYBOOK_DB_PASS') ?: '',
    getenv('P202_EVAL_PLAYBOOK_DB_NAME') ?: throw new \RuntimeException('P202_EVAL_PLAYBOOK_DB_NAME names the throwaway database.'),
    (int) (getenv('P202_EVAL_PLAYBOOK_DB_PORT') ?: 3306)
);
$db->set_charset('utf8mb4');

/** @param array<string, int|float|string> $row */
$insert = static function (string $table, array $row) use ($db): int {
    $db->execute_query(
        "INSERT INTO $table (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')',
        array_values($row)
    );

    return (int) $db->insert_id;
};
/** @param list<list<int|string>> $rows of numbers */
$bulk = static function (string $table, string $columns, array $rows) use ($db): void {
    foreach (array_chunk($rows, 1000) as $some) {
        $db->query("INSERT INTO $table ($columns) VALUES " . implode(',', array_map(static fn (array $r): string => '(' . implode(',', $r) . ')', $some)));
    }
};

$user = $db->execute_query('SELECT user_id FROM 202_users WHERE user_name = ? AND user_email = ?', array_values($world->account))->fetch_column();
if ($user === false || $user === null) {
    throw new \RuntimeException('seed.sh makes the ' . $world->account['user'] . ' account first.');
}
$user = (int) $user;
$db->execute_query("UPDATE 202_users SET user_timezone = 'UTC' WHERE user_id = ?", [$user]);

// The account's earlier traffic.
foreach (['202_clicks_advance', '202_clicks_record', '202_clicks_tracking'] as $table) {
    $db->execute_query("DELETE t FROM $table t JOIN 202_clicks c ON c.click_id = t.click_id WHERE c.user_id = ?", [$user]);
}
foreach (['202_dataengine', '202_conversion_logs', '202_clicks', '202_landing_pages', '202_aff_campaigns', '202_ppc_accounts', '202_ppc_networks', '202_aff_networks'] as $table) {
    $db->execute_query("DELETE FROM $table WHERE user_id = ?", [$user]);
}

$lookup = static function (string $table, string $id, string $column, string $name, array $more = []) use ($db, $insert): int {
    $found = $db->execute_query("SELECT $id FROM $table WHERE $column = ? ORDER BY $id LIMIT 1", [$name])->fetch_column();

    return $found === false || $found === null ? $insert($table, [$column => $name] + $more) : (int) $found;
};

$category = $insert('202_aff_networks', ['user_id' => $user, 'aff_network_name' => 'Playbook Offers', 'aff_network_time' => $end]);
$networks = [];
$next = 1 + (int) $db->query('SELECT GREATEST(COALESCE((SELECT MAX(click_id) FROM 202_clicks), 0), COALESCE((SELECT MAX(click_id) FROM 202_clicks_counter), 0))')->fetch_column();
$first = $next;
$ledger = new MysqlConversionRepository(new Connection($db));
$sold = 0;
foreach ($world->sources as $s) {
    $networks[$s['network']] ??= $insert('202_ppc_networks', ['user_id' => $user, 'ppc_network_name' => $s['network'], 'ppc_network_time' => $end]);
    $account = $insert('202_ppc_accounts', ['user_id' => $user, 'ppc_network_id' => $networks[$s['network']], 'ppc_account_name' => $s['name'], 'ppc_account_time' => $end]);
    $campaign = $insert('202_aff_campaigns', ['user_id' => $user, 'aff_network_id' => $category, 'aff_campaign_name' => $s['name'] . ' Offer',
        'aff_campaign_url' => 'https://example.com/offer', 'aff_campaign_payout' => $s['value'], 'aff_campaign_time' => $end,
        'aff_campaign_foreign_payout' => 0, 'aff_campaign_currency' => $s['currency']]);
    $by = $s['split']['by'] ?? '';
    $ids = [];
    foreach ($s['split']['rows'] ?? [] as $row) {
        $ids[$row['name']] = match ($by) {
            'keyword' => $lookup('202_keywords', 'keyword_id', 'keyword', $row['name']),
            'country' => $lookup('202_locations_country', 'country_id', 'country_code', $row['code'], ['country_name' => $row['name']]),
            'landing_page' => $insert('202_landing_pages', ['user_id' => $user, 'aff_campaign_id' => $campaign, 'landing_page_nickname' => $row['name'],
                'landing_page_url' => 'https://example.com/' . strtolower(str_replace(' ', '-', $row['name'])), 'landing_page_time' => $end,
                'landing_page_type' => 0, 'leave_behind_page_url' => '']),
        };
    }
    $clicks = $advance = $record = $sales = [];
    foreach ($world->clicks($s, $end, $seed) as $c) {
        $id = $next++;
        $row = $c['row'] === null ? 0 : $ids[$c['row']];
        $clicks[] = [$id, $user, $campaign, $by === 'landing_page' ? $row : 0, $account, $s['cpc'], $s['value'], $c['at']];
        $advance[] = [$id, $by === 'keyword' ? $row : 0, 0, $by === 'country' ? $row : 0, 0, 0, 0, 0, 0];
        $record[] = [$id, $id, 1, 1];
        if ($c['sale'] !== null) {
            $sales[] = [$id, $c['at'] + $c['sale'], $c['refunded']];
        }
    }
    $db->begin_transaction();
    $bulk('202_clicks', 'click_id, user_id, aff_campaign_id, landing_page_id, ppc_account_id, click_cpc, click_payout, click_time', $clicks);
    $bulk('202_clicks_advance', 'click_id, keyword_id, ip_id, country_id, region_id, city_id, platform_id, browser_id, device_id', $advance);
    $bulk('202_clicks_record', 'click_id, click_id_public, click_in, click_out', $record);
    $bulk('202_clicks_tracking', 'click_id, c1_id, c2_id, c3_id, c4_id', array_map(static fn (array $r): array => [$r[0], 0, 0, 0, 0], $record));
    $db->commit();
    foreach ($sales as [$id, $at, $refunded]) {
        $sale = ['click_id' => $id, 'source' => 'postback', 'transaction_id' => "playbook-$id", 'payout' => (string) $s['value'],
            'currency' => $s['currency'], 'conv_time' => $at];
        $ledger->record($user, $sale, MatchMethod::CLICK_ID);
        if ($refunded) {
            $ledger->record($user, ['reversal' => true, 'conv_time' => min($end, $at + 3 * 86400)] + $sale, MatchMethod::CLICK_ID);
        }
        $sold++;
    }
}
// The next click recorded takes an id above these.
$db->execute_query('INSERT INTO 202_clicks_counter (click_id) VALUES (?)', [$next]);
$db->query(ClickRollupSql::insertSelect('202_dataengine', "2c.click_id >= $first AND 2c.click_id < $next"));
printf("%d sources, %d clicks, %d sales\n", count($world->sources), $next - $first, $sold);
