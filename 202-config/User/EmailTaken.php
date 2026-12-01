<?php

declare(strict_types=1);

namespace Prosper202\User;

/** Another account holds the email, as 202_users.user_email compares it (EmailClaim). */
final class EmailTaken extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Another account has this email');
    }
}
