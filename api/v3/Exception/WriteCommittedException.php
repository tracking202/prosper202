<?php

declare(strict_types=1);

namespace Api\V3\Exception;

use Api\V3\ErrorCode;
use Api\V3\HttpException;

/**
 * The operation's write reached the database, and something after it failed.
 *
 * Every retry mechanism in the v3 API has to answer one question when a
 * handler throws: did the write happen? An exception on its own cannot say —
 * validation rejecting a payload and a response failing to render after a
 * committed INSERT both arrive as a Throwable — and guessing wrong duplicates
 * the record. Idempotency reservations and staged-change applies both hand
 * the caller a retry on failure, which is right only when nothing was
 * written.
 *
 * So the code that knows says so. A handler wraps the steps that run *after*
 * its write lands, and rethrows as this: the write stands, only the steps
 * after it failed. The seams that offer retries refuse to when they see it —
 * an idempotency claim stays spent, a staged change is closed as interrupted
 * rather than returned to `staged`.
 *
 * Carries the original failure as `previous`; the message names the entity so
 * an operator can find the orphaned record.
 *
 * $message replaces that sentence where the code that knows can say more: a
 * batch that stopped part-way (the Update endpoints: a subid list, a revenue
 * report) names how much of it stands, and whether sending it again is safe
 * — for those it is, and the default "a retry will create a second one"
 * would tell the caller the opposite of the truth. The message reaches the
 * client verbatim, so it must not carry the cause's text.
 */
final class WriteCommittedException extends HttpException
{
    /** @param array<string, mixed> $details Safe recovery information for the client. */
    public function __construct(
        string $entity,
        ?\Throwable $previous = null,
        ?string $message = null,
        private readonly array $details = [],
    ) {
        parent::__construct(
            $message ?? sprintf(
                'The write to %s completed, but the request could not be finished afterwards. The '
                . 'record exists — look it up rather than retrying, or a retry will create a second one.',
                $entity
            ),
            500,
            $previous
        );
    }

    /** @return array<string, mixed> */
    public function getDetails(): array
    {
        return $this->details;
    }

    protected function defaultErrorCode(): string
    {
        return ErrorCode::WRITE_COMMITTED;
    }
}
