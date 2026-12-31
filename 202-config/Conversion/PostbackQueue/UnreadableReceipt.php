<?php

declare(strict_types=1);

namespace Prosper202\Conversion\PostbackQueue;

/** A kept receipt that no retry can read. */
final class UnreadableReceipt extends \RuntimeException
{
}
