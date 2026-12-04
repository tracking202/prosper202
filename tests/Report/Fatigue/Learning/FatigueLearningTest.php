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


    public function testTheInstallsPooledCheckGivesNoRange(): void
    {
        $learned = self::learned('default', false, false);
        $learned['warnings']['pool'] = ['q' => log(2), 'open' => false, 'checked' => 140, 'checked_covered' => 112,
            'accounts' => 6, 'holds' => true];
        $ad = static fn (string $name, int $in, ?int $lo, int|float|null $hi): array => [
            'name' => $name, 'crossIn' => $in, 'crossLo' => $lo, 'crossHi' => $hi,
            'fit' => [], 'win' => [['d' => 14, 'impr' => 100]], 'impr7' => 700, 'last' => 14,
        ];
        $model = ['ads' => [$ad('crossing', 10, 8, 12), $ad('open', 30, 20, INF), $ad('over', 0, null, null)]];
        self::assertSame($model, FatigueLearning::annotate($model, $learned));
        // An answer stored before the check stopped giving a range reads the same.
        $learned['warnings']['pooled'] = ['q' => log(2), 'open' => false, 'coverage' => 0.8];
        self::assertSame($model, FatigueLearning::annotate($model, $learned));
        // The account's own calibration still gives its range.
        $learned['warnings']['calibrated'] = ['axis' => 'time', 'bias' => 0.0, 'lo' => 0.0, 'hi' => 0.0];
        self::assertSame(['in' => 10, 'lo' => 10, 'hi' => 10], FatigueLearning::annotate($model, $learned)['ads'][0]['warn']);
    }

    /** @return array<string, array{0: string, 1: int, 2: int}> */
    public static function accounts(): array
    {
        // Simulated accounts (tuning seeds): one whose pooled prior changes nothing the gate reads, one whose
        // prior catches 5 fewer falls.
        return [
            'unchanged' => ['fast', 425242, 120],
            'fewer caught' => ['exposure', 427242, 120],
        ];
    }

    /** @dataProvider accounts */
    public function testAPriorIsUsedOnlyWhereThePairedGateAcceptsIt(string $kind, int $seed, int $days): void
    {
        $account = FatigueSimulator::account($kind, $seed);
        $learned = FatigueLearner::learn(FatigueEvaluation::history($account, $days), $account['target']);
        self::assertSame(FatigueLearner::VERSION, $learned['version']);
        self::assertNotNull($learned['prior']['estimate']);
        self::assertSame(1, $learned['prior']['accounts'], 'alone: no other account to pool with');
        $gate = $learned['prior']['gate'];
        self::assertSame($gate['accepted'], $learned['prior']['used']);
        self::assertFalse($learned['prior']['used']);
        self::assertArrayNotHasKey('prior', FatigueLearning::options($learned));
        // The paired sums are the two records' differences.
        $was = $learned['default_record'];
        $now = $learned['prior']['record'];
        self::assertSame((float) ($now['caught'] - $was['caught']), $gate['catches'][0]);
        self::assertSame((float) ($now['false_alarms'] - $was['false_alarms']), $gate['false_alarms'][0]);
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

    public function testLearningAloneIsConcludingWithOnlyItsOwnObservationAndAPoolCountsEveryAccount(): void
    {
        $a = FatigueSimulator::account('slow', 426243);
        $b = FatigueSimulator::account('weekday', 428243);
        $c = FatigueSimulator::account('few', 430242);
        $seenA = FatigueLearner::observe(FatigueEvaluation::history($a, 60), $a['target']);
        self::assertSame(
            FatigueLearner::learn(FatigueEvaluation::history($a, 60), $a['target']),
            FatigueLearner::conclude($seenA, [], 'self')
        );
        $pool = [
            'b' => FatigueLearner::observe(FatigueEvaluation::history($b, 60), $b['target'])['observation'],
            'c' => FatigueLearner::observe(FatigueEvaluation::history($c, 60), $c['target'])['observation'],
        ];
        self::assertNull($pool['c']['raw'], 'too few samples: nothing to pool');
        $pooled = FatigueLearner::conclude($seenA, $pool, 'a');
        self::assertSame(2, $pooled['prior']['accounts'], 'a and b: c has no estimate');
        self::assertSame($seenA['observation'], $pooled['observation']);
        self::assertArrayHasKey('pool', $pooled['warnings'], 'the pool\'s check is recorded');
        self::assertArrayNotHasKey('pooled', $pooled['warnings'], 'nothing of it is a range to apply');
        if ($pooled['warnings']['pool'] !== null) {
            $withForecasts = count(array_filter(
                [$seenA['observation'], ...array_values($pool)],
                static fn (array $o): bool => $o['forecasts'] !== []
            ));
            self::assertSame($withForecasts, $pooled['warnings']['pool']['accounts'], 'the accounts with a graded forecast');
        }
    }

    private static function learned(string $basis, bool $held, bool $used): array
    {
        return [
            'version' => FatigueLearner::VERSION, 'basis' => $basis,
            'fall' => ['chance' => 0.8, 'week' => -0.03, 'held' => $held, 'step' => 7, 'default_step' => 3],
            'prior' => ['used' => $used, 'from' => 'default', 'samples' => 40,
                'estimate' => ['tau' => 0.02, 'phi' => 2.5, 'phiWeight' => 10.0, 'weekday' => array_fill(0, 7, 0.0)],
                'record' => null],
            'warnings' => ['graded' => 0, 'model_covered' => 0, 'checked' => 0, 'checked_covered' => 0, 'calibrated' => null,
                'pool' => null],
        ];
    }
}
