<?php

declare(strict_types=1);

namespace Tests\Support;

use LogicException;
use stdClass;

/**
 * Checks a value against a JSON Schema (draft 2020-12), for the schemas in
 * schemas/. It knows the keywords those use and throws on any other, so a
 * keyword it cannot check is never read as satisfied (CLAUDE.md #20).
 *
 * Values are decoded with objects as stdClass, so {} and [] stay apart.
 */
final class JsonSchema
{
    public const DIALECT = 'https://json-schema.org/draft/2020-12/schema';

    private const ANNOTATIONS = ['$schema', '$comment', '$defs', 'title', 'description'];

    /** @var array<string, stdClass> */
    private static array $files = [];

    private function __construct(private readonly string $file, private readonly stdClass $root)
    {
    }

    public static function load(string $file): self
    {
        $real = realpath($file);
        if ($real === false) {
            throw new LogicException("No schema at $file");
        }
        if (!isset(self::$files[$real])) {
            $decoded = self::decodeFile($real);
            if (!$decoded instanceof stdClass) {
                throw new LogicException("$file is not a JSON object");
            }
            self::$files[$real] = $decoded;
        }

        return new self($real, self::$files[$real]);
    }

    public static function decodeFile(string $file): mixed
    {
        $text = file_get_contents($file);
        if ($text === false) {
            throw new LogicException("$file cannot be read");
        }

        return json_decode($text, false, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Every way the value breaks the schema: where, as a JSON pointer (that
     * of the member itself for one that is missing or unknown), and which
     * keyword refused it.
     *
     * @return list<array{at: string, keyword: string}>
     */
    public function errors(mixed $value): array
    {
        return $this->check($this->root, $value, '');
    }

    /** A value PHP holds, as the JSON it is sent as decodes: an empty array is []. */
    public static function fromPhp(mixed $value): mixed
    {
        return json_decode(json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), false, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Reads the whole schema, used or not: throws on a keyword this class
     * does not know, a pattern that does not compile, a reference that leads
     * nowhere, and a required member no property describes.
     */
    public function assertReadable(): void
    {
        if (($this->root->{'$schema'} ?? null) !== self::DIALECT) {
            throw new LogicException("$this->file does not name the 2020-12 dialect");
        }
        $this->read($this->root, '#');
    }

    private function read(mixed $schema, string $at): void
    {
        if (is_bool($schema)) {
            return;
        }
        if (!$schema instanceof stdClass) {
            throw new LogicException("$this->file $at is not a schema");
        }
        foreach (get_object_vars($schema) as $keyword => $arg) {
            $here = "$at/$keyword";
            switch ($keyword) {
                case 'properties':
                case '$defs':
                    foreach (get_object_vars($arg) as $name => $sub) {
                        $this->read($sub, "$here/$name");
                    }
                    break;
                case 'allOf':
                case 'anyOf':
                    if (!is_array($arg) || $arg === []) {
                        throw new LogicException("$this->file $here is not a list of schemas");
                    }
                    foreach ($arg as $i => $sub) {
                        $this->read($sub, "$here/$i");
                    }
                    break;
                case 'items':
                case 'additionalProperties':
                case 'not':
                case 'if':
                case 'then':
                    $this->read($arg, $here);
                    break;
                case 'pattern':
                    self::matches($arg, '');
                    break;
                case '$ref':
                    [$other, $target] = $this->resolve($arg);
                    if (!$target instanceof stdClass) {
                        throw new LogicException("$this->file $here: " . $other->file . ' holds no schema there');
                    }
                    break;
                case 'type':
                    foreach ((array) $arg as $type) {
                        self::isType($type, null);
                    }
                    break;
                case 'required':
                    foreach ($arg as $name) {
                        if (isset($schema->additionalProperties) && !isset($schema->properties->{$name})) {
                            throw new LogicException("$this->file $here names $name, which properties does not");
                        }
                    }
                    break;
                default:
                    if (!in_array($keyword, [...self::ANNOTATIONS, 'const', 'enum', 'minItems', 'maxItems',
                        'minLength', 'maxLength', 'minimum', 'maximum', 'multipleOf'], true)) {
                        throw new LogicException("$this->file $here: JsonSchema does not know the keyword $keyword");
                    }
            }
        }
    }

    /** @return list<array{at: string, keyword: string}> */
    private function check(mixed $schema, mixed $value, string $at): array
    {
        if (is_bool($schema)) {
            return $schema ? [] : [['at' => $at, 'keyword' => 'false']];
        }
        $errors = [];
        $fail = static function (string $keyword, ?string $where = null) use (&$errors, $at): void {
            $errors[] = ['at' => $where ?? $at, 'keyword' => $keyword];
        };
        $isObject = $value instanceof stdClass;
        $isList = is_array($value);
        $isNumber = is_int($value) || is_float($value);
        foreach (get_object_vars($schema) as $keyword => $arg) {
            switch ($keyword) {
                case '$ref':
                    [$other, $target] = $this->resolve($arg);
                    $errors = [...$errors, ...$other->check($target, $value, $at)];
                    break;
                case 'type':
                    $ok = false;
                    foreach ((array) $arg as $type) {
                        $ok = $ok || self::isType($type, $value);
                    }
                    if (!$ok) {
                        // The other keywords speak of a value of another type.
                        return [...$errors, ['at' => $at, 'keyword' => 'type']];
                    }
                    break;
                case 'const':
                    self::equal($arg, $value) || $fail('const');
                    break;
                case 'enum':
                    $in = false;
                    foreach ($arg as $one) {
                        $in = $in || self::equal($one, $value);
                    }
                    $in || $fail('enum');
                    break;
                case 'required':
                    foreach ($isObject ? $arg : [] as $name) {
                        property_exists($value, $name) || $fail('required', "$at/$name");
                    }
                    break;
                case 'properties':
                    foreach ($isObject ? get_object_vars($arg) : [] as $name => $sub) {
                        if (property_exists($value, (string) $name)) {
                            $errors = [...$errors, ...$this->check($sub, $value->{$name}, "$at/$name")];
                        }
                    }
                    break;
                case 'additionalProperties':
                    foreach ($isObject ? get_object_vars($value) : [] as $name => $member) {
                        if (isset($schema->properties) && property_exists($schema->properties, (string) $name)) {
                            continue;
                        }
                        if ($arg === false) {
                            $fail('additionalProperties', "$at/$name");
                        } else {
                            $errors = [...$errors, ...$this->check($arg, $member, "$at/$name")];
                        }
                    }
                    break;
                case 'items':
                    foreach ($isList ? $value : [] as $i => $entry) {
                        $errors = [...$errors, ...$this->check($arg, $entry, "$at/$i")];
                    }
                    break;
                case 'minItems':
                    !$isList || count($value) >= $arg || $fail($keyword);
                    break;
                case 'maxItems':
                    !$isList || count($value) <= $arg || $fail($keyword);
                    break;
                case 'pattern':
                    !is_string($value) || self::matches($arg, $value) || $fail($keyword);
                    break;
                case 'minLength':
                    !is_string($value) || mb_strlen($value) >= $arg || $fail($keyword);
                    break;
                case 'maxLength':
                    !is_string($value) || mb_strlen($value) <= $arg || $fail($keyword);
                    break;
                case 'minimum':
                    !$isNumber || $value >= $arg || $fail($keyword);
                    break;
                case 'maximum':
                    !$isNumber || $value <= $arg || $fail($keyword);
                    break;
                case 'multipleOf':
                    !$isNumber || (is_int($value) ? $value % $arg === 0 : fmod($value, $arg) === 0.0) || $fail($keyword);
                    break;
                case 'allOf':
                    foreach ($arg as $sub) {
                        $errors = [...$errors, ...$this->check($sub, $value, $at)];
                    }
                    break;
                case 'anyOf':
                    array_filter($arg, fn (mixed $sub): bool => $this->check($sub, $value, $at) === []) !== [] || $fail($keyword);
                    break;
                case 'not':
                    $this->check($arg, $value, $at) !== [] || $fail($keyword);
                    break;
                case 'if':
                    if (isset($schema->then) && $this->check($arg, $value, $at) === []) {
                        $errors = [...$errors, ...$this->check($schema->then, $value, $at)];
                    }
                    break;
                case 'then':
                    break;
                default:
                    if (!in_array($keyword, self::ANNOTATIONS, true)) {
                        throw new LogicException("JsonSchema does not know the keyword $keyword");
                    }
            }
        }

        return array_values(array_unique($errors, SORT_REGULAR));
    }

    /** @return array{0: self, 1: mixed} */
    private function resolve(string $ref): array
    {
        [$file, $pointer] = array_pad(explode('#', $ref, 2), 2, '');
        $schema = $file === '' ? $this : self::load(dirname($this->file) . '/' . $file);
        $node = $schema->root;
        foreach ($pointer === '' ? [] : explode('/', ltrim($pointer, '/')) as $part) {
            if (!$node instanceof stdClass || !property_exists($node, $part)) {
                throw new LogicException("$this->file: $ref leads nowhere");
            }
            $node = $node->{$part};
        }

        return [$schema, $node];
    }

    private static function matches(string $pattern, string $value): bool
    {
        // D: $ is the end of the text, as in ECMA-262, not before a last newline.
        $found = @preg_match('~' . str_replace('~', '\~', $pattern) . '~uD', $value);
        if ($found === false) {
            throw new LogicException("The pattern $pattern cannot be run: " . preg_last_error_msg());
        }

        return $found === 1;
    }

    private static function isType(string $type, mixed $value): bool
    {
        return match ($type) {
            'object' => $value instanceof stdClass,
            'array' => is_array($value),
            'string' => is_string($value),
            'boolean' => is_bool($value),
            'null' => $value === null,
            'integer' => is_int($value) || (is_float($value) && floor($value) === $value),
            'number' => is_int($value) || is_float($value),
        };
    }

    private static function equal(mixed $a, mixed $b): bool
    {
        $number = (is_int($a) || is_float($a)) && (is_int($b) || is_float($b));

        return $number ? $a == $b : json_encode($a, JSON_THROW_ON_ERROR) === json_encode($b, JSON_THROW_ON_ERROR);
    }
}
