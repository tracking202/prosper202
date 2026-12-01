<?php

declare(strict_types=1);

namespace Tests\Repository;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Repository\Mysql\MysqlLocationRepository;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * A lookup finds the row it stored (documentation/invariants/click.md,
 * CLICK-20): the second click from one referer names the first one's row.
 * A referer, a decoded `url=` and a destination reach the lookup as they
 * arrived, bytes that are no UTF-8 included; the server stored such a URL
 * changed under a permissive sql_mode, so every click from it added a row no
 * lookup found, and refused it under a strict one, which lost the click.
 *
 * @group integration
 */
final class SiteUrlLookupFindsItsRowIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const STRICT = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

    /** Every URL here is under a host that begins with this, and removed by it. */
    private const HOST = 'invclicksiteurl';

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
        self::q("DELETE FROM 202_site_urls WHERE site_url_address LIKE 'http://" . self::HOST . "%'");
        self::q("DELETE FROM 202_site_domains WHERE site_domain_host LIKE '" . self::HOST . "%'");
    }

    /**
     * Each character set an install's connection can have: nothing sets it,
     * so it is the server's character_set_server (utf8mb4 on MySQL 8 and on
     * Debian's MariaDB, latin1 on a server left at MariaDB's or MySQL 5.7's
     * default), under each sql_mode.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function modes(): iterable
    {
        foreach (['utf8mb4', 'latin1'] as $charset) {
            yield "$charset, permissive" => ['', $charset];
            yield "$charset, strict" => [self::STRICT, $charset];
        }
    }

    /** @dataProvider modes */
    public function testAUrlWithBytesThatAreNoUtf8IsStoredOnceAndFoundAgain(string $mode, string $charset): void
    {
        self::$db->set_charset($charset);
        self::q("SET SESSION sql_mode = '$mode'");
        $repository = new MysqlLocationRepository(new Connection(self::requireScratch()));
        $urls = [
            'http://' . self::HOST . ".test/p?q=\xFF",
            'http://' . self::HOST . ".test/caf\xE9",
            'http://' . self::HOST . "r\xFFf.test/p",
            'http://' . self::HOST . ".test/\xE2\x82",
            'http://' . self::HOST . ".test/\xF0\x9F\x98",
            'http://' . self::HOST . ".test/\xC0\xAF",
            'http://' . self::HOST . ".test/\xED\xA0\x80",
            'http://' . self::HOST . ".test/ok-\xC3\xA9-\xF0\x9F\x98\x80",
        ];
        foreach ($urls as $url) {
            $first = $repository->findOrCreateClickSiteUrl($url);
            self::assertGreaterThan(0, $first, bin2hex($url));
            self::assertSame($first, $repository->findOrCreateClickSiteUrl($url), bin2hex($url));
            self::assertSame($first, $repository->findOrCreateSiteUrl($url), bin2hex($url));
            self::assertSame(bin2hex(MysqlLocationRepository::storedSiteUrl($url)), bin2hex(self::stored($first)));
        }
        // Two URLs cut short in one place are one stored text, and one row.
        $forms = array_unique(array_map(MysqlLocationRepository::storedSiteUrl(...), $urls));
        self::assertCount(7, $forms);
        self::assertSame(count($forms), self::rows('202_site_urls', "site_url_address LIKE 'http://" . self::HOST . "%'"));
        self::assertSame(2, self::rows('202_site_domains', "site_domain_host LIKE '" . self::HOST . "%'"));
        // A URL that is UTF-8 is stored as it came.
        self::assertSame($urls[7], self::stored($repository->findOrCreateClickSiteUrl($urls[7])));
    }

    /** @dataProvider modes */
    public function testAnyBytesAfterTheHostAreOneRowHoweverOftenTheyClick(string $mode, string $charset): void
    {
        self::$db->set_charset($charset);
        self::q("SET SESSION sql_mode = '$mode'");
        $repository = new MysqlLocationRepository(new Connection(self::requireScratch()));
        Property::forAll(
            'findOrCreateClickSiteUrl(u) twice is one id, whose row holds the stored form of u',
            static fn (Randomizer $r): string => bin2hex('http://' . self::HOST . '.test/' . $r->getBytes($r->getInt(1, 12))),
            static function (string $hex) use ($repository): void {
                $url = (string) hex2bin($hex);
                $first = $repository->findOrCreateClickSiteUrl($url);
                self::assertSame($first, $repository->findOrCreateClickSiteUrl($url));
                self::assertSame(bin2hex(MysqlLocationRepository::storedSiteUrl($url)), bin2hex(self::stored($first)));
            },
            60
        );
    }

    private static function stored(int $id): string
    {
        $result = self::$db->query('SELECT site_url_address FROM 202_site_urls WHERE site_url_id = ' . $id);
        self::assertInstanceOf(\mysqli_result::class, $result);

        return (string) ($result->fetch_row()[0] ?? '');
    }

    private static function rows(string $table, string $where): int
    {
        $result = self::$db->query("SELECT COUNT(*) FROM $table WHERE $where");
        self::assertInstanceOf(\mysqli_result::class, $result);

        return (int) $result->fetch_row()[0];
    }
}
