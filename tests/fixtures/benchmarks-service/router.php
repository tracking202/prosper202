<?php

declare(strict_types=1);

/*
 * A local stand-in for the shared benchmarks service, built from the wire
 * contract (v2) alone: it shares no code with the install's builder, so a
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
 *   BENCHMARKS_STANDIN_MIN    owners a level needs before a field is published there (default 20)
 *   BENCHMARKS_STANDIN_GRACE  days a new install may read without contributing (default 60)
 *
 * Its authentication answers as messaging.auth does, with "code" (contract receiver note 9):
 *   key_invalid 401 for a blank key or one in BENCHMARKS_STANDIN_INVALID_KEYS; install_hash_invalid 401
 *   for a missing, empty or over-70-character install hash; auth_unavailable 503 while
 *   BENCHMARKS_STANDIN_AUTH_DOWN is set; install_blocked 403 for an install hash in
 *   BENCHMARKS_STANDIN_BLOCKED_INSTALLS; install_bound_elsewhere 403 for a key in
 *   BENCHMARKS_STANDIN_UNBOUND_KEYS (all comma-separated lists). BENCHMARKS_STANDIN_NO_CODES set
 *   answers as a service from before the codes: the same refusals without "code".
 *
 * It publishes the plain percentiles of what it holds for the open period,
 * without the noise, probation, budget ledger or period-close builds the real
 * service has: it is for the install's side of the path, not for the
 * statistics or the privacy.
 */

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

const TOOLS = [
    'fatigue.wear' => 1,
    'payback.lifetime' => 1,
];
const SOURCE_TYPES = ['search', 'social', 'native', 'display', 'video', 'other'];
/** Each tool's own group fields and their allowed values. */
const GROUP_FIELDS = [
    'fatigue.wear' => ['source_type' => SOURCE_TYPES],
    'payback.lifetime' => ['source_type' => SOURCE_TYPES, 'price_band' => ['<50', '50-200', '200+']],
];
/** Each tool's published numeric fields (the contract's F). */
const STAT_FIELDS = [
    'fatigue.wear' => ['wear_by_age.0-13', 'wear_by_age.14-41', 'wear_by_age.42+'],
    'payback.lifetime' => ['churn.1', 'churn.2-3', 'churn.4-12', 'revenue_kept_12'],
];
const PUBLISHED = 'Releases already published stay as they are; they are differentially private, and your rows are not in the next one.';
const BUSINESS_TYPES = ['ecommerce', 'subscription_software', 'lead_generation', 'mobile_app', 'info_products', 'local_services', 'agency', 'other'];
const REGIONS = ['north_america', 'europe', 'latin_america', 'asia_pacific', 'middle_east_africa', 'global'];

final class Refusal extends Exception
{
    public function __construct(
        public readonly int $status,
        string $words,
        public readonly ?string $field = null,
        public readonly ?string $authCode = null
    ) {
        parent::__construct($words);
    }
}

/** A refusal by the authentication: "code" unless BENCHMARKS_STANDIN_NO_CODES is set. */
function authRefusal(int $status, string $words, string $code): Refusal
{
    return new Refusal($status, $words, null, (string) getenv('BENCHMARKS_STANDIN_NO_CODES') !== '' ? null : $code);
}

/** @return list<string> */
function listed(string $name): array
{
    return array_values(array_filter(explode(',', (string) getenv($name)), static fn (string $k): bool => $k !== ''));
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
    $pdo->exec('CREATE TABLE IF NOT EXISTS rows (install TEXT, owner TEXT, contributor TEXT, tool TEXT, version INTEGER, period TEXT,
        body TEXT, group_json TEXT, values_json TEXT, receipt TEXT, PRIMARY KEY (install, contributor, tool, version, period))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS installs (install TEXT PRIMARY KEY, first_seen INTEGER)');

    return $pdo;
}

function canonical(mixed $value): string
{
    if (is_float($value)) {
        $number = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');

        return $number === '-0' ? '0' : $number;
    }
    if (is_array($value)) {
        if (array_is_list($value)) {
            return '[' . implode(',', array_map('canonical', $value)) . ']';
        }
        ksort($value, SORT_STRING);
        $parts = [];
        foreach ($value as $key => $item) {
            $parts[] = canonical((string) $key) . ':' . canonical($item);
        }

        return '{' . implode(',', $parts) . '}';
    }

    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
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
            throw new Refusal(422, 'unknown field', ltrim($path . '.' . $key, '.'));
        }
    }
    foreach ($keys as $key) {
        if (!array_key_exists($key, $obj)) {
            throw new Refusal(422, 'missing field', ltrim($path . '.' . $key, '.'));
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
        $v = exactKeys($values, ['wear_by_age'], $p);
        $wear = exactKeys($v['wear_by_age'], ['0-13', '14-41', '42+'], "$p.wear_by_age");
        $any = false;
        foreach ($wear as $age => $change) {
            grid($change, 0.02, -0.40, 0.20, "$p.wear_by_age.$age", true);
            $any = $any || $change !== null;
        }
        if (!$any) {
            throw new Refusal(422, 'every age is null', "$p.wear_by_age");
        }

        return;
    }
    $v = exactKeys($values, ['churn', 'revenue_kept_12'], $p);
    $churn = exactKeys($v['churn'], ['1', '2-3', '4-12'], "$p.churn");
    $any = false;
    foreach ($churn as $k => $c) {
        grid($c, 0.01, 0, 0.60, "$p.churn.$k", true);
        $any = $any || $c !== null;
    }
    grid($v['revenue_kept_12'], 0.05, 0, 3, "$p.revenue_kept_12", true);
    if (!$any && $v['revenue_kept_12'] === null) {
        throw new Refusal(422, 'every churn value and revenue_kept_12 are null; send nothing instead', "$p.churn");
    }
    if ($churn['1'] !== null && $churn['1'] >= 0.60 - 1e-9 && $v['revenue_kept_12'] !== null && $v['revenue_kept_12'] > 1 + 1e-9) {
        throw new Refusal(422, 'impossible with churn 1 at 0.60', "$p.revenue_kept_12");
    }
}

function period(int $now): string
{
    return gmdate('Y', $now) . '-H' . ((int) gmdate('n', $now) <= 6 ? '1' : '2');
}

function previousPeriod(string $period): string
{
    [$y, $h] = [(int) substr($period, 0, 4), substr($period, 6)];

    return $h === '2' ? "$y-H1" : ($y - 1) . '-H2';
}

function group(string $tool, mixed $group, string $path): array
{
    $fields = GROUP_FIELDS[$tool];
    $g = exactKeys($group, ['business_type', 'region', ...array_keys($fields)], $path);
    oneOf($g['business_type'], BUSINESS_TYPES, "$path.business_type");
    oneOf($g['region'], REGIONS, "$path.region");
    foreach ($fields as $name => $allowed) {
        oneOf($g[$name], $allowed, "$path.$name");
    }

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

function ownersBand(int $owners): string
{
    return $owners >= 1000 ? '1000+' : ($owners >= 300 ? '300-999' : ($owners >= 150 ? '150-299' : '1-149'));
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
    if (!is_array($identity) || !is_string($identity['api_key'] ?? null) || trim($identity['api_key']) === '') {
        throw authRefusal(401, 'invalid api key', 'key_invalid');
    }
    if (!is_string($identity['install_hash'] ?? null) || $identity['install_hash'] === '' || strlen($identity['install_hash']) > 70) {
        throw authRefusal(401, 'invalid install hash', 'install_hash_invalid');
    }
    if ((string) getenv('BENCHMARKS_STANDIN_AUTH_DOWN') !== '') {
        throw authRefusal(503, 'service temporarily unavailable', 'auth_unavailable');
    }
    if (in_array($identity['api_key'], listed('BENCHMARKS_STANDIN_INVALID_KEYS'), true)) {
        throw authRefusal(401, 'invalid api key', 'key_invalid');
    }
    if (in_array($identity['install_hash'], listed('BENCHMARKS_STANDIN_BLOCKED_INSTALLS'), true)) {
        throw authRefusal(403, 'install is blocked', 'install_blocked');
    }
    if (in_array($identity['api_key'], listed('BENCHMARKS_STANDIN_UNBOUND_KEYS'), true)) {
        throw authRefusal(403, 'install is bound to a different account', 'install_bound_elsewhere');
    }
    if (!is_string($identity['p202_version'] ?? null)) {
        throw new Refusal(422, 'identity.p202_version must be a string', 'identity.p202_version');
    }
    $install = $identity['install_hash'];
    $pdo = db();
    $now = time();
    $pdo->prepare('INSERT OR IGNORE INTO installs (install, first_seen) VALUES (?, ?)')->execute([$install, $now]);
    $endpoint = basename($path);

    $owner = $identity['api_key'];

    $responseFile = (string) getenv('BENCHMARKS_STANDIN_RESPONSE_FILE');
    if ($responseFile !== '') {
        $responsesJson = file_get_contents($responseFile);
        if ($responsesJson === false) {
            throw new RuntimeException('could not read the stand-in response file');
        }
        $responses = json_decode($responsesJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($responses)) {
            throw new RuntimeException('the stand-in response file must contain an object');
        }
        if (array_key_exists($endpoint, $responses)) {
            if (!is_array($responses[$endpoint])) {
                throw new RuntimeException('the stand-in response body must be an object');
            }
            answer(200, $responses[$endpoint]);
        }
    }

    if ($endpoint === 'accepted') {
        answer(200, ['ok' => true, 'privacy' => ['epsilon_release' => 1.0, 'releases_per_year' => 2],
            'tools' => array_map(static fn ($t, $v) => ['tool' => $t, 'version' => $v, 'fields' => STAT_FIELDS[$t]], array_keys(TOOLS), TOOLS)]);
    }

    if ($endpoint === 'contribute') {
        $id = contributor($body);
        exactKeys($body, ['identity', 'contributor_id', 'contribution'], '');
        if (
            is_array($body['contribution']) && ($body['contribution'] === [] || !array_is_list($body['contribution']))
            && !array_key_exists('replaces', $body['contribution'])
        ) {
            $body['contribution']['replaces'] = false;
        }
        $c = exactKeys($body['contribution'] ?? null, ['tool', 'version', 'period', 'encoding', 'replaces', 'group', 'values'], 'contribution');
        if (!is_string($c['tool']) || !isset(TOOLS[$c['tool']])) {
            throw new Refusal(422, 'unknown tool', 'contribution.tool');
        }
        if ($c['version'] !== TOOLS[$c['tool']]) {
            throw new Refusal(422, 'unknown version', 'contribution.version');
        }
        if ($c['period'] !== period($now)) {
            throw new Refusal(422, 'must be the open period, ' . period($now), 'contribution.period');
        }
        if ($c['encoding'] !== 'plain-v1') {
            throw new Refusal(422, 'must be plain-v1', 'contribution.encoding');
        }
        if (!is_bool($c['replaces'])) {
            throw new Refusal(422, 'must be true or false', 'contribution.replaces');
        }
        $g = group($c['tool'], $c['group'], 'contribution.group');
        checkValues($c['tool'], $c['values']);
        $canonical = canonical(['group' => $g, 'values' => $c['values']]);
        $ack = [
            'tool' => $c['tool'], 'version' => $c['version'], 'period' => $c['period'],
            'sha256' => hash('sha256', $canonical),
        ];
        $stmt = $pdo->prepare(
            'SELECT body FROM rows'
                . ' WHERE install = ? AND contributor = ? AND tool = ? AND version = ? AND period = ?'
        );
        $stmt->execute([$install, $id, $c['tool'], $c['version'], $c['period']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false && $row['body'] === $canonical) {
            $pdo->prepare(
                'UPDATE rows SET owner = ?'
                    . ' WHERE install = ? AND contributor = ? AND tool = ? AND version = ? AND period = ?'
            )->execute([$owner, $install, $id, $c['tool'], $c['version'], $c['period']]);
            answer(200, ['ok' => true, 'status' => 'already_stored'] + $ack);
        }
        if ($row !== false && !$c['replaces']) {
            throw new Refusal(
                409,
                'a different contribution is already stored for ' . $c['tool'] . ' version ' . $c['version']
                    . ', period ' . $c['period'] . ', for this contributor; send replaces: true to replace it',
                'contribution.replaces'
            );
        }
        $pdo->prepare('INSERT OR REPLACE INTO rows VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            $install, $owner, $id, $c['tool'], $c['version'], $c['period'],
            $canonical, json_encode($g), json_encode($c['values'], JSON_PRESERVE_ZERO_FRACTION), null,
        ]);
        answer(200, ['ok' => true, 'status' => $row === false ? 'stored' : 'replaced'] + $ack);
    }

    if ($endpoint === 'delete') {
        $id = contributor($body);
        exactKeys($body, ['identity', 'contributor_id', 'tool'], '');
        $tool = $body['tool'];
        if ($tool !== null && (!is_string($tool) || !isset(TOOLS[$tool]))) {
            throw new Refusal(422, 'unknown tool', 'tool');
        }
        $tools = $tool === null ? array_keys(TOOLS) : [$tool];
        $deleted = [];
        $pdo->beginTransaction();
        foreach ($tools as $each) {
            $stmt = $pdo->prepare('DELETE FROM rows WHERE install = ? AND contributor = ? AND tool = ?');
            $stmt->execute([$install, $id, $each]);
            $deleted[$each] = $stmt->rowCount();
        }
        $pdo->commit();
        answer(200, [
            'ok' => true, 'receipt_id' => bin2hex(random_bytes(16)),
            'deleted' => (object) $deleted, 'published' => PUBLISHED,
        ]);
    }

    if ($endpoint === 'read') {
        $id = contributor($body);
        exactKeys($body, ['identity', 'contributor_id', 'tool', 'version', 'group'], '');
        $tool = $body['tool'];
        if (!is_string($tool) || !isset(TOOLS[$tool])) {
            throw new Refusal(422, 'unknown tool', 'tool');
        }
        if ($body['version'] !== TOOLS[$tool]) {
            throw new Refusal(422, 'unknown version', 'version');
        }
        $g = group($tool, $body['group'], 'group');
        $first = $pdo->prepare('SELECT first_seen FROM installs WHERE install = ?');
        $first->execute([$install]);
        $grace = (int) (getenv('BENCHMARKS_STANDIN_GRACE') === false ? 60 : getenv('BENCHMARKS_STANDIN_GRACE'));
        $isNew = $now - (int) $first->fetchColumn() < $grace * 86400;
        $mine = $pdo->prepare('SELECT COUNT(*) FROM rows WHERE install = ? AND contributor = ? AND tool = ? AND period IN (?, ?)');
        $mine->execute([$install, $id, $tool, period($now), previousPeriod(period($now))]);
        if ((int) $mine->fetchColumn() === 0 && !$isNew) {
            throw new Refusal(403, 'contribute to read');
        }
        $min = (int) (getenv('BENCHMARKS_STANDIN_MIN') ?: 20);
        $stmt = $pdo->prepare('SELECT owner, group_json, values_json FROM rows WHERE tool = ? AND version = ? AND period = ?');
        $stmt->execute([$tool, TOOLS[$tool], period($now)]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $levels = [
            'cell' => static fn (array $rg): bool => $rg == $g,
            'business_type' => static fn (array $rg): bool => $rg['business_type'] === $g['business_type'],
            'all' => static fn (array $rg): bool => true,
        ];
        foreach ($levels as $level => $in) {
            // One vote per owner: the first of its rows at this level.
            $byOwner = [];
            foreach ($rows as $r) {
                if ($in(json_decode($r['group_json'], true)) && !isset($byOwner[$r['owner']])) {
                    $byOwner[$r['owner']] = numbers(json_decode($r['values_json'], true));
                }
            }
            $stats = [];
            $any = false;
            foreach (STAT_FIELDS[$tool] as $field) {
                $list = array_values(array_filter(array_map(static fn ($n) => $n[$field] ?? null, $byOwner), static fn ($x) => $x !== null));
                if (count($list) < $min) {
                    $stats[$field] = null;
                    continue;
                }
                sort($list);
                $any = true;
                $stats[$field] = ['p25' => percentile($list, 0.25), 'p50' => percentile($list, 0.5), 'p75' => percentile($list, 0.75)];
            }
            if (!$any) {
                continue;
            }
            $shown = $level === 'cell' ? $g : ($level === 'business_type' ? ['business_type' => $g['business_type']] : (object) []);
            answer(200, ['ok' => true, 'benchmark' => [
                'tool' => $tool, 'version' => TOOLS[$tool], 'period' => period($now), 'group_level' => $level, 'group' => $shown,
                'owners_band' => ownersBand(count($byOwner)), 'built_at' => gmdate('Y-m-d\TH:00:00\Z', $now),
                'privacy' => ['mechanism' => 'laplace', 'epsilon' => 1.0, 'releases_per_year' => 2], 'stats' => $stats,
            ]]);
        }
        throw new Refusal(404, 'nothing published for this group yet');
    }

    throw new Refusal(404, 'no such endpoint: ' . $path);
} catch (Refusal $r) {
    answer($r->status, ['ok' => false, 'error' => $r->getMessage(), 'field' => $r->field] + ($r->authCode === null ? [] : ['code' => $r->authCode]));
}
