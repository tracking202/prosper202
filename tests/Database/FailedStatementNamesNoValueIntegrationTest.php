<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;

/**
 * A statement Connection ran and the server refused: callers put the message
 * in the error log, so it names the key, the column and the errno, and never
 * a value that was sent. Asked of a real server, whose words these are.
 *
 * @group integration
 */
final class FailedStatementNamesNoValueIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const SECRET = "o'brien@example.net";

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        self::q('CREATE TEMPORARY TABLE p202_no_value_probe (email VARCHAR(190) NOT NULL, n TINYINT NOT NULL DEFAULT 0,'
            . ' short VARCHAR(3) NULL, at DATETIME NULL, UNIQUE KEY uniq_probe_email (email)) ENGINE=InnoDB');
        self::q('INSERT INTO p202_no_value_probe (email) VALUES (' . self::str(self::SECRET) . ')');
    }

    /** @return array<string, array{string, string, list<string>}> SQL, value, what the message still says */
    public static function refusals(): array
    {
        $insert = "INSERT INTO p202_no_value_probe (email, %s) VALUES ('other', ?)";

        return [
            'a duplicate' => ['INSERT INTO p202_no_value_probe (email) VALUES (?)', self::SECRET, ['uniq_probe_email', '[errno 1062]']],
            'not a number' => [sprintf($insert, 'n'), self::SECRET, ['[errno 1366]']],
            'not a date' => [sprintf($insert, 'at'), self::SECRET, ['[errno 1292]']],
            'too long' => [sprintf($insert, 'short'), self::SECRET, ["'short'", '[errno 1406]']],
            'out of range' => [sprintf($insert, 'n'), '98765', ["'n'", '[errno 1264]']],
        ];
    }

    /**
     * @dataProvider refusals
     * @param list<string> $says
     */
    public function testTheMessageHasNoValue(string $sql, string $value, array $says): void
    {
        $conn = new Connection(self::requireScratch());
        $stmt = $conn->prepareWrite($sql);
        $conn->bind($stmt, 's', [$value]);
        try {
            $conn->execute($stmt);
        } catch (QueryException $refused) {
            self::assertStringStartsWith('MySQL execute failed: ', $refused->getMessage());
            foreach ($value === self::SECRET ? ['brien', 'example.net'] : [$value] as $part) {
                self::assertStringNotContainsString($part, $refused->getMessage());
            }
            foreach ($says as $said) {
                self::assertStringContainsString($said, $refused->getMessage());
            }

            return;
        }
        self::fail('the server took it');
    }

    public function testAStatementThatCannotBePreparedStillNamesTheColumn(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage("Unknown column 'nowhere'");
        (new Connection(self::requireScratch()))->prepareRead('SELECT nowhere FROM p202_no_value_probe WHERE email = ?');
    }
}
