<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;

/**
 * Tracker and redirector public ids already held by more than one record
 * are counted in the 1.9.81 rung's log and left as they are: which record
 * should keep one is not the upgrade's to choose (CLAUDE.md #27), and the
 * click endpoints read the oldest (documentation/invariants/schema.md,
 * SCHEMA-23, -24).
 *
 * @group integration
 */
final class SharedPublicIdsReportUpgradeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USERS = [990811, 990812];
    private const SHARED = 990813;

    /** @var list<string>|null */
    private static ?array $versions = null;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $found = self::$db->query('SELECT version FROM 202_version');
        self::$versions = array_column($found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [], 'version');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::clear();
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
        self::clear();
    }

    private static function clear(): void
    {
        self::q('DELETE FROM 202_rotators WHERE user_id IN (' . implode(', ', self::USERS) . ')');
        self::q('DELETE FROM 202_trackers WHERE user_id IN (' . implode(', ', self::USERS) . ')');
    }

    public function testSharedIdsAreCountedAndKept(): void
    {
        foreach (self::USERS as $user) {
            self::q('INSERT INTO 202_rotators (public_id, user_id, name) VALUES (' . self::SHARED . ", $user, 'shared')");
            self::q("INSERT INTO 202_trackers SET user_id = $user, tracker_id_public = " . self::SHARED . ', aff_campaign_id = 0,'
                . ' text_ad_id = 0, ppc_account_id = 0, landing_page_id = 0, click_cloaking = 0, tracker_time = 1');
        }
        $before = self::$db->query('SELECT id, user_id, public_id FROM 202_rotators WHERE public_id = ' . self::SHARED . ' ORDER BY id')->fetch_all();
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => '1.9.80']);

        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . '/fixtures/ladder-runner.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv()
        );
        self::assertIsResource($proc);
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        $this->assertSame('RETURNED true', $out, $err);
        $this->assertStringContainsString('1 redirector public id(s) are each held by more than one redirector', $err);
        $this->assertStringContainsString('1 tracker public id(s) are each held by more than one tracker', $err);
        $this->assertStringNotContainsString('Prosper202 upgrade', $err, 'a count is no failure');
        $this->assertSame($before, self::$db->query('SELECT id, user_id, public_id FROM 202_rotators WHERE public_id = '
            . self::SHARED . ' ORDER BY id')->fetch_all(), 'nothing was changed');
    }
}
