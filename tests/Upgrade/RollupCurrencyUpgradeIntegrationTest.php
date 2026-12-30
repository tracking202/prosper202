<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\PrereleaseRepair;

/**
 * The report rollup's currency on a database that was upgraded, or stamped
 * 1.9.82, before the column came: added by the step's list, its place in the
 * key by RollupCurrencySchema, no row touched, and nothing left for the
 * ladder to ask for again.
 *
 * @group integration
 */
final class RollupCurrencyUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990743;
    private const NO_KEY = 'ALTER TABLE 202_attribution_rollup DROP PRIMARY KEY, ADD PRIMARY KEY (user_id, part, dim, model_id, grain, bucket, key_null, dim_key)';
    private const NO_COLUMN = 'ALTER TABLE 202_attribution_rollup DROP COLUMN currency';
    private const NO_STATE = 'ALTER TABLE 202_attribution_rollup_state DROP COLUMN unlabelled_currency';

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    /** @return array<string, array{string, list<string>}> */
    public static function databases(): array
    {
        return [
            '1.9.81' => ['1.9.81', [self::NO_KEY, self::NO_COLUMN, self::NO_STATE]],
            'stamped 1.9.82 before the change' => ['1.9.82', [self::NO_KEY, self::NO_COLUMN, self::NO_STATE]],
            'stamped 1.9.83 before the change' => ['1.9.83', [self::NO_KEY, self::NO_COLUMN, self::NO_STATE]],
            '1.9.82 with the column and not the key' => ['1.9.82', [self::NO_KEY]],
            '1.9.82 with the rollup and not its state' => ['1.9.82', [self::NO_STATE]],
        ];
    }

    /**
     * @dataProvider databases
     * @param list<string> $damage
     */
    public function testTheCurrencyIsAddedAndTheOldRowsKept(string $stamp, array $damage): void
    {
        $db = self::requireScratch();
        $versions = $db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC);
        $fresh = self::shape();
        self::assertStringContainsString('`dim_key`,`currency`', $fresh);
        self::assertFalse(PrereleaseRepair::needed($db, '1.9.80'));
        try {
            self::forget();
            self::q('DELETE FROM 202_schema_repairs');
            foreach ($damage as $sql) {
                self::q($sql);
            }
            self::q('DELETE FROM 202_version');
            self::row('202_version', ['version' => $stamp]);
            self::q('DELETE FROM 202_schema_repairs'); // an early build's database has no record of this version's step
            self::q('INSERT INTO 202_attribution_rollup (user_id, part, dim, model_id, grain, bucket, key_null, dim_key, n, credit, revenue, cost)
                VALUES (' . self::USER . ', 1, 1, 7, 0, 472222, 0, 3, 0, 1.5, 12.5, 0)');
            self::q('INSERT INTO 202_attribution_rollup_state (user_id, built_through_hour, updated_at) VALUES (' . self::USER . ', 472223, 1)');
            self::assertStringContainsString('RETURNED true', self::runLadder('--needed'));

            self::assertStringContainsString('RETURNED true', self::runLadder());

            self::assertSame('1.9.80', $db->query('SELECT version FROM 202_version')->fetch_row()[0]);
            self::assertStringContainsString('RETURNED false', self::runLadder('--needed'));
            self::assertSame($fresh, self::shape());
            self::assertSame([['?', '12.50000', null]], $db->query('SELECT r.currency, r.revenue, s.unlabelled_currency FROM 202_attribution_rollup r
                JOIN 202_attribution_rollup_state s ON s.user_id = r.user_id WHERE r.user_id = ' . self::USER)->fetch_all(MYSQLI_NUM), 'said to be in no known currency');
        } finally {
            self::shape() === $fresh || self::runLadder();
            self::forget();
            self::q('DELETE FROM 202_version');
            foreach ($versions as $row) {
                self::row('202_version', $row);
            }
        }
    }

    private static function forget(): void
    {
        // Every account's: rows in two currencies do not fit the key before it.
        self::q('DELETE FROM 202_attribution_rollup');
        self::q('DELETE FROM 202_attribution_rollup_state');
    }

    private static function shape(): string
    {
        $db = self::requireScratch();

        return $db->query('SHOW CREATE TABLE 202_attribution_rollup')->fetch_row()[1] . $db->query('SHOW CREATE TABLE 202_attribution_rollup_state')->fetch_row()[1];
    }

    private static function runLadder(string ...$args): string
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv()
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), "$stdout $stderr");

        return (string) $stdout;
    }
}
