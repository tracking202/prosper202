<?php

declare(strict_types=1);

namespace Api\V3\Support;

/**
 * The people among clicks that carry no visitor key (consent refused, no
 * cookie), estimated at the identified clicks' people per click.
 */
final class VisitorEstimate
{
    private function __construct()
    {
    }

    /**
     * At least one person when there is any such click, never more people
     * than clicks, and each click one person when no identified click gives
     * the ratio (an upper bound). It assumes the unidentified clicks repeat
     * as the identified ones do.
     */
    public static function people(int $unidentified, int $identifiedPeople, int $identifiedClicks): int
    {
        if ($unidentified <= 0) {
            return 0;
        }
        if ($identifiedClicks <= 0 || $identifiedPeople <= 0) {
            return $unidentified;
        }

        return max(1, min($unidentified, (int) round($unidentified * $identifiedPeople / $identifiedClicks)));
    }
}
