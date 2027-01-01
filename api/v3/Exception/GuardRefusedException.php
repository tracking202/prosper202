<?php

declare(strict_types=1);

namespace Api\V3\Exception;

use Api\V3\HttpException;

/**
 * A write the account's spend guard did not let a guarded key make: it
 * waits for a person (`guard_ask`), the policy refuses it (`guard_denied`),
 * or the guard is in its dry run (`guard_dry_run`). Also an AI agent's
 * removal, which waits for a person whatever the guard says
 * (`person_approval_required`, AgentRemovals). Nothing was written.
 */
final class GuardRefusedException extends HttpException
{
    /**
     * @param array<string, mixed> $details decision, tool, kind, mode, reasons and the log entry's id; for a removal, source and stageable
     */
    public function __construct(string $message, string $errorCode, private readonly array $details)
    {
        parent::__construct($message, 403);
        $this->coded($errorCode);
    }

    /** @return array<string, mixed> */
    public function getDetails(): array
    {
        return $this->details;
    }
}
