<?php

declare(strict_types=1);

namespace Tests\Learning;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Learning\Backtest;
use Prosper202\Learning\LearnedRow;
use Prosper202\Learning\LearnedStatus;
use Prosper202\Learning\LearningContext;
use Prosper202\Learning\LearningRun;
use Prosper202\Learning\LearningView;
use Prosper202\Learning\PairedGate;
use Prosper202\Learning\Registry;
use Prosper202\Learning\Resolution;
use Prosper202\Learning\Subject;

/**
 * LearningRun's decisions over an in-memory writer that keeps
 * LearnedSettingStore::recordOutcome()'s contract; LearningIntegrationTest drives
 * the same runs through the real store on a server.
 */
final class LearningRunTest extends TestCase
{
    private const int USER = 7;
    private const int T0 = 1_800_000_000;

    private function ctx(int $now): LearningContext
    {
        $conn = (new \ReflectionClass(Connection::class))->newInstanceWithoutConstructor();

        return new LearningContext($conn, self::USER, new DateTimeZone('UTC'), new DateTimeImmutable('@' . $now), microtime(true) + 30);
    }

    public function testACandidateThatBeatsTheDefaultIsLearned(): void
    {
        $w = new MemoryRowWriter();
        $s = new FakeLearnedSetting();
        self::assertSame(LearnedStatus::LEARNED, (new LearningRun($w))->subject($this->ctx(self::T0), $s, Subject::account()));
        $row = $w->row(self::USER, 'test.threshold', Subject::account());
        self::assertNotNull($row);
        self::assertSame(['threshold' => 7.5], $row->value);
        self::assertSame(self::T0, $row->fittedAt);
        self::assertSame(self::T0 + LearningRun::REFRESH_DAYS * 86400, $row->nextCheckAt);
        self::assertSame(1240, $row->evidence['count']);
        self::assertTrue($row->verdict['accepted']);
        self::assertSame(26, $row->verdict['units']);
        self::assertSame('week', $row->verdict['unit']);
        self::assertTrue(Resolution::of($row, $s, Subject::account(), self::T0)->isLearned());
    }

    public function testAGainInsideTheNoiseKeepsTheDefault(): void
    {
        $w = new MemoryRowWriter();
        $s = new FakeLearnedSetting();
        $s->mode = 'noise';
        self::assertSame(LearnedStatus::DEFAULT, (new LearningRun($w))->subject($this->ctx(self::T0), $s, Subject::account()));
        $row = $w->row(self::USER, 'test.threshold', Subject::account());
        self::assertNull($row->value);
        self::assertFalse($row->verdict['accepted']);
        self::assertSame('better on past data, but within the noise', $row->verdict['reason']);
        self::assertFalse(Resolution::of($row, $s, Subject::account(), self::T0)->isLearned());
    }

    public function testAGainThatIsOnlyRoundingIsATie(): void
    {
        $rounded = PairedGate::judge(new Backtest(
            array_fill(0, 8, 0.1 + 0.2),
            array_fill(0, 8, 0.3),
            'week',
            'absolute error'
        ));
        self::assertSame(
            [false, 'not better than the expert default on past data'],
            [$rounded->accepted, $rounded->reason]
        );
        self::assertGreaterThan(0.0, $rounded->meanGain);
        // The same gain on every unit has no spread, and is a gain.
        self::assertTrue(PairedGate::judge(new Backtest(
            array_fill(0, 8, 0.3),
            array_fill(0, 8, 0.25),
            'week',
            'absolute error'
        ))->accepted);
        self::assertFalse(PairedGate::judge(new Backtest(
            array_fill(0, 8, 0.0),
            array_fill(0, 8, 0.0),
            'week',
            'absolute error'
        ))->accepted);
    }

    public function testASettingsKeyLeavesRoomForItsListing(): void
    {
        $longest = str_repeat('a', 64 - strlen(LearningRun::LISTING_SUFFIX));
        self::assertSame([$longest], (new Registry([new FakeLearnedSetting($longest)]))->keys());
        foreach ([$longest . 'a', 'test.threshold' . LearningRun::LISTING_SUFFIX] as $key) {
            try {
                new Registry([new FakeLearnedSetting($key)]);
                self::fail("$key was registered");
            } catch (\LogicException $e) {
                self::assertStringContainsString('leaves no room for', $e->getMessage());
            }
        }
    }

    public function testThinDataKeepsTheDefault(): void
    {
        $w = new MemoryRowWriter();
        $s = new FakeLearnedSetting();
        $s->mode = 'thin';
        self::assertSame(LearnedStatus::THIN, (new LearningRun($w))->subject($this->ctx(self::T0), $s, Subject::account()));
        $row = $w->row(self::USER, 'test.threshold', Subject::account());
        self::assertNull($row->value);
        self::assertSame(['threshold' => 10.0], Resolution::of($row, $s, Subject::account(), self::T0)->value);
    }

    public function testAValueOfAnotherShapeIsAFailureNotALearnedValue(): void
    {
        $w = new MemoryRowWriter();
        $s = new FakeLearnedSetting();
        $s->mode = 'badshape';
        self::assertSame(LearnedStatus::FAILED, (new LearningRun($w))->subject($this->ctx(self::T0), $s, Subject::account()));
        self::assertStringContainsString('not the expert default\'s [threshold]', (string) $w->row(self::USER, 'test.threshold', Subject::account())->failureReason);
    }

    public function testFailuresBackOffOneSixTwentyFourThenSeventyTwoHours(): void
    {
        self::assertSame([3600, 21600, 86400, 259200, 259200], array_map(LearningRun::backoffSeconds(...), [1, 2, 3, 4, 9]));
        $w = new MemoryRowWriter();
        $s = new FakeLearnedSetting();
        $s->mode = 'throw';
        $now = self::T0;
        foreach ([1 => 3600, 2 => 21600, 3 => 86400, 4 => 259200, 5 => 259200] as $failures => $wait) {
            self::assertSame(LearnedStatus::FAILED, (new LearningRun($w))->subject($this->ctx($now), $s, Subject::account()));
            $row = $w->row(self::USER, 'test.threshold', Subject::account());
            self::assertSame($failures, $row->failures);
            self::assertSame($now + $wait, $row->nextCheckAt, "after failure $failures");
            self::assertSame('RuntimeException: the fake learner failed', $row->failureReason);
            $now = (int) $row->nextCheckAt;
        }
        $s->mode = 'win';
        (new LearningRun($w))->subject($this->ctx($now), $s, Subject::account());
        self::assertSame(0, $w->row(self::USER, 'test.threshold', Subject::account())->failures);
    }

    public function testAFailureKeepsTheLastAcceptedValueForFourteenDaysFromItsFit(): void
    {
        $w = new MemoryRowWriter();
        $s = new FakeLearnedSetting();
        (new LearningRun($w))->subject($this->ctx(self::T0), $s, Subject::account());
        $s->mode = 'throw';
        $day = 86400;
        (new LearningRun($w))->subject($this->ctx(self::T0 + 8 * $day), $s, Subject::account());
        $row = $w->row(self::USER, 'test.threshold', Subject::account());
        self::assertSame(LearnedStatus::FAILED, $row->status);
        self::assertSame(['threshold' => 7.5], $row->value, 'the last accepted value is kept');
        self::assertSame(self::T0, $row->fittedAt);
        self::assertTrue(Resolution::of($row, $s, Subject::account(), self::T0 + 13 * $day)->isLearned());
        self::assertFalse(Resolution::of($row, $s, Subject::account(), self::T0 + 14 * $day)->isLearned(), 'stale after 14 days');
        // A failure after the 14 days drops the value from the row as well.
        (new LearningRun($w))->subject($this->ctx(self::T0 + 15 * $day), $s, Subject::account());
        $row = $w->row(self::USER, 'test.threshold', Subject::account());
        self::assertNull($row->value);
        self::assertSame(2, $row->failures);
    }

    public function testAFailureAfterAVersionChangeKeepsNothing(): void
    {
        $w = new MemoryRowWriter();
        $s = new FakeLearnedSetting();
        (new LearningRun($w))->subject($this->ctx(self::T0), $s, Subject::account());
        $s->setVersion(2);
        $s->mode = 'throw';
        (new LearningRun($w))->subject($this->ctx(self::T0 + 3600), $s, Subject::account());
        $row = $w->row(self::USER, 'test.threshold', Subject::account());
        self::assertNull($row->value);
        self::assertSame(2, $row->learnerVersion);
    }

    public function testRunningOutOfTimeUncountedWritesNothing(): void
    {
        $w = new MemoryRowWriter();
        $s = new FakeLearnedSetting();
        $s->mode = 'timeout';
        self::assertSame(LearningRun::OUT_OF_TIME, (new LearningRun($w))->subject($this->ctx(self::T0), $s, Subject::account()));
        self::assertSame([], $w->rows);
    }

    public function testCountedRunsOutOfTimeBackOffKeepTheValueAndFailAfterTheLimit(): void
    {
        $w = new MemoryRowWriter();
        $s = new FakeLearnedSetting();
        $run = new LearningRun($w);
        $run->subject($this->ctx(self::T0), $s, Subject::account());
        $s->mode = 'timeout';
        $at = self::T0 + 7 * 86400;
        foreach ([1 => 3600, 2 => 21600] as $n => $wait) {
            self::assertSame(LearningRun::OUT_OF_TIME, $run->subject($this->ctx($at), $s, Subject::account(), true));
            $row = $w->row(self::USER, 'test.threshold', Subject::account());
            self::assertSame(LearnedStatus::LEARNED, $row->status, "still learned after $n");
            self::assertSame(['threshold' => 7.5], $row->value);
            self::assertSame(self::T0, $row->fittedAt);
            self::assertSame($at, $row->checkedAt);
            self::assertSame($n, $row->failures);
            self::assertSame($at + $wait, $row->nextCheckAt);
            self::assertStringStartsWith('Ran out of time after ', (string) $row->failureReason);
            $at += $wait;
        }
        self::assertSame(3, LearningRun::OUT_OF_TIME_LIMIT);
        self::assertSame(LearnedStatus::FAILED, $run->subject($this->ctx($at), $s, Subject::account(), true));
        $row = $w->row(self::USER, 'test.threshold', Subject::account());
        self::assertSame([LearnedStatus::FAILED, 3, $at + 86400], [$row->status, $row->failures, $row->nextCheckAt]);
        self::assertSame(['threshold' => 7.5], $row->value, 'kept while Resolution::STALE_DAYS allow');
        self::assertFalse(Resolution::of($row, $s, Subject::account(), self::T0 + 14 * 86400)->isLearned());
        // Once failed, a further run out of time stays failed and backs off further.
        self::assertSame(LearnedStatus::FAILED, $run->subject($this->ctx($at + 86400), $s, Subject::account(), true));
        self::assertSame(4, $w->row(self::USER, 'test.threshold', Subject::account())->failures);
        // A check that finishes clears the count.
        $s->mode = 'win';
        $run->subject($this->ctx($at + 5 * 86400), $s, Subject::account(), true);
        $row = $w->row(self::USER, 'test.threshold', Subject::account());
        self::assertSame([LearnedStatus::LEARNED, 0, null], [$row->status, $row->failures, $row->failureReason]);
    }

    public function testACountedRunOutOfTimeOnANewSubjectWritesTheDefaultAndBacksOff(): void
    {
        $w = new MemoryRowWriter();
        $s = new FakeLearnedSetting();
        $s->mode = 'timeout';
        self::assertSame(LearningRun::OUT_OF_TIME, (new LearningRun($w))->subject($this->ctx(self::T0), $s, Subject::account(), true));
        $row = $w->row(self::USER, 'test.threshold', Subject::account());
        self::assertSame([LearnedStatus::DEFAULT, null, null, 1, self::T0 + 3600],
            [$row->status, $row->value, $row->verdict, $row->failures, $row->nextCheckAt]);
        $resolved = Resolution::of($row, $s, Subject::account(), self::T0);
        self::assertFalse($resolved->isLearned());
        self::assertSame('Expert default: no check has finished yet. The last check ran out of time and is tried again later.',
            LearningView::summary($row, $resolved, 1));
    }

    public function testACountedRunOutOfTimeAfterAVersionChangeKeepsNothing(): void
    {
        $w = new MemoryRowWriter();
        $s = new FakeLearnedSetting();
        (new LearningRun($w))->subject($this->ctx(self::T0), $s, Subject::account());
        $s->setVersion(2);
        $s->mode = 'timeout';
        (new LearningRun($w))->subject($this->ctx(self::T0 + 3600), $s, Subject::account(), true);
        $row = $w->row(self::USER, 'test.threshold', Subject::account());
        self::assertSame([2, LearnedStatus::DEFAULT, null, null, 1], [$row->learnerVersion, $row->status, $row->value, $row->fittedAt, $row->failures]);
    }

    public function testAHeldRowIsNotChanged(): void
    {
        $w = new MemoryRowWriter();
        $s = new FakeLearnedSetting();
        $held = new LearnedRow(self::USER, 'test.threshold', Subject::account(), 1, LearnedStatus::HELD_DEFAULT, null,
            ['threshold' => 10.0], null, null, null, null, null, 0, null);
        $w->rows[self::USER . ':test.threshold:account:0'] = $held;
        self::assertSame(LearningRun::HELD, (new LearningRun($w))->subject($this->ctx(self::T0), $s, Subject::account()));
        self::assertSame($held, $w->row(self::USER, 'test.threshold', Subject::account()));
    }
}
