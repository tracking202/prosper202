<?php

declare(strict_types=1);

/**
 * PHP killed in the middle of its writes, with other requests in flight, and
 * what it left. Run by tests/live/hot-path.sh; tests/live/README.md says what
 * it shows and what it cannot.
 *
 *   php kill.php --candidate=DIR|REF [--at-once=N] [--random=N] [--act=NAME] [--prove]
 *
 * 0: every group of rows was whole or absent. 1: one was not. 2: it did not run.
 */

namespace HotPath;

// A checkout served as the web root serves tests/ too (TestScriptsAreNotServedTest).
if (\PHP_SAPI !== 'cli') {
    \http_response_code(404);
    exit;
}

require __DIR__ . '/lib.php';
require __DIR__ . '/traffic.php';

/** One request in the making: what it asks, and the click it is about when that exists already. */
final class Shot
{
    public function __construct(public readonly string $wire, public readonly int $click = 0)
    {
    }
}

final class KillTest
{
    /** Written together or not at all. "TABLE change" is an UPDATE of a row that was there. */
    private const CLICK = ['202_clicks', '202_clicks_spy', '202_click_consent_refusals', '202_clicks_advance', '202_clicks_tracking',
        '202_clicks_variable', '202_google', '202_clicks_ad_ids', '202_clicks_rotator', '202_clicks_record', '202_clicks_site',
        '202_click_latest_visits'];
    private const EXIT = ['202_clicks change', '202_clicks_spy change', '202_clicks_record change', '202_clicks_site change'];
    private const CONVERSION = ['202_conversion_logs', '202_revenue_events', '202_revenue_line_items', '202_customers change',
        '202_clicks_tracking change', '202_notification_pending', '202_clicks change', '202_clicks_spy change', '202_attribution_pending',
        '202_identity_conversion_pending'];

    /** Written after the group is committed, each on its own: what a killed request can leave out. */
    private const AFTER = [
        '202_clicks_filter_reason' => 'why the click was filtered',
        '202_clicks_publisher' => 'the publisher credited with the click',
        '202_click_request_flags' => 'the request flags the bot report reads',
        '202_landing_page_last_seen' => 'when the landing page last recorded a click',
        '202_dataengine' => 'the click\'s row in the reports',
        '202_dataengine change' => 'the click\'s new value in the reports',
        '202_cpa_trackers' => 'the cost per action the click is charged at',
        '202_inbound_log' => 'the postback\'s entry in the inbound log',
    ];

    /** Shared rows a click only names: one that no click names is harmless. */
    private const LOOKUPS = '/^202_(keywords|tracking_c[1-4]|custom_variables|utm_\w+|browsers|platforms|device_models|ips|ips_v6|last_ips'
        . '|clicks_counter|locations_\w+|variable_sets2?|site_domains|site_urls|rotations|deployment_secrets|customers|customer_aliases|products'
        . '|identity_\w+|clicks_visitor)( change)?$/';

    private const AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

    private Tree $tree;
    private int $journal = 0;
    private int $shots = 0;
    private int $killed = 0;
    private int $died = 0;
    private int $points = 0;
    /** @var array<string, int> what was missing after the group, how often */
    private array $left = [];
    /** @var list<string> */
    public array $wrong = [];

    public function __construct(Tree $tree, private readonly int $atOnce)
    {
        $this->tree = $tree;
        $tree->install();
        for ($i = 0; $i < $atOnce; $i++) {
            $tree->serve($i);
        }
        $db = $tree->db();
        $changed = array_merge(self::EXIT, self::CONVERSION, array_keys(self::AFTER));
        foreach (array_keys($tree->columns()) as $table) {
            // An UPDATE trigger only where a row is changed: it costs an upsert its LAST_INSERT_ID().
            foreach (in_array("$table change", $changed, true) ? ['INSERT', 'UPDATE'] : ['INSERT'] as $event) {
                $lock = $this->lock($table);
                $db->query("CREATE TRIGGER `p202_hold_{$event}_$table` BEFORE $event ON `$table` FOR EACH ROW BEGIN"
                    . " IF IS_USED_LOCK('$lock') IS NOT NULL THEN DO GET_LOCK('$lock', 60); DO RELEASE_LOCK('$lock'); END IF; END");
            }
        }
    }

    private function lock(string $table): string
    {
        return 'hp_' . md5($this->tree->database . $table);
    }

    /** @return array<string, array{group: list<string>, make: \Closure(): Shot}> */
    private function acts(): array
    {
        // An address and an ad click id nobody had: a repeat visitor's click is another case, below.
        $visit = function (string $path, string $more = '', ?string $address = null): Shot {
            $n = ++$this->shots;
            $address ??= '198.18.' . intdiv($n, 250) . '.' . ($n % 250 + 1);

            return new Shot(wire('GET', "/tracking202/$path&t202kw=k&c1=a&c2=b&utm_source=s&gclid=G$n&adset=z&t202pubid=pub104$more",
                ['User-Agent' => self::AGENT, 'X-Forwarded-For' => $address]));
        };
        $on = fn (string $target, ?string $from = null): \Closure => function () use ($target, $from, $visit): Shot {
            $n = $this->shots + 1;
            [$click, $public] = $this->click($visit($from ?? 'redirect/dl.php?t202id=' . Traffic::publicId(Traffic::DIRECT['plain'])));

            return new Shot(wire('GET', '/tracking202/' . strtr($target, ['{click}' => $click, '{pci}' => $public, '{n}' => $n]),
                ['User-Agent' => self::AGENT, 'X-Forwarded-For' => '198.18.200.1']), (int) $click);
        };
        $link = static fn (string $script, array $of, string $name): string => "redirect/$script?t202id=" . Traffic::publicId($of[$name]);
        $page = static fn (string $script, int $page, string $link): string => "static/$script?lpip=" . Traffic::publicId($page)
            . '&t202id=' . Traffic::publicId(Traffic::PAGE[$link]);

        return [
            'dl' => ['group' => self::CLICK, 'make' => fn (): Shot => $visit($link('dl.php', Traffic::DIRECT, 'plain'))],
            'dl, consent refused' => ['group' => self::CLICK, 'make' => fn (): Shot => $visit($link('dl.php', Traffic::DIRECT, 'plain'), '&p202_consent=0')],
            'dl, a repeat visitor' => ['group' => self::CLICK,
                'make' => fn (): Shot => $visit($link('dl.php', Traffic::DIRECT, 'plain'), '', '198.18.200.2')],
            'dl, cloaked' => ['group' => self::CLICK, 'make' => fn (): Shot => $visit($link('dl.php', Traffic::DIRECT, 'cloaked'))],
            'dl, paid per action' => ['group' => self::CLICK, 'make' => fn (): Shot => $visit($link('dl.php', Traffic::DIRECT, 'cpa'))],
            'rtr' => ['group' => self::CLICK, 'make' => fn (): Shot => $visit($link('rtr.php', Traffic::REDIRECTOR, 'rules'))],
            'record_simple' => ['group' => self::CLICK,
                'make' => fn (): Shot => $visit($page('record_simple.php', Traffic::LANDING['simple'], 'simple'))],
            'record_adv' => ['group' => self::CLICK,
                'make' => fn (): Shot => $visit($page('record_adv.php', Traffic::ADVANCED['advanced'], 'advanced'))],
            'off' => ['group' => self::EXIT, 'make' => $on('redirect/off.php?acip=' . Traffic::publicId(Traffic::OFFER['plain']) . '&pci={pci}',
                $page('record_adv.php', Traffic::ADVANCED['advanced'], 'advanced'))],
            'gpb' => ['group' => self::CONVERSION, 'make' => $on('static/gpb.php?subid={click}&amount=5&t202txid=K{n}&cust=alice&sku=S1')],
            'gpb, no transaction id' => ['group' => self::CONVERSION, 'make' => $on('static/gpb.php?subid={click}')],
            'gpx' => ['group' => self::CONVERSION, 'make' => $on('static/gpx.php?subid={click}&amount=5&t202txid=K{n}')],
            'upx' => ['group' => self::CONVERSION, 'make' => $on('static/upx.php?subid={click}&amount=5&t202txid=K{n}')],
        ];
    }

    /** @return array{string, string} the id and public id of a click recorded for a later request to be about */
    private function click(Shot $shot): array
    {
        $this->send([$shot->wire]);
        $row = $this->tree->db()->query('SELECT click_id, click_id_public FROM 202_clicks_record ORDER BY click_id DESC LIMIT 1')->fetch_row();
        if ($row === null) {
            throw new CannotRun('a click to convert was not recorded: ' . $this->tree->tail($this->tree->log));
        }

        return [(string) $row[0], (string) $row[1]];
    }

    /** @param list<string> $wires sent together, one to a server, and waited for */
    private function send(array $wires): void
    {
        $flight = new Flight();
        foreach ($wires as $i => $wire) {
            $flight->send($i, $this->tree->port($i), $wire);
        }
        if (!$flight->wait(60)) {
            throw new CannotRun('a request was not answered in a minute: ' . $this->tree->tail($this->tree->log));
        }
        foreach ($flight->answers as $answer) {
            if ($answer === null || $answer->status >= 500 || $answer->status === 0) {
                throw new CannotRun('a request that nobody killed failed with ' . ($answer->status ?? 'no answer') . ': '
                    . $this->tree->tail($this->tree->log));
            }
        }
    }

    /** @return array<int, list<string>> connection => what it wrote and committed since last asked, in order */
    private function written(): array
    {
        $by = [];
        foreach ($this->tree->journalSince($this->journal) as ['conn' => $conn, 'table' => $table, 'old' => $old, 'new' => $new]) {
            $name = $table . ($old !== null && $new !== null ? ' change' : '');
            if (!in_array($name, $by[$conn] ?? [], true)) {
                $by[$conn][] = $name;
            }
        }

        return $by;
    }

    public function run(int $random, ?string $only = null): void
    {
        foreach ($this->acts() as $name => ['group' => $group, 'make' => $make]) {
            if ($only !== null && $only !== $name) {
                continue;
            }
            // Twice: the first makes the shared rows the later ones find.
            $this->send([$make()->wire]);
            $shot = $make();
            $this->written();
            $started = hrtime(true);
            $this->send([$shot->wire]);
            $took = (hrtime(true) - $started) / 1e3;
            $this->settle();
            $whole = array_merge(...array_values($this->written()) ?: [[]]);
            $together = array_values(array_intersect($whole, $group));
            foreach (array_diff($whole, $group) as $table) {
                if (!isset(self::AFTER[$table]) && preg_match(self::LOOKUPS, $table) !== 1) {
                    $this->wrong[] = "$name writes $table, which kill.php does not know: say whether it belongs to the group";
                }
            }
            if (count($together) < 3) {
                throw new CannotRun("$name wrote no group of rows: " . implode(', ', $whole));
            }
            $before = $this->killed;
            foreach (array_unique(array_map(static fn (string $w): string => explode(' ', $w)[0], $whole)) as $table) {
                $this->round($name, $make, $whole, $together, $table, 0);
            }
            for ($i = 0; $i < $random; $i++) {
                $this->round($name, $make, $whole, $together, null, random_int(0, (int) ($took * 1.5)));
            }
            say(sprintf('%-24s %2d rows written together, %2d after; %d processes killed', $name, count($together),
                count(array_filter($whole, static fn (string $w): bool => isset(self::AFTER[$w]))), $this->killed - $before));
        }
        $this->wholeDatabase();
    }

    /** Requests at once, stopped at their first write to $table (or $delay µs after they were sent), and half of them killed. */
    private function round(string $name, \Closure $make, array $whole, array $together, ?string $table, int $delay): void
    {
        $shots = [];
        for ($i = 0; $i < $this->atOnce; $i++) {
            $shots[$i] = $make();
        }
        $this->settle();
        $this->written();
        $db = $this->tree->db();
        if ($table !== null && (int) $db->query("SELECT GET_LOCK('{$this->lock($table)}', 5)")->fetch_row()[0] !== 1) {
            throw new CannotRun("could not hold $table");
        }
        $flight = new Flight();
        foreach ($shots as $i => $shot) {
            $flight->send($i, $this->tree->port($i), $shot->wire);
        }
        if ($table !== null) {
            if (!$this->heldAt()) {
                $db->query("SELECT RELEASE_LOCK('{$this->lock($table)}')")->free();
                $flight->wait(60);

                // Not every request writes a shared row its neighbour just wrote.
                return;
            }
            $this->points++;
        } else {
            usleep($delay);
        }
        $doomed = array_slice(array_keys($shots), 0, intdiv($this->atOnce, 2));
        foreach ($doomed as $i) {
            $this->tree->kill($i);
            $this->killed++;
        }
        if ($table !== null) {
            $db->query("SELECT RELEASE_LOCK('{$this->lock($table)}')")->free();
        }
        if (!$flight->wait(60)) {
            throw new CannotRun("$name: a request that nobody killed did not end: " . $this->tree->tail($this->tree->log));
        }
        $this->settle();
        $at = $table === null ? "killed after $delay µs" : "killed at $table";
        $finished = 0;
        foreach ($this->written() as $tables) {
            $here = array_intersect($together, $tables);
            $missing = array_diff($together, $tables);
            if ($here !== [] && $missing !== []) {
                $this->wrong[] = "$name, $at: a request left " . implode(', ', $here) . ' without ' . implode(', ', $missing);
            }
            $after = array_filter($whole, static fn (string $w): bool => isset(self::AFTER[$w]));
            $gone = array_diff($after, $tables);
            if ($here === [] && in_array('202_dataengine', $tables, true)) {
                $this->wrong[] = "$name, $at: a report row for a click that is not there";
            }
            if ($missing === [] && $gone === []) {
                $finished++;
            } elseif ($missing === []) {
                foreach ($gone as $row) {
                    $this->left[$row] = ($this->left[$row] ?? 0) + 1;
                }
            }
        }
        foreach ($doomed as $i) {
            $this->died += ($flight->answers[$i] ?? null) === null ? 1 : 0;
            $this->tree->serve($i);
        }
        $alive = $this->atOnce - count($doomed);
        foreach (array_diff_key($flight->answers, array_flip($doomed)) as $answer) {
            if ($answer === null || $answer->status >= 500) {
                $this->wrong[] = "$name, $at: a request nobody killed was answered " . ($answer->status ?? 'nothing') . ', see '
                    . $this->tree->log;
            }
        }
        if ($finished < $alive) {
            $this->wrong[] = "$name, $at: of $alive requests nobody killed, $finished wrote everything";
        }
        // A sender that got no answer sends again: the event is then recorded, once.
        if ($shots[0]->click !== 0) {
            $this->send(array_map(static fn (int $i): string => $shots[$i]->wire, $doomed));
            $this->settle();
            if (in_array('202_conversion_logs', $together, true)) {
                foreach ($shots as $shot) {
                    $rows = (int) $db->query("SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id = $shot->click")->fetch_row()[0];
                    if ($rows !== 1) {
                        $this->wrong[] = "$name, $at, then sent again: click $shot->click has $rows conversions";
                    }
                }
            }
            $this->written();
        }
    }

    /** Whether a request came to the held table; the rest wait for a row it has, or wait there too. */
    private function heldAt(): bool
    {
        $last = -1;
        for ($i = 0, $still = 0; $i < 400; $i++) {
            $held = $busy = 0;
            foreach ($this->sessions() as [$command, $state]) {
                $held += $state === 'User lock' ? 1 : 0;
                $busy += $command === 'Sleep' ? 0 : 1;
            }
            if ($held === $this->atOnce) {
                return true;
            }
            // Nobody has moved for a while: the others are behind a row lock, or done.
            $still = $held * 100 + $busy === $last ? $still + 1 : 0;
            $last = $held * 100 + $busy;
            if ($still > 60 && ($held > 0 || $busy === 0)) {
                return $held > 0;
            }
            usleep(5_000);
        }

        return false;
    }

    /** @return list<array{string, string}> what each other connection to this database is doing */
    private function sessions(): array
    {
        return $this->tree->db()->query("SELECT COMMAND, COALESCE(STATE, '') FROM information_schema.PROCESSLIST WHERE DB = DATABASE()"
            . ' AND ID <> CONNECTION_ID()')->fetch_all();
    }

    /** Until the server has ended every request's session, a killed one's included: only then is its transaction rolled back. */
    private function settle(): void
    {
        for ($i = 0; $i < 3000; $i++) {
            if ($this->sessions() === []) {
                return;
            }
            usleep(10_000);
        }
        throw new CannotRun('a killed request\'s database session is still there after 30 s');
    }

    /** The same question asked of the tables, not the journal: every click has all its rows, and is worth its conversions. */
    private function wholeDatabase(): void
    {
        $db = $this->tree->db();
        $every = ['202_clicks_spy', '202_clicks_advance', '202_clicks_tracking', '202_clicks_record', '202_clicks_site', '202_clicks_variable',
            '202_google'];
        $clicks = (int) $db->query('SELECT COUNT(*) FROM 202_clicks')->fetch_row()[0];
        foreach ($every as $table) {
            foreach ([['202_clicks', $table], [$table, '202_clicks']] as [$from, $to]) {
                $lone = (int) $db->query("SELECT COUNT(*) FROM $from a LEFT JOIN $to b USING (click_id) WHERE b.click_id IS NULL")->fetch_row()[0];
                if ($lone > 0) {
                    $this->wrong[] = "at the end, $lone clicks are in $from and not in $to";
                }
            }
        }
        $odd = (int) $db->query('SELECT COUNT(*) FROM 202_clicks c LEFT JOIN (SELECT click_id, SUM(click_payout) AS paid FROM 202_conversion_logs'
            . ' GROUP BY click_id) l USING (click_id) WHERE c.click_lead <> (l.click_id IS NOT NULL)'
            . ' OR (l.click_id IS NOT NULL AND c.click_payout <> l.paid)')->fetch_row()[0];
        if ($odd > 0) {
            $this->wrong[] = "at the end, $odd clicks are not worth what their conversions add up to";
        }
        $unreported = (int) $db->query('SELECT COUNT(*) FROM 202_clicks c LEFT JOIN 202_dataengine d USING (click_id) WHERE d.click_id IS NULL')->fetch_row()[0];
        say("\n$this->points places stopped at with $this->atOnce requests in flight; $this->killed processes killed, $this->died before they answered;"
            . " $clicks clicks on file, $unreported of them with no report row");
    }

    public function report(): int
    {
        ksort($this->left);
        foreach ($this->left as $row => $times) {
            say(sprintf('Left out after the group was committed, %3d times: %s (%s)', $times, $row, self::AFTER[$row]));
        }
        foreach (array_count_values($this->wrong) as $what => $times) {
            say("WRONG  $what" . ($times > 1 ? " ($times times)" : ''));
        }
        if ($this->wrong !== []) {
            return 1;
        }
        if ($this->died === 0) {
            say('No process died before it answered, so nothing is shown.');

            return 2;
        }
        say('No click, exit or conversion was left with part of its rows.');

        return 0;
    }
}

$options = getopt('', ['candidate:', 'at-once:', 'random:', 'act:', 'repo:', 'work:', 'prove']);
$tree = new Tree((string) $options['work'], 'k');
$claimed = null;
try {
    $claimed = claim();
    $tree->copyCode((string) $options['candidate'], (string) $options['repo']);
    if (isset($options['prove'])) {
        // The same writes with no transaction around them: the test must say so.
        $file = "$tree->dir/202-config/Database/Connection.php";
        $source = (string) file_get_contents($file);
        foreach (['$this->write->begin_transaction()' => 'true',
            "public function withSavepoint(callable \$fn): mixed\n    {\n" => "public function withSavepoint(callable \$fn): mixed\n    {\nreturn \$fn();\n"] as $old => $new) {
            if (substr_count($source, $old) !== 1) {
                throw new CannotRun("Connection.php no longer says what this proof changes; give it a new one in kill.php: $old");
            }
            $source = str_replace($old, $new, $source);
        }
        file_put_contents($file, $source);
    }
    $test = new KillTest($tree, max(2, (int) ($options['at-once'] ?? 4)));
    if (!isset($options['prove'])) {
        $test->run((int) ($options['random'] ?? 6), isset($options['act']) ? (string) $options['act'] : null);
        $code = $test->report();
    } else {
        $code = 0;
        foreach (['dl' => '202_clicks ', 'off' => '202_clicks change', 'gpb' => '202_conversion_logs'] as $act => $row) {
            $test->wrong = [];
            $test->run(0, $act);
            $caught = array_filter($test->wrong, static fn (string $w): bool => str_starts_with($w, "$act, killed at") && str_contains($w, ' without '));
            say(($caught === [] ? 'NOT PROVEN  ' : 'proven      ') . "$act with no transaction: " . count($caught) . ' groups found in part');
            $code = $caught === [] ? 1 : $code;
        }
    }
} catch (CannotRun | \mysqli_sql_exception $e) {
    fwrite(STDERR, 'The kill test did not run: ' . $e->getMessage() . "\n");
    $code = 2;
} finally {
    if ($claimed !== null) {
        $tree->stop();
    }
}
exit($code);
