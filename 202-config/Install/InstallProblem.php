<?php

declare(strict_types=1);

namespace Prosper202\Install;

/** Why a step of the install stopped: what happened, and what to do next. Never carries a password. */
final class InstallProblem extends \RuntimeException
{
    public function __construct(
        public readonly string $step,
        string $message,
        public readonly string $hint = '',
        public readonly int $errno = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $errno, $previous);
    }
}
