<?php

declare(strict_types=1);

namespace Api\V3\Exception;

use Api\V3\ErrorCode;
use Api\V3\HttpException;
use Prosper202\Lifecycle\UnknownState;

class ConflictException extends HttpException
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(string $message = 'Conflict', private readonly array $details = [], ?\Throwable $previous = null)
    {
        parent::__construct($message, 409, $previous);
    }

    /** @return array<string, mixed> */
    public function getDetails(): array
    {
        return $this->details;
    }

    /**
     * A record whose stored state no case of its lifecycle names: nothing was
     * changed, and the answer names the value (`details.stored_status`).
     */
    public static function unknownState(UnknownState $e, string $remedy): self
    {
        return (new self(
            $e->getMessage() . ' Nothing was changed. ' . $remedy,
            ['stored_status' => $e->stored],
            $e
        ))->coded(ErrorCode::UNKNOWN_STATE);
    }
}
