<?php

declare(strict_types=1);

namespace Prosper202\Conversion\PostbackAuth;

/** What was asked of a saved postback cannot be done as asked: the field it is about, and why. */
final class SavedPostbackProblem extends \DomainException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
