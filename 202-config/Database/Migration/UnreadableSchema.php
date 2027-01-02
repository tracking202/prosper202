<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

/** The database did not say what it holds: nothing may be planned, and it is never read as empty. */
final class UnreadableSchema extends \RuntimeException
{
}
