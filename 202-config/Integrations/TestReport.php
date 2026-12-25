<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

/** What a connection's test walked through, a step at a time, and how each went. */
final class TestReport
{
    /** @var list<array{step: string, ok: bool|null, detail: string}> */
    private array $steps = [];

    /** @param bool|null $ok null for a step that was not made, with why */
    public function add(string $step, ?bool $ok, string $detail): self
    {
        $this->steps[] = ['step' => $step, 'ok' => $ok, 'detail' => $detail];

        return $this;
    }

    /** Whether every step that was made went through, and one was. */
    public function passed(): bool
    {
        $made = array_filter(array_column($this->steps, 'ok'), 'is_bool');

        return $made !== [] && !in_array(false, $made, true);
    }

    /** @return array{passed: bool, steps: list<array{step: string, ok: bool|null, detail: string}>} */
    public function toArray(): array
    {
        return ['passed' => $this->passed(), 'steps' => $this->steps];
    }
}
