<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;

/**
 * What the 1.9.79, 1.9.80 and 1.9.81 rungs write into rows already there
 * (documentation/invariants/schema.md, SCHEMA-22): on a database holding
 * edge rows in every table, a climb from 1.9.78 deletes none of them,
 * changes only the columns listed in CHANGED (each a data migration the
 * rung means), and running any of those rungs again changes nothing at all.
 *
 * The edge rows are made from the server's own column list, two per table:
 * every column at its lowest value (0, '', the earliest date, NULL where
 * allowed) and every column at its highest (the type's maximum, a value as
 * long as the column holds). The schema is the installer's, so a step that
 * converts an older table's shape is not exercised here
 * (tests/live/upgrade-equals-install.sh is); the data migrations, which run
 * on every table that exists, are.
 *
 * It works in a database of its own, `<P202_TEST_DB_NAME>_rungs`, made and
 * dropped here.
 *
 * @group integration
 */
final class RungsKeepEdgeRowsIntegrationTest extends TestCase
{
    /**
     * table.column => what the climb writes into an edge row there, and why
     * that is the rung's meaning. Anything else that changes is a failure.
     */
    private const CHANGED = [
        '202_aff_campaigns.aff_campaign_currency' => "1.9.80: a campaign with no foreign payout is in its account's currency, as every save since writes it (_upgrade_campaign_currency_notice()); an unreadable account currency is USD",
        '202_api_keys.api_key' => '1.9.80: a stored key becomes its hash and a placeholder, and an emptied key a placeholder (ApiKeyStore::hashStoredKeys())',
        '202_conversion_logs.currency' => "1.9.80: a ledger row with no currency takes its account's (_upgrade_ledger_currency_backfill())",
        '202_conversion_logs.currency_basis' => '1.9.80: and says the currency was inferred, not stated (RowCurrency)',
    ];

    /** Tables the climb writes rows of its own into, beside the edge rows => why. */
    private const WRITTEN_BY_THE_CLIMB = [
        '202_bot202_facebook_pixel_content_type' => "1.9.80: the Pixel Assistant's lookup rows a fresh install seeds",
        '202_currency_changes' => "1.9.80: where each account's currency history begins",
        '202_deployment_secrets' => "1.9.79: the install's id",
        '202_pixel_types' => '1.9.81: the ChatGPT Ads Pixel type at id 7',
        '202_reclick_backfill' => '1.9.79: the newest click, which the re-click backfill walks up to',
    ];

    private static ?\mysqli $db = null;
    private static string $name = '';

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $db = new \mysqli(
            $host,
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            '',
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::$name = substr((string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'), 0, 58) . '_rungs';
        $db->query('DROP DATABASE IF EXISTS `' . self::$name . '`');
        $db->query('CREATE DATABASE `' . self::$name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
        $db->select_db(self::$name);
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        self::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::$db->query('DROP DATABASE IF EXISTS `' . self::$name . '`');
            self::$db->close();
        }
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
    }

    /** @return array<string, list<array<string, mixed>>> table => its columns, in order */
    private static function columns(): array
    {
        $rows = self::$db->query("SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, EXTRA,
                CHARACTER_MAXIMUM_LENGTH, NUMERIC_PRECISION, NUMERIC_SCALE, COLUMN_KEY
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . self::$name . "'
            ORDER BY TABLE_NAME, ORDINAL_POSITION")->fetch_all(MYSQLI_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['TABLE_NAME']][] = $row;
        }

        return $out;
    }

    /** An SQL literal for $column at its lowest ($high false) or highest value, or null to leave it to the server. */
    private static function edge(array $column, bool $high): ?string
    {
        $extra = strtolower((string) $column['EXTRA']);
        if (str_contains($extra, 'auto_increment') || str_contains($extra, 'generated')) {
            return null;
        }
        $type = strtolower((string) $column['DATA_TYPE']);
        $full = strtolower((string) $column['COLUMN_TYPE']);
        $unsigned = str_contains($full, 'unsigned');
        $bits = ['tinyint' => 8, 'smallint' => 16, 'mediumint' => 24, 'int' => 32, 'bigint' => 64][$type] ?? null;
        if ($bits !== null) {
            if (!$high) {
                return '0';
            }

            $max = [8 => ['255', '127'], 16 => ['65535', '32767'], 24 => ['16777215', '8388607'],
                32 => ['4294967295', '2147483647'], 64 => ['18446744073709551615', '9223372036854775807']][$bits];

            return $unsigned ? $max[0] : $max[1];
        }
        if ($type === 'decimal') {
            $whole = (int) $column['NUMERIC_PRECISION'] - (int) $column['NUMERIC_SCALE'];
            $scale = (int) $column['NUMERIC_SCALE'];

            return $high ? str_repeat('9', max(1, $whole)) . ($scale > 0 ? '.' . str_repeat('9', $scale) : '') : '0';
        }
        if ($type === 'float' || $type === 'double') {
            return $high ? '1e30' : '0';
        }
        if ($type === 'bit') {
            return $high ? "b'1'" : "b'0'";
        }
        if ($type === 'enum') {
            preg_match_all("/'((?:[^']|'')*)'/", $full, $m);

            return "'" . ($high ? end($m[1]) : $m[1][0]) . "'";
        }
        if ($type === 'date') {
            return $high ? "'2038-01-18'" : "'1970-01-02'";
        }
        if ($type === 'datetime' || $type === 'timestamp') {
            return $high ? "'2038-01-18 00:00:00'" : "'1970-01-02 00:00:00'";
        }
        if (in_array($type, ['json', 'longtext'], true)) {
            return $high ? "'{\"z\":\"" . str_repeat('z', 64) . "\"}'" : "'{}'";
        }
        $length = (int) $column['CHARACTER_MAXIMUM_LENGTH'];
        if (in_array($type, ['binary', 'varbinary'], true)) {
            return $high ? '0x' . str_repeat('ff', $length) : "''";
        }
        if (in_array($type, ['char', 'varchar', 'text', 'mediumtext', 'tinytext'], true)) {
            if (!$high) {
                return "''";
            }

            return "'" . str_repeat('z', min($length, 255)) . "'";
        }
        self::fail('no edge value for ' . $type);
    }

    /** @return array<string, list<string>> table => its primary key's columns ([] when it has none) */
    private static function keys(): array
    {
        $out = [];
        foreach (self::columns() as $table => $columns) {
            $key = [];
            foreach ($columns as $column) {
                if ($column['COLUMN_KEY'] === 'PRI') {
                    $key[] = (string) $column['COLUMN_NAME'];
                }
            }
            $out[$table] = $key;
        }

        return $out;
    }

    /** @return array<string, array<string, array<string, ?string>>> table => primary key => the row */
    private static function snapshot(): array
    {
        $out = [];
        foreach (self::keys() as $table => $key) {
            $rows = [];
            // A table with no primary key is read in the order of its first
            // column: its rows are told apart by position.
            foreach (self::$db->query("SELECT * FROM `$table` ORDER BY 1")->fetch_all(MYSQLI_ASSOC) as $n => $row) {
                $id = $key === [] ? '#' . $n : implode('|', array_map(static fn (string $k): string => (string) $row[$k], $key));
                $rows[$id] = $row;
            }
            $out[$table] = $rows;
        }

        return $out;
    }

    /**
     * @param array<string, array<string, array<string, ?string>>> $before
     * @param array<string, array<string, array<string, ?string>>> $after
     * @return array{list<string>, list<string>, list<string>} rows gone, columns changed (table.column), tables with rows added
     */
    private static function differences(array $before, array $after): array
    {
        $gone = [];
        $changed = [];
        $added = [];
        foreach ($before as $table => $rows) {
            if ($table === '202_version') {
                continue;
            }
            foreach ($rows as $id => $row) {
                $now = $after[$table][$id] ?? null;
                if ($now === null) {
                    $gone[] = "$table [$id]";
                    continue;
                }
                foreach ($row as $column => $value) {
                    if ($now[$column] !== $value) {
                        $changed["$table.$column"] = "$table.$column";
                    }
                }
            }
            if (array_diff_key($after[$table] ?? [], $rows) !== []) {
                $added[] = $table;
            }
        }
        ksort($changed);

        return [$gone, array_values($changed), $added];
    }

    /** @return array{string, string} */
    private static function climbFrom(string $version): array
    {
        self::$db->query('DELETE FROM 202_version');
        self::$db->query("INSERT INTO 202_version SET version = '$version'");
        $env = getenv();
        $env['P202_TEST_DB_NAME'] = self::$name;
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");
        self::assertSame('1.9.81', (string) self::$db->query('SELECT version FROM 202_version')->fetch_row()[0], $out . $err);
        self::assertStringNotContainsString('Prosper202 upgrade', $err, 'a climb that converged logs nothing');

        return [trim($out), $err];
    }

    public function testAClimbFrom1978KeepsEveryEdgeRowAndAgainChangesNothing(): void
    {
        self::$db->query("SET SESSION sql_mode=''");
        // Edge rows name ids nothing holds; the two tables with foreign keys would refuse them.
        self::$db->query('SET SESSION foreign_key_checks = 0');
        $refused = [];
        foreach (self::columns() as $table => $columns) {
            if ($table === '202_version') {
                continue;
            }
            foreach ([false, true] as $high) {
                $names = [];
                $values = [];
                foreach ($columns as $column) {
                    $value = self::edge($column, $high);
                    if ($value !== null) {
                        $names[] = '`' . $column['COLUMN_NAME'] . '`';
                        $values[] = $value;
                    }
                }
                self::$db->query("INSERT IGNORE INTO `$table` (" . implode(', ', $names) . ') VALUES (' . implode(', ', $values) . ')');
                if (self::$db->affected_rows !== 1) {
                    $refused[] = $table . ($high ? ' (highest)' : ' (lowest)');
                }
            }
        }
        self::$db->query('SET SESSION foreign_key_checks = 1');
        $this->assertSame([], $refused, 'edge rows the server did not take');
        $seeded = self::snapshot();

        [$out, $err] = self::climbFrom('1.9.78');
        $this->assertSame('RETURNED true', $out, $err);
        $climbed = self::snapshot();
        [$gone, $changed, $added] = self::differences($seeded, $climbed);
        $this->assertSame([], $gone, 'edge rows the climb from 1.9.78 removed');
        $this->assertSame(array_keys(self::CHANGED), $changed, 'columns of edge rows the climb changed');
        $this->assertSame(array_keys(self::WRITTEN_BY_THE_CLIMB), $added, 'tables the climb added rows to');

        foreach (['1.9.78', '1.9.79', '1.9.80'] as $from) {
            [$out, $err] = self::climbFrom($from);
            $this->assertSame('RETURNED true', $out, $err);
            $this->assertSame([[], [], []], self::differences($climbed, self::snapshot()), "running the rungs from $from again changed rows");
        }
    }
}
