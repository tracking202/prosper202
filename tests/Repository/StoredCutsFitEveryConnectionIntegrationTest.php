<?php

declare(strict_types=1);

namespace Tests\Repository;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Repository\DeviceType;
use Prosper202\Repository\Mysql\MysqlDeviceRepository;
use Prosper202\Repository\Mysql\MysqlLocationRepository;
use Prosper202\Repository\Mysql\MysqlTrackingRepository;
use Prosper202\Repository\StoredText;

/**
 * A lookup finds the row it stored however long its value, through a
 * connection of each character set an install's server can give it
 * (documentation/invariants/click.md CLICK-30). Nothing sets the
 * connection's character set, so it is the server's default: utf8mb4, or
 * latin1, on which each byte of a value is one character of the utf8mb4
 * column and takes two or three of its bytes. A value cut to the column's
 * width in UTF-8 characters overflowed it there: refused under a strict
 * sql_mode, cut by the server under another, a new row on every lookup.
 *
 * @group integration
 */
final class StoredCutsFitEveryConnectionIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const STRICT = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';
    /** Every value here begins with this, and is removed by it. */
    private const MARK = 'InvCut';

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
        self::$db->set_charset('utf8mb4');
        self::q("SET SESSION sql_mode = ''");
        $like = "LIKE '" . self::MARK . "%'";
        self::q("DELETE FROM 202_browsers WHERE browser_name $like");
        self::q("DELETE FROM 202_keywords WHERE keyword $like");
        self::q("DELETE FROM 202_tracking_c1 WHERE c1 $like");
        self::q("DELETE FROM 202_locations_isp WHERE isp_name $like");
        self::q("DELETE FROM 202_site_urls WHERE site_url_address LIKE 'http://invcut.test/%'");
        self::q("DELETE FROM 202_site_domains WHERE site_domain_host = 'invcut.test'");
    }

    /** @return iterable<string, array{string, string}> */
    public static function connections(): iterable
    {
        foreach (['utf8mb4', 'latin1'] as $charset) {
            yield "$charset, permissive" => [$charset, ''];
            yield "$charset, strict" => [$charset, self::STRICT];
        }
    }

    /** @dataProvider connections */
    public function testAValueAsWideAsItsColumnInCharactersIsStoredOnceAndFoundAgain(string $charset, string $mode): void
    {
        self::$db->set_charset($charset);
        self::q("SET SESSION sql_mode = '$mode'");
        $conn = new Connection(self::requireScratch());
        $devices = new MysqlDeviceRepository($conn);
        $tracking = new MysqlTrackingRepository($conn);
        $locations = new MysqlLocationRepository($conn);
        // Two-byte characters, and a three-byte one in latin1's 0x80-0x9F (the euro's UTF-8 bytes).
        $wide = static fn (int $chars): string => self::MARK . str_repeat("\u{E9}", $chars - strlen(self::MARK) - 1) . "\u{20AC}";

        $lookups = [
            'browser' => static fn (): int => $devices->findOrCreateBrowser($wide(MysqlDeviceRepository::NAME_CHARS)),
            'device' => static fn (): int => $devices->findOrCreateDevice($wide(MysqlDeviceRepository::NAME_CHARS), DeviceType::Mobile),
            'keyword' => static fn (): int => $tracking->findOrCreateKeyword($wide(MysqlTrackingRepository::KEYWORD_CHARS)),
            'c1' => static fn (): int => $tracking->findOrCreateC1($wide(MysqlTrackingRepository::VALUE_CHARS)),
            'isp' => static fn (): int => $locations->findOrCreateIsp($wide(MysqlLocationRepository::NAME_CHARS)),
            // 40,000 bytes of UTF-8: over a TEXT's 65,535 once each byte is a latin1 character.
            'site url' => static fn (): int => $locations->findOrCreateSiteUrl('http://invcut.test/' . str_repeat("\u{E9}", 20000)),
        ];
        foreach ($lookups as $what => $lookup) {
            $first = $lookup();
            self::assertGreaterThan(0, $first, $what);
            self::assertSame($first, $lookup(), "$what: the second lookup finds the first's row");
        }
    }

    /** latin1's width of every byte in a utf8mb4 TEXT, as forConnection() counts it, asked of the server. */
    public function testEveryLatin1ByteIsCountedAsTheServerStoresIt(): void
    {
        self::$db->set_charset('latin1');
        $conn = new Connection(self::requireScratch());
        self::q('CREATE TEMPORARY TABLE invcut_text (t TEXT) DEFAULT CHARSET=utf8mb4');
        for ($byte = 0x80; $byte <= 0xFF; $byte++) {
            $value = 'a' . chr($byte);
            self::q('DELETE FROM invcut_text');
            self::q("INSERT INTO invcut_text VALUES (_latin1 X'" . bin2hex($value) . "')");
            $width = (int) self::$db->query('SELECT LENGTH(t) FROM invcut_text')->fetch_row()[0];
            // The value fits a column of its own converted width, and not one byte less.
            self::assertSame($value, StoredText::forConnection($conn, $value, $width, true), sprintf('0x%02X', $byte));
            self::assertSame('a', StoredText::forConnection($conn, $value, $width - 1, true), sprintf('0x%02X', $byte));
        }
    }
}
