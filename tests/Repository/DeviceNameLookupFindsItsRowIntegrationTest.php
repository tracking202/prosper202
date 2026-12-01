<?php

declare(strict_types=1);

namespace Tests\Repository;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Repository\DeviceType;
use Prosper202\Repository\Mysql\MysqlDeviceRepository;
use UAParser\Parser;

/**
 * A device, browser or platform name parsed from a user agent finds the row
 * it stored (documentation/invariants/click.md, CLICK-20's shape for the
 * device tables). The parser copies bytes of the User-Agent header into a
 * name, and the header is the visitor's: a byte that is no UTF-8 was
 * stored changed by a utf8mb4 connection under a permissive sql_mode, a new
 * row on every click, and refused under a strict one, which lost the click.
 * Asked on a connection of each character set an install's server can give
 * it by default (nothing sets it: it is the server's character_set_server).
 *
 * @group integration
 */
final class DeviceNameLookupFindsItsRowIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const STRICT = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

    /** Every name here begins with this, and is removed by it. */
    private const MARK = 'InvClkDev';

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
        self::q("DELETE FROM 202_device_models WHERE device_name LIKE '" . self::MARK . "%'");
        self::q("DELETE FROM 202_browsers WHERE browser_name LIKE '" . self::MARK . "%'");
        self::q("DELETE FROM 202_platforms WHERE platform_name LIKE '" . self::MARK . "%'");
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
    public function testADeviceNameAUserAgentCarriesIsStoredOnceAndFoundAgain(string $charset, string $mode): void
    {
        self::$db->set_charset($charset);
        self::q("SET SESSION sql_mode = '$mode'");
        $repository = new MysqlDeviceRepository(new Connection(self::requireScratch()));
        $parser = Parser::create();
        $pieces = ["\xFF", "\xE9", "\xC3", "\xE2\x82", "\xF0\x9F\x98", "\xC3\xA9", "\xF0\x9F\x98\x80", ''];
        $names = [];
        foreach ($pieces as $piece) {
            $agent = 'Mozilla/5.0 (Linux; Android 10; ' . self::MARK . $piece . ' Build/QP1A) AppleWebKit/537.36'
                . ' Chrome/80.0 Mobile Safari/537.36';
            $name = (string) $parser->parse($agent)->device->family;
            self::assertStringStartsWith(self::MARK, $name, 'the parser names the device from the header: ' . bin2hex($agent));
            $first = $repository->findOrCreateDevice($name, DeviceType::Mobile);
            self::assertGreaterThan(0, $first, bin2hex($name));
            self::assertSame($first, $repository->findOrCreateDevice($name, DeviceType::Mobile), bin2hex($name));
            self::assertSame(bin2hex(MysqlDeviceRepository::storedName($name)), bin2hex(self::column('device_name', '202_device_models', 'device_id', $first)));
            $names[] = $name;
            foreach (['Browser' => 'findOrCreateBrowser', 'Platform' => 'findOrCreatePlatform'] as $table => $find) {
                $id = $repository->$find($name);
                self::assertSame($id, $repository->$find($name), $table . ' ' . bin2hex($name));
            }
        }
        // A name that is UTF-8 is stored as it came; one cut short in one place is one row.
        self::assertSame(self::MARK . "\xF0\x9F\x98\x80", self::column('device_name', '202_device_models', 'device_id', $repository->findOrCreateDevice($names[6], DeviceType::Mobile)));
        $forms = array_unique(array_map(MysqlDeviceRepository::storedName(...), $names));
        self::assertCount(4, $forms);
        self::assertSame(count($forms), self::rows('202_device_models', "device_name LIKE '" . self::MARK . "%'"));
        self::assertSame(count($forms), self::rows('202_browsers', "browser_name LIKE '" . self::MARK . "%'"));
    }

    private static function column(string $column, string $table, string $key, int $id): string
    {
        $result = self::$db->query("SELECT $column FROM $table WHERE $key = $id");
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
