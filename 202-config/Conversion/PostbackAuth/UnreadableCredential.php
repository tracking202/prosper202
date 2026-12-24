<?php

declare(strict_types=1);

namespace Prosper202\Conversion\PostbackAuth;

/** A postback credential that is stored and does not open: its key is missing, or the value was altered. */
final class UnreadableCredential extends \RuntimeException
{
    public function __construct(public readonly PostbackCredential $credential)
    {
        parent::__construct('The stored postback ' . $credential->value . ' cannot be read');
    }
}
