<?php

declare(strict_types=1);

namespace Tests\Config;

use PHPUnit\Framework\TestCase;

/**
 * The click path's prepared reads answer what the unprepared ones did. A
 * prepared statement answers an integer column as an int, and its readers
 * compare with === and hand values to string functions under strict_types;
 * every value stays text or null. The cache keeps them as long as before,
 * each under its statement and ids, and a failed read is logged and throws.
 *
 * Run in a child process; see fixtures/prepared-read-runner.php.
 *
 * @group integration
 */
final class PreparedReadIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    /** @var array<string, mixed> */
    private static array $ran;
    private static string $logged;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            self::markTestSkipped('No test database configured (set P202_TEST_DB_HOST).');
        }
        self::$db->close();
        self::$db = null;
        $log = tempnam(sys_get_temp_dir(), 'p202-pr-');
        self::assertIsString($log);
        try {
            $process = proc_open(
                [
                    PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=' . $log, '-d', 'display_errors=stderr',
                    __DIR__ . '/fixtures/prepared-read-runner.php',
                ],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            self::assertIsResource($process);
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            proc_close($process);
            self::$logged = (string) file_get_contents($log);
        } finally {
            unlink($log);
        }
        $ran = json_decode($out, true);
        self::assertIsArray($ran, $out . $err . self::$logged);
        self::$ran = $ran;
    }

    public function testEveryValueIsTheTextTheUnpreparedReadAnswers(): void
    {
        self::assertSame(self::$ran['row_query'], self::$ran['row']);
        self::assertSame(self::$ran['rows_query'], self::$ran['rows']);
        self::assertCount(3, self::$ran['rows']);
        self::assertSame(
            ['1', '7', '1', '0.37000', 'one', "O'Brien é", '1', '2026-12-01 10:00:00', null, '0', '2'],
            array_values(self::$ran['row'])
        );
    }

    public function testNoRowIsNullAndNoRowsAnEmptyList(): void
    {
        self::assertNull(self::$ran['no_row']);
        self::assertSame([], self::$ran['no_rows']);
        self::assertSame(0, self::$ran['uncached'], '0 minutes keeps nothing');
    }

    public function testEachReadIsKeptUnderItsStatementAndIds(): void
    {
        $first = [['name' => 'one'], ['name' => ''], null, [['name' => 'one'], ['name' => '']]];
        self::assertSame($first, self::$ran['cached']);
        self::assertSame([3, 3, 3, 1], self::$ran['minutes'], 'three minutes for a row, one for a list');
        self::assertSame($first, self::$ran['cached_again'], 'the kept answers, a missing row among them');
        $changed = ['name' => 'changed'];
        self::assertSame([$changed, $changed, null, [$changed, $changed]], self::$ran['cache_down']);
    }

    public function testAFailedReadIsLoggedWithItsCallerAndThrows(): void
    {
        $failures = [
            'prepare' => 'Failed to prepare MySQL statement: Unknown column',
            'execute' => 'MySQL get_result failed: Subquery returns more than 1 row',
        ];
        foreach ($failures as $what => $message) {
            self::assertSame(\Prosper202\Database\Exceptions\QueryException::class, self::$ran[$what][0]);
            $said = (string) self::$ran[$what][1];
            self::assertStringStartsWith($message, $said);
            self::assertMatchesRegularExpression(
                '/MySQL query failed at prepared-read-runner\.php:\d+: ' . preg_quote($said, '/') . ' \| SELECT /',
                self::$logged
            );
        }
    }
}
