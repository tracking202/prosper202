<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;

/**
 * The 1.9.81 rung's widening of the copies of a click's value and CPC
 * (_upgrade_money_copy_widths()) against a real server: the Spy view's and
 * the report row's columns as 1.9.80 made them, holding the values at and
 * around their old limits, come out as the installer declares them, every
 * value kept; a second run changes nothing; a column of a type the step does
 * not expect is left alone and reported.
 *
 * The scratch database's own two tables are set aside for the test and put
 * back after it; their rows are never touched.
 *
 * @group integration
 */
final class MoneyCopyWidthsUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const TABLES = ['202_clicks_spy', '202_dataengine'];
    private const NARROW = [
        '202_clicks_spy' => ['click_payout' => "decimal(8,2) NOT NULL DEFAULT '0.00000'", 'click_cpc' => 'decimal(4,2) NOT NULL'],
        '202_dataengine' => ['payout' => 'decimal(8,2) NOT NULL'],
    ];

    private string $log = '';
    private string|false $savedLog = false;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/functions-upgrade.php';
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
        $GLOBALS['db'] = self::$db;
        $this->log = (string) tempnam(sys_get_temp_dir(), 'p202-widths-');
        $this->savedLog = ini_get('error_log');
        ini_set('error_log', $this->log);
        // As 1.9.80 left them, under the real names; the real tables aside.
        foreach (self::TABLES as $table) {
            self::q("DROP TABLE IF EXISTS `{$table}_held`");
            self::q("RENAME TABLE `$table` TO `{$table}_held`");
            self::q("CREATE TABLE `$table` LIKE `{$table}_held`");
            foreach (self::NARROW[$table] as $column => $type) {
                self::q("ALTER TABLE `$table` MODIFY COLUMN `$column` $type");
            }
        }
    }

    protected function tearDown(): void
    {
        if (self::$db !== null) {
            foreach (self::TABLES as $table) {
                self::q("DROP TABLE IF EXISTS `$table`");
                self::q("RENAME TABLE `{$table}_held` TO `$table`");
            }
        }
        unset($GLOBALS['db']);
        ini_set('error_log', $this->savedLog === false ? '' : $this->savedLog);
        @unlink($this->log);
    }

    /** @return array<string, string> column => COLUMN_TYPE, NULL, DEFAULT, as information_schema has it */
    private static function shape(string $table): array
    {
        $rows = self::$db->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' ORDER BY ORDINAL_POSITION")->fetch_all(MYSQLI_ASSOC);
        $shape = [];
        foreach ($rows as $r) {
            $shape[$r['COLUMN_NAME']] = $r['COLUMN_TYPE'] . ' ' . $r['IS_NULLABLE'] . ' ' . var_export($r['COLUMN_DEFAULT'], true);
        }

        return $shape;
    }

    /** @return list<string> the table's indexes, as information_schema.STATISTICS has them */
    private static function keys(string $table): array
    {
        return array_column(self::$db->query("SELECT CONCAT(INDEX_NAME, ':', SEQ_IN_INDEX, ':', COLUMN_NAME, ':', NON_UNIQUE)
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'
            ORDER BY 1")->fetch_all(), 0);
    }

    /** @return list<array<int, string>> */
    private static function values(): array
    {
        return [
            self::$db->query('SELECT click_id, click_cpc, click_payout FROM 202_clicks_spy ORDER BY click_id')->fetch_all(),
            self::$db->query('SELECT click_id, payout FROM 202_dataengine ORDER BY click_id')->fetch_all(),
        ];
    }

    public function testTheCopiesComeOutAsTheInstallerDeclaresThemWithEveryValueKept(): void
    {
        $edges = [['999999.99', '99.99'], ['-999999.99', '0.00'], ['0.00', '0.01'], ['123.45', '12.34'], ['-0.01', '99.98']];
        self::q("SET SESSION sql_mode=''");
        foreach ($edges as $i => [$payout, $cpc]) {
            $id = 9100 + $i;
            self::q("INSERT INTO 202_clicks_spy SET click_id = $id, user_id = 1, ppc_account_id = 0, click_cpc = $cpc,
                click_payout = $payout, click_time = 1700000000");
            self::q("INSERT INTO 202_dataengine SET user_id = 1, click_id = $id, click_time = 1700000000, payout = $payout");
        }
        self::q(self::$strict);
        $before = self::values();
        self::assertNotSame(self::shape('202_clicks_spy_held'), self::shape('202_clicks_spy'), 'the narrow copy was made');

        self::assertTrue(_upgrade_money_copy_widths(), (string) file_get_contents($this->log));
        foreach (self::TABLES as $table) {
            self::assertSame(self::shape("{$table}_held"), self::shape($table), "$table is not as installed");
            self::assertSame(self::keys("{$table}_held"), self::keys($table), "$table's keys");
        }
        $after = self::values();
        foreach ([0, 1] as $t) {
            foreach ($before[$t] as $r => $row) {
                foreach (array_slice($row, 1, null, true) as $c => $value) {
                    self::assertSame($value . '000', $after[$t][$r][$c], "row $r column $c: the value kept, to five decimals");
                }
            }
        }

        // Again: nothing to do, and nothing said.
        self::assertTrue(_upgrade_money_copy_widths());
        self::assertSame('', (string) file_get_contents($this->log));
        self::assertSame($after, self::values());
    }

    public function testAColumnOfAnotherTypeIsLeftAloneAndReported(): void
    {
        self::q('ALTER TABLE 202_dataengine MODIFY COLUMN `payout` decimal(14,6) NOT NULL');

        self::assertTrue(_upgrade_money_copy_widths());
        self::assertSame('decimal(14,6) NO NULL', self::shape('202_dataengine')['payout']);
        self::assertSame(self::shape('202_clicks_spy_held'), self::shape('202_clicks_spy'), 'the others are still widened');
        self::assertStringContainsString(
            '202_dataengine.payout is decimal(14,6), neither decimal(8,2) nor decimal(11,5); not modified automatically.',
            (string) file_get_contents($this->log)
        );
    }

    public function testAColumnThatCannotBeReadFailsTheStep(): void
    {
        self::q('DROP TABLE 202_dataengine');
        try {
            self::assertFalse(_upgrade_money_copy_widths());
            self::assertStringContainsString('could not read 202_dataengine.payout; the step will retry.', (string) file_get_contents($this->log));
        } finally {
            self::q('CREATE TABLE 202_dataengine LIKE 202_dataengine_held');
        }
    }

    /** The step writes each column as the installer declares it. */
    public function testTheStepWritesWhatTheInstallerDeclares(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/202-config/functions-upgrade.php');
        $step = substr($source, (int) strpos($source, 'function _upgrade_money_copy_widths()'));
        $step = substr($step, 0, (int) strpos($step, "\n}\n"));
        $declared = \Prosper202\Database\Tables\ClickTables::clicksSpy()->createStatement
            . \Prosper202\Database\Tables\MiscTables::dataengine()->createStatement;
        preg_match_all('/"(`[a-z_]+` decimal\(\d+,\d+\)[^"]*)"|\'(`[a-z_]+` decimal\(\d+,\d+\)[^\']*)\'/', $step, $m, PREG_SET_ORDER);
        self::assertCount(3, $m, 'the step\'s three columns');
        foreach ($m as $hit) {
            $ddl = ($hit[2] ?? '') !== '' ? $hit[2] : $hit[1];
            self::assertStringContainsString($ddl . ',', $declared, 'the installer does not declare ' . $ddl);
        }
    }
}
