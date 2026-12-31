<?php

declare(strict_types=1);

namespace Prosper202\Delivery;

/**
 * When a delivery that failed is tried again, the same for every sender that
 * keeps one: MAX_ATTEMPTS tries over 74.5 hours at most. Each wait is
 * shortened at random by up to JITTER_PERCENT, so what failed together is not
 * sent together again; it is never lengthened, so backoff() is a bound.
 */
final class RetryPolicy
{
    public const MAX_ATTEMPTS = 21;
    /** The longest wait between two tries, and the most of a receiver's Retry-After that is honoured. */
    public const LONGEST_WAIT = 21600;
    public const JITTER_PERCENT = 20;
    /** The receiver says the address is gone for good: not tried again. */
    public const GONE = 410;

    /**
     * How long a webhook may fail without a break before it is stopped, when
     * no one delivery has used up its tries: longer than those take, so an
     * outage of three days does not stop it by this rule.
     */
    public const GIVE_UP_SECONDS = 4 * 86400;

    /** What is still unsent this long after it was queued is not sent: longer than the tries take. */
    public const MAX_AGE_SECONDS = 7 * 86400;

    /** The longest wait after try $attempt fails: 1 min doubling, at most LONGEST_WAIT. */
    public static function backoff(int $attempt): int
    {
        return min(self::LONGEST_WAIT, 60 * (2 ** max(0, min(20, $attempt - 1))));
    }

    /**
     * Seconds to wait after try $attempt fails.
     *
     * @param int|null $retryAfter seconds the receiver asked for, null when it named none
     */
    public static function delay(int $attempt, ?int $retryAfter = null): int
    {
        $longest = self::backoff($attempt);
        $wait = $longest - random_int(0, intdiv($longest * self::JITTER_PERCENT, 100));

        return max($wait, min(self::LONGEST_WAIT, $retryAfter ?? 0));
    }
}
