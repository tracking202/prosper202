<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

/**
 * Where an account's learned prior starts from before its own history
 * moves it: FatigueModel's fixed prior (FatigueDefaultPrior), or a prior
 * pooled over other accounts, should one ever be supplied. Nothing here
 * reads or sends anything beyond this install.
 */
interface FatiguePriorSource
{
    /**
     * @return array{tau: float, phi: float, phiWeight: float, weekday: list<float>}
     *   as FatigueModel::prior() answers
     */
    public function prior(): array;

    /** The name the learned answer records as its starting point. */
    public function name(): string;
}
