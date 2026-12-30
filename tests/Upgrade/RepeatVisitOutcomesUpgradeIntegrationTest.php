<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\RepeatVisitBackfill;
use Prosper202\Click\RepeatVisitOutcomes;
use Prosper202\DataEngine\ShowRows;
use Prosper202\Database\Connection;
use Prosper202\Database\Tables\ClickTables;
use Tests\Click\RepeatVisitFixture;

require_once dirname(__DIR__, 2) . '/202-config/static-endpoint-helpers.php';

/**
 * The 1.9.81 -> 1.9.82 rung makes the repeat visits' tables as the installer
 * does and marks the clicks already filtered for the cron job. Until it runs,
 * the reports read as 1.9.81 did and no write fails for the missing tables.
 *
 * @group integration
 */
final class RepeatVisitOutcomesUpgradeIntegrationTest extends TestCase
{
    use RepeatVisitFixture;

    private const TABLES = ['202_repeat_visit_outcomes', '202_repeat_visit_superseded', '202_repeat_visit_backfill'];

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            $found = self::$db->query('SELECT version FROM 202_version');
            self::$versions = $found instanceof \mysqli_result ? array_column($found->fetch_all(MYSQLI_ASSOC), 'version') : [];
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::makeTables();
        self::cleanUp();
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
        self::makeTables();
        self::cleanUp();
        self::seedAccounts();
    }

    private static function makeTables(): void
    {
        foreach (ClickTables::getDefinitions() as $definition) {
            if (in_array($definition->tableName, self::TABLES, true)) {
                self::q($definition->createStatement);
            }
        }
    }

    /** @return array<string, string> */
    private static function shape(): array
    {
        // The same server writes both, so its own text is compared.
        return array_combine(self::TABLES, array_map(
            static fn (string $t): string => (string) self::requireScratch()->query("SHOW CREATE TABLE $t")->fetch_row()[1],
            self::TABLES
        ));
    }

    private static function version(string $version): void
    {
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => $version]);
    }

    private static function upgrade(): void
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
        self::assertSame(0, proc_close($proc), $err);
        self::assertSame('RETURNED true', trim($out), $err);
    }

    public function testTheRungMakesTheTablesAndTheCronJobWorksOutWhatWasRecordedBeforeIt(): void
    {
        $fresh = self::shape();
        self::q('DROP TABLE ' . implode(', ', self::TABLES));
        self::version('1.9.81');

        // Before the upgrade: a conversion is recorded, its report row written, and show=real reads 202_dataengine.
        $real = self::click(1, 0);
        $repeat = self::click(2, 15, ['reason' => 'repeat_visit']);
        self::assertGreaterThan(0, self::convert($repeat, '25'));
        self::assertSame(['moved_to' => null, 'moved_from' => [], 'replaced' => []], RepeatVisitOutcomes::explain(self::conn(), $repeat));
        self::assertSame([], (new RepeatVisitOutcomes(self::conn()))->refreshRange(self::USER, 0, 2_000_000_000));
        self::assertTrue(ShowRows::of(self::conn(), self::USER, ['real'])->isPlain());

        self::upgrade();
        self::assertSame($fresh, self::shape(), 'as the installer makes them');
        $mark = self::$db->query('SELECT next_click_id, through_click_id, finished_at FROM 202_repeat_visit_backfill')->fetch_all(MYSQLI_ASSOC);
        self::assertCount(1, $mark);
        self::assertSame([$repeat, null], [(int) $mark[0]['through_click_id'], $mark[0]['finished_at']]);

        // A second run of the rung moves no mark.
        self::q('UPDATE 202_repeat_visit_backfill SET next_click_id = 5');
        self::version('1.9.81');
        self::upgrade();
        self::assertSame('5', (string) self::$db->query('SELECT next_click_id FROM 202_repeat_visit_backfill')->fetch_row()[0]);

        (new RepeatVisitBackfill(self::conn()))->run(time() + 60);
        self::assertSame($real, RepeatVisitOutcomes::explain(self::conn(), $repeat)['moved_to']);
        self::assertFalse(ShowRows::of(self::conn(), self::USER, ['real'])->isPlain());
    }

    public function testAnInstallWithNoFilteredClickHasNothingToWalk(): void
    {
        self::q('DELETE FROM 202_clicks_filter_reason');
        self::q('DROP TABLE ' . implode(', ', self::TABLES));
        self::version('1.9.81');
        self::upgrade();
        self::assertSame(0, self::$db->query('SELECT 1 FROM 202_repeat_visit_backfill')->num_rows);
        self::assertNull((new RepeatVisitBackfill(self::conn()))->progress());
    }
}
