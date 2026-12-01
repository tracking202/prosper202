<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;

/**
 * A handle's failure wrapped by QueryException::of() carries the server's
 * errno as its code and its tag, so Connection::isMysqlError() reads it in
 * any language the server answers in, with no word of the message.
 *
 * @group integration
 */
final class QueryExceptionOfIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public function testAHandlesFailureCarriesItsErrnoInAnyLanguage(): void
    {
        $db = self::requireScratch();
        mysqli_report(MYSQLI_REPORT_OFF);
        try {
            foreach (['en_US', 'de_DE'] as $language) {
                self::assertTrue($db->query("SET SESSION lc_messages = '$language'"));
                self::assertFalse($db->query('SELECT 1 FROM seqc_no_such_table'));
                $e = QueryException::of('reading it', $db);
                self::assertSame(1146, $e->getCode(), $language);
                self::assertStringEndsWith(' [errno 1146]', $e->getMessage());
                self::assertTrue(Connection::isMysqlError(new \RuntimeException('outer', 0, $e), 1146), $language);
                self::assertFalse(Connection::isMysqlError($e, 1054));
            }
        } finally {
            $db->query("SET SESSION lc_messages = 'en_US'");
            mysqli_report(MYSQLI_REPORT_STRICT);
        }
    }
}
