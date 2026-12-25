<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;

/**
 * The 1.9.82 -> 1.9.83 rung makes the table of the Facebook Pixel
 * Assistant's values (Prosper202\Click\FacebookPixelValues) as the
 * installer does, empty: the cron job fills it.
 *
 * @group integration
 */
final class PixelValuesUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    public function testTheRungMakesTheInstalledTable(): void
    {
        $db = self::requireScratch();
        $shape = static fn (): string
            => (string) $db->query('SHOW CREATE TABLE 202_bot202_facebook_pixel_values')->fetch_row()[1];
        $installed = $shape();
        self::q('DROP TABLE 202_bot202_facebook_pixel_values');
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => '1.9.82']);

        foreach (['makes it', 'and runs again'] as $run) {
            [$out, $err] = self::upgrade();
            self::assertSame('RETURNED true', $out, $err);
            self::assertStringNotContainsString('Prosper202 upgrade', $err, 'a rung that converged logs nothing');
            self::assertSame($installed, $shape(), $run);
        }
        self::assertSame('1.9.83', $db->query('SELECT version FROM 202_version')->fetch_row()[0]);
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
