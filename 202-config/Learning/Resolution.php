<?php

declare(strict_types=1);

namespace Prosper202\Learning;

use DateTimeImmutable;
use UnexpectedValueException;

/**
 * Which value a reader gets from a stored row: the learned one only when
 * the row's last check accepted it under the setting's current version,
 * or when a failed check kept a value accepted fewer than STALE_DAYS ago.
 * Everything else, a hold above all, answers the expert default.
 */
final class Resolution
{
    /** Days a learned value is still used after its fit while refreshing it fails. */
    public const int STALE_DAYS = 14;

    private function __construct()
    {
    }

    public static function of(?LearnedRow $row, LearnedSetting $setting, Subject $subject, int $now): Resolved
    {
        $default = new Resolved($setting->expertDefault($subject), Resolved::DEFAULT);
        if ($row === null) {
            return $default;
        }
        if ($row->settingKey !== $setting->key() || !$row->subject->equals($subject)) {
            throw new \LogicException("The stored row is {$row->settingKey} for {$row->subject->kind} {$row->subject->id}, not "
                . $setting->key() . " for {$subject->kind} {$subject->id}");
        }
        if (!self::usesLearned($row, $setting->version(), $now)) {
            return $default;
        }
        /** @var array<string, mixed> $value usesLearned() answers true only with a value */
        $value = $row->value;
        $fitted = (new DateTimeImmutable())->setTimestamp((int) $row->fittedAt);

        return new Resolved($value, Resolved::LEARNED, $row->evidence, $fitted, self::verdict($row->verdict));
    }

    /** Whether readers get the row's learned value. */
    public static function usesLearned(LearnedRow $row, int $version, int $now): bool
    {
        if ($row->isHeld() || $row->learnerVersion !== $version || $row->value === null || $row->fittedAt === null) {
            return false;
        }
        if ($row->status === LearnedStatus::LEARNED) {
            return true;
        }

        return $row->status === LearnedStatus::FAILED && $now < $row->fittedAt + self::STALE_DAYS * 86400;
    }

    /** @param array<string, mixed>|null $v */
    public static function verdict(?array $v): ?GateVerdict
    {
        if ($v === null) {
            return null;
        }
        $units = $v['units'] ?? null;
        $gain = $v['mean_gain'] ?? null;
        $se = $v['standard_error'] ?? null;
        $reason = $v['reason'] ?? null;
        $accepted = $v['accepted'] ?? null;
        if (!is_int($units) || !self::number($gain) || !self::number($se) || !is_string($reason) || !is_bool($accepted)) {
            throw new UnexpectedValueException('A learned setting\'s verdict_json lacks accepted, units, mean_gain, standard_error or reason');
        }

        return new GateVerdict($accepted, $units, (float) $gain, (float) $se, $reason);
    }

    private static function number(mixed $v): bool
    {
        return (is_int($v) || is_float($v)) && is_finite((float) $v);
    }
}
