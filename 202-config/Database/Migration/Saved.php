<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

/**
 * What a class of this namespace saved of itself (toArray()), read back part
 * by part: one that is missing, or not what was saved, throws, as a cast would
 * make it '' or 0.
 */
final readonly class Saved
{
    /** @param array<mixed> $data */
    public function __construct(private array $data)
    {
    }

    public function has(string $part): bool
    {
        return array_key_exists($part, $this->data);
    }

    private function get(string $part): mixed
    {
        return array_key_exists($part, $this->data) ? $this->data[$part]
            : throw new \UnexpectedValueException('it has no ' . $part);
    }

    private static function wrong(string $part): \UnexpectedValueException
    {
        return new \UnexpectedValueException('its ' . $part . ' is not what was saved');
    }

    public function string(string $part): string
    {
        $value = $this->get($part);

        return is_string($value) ? $value : throw self::wrong($part);
    }

    public function stringOrNull(string $part): ?string
    {
        return $this->get($part) === null ? null : $this->string($part);
    }

    public function int(string $part): int
    {
        $value = $this->get($part);

        return is_int($value) ? $value : throw self::wrong($part);
    }

    public function bool(string $part): bool
    {
        $value = $this->get($part);

        return is_bool($value) ? $value : throw self::wrong($part);
    }

    public function part(string $part): self
    {
        $value = $this->get($part);

        return new self(is_array($value) ? $value : throw self::wrong($part));
    }

    public function partOrNull(string $part): ?self
    {
        return $this->get($part) === null ? null : $this->part($part);
    }

    /** @return list<string> */
    public function strings(string $part): array
    {
        return array_values($this->map($part, static fn (self $of, string $key): string => $of->string($key)));
    }

    /**
     * @template T
     * @param callable(self, string): T $read given the list and the key to read of it
     * @return array<string, T>
     */
    public function map(string $part, callable $read): array
    {
        $of = $this->part($part);
        $values = [];
        foreach (array_keys($of->data) as $key) {
            $values[(string) $key] = $read($of, (string) $key);
        }

        return $values;
    }
}
