<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * What one tool contributes to the shared benchmarks, and how. A tool plugs
 * in by shipping one of these and a ContributionSource, and registering both
 * (Registry). Nothing here reads the database: the source gives the exact
 * figures of the trailing 12 months, and PayloadBuilder turns them into the
 * values the contract allows through groupFields() and fields().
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

    /**
     * The definition's own group fields, sent in contribution.group after the
     * business type and region the person picked.
     *
     * @return list<Field>
     */
    public function groupFields(): array;

    /** @return list<Field> the values, in the order they are sent */
    public function fields(): array;

    /**
     * Source figures that decide whether there is anything to send and are
     * never sent themselves, such as the number of ads with spend.
     *
     * @return list<string>
     */
    public function gates(): array;

    /** Whether the window's figures are enough to contribute (its gates). */
    public function meetsMinimum(array $figures): bool;

    /** Why there is nothing to send when they are not, such as "needs at least 5 ads with spend in the last 12 months". */
    public function minimumSentence(): string;

    /**
     * The combinations of bucketed values the contract calls impossible.
     *
     * @param array<string, mixed> $values the bucketed values, by field name
     * @throws ValueRefused naming the field
     */
    public function refuseImpossible(array $values): void;
}
