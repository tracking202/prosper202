<?php

declare(strict_types=1);

namespace Prosper202\Install;

/** Thrown by RecordingCheck to roll its own rows back. */
final class RecordingUndone extends \RuntimeException
{
}
