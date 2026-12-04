<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

use Prosper202\Report\Fatigue\FatigueModel;

/**
 * What an account's own history, and the install's other accounts, teach
 * the fatigue report, learned on the day it is first read rather than
 * months later.
 *
 * observe() replays the model over the account's past days as it reads now
 * (FatigueReplay), labels each day by what then happened to each ad's own
 * counts (FatigueOutcomes) and grades the replay against it
 * (FatigueGrader); it also keeps the account's observation, the part the
 * install's accounts pool: its raw prior estimates
 * (FatigueAccountPrior::raw()) and its graded crossing forecasts
 * (FatigueWarnings::forecasts()).
 *
 * conclude() then sets, from that and the pool's observations:
 *  - the prior: the account's own shrunk toward the install's
 *    (FatigueInstallPool::prior()), used only where the same days replayed
 *    with it pass FatiguePairedGate against the model as it reads now;
 *  - the bar for a flag: FatigueThresholds' held step, used only where it
 *    too passes the paired gate against the model as it reads now;
 *  - the crossing range: the account's own calibration where at least
 *    FatigueWarnings::CHECK_MIN tested forecasts show it holding, else the
 *    model's own range calibrated on the pool (FatigueInstallPool::range())
 *    where that holds.
 *
 * The answer is plain data (JSON-safe once INF is mapped), stored per
 * account by FatigueLearningStore and applied by FatigueLearning.
 */
final class FatigueLearner
{
    /** The answer's shape; a stored answer of another version is learned again. */
    public const int VERSION = 4;

    /** Days of history replayed at most. */
    public const int HISTORY_DAYS = 180;

    /** Ad-reads a learning spends at most, over both replays (about 2.3 ms each, so about 90 s). */
    public const int MAX_AD_READS = 40000;

    /** Days an ad's read needs before the first replayed day. */
    private const int LEAD_IN = 7;

    /** The key learn() files the account's own observation under when it is the pool's only one. */
    private const string SELF = 'self';

    private function __construct()
    {
    }

    /**
     * observe() and conclude() with no other account to pool with.
     *
     * @param array{ads: list<array{name: string, has_conv?: bool, days: list<array<string, int|float>>}>,
     *   has_spend: bool, has_conv: bool, first: int, last: int} $history the account's ads by day, through the
     *   last day whose events are all in
     * @param ?float $target the target cost per sale the forecasts are graded against (null: no forecasts graded)
     * @param int $maxAdReads the ad-reads both replays spend together at most
     * @param ?FatiguePriorSource $start the prior the account's own is shrunk toward (null: FatigueModel's)
     * @return array<string, mixed>
     */
    public static function learn(
        array $history,
        ?float $target,
        int $maxAdReads = self::MAX_AD_READS,
        ?FatiguePriorSource $start = null
    ): array {
        $seen = self::observe($history, $target, $maxAdReads, $start);

        return self::conclude($seen, [self::SELF => $seen['observation']], self::SELF);
    }

    /**
     * The account's replay as the model reads now, graded, and its
     * observation for the install's pool.
     *
     * @param array<string, mixed> $history as learn() takes it
     * @return array{history: array<string, mixed>, target: ?float, start: FatiguePriorSource, max_ad_reads: int,
     *   base: array<string, mixed>, outcomes: array<string, mixed>, grade: array<string, mixed>,
     *   observation: array{raw: ?array<string, mixed>, forecasts: list<array{0: float, 1: float, 2: float}>}}
     */
    public static function observe(
        array $history,
        ?float $target,
        int $maxAdReads = self::MAX_AD_READS,
        ?FatiguePriorSource $start = null
    ): array {
        $start ??= new FatigueDefaultPrior();
        $startPrior = $start instanceof FatigueDefaultPrior ? [] : $start->prior();
        $from = max($history['first'] + self::LEAD_IN, $history['last'] - self::HISTORY_DAYS + 1);
        // Half the reads for the replay as the model reads now, half for the same days read with a learned prior.
        $base = FatigueReplay::run($history, $target, $from, $history['last'], intdiv($maxAdReads, 2), $startPrior);
        $outcomes = FatigueOutcomes::label($history, $base['from'], $base['to']);

        return [
            'history' => $history, 'target' => $target, 'start' => $start, 'max_ad_reads' => $maxAdReads,
            'base' => $base, 'outcomes' => $outcomes,
            'grade' => FatigueGrader::grade($base, $outcomes['labels']),
            'observation' => [
                'raw' => FatigueAccountPrior::raw($history, $base),
                'forecasts' => FatigueWarnings::forecasts($history, $base, $target, $outcomes['extra_variation']),
            ],
        ];
    }

    /**
     * The account's settings from its observe() and the install's pool.
     *
     * @param array<string, mixed> $seen observe()'s answer for the account
     * @param array<array-key, array{raw: ?array<string, mixed>, forecasts: list<array{0: float, 1: float, 2: float}>}> $pool
     *   every pooled account's observation, by account, the account's own under $own
     * @return array<string, mixed>
     */
    public static function conclude(array $seen, array $pool, int|string $own): array
    {
        $pool[$own] = $seen['observation'];
        $history = $seen['history'];
        $target = $seen['target'];
        $base = $seen['base'];
        $labels = $seen['outcomes']['labels'];
        $extra = $seen['outcomes']['extra_variation'];
        $baseGrade = $seen['grade'];
        $default = FatigueGrader::DEFAULT_STEP;
        $baseUnits = FatigueGrader::unitsAt($baseGrade, $default);
        $startPrior = $seen['start'] instanceof FatigueDefaultPrior ? FatigueModel::prior([]) : $seen['start']->prior();

        $replay = $base;
        $grade = $baseGrade;
        $pooled = FatigueInstallPool::prior(
            array_map(static fn (array $o): ?array => $o['raw'], $pool),
            $own,
            $startPrior
        );
        $priorUsed = false;
        $priorRecord = null;
        $priorGate = null;
        $altReads = 0;
        if ($pooled !== null) {
            $alt = FatigueReplay::run($history, $target, $base['from'], $base['to'], $base['ad_reads'], $pooled['prior']);
            $altReads = $alt['ad_reads'];
            $altGrade = FatigueGrader::grade($alt, $labels);
            $priorRecord = FatigueGrader::at($altGrade, $default);
            $priorGate = FatiguePairedGate::judge($baseUnits, FatigueGrader::unitsAt($altGrade, $default));
            if ($priorGate['accepted']) {
                $priorUsed = true;
                $replay = $alt;
                $grade = $altGrade;
            }
        }

        $bar = FatigueThresholds::choose($grade);
        $barGate = null;
        $barUsed = false;
        if ($bar['held'] && $bar['step'] !== $default) {
            $barGate = FatiguePairedGate::judge($baseUnits, FatigueGrader::unitsAt($grade, $bar['step']));
            $barUsed = $barGate['accepted'];
        }
        $step = $barUsed ? $bar['step'] : $default;
        [$chance, $week] = FatigueGrader::PATH[$step];

        $warn = FatigueWarnings::fit($history, $replay, $target, $extra);
        $warn['pooled'] = null;
        $warn['pool'] = null;
        if ($warn['calibrated'] === null && !$priorUsed) {
            // The pool's forecasts were made as the model reads now: they calibrate its range, not one read with a learned prior.
            $range = FatigueInstallPool::range(array_map(static fn (array $o): array => $o['forecasts'], $pool));
            $warn['pool'] = $range;
            if ($range['holds']) {
                $warn['pooled'] = ['q' => $range['q'], 'open' => $range['open'], 'coverage' => FatigueWarnings::COVERAGE];
            }
        }
        $ads = [];
        foreach ($replay['days'] as $reads) {
            foreach ($reads as $name => $_) {
                $ads[$name] = true;
            }
        }

        return [
            'version' => self::VERSION,
            'basis' => $barUsed || $priorUsed ? 'account' : 'default',
            'fall' => ['chance' => $chance, 'week' => $week, 'held' => $barUsed,
                'step' => $step, 'default_step' => $default, 'tested_step' => $bar['step'], 'gate' => $barGate],
            'prior' => [
                'used' => $priorUsed, 'from' => $seen['start']->name(),
                'samples' => $seen['observation']['raw']['samples'] ?? 0,
                'accounts' => $pooled['accounts'] ?? 0, 'credibility' => $pooled['credibility'] ?? null,
                'estimate' => $pooled['prior'] ?? null, 'record' => $priorRecord, 'gate' => $priorGate,
            ],
            'false_alarm_target' => FatigueThresholds::FALSE_ALARM_TARGET,
            'confidence' => FatigueThresholds::CONFIDENCE,
            'record' => FatigueGrader::at($grade, $step) + [
                'false_alarm_upper' => $bar['false_alarm_upper'],
                'graded_days' => $grade['graded_days'],
                'unclear_days' => $grade['unclear_days'],
            ],
            'extra_variation' => $extra,
            'default_record' => FatigueGrader::at($baseGrade, $default),
            'warnings' => $warn,
            'observation' => $seen['observation'],
            'replay' => [
                'from' => $replay['from'], 'to' => $replay['to'], 'ad_reads' => $base['ad_reads'] + $altReads,
                'cut' => $replay['cut'], 'days' => count($replay['days']), 'ads' => count($ads),
            ],
        ];
    }
}
