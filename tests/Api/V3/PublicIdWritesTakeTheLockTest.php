<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;

/**
 * Every statement that makes a tracker or a redirector runs after the
 * public id lock is taken (PublicIdLock, documentation/invariants/
 * schema.md, SCHEMA-23). PublicIdRaceIntegrationTest runs the API's
 * creates; the pages are held here by source order: the lock is taken
 * before the INSERT in the same file. TrackersController's INSERT is the
 * base Controller's, built from tableName(), and is not seen by this scan.
 */
final class PublicIdWritesTakeTheLockTest extends TestCase
{
    private const WRITERS = [
        'api/v3/Controllers/RotatorsController.php',
        'tracking202/ajax/generate_tracking_link.php',
        'tracking202/setup/rotator.php',
    ];

    /** @return array<string, int> file => offset of its first INSERT into 202_trackers or 202_rotators */
    private static function inserts(): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = substr((string) $file, strlen($root) + 1);
            if (!str_ends_with($path, '.php') || preg_match('#^(vendor|tests|node_modules|go-cli|\.git)/#', $path) === 1) {
                continue;
            }
            if (preg_match('/INSERT\s+(?:IGNORE\s+)?INTO\s+`?202_(?:trackers|rotators)`?[\s(]/i', (string) file_get_contents((string) $file), $m, PREG_OFFSET_CAPTURE) === 1) {
                $found[$path] = $m[0][1];
            }
        }
        ksort($found);

        return $found;
    }

    public function testEveryInsertIsAWriterThisTestReads(): void
    {
        $inserts = self::inserts();
        // The upgrade ladder's old steps make no tracker or redirector.
        unset($inserts['202-config/functions-upgrade.php']);
        $this->assertSame(self::WRITERS, array_keys($inserts));
    }

    public function testTheLockIsTakenBeforeTheInsert(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (self::inserts() as $path => $insertAt) {
            if (!in_array($path, self::WRITERS, true)) {
                continue;
            }
            $source = (string) file_get_contents($root . '/' . $path);
            $lockAt = preg_match('/PublicIdLock::(?:take|run)\(/', $source, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] : null;
            $this->assertNotNull($lockAt, "$path makes a tracker or redirector and takes no PublicIdLock");
            $this->assertLessThan($insertAt, $lockAt, "$path inserts before it takes the PublicIdLock");
        }
    }
}
