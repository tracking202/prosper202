<?php

declare(strict_types=1);

namespace Prosper202\Click;

/** The click cannot be deleted under the verified ownership or filter selection. */
final class ClickDeletionConflict extends \RuntimeException
{
    /** @param list<int> $clickIds */
    public function __construct(string $message, public readonly array $clickIds)
    {
        parent::__construct($message);
    }
}
