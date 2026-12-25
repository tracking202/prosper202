<?php

declare(strict_types=1);

namespace Tests\Report;

use PHPUnit\Framework\TestCase;
use Tests\Support\BrowserRequests;

/**
 * A download holds the browser's session only while it signs in: PHP answers
 * one request of an open session at a time, so whatever the browser asked next
 * waited for the whole export.
 *
 * @group integration
 */
final class DownloadsReleaseTheSessionIntegrationTest extends TestCase
{
    use BrowserRequests;
    use ScratchReportDatabase;

    private const USER = 990883;

    public static function setUpBeforeClass(): void
    {
        self::openBrowsersOf(self::USER, 'downloads');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::q('DELETE FROM 202_conversion_logs WHERE user_id = ' . self::USER);
        }
        self::closeBrowsersOf(self::USER);
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    /** @return iterable<string, array{string}> */
    public static function reports(): iterable
    {
        $root = dirname(__DIR__, 2) . '/';
        foreach (['tracking202/*/*_download.php', 'tracking202/*/download/index.php'] as $pattern) {
            foreach (glob($root . $pattern) ?: [] as $file) {
                $page = substr($file, strlen($root));
                yield $page => [$page];
            }
        }
    }

    /**
     * Stopped in the report's own query, by a lock on the tables it reads.
     *
     * @dataProvider reports
     */
    public function testTheNextRequestDoesNotWaitForAReport(string $page): void
    {
        $session = $this->browser(self::USER);
        // The one thing a report writes to the session: the account's zone, changed elsewhere since the sign-in.
        self::q("UPDATE 202_users SET user_timezone = 'Asia/Tokyo' WHERE user_id = " . self::USER);
        self::q('LOCK TABLES 202_dataengine WRITE, 202_clicks WRITE, 202_customers WRITE');
        try {
            $report = $this->request(self::USER, $page, $session);
            $this->waitUntilStopped();
            self::assertTrue($this->sessionIsFree($session), 'the next request waits for the report');
        } finally {
            self::q('UNLOCK TABLES');
        }
        $this->finish($report);
        self::assertSame('Asia/Tokyo', $this->session($session)['user_timezone']);
    }

    /** Stopped in its own output: more than a pipe holds, which nothing reads yet. */
    public function testNorForTheConversionLogsCsv(): void
    {
        $now = time();
        $row = static fn (int $i): string => "($i, 0, 1, " . self::USER . ", $now, $now, '', 0, '"
            . str_repeat('agent ', 20) . "', 'csv:" . self::USER . ":$i')";
        self::q('INSERT INTO 202_conversion_logs (click_id, campaign_id, click_payout, user_id, click_time, conv_time,'
            . ' time_difference, pixel_type, user_agent, dedupe_key) VALUES '
            . implode(',', array_map($row, range(1, 1000))));
        $session = $this->browser(self::USER);
        $download = $this->request(self::USER, 'tracking202/logs/index.php', $session, [
            'P202_SU_GET' => json_encode(['download' => 'csv', 'range' => 'last7'], JSON_THROW_ON_ERROR),
        ]);
        $read = [$download['pipes'][1]];
        $none = null;
        self::assertSame(1, stream_select($read, $none, $none, 15), 'the download wrote nothing');
        self::assertTrue($this->sessionIsFree($session), 'the next request waits for the download');
        $this->finish($download);
    }

    private function waitUntilStopped(): void
    {
        for ($deadline = microtime(true) + 15; microtime(true) < $deadline; usleep(20000)) {
            $stopped = self::$db->query('SELECT 1 FROM information_schema.PROCESSLIST WHERE DB = DATABASE()'
                . " AND ID <> CONNECTION_ID() AND STATE LIKE 'Waiting for table%'");
            self::assertInstanceOf(\mysqli_result::class, $stopped);
            if ($stopped->num_rows > 0) {
                return;
            }
        }
        self::fail('the report read none of the locked tables');
    }
}
