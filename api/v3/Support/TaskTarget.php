<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Prosper202\Database\InstallId;

/**
 * A public, purpose-specific fingerprint. This is an equality precondition,
 * never a credential. Keys for the same account can be used across surfaces.
 */
final class TaskTarget
{
    private function __construct()
    {
    }

    public static function forAccount(\mysqli $db, int $userId): string
    {
        return hash_hmac('sha256', 'p202.task-target.v1/' . $userId, InstallId::of($db));
    }

    /** @param array<string, string> $headers Normalized request headers */
    public static function accepts(\mysqli $db, int $userId, array $headers): bool
    {
        $key = 'x-p202-task-target';

        return !array_key_exists($key, $headers)
            || hash_equals(self::forAccount($db, $userId), $headers[$key]);
    }
}
