<?php

declare(strict_types=1);

namespace Prosper202\Backup;

/** A backup or a restore that did not happen. The message is shown to the operator and holds no secret. */
final class BackupFailed extends \RuntimeException
{
}
