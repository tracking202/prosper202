<?php

declare(strict_types=1);

namespace Prosper202\Referral;

/** A key document, receipt or acknowledgement that is not one, naming the field. */
final class InvalidDocument extends \InvalidArgumentException
{
    public function __construct(public readonly string $field, string $problem)
    {
        parent::__construct($field . ' ' . $problem);
    }
}
