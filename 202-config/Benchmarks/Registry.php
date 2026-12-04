<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

use Prosper202\Benchmarks\Definitions\FatigueWear;
use Prosper202\Benchmarks\Definitions\PaybackLifetime;

/**
 * The tools that can contribute to the shared benchmarks, each a definition
 * with the source of its figures. A tool plugs in by adding its definition
 * to definitions() and wiring its source (wire(), from the tool's own
 * bootstrap); until it does, its source is NullContributionSource and there
 * is never anything to send for it.
 */
final class Registry
{
    /** @var array<string, ContributionSource> tool => source wired by the tool */
    private static array $wired = [];

    /** @var array<string, array{0: Definition, 1: ContributionSource}> */
    private array $entries = [];

    /** @param list<array{0: Definition, 1: ContributionSource}> $entries */
    public function __construct(array $entries)
    {
        foreach ($entries as [$definition, $source]) {
            $tool = $definition->tool();
            if (isset($this->entries[$tool])) {
                throw new \LogicException('Two definitions for ' . $tool);
            }
            if (preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/D', $tool) !== 1 || strlen($tool) > 64) {
                throw new \LogicException('A tool name is two lower-case words joined by a dot: ' . $tool);
            }
            $this->entries[$tool] = [$definition, $source];
        }
    }

    /** @return list<Definition> every registered definition */
    public static function definitions(): array
    {
        return [new FatigueWear(), new PaybackLifetime()];
    }

    /** The registered definitions with their wired sources. */
    public static function default(): self
    {
        $entries = [];
        foreach (self::definitions() as $definition) {
            $entries[] = [$definition, self::$wired[$definition->tool()] ?? new NullContributionSource()];
        }

        return new self($entries);
    }

    /** A tool's bootstrap (or the end-to-end fixture) names where its figures come from. */
    public static function wire(string $tool, ContributionSource $source): void
    {
        self::$wired[$tool] = $source;
    }

    /** @return list<string> */
    public function tools(): array
    {
        return array_keys($this->entries);
    }

    public function has(mixed $tool): bool
    {
        return is_string($tool) && isset($this->entries[$tool]);
    }

    public function definition(string $tool): Definition
    {
        if (!isset($this->entries[$tool])) {
            throw new \InvalidArgumentException('Not a shared benchmark tool: ' . $tool);
        }

        return $this->entries[$tool][0];
    }

    public function source(string $tool): ContributionSource
    {
        if (!isset($this->entries[$tool])) {
            throw new \InvalidArgumentException('Not a shared benchmark tool: ' . $tool);
        }

        return $this->entries[$tool][1];
    }
}
