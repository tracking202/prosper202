<?php

declare(strict_types=1);

namespace Tests\Database\Migration;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Migration\Change;
use Prosper202\Database\Migration\Column;
use Prosper202\Database\Migration\ColumnType;
use Prosper202\Database\Migration\Comparison;
use Prosper202\Database\Migration\Fit;
use Prosper202\Database\Migration\Index;
use Prosper202\Database\Migration\Table;
use Prosper202\Database\Migration\UnreadableDefinition;
use Prosper202\Database\PrereleaseRepair;
use Prosper202\Database\Schema\SchemaDefinition;

/** Columns and keys compared by what they hold, not by how a definition or a server spells them. */
final class ColumnComparisonTest extends TestCase
{
    use SchemaOnPaper;

    /** @return list<array{string, string, Fit}> what is there, what is asked for */
    public function types(): array
    {
        return [
            ['int(11)', 'int', Fit::Same],
            ['int(10) unsigned', 'INT UNSIGNED', Fit::Same],
            ['tinyint(1)', 'boolean', Fit::Same],
            ['decimal(10,0)', 'decimal', Fit::Same],
            ['longtext', 'json', Fit::Same],
            ['char(1)', 'char', Fit::Same],
            ["enum('a','b')", "enum( 'a', 'b' )", Fit::Same],
            ['bigint(20)', 'int(11)', Fit::Wider],
            ['int', 'mediumint unsigned', Fit::Wider],
            ['mediumint', 'mediumint unsigned', Fit::Narrower],
            ['mediumint unsigned', 'mediumint', Fit::Narrower],
            ['int unsigned', 'int', Fit::Narrower],
            ['varchar(120)', 'varchar(50)', Fit::Wider],
            ['varchar(50)', 'varchar(120)', Fit::Narrower],
            ['char(50)', 'varchar(50)', Fit::Narrower],
            ['text', 'varchar(255)', Fit::Wider],
            ['tinytext', 'varchar(255)', Fit::Narrower],
            ['varchar(255)', 'text', Fit::Narrower],
            ['mediumtext', 'text', Fit::Wider],
            ['decimal(12,2)', 'decimal(10,2)', Fit::Wider],
            ['decimal(12,4)', 'decimal(10,2)', Fit::Wider],
            ['decimal(10,4)', 'decimal(10,2)', Fit::Narrower],
            ['double', 'float', Fit::Wider],
            ["enum('b','a','c')", "enum('a','b')", Fit::Wider],
            ["enum('a')", "enum('a','b')", Fit::Narrower],
            ['varbinary(16)', 'varbinary(16)', Fit::Same],
            ['varchar(16)', 'varbinary(16)', Fit::Different],
            ['int', 'varchar(11)', Fit::Different],
            ['datetime', 'timestamp', Fit::Different],
            ['datetime(6)', 'datetime', Fit::Wider],
            ['uuid', 'varchar(36)', Fit::Different],
        ];
    }

    /** @dataProvider types */
    public function testATypeIsComparedByWhatItHolds(string $live, string $wanted, Fit $fit): void
    {
        self::assertSame($fit, ColumnType::parse($live)->fit(ColumnType::parse($wanted)));
    }

    public function testAnIdIsNeverNegativeSoItMayBecomeUnsigned(): void
    {
        $unsigned = ColumnType::parse('mediumint unsigned');
        self::assertSame(Fit::Wider, $unsigned->fit(ColumnType::parse('mediumint'), neverNegative: true));
        self::assertSame(Fit::Narrower, $unsigned->fit(ColumnType::parse('int'), neverNegative: true));
    }

    /**
     * @return list<array{string, array<string, string|null>, array<string, string|null>}> a declared column, and a row
     *        of each server for it
     */
    public function spellings(): array
    {
        return [
            ["`a` int(11) NOT NULL DEFAULT '0'",
                ['COLUMN_TYPE' => 'int(11)', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => '0'],
                ['COLUMN_TYPE' => 'int', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => '0']],
            ["`a` varchar(20) DEFAULT 'it''s'",
                [
                    'COLUMN_TYPE' => 'varchar(20)',
                    'COLUMN_DEFAULT' => "'it''s'",
                    'COLLATION_NAME' => 'utf8mb4_general_ci',
                ],
                ['COLUMN_TYPE' => 'varchar(20)', 'COLUMN_DEFAULT' => "it's", 'COLLATION_NAME' => 'utf8mb4_general_ci']],
            ['`a` varchar(20) COLLATE utf8mb4_bin DEFAULT NULL',
                ['COLUMN_TYPE' => 'varchar(20)', 'COLUMN_DEFAULT' => 'NULL', 'COLLATION_NAME' => 'utf8mb4_bin'],
                ['COLUMN_TYPE' => 'varchar(20)', 'COLUMN_DEFAULT' => null, 'COLLATION_NAME' => 'utf8mb4_bin']],
            ["`a` decimal(8,2) NOT NULL DEFAULT '0.00' COMMENT 'a, b'",
                ['COLUMN_TYPE' => 'decimal(8,2)', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => '0.00'],
                ['COLUMN_TYPE' => 'decimal(8,2)', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => '0.00']],
            ['`a` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                [
                    'COLUMN_TYPE' => 'timestamp',
                    'IS_NULLABLE' => 'NO',
                    'COLUMN_DEFAULT' => 'current_timestamp()',
                    'EXTRA' => 'on update current_timestamp()',
                ],
                ['COLUMN_TYPE' => 'timestamp', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => 'CURRENT_TIMESTAMP',
                    'EXTRA' => 'DEFAULT_GENERATED on update CURRENT_TIMESTAMP']],
            ['`a` int unsigned NOT NULL AUTO_INCREMENT',
                ['COLUMN_TYPE' => 'int(10) unsigned', 'IS_NULLABLE' => 'NO', 'EXTRA' => 'auto_increment'],
                ['COLUMN_TYPE' => 'int unsigned', 'IS_NULLABLE' => 'NO', 'EXTRA' => 'auto_increment']],
        ];
    }

    /**
     * @dataProvider spellings
     * @param array<string, string|null> $mariadb
     * @param array<string, string|null> $mysql
     */
    public function testADefinitionAndBothServersGiveOneColumn(string $declared, array $mariadb, array $mysql): void
    {
        $base = [
            'COLUMN_NAME' => 'a',
            'IS_NULLABLE' => 'YES',
            'COLUMN_DEFAULT' => null,
            'EXTRA' => '',
            'COLLATION_NAME' => null,
        ];
        $wanted = Column::declared($declared, 'utf8mb4_general_ci')->toArray();
        self::assertSame(
            $wanted,
            Column::reported(
                $mariadb + ['COLUMN_DEFAULT' => str_contains($declared, 'NOT NULL') ? null : 'NULL'] + $base,
                true
            )->toArray()
        );
        self::assertSame($wanted, Column::reported($mysql + $base, false)->toArray());
    }

    /** @return list<array{string}> */
    public function unreadable(): array
    {
        return [
            ['`a` int NOT NULL CHECK (a > 0)'],
            ['`a` int DEFAULT (1 + 1)'],
            ['`a` int REFERENCES t (b)'],
            ['a int'],
        ];
    }

    /** @dataProvider unreadable */
    public function testAColumnThatCannotBeReadToItsEndIsRefused(string $sql): void
    {
        $this->expectException(UnreadableDefinition::class);
        Column::declared($sql, 'utf8mb4_general_ci');
    }

    public function testEveryDefinitionIsReadWhole(): void
    {
        $read = 0;
        foreach (PrereleaseRepair::definitions() as $definition) {
            $table = Table::declared($definition);
            self::assertNotSame([], $table->columns, $definition->tableName);
            self::assertSame([], Comparison::of($table, $table));
            self::assertEquals(
                $table,
                Table::fromArray(json_decode(json_encode($table->toArray(), JSON_THROW_ON_ERROR), true))
            );
            $read++;
        }
        self::assertGreaterThan(250, $read);
    }

    public function testAKeyWithoutANameTakesTheOneTheServerGivesIt(): void
    {
        $table = Table::declared(new SchemaDefinition('t', 'CREATE TABLE IF NOT EXISTS `t` (`id` int NOT NULL, `b`'
            . ' varchar(20), PRIMARY KEY (`id`),'
            . ' KEY (`id`), UNIQUE KEY (`id`,`b`(20)), KEY `k` (`b`(5))) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'));
        self::assertSame(['primary', 'id', 'id_2', 'k'], array_keys($table->indexes));
        self::assertSame(
            'unique (id,b)',
            $table->indexes['id_2']->shape(),
            'a prefix as long as the column is the column'
        );
        self::assertSame('(b(5))', $table->indexes['k']->shape());
    }

    /**
     * @return array<string, array{0: Table, 1: bool, 2: string, 3?: Table}> a changed 202_aff_campaigns, whether it
     *        works, the part it names, and what is asked for where that is not the installer's
     */
    public function changes(): array
    {
        $name = '202_aff_campaigns';

        return [
            'wider' => [
                self::table($name, ['aff_campaign_name' => ['type' => 'varchar(120)']]),
                true,
                'aff_campaign_name',
            ],
            'narrower' => [
                self::table($name, ['aff_campaign_name' => ['type' => 'varchar(20)']]),
                false,
                'aff_campaign_name',
            ],
            'missing' => [self::table($name, ['aff_campaign_name' => null]), false, 'aff_campaign_name'],
            'null allowed' => [
                self::table($name, ['aff_campaign_name' => ['nullable' => true]]),
                true,
                'aff_campaign_name',
            ],
            'null refused' => [
                self::table($name, ['aff_campaign_url_2' => ['nullable' => false]]),
                false,
                'aff_campaign_url_2',
            ],
            'another default' => [
                self::table($name, ['aff_campaign_deleted' => ['default' => '=1']]),
                false,
                'aff_campaign_deleted',
            ],
            'exact collation' => [
                self::table($name, ['aff_campaign_name' => ['collation' => 'utf8mb4_bin']]),
                false,
                'aff_campaign_name',
            ],
            'another collation' => [
                self::table($name, ['aff_campaign_name' => ['collation' => 'utf8mb4_unicode_ci']]),
                true,
                'aff_campaign_name',
            ],
            'an extra column' => [self::table($name, ['theirs' => []]), true, 'theirs'],
            'an extra column nobody fills' => [
                self::table($name, ['theirs' => ['nullable' => false]]),
                false,
                'theirs',
            ],
            'an extra key' => [
                self::table($name, [], ['theirs' => new Index('theirs', false, ['aff_campaign_name'])]),
                true,
                'theirs',
            ],
            'an extra unique key' => [
                self::table($name, [], ['theirs' => new Index('theirs', true, ['aff_campaign_name'])]),
                false,
                'theirs',
            ],
            'a missing key' => [self::table($name, [], ['user_id' => null]), false, 'user_id'],
            'a missing key under another name' => [
                self::table($name, [], ['user_id' => null, 'u' => new Index('u', false, ['user_id'])]),
                true,
                'user_id',
            ],
            'a longer key' => [
                self::table($name, [], ['user_id' => new Index('user_id', false, ['user_id', 'aff_campaign_name'])]),
                true,
                'user_id',
            ],
            'a key on less of a column' => [self::table(
                $name,
                [],
                ['k' => new Index('k', false, ['aff_campaign_name(10)'])]
            ), false, 'k',
                self::table($name, [], ['k' => new Index('k', false, ['aff_campaign_name(20)'])])],
            'a key on more of a column' => [self::table(
                $name,
                [],
                ['k' => new Index('k', false, ['aff_campaign_name'])]
            ), true, 'k',
                self::table($name, [], ['k' => new Index('k', false, ['aff_campaign_name(20)'])])],
            'a unique key on more of a column' => [self::table(
                $name,
                [],
                ['k' => new Index('k', true, ['aff_campaign_name'])]
            ), false, 'k',
                self::table($name, [], ['k' => new Index('k', true, ['aff_campaign_name(20)'])])],
            'a unique key on more columns' => [self::table(
                $name,
                [],
                ['k' => new Index('k', true, ['user_id', 'aff_campaign_name'])]
            ), false, 'k',
                self::table($name, [], ['k' => new Index('k', true, ['user_id'])])],
            'another key of the name' => [
                self::table($name, [], ['user_id' => new Index('user_id', false, ['aff_campaign_name'])]),
                false,
                'user_id',
            ],
        ];
    }

    /** @dataProvider changes */
    public function testADifferenceSaysWhetherThisCodeWorksWithIt(
        Table $live,
        bool $works,
        string $part,
        ?Table $wanted = null
    ): void {
        $found = array_values(array_filter(
            Comparison::of($live, $wanted ?? self::database()->tables[$live->name]),
            static fn ($d): bool => $d->name === $part
        ));
        self::assertCount(1, $found);
        self::assertSame($works, $found[0]->works, $found[0]->why);
        self::assertStringEndsWith('.', $found[0]->why);
    }

    public function testColumnsInAnotherOrderAreSaidAndWork(): void
    {
        $wanted = self::database()->tables['202_aff_campaigns'];
        $live = new Table(
            $wanted->name,
            $wanted->engine,
            $wanted->collation,
            array_reverse($wanted->columns),
            $wanted->indexes
        );
        $found = Comparison::of($live, $wanted);
        self::assertSame(['order'], array_column(array_map(static fn ($d): array => $d->toArray(), $found), 'part'));
        self::assertTrue($found[0]->works);
    }

    /** @return list<array{string, string, string, bool}> from, to, the work, whether a stored value may be lost */
    public function columnChanges(): array
    {
        return [
            ['`a` int NOT NULL', '`a` int(11) NOT NULL DEFAULT \'1\'', Change::METADATA, false],
            ["`a` enum('a','b')", "`a` enum('a','b','c')", Change::METADATA, false],
            ["`a` enum('a','b')", "`a` enum('b','a')", Change::COPIES_TABLE, false],
            ["`a` enum('a','b')", "`a` enum('a')", Change::COPIES_TABLE, true],
            ['`a` varchar(64)', '`a` varchar(255)', Change::METADATA, false],
            ['`a` varchar(63)', '`a` varchar(64)', Change::COPIES_TABLE, false],
            ['`a` varchar(255)', '`a` varchar(64)', Change::COPIES_TABLE, true],
            ['`a` varchar(64)', '`a` varchar(64) COLLATE utf8mb4_bin', Change::COPIES_TABLE, false],
            ['`a` int', '`a` int NOT NULL', Change::REBUILDS_TABLE, false],
            ['`a` int', '`a` bigint', Change::COPIES_TABLE, false],
            ['`a` bigint', '`a` int', Change::COPIES_TABLE, true],
        ];
    }

    /** @dataProvider columnChanges */
    public function testAColumnsChangeSaysItsWorkAndWhatItMayCut(
        string $from,
        string $to,
        string $work,
        bool $cuts
    ): void {
        $read = static fn (string $sql): Column => Column::declared($sql, 'utf8mb4_general_ci');
        $change = Change::changeColumn(self::table('202_aff_campaigns'), $read($from), $read($to));
        self::assertSame([$work, $cuts], [$change->work, $change->cuts]);
        self::assertSame($cuts, str_contains((string) $change->breaksOldWriters(), 'no longer holds'));
    }
}
