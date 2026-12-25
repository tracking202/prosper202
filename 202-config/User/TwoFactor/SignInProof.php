<?php

declare(strict_types=1);

namespace Prosper202\User\TwoFactor;

/** What the person asking to be signed in has shown. AUTH::begin_user_session() begins no session it does not cover. */
enum SignInProof
{
    case Password;
    case PasswordAndCode;
    /** A remember-me key, made after a sign-in that covered the step; what adds a step later revokes the keys. */
    case RememberedBrowser;

    public function covers(SecondStep $step): bool
    {
        return match ($step) {
            SecondStep::None => true,
            SecondStep::Code => $this !== self::Password,
            SecondStep::SetUp => false,
        };
    }
}
