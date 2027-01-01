<?php

declare(strict_types=1);

namespace Prosper202\Install;

/** What each step of a run did, in order; the machine-readable answer of bin/p202-install. */
final class InstallReport implements \JsonSerializable
{
    public const string DONE = 'done';
    /** It was so already; nothing was changed. */
    public const string ALREADY = 'already';
    public const string SKIPPED = 'skipped';
    /** Not known to be so. Never read as done. */
    public const string UNCONFIRMED = 'unconfirmed';
    public const string FAILED = 'failed';

    /** @var list<array{step: string, status: string, detail: string}> */
    private array $steps = [];
    /** @var array<string, string|bool|int|null> */
    private array $facts = [];

    /** @param (\Closure(string, string, string): void)|null $onStep told of each step as it ends */
    public function __construct(private readonly ?\Closure $onStep = null)
    {
    }

    public function add(string $step, string $status, string $detail): void
    {
        $this->steps[] = ['step' => $step, 'status' => $status, 'detail' => $detail];
        if ($this->onStep !== null) {
            ($this->onStep)($step, $status, $detail);
        }
    }

    public function set(string $fact, string|bool|int|null $value): void
    {
        $this->facts[$fact] = $value;
    }

    public function has(string $status): bool
    {
        return in_array($status, array_column($this->steps, 'status'), true);
    }

    public function statusOf(string $step): ?string
    {
        $found = null;
        foreach ($this->steps as $each) {
            $found = $each['step'] === $step ? $each['status'] : $found;
        }

        return $found;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'ok' => !$this->has(self::FAILED),
            'complete' => !$this->has(self::FAILED) && !$this->has(self::UNCONFIRMED),
            'steps' => $this->steps,
        ] + $this->facts;
    }
}
