<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * A fit of the same account's model is running (it holds the account's
 * fit lock), so this one did not start. $by and $since name it where the
 * running fit has recorded itself; null when it has not yet.
 */
final class FitAlreadyRunning extends \RuntimeException
{
    public function __construct(public readonly int $userId, public readonly ?string $by, public readonly ?int $since)
    {
        parent::__construct(self::describe($by, $since));
    }

    public static function describe(?string $by, ?int $since): string
    {
        $who = match ($by) {
            PaybackLearningStore::BY_MAINTENANCE => 'the hourly maintenance',
            PaybackLearningStore::BY_REQUEST => 'a refit request',
            default => null,
        };
        if ($who === null || $since === null) {
            return 'A fit of this account\'s payback model is already running; send the refit again once it ends'
                . ' (within ' . PaybackLearningRefresh::BUDGET_SECONDS . ' seconds).';
        }

        return sprintf(
            'A fit of this account\'s payback model, started by %s at %s UTC, is still running; send the refit again'
            . ' once it ends (within %d seconds of its start).',
            $who,
            gmdate('Y-m-d H:i:s', $since),
            PaybackLearningRefresh::BUDGET_SECONDS
        );
    }
}
