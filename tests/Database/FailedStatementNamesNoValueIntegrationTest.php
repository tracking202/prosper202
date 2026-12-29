<?php

declare(strict_types=1);

namespace Tests\Database;

use Api\V3\Support\MysqliStatements;
use Api\V3\Support\StatementHelpers;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;

/**
 * A statement Connection or the API's helpers ran and the server refused:
 * callers put the message in the error log, so it names the key or the column
 * and never a value that was sent. Asked of a real server, whose words these are, in
 * both error modes: the pages' (a false, which Connection reports) and PHP's
 * default, which the API runs in (the driver throws).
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
            'not a number' => [sprintf($insert, 'n'), self::SECRET, ['for column', 'n', '[errno 1366]']],
            'not a date' => [sprintf($insert, 'at'), self::SECRET, ['for column', 'at', '[errno 1292]']],
            'too long' => [sprintf($insert, 'short'), self::SECRET, ["'short'", '[errno 1406]']],
            'out of range' => [sprintf($insert, 'n'), '98765', ["'n'", '[errno 1264]']],
        ];
    }

    protected function tearDown(): void
    {
        mysqli_report(MYSQLI_REPORT_STRICT);
    }

    /**
     * @dataProvider refusals
     * @param list<string> $says
     */
    public function testTheMessageHasNoValue(string $sql, string $value, array $says): void
    {
        $refused = self::refusal($sql, $value);

        self::assertInstanceOf(QueryException::class, $refused);
        self::assertStringStartsWith('MySQL execute failed: ', $refused->getMessage());
        self::assertSaysWithoutTheValue($refused, $value, $says);
    }

    /**
     * @dataProvider refusals
     * @param list<string> $says
     */
    public function testTheDriversOwnExceptionHasNoValueEither(string $sql, string $value, array $says): void
    {
        self::requireScratch();
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $refused = self::refusal($sql, $value);

        self::assertInstanceOf(\mysqli_sql_exception::class, $refused);
        self::assertNull($refused->getPrevious(), 'the chain does not hold the message as sent');
        $errno = trim((string) array_pop($says), '[]');
        self::assertSame($errno, 'errno ' . $refused->getCode(), 'callers decide by the code');
        self::assertSaysWithoutTheValue($refused, $value, $says);
    }

    /**
     * The API's own helpers run a statement without Connection.
     *
     * @dataProvider refusals
     * @param list<string> $says
     */
    public function testTheApisStatementHelpersKeepNoValueEither(string $sql, string $value, array $says): void
    {
        $db = self::requireScratch();
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $errno = (int) filter_var((string) array_pop($says), FILTER_SANITIZE_NUMBER_INT);
        $helpers = [
            'StatementHelpers' => new class ($db) {
                use StatementHelpers;

                public function __construct(private readonly \mysqli $db)
                {
                }

                public function run(string $sql, string $value): void
                {
                    $stmt = $this->prepare($sql);
                    $this->bind($stmt, 's', $value);
                    $this->execute($stmt, 'Insert failed');
                    $stmt->close();
                }
            },
            'MysqliStatements' => new class ($db) {
                use MysqliStatements;

                public function __construct(private readonly \mysqli $db)
                {
                }

                public function run(string $sql, string $value): void
                {
                    $stmt = $this->prepare($sql);
                    $this->bind($stmt, 's', $value);
                    $this->execute($stmt, 'Insert failed');
                    $stmt->close();
                }
            },
        ];
        foreach ($helpers as $name => $helper) {
            try {
                $helper->run($sql, $value);
                self::fail("$name: the server took the value");
            } catch (\mysqli_sql_exception $refused) {
                self::assertSame($errno, $refused->getCode(), $name);
                self::assertNull($refused->getPrevious(), $name);
                self::assertSaysWithoutTheValue($refused, $value, $says);
            }
        }
    }

    /**
     * Through what writes the log line and the error list, each of which takes
     * the values out itself: what the first pass kept, the second keeps.
     *
     * @dataProvider refusals
     * @param list<string> $says
     */
    public function testTheLogLineAndTheErrorListSayTheSame(string $sql, string $value, array $says): void
    {
        $db = self::requireScratch();
        $config = dirname(__DIR__, 2) . '/202-config/';
        require_once $config . 'mysql-error-args.php';
        if (!function_exists('p202UncaughtLogLine')) {
            // The whole file redeclares the query helper connectScratch() makes.
            require_once dirname(__DIR__) . '/Config/fixtures/lift-function.php';
            eval(lift_function($config . 'functions-shared.php', 'p202UncaughtLogLine'));
        }
        foreach (self::modes() as $where => [$mode]) {
            mysqli_report($mode);
            $refused = self::refusal($sql, $value);
            $line = \p202UncaughtLogLine('The probe', $refused);
            self::assertStringContainsString($refused->getMessage(), $line, $where);
            self::assertStringNotContainsString('brien', $line, $where);
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        $refused = self::refusal($sql, $value);
        [$recorded] = \p202MysqlErrorRecorded($db, $sql, $refused->getMessage());
        foreach ($says as $said) {
            self::assertStringContainsString(trim($said, '[]'), $recorded);
        }
    }

    /**
     * A read refused after execute(): get_result() or fetch() throws the
     * driver's message, or answers false and leaves it on the statement. The
     * servers here quote no value at that point, so the statement is a
     * stand-in.
     *
     * @dataProvider readFailures
     */
    public function testAReadRefusedAfterItRanKeepsNoValue(string $read, string $at, bool $throws): void
    {
        $said = "Duplicate entry '" . self::SECRET . "' for key 'group_key'";
        $fails = static fn () => $throws ? throw new \mysqli_sql_exception($said, 1062) : false;
        $rows = $this->createMock(\mysqli_result::class);
        $rows->method('fetch_fields')->willReturn([(object) ['name' => 'email']]);
        $rows->method('fetch_assoc')->willReturnCallback($at === 'fetch_assoc' ? $fails : static fn () => null);
        $stmt = new class ($said, $rows, $at, $fails) {
            public int $errno = 1062;

            public function __construct(
                public string $error,
                private readonly \mysqli_result $rows,
                private readonly string $at,
                private readonly \Closure $fails
            ) {
            }

            public function execute(): bool
            {
                return true;
            }

            public function get_result(): \mysqli_result|false
            {
                return $this->at === 'get_result' ? ($this->fails)() : $this->rows;
            }

            public function result_metadata(): \mysqli_result
            {
                return $this->rows;
            }

            public function bind_result(mixed &...$to): bool
            {
                return true;
            }

            public function fetch(): ?bool
            {
                return $this->at === 'fetch' ? ($this->fails)() : null;
            }

            public function free_result(): void
            {
            }

            public function close(): bool
            {
                return true;
            }
        };
        $conn = new Connection($this->createMock(\mysqli::class));

        try {
            $read === 'eachRow' ? $conn->eachRow($stmt, static fn (array $row) => null) : $conn->fetchAll($stmt);
            self::fail('the read answered');
        } catch (QueryException | \mysqli_sql_exception $refused) {
            self::assertSame($throws, $refused instanceof \mysqli_sql_exception);
            self::assertSaysWithoutTheValue($refused, self::SECRET, ["Duplicate entry ? for key 'group_key'"]);
        }
    }

    /** @return array<string, array{string, string, bool}> the read, the call that fails, whether it throws */
    public static function readFailures(): array
    {
        return [
            'get_result() throws' => ['fetchAll', 'get_result', true],
            'get_result() answers false' => ['fetchAll', 'get_result', false],
            'fetch_assoc() answers false' => ['fetchAll', 'fetch_assoc', false],
            'fetch() throws' => ['eachRow', 'fetch', true],
            'fetch() answers false' => ['eachRow', 'fetch', false],
        ];
    }

    public function testTheApisReadHelpersKeepNoValueEither(): void
    {
        $stmt = $this->createMock(\mysqli_stmt::class);
        $stmt->method('get_result')->willReturnCallback(static fn () => throw new \mysqli_sql_exception(
            "Duplicate entry '" . self::SECRET . "' for key 'group_key'",
            1062
        ));
        $helpers = [
            'StatementHelpers' => new class () {
                use StatementHelpers;

                public function read(\mysqli_stmt $stmt): \mysqli_result
                {
                    return $this->resultOf($stmt, 'Read failed');
                }
            },
            'MysqliStatements' => new class () {
                use MysqliStatements;

                public function read(\mysqli_stmt $stmt): \mysqli_result
                {
                    return $this->result($stmt);
                }
            },
        ];
        foreach ($helpers as $name => $helper) {
            try {
                $helper->read($stmt);
                self::fail("$name answered");
            } catch (\mysqli_sql_exception $refused) {
                self::assertSame("Duplicate entry ? for key 'group_key'", $refused->getMessage(), $name);
                self::assertSame(1062, $refused->getCode(), $name);
            }
        }
    }

    /** @return array<string, array{int}> */
    public static function modes(): array
    {
        return ['a page' => [MYSQLI_REPORT_STRICT], 'the API' => [MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT]];
    }

    /**
     * An error found while the rows are read comes from get_result() or
     * fetch(), not from execute().
     *
     * @dataProvider modes
     */
    public function testAReadThatFailsPartWayIsStillToldAsAFailure(int $mode): void
    {
        $db = self::requireScratch();
        mysqli_report($mode);
        $conn = new Connection($db);
        $sql = 'SELECT email FROM p202_no_value_probe WHERE n = (SELECT ? UNION ALL SELECT ?)';
        foreach (['fetchAll', 'eachRow'] as $read) {
            $stmt = $conn->prepareRead($sql);
            $conn->bind($stmt, 'ss', [self::SECRET, 'x']);
            try {
                $read === 'fetchAll' ? $conn->fetchAll($stmt) : $conn->eachRow($stmt, static fn (array $row) => null);
                self::fail("$read answered");
            } catch (QueryException | \mysqli_sql_exception $refused) {
                self::assertStringContainsString('more than 1 row', $refused->getMessage(), $read);
            }
        }
    }

    /** eachRow()'s caller may throw anything: it comes out as thrown. */
    public function testWhatTheRowCallbackThrowsIsLeftAlone(): void
    {
        $conn = new Connection(self::requireScratch());
        $thrown = new \mysqli_sql_exception("Duplicate entry 'mine' for key 'k'", 1062);
        try {
            $conn->eachRow($conn->prepareRead('SELECT email FROM p202_no_value_probe'), static fn (array $row) => throw $thrown);
            self::fail('the callback did not throw');
        } catch (\mysqli_sql_exception $caught) {
            self::assertSame($thrown, $caught);
        }
    }

    /** @param list<string> $says */
    private static function assertSaysWithoutTheValue(\Throwable $refused, string $value, array $says): void
    {
        foreach ($value === self::SECRET ? ['brien', 'example.net'] : [$value] as $part) {
            self::assertStringNotContainsString($part, $refused->getMessage());
        }
        foreach ($says as $said) {
            self::assertStringContainsString($said, $refused->getMessage());
        }
    }

    private static function refusal(string $sql, string $value): \Throwable
    {
        $conn = new Connection(self::requireScratch());
        $stmt = $conn->prepareWrite($sql);
        $conn->bind($stmt, 's', [$value]);
        try {
            $conn->execute($stmt);
        } catch (QueryException | \mysqli_sql_exception $refused) {
            return $refused;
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
