<?php

declare(strict_types=1);

namespace Prosper202\HostSurvey;

/** A hosting survey value that is not one of its list, or not what this server shows. */
final class ValueRefused extends \InvalidArgumentException
{
    public function __construct(public readonly string $field, public readonly string $why)
    {
        parent::__construct("$field $why");
    }
}
