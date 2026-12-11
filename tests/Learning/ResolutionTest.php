<?php

declare(strict_types=1);

namespace Tests\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Learning\LearnedRow;
use Prosper202\Learning\LearnedStatus;
use Prosper202\Learning\Resolution;
use Prosper202\Learning\Resolved;
use Prosper202\Learning\Subject;

/** Which value a reader gets from a stored row (Resolution::of()). */
final class ResolutionTest extends TestCase
{
    private const int T0 = 1_800_000_000;
    private const array VERDICT = ['accepted' => true, 'units' => 26, 'unit' => 'week', 'metric' => 'absolute error',
        'mean_gain' => 0.34, 'standard_error' => 0.01, 'loss_default' => 1.1, 'loss_learned' => 0.76, 'reason' => 'better'];

    private static function row(string $status, ?array $value, int $version = 1, ?int $fittedAt = self::T0, ?array $verdict = self::VERDICT): LearnedRow
    {
        return new LearnedRow(7, 'test.threshold', Subject::account(), $version, $status, $value, ['threshold' => 10.0],
            ['count' => 1240], $verdict, null, self::T0, $fittedAt, 0, self::T0 + 7 * 86400);
    }

    public function testNothingStoredIsTheDefault(): void
    {
        $r = Resolution::of(null, new FakeLearnedSetting(), Subject::account(), self::T0);
        self::assertSame(Resolved::DEFAULT, $r->source);
        self::assertSame(['threshold' => 10.0], $r->value);
    }

    public function testALearnedRowOfTheCurrentVersionIsLearned(): void
    {
        $r = Resolution::of(self::row(LearnedStatus::LEARNED, ['threshold' => 7.5]), new FakeLearnedSetting(), Subject::account(), self::T0);
        self::assertSame(Resolved::LEARNED, $r->source);
        self::assertSame(['threshold' => 7.5], $r->value);
        self::assertSame(self::T0, $r->fittedAt?->getTimestamp());
        self::assertSame(26, $r->verdict?->units);
        self::assertSame(['count' => 1240], $r->evidence);
    }

    public function testALearnedRowOfAnotherVersionIsTheDefault(): void
    {
        $r = Resolution::of(self::row(LearnedStatus::LEARNED, ['threshold' => 7.5], 1), new FakeLearnedSetting('test.threshold', 2), Subject::account(), self::T0);
        self::assertSame(Resolved::DEFAULT, $r->source);
        self::assertSame(['threshold' => 10.0], $r->value);
    }

    public function testAHeldRowIsAlwaysTheDefault(): void
    {
        $held = self::row(LearnedStatus::HELD_DEFAULT, null);
        $r = Resolution::of($held, new FakeLearnedSetting(), Subject::account(), self::T0);
        self::assertSame(Resolved::DEFAULT, $r->source);
        self::assertFalse(Resolution::usesLearned($held, 1, self::T0));
    }

    public function testAHeldRowCannotCarryAValue(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        self::row(LearnedStatus::HELD_DEFAULT, ['threshold' => 7.5]);
    }

    public function testThinAndRejectedRowsAreTheDefault(): void
    {
        foreach ([LearnedStatus::THIN, LearnedStatus::DEFAULT] as $status) {
            $r = Resolution::of(self::row($status, null), new FakeLearnedSetting(), Subject::account(), self::T0);
            self::assertSame(Resolved::DEFAULT, $r->source, $status);
        }
    }

    public function testALearnedValueIsNotUsedTwentyOneDaysAfterItsFitWithoutAFinishedCheck(): void
    {
        $learned = self::row(LearnedStatus::LEARNED, ['threshold' => 7.5]);
        $s = new FakeLearnedSetting();
        self::assertSame(21, Resolution::LEARNED_DAYS);
        self::assertSame(self::T0 + 21 * 86400, Resolution::usedUntil($learned));
        self::assertTrue(Resolution::of($learned, $s, Subject::account(), self::T0 + 21 * 86400 - 1)->isLearned());
        $late = Resolution::of($learned, $s, Subject::account(), self::T0 + 21 * 86400);
        self::assertSame(Resolved::DEFAULT, $late->source);
        self::assertSame(['threshold' => 10.0], $late->value);
    }

    public function testAFailedRowKeepsItsValueUntilFourteenDaysAfterTheFit(): void
    {
        $failed = self::row(LearnedStatus::FAILED, ['threshold' => 7.5]);
        $s = new FakeLearnedSetting();
        self::assertTrue(Resolution::of($failed, $s, Subject::account(), self::T0 + 14 * 86400 - 1)->isLearned());
        self::assertFalse(Resolution::of($failed, $s, Subject::account(), self::T0 + 14 * 86400)->isLearned());
        self::assertFalse(Resolution::of(self::row(LearnedStatus::FAILED, null, 1, null, null), $s, Subject::account(), self::T0)->isLearned());
    }

    public function testARowOfAnotherSettingOrSubjectIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        Resolution::of(self::row(LearnedStatus::LEARNED, ['threshold' => 7.5]), new FakeLearnedSetting('other.key'), Subject::account(), self::T0);
    }

    public function testAStoredRowIsReadStrictly(): void
    {
        $raw = ['user_id' => '7', 'setting_key' => 'test.threshold', 'subject_kind' => 'account', 'subject_id' => '0',
            'learner_version' => '1', 'status' => 'learned', 'value_json' => '{"threshold":7.5}', 'default_json' => '{"threshold":10.0}',
            'evidence_json' => null, 'verdict_json' => null, 'failure_reason' => null, 'checked_at' => '1', 'fitted_at' => '1',
            'failures' => '0', 'next_check_at' => null];
        self::assertSame(['threshold' => 7.5], LearnedRow::fromDb($raw)->value);
        foreach ([
            'status' => ['status' => 'learnt'],
            'value_json' => ['value_json' => '{not json'],
            'learned without a value' => ['value_json' => null],
            'learner_version' => ['learner_version' => 'x'],
            'subject_kind' => ['subject_kind' => 'keyword'],
        ] as $what => $change) {
            try {
                LearnedRow::fromDb($change + $raw);
                self::fail("$what was read");
            } catch (\UnexpectedValueException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
