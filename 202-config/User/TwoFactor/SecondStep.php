<?php

declare(strict_types=1);

namespace Prosper202\User\TwoFactor;

/** What a user's sign-in needs after the password. */
enum SecondStep
{
    case None;
    case Code;
    /** The install requires two-factor and this user has not set it up. */
    case SetUp;
}
