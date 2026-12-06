<?php

declare(strict_types=1);

namespace Prosper202\Report\Waste;

/** A waste report cannot be judged as asked: the parameter that would change that, and why. */
final class WasteModelException extends \RuntimeException
{
    public function __construct(public readonly string $field, public readonly string $reason)
    {
        parent::__construct("$field $reason");
    }
}
