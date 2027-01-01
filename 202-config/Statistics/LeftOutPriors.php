<?php

declare(strict_types=1);

namespace Prosper202\Statistics;

/**
 * For each row of a set, a RatePrior fitted without that row, so no row's own
 * figures vouch for it.
 *
 * Up to ALONE rows, each is left out on its own. More are split into FOLDS by
 * their key and left out a fold at a time, which takes FOLDS fits however
 * many rows there are. Few rows are never split: with two of six in one fold,
 * both lose each other, and the same figures gave 97% or 87% odds by which
 * rows a key happened to put together.
 */
final class LeftOutPriors
{
    public const int ALONE = 20;
    public const int FOLDS = 5;

    /** @param array<int|string, RatePrior> $priors by row key ($alone) or by fold */
    private function __construct(
        private readonly array $priors,
        private readonly bool $alone,
        /** Fitted to every row. */
        public readonly RatePrior $whole,
    ) {
    }

    /**
     * @param array<string, list<array{0: float, 1: float}>> $rows the [conversions, exposure] pairs of each row key
     * @param float $centreRate as RatePrior::fit() takes it
     */
    public static function fit(array $rows, float $centreRate): self
    {
        $alone = count($rows) <= self::ALONE;
        $groups = $alone ? $rows : array_fill(0, self::FOLDS, []);
        if (!$alone) {
            foreach ($rows as $key => $pairs) {
                array_push($groups[self::fold((string) $key)], ...$pairs);
            }
        }
        $priors = [];
        foreach ($groups as $k => $judged) {
            $others = [];
            foreach ($groups as $j => $pairs) {
                if ($j !== $k) {
                    array_push($others, ...$pairs);
                }
            }
            $priors[$k] = RatePrior::fit($others, $centreRate, $judged);
        }

        return new self($priors, $alone, RatePrior::fit(array_merge(...array_values($groups)), $centreRate));
    }

    /** The prior fitted without the row; a row the fit did not read is in no prior, so it takes the whole one. */
    public function for(string $key): RatePrior
    {
        return $this->priors[$this->alone ? $key : self::fold($key)] ?? $this->whole;
    }

    private static function fold(string $key): int
    {
        return crc32($key) % self::FOLDS;
    }
}
