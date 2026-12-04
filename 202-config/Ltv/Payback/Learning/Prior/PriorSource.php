<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning\Prior;

/**
 * Where a lifetime model's prior comes from before the account's own data
 * is added to it: a normal belief about each model's log parameters
 * (`mean` and `sd`), or null when this source has none for that model.
 * PriorChain asks its sources in order and takes the last that answers.
 */
interface PriorSource
{
    /** A short name for the API (`default`, ...). */
    public function name(): string;

    /** On (ln α, ln β) of the shifted-beta-geometric churn curve. @return ?array{mean: list<float>, sd: list<float>} */
    public function churnCurve(): ?array;

    /** On (ln r, ln α, ln a, ln b) of the BG/NBD repeat-purchase model. @return ?array{mean: list<float>, sd: list<float>} */
    public function repeatPurchases(): ?array;

    /** On (ln p, ln (q - 1), ln γ) of the Gamma-Gamma spend model, γ relative to mean spend. @return ?array{mean: list<float>, sd: list<float>} */
    public function spend(): ?array;
}
