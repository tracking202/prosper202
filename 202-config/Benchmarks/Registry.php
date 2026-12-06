<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

use Prosper202\Benchmarks\Definitions\FatigueWear;
use Prosper202\Benchmarks\Definitions\PaybackLifetime;
use Prosper202\Benchmarks\Sources\PaybackLifetimeSource;
use Prosper202\Database\Connection;

/**
 * The tools that can contribute to the shared benchmarks, each a definition
 * with the source of its figures. A tool plugs in by adding its definition
 * to definitions() and its source to forDatabase(), which every entry point
 * that sends, previews, deletes or reads builds its registry with; until it
 * does, forDatabase() leaves it out and default() gives it
 * NullContributionSource, which never has anything to send. wire() puts a fixture's source in place of a tool's own.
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

    /**
     * The registered definitions with the sources that read this install's
     * database: what the daily send, the sharing page's preview, its deletes
     * and the tools' benchmark reads use. Only tools with a source are
     * offered: a switch for a tool that can never send would read as a promise.
     * fatigue.wear has none, since the fatigue model has no prior its figure
     * could fill. One wired (wire()) is used before the tool's own.
     */
    public static function forDatabase(\mysqli $db): self
    {
        $conn = new Connection($db);
        $sources = [
            PaybackLifetime::TOOL => new PaybackLifetimeSource($conn),
        ];
        $entries = [];
        foreach (self::definitions() as $definition) {
            $tool = $definition->tool();
            $source = self::$wired[$tool] ?? $sources[$tool] ?? null;
            if ($source !== null) {
                $entries[] = [$definition, $source];
            }
        }

        return new self($entries);
    }

    /** The registered definitions with their wired sources, NullContributionSource for the rest (no database). */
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
