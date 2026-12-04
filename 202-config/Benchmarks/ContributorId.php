<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * The id an account contributes under: 32 random hex characters, made the
 * first time the account switches a tool on and derived from nothing (not
 * the user id, not the email), so the service cannot tie it to anyone.
 */
final class ContributorId
{
    private function __construct()
    {
    }

    public static function make(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function isId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f]{32}$/D', $id) === 1;
    }
}
