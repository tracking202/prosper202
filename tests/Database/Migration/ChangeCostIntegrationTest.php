<?php

declare(strict_types=1);

namespace Tests\Database\Migration;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Migration\Change;
use Prosper202\Database\Migration\LiveSchema;

/**
 * What a change is said to cost, asked of the server that makes it.
 *
 * @group integration
 */
final class ChangeCostIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::q('DROP TABLE IF EXISTS cost');
            self::$db->close();
            self::$db = null;
        }
    }

    /** @return array<string, array{string, list<string>}> */
    public function alterations(): array
    {
        return [
            'add a column' => ["ADD COLUMN x int NOT NULL DEFAULT '0' AFTER a", [Change::METADATA]],
            'drop a column' => ['DROP COLUMN d', [Change::METADATA]],
            'append to an enum' => ["MODIFY e enum('a','b','c') NOT NULL DEFAULT 'a'", [Change::METADATA]],
            'set a default' => ["ALTER COLUMN d SET DEFAULT '1'", [Change::METADATA]],
            'lengthen a varchar' => ['MODIFY w varchar(300) DEFAULT NULL', [Change::METADATA]],
            'drop a key' => ['DROP KEY a', [Change::METADATA]],
            'add a key' => ['ADD KEY v (v)', [Change::READS_TABLE]],
            'allow no value' => ['MODIFY n int DEFAULT NULL', [Change::REBUILDS_TABLE]],
            'another primary key' => ['DROP PRIMARY KEY, ADD PRIMARY KEY (id, a)', [Change::REBUILDS_TABLE]],
        ];
    }

    /**
     * What a change is said to cost is what this server does for it at most:
     * only "copies" holds writes back, and the server itself is asked.
     *
     * @dataProvider alterations
     * @param list<string> $work
     */
    public function testNothingSaidToLeaveATableOpenHoldsItsWritesBack(string $alteration, array $work): void
    {
        self::requireScratch();
        self::q('DROP TABLE IF EXISTS cost');
        self::q("CREATE TABLE cost (id int unsigned NOT NULL AUTO_INCREMENT, a int NOT NULL, v varchar(50) NOT NULL"
            . " DEFAULT '', w varchar(255) DEFAULT NULL,"
            . " e enum('a','b') NOT NULL DEFAULT 'a', n int NOT NULL, d tinyint(1) NOT NULL DEFAULT '0', PRIMARY KEY"
                . " (id), KEY a (a))"
            . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
        self::q("INSERT INTO cost (a, v, w, n) VALUES (1, 'x', 'y', 1), (2, 'z', NULL, 2)");
        $before = LiveSchema::read(self::requireScratch())->tables['cost'];
        self::q('ALTER TABLE cost ' . $alteration . ', ALGORITHM=INPLACE, LOCK=NONE');
        $after = LiveSchema::read(self::requireScratch())->tables['cost'];
        $changes = [];
        foreach ($after->columns as $key => $column) {
            $was = $before->columns[$key] ?? null;
            if ($was === null) {
                $changes[] = Change::addColumn($before, $column, true);
            } elseif ($was->toArray() !== $column->toArray()) {
                $changes[] = Change::changeColumn($before, $was, $column);
            }
        }
        foreach (array_diff_key($before->columns, $after->columns) as $gone) {
            $changes[] = Change::dropColumn($before, $gone, true);
        }
        foreach ($after->indexes as $key => $index) {
            $was = $before->indexes[$key] ?? null;
            if ($was?->shape() !== $index->shape()) {
                $changes[] = $was === null ? Change::addIndex($before, $index)
                    : Change::changeIndex($before, $was, $index);
            }
        }
        foreach (array_diff_key($before->indexes, $after->indexes) as $gone) {
            $changes[] = Change::dropIndex($before, $gone);
        }
        self::assertSame($work, array_map(static fn (Change $c): string => $c->work, $changes));
    }
}
