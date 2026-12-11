<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks\Rule;

use Prosper202\Benchmarks\ValueRefused;

/**
 * An object with exactly the keys given, each through its own rule; a key
 * missing or one not listed is refused (CLAUDE.md #4). With $refuseAllNull,
 * an object whose every value is null is refused: it says nothing, so it is
 * not sent.
 */
final class Keyed implements Rule
{
    /** @param array<string, Rule> $keys */
    public function __construct(public readonly array $keys, public readonly bool $refuseAllNull = false)
    {
        // Keys 0..n would encode as a JSON list, not an object.
        if ($keys === [] || array_is_list($keys)) {
            throw new \LogicException('A keyed value needs keys that are not 0, 1, 2...');
        }
    }

    public function bucket(mixed $figure, string $path): mixed
    {
        if (!is_array($figure)) {
            throw new ValueRefused($path, 'must be an object with keys ' . implode(', ', array_keys($this->keys)));
        }
        foreach (array_keys($figure) as $key) {
            if (!array_key_exists((string) $key, $this->keys)) {
                throw new ValueRefused($path . '.' . $key, 'is not a key of ' . $path);
            }
        }
        $out = [];
        $allNull = true;
        foreach ($this->keys as $key => $rule) {
            $key = (string) $key;
            if (!array_key_exists($key, $figure)) {
                throw new ValueRefused($path . '.' . $key, 'is missing');
            }
            $out[$key] = $rule->bucket($figure[$key], $path . '.' . $key);
            $allNull = $allNull && $out[$key] === null;
        }
        if ($this->refuseAllNull && $allNull) {
            throw new ValueRefused($path, 'every value is empty, so there is nothing to send');
        }

        return $out;
    }

    public function leaves(): array
    {
        $leaves = [];
        foreach ($this->keys as $rule) {
            array_push($leaves, ...$rule->leaves());
        }

        return $leaves;
    }
}
