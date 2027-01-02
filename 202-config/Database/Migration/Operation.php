<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

/** A recipe on one database: what it will change there, in which order, and how to tell that it did. */
final readonly class Operation
{
    /** How a run that stopped here goes on. */
    public const string BY_VERSION = 'the stored version: run again, the whole step is taken again';
    public const string BY_SCHEMA = 'the schema: run again, only what is missing is made';
    public const string BY_RECORD = '202_schema_repairs: run again, a finished run is not repeated';
    public const string BY_REPEAT = 'none: run again, it is repeated and changes nothing already changed';

    /**
     * @param list<string> $needs the ids of the operations that come before it
     * @param list<Change> $changes what it changes in the schema
     * @param array<string, array{what: string, rows: int}> $rewrites the tables whose rows it may write, with the
     *        server's estimate of their rows
     * @param array<string, int> $reads the tables it reads from end to end, with the same estimate
     * @param string $checkpoint one of the constants
     * @param ?string $stopsOldVersion why the version before cannot go on working beside it; null when it can
     * @param bool $needsBackup whether only a backup brings back what was there before
     * @param ?string $remaining a read that counts what it has left to do, 0 once it is done
     */
    public function __construct(
        public string $id,
        public string $revision,
        public string $title,
        public bool $frozen,
        public bool $described,
        public array $needs,
        public array $changes,
        public array $rewrites,
        public array $reads,
        public string $work,
        public string $checkpoint,
        public ?string $stopsOldVersion,
        public bool $needsBackup,
        public ?string $remaining,
    ) {
    }

    /** @return list<string> the changes that cannot be seen in this schema, in words */
    public function missingFrom(LiveSchema $schema): array
    {
        return array_values(array_map(
            static fn (Change $c): string => $c->say(),
            array_filter($this->changes, static fn (Change $c): bool => !$c->isMadeIn($schema))
        ));
    }

    /** @return array<mixed> */
    public function toArray(): array
    {
        return [
            'changes' => array_map(static fn (Change $c): array => $c->toArray(), $this->changes),
        ] + get_object_vars($this);
    }

    /** @throws \UnexpectedValueException */
    public static function fromSaved(Saved $data): self
    {
        return new self(
            $data->string('id'),
            $data->string('revision'),
            $data->string('title'),
            $data->bool('frozen'),
            $data->bool('described'),
            $data->strings('needs'),
            array_values($data->map(
                'changes',
                static fn (Saved $of, string $key): Change => Change::fromSaved($of->part($key))
            )),
            $data->map('rewrites', static fn (Saved $of, string $table): array => [
                'what' => $of->part($table)->string('what'),
                'rows' => $of->part($table)->int('rows'),
            ]),
            $data->map('reads', static fn (Saved $of, string $table): int => $of->int($table)),
            $data->string('work'),
            $data->string('checkpoint'),
            $data->stringOrNull('stopsOldVersion'),
            $data->bool('needsBackup'),
            $data->stringOrNull('remaining')
        );
    }
}
