<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks\Definitions;

/** The kind of traffic an account's largest share came from, a group field of every definition. */
final class SourceType
{
    public const ALL = ['search', 'social', 'native', 'display', 'video', 'other'];

    private function __construct()
    {
    }
}
