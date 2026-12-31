<?php

namespace Prosper202\Whmcs;

/** Not done, and asking again the same way will not do it. The message is for staff. */
final class Refused extends \RuntimeException
{
    /** @var string The API's error code, or '' when it was not asked */
    public $reason;

    public function __construct(string $message, string $reason = '')
    {
        parent::__construct($message);
        $this->reason = $reason;
    }
}
