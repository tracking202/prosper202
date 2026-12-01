<?php

declare(strict_types=1);

namespace Tests\Database;

use Api\V3\Controllers\TrackersController;
use PHPUnit\Framework\TestCase;

/**
 * A column that stores another record's public id (the id a link carries)
 * holds every value the record's own column holds, and every public id a
 * writer accepts fits the record's column (documentation/invariants/
 * schema.md, SCHEMA-16). A narrower copy clamps under the click path's empty
 * sql_mode, and a join on the clamped value names a different record:
 * 202_cpa_trackers stored a tracker public id of 2^32 or more as 4294967295
 * and the click's CPA was read from the tracker holding that.
 *
 * Every column of the installer's definitions named `*_id_public` or
 * `public_id` is a source, a copy or listed as another kind of id, so a new
 * copy is a decision. A public id stored under another name is not seen.
 */
final class PublicIdColumnsHoldTheirSourceTest extends TestCase
{
    /** The records' own public id columns. */
    private const SOURCES = [
        '202_trackers.tracker_id_public',
        '202_aff_campaigns.aff_campaign_id_public',
        '202_landing_pages.landing_page_id_public',
        '202_rotators.public_id',
    ];

    /** copy => the source whose value it stores */
    private const COPIES = [
        '202_cpa_trackers.tracker_id_public' => '202_trackers.tracker_id_public',
        '202_clicks_publisher.tracker_id_public' => '202_trackers.tracker_id_public',
    ];

    /** Public ids of other kinds, named alike. */
    private const OTHER_KINDS = [
        '202_clicks_record.click_id_public' => "a click's own public id",
        '202_export_sessions.export_session_id_public' => 'an export session token (text)',
    ];

    /** @return array<string, string> table.column => its definition */
    private static function columns(): array
    {
        $root = dirname(__DIR__, 2);
        $out = [];
        foreach (glob($root . '/202-config/Database/Tables/*Tables.php') ?: [] as $file) {
            $class = 'Prosper202\\Database\\Tables\\' . basename($file, '.php');
            foreach ($class::getDefinitions() as $definition) {
                foreach (preg_split('/\R/', $definition->createStatement) ?: [] as $line) {
                    if (preg_match('/^\s*`([^`]+)`\s+(.*?),?\s*$/', $line, $m) === 1) {
                        $out[$definition->tableName . '.' . $m[1]] = $m[2];
                    }
                }
            }
        }

        return $out;
    }

    /** @return array{float, float} the values an integer column holds */
    private static function range(string $column): array
    {
        $sql = self::columns()[$column] ?? null;
        self::assertNotNull($sql, $column . ' is not a column of the installer');
        self::assertSame(1, preg_match('/^(tinyint|smallint|mediumint|int|bigint)(?:\(\d+\))?(\s+unsigned)?\b/i', $sql, $m), $column . ' is not an integer column: ' . $sql);
        $bits = ['tinyint' => 8, 'smallint' => 16, 'mediumint' => 24, 'int' => 32, 'bigint' => 64][strtolower($m[1])];

        return ($m[2] ?? '') !== '' ? [0.0, 2.0 ** $bits - 1] : [-(2.0 ** ($bits - 1)), 2.0 ** ($bits - 1) - 1];
    }

    public function testEveryColumnNamedAsAPublicIdIsListed(): void
    {
        $unlisted = [];
        foreach (array_keys(self::columns()) as $column) {
            $name = substr($column, strpos($column, '.') + 1);
            if (preg_match('/(?:_id_public|^public_id)$/', $name) !== 1) {
                continue;
            }
            if (!in_array($column, self::SOURCES, true) && !isset(self::COPIES[$column]) && !isset(self::OTHER_KINDS[$column])) {
                $unlisted[] = $column;
            }
        }
        $this->assertSame([], $unlisted, 'a new public id column: list it as a source, a copy of one, or another kind');
        foreach ([...self::SOURCES, ...array_keys(self::COPIES), ...array_keys(self::OTHER_KINDS)] as $column) {
            $this->assertArrayHasKey($column, self::columns(), $column . ' is listed but is not a column');
        }
    }

    public function testEveryCopyHoldsEveryValueItsSourceHolds(): void
    {
        foreach (self::COPIES as $copy => $source) {
            [$copyMin, $copyMax] = self::range($copy);
            [$min, $max] = self::range($source);
            $this->assertTrue($copyMin <= $min && $copyMax >= $max, "$copy (" . self::columns()[$copy]
                . ") does not hold every value of $source (" . self::columns()[$source] . ')');
        }
    }

    public function testTheLargestTrackerPublicIdTheApiAcceptsFitsTheColumns(): void
    {
        $controller = (new \ReflectionClass(TrackersController::class))->newInstanceWithoutConstructor();
        $fields = (new \ReflectionMethod($controller, 'fields'))->invoke($controller);
        [, $accepted] = $fields['tracker_id_public']['range'];
        $this->assertSame(PHP_INT_MAX, $accepted);
        foreach (['202_trackers.tracker_id_public', ...array_keys(self::COPIES)] as $column) {
            $this->assertGreaterThanOrEqual((float) $accepted, self::range($column)[1], $column);
        }
    }
}
