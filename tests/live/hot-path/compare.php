<?php

declare(strict_types=1);

namespace HotPath;

/**
 * One tree's side of a replay: the visitors' cookies, the clicks it recorded,
 * and its answers and writes with the click ids taken out, so that two trees
 * that number their clicks differently still compare equal.
 */
final class Side
{
    public readonly Clock $clock;
    private int $journal = 0;
    private int $logged = 0;
    /** @var array<int, array<string, string>> */
    private array $cookies = [];
    /** @var list<string> the click ids in the order the counter gave them out */
    public array $clicks = [];
    /** @var array<string, string> click id => public id */
    private array $publicIds = [];
    /** @var array<string, string> what an id is written as in a comparison */
    private array $names = [];
    /** @var array<string, string> table => the column that numbers its rows */
    private array $numbered;

    public function __construct(public readonly Tree $tree)
    {
        $this->clock = $tree->freeze();
        $tree->install();
        $tree->serve();
        $this->numbered = $tree->numbered();
    }

    /**
     * @param array{method: string, target: string, headers: array<string, string>, body: string, visitor: int} $request
     * @param list<string> $clicks those a request may name: the base's, for both sides
     */
    public function send(Flight $flight, string $key, array $request, array $clicks): void
    {
        $fill = fn (string $text): string => (string) preg_replace_callback('/\{(click|pci):(\d+)\}/', function (array $m) use ($clicks): string {
            $id = $clicks[(int) $m[2] - 1] ?? '0';

            return $m[1] === 'click' ? $id : ($this->publicIds[$id] ?? '0');
        }, $text);
        $headers = $request['headers'];
        $jar = $this->cookies[$request['visitor']] ?? [];
        if ($jar !== []) {
            $headers['Cookie'] = implode('; ', array_map(static fn (string $n, string $v): string => "$n=$v", array_keys($jar), $jar));
        }
        $flight->send($key, $this->tree->port(), wire($request['method'], $fill($request['target']), $headers, $fill($request['body'])));
    }

    /**
     * What the request left: the answer, and each table's net change (a row
     * written and rewritten in one request counts as it ended), named.
     *
     * @return array{answer: array<string, string>, rows: array<string, list<array<string, ?string>>>, log: string, wrote: list<string>, last: array<string, int>}
     */
    public function read(Answer $answer, int $visitor, int $request): array
    {
        $written = $this->tree->journalSince($this->journal);
        $last = [];
        $made = 0;
        foreach ($written as ['table' => $table, 'new' => $new]) {
            if ($new !== null && isset($this->numbered[$table])) {
                $last[$table] = max($last[$table] ?? 0, (int) $new[$this->numbered[$table]]);
            }
            if ($table === '202_clicks_counter' && $new !== null) {
                $this->clicks[] = $new['click_id'];
                $this->names[$new['click_id']] = "click#$request" . (++$made > 1 ? ".$made" : '');
            } elseif ($table === '202_clicks_record' && $new !== null && strlen((string) $new['click_id_public']) > 6) {
                $this->publicIds[$new['click_id']] = $new['click_id_public'];
                $this->names[$new['click_id_public']] = 'pci of ' . ($this->names[$new['click_id']] ?? $new['click_id']);
            }
        }
        $rows = $net = [];
        foreach ($written as ['table' => $table, 'old' => $old, 'new' => $new]) {
            foreach ([['-', $old], ['+', $new]] as [$sign, $row]) {
                if ($row !== null) {
                    $row = $this->nameRow($row);
                    $key = $table . "\0" . serialize($row);
                    $rows[$key] = $row;
                    $net[$key] = ($net[$key] ?? 0) + ($sign === '+' ? 1 : -1);
                }
            }
        }
        $changed = [];
        foreach ($net as $key => $count) {
            $table = (string) strstr($key, "\0", true);
            for ($i = abs($count); $i > 0; $i--) {
                $changed[$table . ($count > 0 ? '' : ' (removed)')][] = $rows[$key];
            }
        }
        ksort($changed);

        $said = ['status' => (string) $answer->status, 'body' => $this->name($answer->body)];
        foreach ($answer->headers as [$name, $value]) {
            if ($name === 'set-cookie') {
                $name = 'cookie:' . strstr($value, '=', true);
            }
            if (!in_array($name, ['date', 'connection', 'host'], true)) {
                $said[$name] = ($said[$name] ?? '') . $this->name($value) . "\n";
            }
        }
        $this->keepCookies($answer, $visitor);
        clearstatcache();
        $log = is_file($this->tree->log) ? (string) file_get_contents($this->tree->log, offset: $this->logged) : '';
        $this->logged += strlen($log);

        return ['answer' => $said, 'rows' => $changed, 'wrote' => array_keys($changed), 'last' => $last,
            // Not where in the code: a line moves without the behaviour moving.
            'log' => (string) preg_replace(['/^\[[^\]]*\] /m', '/( on line |\.php:|:)\d+/'], '', $this->name($log))];
    }

    private function keepCookies(Answer $answer, int $visitor): void
    {
        foreach ($answer->cookies() as $name => $rest) {
            $value = explode(';', $rest)[0];
            if ($value === '' || $value === 'deleted') {
                unset($this->cookies[$visitor][$name]);
            } else {
                $this->cookies[$visitor][$name] = $value;
            }
        }
        // The landing page's script sets these two itself.
        foreach (['tracking202subid' => '/var subid ="(\d+)"/', 'tracking202pci' => '/var pci = "(\d+)"/'] as $name => $pattern) {
            if (preg_match($pattern, $answer->body, $m) === 1) {
                $this->cookies[$visitor][$name] = $m[1];
            }
        }
    }

    public function name(string $text): string
    {
        $text = str_replace($this->tree->dir, '<tree>', $text);
        // Where a failure was thrown, as 202_mysql_errors keeps it: the line moves with any edit above it, as in the log.
        $text = (string) preg_replace('/\Auncaught at ([\w.-]+\.php):\d+\z/', 'uncaught at $1', $text);

        return (string) preg_replace_callback('/(?<!\d)\d{7,20}(?!\d)/', fn (array $m): string => $this->names[$m[0]] ?? $m[0], $text);
    }

    /** @param array<string, ?string> $row @return array<string, ?string> */
    public function nameRow(array $row): array
    {
        return array_map(fn (?string $v): ?string => $v === null ? null : $this->name($v), $row);
    }

    /** @return array<string, array<string, int>> every table's rows as they stand, by hash, with how often each is there */
    public function everything(): array
    {
        $all = [];
        foreach ($this->tree->columns() as $table => $columns) {
            $select = implode(', ', array_map(static fn (array $c): string => preg_match('/binary|blob|bit/', $c['type'])
                ? "HEX(`{$c['name']}`) AS `{$c['name']}`" : "CONVERT(`{$c['name']}` USING utf8mb4) AS `{$c['name']}`", $columns));
            $all[$table] = [];
            foreach ($this->tree->db()->query("SELECT $select FROM `$table`", MYSQLI_USE_RESULT) as $row) {
                $hash = md5(serialize($this->nameRow($row)));
                $all[$table][$hash] = ($all[$table][$hash] ?? 0) + 1;
            }
            ksort($all[$table]);
        }

        return $all;
    }
}

/** The differences between two trees' answers to one stream of requests. */
final class Replay
{
    /** @var array<string, array{count: int, first: string, allowed: ?string}> "script field" => ... */
    public array $differences = [];
    /** @var array<string, array{requests: int, wrote: int, statuses: array<int, int>, tables: array<string, true>}> */
    public array $coverage = [];
    /** @var array<string, int> */
    public array $logs = [];
    public int $requests = 0;
    public int $differing = 0;
    private int $now = EPOCH;
    /** @var array<string, array<string, int>> side => table => the highest number it gave a row */
    private array $last = ['base' => [], 'candidate' => []];

    /** @param array<string, string> $allowed "script field" => reason */
    public function __construct(
        private readonly Side $base,
        private readonly Side $candidate,
        private readonly Traffic $traffic,
        private readonly array $allowed = [],
        private readonly ?string $details = null,
    ) {
    }

    /** @param (callable(int): ?string)|null $script what the Nth request is for; the mix's when null */
    public function run(int $requests, ?callable $script = null, ?callable $progress = null): void
    {
        for ($i = 0; $i < $requests; $i++) {
            $this->one($this->traffic->next(count($this->base->clicks), $script === null ? null : $script($i)));
            if ($progress !== null) {
                $progress($i + 1);
            }
        }
    }

    /** @param array{script: string, method: string, target: string, headers: array<string, string>, body: string, visitor: int} $request */
    private function one(array $request): void
    {
        $this->requests++;
        $this->now += $this->traffic->step();
        $flight = new Flight();
        foreach (['base' => $this->base, 'candidate' => $this->candidate] as $key => $side) {
            $side->clock->set($this->now, crc32("request $this->requests"));
            $side->send($flight, $key, $request, $this->base->clicks);
        }
        $flight->wait(60);
        $read = [];
        foreach (['base' => $this->base, 'candidate' => $this->candidate] as $key => $side) {
            $answer = $flight->answers[$key] ?? null;
            if ($answer === null) {
                throw new CannotRun("the $key gave no answer to request $this->requests, {$request['target']}: " . $side->tree->tail($side->tree->log));
            }
            $read[$key] = $side->read($answer, $request['visitor'], $this->requests);
            foreach ($read[$key]['last'] as $table => $number) {
                $this->last[$key][$table] = max($number, $this->last[$key][$table] ?? 0);
            }
        }
        $this->keepInStep(array_keys($read['base']['last'] + $read['candidate']['last']));
        $this->cover($request['script'], $read['base']);

        $found = self::compare($read['base'], $read['candidate']);
        foreach ($found as $field => [$was, $is]) {
            $this->note($request['script'], $field, sprintf(
                "request %d: %s %s\n      base      %s\n      candidate %s",
                $this->requests,
                $request['method'],
                self::short($request['target'] . ($request['body'] === '' ? '' : ' body ' . $request['body']), 220),
                self::short($was),
                self::short($is)
            ));
        }
        if ($found !== []) {
            $this->differing++;
            if ($this->details !== null) {
                file_put_contents($this->details, json_encode(['request' => $this->requests, 'at' => $this->now] + $request
                    + ['differences' => $found], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
            }
        }
        if ($read['base']['log'] !== $read['candidate']['log']) {
            $this->logs[$request['script']] = ($this->logs[$request['script']] ?? 0) + 1;
        }
    }

    /**
     * One side storing a row the other does not would shift the number of every
     * row after it, and with it every answer that names one. The next row is
     * numbered alike on both sides again.
     *
     * @param list<string> $tables
     */
    private function keepInStep(array $tables): void
    {
        foreach ($tables as $table) {
            $base = $this->last['base'][$table] ?? 0;
            $candidate = $this->last['candidate'][$table] ?? 0;
            if ($base !== $candidate) {
                $highest = max($base, $candidate);
                $this->base->tree->numberFrom($table, $highest + 1);
                $this->candidate->tree->numberFrom($table, $highest + 1);
                $this->last['base'][$table] = $this->last['candidate'][$table] = $highest;
            }
        }
    }

    private function note(string $script, string $field, string $first): void
    {
        $key = "$script $field";
        $this->differences[$key] ??= ['count' => 0, 'first' => $first, 'allowed' => $this->allowed[$key] ?? $this->allowed["* $field"] ?? null];
        $this->differences[$key]['count']++;
    }

    private static function short(string $text, int $length = 400): string
    {
        $text = (string) json_encode(rtrim($text, "\n"), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return strlen($text) > $length ? substr($text, 0, $length) . '…' : $text;
    }

    private function cover(string $script, array $read): void
    {
        $seen = &$this->coverage[$script];
        $seen ??= ['requests' => 0, 'wrote' => 0, 'statuses' => [], 'tables' => []];
        $seen['requests']++;
        $seen['wrote'] += $read['wrote'] === [] ? 0 : 1;
        $status = (int) $read['answer']['status'];
        $seen['statuses'][$status] = ($seen['statuses'][$status] ?? 0) + 1;
        foreach ($read['wrote'] as $table) {
            $seen['tables'][str_replace(' (removed)', '', $table)] = true;
        }
    }

    /** @return array<string, array{string, string}> field => the base's and the candidate's */
    public static function compare(array $base, array $candidate): array
    {
        $found = [];
        foreach (array_keys($base['answer'] + $candidate['answer']) as $field) {
            $was = $base['answer'][$field] ?? '(none)';
            $is = $candidate['answer'][$field] ?? '(none)';
            if ($was !== $is) {
                // From where the two part, so a long page shows the change.
                $same = strlen((string) (preg_match('/^\0*/', $was ^ $is, $m) === 1 ? $m[0] : ''));
                $from = $field === 'body' ? max(0, $same - 40) : 0;
                $found[$field] = [substr($was, $from), substr($is, $from)];
            }
        }
        foreach (array_keys($base['rows'] + $candidate['rows']) as $table) {
            foreach (self::pairs($base['rows'][$table] ?? [], $candidate['rows'][$table] ?? []) as [$was, $is]) {
                if ($was === null || $is === null) {
                    $row = (string) json_encode($was ?? $is, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                    $found["$table row"] = [$was === null ? '(none)' : $row, $is === null ? '(none)' : $row];
                    continue;
                }
                foreach (array_keys($was + $is) as $column) {
                    $a = $was[$column] ?? null;
                    $b = $is[$column] ?? null;
                    if ($a !== $b || array_key_exists($column, $was) !== array_key_exists($column, $is)) {
                        $found["$table.$column"] = [$a ?? 'NULL', $b ?? 'NULL'];
                    }
                }
            }
        }

        return $found;
    }

    /** The rows only one side has, each with the other side's row that is most like it. */
    private static function pairs(array $base, array $candidate): array
    {
        foreach ($base as $i => $row) {
            $j = array_search($row, $candidate, true);
            if ($j !== false) {
                unset($base[$i], $candidate[$j]);
            }
        }
        $pairs = [];
        foreach ($base as $row) {
            $best = null;
            $fewest = PHP_INT_MAX;
            foreach ($candidate as $j => $other) {
                $apart = count(array_diff_assoc(array_map('strval', $row), array_map('strval', $other)));
                if ($apart < $fewest) {
                    [$best, $fewest] = [$j, $apart];
                }
            }
            $pairs[] = [$row, $best === null ? null : $candidate[$best]];
            if ($best !== null) {
                unset($candidate[$best]);
            }
        }
        foreach ($candidate as $row) {
            $pairs[] = [null, $row];
        }

        return $pairs;
    }

    /**
     * The two databases as they ended, whole: what the journal's triggers
     * could not see would show here.
     */
    public function compareWhatIsStored(): void
    {
        $base = $this->base->everything();
        $candidate = $this->candidate->everything();
        foreach (array_keys($base + $candidate) as $table) {
            if (($base[$table] ?? null) !== ($candidate[$table] ?? null)) {
                $count = static fn (?array $rows): string => $rows === null ? 'no such table' : array_sum($rows) . ' rows';
                $only = count(array_diff_key($base[$table] ?? [], $candidate[$table] ?? []));
                $this->note('(at the end)', $table, "$only rows of the base's are not in the candidate's\n      base      "
                    . $count($base[$table] ?? null) . "\n      candidate " . $count($candidate[$table] ?? null));
            }
        }
    }

    /** @return array<string, array{count: int, first: string, allowed: ?string}> those nobody declared */
    public function undeclared(): array
    {
        return array_filter($this->differences, static fn (array $d): bool => $d['allowed'] === null);
    }
}
