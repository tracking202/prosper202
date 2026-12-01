<?php

declare(strict_types=1);

namespace Prosper202\Attribution;

/**
 * A rollup build could not take its account's fence (AttributionRollup::
 * fence()) within a second: a redirect that rewrites a young click holds it
 * and has not committed. Nothing was summed; the next run tries again.
 */
final class RollupFenceBusy extends \RuntimeException
{
}
