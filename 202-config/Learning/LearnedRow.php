<?php

declare(strict_types=1);

namespace Prosper202\Learning;

use UnexpectedValueException;

/**
 * One row of 202_learned_settings, read strictly: a field that does not
 * hold what its writer writes is an UnexpectedValueException naming the
 * field, never a value read as "nothing learned" (#4, #11).
 */
final class LearnedRow
{
    /**
     * @param array<string, mixed>|null $value the learned value: set for learned, and for failed while a last accepted value is kept
     * @param array<string, mixed> $default the expert default the value was judged against
     * @param array<string, mixed>|null $evidence
     * @param array<string, mixed>|null $verdict
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $settingKey,
        public readonly Subject $subject,
        public readonly int $learnerVersion,
        public readonly string $status,
        public readonly ?array $value,
        public readonly array $default,
        public readonly ?array $evidence,
        public readonly ?array $verdict,
        public readonly ?string $failureReason,
        public readonly ?int $checkedAt,
        public readonly ?int $fittedAt,
        public readonly int $failures,
        public readonly ?int $nextCheckAt,
    ) {
        if ($userId < 1) {
            throw new UnexpectedValueException("A learned setting's user_id must be at least 1, got {$userId}");
        }
        if (preg_match('/^[a-z0-9_.]{1,64}$/D', $settingKey) !== 1) {
            throw new UnexpectedValueException("A learned setting's key must be [a-z0-9_.], 1 to 64 characters, got '{$settingKey}'");
        }
        if ($learnerVersion < 1) {
            throw new UnexpectedValueException("A learned setting's learner_version must be at least 1, got {$learnerVersion}");
        }
        if (!in_array($status, LearnedStatus::ALL, true)) {
            throw new UnexpectedValueException("A learned setting's status must be one of " . implode(', ', LearnedStatus::ALL) . ", got '{$status}'");
        }
        if ($failures < 0) {
            throw new UnexpectedValueException("A learned setting's failures must not be negative, got {$failures}");
        }
        $mayHoldValue = $status === LearnedStatus::LEARNED || $status === LearnedStatus::FAILED;
        if ($value !== null && !$mayHoldValue) {
            throw new UnexpectedValueException("A learned setting with status '{$status}' holds no value, but value_json is set");
        }
        if ($status === LearnedStatus::LEARNED && $value === null) {
            throw new UnexpectedValueException('A learned setting with status learned must hold its value in value_json');
        }
        if ($value !== null && $fittedAt === null) {
            throw new UnexpectedValueException('A learned setting holding a value must say when it was fitted (fitted_at)');
        }
    }

    /**
     * @param array<string, mixed> $r a row of 202_learned_settings, every column
     */
    public static function fromDb(array $r): self
    {
        return new self(
            self::int($r, 'user_id'),
            self::text($r, 'setting_key'),
            self::subject($r),
            self::int($r, 'learner_version'),
            self::text($r, 'status'),
            self::jsonOrNull($r, 'value_json'),
            self::json($r, 'default_json'),
            self::jsonOrNull($r, 'evidence_json'),
            self::jsonOrNull($r, 'verdict_json'),
            self::textOrNull($r, 'failure_reason'),
            self::intOrNull($r, 'checked_at'),
            self::intOrNull($r, 'fitted_at'),
            self::int($r, 'failures'),
            self::intOrNull($r, 'next_check_at'),
        );
    }

    public function isHeld(): bool
    {
        return $this->status === LearnedStatus::HELD_DEFAULT;
    }

    /**
     * A JSON object for a value column: floats keep their fraction, and a
     * figure JSON cannot hold (INF, NAN) is an error, never a string.
     *
     * @param array<string, mixed> $value
     */
    public static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, mixed> $r */
    private static function subject(array $r): Subject
    {
        $kind = self::text($r, 'subject_kind');
        $id = self::int($r, 'subject_id');
        try {
            return new Subject($kind, $id);
        } catch (\InvalidArgumentException $e) {
            throw new UnexpectedValueException('A learned setting\'s subject_kind/subject_id is not a subject: ' . $e->getMessage(), 0, $e);
        }
    }

    /** @param array<string, mixed> $r */
    private static function int(array $r, string $field): int
    {
        if (!array_key_exists($field, $r)) {
            throw new UnexpectedValueException("A learned setting row has no {$field}");
        }
        $v = $r[$field];
        if (is_int($v)) {
            return $v;
        }
        if (is_string($v) && preg_match('/^-?[0-9]{1,18}$/D', $v) === 1) {
            return (int) $v;
        }
        throw new UnexpectedValueException("A learned setting's {$field} is not a whole number");
    }

    /** @param array<string, mixed> $r */
    private static function intOrNull(array $r, string $field): ?int
    {
        if (array_key_exists($field, $r) && $r[$field] === null) {
            return null;
        }

        return self::int($r, $field);
    }

    /** @param array<string, mixed> $r */
    private static function text(array $r, string $field): string
    {
        if (!array_key_exists($field, $r) || !is_string($r[$field])) {
            throw new UnexpectedValueException("A learned setting's {$field} is not text");
        }

        return $r[$field];
    }

    /** @param array<string, mixed> $r */
    private static function textOrNull(array $r, string $field): ?string
    {
        if (array_key_exists($field, $r) && $r[$field] === null) {
            return null;
        }

        return self::text($r, $field);
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function json(array $r, string $field): array
    {
        $text = self::text($r, $field);
        try {
            $v = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new UnexpectedValueException("A learned setting's {$field} is not JSON", 0, $e);
        }
        if (!is_array($v)) {
            throw new UnexpectedValueException("A learned setting's {$field} is not a JSON object");
        }

        return $v;
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>|null
     */
    private static function jsonOrNull(array $r, string $field): ?array
    {
        if (array_key_exists($field, $r) && $r[$field] === null) {
            return null;
        }

        return self::json($r, $field);
    }
}
