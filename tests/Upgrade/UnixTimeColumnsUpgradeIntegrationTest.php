<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;

/**
 * The 1.9.80 -> 1.9.81 rung widens the nine unix-time columns that were
 * signed INT to the signed BIGINT the installer now declares
 * (documentation/invariants/time.md, TIME-15; the reconciler retypes no
 * column, so _upgrade_unix_time_columns_wide() does), and turns the
 * messaging tables' four TIMESTAMP columns into BIGINT unix seconds, each
 * value the instant it held whatever the connection's zone, a zero value 0
 * and NULL NULL (TIME-21, _upgrade_messaging_times_unix()). Afterwards each table
 * is the fresh install's, every stored value is as it was (the INT range's
 * ends and a conversion logged before its click included), a second after
 * 2038-01-19 03:14:07 UTC is stored under a strict mode, and a second run
 * changes nothing. A column that is not an integer is not touched and the
 * version stays.
 *
 * The rung runs as the upgrade page runs it (fixtures/ladder-runner.php)
 * from a stored 1.9.80, on tables with the 1.9.80 columns.
 *
 * @group integration
 */
final class UnixTimeColumnsUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990915;
    private const PAST_2038 = 2147483648;

    /** table => the 1.9.80 columns, as 1.9.80's installer declared them */
    private const OLD = [
        '202_conversion_logs' => ["`click_time` int(10) NOT NULL", "`conv_time` int(10) NOT NULL"],
        '202_dataengine' => ["`click_time` int(10) NOT NULL DEFAULT '0'"],
        '202_cronjobs' => ["`cronjob_time` int(11) NOT NULL"],
        '202_sessions' => ["`expires` int(11) NOT NULL DEFAULT '0'"],
        '202_auth_keys' => ["`expires` int(11) NOT NULL"],
        '202_api_keys' => ["`created_at` int(10) NOT NULL"],
        '202_forecast_events' => ["`created_at` int(11) NOT NULL", "`updated_at` int(11) NOT NULL"],
        '202_messaging_sync' => ["`last_sync` timestamp NULL DEFAULT NULL", "`last_success` timestamp NULL DEFAULT NULL"],
        '202_messaging_events' => ["`occurred_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP"],
        '202_messaging_attributes' => ["`updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP"],
    ];

    /**
     * What the messaging rows hold, as the instants the TIMESTAMPs were
     * written as under a session zone of -07:00: New York's two 01:30 of
     * 2026-11-01 (05:30Z and 06:30Z), the last second a TIMESTAMP holds, the
     * first after 1970, a zero value and NULL.
     */
    private const MESSAGING = [
        'sync' => [['990915', '1793514600', null], ['990916', '0', '2147483647']],
        'events' => [['tf15-a', '1793511000'], ['tf15-b', '0']],
        'attributes' => [['990915', '1']],
    ];

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    /** @var array<string, string> table => its installed DDL */
    private static array $fresh = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $found = self::$db->query('SELECT version FROM 202_version');
        $rows = $found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [];
        self::$versions = array_column($rows, 'version');
        self::reinstall();
        foreach (array_keys(self::OLD) as $table) {
            self::$fresh[$table] = self::shape($table);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::reinstall();
        self::q('DELETE FROM 202_version');
        foreach (self::$versions ?? [] as $version) {
            self::row('202_version', ['version' => $version]);
        }
        self::$db->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::clear();
    }

    private static function clear(): void
    {
        $u = self::USER;
        self::q("DELETE FROM 202_conversion_logs WHERE user_id = $u");
        self::q("DELETE FROM 202_dataengine WHERE user_id = $u");
        self::q("DELETE FROM 202_cronjobs WHERE cronjob_type IN ('tf15a', 'tf15b', 'tf15c')");
        self::q("DELETE FROM 202_sessions WHERE session_id LIKE 'tf15-%'");
        self::q("DELETE FROM 202_auth_keys WHERE user_id = $u");
        self::q("DELETE FROM 202_api_keys WHERE user_id = $u");
        self::q("DELETE FROM 202_forecast_events WHERE user_id = $u");
        self::q("DELETE FROM 202_messaging_sync WHERE user_id IN ($u, 990916)");
        self::q("DELETE FROM 202_messaging_events WHERE user_id = $u");
        self::q("DELETE FROM 202_messaging_attributes WHERE user_id = $u");
    }

    /** The seven tables as the installer makes them, whatever a run before left. */
    private static function reinstall(): void
    {
        foreach (array_keys(self::OLD) as $table) {
            self::q("DROP TABLE IF EXISTS `$table`");
        }
        self::$db->query("SET SESSION sql_mode=''");
        $installed = (new \Prosper202\Database\SchemaInstaller(self::$db))->install();
        self::q(self::$strict);
        if ($installed->hasErrors()) {
            throw new \RuntimeException('the installer failed: ' . implode("; ", $installed->errors));
        }
    }

    private static function shape(string $table): string
    {
        $ddl = (string) self::$db->query("SHOW CREATE TABLE `$table`")->fetch_row()[1];

        return (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', $ddl);
    }

    /** The 1.9.80 tables. */
    private static function narrow(): void
    {
        foreach (self::OLD as $table => $columns) {
            self::q("ALTER TABLE `$table` MODIFY COLUMN " . implode(', MODIFY COLUMN ', $columns));
            self::assertNotSame(self::$fresh[$table], self::shape($table), "$table is the 1.9.80 one");
        }
    }

    /** @return array{string, string} what the runner printed, and what was logged */
    private static function upgrade(): array
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv()
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");

        return [trim($out), $err];
    }

    private static function stored(string $version): void
    {
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => $version]);
    }

    private static function version(): string
    {
        return (string) self::$db->query('SELECT version FROM 202_version')->fetch_row()[0];
    }

    /** @return list<list<string>> */
    private static function rows(string $sql): array
    {
        $result = self::$db->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $result, self::$db->error);

        return array_map(static fn (array $r): array => array_map('strval', $r), $result->fetch_all(MYSQLI_NUM));
    }

    /** The values a 1.9.80 install can hold: the INT range's ends, 0, and a conversion before its click. */
    private static function seed(): void
    {
        $u = self::USER;
        foreach ([[1, 2147483647, 2147483647], [2, -2147483648, 0], [3, 1700000500, 1700000000]] as [$id, $click, $conv]) {
            self::q("INSERT INTO 202_conversion_logs SET user_id = $u, click_id = 99091500$id, campaign_id = 1,"
                . " click_payout = 0, transaction_id = 'tf15-$id', dedupe_key = 'tf15-$id', click_time = $click, conv_time = $conv,"
                . " time_difference = '', ip = '', pixel_type = 0, user_agent = ''");
            self::q("INSERT INTO 202_dataengine SET user_id = $u, click_id = 99091500$id, click_time = $click,"
                . ' ppc_account_id = 1, landing_page_id = 1, payout = 0');
            self::q("INSERT INTO 202_auth_keys SET user_id = $u, auth_key = 'tf15-$id', expires = $click");
            self::q("INSERT INTO 202_forecast_events SET user_id = $u, event_name = 'tf15-$id', event_date = '2026-01-01',"
                . " created_at = $click, updated_at = $conv");
        }
        self::q("INSERT INTO 202_cronjobs SET cronjob_type = 'tf15a', cronjob_time = 2147483647");
        self::q("INSERT INTO 202_cronjobs SET cronjob_type = 'tf15b', cronjob_time = 0");
        self::q("INSERT INTO 202_sessions SET session_id = 'tf15-1', session_data = '', expires = 2147483647");
        self::q("INSERT INTO 202_sessions SET session_id = 'tf15-2', session_data = '', expires = 0");

        // The messaging rows, written as text under -07:00 with the empty
        // sql_mode a zero date needs.
        self::q("SET SESSION sql_mode='', time_zone='-07:00'");
        try {
            self::q("INSERT INTO 202_messaging_sync SET user_id = $u, last_sync = '2026-10-31 23:30:00', last_success = NULL");
            self::q("INSERT INTO 202_messaging_sync SET user_id = 990916, last_sync = '0000-00-00 00:00:00', last_success = '2038-01-18 20:14:07'");
            self::q("INSERT INTO 202_messaging_events SET user_id = $u, event_name = 'tf15', client_token = 'tf15-a', occurred_at = '2026-10-31 22:30:00'");
            self::q("INSERT INTO 202_messaging_events SET user_id = $u, event_name = 'tf15', client_token = 'tf15-b', occurred_at = '0000-00-00 00:00:00'");
            self::q("INSERT INTO 202_messaging_attributes SET user_id = $u, data = '{}', updated_at = '1969-12-31 17:00:01'");
        } finally {
            self::q("SET SESSION time_zone = 'SYSTEM'");
            self::q(self::$strict);
        }
    }

    /**
     * The messaging times, as the instants they hold: read with
     * UNIX_TIMESTAMP() while TIMESTAMP, as they are once BIGINT.
     *
     * @return array<string, list<list<string|null>>>
     */
    private static function messagingInstants(bool $timestamp): array
    {
        $u = self::USER;
        $at = static fn (string $c): string => $timestamp ? "UNIX_TIMESTAMP($c)" : $c;
        $rows = static fn (string $sql): array => array_map(
            static fn (array $r): array => array_map(static fn ($v): ?string => $v === null ? null : (string) $v, $r),
            self::$db->query($sql)->fetch_all(MYSQLI_NUM)
        );

        return [
            'sync' => $rows('SELECT user_id, ' . $at('last_sync') . ', ' . $at('last_success')
                . " FROM 202_messaging_sync WHERE user_id IN ($u, 990916) ORDER BY user_id"),
            'events' => $rows('SELECT client_token, ' . $at('occurred_at') . " FROM 202_messaging_events WHERE user_id = $u ORDER BY client_token"),
            'attributes' => $rows('SELECT user_id, ' . $at('updated_at') . " FROM 202_messaging_attributes WHERE user_id = $u"),
        ];
    }

    /** @return array<string, list<list<string>>> */
    private static function stored_values(): array
    {
        $u = self::USER;

        return [
            'conversion_logs' => self::rows("SELECT click_id, click_time, conv_time, conv_time - click_time FROM 202_conversion_logs WHERE user_id = $u ORDER BY click_id"),
            'dataengine' => self::rows("SELECT click_id, click_time FROM 202_dataengine WHERE user_id = $u ORDER BY click_id"),
            'auth_keys' => self::rows("SELECT auth_key, expires FROM 202_auth_keys WHERE user_id = $u ORDER BY auth_key"),
            'forecast_events' => self::rows("SELECT event_name, created_at, updated_at FROM 202_forecast_events WHERE user_id = $u ORDER BY event_name"),
            'cronjobs' => self::rows("SELECT cronjob_type, cronjob_time FROM 202_cronjobs WHERE cronjob_type LIKE 'tf15%' ORDER BY cronjob_type"),
            'sessions' => self::rows("SELECT session_id, expires FROM 202_sessions WHERE session_id LIKE 'tf15-%' ORDER BY session_id"),
        ];
    }

    public function testTheRungWidensEveryColumnAsTheInstallerMakesItAndKeepsEveryValue(): void
    {
        self::narrow();
        self::seed();
        $before = self::stored_values();
        self::assertSame('-500', $before['conversion_logs'][2][3], 'a conversion before its click subtracts signed');
        self::assertSame(self::MESSAGING, self::messagingInstants(true), 'the TIMESTAMPs hold the instants written');
        self::stored('1.9.80');

        [$out, $err] = self::upgrade();

        self::assertSame('RETURNED true', $out, $err);
        self::assertStringNotContainsString('Prosper202 upgrade', $err, 'a rung that converged logs nothing');
        self::assertSame('1.9.81', self::version());
        foreach (array_keys(self::OLD) as $table) {
            self::assertSame(self::$fresh[$table], self::shape($table), "the upgraded $table is the installed one");
        }
        self::assertSame($before, self::stored_values(), 'every value is kept, and conv_time - click_time is still signed');
        self::assertSame(self::MESSAGING, self::messagingInstants(false), 'each messaging time is the instant it held, 0000-00-00 is 0, NULL is NULL');

        // A second past the signed INT's end, under the strict mode a MySQL 8 server runs.
        $u = self::USER;
        $t = self::PAST_2038;
        self::q("INSERT INTO 202_conversion_logs SET user_id = $u, click_id = 990915009, campaign_id = 1,"
            . " click_payout = 0, transaction_id = 'tf15-9', dedupe_key = 'tf15-9', click_time = $t, conv_time = $t,"
            . " time_difference = '', ip = '', pixel_type = 0, user_agent = ''");
        self::q("INSERT INTO 202_cronjobs SET cronjob_type = 'tf15c', cronjob_time = $t");
        self::assertSame([[(string) $t]], self::rows("SELECT conv_time FROM 202_conversion_logs WHERE click_id = 990915009"));

        // Run again: nothing moves.
        $after = self::stored_values();
        self::stored('1.9.80');
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertStringNotContainsString('Prosper202 upgrade', $err);
        foreach (array_keys(self::OLD) as $table) {
            self::assertSame(self::$fresh[$table], self::shape($table));
        }
        self::assertSame($after, self::stored_values());
        self::assertSame(self::MESSAGING, self::messagingInstants(false));
    }

    /**
     * The conversion reads the instant, not the text: run on a connection
     * in +05:30, where the TIMESTAMPs read as other wall clocks, it stores
     * the same seconds. A run stopped after it made its copy column is
     * finished by the next.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testTheMessagingTimesAreTheSameInstantsOnAnyConnectionAndAfterAnInterruptedRun(): void
    {
        self::narrow();
        self::seed();
        self::q("ALTER TABLE 202_messaging_sync ADD COLUMN `last_sync_p202_unix` bigint(20) DEFAULT NULL AFTER `last_sync`");
        self::q("UPDATE 202_messaging_sync SET last_sync_p202_unix = 12345");
        require_once dirname(__DIR__, 2) . '/202-config/functions-upgrade.php';
        $GLOBALS['db'] = self::$db;
        $log = sys_get_temp_dir() . '/p202-tf15-' . getmypid() . '.log';
        ini_set('error_log', $log);
        self::q("SET SESSION time_zone = '+05:30'");
        try {
            $converted = _upgrade_messaging_times_unix();
        } finally {
            self::q("SET SESSION time_zone = 'SYSTEM'");
        }
        $logged = (string) @file_get_contents($log);
        @unlink($log);
        self::assertTrue($converted, $logged);
        self::assertSame(self::MESSAGING, self::messagingInstants(false));
        foreach (['202_messaging_sync', '202_messaging_events', '202_messaging_attributes'] as $table) {
            self::assertSame(self::$fresh[$table], self::shape($table), "$table is the installed one");
        }
    }

    /** A column that is not an integer is not the step's to retype: it says so and the version stays. */
    public function testAColumnThatIsNotAnIntegerLeavesTheVersion(): void
    {
        self::narrow();
        self::q("ALTER TABLE 202_cronjobs MODIFY COLUMN `cronjob_time` varchar(20) NOT NULL");
        self::stored('1.9.80');
        try {
            [$out, $err] = self::upgrade();
            $version = self::version();
            $cron = self::rows("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
                . " AND TABLE_NAME = '202_cronjobs' AND COLUMN_NAME = 'cronjob_time'");
        } finally {
            self::q("ALTER TABLE 202_cronjobs MODIFY COLUMN `cronjob_time` bigint(20) NOT NULL");
        }
        self::assertSame('1.9.80', $version, $out . $err);
        self::assertStringContainsString('202_cronjobs.cronjob_time is "varchar", not an integer this step widens', $err);
        self::assertSame([['varchar']], $cron, 'the column was not changed');
        self::assertSame(self::$fresh['202_conversion_logs'], self::shape('202_conversion_logs'), 'the other tables were widened');

        // The next run, with the column put right, finishes the step.
        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertSame('1.9.81', self::version());
        self::assertSame(self::$fresh['202_cronjobs'], self::shape('202_cronjobs'));
    }
}
