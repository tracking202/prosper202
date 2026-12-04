<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * What one tool contributes to the shared benchmarks, and how. A tool plugs
 * in by shipping one of these and a ContributionSource, and registering both
 * (Registry). Nothing here reads the database: the source gives the exact
 * figures, and PayloadBuilder turns them into the values the contract allows
 * through fields().
 */
interface Definition
{
    /** The tool's name on the wire, such as fatigue.wear. */
    public function tool(): string;

    public function version(): int;

    /** Its name on the page, such as Ad fatigue. */
    public function title(): string;

    /** What it sends and what it gets back, in plain words. */
    public function explanation(): string;

    /** @return list<Field> in the order they are sent */
    public function fields(): array;

    /** Whether the month's figures are enough to contribute. */
    public function meetsMinimum(array $figures): bool;

    /** Why there is nothing to send when they are not, such as "needs at least 5 ads with spend last month". */
    public function minimumSentence(): string;

    /**
     * The combinations of bucketed values the contract calls impossible.
     *
     * @param array<string, mixed> $values the bucketed values, by field name
     * @throws ValueRefused naming the field
     */
    public function refuseImpossible(array $values): void;
}
