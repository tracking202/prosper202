<?php

declare(strict_types=1);

namespace Tests\Auth;

use Prosper202\User\TwoFactor\SecondStep;

/** AUTH where the user's second step is given, not read. */
final class AuthWithoutTwoFactor extends \AUTH
{
    public static SecondStep $step = SecondStep::None;

    public static function secondStep(int $userId): SecondStep
    {
        return self::$step;
    }
}
