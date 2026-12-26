<?php

declare(strict_types=1);

namespace Tests\Edge;

use PHPUnit\Framework\TestCase;
use Prosper202\Edge\ConfigChanges;
use Prosper202\Edge\EdgeSnapshot;
use Tests\Support\SourceScan;
use Tests\Support\SqlJoinScan;

/**
 * Every write of what an edge redirects from is published to it (CLAUDE.md
 * #31). The writers do not say so themselves: Connection, the v3 statement
 * helpers, _mysqli_query() and the upgrade's runner read each statement they
 * are handed (ConfigChanges; EdgeConfigIntegrationTest runs each of them).
 * So the rule is that no such write goes round them, and it is asked of
 * every call that does: a mysqli statement run on the raw handle.
 *
 * What a call runs is read from its argument, or from every value the file
 * gives the variable it is handed. One that cannot be read is refused,
 * unless UNREAD says what it runs.
 */
final class ConfigChangesReachTheEdgeTest extends TestCase
{
    /** Where a raw call is the way ConfigChanges is asked. */
    private const SEAMS = [
        '202-config/Database/Connection.php', '202-config/functions-shared.php', '202-config/functions-upgrade.php',
        'api/v3/Support/MysqliStatements.php', 'api/v3/Support/StatementHelpers.php',
    ];

    /** Raw calls whose statement is made elsewhere, "file | what is handed over", and what that is. */
    private const UNREAD = [
        '202-config/Audit/AuditedMysqli.php | $query' => 'the audited connection itself: what a caller, read here at its own call, hands to query()',
        '202-config/Backup/DatabaseDump.php | $sql' => 'a backup\'s reads',
        '202-config/Backup/DatabaseRestore.php | $sql' => 'a backup restored into an empty database, the edge\'s version and its notes included',
        '202-config/Database/InstallId.php | self::mintStatement()' => 'the install\'s id, in 202_deployment_secrets',
        '202-config/Database/PartitionInstaller.php | $sql' => 'ALTER TABLE statements PartitionStrategy makes',
        '202-config/Edge/ConfigChanges.php | sprintf(self::NOTE, time())' => 'the note itself',
        '202-config/Install/DatabaseLogin.php | $sql' => 'the database and its login, before there is a table',
        '202-config/ReportSummaryForm.class.php | $sql' => 'a report read',
        '202-config/class-dataengine-slim.php | $dsql' => 'the 202_dataengine rows of a click (ClickRollupSql)',
        '202-config/class-dataengine.php | $dsql' => 'the 202_dataengine rows of a click (ClickRollupSql)',
        '202-config/class-dataengine.php | $sql' => 'temporary tables, report reads and 202_dataengine_job',
        '202-config/class-dataengine.php | $query' => 'report reads, and 202_dataengine rows (ClickRollupSql)',
        '202-config/connect2.php | $user_sql' => 'p202ClickSqlMode(): SET SESSION sql_mode',
        '202-config/functions-auth.php | self::LOGIN_SELECT' => 'a SELECT',
        '202-config/install.php | $sql' => 'the first user\'s rows, on an install that has no edge yet',
        '202-config/migrations/run_forecast_events_migration.php | $statement' => 'the forecast events tables\' statements',
        '202-config/migrations/run_ltv_migration.php | $sql' => 'the customer tables\' statements',
        '202-cronjobs/index.php | $sql' => 'cronQuery(): the tiers\' records, the click spy, old addresses and the delayed statements\' queue',
        '202-cronjobs/index.php | $update_sql' => 'a statement an earlier version queued; nothing queues one, and the comparison finds what one changed',
        'api/v3/Apps/Android/InstallTokenKey.php | self::mintStatement()' => 'the signing key, in 202_deployment_secrets',
        'api/v3/Auth.php | $showColumns' => 'SHOW COLUMNS',
        'api/v3/Edge/EdgeEndpoints.php | p202ClickSqlMode()' => 'SET SESSION sql_mode',
        'api/v3/Support/StateEpoch.php | $sql' => 'probe(): its own SELECTs',
        'build/whmcs/modules/servers/prosper202/lib/Whmcs.php | $sql'
            => 'the WHMCS module\'s own statements, in the database of WHMCS',
        'tracking202/ajax/click_history.php | $click_sql' => 'a report read',
        'tracking202/ajax/custom_variables.php | $sql' => 'writes 202_ppc_network_variables, which the edge does not read',
        'tracking202/ajax/generate_tracking_link.php | $sql' => '$noticeRow(): the rows a Slack notice names',
        'tracking202/ajax/sort_rotator.php | $sql' => 'report reads',
        'tracking202/setup/_includes/setup_ui.php | $sql' => 'p202_setup_rows(): a page\'s reads',
        'tracking202/visitors/download/index.php | $click_sql' => 'a report read',
    ];

    /** Files that run a prepared statement themselves, after a seam may have prepared it, and what those are. */
    private const RAW_EXECUTES = [
        '202-config/functions-auth.php' => 'API keys, passwords and sign-ins',
        '202-config/install.php' => 'the first user, with no edge yet',
        '202-config/migrations/run_ltv_migration.php' => 'the migration\'s bookkeeping',
        'api/v3/Apps/Apple/PostbackReceiver.php' => 'Apple postbacks',
        'api/v3/Auth.php' => 'API keys',
    ];

    private const RAW = ['query', 'prepare', 'multi_query', 'real_query', 'execute_query', 'send_query'];
    private const RAW_FUNCTIONS = ['mysqli_query', 'mysqli_prepare', 'mysqli_multi_query', 'mysqli_real_query', 'mysqli_execute_query', 'mysqli_stmt_prepare', 'mysqli_stmt_execute', 'mysqli_execute'];

    /** What a statement that writes nothing of ours starts with. */
    private const NO_WRITE = 'SELECT|SHOW|SET|CREATE|ALTER|DROP|RENAME|DESCRIBE|DESC|EXPLAIN|ANALYZE|OPTIMIZE|LOCK|UNLOCK|START|BEGIN|COMMIT|ROLLBACK|SAVEPOINT|RELEASE|KILL';

    public function testNoWriteOfWhatTheEdgeReadsGoesRoundTheSeams(): void
    {
        $found = $unread = [];
        $calls = 0;
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (in_array($path, self::SEAMS, true)) {
                continue;
            }
            foreach (self::rawCalls($source) as $call) {
                $calls++;
                foreach ($call['writes'] as $sql) {
                    $found[] = "$path:{$call['line']} runs `$sql`";
                }
                if ($call['unread']) {
                    $unread["$path | {$call['given']}"][] = $call['line'];
                }
            }
        }
        self::assertGreaterThan(100, $calls, 'the scan found next to no raw calls: it is not reading the tree');
        self::assertSame([], $found, "Run these through Prosper202\\Database\\Connection or _mysqli_query(), which tell the edge of the change:\n");
        self::assertSame([], array_diff_key($unread, self::UNREAD), 'What these run cannot be read. Run them through a seam, or say in UNREAD what they are');
        self::assertSame([], array_values(array_diff(array_keys(self::UNREAD), array_keys($unread))), 'no longer there, or read now: take them off UNREAD');
    }

    public function testAPreparedStatementIsRunByWhatPreparedIt(): void
    {
        $files = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (!in_array($path, self::SEAMS, true) && self::rawExecutes($source) !== []) {
                $files[$path] = self::rawExecutes($source);
            }
        }
        self::assertSame([], array_diff_key($files, self::RAW_EXECUTES), '$stmt->execute() runs a statement unseen by ConfigChanges::beforeExecute(): use the helper that prepared it');
        self::assertSame([], array_values(array_diff(array_keys(self::RAW_EXECUTES), array_keys($files))), 'take these off RAW_EXECUTES');
        foreach (array_diff(array_keys(self::RAW_EXECUTES), ['202-config/install.php']) as $path) {
            foreach (SqlJoinScan::chains((string) file_get_contents(SourceScan::repoRoot() . '/' . $path)) as $chain) {
                self::assertFalse(ConfigChanges::touches(self::plain($chain['text'])), "$path:{$chain['line']} writes what the edge reads, in a file that runs statements itself");
            }
        }
    }

    /** Each seam asks before it runs, on every call, as its first statements say. */
    public function testEachSeamAsks(): void
    {
        $asks = [
            '202-config/Database/Connection.php' => ['ConfigChanges::prepared($connection, $stmt, $sql);', "ConfigChanges::beforeExecute(\$stmt);\n        if (!\$stmt->execute()) {"],
            'api/v3/Support/MysqliStatements.php' => ['ConfigChanges::prepared($this->db, $stmt, $sql);', 'ConfigChanges::beforeExecute($stmt);'],
            'api/v3/Support/StatementHelpers.php' => ['ConfigChanges::prepared($this->db, $stmt, $sql);', 'ConfigChanges::beforeExecute($stmt);'],
            '202-config/functions-shared.php' => ["ConfigChanges::beforeQuery(\$connection, \$sql);\n    \$result = \$connection->query(\$sql);"],
            '202-config/functions-upgrade.php' => ['ConfigChanges::beforeQuery($conn, $sql);'],
        ];
        self::assertSame([], array_diff(self::SEAMS, array_keys($asks)));
        foreach ($asks as $path => $lines) {
            $source = (string) file_get_contents(SourceScan::repoRoot() . '/' . $path);
            foreach ($lines as $line) {
                self::assertSame(1, substr_count($source, $line), "$path: $line");
            }
            // The seam's own raw calls are the ones known here.
            $expected = [
                '202-config/Database/Connection.php' => 6, // and ROLLBACK TO SAVEPOINT, SET TRANSACTION, and what readSnapshot() sets, saves and undoes
                '202-config/functions-shared.php' => 3, // and p202CachedRead()'s reads and the error page's row
                '202-config/functions-upgrade.php' => 2, // and the version it starts from
            ][$path] ?? 1;
            self::assertCount($expected, self::rawCalls($source), "$path runs a statement of its own beside the seam's");
        }
    }

    public function testEverythingTheSnapshotReadsIsASource(): void
    {
        $sql = '';
        foreach (SqlJoinScan::chains((string) file_get_contents((string) (new \ReflectionClass(EdgeSnapshot::class))->getFileName())) as $chain) {
            $sql .= ' ' . $chain['text'];
        }
        self::assertGreaterThan(5, preg_match_all('/\b(202_\w+)/', $sql, $tables));
        self::assertSame([], array_values(array_diff(array_unique($tables[1]), array_keys(ConfigChanges::SOURCES))), 'read by the edge, and a change of it is not published');
        self::assertSame([], array_values(array_diff(array_keys(ConfigChanges::SOURCES), $tables[1])), 'published for nothing');
        foreach (['u' => '202_users', 'up' => '202_users_pref'] as $alias => $table) {
            preg_match_all('/\b' . $alias . '\.(\w+)/', $sql, $columns);
            self::assertEqualsCanonicalizing(ConfigChanges::SOURCES[$table], array_values(array_diff(array_unique($columns[1]), ['user_id'])), $table);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function statements(): iterable
    {
        yield 'an update' => ['UPDATE 202_trackers SET click_cpc = 1', true];
        yield 'an insert, quoted and lower case' => ["\n  insert into `202_trackers` set x = 1", true];
        yield 'after a comment' => ['/* why */ UPDATE 202_rotators SET name = ?', true];
        yield 'with its database' => ['UPDATE `p202`.`202_landing_pages` SET landing_page_url = ?', true];
        yield 'one of the tables a join updates' => ['UPDATE 202_clicks AS c JOIN 202_aff_campaigns AS a ON a.aff_campaign_id = c.aff_campaign_id SET a.aff_campaign_payout = 1', true];
        yield 'a delete of a joined table' => ['DELETE c FROM 202_rotator_rules_criteria AS c JOIN 202_rotators AS r ON r.id = c.rotator_id WHERE r.user_id = ?', true];
        yield 'an insert or update' => ['INSERT INTO 202_ppc_accounts (x) VALUES (1) ON DUPLICATE KEY UPDATE x = 1', true];
        yield 'an emptied table' => ['TRUNCATE TABLE 202_rotator_rules', true];
        yield 'the privacy setting' => ['UPDATE 202_users_pref SET user_pref_privacy = ? WHERE user_id = ?', true];
        yield 'a user\'s settings made' => ['REPLACE INTO 202_users_pref (user_id) VALUES (?)', true];
        yield 'a user removed' => ['DELETE FROM 202_users WHERE user_id = ?', true];
        yield 'a report\'s filters' => ['UPDATE 202_users_pref SET user_pref_show = ? WHERE user_id = ?', false];
        yield 'a sign-in' => ['UPDATE 202_users SET user_last_login = ? WHERE user_id = ?', false];
        yield 'a read' => ['SELECT * FROM 202_trackers WHERE tracker_id = ? FOR UPDATE', false];
        yield 'a click written from its tracker' => ['INSERT INTO 202_clicks (x) SELECT click_cpc FROM 202_trackers WHERE tracker_id = ?', false];
        yield 'another table chosen by a source' => ['DELETE FROM 202_text_ads WHERE aff_campaign_id IN (SELECT aff_campaign_id FROM 202_aff_campaigns)', false];
        yield 'another table set from a source' => ['UPDATE 202_clicks SET click_payout = (SELECT aff_campaign_payout FROM 202_aff_campaigns LIMIT 1)', false];
        yield 'a table whose name starts alike' => ['UPDATE 202_trackers_old SET x = 1', false];
    }

    /** @dataProvider statements */
    public function testWhatAStatementChangesIsRead(string $sql, bool $touches): void
    {
        self::assertSame($touches, ConfigChanges::touches($sql));
    }

    /** @return iterable<string, array{string, string}> a writer that goes round the seams, and what is said of it */
    public static function planted(): iterable
    {
        $write = 'UPDATE 202_trackers SET click_cpc = 1';
        yield 'a literal' => ["\$db->query('$write');", 'writes'];
        yield 'prepared' => ["\$stmt = \$db->prepare(\"$write WHERE tracker_id = ?\");", 'writes'];
        yield 'nullsafe, and another name for the handle' => ["\$this->db?->query('$write');", 'writes'];
        yield 'what a call answers' => ["getDatabaseConnection()->query('$write');", 'writes'];
        yield 'another case' => ["\$db->QUERY('$write');", 'writes'];
        yield 'joined' => ["\$db->query('UPDATE ' . '202_trackers' . ' SET click_cpc = ' . \$cpc);", 'writes'];
        yield 'interpolated' => ["\$db->query(\"UPDATE 202_trackers SET click_cpc = \$cpc\");", 'writes'];
        yield 'a heredoc' => ["\$db->query(<<<SQL\n    $write\n    SQL);", 'writes'];
        yield 'a variable' => ["\$sql = '$write'; \$db->query(\$sql);", 'writes'];
        yield 'a variable given one of several' => ["\$sql = 'SELECT 1'; if (\$x) { \$sql = '$write'; } \$db->query(\$sql);", 'writes'];
        yield 'a variable built up' => ["\$sql = 'UPDATE `202_trackers` SET '; \$sql .= 'click_cpc = 1'; \$db->query(\$sql);", 'writes'];
        yield 'a variable the verb and the table reach apart' => ["\$sql = 'UPDATE'; \$sql .= ' 202_trackers SET click_cpc = 1'; \$db->query(\$sql);", 'unread'];
        yield 'one of two' => ["\$sql = \$new ? 'INSERT INTO 202_trackers SET x = 1' : '$write'; \$db->query(\$sql);", 'unread'];
        yield 'a table in a variable' => ["\$db->query(\"DELETE FROM `\$table` WHERE user_id = 1\");", 'unread'];
        yield 'a table in a constant' => ["\$db->query('UPDATE ' . self::TABLE . ' SET x = 1');", 'unread'];
        yield 'a parameter' => ["function run(\$db, string \$sql) { \$db->query(\$sql); }", 'unread'];
        yield 'a call' => ["\$db->query(statement());", 'unread'];
        yield 'a constant' => ["\$db->query(self::SQL);", 'unread'];
        yield 'an element' => ["\$db->query(\$sqls['x']);", 'unread'];
        yield 'a variable foreach gives' => ["foreach (['$write'] as \$sql) { \$db->query(\$sql); }", 'unread'];
        yield 'a variable given by list' => ["[\$sql, \$x] = ['$write', 1]; \$db->query(\$sql);", 'unread'];
        yield 'named' => ["\$db->query(query: '$write');", 'unread'];
        yield 'spread' => ["\$db->query(...['$write']);", 'unread'];
        yield 'the function' => ["mysqli_query(\$db, '$write');", 'writes'];
        yield 'the function, qualified, with a variable' => ["\$sql = '$write'; \\mysqli_query(\$db, \$sql);", 'writes'];
        yield 'as a callable' => ["\$run = \$db->query(...); \$run('$write');", 'unread'];
        yield 'as an array callable' => ["array_map([\$db, 'query'], ['$write']);", 'unread'];
        yield 'a method in a variable' => ["\$m = 'query'; \$db->\$m('$write');", 'unread'];
        yield 'several statements' => ["\$db->multi_query('SELECT 1; $write');", 'unread'];
    }

    /** @dataProvider planted */
    public function testAWriterPlantedRoundTheSeamsIsRefused(string $php, string $said): void
    {
        $calls = self::rawCalls("<?php\n" . $php);
        self::assertNotSame([], $calls, 'not seen at all');
        $writes = array_merge(...array_column($calls, 'writes'));
        $unread = in_array(true, array_column($calls, 'unread'), true);
        $said === 'writes' ? self::assertNotSame([], $writes) : self::assertTrue($unread, 'read as harmless');
    }

    /** @return iterable<string, array{string}> */
    public static function harmless(): iterable
    {
        yield 'a read' => ["\$db->query('SELECT * FROM 202_trackers');"];
        yield 'another table' => ["\$db->query(\"UPDATE 202_clicks SET x = \$y\");"];
        yield 'reads through one variable' => ["\$sql = 'SELECT 1'; \$db->query(\$sql); \$sql = \"SELECT * FROM 202_trackers WHERE tracker_id = \$id\"; \$db->query(\$sql);"];
        yield 'a method of its own' => ["\$this->query('UPDATE 202_trackers SET x = 1');"];
        yield 'the seam' => ["_mysqli_query(\$db, 'UPDATE 202_trackers SET x = 1');"];
        yield 'the method declared' => ['final class A { public function query(string $sql): void {} }'];
        yield 'a static of that name' => ["TrackingLinkVariables::query('UPDATE 202_trackers SET x = 1');"];
    }

    /** @dataProvider harmless */
    public function testWhatGoesThroughASeamOrWritesNothingIsLeftAlone(string $php): void
    {
        foreach (self::rawCalls("<?php\n" . $php) as $call) {
            self::assertSame([[], false], [$call['writes'], $call['unread']], $php);
        }
        self::assertTrue(true);
    }

    public function testAStatementRunByHandIsSeen(): void
    {
        foreach (['$stmt->execute();', '$stmt?->execute();', '$stmt->execute([1]);', '$this->stmt->execute();', '$stmt->EXECUTE( );', '$this->conn->prepareWrite($sql)->execute();'] as $php) {
            self::assertCount(1, self::rawExecutes("<?php\n$php"), $php);
        }
        foreach (['$this->conn->execute($stmt);', '$this->execute($stmt, "x");', '$command->execute($input, $output);'] as $php) {
            self::assertSame([], self::rawExecutes("<?php\n$php"), $php);
        }
    }

    /**
     * Every statement a source hands the raw handle: `->query(` and the like
     * on anything but $this, whose method is the class's own and is read
     * where it runs its statement, and the mysqli functions.
     *
     * @return list<array{line: int, given: string, writes: list<string>, unread: bool}>
     */
    private static function rawCalls(string $source): array
    {
        if (preg_match('/query|prepare|mysqli_|->\s*[\$\{]/i', $source) !== 1) {
            return [];
        }
        $t = \PhpToken::tokenize($source);
        $chains = null;
        $calls = [];
        foreach ($t as $i => $token) {
            $before = self::beside($t, $i, -1);
            $after = self::beside($t, $i, 1);
            $method = $before !== null && $t[$before]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]);
            $called = $after !== null && $t[$after]->text === '(';
            if ($method && $called && $token->is([T_VARIABLE, '}']) && self::onAHandle($t, $before)) {
                $calls[] = ['line' => $token->line, 'given' => $token->text, 'writes' => [], 'unread' => true];
                continue;
            }
            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && $before !== null && $t[$before]->text === ',' && $after !== null && $t[$after]->text === ']'
                && in_array(strtolower(trim($token->text, '\'"')), self::RAW, true)) {
                $calls[] = ['line' => $token->line, 'given' => $token->text, 'writes' => [], 'unread' => true];
                continue;
            }
            $raw = $method && $called && $token->is(T_STRING) && in_array(strtolower($token->text), self::RAW, true)
                && $t[(int) self::beside($t, $before, -1)]->text !== '$this';
            $function = !$method && $called && $token->is([T_STRING, T_NAME_FULLY_QUALIFIED])
                && in_array(strtolower(ltrim($token->text, '\\')), self::RAW_FUNCTIONS, true)
                && ($before === null || !$t[$before]->is([T_FUNCTION, T_DOUBLE_COLON, T_NEW]));
            if (!$raw && !$function) {
                continue;
            }
            $chains ??= array_column(SqlJoinScan::chains($source), null, 'start');
            $calls[] = ['line' => $token->line] + self::handed($t, $chains, (int) $after, $function ? 1 : 0);
        }

        return $calls;
    }

    /** Whether what the arrow at $arrow is on is named as a database handle. */
    private static function onAHandle(array $t, int $arrow): bool
    {
        $on = $t[(int) self::beside($t, $arrow, -1)]->text;

        return preg_match('/\A\$?(?:db|mysqli|conn|connection|handle|link|dbh)\z/i', $on) === 1;
    }

    /**
     * @param array<int, array{text: string, end: int}> $chains by the token each starts at
     * @return array{given: string, writes: list<string>, unread: bool}
     */
    private static function handed(array $t, array $chains, int $open, int $which): array
    {
        [$from, $to] = self::argument($t, $open, $which);
        $given = trim(implode('', array_map(static fn (\PhpToken $x): string => $x->text, array_slice($t, $from, $to - $from))));
        $start = self::beside($t, $from - 1, 1);
        if ($start === null || $start >= $to) {
            return ['given' => $given, 'writes' => [], 'unread' => true];
        }
        $texts = null;
        if (isset($chains[$start]) && $chains[$start]['end'] < $to && self::beside($t, $chains[$start]['end'], 1) >= $to) {
            $texts = [$chains[$start]['text']];
        } elseif ($t[$start]->is(T_VARIABLE) && self::beside($t, $start, 1) >= $to) {
            $texts = self::valuesOf($t, $chains, $t[$start]->text);
        }
        $writes = [];
        $unread = $texts === null || $texts === [];
        foreach ($texts ?? [] as $text) {
            $text = self::plain($text);
            if (preg_match('/\A[\s(]*(?:' . self::NO_WRITE . ')\b/i', $text) === 1) {
                $unread = $unread || str_contains($text, ';') && preg_match('/;\s*\S/', $text) === 1;
                continue;
            }
            // A verb, then the table by name; anything else is not known to be harmless.
            if (preg_match('/\A[\s(]*(?:INSERT|REPLACE|UPDATE|DELETE|TRUNCATE)\b(?:\s+(?:IGNORE|LOW_PRIORITY|INTO|TABLE|QUICK|FROM|\w+(?:\s*,\s*\w+)*\s+FROM))*\s+`?(?:\w+`?\.`?)?202_\w+/i', $text) !== 1) {
                $unread = true;
            } elseif (ConfigChanges::touches($text)) {
                $writes[] = substr(trim((string) preg_replace('/\s+/', ' ', $text)), 0, 90);
            }
        }

        return ['given' => $given, 'writes' => $writes, 'unread' => $unread];
    }

    /** @return array{int, int} the first token of the argument $which of the call opened at $open, and the one after its last */
    private static function argument(array $t, int $open, int $which): array
    {
        $depth = 0;
        $from = $open + 1;
        for ($i = $open + 1, $n = count($t); $i < $n; $i++) {
            $text = $t[$i]->text;
            if ($depth === 0 && ($text === ')' || $text === ',')) {
                if ($which === 0 || $text === ')') {
                    return $which === 0 ? [$from, $i] : [$i, $i];
                }
                $which--;
                $from = $i + 1;
                continue;
            }
            if (in_array($text, ['(', '[', '{'], true) || $t[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
            }
        }

        return [$n, $n];
    }

    /**
     * Every value a source gives $name, whichever function it is in, or null
     * when one of them is no string this reads or it is given one another way.
     *
     * @param array<int, array{text: string, end: int}> $chains
     * @return list<string>|null
     */
    private static function valuesOf(array $t, array $chains, string $name): ?array
    {
        $values = [];
        foreach ($t as $i => $token) {
            if (!$token->is(T_VARIABLE) || $token->text !== $name) {
                continue;
            }
            $after = self::beside($t, $i, 1);
            $before = self::beside($t, $i, -1);
            if ($before !== null && ($t[$before]->is([T_AS, T_DOUBLE_ARROW, T_STRING, T_GLOBAL, T_STATIC, T_ARRAY]) || $t[$before]->text === '&')
                && $after !== null && in_array($t[$after]->text, [')', ',', ';', '=', ']'], true)
                && !($t[$before]->is(T_DOUBLE_ARROW) && in_array($t[$after]->text, [',', ']'], true))) {
                return null; // a parameter, a loop's variable, a global, a reference
            }
            if ($after === null || !$t[$after]->is(['=', T_CONCAT_EQUAL, T_COALESCE_EQUAL])) {
                if ($after !== null && $before !== null && in_array($t[$before]->text, ['[', ','], true) && self::isDestructured($t, $i)) {
                    return null;
                }
                continue;
            }
            $from = self::beside($t, $after, 1);
            $chain = $from === null ? null : ($chains[$from] ?? null);
            if ($t[$after]->is(T_CONCAT_EQUAL)) {
                continue; // what it is added to says what is written
            }
            $end = $chain === null ? null : self::beside($t, $chain['end'], 1);
            if ($chain === null || $end === null || !in_array($t[$end]->text, [';', ')'], true)) {
                return null;
            }
            $values[] = $chain['text'];
        }

        return $values;
    }

    /** Whether the variable at $i stands in a `[…] =`. */
    private static function isDestructured(array $t, int $i): bool
    {
        $depth = 0;
        for ($n = count($t); $i < $n; $i++) {
            if ($t[$i]->text === '[') {
                $depth++;
            } elseif ($t[$i]->text === ']' && $depth-- === 0) {
                $next = self::beside($t, $i, 1);

                return $next !== null && $t[$next]->text === '=';
            } elseif ($t[$i]->text === ';') {
                return false;
            }
        }

        return false;
    }

    /** @return list<int> the lines a statement is run on by its own execute() */
    private static function rawExecutes(string $source): array
    {
        $lines = [];
        $t = stripos($source, 'execute') === false ? [] : \PhpToken::tokenize($source);
        foreach ($t as $i => $token) {
            $before = self::beside($t, $i, -1);
            if (!$token->is(T_STRING) || strtolower($token->text) !== 'execute' || $before === null
                || !$t[$before]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                continue;
            }
            $open = self::beside($t, $i, 1);
            $first = $open !== null && $t[$open]->text === '(' ? self::beside($t, $open, 1) : null;
            if ($first !== null && in_array($t[$first]->text, [')', '['], true)) {
                $lines[] = $token->line;
            }
        }

        return $lines;
    }

    /** The chain's text with each hole as a mark no table's name holds. */
    private static function plain(string $text): string
    {
        return (string) preg_replace('/\x01.*?\x02/s', '?', $text);
    }

    private static function beside(array $t, int $i, int $step): ?int
    {
        for ($i += $step; isset($t[$i]); $i += $step) {
            if (!$t[$i]->isIgnorable()) {
                return $i;
            }
        }

        return null;
    }
}
