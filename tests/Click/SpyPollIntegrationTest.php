<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickId;
use Prosper202\Click\ClickRecordBuilder;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickRollupSql;
use Tests\Support\ScratchDir;

/**
 * Spy's poll (tracking202/ajax/click_history.php?spy=1&since=), run as the
 * signed-in account: it answers the clicks from the newest shown click's
 * second on, whatever their ids. An edge click's id is above every id the
 * install allocates, so a cursor on the id hid a click the install recorded
 * later in the same second.
 *
 * @group integration
 */
final class SpyPollIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990561;
    private const EDGE = ClickId::EDGE_FIRST + 990_561;
    private const OURS = 99056101;
    private const OLDER = 99056102;
    private const CLICKS = [self::EDGE, self::OURS, self::OLDER];

    /** @var list<string> */
    private static array $versions = [];
    private static string $sessions = '';

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php: connect.php would exit before the page ran.');
        }
        if (!self::connectScratch()) {
            return;
        }
        require_once $root . '/202-config/version.php';
        $found = self::$db->query('SELECT version FROM 202_version');
        self::$versions = $found instanceof \mysqli_result
            ? array_column($found->fetch_all(MYSQLI_ASSOC), 'version') : [];
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => PROSPER202_VERSION]);
        self::cleanUp();
        self::user(self::USER);
        self::q("UPDATE 202_users SET p202_customer_api_key = 'page-runner' WHERE user_id = " . self::USER);
        self::row('202_users_pref', ['user_id' => self::USER, 'user_account_currency' => 'USD']);
        $sessions = sys_get_temp_dir() . '/p202-page-runner-' . getmypid() . '-spy';
        if (!is_dir($sessions) && !mkdir($sessions, 0700)) {
            throw new \RuntimeException('could not create ' . $sessions);
        }
        self::$sessions = $sessions;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::q('DELETE FROM 202_version');
            foreach (self::$versions as $version) {
                self::row('202_version', ['version' => $version]);
            }
        }
        ScratchDir::remove(self::$sessions);
    }

    private static function cleanUp(): void
    {
        $clicks = implode(', ', self::CLICKS);
        foreach (
            ['202_clicks', '202_clicks_spy', '202_clicks_advance', '202_clicks_tracking', '202_clicks_variable',
                '202_google', '202_clicks_rotator', '202_clicks_record', '202_clicks_site', '202_click_latest_visits',
                '202_dataengine', '202_clicks_ad_ids'] as $table
        ) {
            self::q("DELETE FROM $table WHERE click_id IN ($clicks)");
        }
        self::q('DELETE FROM 202_users_pref WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_users WHERE user_id = ' . self::USER);
    }

    private static function click(int $click, int $time): void
    {
        $conn = new Connection(self::requireScratch());
        (new MysqlClickRepository($conn))->recordClick(ClickRecordBuilder::fromLegacyArray([
            'user_id' => (string) self::USER,
            'click_time' => (string) $time,
            'click_cpc' => '0.10000',
            'click_id_public' => (string) ($click + 1000),
        ], $click));
        ClickRollupSql::rollUpClick($conn, $click);
    }

    /** @return array{shown: list<int>, latest: string} the click ids drawn, and the newest click's time */
    private static function poll(int $since): array
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=E_ALL & ~E_DEPRECATED',
                dirname(__DIR__) . '/Setup/fixtures/page-runner.php', 'tracking202/ajax/click_history.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            [
                'P202_TEST_REPORT_USER' => (string) self::USER,
                'P202_TEST_SESSION_DIR' => self::$sessions,
                'P202_TEST_GET' => (string) json_encode(['spy' => '1', 'since' => (string) $since]),
            ] + getenv()
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), $err);
        self::assertStringNotContainsString('Warning', $err, $err);
        preg_match_all('/data-click-id="(\d+)"/', $out, $ids);
        self::assertSame(1, preg_match('/data-p202-spy-latest data-time="(\d+)"/', $out, $latest), $out);
        $shown = array_map('intval', $ids[1]);
        sort($shown);

        return ['shown' => $shown, 'latest' => $latest[1]];
    }

    public function testAClickOfTheNewestShownSecondIsSentWhateverItsId(): void
    {
        self::requireScratch();
        $second = time() - 60;
        self::click(self::OLDER, $second - 10);
        self::click(self::EDGE, $second);
        self::assertSame(
            ['shown' => [self::EDGE], 'latest' => (string) $second],
            self::poll($second),
            'the page skips the ones it shows; a click before that second is not sent'
        );

        self::click(self::OURS, $second);
        self::assertSame(
            ['shown' => [self::OURS, self::EDGE], 'latest' => (string) $second],
            self::poll($second),
            'recorded after the edge click, in its second, under a smaller id'
        );
    }
}
