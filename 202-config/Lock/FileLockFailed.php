<?php

declare(strict_types=1);

namespace Prosper202\Lock;

/**
 * A FileLock that could not be taken for a reason other than another holder
 * having it. $step says which: the file could not be made, could not be
 * opened, or could not be locked; the caller words what to change.
 */
final class FileLockFailed extends \RuntimeException
{
    public const MAKE = 'make';

    public const OPEN = 'open';

    public const LOCK = 'lock';

    /** @param self::MAKE|self::OPEN|self::LOCK $step */
    public function __construct(public readonly string $step, public readonly string $path)
    {
        parent::__construct(match ($step) {
            self::MAKE => 'could not make the lock file ' . $path,
            self::OPEN => 'could not open the lock file ' . $path,
            self::LOCK => 'could not lock ' . $path . ': the filesystem it is on may not support locks (flock)',
        });
    }
}
