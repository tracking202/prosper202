<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * A figure the payload builder cannot put on its definition's grid or into
 * one of its bands, or a combination the contract calls impossible. Nothing
 * is sent: a value is never defaulted, clamped or dropped (CLAUDE.md #4, #11).
 * $field is the dotted path of the payload field, as the service would name it.
 */
final class ValueRefused extends \InvalidArgumentException
{
    public function __construct(public readonly string $field, public readonly string $why)
    {
        parent::__construct($field . ': ' . $why);
    }
}
