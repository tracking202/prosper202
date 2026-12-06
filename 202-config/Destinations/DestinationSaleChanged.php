<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

/** Stops delivery so the queue can rebuild an event from the current sale. */
final class DestinationSaleChanged extends \RuntimeException
{
}
