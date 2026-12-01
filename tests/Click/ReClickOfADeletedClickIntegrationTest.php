<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Click\ReClickedClickIsGone;
use Prosper202\Click\RotatorRoute;
use Prosper202\Database\Connection;

/**
 * A re-click whose click automatic deletion removes after rtr.php found it
 * and before the re-click locks it (documentation/invariants/click.md
 * CLICK-31): the re-click writes nothing and says so in its own exception,
 * and rtr.php sends the visitor on to the same request, which finds no
 * click and records a new one. Before, the re-click threw the caller's-bug
 * LogicException and rtr.php showed the error page: the visitor was not
 * redirected. Driven step by step with two connections.
 *
 * @group integration
 */
final class ReClickOfADeletedClickIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990311;
    private const CLICK = 99031101;

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            self::cleanUp();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    private static function cleanUp(): void
    {
        foreach (ClickRetention::TABLES as $table) {
            self::q("DELETE FROM $table WHERE click_id = " . self::CLICK);
        }
        self::q('DELETE FROM 202_attribution_rollup_dirty_clicks WHERE click_id = ' . self::CLICK);
    }

    private static function record(int $time): ClickRecord
    {
        return new ClickRecord(
            clickId: self::CLICK,
            userId: self::USER,
            clickTime: $time,
            ppcAccountId: 3,
            clickCpc: '0.25',
            ipId: 13,
            recordsCampaignRows: false,
            rotator: new RotatorRoute(7, 8, 9),
        );
    }

    public function testAReClickOfAClickDeletedSinceItWasFoundWritesNothingAndSaysSo(): void
    {
        self::requireScratch();
        $visitor = new MysqlClickRepository(new Connection(self::$db));
        $old = time() - 90 * 86400;
        $visitor->recordClick(self::record($old), static fn (): int => 51);

        // rtr.php has found the click (LastClickFromAddress); the cron deletes it on its own connection.
        $cron = mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::assertInstanceOf(\mysqli::class, $cron);
        try {
            $deleted = (new ClickRetention(new Connection($cron)))->deleteExpired([self::CLICK], time() - 86400);
            self::assertSame(1, $deleted['clicks']);
        } finally {
            $cron->close();
        }

        try {
            $visitor->recordReClick(self::record(time()), static fn (): int => 52);
            self::fail('a re-click of a deleted click went ahead');
        } catch (ReClickedClickIsGone $gone) {
            self::assertSame(self::CLICK, $gone->clickId);
        }
        foreach (ClickRetention::TABLES as $table) {
            $count = (int) self::$db->query("SELECT COUNT(*) FROM $table WHERE click_id = " . self::CLICK)->fetch_row()[0];
            self::assertSame(0, $count, "$table: the re-click wrote nothing");
        }
    }

    public function testRtrSendsTheVisitorToTheSameRequestAndNeverToAnotherHost(): void
    {
        if (!function_exists('rtr_ask_again')) {
            require_once dirname(__DIR__) . '/Config/fixtures/lift-function.php';
            eval(lift_function(dirname(__DIR__, 2) . '/tracking202/redirect/rtr.php', 'rtr_ask_again'));
        }
        $sent = [];
        $send = static function (string $location) use (&$sent): void {
            $sent[] = $location;
        };
        $gone = new ReClickedClickIsGone(self::CLICK);
        $log = ini_set('error_log', '/dev/null');
        try {
            \rtr_ask_again($gone, ['SCRIPT_NAME' => '/tracking202/redirect/rtr.php', 'QUERY_STRING' => 't202id=4215&lpr=1&c1=a%20b'], $send);
            \rtr_ask_again($gone, ['SCRIPT_NAME' => '//evil.example/x', 'QUERY_STRING' => 't202id=1', 'REQUEST_URI' => '//evil.example/x'], $send);
        } finally {
            ini_set('error_log', (string) $log);
        }

        self::assertSame(['/tracking202/redirect/rtr.php?t202id=4215&lpr=1&c1=a%20b', '/evil.example/x?t202id=1'], $sent);

        // The write's catch asks again before the error page's catch-all.
        $rtr = (string) file_get_contents(dirname(__DIR__, 2) . '/tracking202/redirect/rtr.php');
        $gonePos = strpos($rtr, "} catch (\\Prosper202\\Click\\ReClickedClickIsGone \$rtrGone) {\n    // The visitor goes on");
        $anyPos = strpos($rtr, '} catch (\\Throwable $rtrWriteError) {');
        self::assertIsInt($gonePos, 'rtr.php catches ReClickedClickIsGone around the visit\'s write');
        self::assertIsInt($anyPos);
        self::assertLessThan($anyPos, $gonePos);
        self::assertStringContainsString('rtr_ask_again($rtrGone, $_SERVER);', substr($rtr, $gonePos, $anyPos - $gonePos));
    }
}
