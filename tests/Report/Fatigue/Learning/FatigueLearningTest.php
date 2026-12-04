<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\FatigueModel;
use Prosper202\Report\Fatigue\Learning\FatigueGrader;
use Prosper202\Report\Fatigue\Learning\FatigueLearner;
use Prosper202\Report\Fatigue\Learning\FatigueLearning;

final class FatigueLearningTest extends TestCase
{
    public function testNothingLearnedChangesNothing(): void
    {
        self::assertSame([], FatigueLearning::options(null));
        self::assertSame([], FatigueLearning::options(self::learned('default', false, false)));
        $model = ['ads' => [['name' => 'a', 'crossIn' => 5, 'fit' => [], 'win' => [], 'impr7' => 0, 'last' => 1]]];
        self::assertSame($model, FatigueLearning::annotate($model, null));
        self::assertSame($model, FatigueLearning::annotate($model, self::learned('default', false, false)));
    }

    public function testOnlyWhatWasHeldOrHelpedIsApplied(): void
    {
        self::assertSame(['fall' => ['chance' => 0.8, 'week' => -0.03]], FatigueLearning::options(self::learned('account', true, false)));
        $prior = FatigueLearning::options(self::learned('account', false, true));
        self::assertSame(['prior'], array_keys($prior));
        self::assertSame(2.5, $prior['prior']['phi']);
    }

    public function testACalibratedRangeIsGivenBesideTheModelsOwn(): void
    {
        $learned = self::learned('default', false, false);
        $learned['warnings']['calibrated'] = ['axis' => 'time', 'bias' => log(2), 'lo' => 0.0, 'hi' => log(3)];
        $win = [];
        for ($d = 1; $d <= 14; $d++) {
            $win[] = ['d' => $d, 'impr' => 100];
        }
        $model = ['ads' => [
            ['name' => 'crossing', 'crossIn' => 10, 'fit' => [], 'win' => $win, 'impr7' => 700, 'last' => 14],
            ['name' => 'over', 'crossIn' => 0, 'fit' => [], 'win' => $win, 'impr7' => 700, 'last' => 14],
            ['name' => 'young', 'crossIn' => null, 'win' => [], 'impr7' => 0, 'last' => 14],
        ]];
        $out = FatigueLearning::annotate($model, $learned);
        self::assertSame(['in' => 20, 'lo' => 10, 'hi' => 30], $out['ads'][0]['warn']);
        self::assertArrayNotHasKey('warn', $out['ads'][1]);
        self::assertArrayNotHasKey('warn', $out['ads'][2]);
    }

    /** @return array<string, array{0: string, 1: int, 2: int, 3: bool}> */
    public static function accounts(): array
    {
        // Simulated accounts (tuning seeds) whose learned prior is kept (as many caught, one false alarm fewer)
        // and refused (one fewer caught).
        return [
            'kept' => ['fast', 425243, 120, true],
            'refused' => ['holiday', 429242, 120, false],
        ];
    }

    /** @dataProvider accounts */
    public function testALearnedPriorIsNeverWorseOnTheAccountsOwnRecord(string $kind, int $seed, int $days, bool $kept): void
    {
        $account = FatigueSimulator::account($kind, $seed);
        $learned = FatigueLearner::learn(FatigueEvaluation::history($account, $days), $account['target']);
        self::assertSame(FatigueLearner::VERSION, $learned['version']);
        self::assertNotNull($learned['prior']['estimate']);
        $was = $learned['default_record'];
        $now = $learned['prior']['record'];
        self::assertSame($kept, $learned['prior']['used']);
        self::assertSame(FatigueLearner::priorHelps($was, $now), $learned['prior']['used']);
        self::assertSame($kept, array_key_exists('prior', FatigueLearning::options($learned)));
        self::assertSame($learned['fall']['held'] || $learned['prior']['used'] ? 'account' : 'default', $learned['basis']);
        if (!$learned['fall']['held']) {
            self::assertSame(FatigueGrader::DEFAULT_STEP, $learned['fall']['step']);
            self::assertSame([0.93, -0.07], [$learned['fall']['chance'], $learned['fall']['week']]);
        }
        self::assertLessThanOrEqual(FatigueLearner::MAX_AD_READS, $learned['replay']['ad_reads']);
        // Read with what was learned, the model still answers every ad.
        $data = FatigueEvaluation::window($account, $account['eval_start']);
        $plain = FatigueModel::analyze($data, ['target' => $account['target']]);
        $read = FatigueLearning::annotate(
            FatigueModel::analyze($data, FatigueLearning::options($learned) + ['target' => $account['target']]),
            $learned
        );
        self::assertSame(array_column($plain['ads'], 'name'), array_column($read['ads'], 'name'));
    }

    public function testAPriorIsUsedOnlyWhenItIsStrictlyBetterAndATieKeepsTheDefault(): void
    {
        $was = ['false_alarms' => 2, 'caught' => 10];
        self::assertFalse(FatigueLearner::priorHelps($was, ['false_alarms' => 2, 'caught' => 10]), 'a tie keeps the default');
        self::assertTrue(FatigueLearner::priorHelps($was, ['false_alarms' => 2, 'caught' => 11]), 'more caught, as many false alarms');
        self::assertTrue(FatigueLearner::priorHelps($was, ['false_alarms' => 1, 'caught' => 11]));
        self::assertTrue(FatigueLearner::priorHelps($was, ['false_alarms' => 1, 'caught' => 10]), 'as many caught, fewer false alarms');
        self::assertFalse(FatigueLearner::priorHelps($was, ['false_alarms' => 3, 'caught' => 14]), 'more false alarms');
        self::assertFalse(FatigueLearner::priorHelps($was, ['false_alarms' => 0, 'caught' => 9]), 'fewer caught');
    }

    private static function learned(string $basis, bool $held, bool $used): array
    {
        return [
            'version' => FatigueLearner::VERSION, 'basis' => $basis,
            'fall' => ['chance' => 0.8, 'week' => -0.03, 'held' => $held, 'step' => 7, 'default_step' => 3],
            'prior' => ['used' => $used, 'from' => 'default', 'samples' => 40,
                'estimate' => ['tau' => 0.02, 'phi' => 2.5, 'phiWeight' => 10.0, 'weekday' => array_fill(0, 7, 0.0)],
                'record' => null],
            'warnings' => ['graded' => 0, 'model_covered' => 0, 'checked' => 0, 'checked_covered' => 0, 'calibrated' => null],
        ];
    }
}
