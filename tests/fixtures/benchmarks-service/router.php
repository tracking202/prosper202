<?php

declare(strict_types=1);

/*
 * A local stand-in for the shared benchmarks service, built from the wire
 * contract (v1) alone: it shares no code with the install's builder, so a
 * builder that sends something the contract does not allow is refused here
 * as the real receiver would refuse it.
 *
 *   php -S 127.0.0.1:8788 tests/fixtures/benchmarks-service/router.php
 *
 * and point the install at it: BENCHMARKS_API_URL=http://127.0.0.1:8788/api/v3/benchmarks
 *
 * Environment:
 *   BENCHMARKS_STANDIN_DB     the SQLite file it keeps rows in (required)
 *   BENCHMARKS_STANDIN_LOG    a file each request is appended to as one JSON line (optional)
 *   BENCHMARKS_STANDIN_MIN    contributors a group needs before it is published (default 20)
 *   BENCHMARKS_STANDIN_GRACE  days a new install may read without contributing (default 60)
 *
 * It publishes the plain percentiles of what it holds, without the noise,
 * probation or holdout the real service adds: it is for the install's side
 * of the path, not for the statistics.
 */

const TOOLS = [
    'fatigue.wear' => 1,
    'payback.lifetime' => 1,
];
const SOURCE_TYPES = ['search', 'social', 'native', 'display', 'video', 'push', 'email', 'other'];
const BUSINESS_TYPES = ['ecommerce', 'subscription_software', 'lead_generation', 'mobile_app', 'info_products', 'local_services', 'agency', 'other'];
const REGIONS = ['north_america', 'europe', 'latin_america', 'asia_pacific', 'middle_east_africa', 'global'];

final class Refusal extends Exception
{
    public function __construct(public readonly int $status, string $words, public readonly ?string $field = null)
    {
        parent::__construct($words);
    }
}

function answer(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

function db(): PDO
{
    $path = (string) getenv('BENCHMARKS_STANDIN_DB');
    if ($path === '') {
        answer(500, ['ok' => false, 'error' => 'BENCHMARKS_STANDIN_DB is not set', 'field' => null]);
    }
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('CREATE TABLE IF NOT EXISTS rows (install TEXT, contributor TEXT, tool TEXT, version INTEGER, month TEXT,
        body TEXT, business_type TEXT, region TEXT, values_json TEXT, receipt TEXT, PRIMARY KEY (install, contributor, tool, version, month))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS installs (install TEXT PRIMARY KEY, first_seen INTEGER)');

    return $pdo;
}

function canonical(mixed $value): mixed
{
    if (is_array($value) && !array_is_list($value)) {
        ksort($value, SORT_STRING);
    }

    return is_array($value) ? array_map('canonical', $value) : $value;
}

function onGrid(mixed $value, float $step, float $min, float $max): bool
{
    if (!is_int($value) && !is_float($value)) {
        return false;
    }
    $steps = $value / $step;

    return $value >= $min - 1e-9 && $value <= $max + 1e-9 && abs($steps - round($steps)) < 1e-6;
}

/** @param array<string, mixed> $obj */
function exactKeys(mixed $obj, array $keys, string $path): array
{
    if (!is_array($obj) || ($obj !== [] && array_is_list($obj))) {
        throw new Refusal(422, 'must be an object', $path);
    }
    foreach ($obj as $key => $unused) {
        if (!in_array((string) $key, $keys, true)) {
            throw new Refusal(422, 'unknown field', $path . '.' . $key);
        }
    }
    foreach ($keys as $key) {
        if (!array_key_exists($key, $obj)) {
            throw new Refusal(422, 'missing field', $path . '.' . $key);
        }
    }

    return $obj;
}

function oneOf(mixed $value, array $allowed, string $path): void
{
    if (!is_string($value) || !in_array($value, $allowed, true)) {
        throw new Refusal(422, 'must be one of ' . implode(', ', $allowed), $path);
    }
}

function grid(mixed $value, float $step, float $min, float $max, string $path, bool $nullable = false): void
{
    if ($value === null && $nullable) {
        return;
    }
    if (!onGrid($value, $step, $min, $max)) {
        throw new Refusal(422, "must be on a $step grid in [$min, $max]", $path);
    }
}

function checkValues(string $tool, mixed $values): void
{
    $p = 'contribution.values';
    if ($tool === 'fatigue.wear') {
        $v = exactKeys($values, ['source_type', 'spend_band', 'ads_band', 'wear_by_age', 'weekday_ratio', 'flags_graded_band', 'flag_precision'], $p);
        oneOf($v['source_type'], SOURCE_TYPES, "$p.source_type");
        oneOf($v['spend_band'], ['<1k', '1k-5k', '5k-25k', '25k-100k', '100k+'], "$p.spend_band");
        oneOf($v['ads_band'], ['5-9', '10-24', '25-99', '100+'], "$p.ads_band");
        $wear = exactKeys($v['wear_by_age'], ['0-6', '7-13', '14-27', '28-55', '56+'], "$p.wear_by_age");
        $any = false;
        foreach ($wear as $age => $cell) {
            if ($cell === null) {
                continue;
            }
            $any = true;
            $cell = exactKeys($cell, ['median_weekly_change', 'iqr'], "$p.wear_by_age.$age");
            grid($cell['median_weekly_change'], 0.01, -1, 1, "$p.wear_by_age.$age.median_weekly_change");
            grid($cell['iqr'], 0.01, 0, 2, "$p.wear_by_age.$age.iqr");
        }
        if (!$any) {
            throw new Refusal(422, 'every age is null', "$p.wear_by_age");
        }
        if (!is_array($v['weekday_ratio']) || !array_is_list($v['weekday_ratio']) || count($v['weekday_ratio']) !== 7) {
            throw new Refusal(422, 'must be 7 ratios', "$p.weekday_ratio");
        }
        foreach ($v['weekday_ratio'] as $i => $r) {
            grid($r, 0.01, 0, 5, "$p.weekday_ratio.$i");
        }
        if (abs(array_sum($v['weekday_ratio']) - 7) > 0.1 + 1e-9) {
            throw new Refusal(422, 'must add up to 7 +/- 0.1', "$p.weekday_ratio");
        }
        oneOf($v['flags_graded_band'], ['0', '1-9', '10-49', '50+'], "$p.flags_graded_band");
        $few = in_array($v['flags_graded_band'], ['0', '1-9'], true);
        if ($few && $v['flag_precision'] !== null) {
            throw new Refusal(422, 'must be null with fewer than 10 graded', "$p.flag_precision");
        }
        grid($v['flag_precision'], 0.05, 0, 1, "$p.flag_precision", $few);

        return;
    }
    $v = exactKeys($values, ['source_type', 'price_band', 'customers_band', 'churn_by_tenure', 'revenue_kept', 'annual_share', 'backtest_bias_band'], $p);
    oneOf($v['source_type'], SOURCE_TYPES, "$p.source_type");
    oneOf($v['price_band'], ['<20', '20-50', '50-150', '150-500', '500+'], "$p.price_band");
    oneOf($v['customers_band'], ['20-49', '50-199', '200-999', '1000+'], "$p.customers_band");
    $churn = exactKeys($v['churn_by_tenure'], ['1', '2', '3', '4-6', '7-12', '13-24'], "$p.churn_by_tenure");
    $any = false;
    foreach ($churn as $k => $c) {
        grid($c, 0.005, 0, 1, "$p.churn_by_tenure.$k", true);
        $any = $any || $c !== null;
    }
    if (!$any) {
        throw new Refusal(422, 'every tenure is null', "$p.churn_by_tenure");
    }
    $kept = exactKeys($v['revenue_kept'], ['3', '6', '12'], "$p.revenue_kept");
    foreach ($kept as $k => $r) {
        grid($r, 0.01, 0, 5, "$p.revenue_kept.$k", true);
        if ($r !== null && ($churn['1'] ?? null) == 1) {
            throw new Refusal(422, 'impossible with churn 1 at tenure 1', "$p.revenue_kept.$k");
        }
    }
    grid($v['annual_share'], 0.05, 0, 1, "$p.annual_share");
    oneOf($v['backtest_bias_band'], ['none', '<-20%', '-20..-5%', '-5..5%', '5..20%', '>20%'], "$p.backtest_bias_band");
}

function monthsAgo(string $month, int $now): int
{
    [$y, $m] = array_map('intval', explode('-', $month));

    return ((int) gmdate('Y', $now) - $y) * 12 + ((int) gmdate('n', $now) - $m);
}

function group(mixed $group, string $path): array
{
    $g = exactKeys($group, ['business_type', 'region'], $path);
    oneOf($g['business_type'], BUSINESS_TYPES, "$path.business_type");
    oneOf($g['region'], REGIONS, "$path.region");

    return $g;
}

function contributor(array $body): string
{
    $id = $body['contributor_id'] ?? null;
    if (!is_string($id) || preg_match('/^[0-9a-f]{32}$/D', $id) !== 1) {
        throw new Refusal(422, 'must be 32 hex characters', 'contributor_id');
    }

    return $id;
}

/** @return array<string, float> dotted path => number, for every numeric leaf */
function numbers(mixed $value, string $path = ''): array
{
    if (is_int($value) || is_float($value)) {
        return [$path => (float) $value];
    }
    $out = [];
    if (is_array($value)) {
        foreach ($value as $k => $v) {
            $out += numbers($v, $path === '' ? (string) $k : $path . '.' . $k);
        }
    }

    return $out;
}

function percentile(array $sorted, float $q): float
{
    $pos = ($q * (count($sorted) - 1));
    $lo = (int) floor($pos);
    $hi = (int) ceil($pos);

    return round($sorted[$lo] + ($sorted[$hi] - $sorted[$lo]) * ($pos - $lo), 4);
}

$raw = (string) file_get_contents('php://input');
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$log = (string) getenv('BENCHMARKS_STANDIN_LOG');
if ($log !== '') {
    file_put_contents($log, json_encode(['path' => $path, 'body' => $raw]) . "\n", FILE_APPEND | LOCK_EX);
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Refusal(405, 'POST only');
    }
    if (strlen($raw) > 65536) {
        throw new Refusal(413, 'body over 64KB');
    }
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        throw new Refusal(400, 'body is not a JSON object');
    }
    $identity = $body['identity'] ?? null;
    if (!is_array($identity) || !is_string($identity['api_key'] ?? null) || $identity['api_key'] === ''
        || !is_string($identity['install_hash'] ?? null) || $identity['install_hash'] === '' || !is_string($identity['p202_version'] ?? null)) {
        throw new Refusal(401, 'identity needs api_key, install_hash and p202_version', 'identity');
    }
    $install = $identity['install_hash'];
    $pdo = db();
    $now = time();
    $pdo->prepare('INSERT OR IGNORE INTO installs (install, first_seen) VALUES (?, ?)')->execute([$install, $now]);
    $endpoint = basename($path);

    if ($endpoint === 'accepted') {
        answer(200, ['ok' => true, 'tools' => array_map(static fn ($t, $v) => ['tool' => $t, 'version' => $v, 'fields' => (object) []], array_keys(TOOLS), TOOLS)]);
    }

    if ($endpoint === 'contribute') {
        $id = contributor($body);
        $c = exactKeys($body['contribution'] ?? null, ['tool', 'version', 'month', 'replaces', 'group', 'values'], 'contribution');
        if (!is_string($c['tool']) || !isset(TOOLS[$c['tool']])) {
            throw new Refusal(422, 'unknown tool', 'contribution.tool');
        }
        if ($c['version'] !== TOOLS[$c['tool']]) {
            throw new Refusal(422, 'unknown version', 'contribution.version');
        }
        if (!is_string($c['month']) || preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $c['month']) !== 1) {
            throw new Refusal(422, 'must be YYYY-MM', 'contribution.month');
        }
        $ago = monthsAgo($c['month'], $now);
        if ($ago < 1 || $ago > 25) {
            throw new Refusal(422, $ago < 1 ? 'month not complete' : 'month older than 25 months', 'contribution.month');
        }
        if (!is_bool($c['replaces'])) {
            throw new Refusal(422, 'must be true or false', 'contribution.replaces');
        }
        $g = group($c['group'], 'contribution.group');
        checkValues($c['tool'], $c['values']);
        $canonical = json_encode(canonical(['group' => $g, 'values' => $c['values']]), JSON_PRESERVE_ZERO_FRACTION);
        $stmt = $pdo->prepare('SELECT body, receipt FROM rows WHERE install = ? AND contributor = ? AND tool = ? AND version = ? AND month = ?');
        $stmt->execute([$install, $id, $c['tool'], $c['version'], $c['month']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false && $row['body'] === $canonical) {
            answer(200, ['ok' => true, 'status' => 'already_stored', 'receipt_id' => $row['receipt']]);
        }
        if ($row !== false && !$c['replaces']) {
            throw new Refusal(409, 'a different contribution is stored for ' . $c['tool'] . ' v' . $c['version'] . ' ' . $c['month'], 'contribution.month');
        }
        $receipt = 'rcpt_' . bin2hex(random_bytes(8));
        $pdo->prepare('INSERT OR REPLACE INTO rows VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            $install, $id, $c['tool'], $c['version'], $c['month'], $canonical, $g['business_type'], $g['region'], json_encode($c['values']), $receipt,
        ]);
        answer(200, ['ok' => true, 'status' => $row === false ? 'stored' : 'replaced', 'receipt_id' => $receipt]);
    }

    if ($endpoint === 'delete') {
        $id = contributor($body);
        $tool = $body['tool'] ?? null;
        if ($tool !== null && (!is_string($tool) || !isset(TOOLS[$tool]))) {
            throw new Refusal(422, 'unknown tool', 'tool');
        }
        $deleted = array_fill_keys(array_keys(TOOLS), 0);
        $pdo->beginTransaction();
        foreach (array_keys(TOOLS) as $each) {
            if ($tool !== null && $tool !== $each) {
                continue;
            }
            $stmt = $pdo->prepare('DELETE FROM rows WHERE install = ? AND contributor = ? AND tool = ?');
            $stmt->execute([$install, $id, $each]);
            $deleted[$each] = $stmt->rowCount();
        }
        $pdo->commit();
        answer(200, ['ok' => true, 'receipt_id' => 'del_' . bin2hex(random_bytes(8)), 'deleted' => $deleted, 'benchmarks_rebuilt' => 'next nightly build']);
    }

    if ($endpoint === 'read') {
        $id = contributor($body);
        $tool = $body['tool'] ?? null;
        if (!is_string($tool) || !isset(TOOLS[$tool])) {
            throw new Refusal(422, 'unknown tool', 'tool');
        }
        if (($body['version'] ?? null) !== TOOLS[$tool]) {
            throw new Refusal(422, 'unknown version', 'version');
        }
        $g = group($body['group'] ?? null, 'group');
        $first = $pdo->prepare('SELECT first_seen FROM installs WHERE install = ?');
        $first->execute([$install]);
        $grace = (int) (getenv('BENCHMARKS_STANDIN_GRACE') === false ? 60 : getenv('BENCHMARKS_STANDIN_GRACE'));
        $isNew = $now - (int) $first->fetchColumn() < $grace * 86400;
        $mine = $pdo->prepare('SELECT month FROM rows WHERE install = ? AND contributor = ? AND tool = ?');
        $mine->execute([$install, $id, $tool]);
        $recent = false;
        foreach ($mine->fetchAll(PDO::FETCH_COLUMN) as $month) {
            $recent = $recent || (monthsAgo((string) $month, $now) >= 1 && monthsAgo((string) $month, $now) <= 2);
        }
        if (!$recent && !$isNew) {
            throw new Refusal(403, 'contribute to read');
        }
        $min = (int) (getenv('BENCHMARKS_STANDIN_MIN') ?: 20);
        $levels = [
            'business_type+region' => ['business_type = ? AND region = ?', [$g['business_type'], $g['region']], $g],
            'business_type' => ['business_type = ?', [$g['business_type']], ['business_type' => $g['business_type']]],
            'all' => ['1 = 1', [], (object) []],
        ];
        foreach ($levels as $level => [$where, $args, $shown]) {
            $stmt = $pdo->prepare("SELECT install, contributor, values_json FROM rows WHERE tool = ? AND $where");
            $stmt->execute([$tool, ...$args]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $installs = count(array_unique(array_column($rows, 'install')));
            if (count(array_unique(array_map(static fn ($r) => $r['install'] . $r['contributor'], $rows))) < $min) {
                continue;
            }
            $series = [];
            foreach ($rows as $r) {
                foreach (numbers(json_decode($r['values_json'], true)) as $leaf => $n) {
                    $series[$leaf][] = $n;
                }
            }
            $stats = [];
            foreach ($series as $leaf => $list) {
                sort($list);
                $stats[$leaf] = ['p25' => percentile($list, 0.25), 'p50' => percentile($list, 0.5), 'p75' => percentile($list, 0.75),
                    'spread' => round(percentile($list, 0.75) - percentile($list, 0.25), 4)];
            }
            answer(200, ['ok' => true, 'benchmark' => [
                'tool' => $tool, 'version' => TOOLS[$tool], 'group_level' => $level, 'group' => $shown,
                'installs_band' => $installs < 50 ? '20-49' : ($installs < 100 ? '50-99' : ($installs < 250 ? '100-249' : '250+')),
                'built_at' => gmdate('Y-m-d\TH:00:00\Z', $now), 'noise' => ['mechanism' => 'laplace', 'epsilon' => 1.0], 'stats' => $stats,
            ]]);
        }
        throw new Refusal(404, 'no group level has enough contributors yet');
    }

    throw new Refusal(404, 'no such endpoint: ' . $path);
} catch (Refusal $r) {
    answer($r->status, ['ok' => false, 'error' => $r->getMessage(), 'field' => $r->field]);
}
