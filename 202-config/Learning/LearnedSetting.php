<?php

declare(strict_types=1);

namespace Prosper202\Learning;

/**
 * One value Prosper202 can learn from an account's own data in place of an
 * expert default. The layer stores what learn() returns only when
 * PairedGate accepts backtest(); otherwise readers get expertDefault().
 */
interface LearnedSetting
{
    /** Stable key, [a-z0-9_.], at most 56 characters, e.g. "conversion_lag" (Registry). */
    public function key(): string;

    /** Bump when learn() or the value's shape changes: stored values of another version are relearned. */
    public function version(): int;

    /** Plain name for people, e.g. "Time from click to sale". */
    public function label(): string;

    /**
     * What to learn for this account, in a fixed order. A listing that is
     * not one quick read asks $ctx->secondsLeft() between its reads and
     * throws LearningOutOfTime at none, as learn() and backtest() do.
     *
     * @return list<Subject>
     */
    public function subjects(LearningContext $ctx): array;

    /** @return array<string, mixed> */
    public function expertDefault(Subject $subject): array;

    /** Null when the account's data is too thin to fit anything: the default stands. */
    public function learn(LearningContext $ctx, Subject $subject): ?Candidate;

    /** Paired losses of the default and the candidate on past units the candidate was not fitted on. */
    public function backtest(LearningContext $ctx, Subject $subject, Candidate $candidate): Backtest;

    /** One plain line describing a value of this setting, for the page and the API. */
    public function describe(array $value): string;
}
