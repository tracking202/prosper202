<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

/** One way a table that is there is not the one a definition asks for. */
final readonly class Difference
{
    public const string TABLE = 'table';
    public const string COLUMN = 'column';
    public const string INDEX = 'index';
    public const string ORDER = 'order';

    /**
     * @param string $part one of the constants
     * @param ?string $live what is there, null for nothing
     * @param ?string $wanted what the definition asks for, null for nothing: the part is the operator's, or an older
     *        version's
     * @param bool $works whether this code works with what is there
     * @param string $why what follows from it, in a sentence
     */
    public function __construct(
        public string $table,
        public string $part,
        public string $name,
        public ?string $live,
        public ?string $wanted,
        public bool $works,
        public string $why,
    ) {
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
            $data->string('table'),
            $data->string('part'),
            $data->string('name'),
            $data->stringOrNull('live'),
            $data->stringOrNull('wanted'),
            $data->bool('works'),
            $data->string('why')
        );
    }
}
