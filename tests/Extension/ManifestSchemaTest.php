<?php

declare(strict_types=1);

namespace Tests\Extension;

use PHPUnit\Framework\TestCase;
use Prosper202\Extension\ExtensionProblem;
use Prosper202\Extension\Manifest;
use Prosper202\Extension\Version;

/**
 * schemas/extension-manifest.v1.schema.json and Manifest::parse() describe
 * one shape: the same fields at every level, and a manifest one refuses is
 * refused by the other, except for the rules JSON Schema cannot say.
 */
final class ManifestSchemaTest extends TestCase
{
    /** ManifestTest's refusals the schema's description leaves to the install. */
    private const array BEYOND_THE_SCHEMA = [
        'an area there is not', 'an event there is not', 'an event at a later version', 'an event twice',
        'an event beyond its permissions', 'events and nowhere to send them', 'a slot twice',
        'a title that reorders what is read', 'a secret with a default', 'a default that is not a choice',
    ];

    /** @var array<string, mixed>|null */
    private static ?array $schema = null;

    public function testTheSchemaTakesWhatTheParserTakes(): void
    {
        foreach (
            [
            ManifestFixture::json(),
            ManifestFixture::json(['ui' => null, 'events' => null, 'settings' => null, 'limits' => null, 'migrations' => null, 'permissions' => null]),
            (string) file_get_contents(self::root() . '/documentation/examples/conversion-counter/manifest.json'),
            ] as $manifest
        ) {
            Manifest::parse($manifest);
            self::assertSame([], self::problems($manifest));
        }
    }

    public function testTheSchemaRefusesWhatTheParserRefuses(): void
    {
        $beyond = [];
        foreach (ManifestTest::refused() as $case => [$changes]) {
            if (self::problems(ManifestFixture::json($changes)) === []) {
                $beyond[] = $case;
            }
        }
        $areas = array_values(array_filter($beyond, static fn (string $case): bool => str_starts_with($case, 'the area ')));
        self::assertSame(self::BEYOND_THE_SCHEMA, array_values(array_diff($beyond, $areas)));
    }

    public function testBothNameTheSameFieldsAtEveryLevel(): void
    {
        $manifest = json_decode(ManifestFixture::json(), false, 16, JSON_THROW_ON_ERROR);
        foreach (
            [
            'manifest' => [$manifest, self::schema()],
            'manifest.runtime' => [$manifest->runtime, self::schema()['properties']['runtime']],
            'manifest.requires' => [$manifest->requires, self::schema()['properties']['requires']],
            'manifest.ui.0' => [$manifest->ui[0], self::schema()['properties']['ui']['items']],
            'manifest.settings.0' => [$manifest->settings[0], self::schema()['properties']['settings']['items']],
            'manifest.limits' => [$manifest->limits, self::schema()['properties']['limits']],
            'manifest.migrations' => [$manifest->migrations, self::schema()['properties']['migrations']],
            'manifest.data' => [$manifest->data, self::schema()['properties']['data']],
            ] as $path => [$object, $schema]
        ) {
            $object->zzz = 1;
            try {
                Manifest::parse(json_encode($manifest, JSON_THROW_ON_ERROR));
                self::fail($path . ' took a field nobody knows');
            } catch (ExtensionProblem $e) {
                $known = explode(', ', explode('the fields are ', $e->fields[$path . '.zzz'])[1]);
                self::assertEqualsCanonicalizing($known, array_keys($schema['properties']), $path);
                self::assertFalse($schema['additionalProperties'], $path);
            }
            unset($object->zzz);
        }
    }

    /** Each length, count and number at its limit and one past it. */
    public function testBothStopAtTheSameLimits(): void
    {
        $slot = ['slot' => 'reporting.tabs', 'title' => 'T', 'path' => '/'];
        $setting = ['name' => 's', 'title' => 'T', 'kind' => 'string'];
        $runtime = ['type' => 'remote-service', 'base_url' => 'https://a.example.com', 'events_path' => '/e'];
        $cases = [
            'name' => [80, static fn (int $n): array => ['name' => str_repeat('é', $n)]],
            'publisher' => [80, static fn (int $n): array => ['publisher' => str_repeat('p', $n)]],
            'description' => [500, static fn (int $n): array => ['description' => str_repeat('d', $n)]],
            'id' => [80, static fn (int $n): array => ['id' => 'c.' . str_repeat('x', $n - 2)]],
            'path' => [200, static fn (int $n): array => ['runtime' => ['health_path' => '/' . str_repeat('h', $n - 1)] + $runtime]],
            'features' => [32, static fn (int $n): array => ['requires' => ['core_api' => 'v3', 'features' => array_fill(0, $n, 'learning')]]],
            'permissions' => [40, static fn (int $n): array => ['permissions' => array_fill(0, $n, 'conversions:read')]],
            'height' => [2000, static fn (int $n): array => ['ui' => [['height' => $n] + $slot]]],
            'slot title' => [60, static fn (int $n): array => ['ui' => [['title' => str_repeat('t', $n)] + $slot]]],
            'setting name' => [40, static fn (int $n): array => ['settings' => [['name' => str_repeat('n', $n)] + $setting]]],
            'settings' => [40, static fn (int $n): array => ['settings' => array_map(static fn (int $i): array => ['name' => 's' . $i] + $setting, range(1, $n))]],
            'choices' => [50, static fn (int $n): array => ['settings' => [['kind' => 'choice', 'choices' => array_fill(0, $n, 'c')] + $setting]]],
            'requests' => [600, static fn (int $n): array => ['limits' => ['requests_per_minute' => $n]]],
            'data description' => [500, static fn (int $n): array => ['data' => ['on_uninstall' => 'retain', 'description' => str_repeat('d', $n)]]],
        ];
        foreach ($cases as $name => [$limit, $at]) {
            foreach ([$limit => true, $limit + 1 => false] as $n => $taken) {
                $json = ManifestFixture::json($at($n));
                self::assertSame($taken, self::parses($json), $name . ' of ' . $n . ' in the parser');
                self::assertSame($taken, self::problems($json) === [], $name . ' of ' . $n . ' in the schema');
            }
        }
    }

    public function testBothReadTheSameVersions(): void
    {
        $pattern = self::schema()['properties']['version']['pattern'];
        foreach (['1.0.0', '0.0.1', '1.2.3-beta.1', '1.2.3-rc.10', '01.0.0', '1.0', '1.0.0-beta', '1.0.0+b', '1.0.0-dev.1', '1000000.0.0'] as $version) {
            self::assertSame(Version::isVersion($version), preg_match("\x01" . $pattern . "\x01D", $version) === 1, $version);
        }
    }

    private static function parses(string $manifest): bool
    {
        try {
            Manifest::parse($manifest);

            return true;
        } catch (ExtensionProblem) {
            return false;
        }
    }

    /** @return list<string> what the schema refuses in the manifest */
    private static function problems(string $manifest): array
    {
        return self::check(json_decode($manifest, false, 16, JSON_THROW_ON_ERROR), self::schema(), 'manifest');
    }

    /**
     * The keywords the schema uses, and no other: one this does not know fails
     * the test rather than passing unread.
     *
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    private static function check(mixed $value, array $schema, string $at): array
    {
        $found = [];
        $object = $value instanceof \stdClass ? get_object_vars($value) : [];
        foreach ($schema as $keyword => $rule) {
            $ok = match ($keyword) {
                '$schema', 'title', 'description', '$defs' => true,
                'const' => $value === $rule,
                'enum' => in_array($value, $rule, true),
                'type' => array_intersect((array) $rule, [self::typeOf($value)]) !== [],
                'pattern' => !is_string($value) || preg_match("\x01" . $rule . "\x01Du", $value) === 1,
                'minLength' => !is_string($value) || mb_strlen($value, 'UTF-8') >= $rule,
                'maxLength' => !is_string($value) || mb_strlen($value, 'UTF-8') <= $rule,
                'minimum' => !is_int($value) || $value >= $rule,
                'maximum' => !is_int($value) || $value <= $rule,
                'maxItems' => !is_array($value) || count($value) <= $rule,
                'required' => array_diff($rule, array_keys($object)) === [],
                'additionalProperties' => $rule === false && array_diff(array_keys($object), array_keys($schema['properties'])) === [],
                '$ref', 'items', 'properties' => null,
                default => self::fail('the schema uses ' . $keyword . ', which this test does not read'),
            };
            if ($ok === false) {
                $found[] = $at . ' ' . $keyword;
            }
            if ($keyword === '$ref') {
                array_push($found, ...self::check($value, self::schema()['$defs'][basename((string) $rule)], $at));
            } elseif ($keyword === 'items' && is_array($value)) {
                foreach ($value as $i => $item) {
                    array_push($found, ...self::check($item, $rule, $at . '.' . $i));
                }
            } elseif ($keyword === 'properties') {
                foreach (array_intersect_key($object, $rule) as $name => $part) {
                    array_push($found, ...self::check($part, $rule[$name], $at . '.' . $name));
                }
            }
        }

        return $found;
    }

    private static function typeOf(mixed $value): string
    {
        return match (true) {
            $value instanceof \stdClass => 'object',
            is_array($value) => 'array',
            is_string($value) => 'string',
            is_int($value) => 'integer',
            is_bool($value) => 'boolean',
            default => 'other',
        };
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        return self::$schema ??= json_decode(
            (string) file_get_contents(self::root() . '/schemas/extension-manifest.v1.schema.json'),
            true,
            32,
            JSON_THROW_ON_ERROR
        );
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
