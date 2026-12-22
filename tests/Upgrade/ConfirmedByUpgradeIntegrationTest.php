<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\BotHold;
use Prosper202\Conversion\Ledger\ConfirmedBy;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;

/**
 * The 1.9.82 upgrade adds what proved each conversion's report
 * (confirmed_by). Until it runs, the new code records conversions all the
 * same, and a row it finds afterwards says nothing was recorded.
 *
 * @group integration
 */
final class ConfirmedByUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990402;
    private const CLICK = 99040201;

    /** @var list<string> 202_version as this class found it, put back after */
    private static array $versions = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $found = self::$db->query('SELECT version FROM 202_version');
        self::$versions = $found instanceof \mysqli_result ? array_column($found->fetch_all(MYSQLI_ASSOC), 'version') : [];
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::q('DELETE FROM 202_version');
        foreach (self::$versions as $version) {
            self::row('202_version', ['version' => $version]);
        }
        self::$db->close();
        self::$db = null;
    }

    public function testConversionsAreRecordedBeforeTheUpgradeAndReadAsNotConfirmedAfterIt(): void
    {
        $db = self::requireScratch();
        self::version('1.9.81');
        foreach (['202_conversion_logs', '202_goal_events'] as $table) {
            self::q("ALTER TABLE $table DROP COLUMN confirmed_by");
        }
        $columns = 'click_id = ' . self::CLICK . ', user_id = ' . self::USER . ', aff_campaign_id = 0, landing_page_id = 0, ppc_account_id = 0,'
            . ' click_cpc = 0, click_payout = 1, click_lead = 0, click_filtered = 1, click_bot = 1, click_time = ' . (time() - 600);
        self::q("INSERT INTO 202_clicks SET $columns, rotator_id = 0, rule_id = 0");
        self::q("INSERT INTO 202_clicks_spy SET $columns");
        try {
            $conn = new Connection($db);
            self::assertFalse(ConfirmedBy::columnPresent($conn));
            self::assertFalse(ConfirmedBy::goalEventsColumnPresent($conn));
            $sale = ['click_id' => self::CLICK, 'payout' => '7', 'transaction_id' => 'U1', 'source' => 'postback', 'confirmed_by' => ConfirmedBy::TOKEN];
            $first = (new MysqlConversionRepository($conn))->record(self::USER, $sale, MatchMethod::CLICK_ID);
            self::assertGreaterThan(0, $first['convId']);
            self::assertTrue((new MysqlConversionRepository($conn))->record(self::USER, $sale, MatchMethod::CLICK_ID)['duplicate']);

            [$out, $err] = self::upgrade();
            self::assertSame('RETURNED true', $out, $err);
            self::assertSame('1.9.82', self::storedVersion());
            self::assertTrue(ConfirmedBy::columnPresent($conn));
            self::assertTrue(ConfirmedBy::goalEventsColumnPresent($conn));
            self::assertSame('', self::confirmedBy());
            self::assertStringContainsString('nothing on record shows', (string) BotHold::reasonFor($conn, self::USER, self::CLICK, ConfirmedBy::fromStored(self::confirmedBy())));

            // The network sending the sale again confirms it.
            self::assertTrue((new MysqlConversionRepository($conn))->record(self::USER, $sale, MatchMethod::CLICK_ID)['duplicate']);
            self::assertSame('token', self::confirmedBy());

            // A retry of the upgrade keeps it.
            self::version('1.9.81');
            [$out, $err] = self::upgrade();
            self::assertSame('RETURNED true', $out, $err);
            self::assertSame('token', self::confirmedBy());
        } finally {
            foreach (['202_conversion_logs', '202_clicks', '202_clicks_spy', '202_click_latest_visits', '202_dataengine'] as $table) {
                self::q("DELETE FROM $table WHERE click_id = " . self::CLICK);
            }
            self::q('DELETE FROM 202_dirty_hours WHERE user_id = ' . self::USER);
        }
    }

    private static function confirmedBy(): string
    {
        $found = self::$db->query('SELECT confirmed_by FROM 202_conversion_logs WHERE click_id = ' . self::CLICK);
        self::assertInstanceOf(\mysqli_result::class, $found);

        return (string) $found->fetch_row()[0];
    }

    private static function version(string $version): void
    {
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => $version]);
    }

    private static function storedVersion(): string
    {
        $found = self::$db->query('SELECT version FROM 202_version LIMIT 1');
        self::assertInstanceOf(\mysqli_result::class, $found);

        return (string) $found->fetch_row()[0];
    }

    /** @return array{string, string} what the runner printed, and what was logged */
    private static function upgrade(): array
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
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");

        return [trim($out), $err];
    }
}
