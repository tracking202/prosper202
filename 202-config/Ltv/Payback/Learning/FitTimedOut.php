<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/** A fit that ran out of its time budget (FitDeadline) before it finished. */
final class FitTimedOut extends \RuntimeException
{
    public function __construct(public readonly FitDeadline $deadline)
    {
        parent::__construct(sprintf('The payback fit took longer than its %d-second budget.', $deadline->budget));
    }
}
