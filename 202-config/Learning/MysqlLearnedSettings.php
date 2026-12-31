<?php

declare(strict_types=1);

namespace Prosper202\Learning;

/**
 * LearnedSettings over 202_learned_settings: the stored row read strictly
 * and answered by Resolution::of(). A read that fails throws; it is never
 * answered as the expert default (#1, #11).
 */
final class MysqlLearnedSettings implements LearnedSettings
{
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** @param (callable(): int)|null $clock the time a stale value is judged at; time() when null */
    public function __construct(private readonly LearnedSettingStore $store, ?callable $clock = null)
    {
        $this->clock = $clock === null ? static fn (): int => time() : \Closure::fromCallable($clock);
    }

    public function resolve(int $userId, LearnedSetting $setting, Subject $subject): Resolved
    {
        if ($userId < 1) {
            throw new \InvalidArgumentException("User id must be at least 1, got {$userId}");
        }

        return Resolution::of($this->store->find($userId, $setting->key(), $subject), $setting, $subject, ($this->clock)());
    }
}
