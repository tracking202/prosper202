<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning\Prior;

/**
 * The prior every account starts from: wide enough that a few dozen
 * lifetimes outweigh it, centred where subscription and repeat-purchase
 * books commonly sit.
 *
 *  - Churn: α = 1, β = 15 (a new subscriber leaves at about 6% a month,
 *    falling with tenure), a standard deviation of 1.5 on each log, so
 *    mean churn from under 1% to over 30% a month is within two of it.
 *  - Repeat purchases (months): r = 0.5, α = 3, a = 1, b = 3; 1.5 on each log.
 *  - Spend: p = 3, q = 4, γ = 1 on spend in units of the account's mean
 *    purchase (the fitter scales spend by that mean); 1.5 on each log.
 */
final class DefaultPrior implements PriorSource
{
    public function name(): string
    {
        return 'default';
    }

    public function churnCurve(): array
    {
        return ['mean' => [0.0, log(15.0)], 'sd' => [1.5, 1.5]];
    }

    public function repeatPurchases(): array
    {
        return ['mean' => [log(0.5), log(3.0), 0.0, log(3.0)], 'sd' => [1.5, 1.5, 1.5, 1.5]];
    }

    public function spend(): array
    {
        return ['mean' => [log(3.0), log(3.0), 0.0], 'sd' => [1.5, 1.5, 1.5]];
    }
}
