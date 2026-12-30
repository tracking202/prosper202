<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning\Prior;

/**
 * The priors in order of how specific they are, most general first:
 * default, then a shared pool (NoSharedPool, empty), and the account's own
 * data is added to whichever answered last by the fit's likelihood. Each
 * model's prior is the last source's that has one, and the answer says
 * which (`source`).
 */
final class PriorChain
{
    /** @var list<PriorSource> */
    private array $sources;

    public function __construct(PriorSource ...$sources)
    {
        if ($sources === []) {
            throw new \InvalidArgumentException('A prior chain needs a source');
        }
        $this->sources = array_values($sources);
    }

    public static function standard(): self
    {
        return new self(new DefaultPrior(), new NoSharedPool());
    }

    /** @return array{mean: list<float>, sd: list<float>, source: string} */
    public function churnCurve(): array
    {
        return $this->resolve(static fn (PriorSource $s): ?array => $s->churnCurve());
    }

    /** @return array{mean: list<float>, sd: list<float>, source: string} */
    public function repeatPurchases(): array
    {
        return $this->resolve(static fn (PriorSource $s): ?array => $s->repeatPurchases());
    }

    /** @return array{mean: list<float>, sd: list<float>, source: string} */
    public function spend(): array
    {
        return $this->resolve(static fn (PriorSource $s): ?array => $s->spend());
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(static fn (PriorSource $s): string => $s->name(), $this->sources);
    }

    /**
     * @param callable(PriorSource): ?array{mean: list<float>, sd: list<float>} $ask
     * @return array{mean: list<float>, sd: list<float>, source: string}
     */
    private function resolve(callable $ask): array
    {
        $found = null;
        foreach ($this->sources as $source) {
            $prior = $ask($source);
            if ($prior !== null) {
                if (count($prior['mean']) !== count($prior['sd'])) {
                    throw new \UnexpectedValueException($source->name() . ' gave a prior whose mean and sd differ in length');
                }
                $found = $prior + ['source' => $source->name()];
            }
        }
        if ($found === null) {
            throw new \UnexpectedValueException('No prior source answered');
        }

        return $found;
    }
}
