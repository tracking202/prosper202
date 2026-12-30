<?php

declare(strict_types=1);

namespace Tests\Repository;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Repository\Mysql\MysqlLocationRepository;
use Prosper202\Repository\Mysql\MysqlLookupBatch;
use Prosper202\Repository\Mysql\MysqlTrackingRepository;

/**
 * MysqlLookupBatch answers the id the lookup repositories answer for the same
 * value, for values stored before, new, stored twice, and ones a collation
 * calls equal, whether a list or an arm a value finds them.
 *
 * @group integration
 */
final class MysqlLookupBatchIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    public static function setUpBeforeClass(): void
    {
        // The values hold emoji, which a connection takes the server's word on otherwise.
        if (self::connectScratch()) {
            self::assertTrue(self::$db->set_charset('utf8mb4'));
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->close();
        self::$db = null;
    }

    /** @return iterable<string, array{int}> */
    public static function sizes(): iterable
    {
        yield 'too few for a list' => [1];
        yield 'a list' => [40];
        yield 'several lists' => [450];
    }

    /** @dataProvider sizes */
    public function testTheIdsAreTheRepositorys(int $more): void
    {
        $db = self::requireScratch();
        $conn = new Connection($db);
        $tracking = new MysqlTrackingRepository($conn);
        $location = new MysqlLocationRepository($conn);
        $run = bin2hex(random_bytes(5));
        $stored = ["$run Stored", "$run caf\u{e9}", "$run ends in a space "];
        foreach ($stored as $value) {
            $tracking->findOrCreateKeyword($value);
        }
        // Two clicks at once made one value twice, in two cases.
        self::q("INSERT INTO 202_keywords (keyword) VALUES ('$run TWICE'), ('$run twice')");
        $values = [
            ...$stored, "$run stored", "$run cafe", "$run CAFE", "$run ends in a space", "$run Twice", "$run New", "$run new",
            "$run NEW ", "$run \u{1f600}", "$run \u{1f601}", "$run 50%", "$run 'quoted' \\ \"",
        ];
        for ($n = 0; $n < $more; $n++) {
            $values[] = "$run value $n";
        }
        $batch = new MysqlLookupBatch($conn);
        $batch->keywords($values);
        $rows = (int) self::keywordsOf($run);
        $urls = [];
        foreach ($values as $value) {
            self::assertSame($tracking->findOrCreateKeyword($value), $batch->keyword($value), $value);
            $urls[] = 'https://' . (strlen($value) % 2 === 0 ? 'a' : 'b') . "$run.example/?q=$value";
        }
        self::assertSame((string) ($rows + 1), self::keywordsOf($run), 'only the new value outside ASCII was left to the repository');

        $batch->siteUrls($urls);
        $rows = self::one('SELECT COUNT(*) FROM 202_site_urls');
        foreach ($urls as $url) {
            self::assertSame($location->findOrCreateSiteUrl($url), $batch->siteUrl($url), $url);
        }
        // Two values outside ASCII, new in each of two domains or one.
        self::assertLessThanOrEqual((int) $rows + 3, (int) self::one('SELECT COUNT(*) FROM 202_site_urls'));
        self::assertSame('2', self::one("SELECT COUNT(*) FROM 202_site_domains WHERE site_domain_host LIKE '%$run.example'"));

        $addresses = [];
        for ($n = 0; $n < $more + 5; $n++) {
            $addresses[] = '198.' . random_int(18, 19) . '.' . random_int(0, 255) . '.' . random_int(1, 254);
            $addresses[] = (string) inet_ntop("\x20\x01\x0d\xb8" . random_bytes(12));
        }
        $batch->addresses($addresses);
        $rows = self::one('SELECT COUNT(*) FROM 202_ips');
        foreach ($addresses as $address) {
            self::assertSame($location->findOrCreateIp($address), $batch->address($address), $address);
        }
        self::assertSame($rows, self::one('SELECT COUNT(*) FROM 202_ips'), 'the batch left no address to the repository');
    }

    /** One value under two variables is two rows. */
    public function testAValueIsFoundUnderItsOwnParent(): void
    {
        $db = self::requireScratch();
        $conn = new Connection($db);
        $tracking = new MysqlTrackingRepository($conn);
        $run = bin2hex(random_bytes(5));
        $pairs = [];
        for ($n = 0; $n < 8; $n++) {
            $pairs[] = ["$run value $n", 900001 + $n % 2];
            $pairs[] = ["$run value $n", 900003];
        }
        foreach ([1, 2] as $time) {
            $batch = new MysqlLookupBatch($conn);
            $batch->variables($pairs);
            self::assertSame('16', self::one("SELECT COUNT(*) FROM 202_custom_variables WHERE variable LIKE '$run %'"), "time $time");
            foreach ($pairs as [$value, $variable]) {
                self::assertSame($tracking->findOrCreateVariable($value, $variable), $batch->variable($value, $variable));
            }
        }
        self::q("DELETE FROM 202_custom_variables WHERE variable LIKE '$run %'");
    }

    private static function keywordsOf(string $run): ?string
    {
        return self::one("SELECT COUNT(*) FROM 202_keywords WHERE keyword LIKE '$run %'");
    }

    private static function one(string $sql): ?string
    {
        $row = self::requireScratch()->query($sql)->fetch_row();

        return $row === null || $row[0] === null ? null : (string) $row[0];
    }
}
