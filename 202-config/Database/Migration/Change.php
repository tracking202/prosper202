<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

/**
 * One change to one table. What it is done to, what was there and what will
 * be: enough to say it, to cost it, and to see afterwards that it was made.
 */
final readonly class Change
{
    public const string MAKE_TABLE = 'make table';
    public const string DROP_TABLE = 'drop table';
    public const string ADD_COLUMN = 'add column';
    public const string CHANGE_COLUMN = 'change column';
    public const string DROP_COLUMN = 'drop column';
    public const string ADD_INDEX = 'add index';
    public const string CHANGE_INDEX = 'change index';
    public const string DROP_INDEX = 'drop index';

    /** What the server has to do for it at most, least first. All but the last leave the table open to writes. */
    public const string METADATA = 'metadata';
    public const string READS_TABLE = 'reads the table';
    public const string REBUILDS_TABLE = 'rebuilds the table';
    public const string COPIES_TABLE = 'copies the table, writes wait';
    private const array WORK = [self::METADATA, self::READS_TABLE, self::REBUILDS_TABLE, self::COPIES_TABLE];

    /**
     * @param string $name the column or index; the table again for a table
     * @param bool $cuts whether a value stored now may not survive it
     */
    private function __construct(
        public string $what,
        public string $table,
        public string $name,
        public Column|Index|null $from,
        public Column|Index|null $to,
        public string $work,
        public int $rows,
        public int $bytes,
        public bool $cuts,
    ) {
    }

    public static function makeTable(Table $table): self
    {
        return new self(self::MAKE_TABLE, $table->name, $table->name, null, null, self::METADATA, 0, 0, false);
    }

    public static function dropTable(Table $table): self
    {
        return new self(
            self::DROP_TABLE,
            $table->name,
            $table->name,
            null,
            null,
            self::METADATA,
            $table->rows,
            $table->bytes,
            true
        );
    }

    /** @param bool $instant whether the server adds a column anywhere in a table without rebuilding it */
    public static function addColumn(Table $table, Column $column, bool $instant): self
    {
        $work = match (true) {
            $column->generated, $column->autoIncrement => self::COPIES_TABLE,
            $instant => self::METADATA,
            default => self::REBUILDS_TABLE,
        };

        return new self(
            self::ADD_COLUMN,
            $table->name,
            $column->name,
            null,
            $column,
            $work,
            $table->rows,
            $table->bytes,
            false
        );
    }

    public static function dropColumn(Table $table, Column $column, bool $instant): self
    {
        $work = $instant ? self::METADATA : self::REBUILDS_TABLE;

        return new self(
            self::DROP_COLUMN,
            $table->name,
            $column->name,
            $column,
            null,
            $work,
            $table->rows,
            $table->bytes,
            true
        );
    }

    /** @param bool $neverNegative as ColumnType::fit() takes it */
    public static function changeColumn(Table $table, Column $from, Column $to, bool $neverNegative = false): self
    {
        $was = ColumnType::parse($from->type);
        $becomes = ColumnType::parse($to->type);
        $cuts = !$becomes->fit($was, $neverNegative)->holds();
        $appended = $was->name === 'enum' && $becomes->name === 'enum'
            && array_slice($becomes->arguments, 0, count($was->arguments)) === $was->arguments
            && (count($was->arguments) < 256) === (count($becomes->arguments) < 256);
        $sameStorage = (
            $was->normal() === $becomes->normal() || $appended || self::onlyLonger($was, $becomes, $from)
        ) && $from->collation === $to->collation
            && $from->generated === $to->generated && $from->autoIncrement === $to->autoIncrement;
        $work = match (true) {
            !$sameStorage => self::COPIES_TABLE,
            $from->nullable !== $to->nullable => self::REBUILDS_TABLE,
            default => self::METADATA,
        };

        return new self(
            self::CHANGE_COLUMN,
            $table->name,
            $to->name,
            $from,
            $to,
            $work,
            $table->rows,
            $table->bytes,
            $cuts
        );
    }

    /** A varchar made longer, where the server still writes its length in as many bytes. */
    private static function onlyLonger(ColumnType $was, ColumnType $becomes, Column $column): bool
    {
        $bytes = str_starts_with((string) $column->collation, 'utf8mb4_') ? 4 : null;

        return $bytes !== null && $was->name === 'varchar' && $becomes->name === 'varchar'
            && (int) $becomes->arguments[0] >= (int) $was->arguments[0]
            && ((int) $was->arguments[0] * $bytes < 256) === ((int) $becomes->arguments[0] * $bytes < 256);
    }

    public static function addIndex(Table $table, Index $index): self
    {
        return new self(
            self::ADD_INDEX,
            $table->name,
            $index->name,
            null,
            $index,
            self::READS_TABLE,
            $table->rows,
            $table->bytes,
            false
        );
    }

    public static function changeIndex(Table $table, Index $from, Index $to): self
    {
        $work = $to->name === 'PRIMARY' ? self::REBUILDS_TABLE : self::READS_TABLE;

        return new self(
            self::CHANGE_INDEX,
            $table->name,
            $to->name,
            $from,
            $to,
            $work,
            $table->rows,
            $table->bytes,
            false
        );
    }

    public static function dropIndex(Table $table, Index $index): self
    {
        return new self(
            self::DROP_INDEX,
            $table->name,
            $index->name,
            $index,
            null,
            self::METADATA,
            $table->rows,
            $table->bytes,
            false
        );
    }

    /** @param list<self> $changes */
    public static function mostWork(array $changes): string
    {
        $most = 0;
        foreach ($changes as $change) {
            // Making a table, or changing one without a row, is nothing to wait for.
            $most = max($most, $change->rows === 0 ? 0 : (int) array_search($change->work, self::WORK, true));
        }

        return self::WORK[$most];
    }

    /** Whether it can be read from the schema that it was made. */
    public function isMadeIn(LiveSchema $schema): bool
    {
        $table = $schema->tables[$this->table] ?? null;
        if ($this->what === self::MAKE_TABLE || $this->what === self::DROP_TABLE) {
            return ($table !== null) === ($this->what === self::MAKE_TABLE);
        }
        $key = strtolower($this->name);
        if ($this->what === self::DROP_COLUMN || $this->what === self::DROP_INDEX) {
            return !isset($table?->{$this->what === self::DROP_COLUMN ? 'columns' : 'indexes'}[$key]);
        }
        if ($this->to instanceof Index) {
            return ($table?->indexes[$key] ?? null)?->shape() === $this->to->shape();
        }
        $column = $table?->columns[$key] ?? null;

        return $column !== null && $this->to instanceof Column
            && ColumnType::parse($column->type)->fit(ColumnType::parse($this->to->type))->holds()
            && $column->nullable === $this->to->nullable && $column->default === $this->to->default
            && Column::sameCollation($column->collation, $this->to->collation);
    }

    /**
     * Whether the version this replaces goes on working beside it: null when
     * it does, why not otherwise.
     */
    public function breaksOldWriters(): ?string
    {
        $part = $this->table . '.' . $this->name;
        if ($this->what === self::DROP_TABLE || $this->what === self::DROP_COLUMN) {
            return 'it may still read or write ' . $part;
        }
        if ($this->to instanceof Index) {
            $was = $this->from instanceof Index && $this->from->unique;

            return $this->to->unique && !$was ? $part . ' may refuse a row it writes' : null;
        }
        if (!$this->to instanceof Column) {
            return null;
        }
        if ($this->cuts) {
            return 'it may write a value ' . $part . ' no longer holds';
        }
        $asks = !$this->to->nullable && !$this->to->autoIncrement && !$this->to->generated;
        $asked = $this->from instanceof Column ? !$this->from->nullable : $this->to->default !== null;

        return $asks && !$asked ? 'its new rows may give ' . $part . ' no value' : null;
    }

    public function say(): string
    {
        $of = static fn (Column|Index|null $part): string => $part instanceof Column ? Comparison::describe($part)
            : ($part?->shape() ?? '');

        return match ($this->what) {
            self::MAKE_TABLE, self::DROP_TABLE => $this->what . ' ' . $this->table,
            self::CHANGE_COLUMN, self::CHANGE_INDEX => $this->what . ' ' . $this->table . '.' . $this->name . ': '
                . $of($this->from) . ' to ' . $of($this->to),
            self::ADD_COLUMN, self::ADD_INDEX => $this->what . ' ' . $this->table . '.' . $this->name . ' '
                . $of($this->to),
            default => $this->what . ' ' . $this->table . '.' . $this->name,
        };
    }

    /** @return array<mixed> */
    public function toArray(): array
    {
        $part = static fn (Column|Index|null $of): ?array => $of === null ? null
            : [$of instanceof Column ? 'column' : 'index' => $of->toArray()];

        return ['from' => $part($this->from), 'to' => $part($this->to)] + get_object_vars($this);
    }

    /** @throws \UnexpectedValueException */
    public static function fromSaved(Saved $data): self
    {
        $part = static function (string $side) use ($data): Column|Index|null {
            $of = $data->partOrNull($side);
            if ($of === null) {
                return null;
            }

            return $of->has('column') ? Column::fromSaved($of->part('column')) : Index::fromSaved($of->part('index'));
        };

        return new self(
            $data->string('what'),
            $data->string('table'),
            $data->string('name'),
            $part('from'),
            $part('to'),
            $data->string('work'),
            $data->int('rows'),
            $data->int('bytes'),
            $data->bool('cuts')
        );
    }
}
