<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\Schema\PartitionStrategy;
use Prosper202\Database\TablePartitions;
use Tests\Support\SourceScan;

/**
 * Which servers partition with no plugin to list. A MariaDB whose plugin is
 * missing or off cannot, and no server here is one, so its answer is held
 * with a stand-in for the connection.
 */
final class PartitionSupportTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function versions(): iterable
    {
        yield 'MySQL 8.0' => ['8.0.46-0ubuntu0.24.04.6', true];
        yield 'MySQL 8.4' => ['8.4.3', true];
        yield 'MySQL 10' => ['10.0.1', true];
        yield 'Aurora' => ['8.0.mysql_aurora.3.08.0', true];
        yield 'MySQL 5.7' => ['5.7.44-log', false];
        yield 'MariaDB' => ['10.11.14-MariaDB-0ubuntu0.24.04.1', false];
    }

    /** @dataProvider versions */
    public function testTheVersionAnswersForAServerThatListsNoPlugin(string $version, bool $builtIn): void
    {
        self::assertSame($builtIn, PartitionStrategy::isBuiltIn($version));
        self::assertSame($builtIn, PartitionStrategy::isSupported($this->server($version, 0)));
        self::assertTrue(PartitionStrategy::isSupported($this->server($version, 1)), 'a listed plugin is enough');
    }

    public function testAVersionThatIsNoneIsRefused(): void
    {
        $this->expectException(QueryException::class);
        PartitionStrategy::isBuiltIn('unknown');
    }

    /** Nothing is offered where nothing can be done. */
    public function testAServerThatCannotPartitionIsNotToldToPartition(): void
    {
        $read = TablePartitions::read($this->server('10.11.14-MariaDB', 0));

        self::assertSame(TablePartitions::UNSUPPORTED, $read['state']);
        self::assertSame(['202_clicks'], array_column($read['unpartitioned'], 'table'));
        self::assertNull(TablePartitions::notice($read));
        self::assertNull(TablePartitions::sql($read, time()));
    }

    /**
     * The question has one asker: the installer's copy and the upgrade's own
     * both took MySQL 8 for a server that cannot partition.
     */
    public function testOnlyPartitionStrategyReadsTheServersPlugins(): void
    {
        $root = dirname(__DIR__, 2);
        $asking = [];
        foreach (['202-config', '202-account', '202-cronjobs', 'api', 'tracking202'] as $dir) {
            $files = new \RecursiveIteratorIterator(SourceScan::tree($root . '/' . $dir));
            foreach ($files as $file) {
                $source = $file->getExtension() === 'php' ? (string) file_get_contents((string) $file) : '';
                if (preg_match('/INFORMATION_SCHEMA\W+PLUGINS|SHOW\s+PLUGINS|have_partition/i', $source) === 1) {
                    $asking[] = substr((string) $file, strlen($root) + 1);
                }
            }
        }

        self::assertSame(['202-config/Database/Schema/PartitionStrategy.php'], $asking);
    }

    private function server(string $version, int $plugin): \mysqli
    {
        $db = $this->getMockBuilder(\mysqli::class)->disableOriginalConstructor()->onlyMethods(['query'])->getMock();
        $db->method('query')->willReturnCallback(function (string $sql) use ($version, $plugin): \mysqli_result {
            $result = $this->getMockBuilder(\mysqli_result::class)->disableOriginalConstructor()->getMock();
            if (str_contains($sql, 'INFORMATION_SCHEMA.TABLES')) {
                $result->method('fetch_all')->willReturn([
                    ['name' => '202_clicks', 'options' => '', 'held' => '5', 'size' => '16384'],
                ]);
            } else {
                $result->method('fetch_assoc')->willReturn(['version' => $version, 'plugin' => (string) $plugin]);
            }

            return $result;
        });

        return $db;
    }
}
