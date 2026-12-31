<?php

declare(strict_types=1);

namespace Tests\Learning;

use Prosper202\Learning\Backtest;
use Prosper202\Learning\Candidate;
use Prosper202\Learning\LearnedSetting;
use Prosper202\Learning\LearningContext;
use Prosper202\Learning\Subject;

/**
 * A learned setting for tests only: a threshold whose expert default is 10
 * and whose learner answers what the test set ($mode): a candidate that
 * beats the default on every past unit (win), one inside the noise (noise),
 * nothing (thin), or an exception (throw, timeout; slowFor one account). Never registered in
 * Prosper202\Learning\Registry::SETTINGS.
 */
final class FakeLearnedSetting implements LearnedSetting
{
    public string $mode = 'win';
    public int $calls = 0;
    /** @var array<int, int> learn() calls by account, for tests on a database other accounts share */
    public array $callsFor = [];
    public float $learnedThreshold = 7.5;
    /** An account whose fit never finishes: learn() waits for the deadline and runs out of time. */
    public ?int $slowFor = null;
    /** @var array<int, int> subjects() calls by account */
    public array $listingsFor = [];
    /** An account whose listing uses all the time there is: it then runs out of time, or answers late. */
    public ?int $slowListingFor = null;
    public bool $listsLate = false;
    public bool $listingThrows = false;
    /** Called inside learn(), before it answers: a test's way to act while a learner runs. */
    public ?\Closure $duringLearn = null;

    /** @param list<Subject>|null $subjects null: the account alone */
    public function __construct(
        private readonly string $key = 'test.threshold',
        private int $version = 1,
        private readonly ?array $subjects = null,
    ) {
    }

    public function setVersion(int $version): void
    {
        $this->version = $version;
    }

    public function key(): string
    {
        return $this->key;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function label(): string
    {
        return 'Test threshold';
    }

    public function subjects(LearningContext $ctx): array
    {
        $this->listingsFor[$ctx->userId] = ($this->listingsFor[$ctx->userId] ?? 0) + 1;
        if ($this->listingThrows) {
            throw new \RuntimeException('the fake listing failed');
        }
        if ($this->slowListingFor === $ctx->userId) {
            while ($ctx->secondsLeft() > 0.05) {
                usleep(20000);
            }
            if (!$this->listsLate) {
                throw new \Prosper202\Learning\LearningOutOfTime('out of time');
            }
        }

        return $this->subjects ?? [Subject::account()];
    }

    public function expertDefault(Subject $subject): array
    {
        return ['threshold' => 10.0];
    }

    public function learn(LearningContext $ctx, Subject $subject): ?Candidate
    {
        $this->calls++;
        $this->callsFor[$ctx->userId] = ($this->callsFor[$ctx->userId] ?? 0) + 1;
        if ($this->duringLearn !== null) {
            ($this->duringLearn)();
        }
        if ($this->slowFor === $ctx->userId) {
            while ($ctx->secondsLeft() > 0.05) {
                usleep(20000);
            }
            throw new \Prosper202\Learning\LearningOutOfTime('out of time');
        }

        return match ($this->mode) {
            'thin' => null,
            'throw' => throw new \RuntimeException('the fake learner failed'),
            'timeout' => throw new \Prosper202\Learning\LearningOutOfTime('out of time'),
            'badshape' => new Candidate(['limit' => 3.0], 50),
            default => new Candidate(['threshold' => $this->learnedThreshold], 1240, ['summary' => 'from 1,240 sales over 90 days']),
        };
    }

    public function backtest(LearningContext $ctx, Subject $subject, Candidate $candidate): Backtest
    {
        if ($this->mode === 'noise') {
            return new Backtest([1.0, 2.0, 1.0, 2.0, 1.0, 2.0, 1.0, 2.0, 1.0, 2.0], [2.0, 1.0, 2.0, 1.0, 2.0, 1.0, 2.0, 1.0, 1.5, 1.0], 'week', 'absolute error');
        }
        $default = [];
        $learned = [];
        for ($i = 0; $i < 26; $i++) {
            $default[] = 1.0 + 0.1 * ($i % 3);
            $learned[] = 0.69 + 0.07 * ($i % 3);
        }

        return new Backtest($default, $learned, 'week', 'absolute error');
    }

    public function describe(array $value): string
    {
        return 'Threshold ' . $value['threshold'];
    }
}
