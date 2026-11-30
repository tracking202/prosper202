<?php

declare(strict_types=1);

namespace Tests\DataEngine;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * Every writer of the data engine's queue (202_dirty_hours) arms a row that
 * is already there: `ON DUPLICATE KEY UPDATE processed = 0, deleted = 0`.
 *
 * The cron pass (DataEngine::processDirtyHours()) removes a row only while
 * it is still taken (deleted = 1), which is how it tells that no writer
 * queued the same range again after its rollup read the clicks. A writer
 * that ignores a row already there (INSERT IGNORE) leaves the pass no sign,
 * and the pass deletes the row with that writer's change not rolled up.
 * DirtyHourArmedDuringThePassIntegrationTest runs the pass's half.
 *
 * Counted per file, so a new writer in a file that has one is seen. Not
 * seen: a statement whose table name is assembled from parts.
 */
final class DirtyHourWritersArmTheRowTest extends TestCase
{
    private const ARM = 'ON DUPLICATE KEY UPDATE processed = 0, deleted = 0';

    public function testEveryInsertIntoTheQueueArmsARowAlreadyThere(): void
    {
        $root = dirname(__DIR__, 2);
        $writers = [];
        foreach (['202-config', 'api', 'tracking202', '202-account', '202-cronjobs', 'cli'] as $dir) {
            $files = new \RecursiveIteratorIterator(SourceScan::tree($root . '/' . $dir));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                $inserts = preg_match_all('/\bINTO\s+`?202_dirty_hours\b/i', $source);
                if ($inserts === 0) {
                    continue;
                }
                $name = substr($file->getPathname(), strlen($root) + 1);
                $writers[] = $name;
                self::assertSame(
                    $inserts,
                    substr_count($source, self::ARM),
                    $name . ' inserts into 202_dirty_hours ' . $inserts . ' times; each must end "' . self::ARM . '"'
                );
                self::assertDoesNotMatchRegularExpression('/INSERT\s+IGNORE\s+INTO\s+`?202_dirty_hours/i', $source, $name);
            }
        }
        sort($writers);
        // The writers as they are now: a scan that found none would pass.
        self::assertSame([
            '202-config/DataEngine/ClickRollupSql.php',
            '202-config/DataEngine/RollupRefresh.php',
            '202-config/Update/CpcUpdate.php',
            '202-config/Update/SubidBatch.php',
        ], $writers);
    }
}
