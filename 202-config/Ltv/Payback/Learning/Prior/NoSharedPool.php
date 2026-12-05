<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning\Prior;

/**
 * The slot between the default prior and the account's own data where an
 * opt-in benchmark pooled across installs would go. There is none: this
 * answers nothing, so the default stands, and nothing is read from or sent
 * to anywhere outside the install.
 */
final class NoSharedPool implements PriorSource
{
    public function name(): string
    {
        return 'shared_pool';
    }

    public function churnCurve(): ?array
    {
        return null;
    }

    public function repeatPurchases(): ?array
    {
        return null;
    }

    public function spend(): ?array
    {
        return null;
    }
}
