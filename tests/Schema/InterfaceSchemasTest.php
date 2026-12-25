<?php

declare(strict_types=1);

namespace Tests\Schema;

use Api\V3\Auth;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\Api\V3\RouteInventory;
use Tests\Support\JsonSchema;

/**
 * The formats in schemas/current: every schema can be read, every example
 * passes, and every counter-example is refused for the one reason it names.
 * InterfaceSchemasMatchCodeTest holds them to the code.
 */
final class InterfaceSchemasTest extends TestCase
{
    private const DIR = __DIR__ . '/../../schemas/';

    /** Objects that take members they do not name, and why. */
    private const OPEN = [
        'current/platform-claims-query#' => 'the route also takes the report filters',
        'current/webhook-event#/properties/data' => 'described per event',
        'current/staged-change#/properties/payload' => 'the body of the route staged',
        'current/staged-change#/properties/preview' => 'the preview of the route staged',
    ];

    /** @return iterable<string, array{string}> */
    public static function schemas(): iterable
    {
        foreach (glob(self::DIR . 'current/*.schema.json') ?: [] as $file) {
            $name = 'current/' . basename($file, '.schema.json');
            yield $name => [$name];
        }
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function examples(): iterable
    {
        foreach (self::caseFiles() as $name => $cases) {
            foreach (get_object_vars($cases->examples) as $label => $value) {
                yield "$name: $label" => [$name, $value];
            }
        }
    }

    /** @return iterable<string, array{string, mixed, string, string}> */
    public static function refused(): iterable
    {
        foreach (self::caseFiles() as $name => $cases) {
            foreach ($cases->refused as $case) {
                yield "$name: $case->name" => [$name, self::changed($cases, $case), $case->at, $case->keyword];
            }
        }
    }

    /** @return array<string, stdClass> */
    public static function caseFiles(): array
    {
        $files = [];
        foreach (self::schemas() as [$name]) {
            $files[$name] = JsonSchema::decodeFile(self::DIR . $name . '.cases.json');
        }

        return $files;
    }

    public static function schema(string $name): JsonSchema
    {
        return JsonSchema::load(self::DIR . $name . '.schema.json');
    }

    /** The example a counter-example starts from, with its one change made. */
    public static function changed(stdClass $cases, stdClass $case): mixed
    {
        $value = unserialize(serialize($cases->examples->{$case->from}));
        $changes = 0;
        foreach (get_object_vars($case->set ?? new stdClass()) as $pointer => $new) {
            $value = self::put($value, (string) $pointer, $new);
            $changes++;
        }
        foreach ($case->remove ?? [] as $pointer) {
            [$parent, $last] = self::parent($value, $pointer);
            self::assertTrue(property_exists($parent, $last), "$pointer is not there to remove");
            unset($parent->{$last});
            $changes++;
        }
        self::assertSame(1, $changes, "$case->name makes one change, so one rule refuses it");

        return $value;
    }

    /** $root with $new at the pointer. */
    public static function put(mixed $root, string $pointer, mixed $new): mixed
    {
        if ($pointer === '') {
            return $new;
        }
        [$parent, $last] = self::parent($root, $pointer);
        $parent->{$last} = $new;

        return $root;
    }

    /** @return array{0: stdClass, 1: string} the object that holds the pointer's last member */
    private static function parent(mixed $root, string $pointer): array
    {
        $parts = explode('/', substr($pointer, 1));
        $last = (string) array_pop($parts);
        foreach ($parts as $part) {
            $root = is_array($root) ? $root[(int) $part] : $root->{$part};
        }
        self::assertInstanceOf(stdClass::class, $root, "$pointer is a member of an object");

        return [$root, $last];
    }

    /** @dataProvider schemas */
    public function testEverySchemaCanBeRead(string $name): void
    {
        self::schema($name)->assertReadable();
        $root = JsonSchema::decodeFile(self::DIR . $name . '.schema.json');
        self::assertSame([], self::openObjects($root, $name . '#'), 'an object refuses members it does not name, or OPEN says why not');
    }

    public function testEveryExceptionIsUsed(): void
    {
        foreach (array_keys(self::OPEN) as $where) {
            [$name, $pointer] = explode('#', $where);
            $node = JsonSchema::decodeFile(self::DIR . $name . '.schema.json');
            foreach ($pointer === '' ? [] : explode('/', substr($pointer, 1)) as $part) {
                $node = is_array($node) ? $node[(int) $part] : $node->{$part};
            }
            self::assertTrue(in_array('object', (array) $node->type, true) && !isset($node->additionalProperties), $where);
        }
    }

    /** @return list<string> */
    private static function openObjects(mixed $node, string $at): array
    {
        $open = [];
        if ($node instanceof stdClass && isset($node->type) && (is_string($node->type) || is_array($node->type))
            && in_array('object', (array) $node->type, true) && ($node->additionalProperties ?? null) !== false
            && !isset(self::OPEN[$at])) {
            $open[] = $at;
        }
        foreach (is_array($node) ? $node : ($node instanceof stdClass ? get_object_vars($node) : []) as $key => $child) {
            $open = [...$open, ...self::openObjects($child, "$at/$key")];
        }

        return $open;
    }

    /**
     * @dataProvider examples
     */
    public function testEveryExamplePasses(string $name, mixed $value): void
    {
        self::assertSame([], self::schema($name)->errors($value));
    }

    /**
     * @dataProvider refused
     */
    public function testEveryCounterExampleIsRefusedForItsReason(string $name, mixed $value, string $at, string $keyword): void
    {
        self::assertSame([['at' => $at, 'keyword' => $keyword]], self::schema($name)->errors($value));
    }

    public function testEverySchemaHasBothKindsOfCase(): void
    {
        $named = static fn (string $kind): array => array_map(
            static fn (string $file): string => basename($file, ".$kind.json"),
            glob(self::DIR . "current/*.$kind.json") ?: []
        );
        self::assertCount(9, $named('schema'));
        self::assertSame($named('schema'), $named('cases'), 'each schema has its case file, and no case file is left over');
        foreach (self::caseFiles() as $name => $cases) {
            self::assertNotSame([], get_object_vars($cases->examples), $name);
            self::assertGreaterThanOrEqual(2, count($cases->refused), $name);
            $names = array_column($cases->refused, 'name');
            self::assertSame($names, array_values(array_unique($names)), $name);
            foreach ($cases->refused as $case) {
                self::assertNotSame('', $case->because, "$name: $case->name says why");
            }
        }
    }

    /** The checker itself: what it is asked and how it answers. */
    public function testTheCheckerRefusesWhatItCannotCheck(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'p202-schema-');
        self::assertIsString($file);
        try {
            foreach (['{"$schema":"' . JsonSchema::DIALECT . '","unevaluatedProperties":false}' => 'does not know the keyword',
                '{"$schema":"' . JsonSchema::DIALECT . '","pattern":"("}' => 'cannot be run',
                '{"$schema":"' . JsonSchema::DIALECT . '","$ref":"#/$defs/none"}' => 'leads nowhere',
                '{"type":"object"}' => 'does not name the 2020-12 dialect'] as $text => $why) {
                unlink($file);
                $file .= 'x';
                file_put_contents($file, $text);
                try {
                    JsonSchema::load($file)->assertReadable();
                    self::fail("read: $text");
                } catch (\LogicException $e) {
                    self::assertStringContainsString($why, $e->getMessage());
                }
            }
        } finally {
            unlink($file);
        }
    }

    public function testTheRoutesAreServedAndDocumented(): void
    {
        $served = RouteInventory::served();
        $documented = RouteInventory::documented();
        $routes = JsonSchema::decodeFile(self::DIR . 'current/routes.json')->routes;
        self::assertNotSame([], $routes);
        foreach ($routes as $route) {
            $operation = (string) preg_replace('/\{[^}]*\}/', '{}', $route->route);
            self::assertContains($operation, $served, $route->route);
            self::assertContains($operation, $documented, "$route->route in docs/openapi.yaml");
            self::assertContains($route->scope_area, Auth::KNOWN_SCOPE_AREAS, $route->route);
            $formats = array_diff_key(get_object_vars($route), ['route' => 0, 'scope_area' => 0]);
            self::assertNotSame([], $formats, $route->route);
            foreach ($formats as $format) {
                self::assertFileExists(self::DIR . "current/$format.schema.json");
            }
        }
    }

    public function testTheDocumentNamesEverySchema(): void
    {
        $text = (string) file_get_contents(self::DIR . 'README.md');
        foreach (self::schemas() as [$name]) {
            self::assertStringContainsString("]($name.schema.json)", $text);
        }
        preg_match_all('/\]\(([^)#]+)\)/', $text, $links);
        foreach ($links[1] as $link) {
            self::assertFileExists(self::DIR . $link);
        }
    }

    /** Extensions are checked against theirs by the installer; the others are for whoever reads the repository. */
    public function testTheReleaseCarriesOnlyTheExtensionManifests(): void
    {
        $manifest = require dirname(__DIR__, 2) . '/build/release-manifest.php';
        self::assertContains('schemas', $manifest['ship']);
        self::assertNotContains('schemas', $manifest['exclude']);
        self::assertSame(['extension-manifest.v1.schema.json'], $manifest['keep_only']['schemas']);
    }
}
