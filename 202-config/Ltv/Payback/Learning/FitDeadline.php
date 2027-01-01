<?php

declare(strict_types=1);

namespace Prosper202\Ltv\Payback\Learning;

/**
 * When a fit has to stop: checked between the fit's steps (each backtest
 * month, each stage), so one fit never runs much past its budget, whether
 * the hourly maintenance or a request started it.
 */
final class FitDeadline
{
    /**
     * @param float $at microtime(true) by which the fit ends
     * @param int $budget the seconds the fit was given, named when it runs out
     * @param bool $whole whether the fit had its whole budget (false: the
     *     maintenance ran short of its own, which is no fault of the account's)
     */
    public function __construct(public readonly float $at, public readonly int $budget, public readonly bool $whole = true)
    {
    }

    public static function after(int $seconds): self
    {
        return new self(microtime(true) + $seconds, $seconds);
    }

    /** @throws FitTimedOut */
    public function check(): void
    {
        if (microtime(true) >= $this->at) {
            throw new FitTimedOut($this);
        }
    }
}
