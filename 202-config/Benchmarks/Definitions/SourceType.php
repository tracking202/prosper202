<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks\Definitions;

/** The kind of traffic most of the month's spend went to, shared by every definition. */
final class SourceType
{
    public const ALL = ['search', 'social', 'native', 'display', 'video', 'push', 'email', 'other'];

    private function __construct()
    {
    }
}
