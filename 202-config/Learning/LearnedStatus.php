<?php

declare(strict_types=1);

namespace Prosper202\Learning;

/**
 * What the last check of a setting and subject found, as stored in
 * 202_learned_settings.status.
 */
final class LearnedStatus
{
    /** The backtest accepted the learned value: readers get it. */
    public const string LEARNED = 'learned';
    /** A value was fitted but did not beat the expert default on past data, or no check has finished yet (it ran out of time). */
    public const string DEFAULT = 'default';
    /** Too little data to fit anything: the expert default stands. */
    public const string THIN = 'thin';
    /** The learner threw, or ran out of time too often in a row; a last accepted value may be kept for a while (Resolution::STALE_DAYS). */
    public const string FAILED = 'failed';
    /** An expert pinned the expert default; the cron leaves the row alone. */
    public const string HELD_DEFAULT = 'held_default';

    public const array ALL = [self::LEARNED, self::DEFAULT, self::THIN, self::FAILED, self::HELD_DEFAULT];

    private function __construct()
    {
    }
}
