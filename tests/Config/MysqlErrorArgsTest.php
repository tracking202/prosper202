<?php

declare(strict_types=1);

namespace Tests\Config;

use PHPUnit\Framework\TestCase;

/**
 * record_mysql_error() is called as ($sql), ($db, $sql) and ($db) alone, and
 * used to tell them apart by whether a second argument was passed: ($db)
 * alone took the ($sql) branch and cast the connection to a string, an
 * uncaught Error in place of the error page. p202MysqlErrorArgs() is how both
 * definitions now read their arguments.
 */
final class MysqlErrorArgsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../202-config/mysql-error-args.php';
    }

    /** @return array<string, array{int, string, string}> errno, the server's words, what is kept of them */
    public static function messages(): array
    {
        return [
            'a duplicate' => [1062, "Duplicate entry 'O'Brien' for key 't.uk'", "Duplicate entry ? for key 't.uk'"],
            'a duplicate Connection reports' => [
                1062,
                "MySQL execute failed: Duplicate entry 'a' for key 'b' for key 'uk' [errno 1062]",
                "MySQL execute failed: Duplicate entry ? for key 'uk' [errno 1062]",
            ],
            // Another language's sentence: everything quoted goes.
            'a duplicate, in German' => [1062, "Doppelter Eintrag 'x' für Schlüssel 'uk'", 'Doppelter Eintrag ?'],
            // MySQL quotes the column as it does the value; MariaDB writes backticks.
            'a number, MySQL' => [
                1366,
                "Incorrect integer value: 'a' for column 'x' at row 9' for column 'n' at row 1",
                "Incorrect integer value: ? for column 'n' at row 1",
            ],
            'a number, MariaDB' => [
                1366,
                "Incorrect integer value: 'v' for column `d`.`t`.`n` at row 1",
                'Incorrect integer value: ? for column `d`.`t`.`n` at row 1',
            ],
            'a date' => [
                1292,
                "MySQL execute failed: Incorrect datetime value: 'v' for column 'at' at row 1 [errno 1292]",
                "MySQL execute failed: Incorrect datetime value: ? for column 'at' at row 1 [errno 1292]",
            ],
            'a comparison' => [1292, "Truncated incorrect DOUBLE value: 'v'", 'Truncated incorrect DOUBLE value: ?'],
            'the key asked under another errno' => [1064, "Duplicate entry 'v' for key 'uk'", 'Duplicate entry ?'],
        ];
    }

    /**
     * Connection takes the values out and a logger takes them out again, so
     * the second pass changes nothing.
     *
     * @dataProvider messages
     */
    public function testARefusalKeepsItsNamesAndNoValueHoweverOftenItIsAsked(int $errno, string $said, string $kept): void
    {
        self::assertSame($kept, \p202FailedQueryMessage($errno, $said));
        self::assertSame($kept, \p202FailedQueryMessage($errno, $kept));
    }

    private static function connection(): \mysqli
    {
        // A mysqli the type check can see; nothing here talks to a server.
        return (new \ReflectionClass(\mysqli::class))->newInstanceWithoutConstructor();
    }

    /**
     * A pattern that fails (PCRE's backtrack limit, forced low here) names
     * itself in the logged statement instead of leaving it empty, which read
     * like a blank query.
     */
    public function testARedactionThatFailsIsNamedNotEmpty(): void
    {
        $run = static function (int $limit, string $statement): string {
            $code = 'require ' . var_export(dirname(__DIR__, 2) . '/202-config/mysql-error-args.php', true) . ';'
                . ' echo p202RedactedStatement(' . var_export($statement, true) . ');';

            return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d pcre.jit=0 -d pcre.backtrack_limit=' . $limit
                . ' -r ' . escapeshellarg($code) . ' 2>&1');
        };
        // Each reaches a different pattern before the limit stops it: the
        // whitespace collapse, the cut where two readings of a quote part, and
        // the cut to length that keeps a character whole.
        $statements = [
            'SELECT a,   b FROM t WHERE x = 1 ' . str_repeat('AND z = 3 ', 80),
            "SELECT 'a\\', k='s3cr3t'",
            str_repeat('é', 400),
        ];
        foreach ($statements as $statement) {
            $failed = $run(1, $statement);
            self::assertStringStartsWith(
                '(a statement of ' . strlen($statement) . ' bytes, not shown: ',
                $failed,
                $statement . ' => ' . $failed
            );
        }
        $shown = $run(1000000, $statements[0]);
        self::assertStringStartsWith('SELECT a, b FROM t WHERE x = 1 AND z = 3', $shown);
        self::assertSame(500, strlen($shown), 'cut to 500 bytes');
        self::assertSame('SELECT ?…', $run(1000000, $statements[1]), 'only what both readings keep');
        $multibyte = $run(1000000, $statements[2]);
        self::assertLessThanOrEqual(500, strlen($multibyte));
        self::assertTrue(mb_check_encoding($multibyte, 'UTF-8'), 'no character cut in half');
    }

    public function testAConnectionAloneIsTheConnectionNotAStatement(): void
    {
        $db = self::connection();

        [$resolved, $sql] = p202MysqlErrorArgs($db);

        self::assertSame($db, $resolved);
        self::assertSame('(statement not given)', $sql);
    }

    public function testAConnectionAndAStatementAreBoth(): void
    {
        $db = self::connection();

        [$resolved, $sql] = p202MysqlErrorArgs($db, 'SELECT 1');

        self::assertSame($db, $resolved);
        self::assertSame('SELECT 1', $sql);
    }

    public function testAStatementAloneLeavesTheConnectionToTheCaller(): void
    {
        [$resolved, $sql] = p202MysqlErrorArgs('SELECT 2');

        self::assertNull($resolved);
        self::assertSame('SELECT 2', $sql);
    }

    public function testSomethingThatIsNeitherIsNamedNotCast(): void
    {
        // aff_networks.php passed the query's result (false) as the statement.
        [$resolved, $sql] = p202MysqlErrorArgs(false);
        self::assertNull($resolved);
        self::assertSame('(statement not given: got bool)', $sql);

        // An object with no __toString() is named, never cast (the cast is the fatal).
        [, $sql] = p202MysqlErrorArgs(new \stdClass());
        self::assertSame('(statement not given: got stdClass)', $sql);

        // A connection in the statement position is not the statement either.
        [$resolved, $sql] = p202MysqlErrorArgs(null, self::connection());
        self::assertNull($resolved);
        self::assertSame('(statement not given: got mysqli)', $sql);
    }
}
