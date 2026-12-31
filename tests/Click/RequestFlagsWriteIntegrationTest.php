<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickRecord;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Click\RequestHeaderFlags;
use Prosper202\Database\Connection;

/**
 * The request headers bot checks read (202_click_request_flags), written by
 * the click writer on a real server: every column reads back as parsed, a
 * package name absent is NULL, a click with no flags has no row, and a row
 * that cannot be written costs the row and never the click (logged, except
 * before the upgrade has made the table).
 *
 * @group integration
 */
final class RequestFlagsWriteIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990801;
    private const FIRST_CLICK = 99080101;

    private const CLICK_TABLES = [
        '202_clicks', '202_clicks_spy', '202_clicks_advance', '202_clicks_tracking', '202_clicks_variable',
        '202_google', '202_clicks_rotator', '202_clicks_record', '202_clicks_site',
        '202_attribution_rollup_dirty_clicks', '202_click_latest_visits', '202_click_consent_refusals',
        '202_click_request_flags',
    ];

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

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
    }

    private static function cleanUp(): void
    {
        $range = 'BETWEEN ' . self::FIRST_CLICK . ' AND ' . (self::FIRST_CLICK + 99);
        foreach (self::CLICK_TABLES as $table) {
            self::q("DELETE FROM $table WHERE click_id $range");
        }
    }

    private static function click(int $clickId, ?RequestHeaderFlags $flags): ClickRecord
    {
        return new ClickRecord(
            clickId: $clickId,
            userId: self::USER,
            clickTime: 1_700_000_000,
            affCampaignId: 4,
            ppcAccountId: 3,
            clickCpc: '0.1',
            clickPayout: '1',
            keywordId: 5,
            ipId: 11,
            clickIdPublic: (string) $clickId,
            clickLandingSiteUrlId: 41,
            requestFlags: $flags,
        );
    }

    private static function repo(): MysqlClickRepository
    {
        return new MysqlClickRepository(new Connection(self::requireScratch()));
    }

    /** @return array<string, string|null>|null */
    private static function flagsRow(int $clickId): ?array
    {
        $result = self::requireScratch()->query("SELECT * FROM 202_click_request_flags WHERE click_id = $clickId");
        self::assertInstanceOf(\mysqli_result::class, $result, (string) self::$db->error);

        return $result->fetch_assoc();
    }

    private static function clicks(int $clickId): int
    {
        $result = self::requireScratch()->query("SELECT COUNT(*) AS n FROM 202_clicks WHERE click_id = $clickId");
        self::assertInstanceOf(\mysqli_result::class, $result);

        return (int) $result->fetch_assoc()['n'];
    }

    /** @return array{0: mixed, 1: string} the callback's answer and what it logged */
    private static function logged(callable $fn): array
    {
        $log = tempnam(sys_get_temp_dir(), 'p202-request-flags-log');
        self::assertIsString($log);
        $before = ini_get('error_log');
        try {
            ini_set('error_log', $log);
            $answer = $fn();
        } finally {
            ini_set('error_log', (string) $before);
        }
        $text = (string) file_get_contents($log);
        unlink($log);

        return [$answer, $text];
    }

    public function testEveryColumnReadsBackAsParsed(): void
    {
        $flags = RequestHeaderFlags::fromServer([
            'SERVER_PROTOCOL' => 'HTTP/2.0',
            'HTTP_SEC_FETCH_DEST' => 'document',
            'HTTP_SEC_FETCH_MODE' => 'navigate',
            'HTTP_SEC_FETCH_SITE' => 'cross-site',
            'HTTP_SEC_FETCH_USER' => '?1',
            'HTTP_SEC_CH_UA' => '"Chromium";v="131", "Not_A Brand";v="24"',
            'HTTP_SEC_CH_UA_MOBILE' => '?1',
            'HTTP_SEC_CH_UA_PLATFORM' => '"Android"',
            'HTTP_ACCEPT_LANGUAGE' => 'en-US',
            'HTTP_X_REQUESTED_WITH' => 'com.example.shop',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131.0.0.0 Mobile Safari/537.36',
        ], RequestHeaderFlags::ENTRY_REDIRECTOR, true);
        $clickId = self::FIRST_CLICK;

        [, $log] = self::logged(static fn () => self::repo()->recordClick(self::click($clickId, $flags)));

        self::assertSame('', $log);
        self::assertSame(1, self::clicks($clickId));
        self::assertSame([
            'click_id' => (string) $clickId,
            'entry' => (string) RequestHeaderFlags::ENTRY_REDIRECTOR,
            'http_version' => '20',
            'fetch_dest' => '1',
            'fetch_mode' => '1',
            'fetch_site' => '4',
            'ch_platform' => '4',
            'chrome_major' => '131',
            'flags' => (string) (RequestHeaderFlags::HTTPS | RequestHeaderFlags::FETCH_USER | RequestHeaderFlags::CH_UA
                | RequestHeaderFlags::CH_UA_CHROMIUM | RequestHeaderFlags::CH_UA_MOBILE_SENT
                | RequestHeaderFlags::CH_UA_MOBILE | RequestHeaderFlags::ACCEPT_LANGUAGE),
            'requested_with' => 'com.example.shop',
            // The click's time, which RequestFlagsRetention ages the row by.
            'recorded_at' => '1700000000',
        ], self::flagsRow($clickId));
    }

    public function testClickKeepsTheHintWithoutAnUnlistedBrandOrInvalidAppId(): void
    {
        $flags = RequestHeaderFlags::fromServer([
            'HTTP_SEC_CH_UA' => '"Example";v="1";note="Chromium"',
            'HTTP_X_REQUESTED_WITH' => 'client.12345',
        ], RequestHeaderFlags::ENTRY_DIRECT_LINK, false);
        $clickId = self::FIRST_CLICK;
        self::repo()->recordClick(self::click($clickId, $flags));

        self::assertSame(1, self::clicks($clickId));
        $row = self::flagsRow($clickId);
        self::assertNotNull($row);
        self::assertNull($row['requested_with']);
        $expected = RequestHeaderFlags::CH_UA | RequestHeaderFlags::REQUESTED_WITH_OTHER;
        self::assertSame((string) $expected, $row['flags']);
    }

    public function testTheWidestValuesFitTheirColumns(): void
    {
        $package = 'a.' . str_repeat('b', RequestHeaderFlags::PACKAGE_CHARS - 2);
        $flags = RequestHeaderFlags::fromServer([
            'HTTP_SEC_FETCH_DEST' => 'fencedframe',
            'HTTP_X_REQUESTED_WITH' => $package,
            'HTTP_USER_AGENT' => 'Mozilla/5.0 Chrome/9999.0.0.0',
        ], RequestHeaderFlags::ENTRY_LANDING_ADVANCED, false);
        $clickId = self::FIRST_CLICK + 1;

        [, $log] = self::logged(static fn () => self::repo()->recordClick(self::click($clickId, $flags)));

        self::assertSame('', $log);
        $row = self::flagsRow($clickId);
        self::assertNotNull($row);
        self::assertSame((string) RequestHeaderFlags::OTHER, $row['fetch_dest']);
        self::assertSame('9999', $row['chrome_major']);
        self::assertSame($package, $row['requested_with']);
    }

    public function testNoPackageNameIsNullAndNoFlagsIsNoRow(): void
    {
        $bare = RequestHeaderFlags::fromServer([], RequestHeaderFlags::ENTRY_DIRECT_LINK, false);
        self::repo()->recordClick(self::click(self::FIRST_CLICK + 2, $bare));
        $row = self::flagsRow(self::FIRST_CLICK + 2);
        self::assertNotNull($row);
        self::assertNull($row['requested_with']);
        self::assertSame('0', $row['flags']);
        self::assertSame('0', $row['http_version']);

        self::repo()->recordClick(self::click(self::FIRST_CLICK + 3, null));
        self::assertSame(1, self::clicks(self::FIRST_CLICK + 3));
        self::assertNull(self::flagsRow(self::FIRST_CLICK + 3));
    }

    public function testBeforeTheUpgradeMakesTheTableTheClickIsKeptAndNothingIsLogged(): void
    {
        $flags = RequestHeaderFlags::fromServer(['HTTP_ACCEPT_LANGUAGE' => 'en'], RequestHeaderFlags::ENTRY_DIRECT_LINK, true);
        $clickId = self::FIRST_CLICK + 4;
        self::q('RENAME TABLE 202_click_request_flags TO p202_test_request_flags_away');
        try {
            [, $log] = self::logged(static fn () => self::repo()->recordClick(self::click($clickId, $flags)));
        } finally {
            self::q('RENAME TABLE p202_test_request_flags_away TO 202_click_request_flags');
        }

        self::assertSame(1, self::clicks($clickId));
        self::assertNull(self::flagsRow($clickId));
        self::assertStringNotContainsString('request flags', $log);
    }

    public function testARowThatCannotBeWrittenIsLoggedAndCostsOnlyTheRow(): void
    {
        $flags = RequestHeaderFlags::fromServer(['HTTP_ACCEPT_LANGUAGE' => 'en'], RequestHeaderFlags::ENTRY_DIRECT_LINK, true);
        $clickId = self::FIRST_CLICK + 5;
        self::q("INSERT INTO 202_click_request_flags (click_id, entry, flags, recorded_at) VALUES ($clickId, 3, 0, 1)");

        [, $log] = self::logged(static fn () => self::repo()->recordClick(self::click($clickId, $flags)));

        self::assertSame(1, self::clicks($clickId));
        self::assertSame('3', self::flagsRow($clickId)['entry']);
        self::assertStringContainsString(
            "Prosper202 request flags: click $clickId's request headers were not recorded",
            $log
        );
    }
}
