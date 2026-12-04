<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

/**
 * What an account's own history teaches the fatigue report, learned on the
 * day it is first read rather than months later: the model is replayed over
 * the account's past days (FatigueReplay), every read graded by what then
 * happened to each ad's own counts (FatigueOutcomes, FatigueGrader), and
 * from that record the bar for a flag (FatigueThresholds), whether the
 * learned prior is used, and the range of a crossing forecast
 * (FatigueWarnings) are set for this account.
 *
 * The answer is plain data (JSON-safe once INF is mapped), stored per
 * account by FatigueLearningStore and applied by FatigueLearning.
 */
final class FatigueLearner
{
    /** The answer's shape; a stored answer of another version is learned again. */
    public const int VERSION = 3;

    /** Days of history replayed at most. */
    public const int HISTORY_DAYS = 180;

    /** Ad-reads a learning spends at most, over both replays (about 2.3 ms each, so about 90 s). */
    public const int MAX_AD_READS = 40000;

    /** Days an ad's read needs before the first replayed day. */
    private const int LEAD_IN = 7;

    private function __construct()
    {
    }

    /**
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
        $start ??= new FatigueDefaultPrior();
        $startPrior = $start instanceof FatigueDefaultPrior ? [] : $start->prior();
        $from = max($history['first'] + self::LEAD_IN, $history['last'] - self::HISTORY_DAYS + 1);
        // Half the reads for the replay as the model reads now, half for the same days read with a learned prior.
        $base = FatigueReplay::run($history, $target, $from, $history['last'], intdiv($maxAdReads, 2), $startPrior);
        $outcomes = FatigueOutcomes::label($history, $base['from'], $base['to']);
        $baseGrade = FatigueGrader::grade($base, $outcomes['labels']);
        $replay = $base;
        $grade = $baseGrade;
        $estimate = FatigueAccountPrior::estimate($history, $base, $start);
        $priorUsed = false;
        $priorRecord = null;
        if ($estimate['prior'] !== null) {
            $alt = FatigueReplay::run($history, $target, $base['from'], $base['to'], $base['ad_reads'], $estimate['prior']);
            $altGrade = FatigueGrader::grade($alt, $outcomes['labels']);
            $was = FatigueGrader::at($baseGrade, FatigueGrader::DEFAULT_STEP);
            $now = FatigueGrader::at($altGrade, FatigueGrader::DEFAULT_STEP);
            $priorRecord = $now;
            $priorUsed = self::priorHelps($was, $now);
            if ($priorUsed) {
                $replay = $alt;
                $grade = $altGrade;
            }
        }
        $bar = FatigueThresholds::choose($grade);
        $warn = FatigueWarnings::fit($history, $replay, $target, $outcomes['extra_variation']);
        $ads = [];
        foreach ($replay['days'] as $reads) {
            foreach ($reads as $name => $_) {
                $ads[$name] = true;
            }
        }

        return [
            'version' => self::VERSION,
            'basis' => $bar['held'] || $priorUsed ? 'account' : 'default',
            'fall' => ['chance' => $bar['chance'], 'week' => $bar['week'], 'held' => $bar['held'],
                'step' => $bar['step'], 'default_step' => FatigueGrader::DEFAULT_STEP],
            'prior' => [
                'used' => $priorUsed, 'from' => $estimate['from'], 'samples' => $estimate['samples'],
                'estimate' => $estimate['prior'], 'record' => $priorRecord,
            ],
            'false_alarm_target' => FatigueThresholds::FALSE_ALARM_TARGET,
            'confidence' => FatigueThresholds::CONFIDENCE,
            'record' => $bar['record'] + [
                'false_alarm_upper' => $bar['false_alarm_upper'],
                'graded_days' => $grade['graded_days'],
                'unclear_days' => $grade['unclear_days'],
            ],
            'extra_variation' => $outcomes['extra_variation'],
            'default_record' => FatigueGrader::at($baseGrade, FatigueGrader::DEFAULT_STEP),
            'warnings' => $warn,
            'replay' => [
                'from' => $replay['from'], 'to' => $replay['to'], 'ad_reads' => $base['ad_reads'] * ($priorRecord === null ? 1 : 2),
                'cut' => $replay['cut'], 'days' => count($replay['days']), 'ads' => count($ads),
            ],
        ];
    }

    /**
     * Whether a prior's record may replace the default's, at the default
     * bar: more falls caught with no more false alarms, or as many caught
     * with fewer false alarms. A tie keeps the default.
     *
     * @param array{false_alarms: int, caught: int} $was the default prior's record
     * @param array{false_alarms: int, caught: int} $now the learned prior's
     */
    public static function priorHelps(array $was, array $now): bool
    {
        return ($now['caught'] > $was['caught'] && $now['false_alarms'] <= $was['false_alarms'])
            || ($now['caught'] === $was['caught'] && $now['false_alarms'] < $was['false_alarms']);
    }
}
