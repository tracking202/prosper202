<?php

declare(strict_types=1);

namespace Prosper202\Extension;

/**
 * Reads one object of a manifest strictly: a key it was not told of, a
 * missing one and a value of another type are each named in $errors, which
 * the readers of the objects inside it share.
 */
final class ManifestReader
{
    /** @var array<string, string> path => what is wrong */
    public array $errors = [];

    /** @var array<string, mixed> */
    private array $values;

    /** @param list<string> $known */
    public function __construct(\stdClass $object, private readonly string $path, array $known, ?self $parent = null)
    {
        if ($parent !== null) {
            $this->errors = &$parent->errors;
        }
        $this->values = get_object_vars($object);
        foreach (array_keys($this->values) as $key) {
            if (!in_array((string) $key, $known, true)) {
                $this->errors[$path . '.' . $key] = 'is not a field of a manifest here; the fields are ' . implode(', ', $known);
            }
        }
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    public function raw(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    /** One line of text, 1 to $max characters; null, with the reason noted, when it is not. */
    public function text(string $key, int $max, ?string $pattern = null, string $form = '', bool $required = true): ?string
    {
        if (!$this->has($key)) {
            return $this->missing($key, $required);
        }
        $problem = self::textProblem($this->values[$key], $max, $pattern, $form);
        if ($problem !== null) {
            $this->errors[$this->path . '.' . $key] = $problem;

            return null;
        }

        return (string) $this->values[$key];
    }

    /**
     * A list of texts, [] when the key is absent. The ones that are wrong are
     * noted and left out.
     *
     * @return list<string>
     */
    public function texts(string $key, int $maxItems, int $max, ?string $pattern = null, string $form = ''): array
    {
        $texts = [];
        foreach ($this->items($key, $maxItems) as $i => $item) {
            $problem = self::textProblem($item, $max, $pattern, $form);
            if ($problem !== null) {
                $this->errors[$this->path . '.' . $key . '.' . $i] = $problem;
                continue;
            }
            $texts[] = (string) $item;
        }

        return $texts;
    }

    public function integer(string $key, int $min, int $max, bool $required = true): ?int
    {
        if (!$this->has($key)) {
            return $this->missing($key, $required);
        }
        $value = $this->values[$key];
        if (!is_int($value) || $value < $min || $value > $max) {
            $this->errors[$this->path . '.' . $key] = 'must be a whole number from ' . $min . ' to ' . $max;

            return null;
        }

        return $value;
    }

    public function flag(string $key, bool $default): bool
    {
        if (!$this->has($key)) {
            return $default;
        }
        if (!is_bool($this->values[$key])) {
            $this->errors[$this->path . '.' . $key] = 'must be true or false';

            return $default;
        }

        return $this->values[$key];
    }

    /** @param list<string> $known */
    public function object(string $key, array $known, bool $required): ?self
    {
        if (!$this->has($key)) {
            return $this->missing($key, $required);
        }
        if (!$this->values[$key] instanceof \stdClass) {
            $this->errors[$this->path . '.' . $key] = 'must be an object';

            return null;
        }

        return new self($this->values[$key], $this->path . '.' . $key, $known, $this);
    }

    /**
     * @param list<string> $known
     * @return array<int, self>
     */
    public function objects(string $key, int $maxItems, array $known): array
    {
        $objects = [];
        foreach ($this->items($key, $maxItems) as $i => $item) {
            if (!$item instanceof \stdClass) {
                $this->errors[$this->path . '.' . $key . '.' . $i] = 'must be an object';
                continue;
            }
            $objects[$i] = new self($item, $this->path . '.' . $key . '.' . $i, $known, $this);
        }

        return $objects;
    }

    /** @return list<mixed> */
    private function items(string $key, int $maxItems): array
    {
        if (!$this->has($key)) {
            return [];
        }
        $items = $this->values[$key];
        if (!is_array($items) || count($items) > $maxItems) {
            $this->errors[$this->path . '.' . $key] = 'must be a list of at most ' . $maxItems;

            return [];
        }

        return array_values($items);
    }

    private function missing(string $key, bool $required): null
    {
        if ($required) {
            $this->errors[$this->path . '.' . $key] = 'is required';
        }

        return null;
    }

    private static function textProblem(mixed $value, int $max, ?string $pattern, string $form): ?string
    {
        if (!is_string($value)) {
            return 'must be text';
        }
        if (trim($value) === '' || mb_strlen($value, 'UTF-8') > $max) {
            return 'must be 1 to ' . $max . ' characters';
        }
        // Control characters, and the ones that reorder what a person reads.
        if (preg_match('/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $value) !== 0) {
            return 'holds a character that cannot be shown';
        }
        if ($pattern !== null && preg_match($pattern, $value) !== 1) {
            return 'must be ' . $form;
        }

        return null;
    }
}
