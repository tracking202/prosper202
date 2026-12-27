<?php

declare(strict_types=1);

namespace Tests\Update;

use PHPUnit\Framework\TestCase;
use Prosper202\Update\ReleaseFeed;
use Tests\Support\BrowserRequests;

/**
 * The update check (202-account/ajax/check-for-update.php), asked by every
 * page, holds the browser's session only to read and to write it, never while
 * it asks the release feed: PHP's file sessions are locked for one request, so
 * whatever else the browser asked waited up to five seconds for the feed.
 *
 * The feed is behind a proxy named in the request's environment, which is this
 * test: a connection to it is the check asking, and it goes unanswered until
 * the test hangs up.
 *
 * Needs a 202-config.php (connect.php exits without one) and P202_TEST_DB_*.
 *
 * @group integration
 */
final class UpdateCheckReleasesTheSessionIntegrationTest extends TestCase
{
    use BrowserRequests;
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990881;
    private const CHECK = '202-account/ajax/check-for-update.php';
    private const SNOOZE = '202-account/ajax/delay-alert.php';

    /** @var resource|null the proxy: a listening socket */
    private $proxy = null;

    public static function setUpBeforeClass(): void
    {
        self::openBrowsersOf(self::USER, 'update-check');
    }

    public static function tearDownAfterClass(): void
    {
        self::closeBrowsersOf(self::USER);
    }

    protected function setUp(): void
    {
        self::requireScratch();
        $proxy = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($proxy);
        $this->proxy = $proxy;
    }

    protected function tearDown(): void
    {
        if (is_resource($this->proxy)) {
            fclose($this->proxy);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function howThePageAsks(): iterable
    {
        yield 'the page\'s script (X-Requested-With)' => ['1'];
        yield 'a script the browser cached before it sent the header' => ['fetch'];
    }

    /** @dataProvider howThePageAsks */
    public function testTheBrowsersNextRequestDoesNotWaitForTheFeed(string $ajax): void
    {
        $session = $this->browser(self::USER);
        $check = $this->start(self::CHECK, $session, ['P202_SU_AJAX' => $ajax]);
        $feed = $this->feedAsked();

        // A second tab snoozes the banner while the feed is being asked.
        $this->finish($this->start(self::SNOOZE, $session, [
            'P202_SU_POST' => json_encode(['delay' => '1', 'token' => 'SESSION'], JSON_THROW_ON_ERROR),
        ]));
        self::assertTrue(proc_get_status($check['proc'])['running'], 'the check is still waiting for the feed');

        fclose($feed);
        $this->finish($check);
        $kept = $this->session($session);
        self::assertFalse($kept['show_update_check'], 'the snooze stands');
        self::assertGreaterThan(time() + 3000, $kept['next_update_check']);
        self::assertSame(0, $kept['update_needed'], 'no answer is no newer release');
        self::assertSame(self::USER, $kept['user_id'], 'and the session is otherwise as it was');
    }

    /** @dataProvider howThePageAsks */
    public function testASignOutMeanwhileStaysASignOut(string $ajax): void
    {
        $session = $this->browser(self::USER);
        $check = $this->start(self::CHECK, $session, ['P202_SU_AJAX' => $ajax]);
        $feed = $this->feedAsked();

        $this->finish($this->start('call:sign_out', $session));
        self::assertFileDoesNotExist(self::$sessions . '/sess_' . $session, 'signed out while the check waits');
        $before = scandir(self::$sessions);

        fclose($feed);
        $this->finish($check);
        self::assertFileDoesNotExist(self::$sessions . '/sess_' . $session, 'and stays signed out');
        foreach (array_diff(scandir(self::$sessions), $before) as $begun) {
            self::assertSame(0, filesize(self::$sessions . '/' . $begun), 'the check stored nothing in a new session');
        }
    }

    public function testAKeptAnswerStandsInForTheFeedAndIsComparedAgain(): void
    {
        $newer = ['version' => '999.1', 'title' => 'A later release'];
        $session = $this->browser(self::USER, ['release_feed' => ['at' => time() - 5, 'release' => $newer]]);
        $this->finish($this->start(self::CHECK, $session));
        $this->feedNotAsked();
        $kept = $this->session($session);
        self::assertTrue($kept['show_update_check']);
        self::assertSame(1, $kept['update_needed']);
        self::assertSame($newer, $kept['premium_p202_details']);

        // The same answer, once this install runs the release it names.
        $session = $this->browser(self::USER, [
            'update_needed' => 1,
            'release_feed' => ['at' => time() - 5, 'release' => ['version' => PROSPER202_VERSION]],
        ]);
        $this->finish($this->start(self::CHECK, $session));
        $this->feedNotAsked();
        self::assertSame(0, $this->session($session)['update_needed'], 'upgraded: the notice ends at once');
    }

    public function testAnOldAnswerIsAskedForAgain(): void
    {
        $old = ['at' => time() - ReleaseFeed::KEEP_SECONDS - 5, 'release' => ['version' => '999.1']];
        $session = $this->browser(self::USER, ['release_feed' => $old]);
        $check = $this->start(self::CHECK, $session);
        fclose($this->feedAsked());
        $this->finish($check);
        $kept = $this->session($session);
        self::assertSame(0, $kept['update_needed']);
        self::assertNull($kept['release_feed']['release'], 'and the new answer, none, is the one kept');
    }

    public function testASnoozedCheckAsksNothing(): void
    {
        $session = $this->browser(self::USER, ['next_update_check' => time() + 600, 'update_needed' => 1]);
        $this->finish($this->start(self::CHECK, $session));
        $this->feedNotAsked();
        $kept = $this->session($session);
        self::assertFalse($kept['show_update_check']);
        self::assertSame(1, $kept['update_needed'], 'what the last check found stays for the footer');
        self::assertArrayNotHasKey('release_feed', $kept);
    }

    /**
     * @param array<string, string> $env
     * @return array{proc: resource, pipes: array<int, resource>}
     */
    private function start(string $target, string $session = '', array $env = []): array
    {
        $proxy = 'http://' . stream_socket_get_name($this->proxy, false);

        return $this->request(self::USER, $target, $session, $env + ['P202_SU_AJAX' => '1',
            'https_proxy' => $proxy, 'HTTPS_PROXY' => $proxy, 'no_proxy' => '', 'NO_PROXY' => '']);
    }

    /** @return resource the check's connection to the feed, held open until the test closes it */
    private function feedAsked()
    {
        $connection = @stream_socket_accept($this->proxy, 15);
        self::assertIsResource($connection, 'the check did not ask the feed');
        self::assertStringStartsWith('CONNECT my.tracking202.com:443 ', (string) fgets($connection));

        return $connection;
    }

    private function feedNotAsked(): void
    {
        self::assertFalse(@stream_socket_accept($this->proxy, 0), 'the feed was asked');
    }
}
