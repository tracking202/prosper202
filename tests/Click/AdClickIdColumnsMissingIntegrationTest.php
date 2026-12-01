<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\AdClickIdColumns;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;

/**
 * What reads as the window before the 1.9.79 upgrade (gbraid, wbraid,
 * ttclid, msclkid, fbclid) or the 1.9.80 one (oppref): the server's 1054,
 * and 202_google, asked through information_schema, lacking the column. The
 * message is not read, so its language and how the statement named the
 * column do not matter; anything else is a failure the click path does not
 * swallow.
 *
 * @group integration
 */
final class AdClickIdColumnsMissingIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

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
        if (self::$db !== null && self::$db->query("SHOW TABLES LIKE 'seqc\\_google\\_kept'")->num_rows === 1) {
            self::q('DROP TABLE IF EXISTS 202_google');
            self::q('RENAME TABLE seqc_google_kept TO 202_google');
        }
    }

    /** 202_google without $columns, the real one kept aside and put back after. */
    private static function without(string ...$columns): void
    {
        self::q('DROP TABLE IF EXISTS seqc_google_kept');
        self::q('CREATE TABLE seqc_google_kept LIKE 202_google');
        self::q('INSERT INTO seqc_google_kept SELECT * FROM 202_google');
        foreach ($columns as $column) {
            self::q("ALTER TABLE 202_google DROP COLUMN `$column`");
        }
    }

    private static function unknown(string $words = "Unknown column 'whatever' in 'field list'"): \Throwable
    {
        return new QueryException('Failed to prepare MySQL statement: ' . $words . ' [errno 1054]');
    }

    public function testAFullSchemaIsNoWindowWhateverTheMessageNames(): void
    {
        self::without();
        $conn = new Connection(self::$db);
        self::assertFalse(AdClickIdColumns::missing($conn, self::unknown("Unknown column 'gbraid' in 'field list'")));
        self::assertFalse(AdClickIdColumns::missingSince1980($conn, self::unknown("Unknown column 'oppref' in 'field list'")));
    }

    public function testBeforeThe1980UpgradeOnlyTheOpprefIsMissing(): void
    {
        self::without('oppref');
        $conn = new Connection(self::$db);
        foreach ([self::unknown(), self::unknown("Unbekanntes Tabellenfeld 'g.oppref' in field list"), new \RuntimeException('recording click 1 failed', 0, new \mysqli_sql_exception('x', 1054))] as $e) {
            self::assertTrue(AdClickIdColumns::missing($conn, $e));
            self::assertTrue(AdClickIdColumns::missingSince1980($conn, $e));
        }
        self::assertFalse(AdClickIdColumns::missing($conn, new QueryException("MySQL execute failed: Data too long for column 'oppref' at row 1 [errno 1406]")), 'another error');
        self::assertFalse(AdClickIdColumns::missing($conn, new \RuntimeException("Unknown column 'oppref' in 'field list'")), 'no errno');
    }

    public function testBeforeThe1979UpgradeTheEarlierOnesAreMissingToo(): void
    {
        self::without('gbraid', 'wbraid', 'ttclid', 'msclkid', 'fbclid', 'oppref');
        $conn = new Connection(self::$db);
        self::assertTrue(AdClickIdColumns::missing($conn, self::unknown()));
        self::assertFalse(AdClickIdColumns::missingSince1980($conn, self::unknown()), 'not only the 1.9.80 one: the writer keeps none');
    }
}
