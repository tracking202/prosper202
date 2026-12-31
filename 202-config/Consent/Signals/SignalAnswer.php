<?php

declare(strict_types=1);

namespace Prosper202\Consent\Signals;

/** What one consent string says. No string is null, never one of these. */
enum SignalAnswer: string
{
    /** Consent given (TCF), or not opted out (the US strings). */
    case Yes = 'yes';
    /** Consent not given (TCF), or opted out (the US strings). */
    case No = 'no';
    /** A string is there and does not read as one this knows. Never a yes. */
    case Unreadable = 'unreadable';

    /** The most restrictive of the answers, null when there is none. */
    public static function strictest(?self ...$answers): ?self
    {
        foreach ([self::No, self::Unreadable, self::Yes] as $answer) {
            if (in_array($answer, $answers, true)) {
                return $answer;
            }
        }

        return null;
    }
}
