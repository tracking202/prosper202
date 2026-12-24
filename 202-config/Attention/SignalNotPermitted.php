<?php

declare(strict_types=1);

namespace Prosper202\Attention;

/** The caller may not see the signal an id names. */
final class SignalNotPermitted extends \RuntimeException
{
    public function __construct(public readonly string $needs)
    {
        parent::__construct('This item needs ' . $needs . '.');
    }
}
