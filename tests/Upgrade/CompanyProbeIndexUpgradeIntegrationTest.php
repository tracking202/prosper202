<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;

/**
 * The 1.9.81 -> 1.9.82 rung adds 202_customers' user_company_string index
 * (the company-linking probe's, Prosper202\Ltv\LtvMaintenance::COMPANY_PROBE)
 * to a database stored at 1.9.81, whose table lacks it, and a rerun of the
 * upgrade is a no-op. Run through the ladder itself, not the reconciler.
 *
 * @group integration
 */
final class CompanyProbeIndexUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $found = self::$db->query('SELECT version FROM 202_version');
        $rows = $found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [];
        self::$versions = array_column($rows, 'version');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::q('DELETE FROM 202_version');
        foreach (self::$versions ?? [] as $version) {
            self::row('202_version', ['version' => $version]);
        }
        self::$db->close();
        self::$db = null;
    }

    public function testTheRungFrom1981AddsTheIndexAndARerunChangesNothing(): void
    {
        self::requireScratch();
        $fresh = self::shape();
        self::assertStringContainsString('KEY `user_company_string`', $fresh, 'the installer makes the index');

        // The 1.9.81 shape: the table without the index.
        self::q('ALTER TABLE 202_customers DROP INDEX user_company_string');
        self::assertStringNotContainsString('user_company_string', self::shape());
        self::version('1.9.81');

        for ($pass = 1; $pass <= 2; $pass++) {
            [$out, $err] = self::upgrade();
            self::assertSame('RETURNED true', $out, $err);
            self::assertStringNotContainsString('Prosper202 upgrade', $err, "pass $pass: a rung that converged logs nothing");
            self::assertSame('1.9.82', self::storedVersion(), "pass $pass");
            self::assertSame($fresh, self::shape(), "pass $pass: the table is the installed one");
        }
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

    private static function shape(): string
    {
        $ddl = self::$db->query('SHOW CREATE TABLE 202_customers');
        self::assertInstanceOf(\mysqli_result::class, $ddl);

        return (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $ddl->fetch_row()[1]);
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
