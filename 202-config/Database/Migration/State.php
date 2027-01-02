<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

/** Where a database stands before an upgrade. Whether an operator changed it is asked apart (Plan::$customizations). */
enum State: string
{
    /** Nothing to do. */
    case Current = 'current';
    /** An older version, whole. */
    case Behind = 'behind';
    /** An upgrade was begun here and not finished, or an early build of this version made it. */
    case Partial = 'partial';
    /** A later version made it: nothing of this one may run. */
    case Newer = 'newer';
    /** It does not say what it is: nothing may run. */
    case Unreadable = 'unreadable';

    public function mayRun(): bool
    {
        return $this === self::Behind || $this === self::Partial;
    }
}
