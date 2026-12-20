<?php

declare(strict_types=1);

namespace Api\V3\Support;

/** Read-only and staged clients can request a lookup without automatic setup. */
final class LookupOptions
{
    /** @param array<string, mixed>|null $server */
    public static function skipInitialization(?array $server = null): bool
    {
        return (($server ?? $_SERVER)['HTTP_X_P202_SKIP_INITIALIZATION'] ?? '') === '1';
    }
}
