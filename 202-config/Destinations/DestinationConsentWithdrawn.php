<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

/** Stops delivery when consent was withdrawn before the outbound handoff. */
final class DestinationConsentWithdrawn extends \RuntimeException
{
}
