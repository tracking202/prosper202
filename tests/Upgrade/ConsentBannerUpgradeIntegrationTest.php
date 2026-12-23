<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Consent\BannerSettings;

/**
 * The 1.9.81 rung adds the visitor consent settings to 202_users_pref: an
 * account already there gets the built-in banner off (its pages may already
 * show a banner of their own) and the consent tool readers on; an account
 * made after the upgrade gets the banner on (the column's DEFAULT); and the
 * upgraded table is the installed one column for column. Run as the upgrade
 * page runs it (fixtures/ladder-runner.php), from 1.9.80 and from an
 * install old enough to meet the table first in the 1.9.76 step.
 *
 * @group integration
 */
final class ConsentBannerUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USERS = [5911, 5912];
    private const LATER = 5913;
    private const BANNER = 'user_pref_consent_banner';
    private const TOOLS = 'user_pref_consent_tools';

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    /** @var list<array<string, mixed>> the installer's columns */
    private static array $installed = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $found = self::$db->query('SELECT version FROM 202_version');
        if (!$found instanceof \mysqli_result) {
            throw new \RuntimeException('202_version could not be read: ' . self::$db->error);
        }
        self::$versions = array_column($found->fetch_all(MYSQLI_ASSOC), 'version');
        self::$installed = self::columns();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::removeRows();
        self::q('DELETE FROM 202_version');
        foreach (self::$versions ?? [] as $version) {
            self::row('202_version', ['version' => $version]);
        }
        $after = self::columns();
        self::$db->close();
        self::$db = null;
        self::assertSame(self::$installed, $after, 'the scratch table is left as the installer made it');
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::removeRows();
        self::dropConsentColumns();
        foreach (self::USERS as $user) {
            self::row('202_users_pref', ['user_id' => $user]);
        }
        self::stored('1.9.80');
    }

    /** @return list<string> */
    private static function consentColumns(): array
    {
        return [...BannerSettings::SWITCH_COLUMNS, ...array_keys(BannerSettings::TEXT_COLUMNS),
            BannerSettings::POLICY_URL_COLUMN];
    }

    private static function dropConsentColumns(): void
    {
        $present = array_column(self::columns(), 'COLUMN_NAME');
        // 1.9.83's columns too: no install has them without the consent ones.
        $drop = array_values(array_intersect(
            [...self::consentColumns(), ...\Prosper202\Http\PrivacyPurpose::columns(),
                'user_pref_consent_signals', 'user_pref_visitor_cookie_days',
            ...array_keys(\Prosper202\Privacy\RetentionWindows::SHORTEST)],
            $present
        ));
        if ($drop !== []) {
            $drops = array_map(static fn (string $c): string => "DROP COLUMN `$c`", $drop);
            self::q('ALTER TABLE 202_users_pref ' . implode(', ', $drops));
        }
    }

    /** @return list<array<string, mixed>> */
    private static function columns(): array
    {
        return self::$db->query("SELECT COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '202_users_pref'
            ORDER BY ORDINAL_POSITION")->fetch_all(MYSQLI_ASSOC);
    }

    private static function stored(string $version): void
    {
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => $version]);
    }

    /** @return array<int, array{int, int}> user => [banner, tools] */
    private static function settings(): array
    {
        $ids = implode(',', [...self::USERS, self::LATER]);
        $rows = self::$db->query('SELECT user_id, ' . self::BANNER . ' AS b, ' . self::TOOLS
            . " AS t FROM 202_users_pref WHERE user_id IN ($ids) ORDER BY user_id")->fetch_all(MYSQLI_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['user_id']] = [(int) $row['b'], (int) $row['t']];
        }

        return $out;
    }

    /** @return array{0: string, 1: string} what the runner printed, and what the ladder logged */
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

    private function assertUpgraded(string $out, string $err): void
    {
        self::assertSame('RETURNED true', $out, $err);
        self::assertSame('1.9.83', (string) self::$db->query('SELECT version FROM 202_version')->fetch_row()[0]);
        self::assertSame(self::$installed, self::columns(), 'the upgraded 202_users_pref is the installed one');
        self::assertStringNotContainsString('Prosper202 upgrade', $err, 'a rung that converged logs nothing');
    }

    public function testAnAccountAlreadyThereGetsNoBannerAndANewAccountGetsOne(): void
    {
        [$out, $err] = self::upgrade();
        $this->assertUpgraded($out, $err);
        self::assertSame([5911 => [0, 1], 5912 => [0, 1]], self::settings(), 'banner off, tool readers on');

        self::row('202_users_pref', ['user_id' => self::LATER]);
        self::assertSame([1, 1], self::settings()[self::LATER], 'an account made after the upgrade gets the banner');

        // A second run changes nothing, an account's own choice included.
        self::q('UPDATE 202_users_pref SET ' . self::BANNER . ' = 1 WHERE user_id = 5912');
        self::stored('1.9.80');
        [$out, $err] = self::upgrade();
        $this->assertUpgraded($out, $err);
        self::assertSame([5911 => [0, 1], 5912 => [1, 1], self::LATER => [1, 1]], self::settings());
    }

    public function testAnOlderInstallGetsTheBannerOffInTheEarlierStepThatReconcilesTheTable(): void
    {
        self::stored('1.9.76');
        [$out, $err] = self::upgrade();
        $this->assertUpgraded($out, $err);
        self::assertSame([5911 => [0, 1], 5912 => [0, 1]], self::settings());
    }

    /** A run that added the column and stopped before its DEFAULT was made on. */
    public function testARunThatStoppedHalfWayIsFinishedWithoutRewritingTheValues(): void
    {
        self::q('ALTER TABLE 202_users_pref ADD COLUMN `' . self::BANNER . "` tinyint(1) NOT NULL DEFAULT '0'"
            . ' AFTER `user_pref_privacy`');
        self::q('UPDATE 202_users_pref SET ' . self::BANNER . ' = 1 WHERE user_id = 5912');
        [$out, $err] = self::upgrade();
        $this->assertUpgraded($out, $err);
        self::assertSame([5911 => [0, 1], 5912 => [1, 1]], self::settings());
    }

    private static function removeRows(): void
    {
        self::q('DELETE FROM 202_users_pref WHERE user_id IN (' . implode(',', [...self::USERS, self::LATER]) . ')');
    }
}
