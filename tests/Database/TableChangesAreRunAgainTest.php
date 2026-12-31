<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * The cron changes the partitions of the click tables while clicks are written
 * (PartitionMaintenance), which ends a transaction as a deadlock does, under
 * another errno. Code that runs a write again for errno 1213 alone loses it,
 * so it asks Connection::isRunAgainError().
 */
final class TableChangesAreRunAgainTest extends TestCase
{
    /** Files that ask for 1213 alone => why a changed table cannot reach them. */
    private const DEADLOCK_ALONE = [
        '202-config/Database/Connection.php' => 'isRunAgainError() itself',
        '202-config/Delivery/Outbox.php' => 'writes 202_outbox, which is never partitioned',
        '202-config/Learning/LearnedSettingStore.php' => 'writes its own table, which is never partitioned',
        '202-config/Ltv/MysqlWebhookRepository.php' => 'passes the error on, and runs nothing again',
        '202-config/Ltv/RevenueReferenceRepair.php' => 'writes the revenue tables, which are never partitioned',
    ];

    public function testARetryForADeadlockCoversAChangedTable(): void
    {
        $root = dirname(__DIR__, 2);
        $asking = [];
        foreach (['202-config', '202-account', '202-cronjobs', 'api', 'tracking202'] as $dir) {
            foreach (new \RecursiveIteratorIterator(SourceScan::tree($root . '/' . $dir)) as $file) {
                $source = $file->getExtension() === 'php' ? (string) file_get_contents((string) $file) : '';
                if (preg_match('/isMysqlError\s*\([^;{}]*?\b1213\b/', $source) === 1) {
                    $asking[] = substr((string) $file, strlen($root) + 1);
                }
            }
        }
        sort($asking);

        self::assertSame(
            array_keys(self::DEADLOCK_ALONE),
            $asking,
            'Ask Connection::isRunAgainError(), or list the file with why a changed table cannot reach it.'
        );
    }
}
