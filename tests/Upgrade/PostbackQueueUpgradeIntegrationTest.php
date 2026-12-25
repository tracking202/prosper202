<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;

/**
 * The 1.9.82 -> 1.9.83 rung makes the postback queue as the installer does and
 * leaves its switch off for the accounts already there; a rerun keeps what
 * waits and what an account chose.
 *
 * @group integration
 */
final class PostbackQueueUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 8199;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public function testTheRungMakesTheQueueWithItsSwitchOff(): void
    {
        self::requireScratch();
        $versions = self::rows('SELECT version FROM 202_version');
        $installed = [self::shape('202_postback_queue'), self::shape('202_users_pref')];
        self::q('DROP TABLE 202_postback_queue');
        self::q('ALTER TABLE 202_users_pref DROP COLUMN user_pref_fast_postbacks');
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::USER);
        try {
            foreach (['0', '1'] as $chosen) {
                self::q('DELETE FROM 202_version');
                self::row('202_version', ['version' => '1.9.82']);
                [$out, $err] = self::upgrade();
                self::assertSame('RETURNED true', $out, $err);
                self::assertStringNotContainsString('Prosper202 upgrade', $err);
                self::assertSame($installed, [self::shape('202_postback_queue'), self::shape('202_users_pref')]);
                self::assertSame(
                    [['user_pref_fast_postbacks' => $chosen]],
                    self::rows('SELECT user_pref_fast_postbacks FROM 202_users_pref WHERE user_id = ' . self::USER)
                );
                if ($chosen === '0') {
                    self::q('UPDATE 202_users_pref SET user_pref_fast_postbacks = 1 WHERE user_id = ' . self::USER);
                    self::q("INSERT INTO 202_postback_queue SET user_id = 1, click_id = 1, endpoint = 'pb', status = 'queued', next_attempt_at = 0, received_at = 0");
                }
            }
            self::assertCount(1, self::rows('SELECT 1 FROM 202_postback_queue'));
        } finally {
            self::q('DELETE FROM 202_version');
            foreach ($versions as $version) {
                self::row('202_version', $version);
            }
        }
    }

    /** @return list<array<string, string|null>> */
    private static function rows(string $sql): array
    {
        $result = self::$db->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $result, (string) self::$db->error);

        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /** @return list<array<string, string|null>> */
    private static function shape(string $table): array
    {
        return self::rows('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, COLUMN_KEY FROM information_schema.COLUMNS'
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' ORDER BY COLUMN_NAME");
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
        $said = [trim((string) stream_get_contents($pipes[1])), (string) stream_get_contents($pipes[2])];
        self::assertNotSame(2, proc_close($proc), $said[1]);

        return $said;
    }
}
