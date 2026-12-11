<?php

declare(strict_types=1);

namespace Prosper202\AgentGuard;

/**
 * An account's stored limits do not read: its policy or the keys they hold.
 * Every key's writes are refused while it stands; a person signed in starts
 * over from the starting limits on Account › AI agent limits.
 */
final class UnreadableGuardException extends \RuntimeException
{
}
