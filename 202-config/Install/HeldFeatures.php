<?php

declare(strict_types=1);

namespace Prosper202\Install;

/**
 * Features that are built here and wait for a service that is not live, so
 * no page, menu, command or cron job offers them. P202_OPEN_FEATURES, a
 * comma-separated list of the names below, opens them on one server, to
 * test them against that service.
 */
final class HeldFeatures
{
    /** Account › Shared Benchmarks: the benchmarks service (BENCHMARKS_API_URL). */
    public const SHARED_BENCHMARKS = 'shared-benchmarks';

    /** /ltv/offer-tests: a Maxx page that signs its assignments. */
    public const OFFER_TESTS = 'offer-tests';

    private const HELD = [self::SHARED_BENCHMARKS, self::OFFER_TESTS];

    public static function isOpen(string $feature): bool
    {
        if (!in_array($feature, self::HELD, true)) {
            throw new \InvalidArgumentException('No held feature is named ' . $feature);
        }
        $opened = getenv('P202_OPEN_FEATURES');

        return $opened !== false && in_array($feature, array_map(trim(...), explode(',', $opened)), true);
    }
}
