<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Exception\TooManyRequestsException;

/**
 * How often an account may run a tracking check, whoever asks: each one makes
 * the server call itself and writes a click and a conversion. Fails closed: a
 * count that cannot be read or written throws, and nothing is run.
 */
final class TrackingCheckLimit
{
    public const PER_ACCOUNT = 6;
    public const WINDOW = 60;

    public function __construct(private readonly QuotaStore $store, private readonly int $userId)
    {
    }

    /** @throws TooManyRequestsException over the limit; nothing is taken */
    public function take(): void
    {
        $retryAfter = $this->store->reserveQuotaWindow('tracking-check:user:' . $this->userId, self::PER_ACCOUNT, self::WINDOW)['retry_after'];
        if ($retryAfter === null) {
            return;
        }

        throw new TooManyRequestsException(
            'This account has run the ' . self::PER_ACCOUNT . ' tracking checks it may run in a minute. Try again in ' . $retryAfter . ' seconds.',
            $retryAfter,
            ['rate_limit' => ['limit' => self::PER_ACCOUNT, 'window_seconds' => self::WINDOW, 'per' => 'account']]
        );
    }
}
