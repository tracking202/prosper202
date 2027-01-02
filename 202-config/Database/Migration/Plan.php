<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

/**
 * What an upgrade will do to one database, worked out without touching it.
 * It holds for that database and that code only: staleness() says when either
 * has changed since.
 */
final readonly class Plan
{
    /** The shape of toArray(); raised when a reader of an older one could misread it. */
    public const int FORMAT = 1;

    /**
     * @param string $why the state in a sentence
     * @param ?string $from the stored version, null where there is none
     * @param list<Operation> $operations in the order they run; none when nothing may or need run
     * @param list<Difference> $left what this code asks for that will still be missing after it
     * @param list<Difference> $customizations what an operator, or a release no longer made, added or widened, and
     *        keeps
     * @param list<string> $otherTables tables this code does not know, kept
     * @param list<string> $attached views, triggers and foreign keys that are no part of an install, kept
     * @param list<string> $blockers why it may not be run as it is, each with what to do
     * @param bool $described whether every step it takes is written down; without that, its changes are not all
     *        listed, and nothing is said of what is left or kept
     */
    public function __construct(
        public State $state,
        public string $why,
        public ?string $from,
        public Target $target,
        public string $schema,
        public array $operations,
        public array $left,
        public array $customizations,
        public array $otherTables,
        public array $attached,
        public array $blockers,
        public bool $described,
    ) {
    }

    public function mayRun(): bool
    {
        return $this->state->mayRun() && $this->blockers === [];
    }

    public function isCustomized(): bool
    {
        return $this->customizations !== [] || $this->otherTables !== [] || $this->attached !== [];
    }

    /** One plan, one id: the same database and code give the same one. */
    public function id(): string
    {
        return hash('sha256', json_encode(
            [
                self::FORMAT,
                $this->schema,
                $this->target,
                array_map(static fn (Operation $o): array => [$o->id, $o->revision], $this->operations),
            ],
            JSON_THROW_ON_ERROR
        ));
    }

    /**
     * Why this plan no longer holds, null while it does. Asked under the
     * upgrade lock, where nothing else of an upgrade can move.
     */
    public function staleness(LiveSchema $now, Target $code): ?string
    {
        return match (true) {
            $code->version !== $this->target->version => 'it was made for version ' . $this->target->version
                . ', and the files are version ' . $code->version . ' now',
            $code->revision !== $this->target->revision || $code->package !== $this->target->package =>
                'the files that run the upgrade have changed since',
            $now->version !== $this->from => 'the database was at version ' . ($this->from ?? 'none')
                . ', and is at ' . ($now->version ?? 'none') . ' now',
            $now->fingerprint() !== $this->schema => 'the database\'s tables have changed since',
            default => null,
        };
    }

    /**
     * What an upgrade that finished did not leave as planned, in words.
     *
     * @return list<string>
     */
    public function unfinished(LiveSchema $after): array
    {
        $missing = $after->version === $this->target->version ? []
            : ['the stored version is ' . ($after->version ?? 'none') . ', not ' . $this->target->version];
        // Only what stands at the end can be looked for: a later operation may take back what an earlier one made.
        $last = [];
        foreach ($this->operations as $operation) {
            foreach ($operation->changes as $change) {
                if ($change->what === Change::DROP_TABLE) {
                    $last = array_filter($last, static fn (Change $c): bool => $c->table !== $change->table);
                }
                $part = str_contains($change->what, 'table') ? ''
                    : (str_contains($change->what, 'index') ? 'index ' : 'column ') . strtolower($change->name);
                $last[$change->table . "\0" . $part] = $change;
            }
        }
        foreach ($last as $change) {
            if (!$change->isMadeIn($after)) {
                $missing[] = $change->say();
            }
        }

        return $missing;
    }

    /** @return array<mixed> */
    public function toArray(): array
    {
        return [
            'format' => self::FORMAT,
            'id' => $this->id(),
            'state' => $this->state->value,
            'target' => get_object_vars($this->target),
            'may_run' => $this->mayRun(),
            'customized' => $this->isCustomized(),
            'operations' => array_map(static fn (Operation $o): array => $o->toArray(), $this->operations),
            'left' => array_map(static fn (Difference $d): array => $d->toArray(), $this->left),
            'customizations' => array_map(static fn (Difference $d): array => $d->toArray(), $this->customizations),
        ] + get_object_vars($this);
    }

    /**
     * @param array<mixed> $data
     * @throws UnreadablePlan when it is not one toArray() made, or not as it made it
     */
    public static function fromArray(array $data): self
    {
        if (($data['format'] ?? null) !== self::FORMAT) {
            throw new UnreadablePlan('the plan has another format than this version writes: make it again');
        }
        try {
            $saved = new Saved($data);
            $target = $saved->part('target');
            $difference = static fn (Saved $of, string $key): Difference => Difference::fromSaved($of->part($key));
            $plan = new self(
                State::tryFrom($saved->string('state')) ?? throw new \UnexpectedValueException('it names no state'),
                $saved->string('why'),
                $saved->stringOrNull('from'),
                new Target($target->string('version'), $target->string('revision'), $target->string('package')),
                $saved->string('schema'),
                array_values($saved->map(
                    'operations',
                    static fn (Saved $of, string $key): Operation => Operation::fromSaved($of->part($key))
                )),
                array_values($saved->map('left', $difference)),
                array_values($saved->map('customizations', $difference)),
                $saved->strings('otherTables'),
                $saved->strings('attached'),
                $saved->strings('blockers'),
                $saved->bool('described')
            );
        } catch (\UnexpectedValueException $e) {
            throw new UnreadablePlan('the plan could not be read: ' . $e->getMessage(), 0, $e);
        }
        if ($plan->toArray() != $data) {
            throw new UnreadablePlan('the plan was changed after it was made: make it again');
        }

        return $plan;
    }
}
