<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

/** One key of a table, its primary key included (`PRIMARY`). */
final readonly class Index
{
    /** @param list<string> $columns each `name`, or `name(191)` for the first characters of it */
    public function __construct(
        public string $name,
        public bool $unique,
        public array $columns,
        public string $kind = 'BTREE',
    ) {
    }

    /** What it does, whatever its name: two keys with one of these are the same key. */
    public function shape(): string
    {
        return ($this->unique ? 'unique ' : '') . ($this->kind === 'BTREE' ? '' : strtolower($this->kind) . ' ')
            . '(' . strtolower(implode(',', $this->columns)) . ')';
    }

    /** @return array<mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** @throws \UnexpectedValueException */
    public static function fromSaved(Saved $data): self
    {
        return new self(
            $data->string('name'),
            $data->bool('unique'),
            $data->strings('columns'),
            $data->string('kind')
        );
    }
}
