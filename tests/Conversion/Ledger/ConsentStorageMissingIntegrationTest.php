<?php

declare(strict_types=1);

namespace Tests\Conversion\Ledger;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\ConsentWithheld;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;

/**
 * The refusals' storage not there yet (before the 1.9.80 upgrade) is told
 * from every other failure by the server's errno and the schema: the ledger
 * (or the goal events) lacking consent_withheld, or the refusals table
 * missing, asked of information_schema. The message is not read, so how the
 * statement named the column and the server's language do not matter.
 *
 * @group integration
 */
final class ConsentStorageMissingIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    /** @var list<string> tables kept aside, to put back */
    private array $kept = [];

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    protected function tearDown(): void
    {
        foreach ($this->kept as $table) {
            self::q("DROP TABLE IF EXISTS `$table`");
            self::q("RENAME TABLE `seqc_kept_$table` TO `$table`");
        }
        $this->kept = [];
    }

    private function keep(string $table): void
    {
        self::q("DROP TABLE IF EXISTS `seqc_kept_$table`");
        self::q("CREATE TABLE `seqc_kept_$table` LIKE `$table`");
        self::q("INSERT INTO `seqc_kept_$table` SELECT * FROM `$table`");
        $this->kept[] = $table;
    }

    private static function failure(int $errno, string $words = 'whatever the server said'): \Throwable
    {
        return new QueryException('Failed to prepare MySQL statement: ' . $words . ' [errno ' . $errno . ']');
    }

    public function testAFullSchemaHasItsStorageWhateverTheMessageNames(): void
    {
        $conn = new Connection(self::$db);
        self::assertFalse(ConsentWithheld::storageMissing($conn, self::failure(1054, "Unknown column 'cl.consent_withheld' in 'SELECT'")));
        self::assertFalse(ConsentWithheld::storageMissing($conn, self::failure(1146, "Table 'p.202_click_consent_refusals' doesn't exist")));
    }

    public function testTheLedgersColumnMissing(): void
    {
        $this->keep('202_conversion_logs');
        self::q('ALTER TABLE 202_conversion_logs DROP COLUMN consent_withheld');
        $conn = new Connection(self::$db);
        self::assertTrue(ConsentWithheld::storageMissing($conn, self::failure(1054)));
        self::assertTrue(ConsentWithheld::storageMissing($conn, new \RuntimeException('read failed', 0, new \mysqli_sql_exception('x', 1054))), 'wrapped');
        self::assertFalse(ConsentWithheld::storageMissing($conn, self::failure(1205)), 'another errno');
        self::assertFalse(ConsentWithheld::storageMissing($conn, new \RuntimeException("Unknown column 'cl.consent_withheld' in 'SELECT'")), 'no errno');
        self::assertFalse(ConsentWithheld::columnPresent($conn));
    }

    public function testTheRefusalsTableMissing(): void
    {
        $this->keep('202_click_consent_refusals');
        self::q('DROP TABLE 202_click_consent_refusals');
        $conn = new Connection(self::$db);
        self::assertTrue(ConsentWithheld::storageMissing($conn, self::failure(1146, "Tabelle 'p.202_click_consent_refusals' existiert nicht")));
        self::assertFalse(ConsentWithheld::storageMissing($conn, self::failure(1054)), 'the columns are all there');
    }
}
