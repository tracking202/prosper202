<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\License\Entitlement\LicenceView;
use Prosper202\License\Entitlement\MysqlEntitlementStore;
use Prosper202\License\Entitlement\Standing;
use Prosper202\License\InstallLicence;
use Prosper202\License\MysqlLicenceAnswerStore;
use Prosper202\License\PaidLicence;
use Prosper202\License\ShellAccessCache;
use Tests\License\Entitlement\Vectors;

/**
 * The 1.9.82 -> 1.9.83 rung makes the signed licence's two tables as the
 * installer does, and an install whose key was last said to be paid is still
 * licensed and still Pro after it: the tables are empty, and an empty one
 * decides nothing.
 *
 * @group integration
 */
final class LicenceEntitlementUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const array TABLES = ['202_licence_entitlement', '202_licence_revocations'];
    private const string KEY = 'upgrade-paying-customer';

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    public function testTheRungMakesTheTablesAndAPayingCustomerStaysPro(): void
    {
        self::requireScratch();
        $fresh = $this->shapes();
        foreach (self::TABLES as $table) {
            self::q("DROP TABLE $table");
        }
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => '1.9.82']);
        self::user(1);
        self::q('UPDATE 202_users SET p202_customer_api_key = ' . self::str(self::KEY) . ' WHERE user_id = 1');
        self::row('202_licence_answers', [
            'key_sha256' => hash('sha256', self::KEY), 'valid_yes' => 1, 'valid_at' => time() - 86400,
            'paid_yes' => 1, 'paid_at' => time() - 86400,
        ]);

        [$out, $err] = self::upgrade();
        self::assertSame('RETURNED true', $out, $err);
        self::assertStringNotContainsString('Prosper202 upgrade', $err, 'a rung that converged logs nothing');
        self::assertSame($fresh, $this->shapes(), 'the tables are the installed ones');
        self::assertSame('1.9.84', self::requireScratch()->query('SELECT version FROM 202_version')->fetch_row()[0]);

        $held = InstallLicence::of(self::requireScratch())->state();
        self::assertFalse($held->admits());
        self::assertNull($held->settledUntil());
        self::assertTrue(PaidLicence::ofThisInstall(self::requireScratch()));
        self::assertTrue(ShellAccessCache::validWithinGrace(
            new MysqlLicenceAnswerStore(self::requireScratch()),
            self::KEY,
            null,
            $held->settledUntil()
        ));

        // The same install under a release that has a root, with no tracking domain saved.
        self::q("UPDATE 202_users_pref SET user_tracking_domain = '' WHERE user_id = 1");
        $held = (new InstallLicence(
            self::requireScratch(),
            new MysqlEntitlementStore(new Connection(self::requireScratch())),
            Vectors::roots()
        ))->state();
        self::assertSame(Standing::None, $held->standing);
        self::assertNull($held->settledUntil(), 'so the answer it had still licenses it');
        self::assertStringContainsString('No tracking domain is saved', LicenceView::of($held)['what_to_do']);

        [$out] = self::upgrade();
        self::assertSame('RETURNED true', $out, 'and runs again');
    }

    /** @return array<string, string> */
    private function shapes(): array
    {
        $shapes = [];
        foreach (self::TABLES as $table) {
            $shapes[$table] = (string) self::requireScratch()->query("SHOW CREATE TABLE $table")->fetch_row()[1];
        }

        return $shapes;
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
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");

        return [trim($out), $err];
    }
}
