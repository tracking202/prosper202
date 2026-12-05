<?php

declare(strict_types=1);

namespace Tests\Learning;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Learning\LearnedRow;
use Prosper202\Learning\LearnedStatus;
use Prosper202\Learning\LearningContext;
use Prosper202\Learning\LearningRun;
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

    public function testRunningOutOfTimeWritesNothing(): void
    {
        $w = new MemoryRowWriter();
        $s = new FakeLearnedSetting();
        $s->mode = 'timeout';
        self::assertSame(LearningRun::OUT_OF_TIME, (new LearningRun($w))->subject($this->ctx(self::T0), $s, Subject::account()));
        self::assertSame([], $w->rows);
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
