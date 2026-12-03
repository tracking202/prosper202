<?php

declare(strict_types=1);

namespace Prosper202\Report\ReviewPlan;

/** An answer a review plan cannot be built from, named by its field. */
final class PlanInputException extends \InvalidArgumentException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
