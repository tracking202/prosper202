<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Http\PrivacyPurpose;
use Prosper202\Http\PrivacyRules;
use Prosper202\Http\PrivacySetting;
use Prosper202\Http\PrivacySwitches;

/**
 * The 1.9.83 rung splits the privacy setting by purpose, and every account
 * reads as it did before.
 *
 * @group integration
 */
final class PrivacySwitchesUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    /** user => the setting stored before the upgrade */
    private const USERS = [5921 => 'disabled', 5922 => 'eu', 5923 => 'all', 5924 => 'EU'];

    /** @var list<string>|null */
    private static ?array $versions = null;

    /** @var list<array<string, mixed>> the installer's columns */
    private static array $installed = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $found = self::$db->query('SELECT version FROM 202_version');
        self::assertInstanceOf(\mysqli_result::class, $found);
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
        self::$db->close();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::removeRows();
        $present = array_column(self::columns(), 'COLUMN_NAME');
        foreach (array_intersect(self::added(), $present) as $column) {
            self::q("ALTER TABLE 202_users_pref DROP COLUMN `$column`");
        }
        foreach (self::USERS as $user => $setting) {
            self::row('202_users_pref', ['user_id' => $user, 'user_pref_privacy' => $setting]);
        }
        self::stored('1.9.82');
    }

    /** @return list<string> the columns 1.9.83 adds */
    private static function added(): array
    {
        return [...PrivacyPurpose::columns(), 'user_pref_consent_signals', 'user_pref_visitor_cookie_days',
            ...array_keys(\Prosper202\Privacy\RetentionWindows::SHORTEST)];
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

    private static function removeRows(): void
    {
        self::q('DELETE FROM 202_users_pref WHERE user_id IN (' . implode(',', array_keys(self::USERS)) . ')');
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
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");
        self::assertSame('RETURNED true', trim($out), $err);
        self::assertStringNotContainsString('Prosper202 upgrade', $err, 'a rung that converged logs nothing');
        self::assertSame('1.9.83', (string) self::$db->query('SELECT version FROM 202_version')->fetch_row()[0]);
        self::assertSame(self::$installed, self::columns(), 'the upgraded table is the installed one');
    }

    /** @return array<string, string> */
    private static function row4(int $user): array
    {
        return self::$db->query('SELECT user_pref_privacy, ' . implode(', ', PrivacyPurpose::columns())
            . ' FROM 202_users_pref WHERE user_id = ' . $user)->fetch_assoc();
    }

    public function testEveryAccountReadsAsItDidBefore(): void
    {
        $conn = new Connection(self::$db);
        $before = [];
        foreach (array_keys(self::USERS) as $user) {
            $before[$user] = PrivacySetting::switchesOrFail($conn, $user)->columns();
        }
        self::upgrade();
        foreach (self::USERS as $user => $setting) {
            self::assertSame($before[$user], PrivacySetting::switchesOrFail($conn, $user)->columns(), "user $user");
            $held = in_array($setting, PrivacySetting::SETTINGS, true) ? $setting : 'all';
            self::assertSame(
                ['user_pref_privacy' => $setting] + array_fill_keys(PrivacyPurpose::columns(), $held),
                self::row4($user),
                'each switch holds what the setting read as'
            );
        }
    }

    public function testASecondRunKeepsAChoiceMadeSince(): void
    {
        self::upgrade();
        $conn = new Connection(self::$db);
        $split = $conn->transaction(static fn (): array => PrivacySetting::withChangedColumns(
            $conn,
            5922,
            ['user_pref_privacy_cookies' => 'disabled']
        ));
        self::assertSame(
            ['user_pref_privacy_cookies' => 'disabled', 'user_pref_privacy' => 'eu',
                'user_pref_privacy_masking' => 'eu', 'user_pref_privacy_consent' => 'eu'],
            $split
        );
        $sets = array_map(static fn (string $c, string $v): string => "`$c` = '$v'", array_keys($split), $split);
        self::q('UPDATE 202_users_pref SET ' . implode(', ', $sets) . ' WHERE user_id = 5922');
        self::stored('1.9.82');
        self::upgrade();
        self::assertSame('disabled', self::row4(5922)['user_pref_privacy_cookies']);
        self::assertSame('disabled', PrivacySwitches::fromRow(self::row4(5922))->cookies);
    }

    public function testConsentCookiesAreReadOnlyWhereVisitorsWereAlreadyAsked(): void
    {
        self::q('UPDATE 202_users_pref SET user_pref_consent_tools = 0 WHERE user_id = 5923');
        self::upgrade();
        $conn = new Connection(self::$db);
        $rules = static fn (int $user): PrivacyRules => PrivacySetting::rulesOrFail($conn, $user);
        self::assertSame('restricted', $rules(5922)->signals);
        self::assertSame('off', $rules(5923)->signals, 'an account that turned its consent tools off');
        self::assertSame('disabled', $rules(5921)->switches->consent, 'nobody is asked who was not');
        self::assertSame(180, $rules(5921)->cookieDays);
    }
}
