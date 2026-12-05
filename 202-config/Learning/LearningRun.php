<?php

declare(strict_types=1);

namespace Prosper202\Learning;

/**
 * Learn one setting for one subject of one account and record what came
 * of it: learn() answering null is thin (the default stands); a candidate
 * is backtested and PairedGate decides learned or default; a learner that
 * throws is failed, checked again after a backoff, and keeps the last
 * accepted value only while Resolution::STALE_DAYS allow. A row an expert
 * holds is never changed.
 */
final class LearningRun
{
    /** Days after a check before the subject is checked again. */
    public const int REFRESH_DAYS = 7;

    /** Hours before the next check after the 1st, 2nd, 3rd and every later failure in a row. */
    public const array BACKOFF_HOURS = [1, 6, 24, 72];

    public const string HELD = 'held';
    public const string OUT_OF_TIME = 'out_of_time';

    public function __construct(private readonly LearnedRowWriter $store)
    {
    }

    /** Seconds to wait after the given number of failures in a row (at least 1). */
    public static function backoffSeconds(int $failures): int
    {
        if ($failures < 1) {
            throw new \InvalidArgumentException("A backoff follows at least one failure, got {$failures}");
        }

        return self::BACKOFF_HOURS[min($failures, count(self::BACKOFF_HOURS)) - 1] * 3600;
    }

    /**
     * @return string the status written (LearnedStatus), HELD when the row is
     *   held, or OUT_OF_TIME when the learner ran out of time (nothing written)
     */
    public function subject(LearningContext $ctx, LearnedSetting $setting, Subject $subject): string
    {
        $now = $ctx->now->getTimestamp();
        $key = $setting->key();
        $version = $setting->version();
        $default = $setting->expertDefault($subject);
        LearnedRow::encode($default);

        $outcome = null;
        try {
            $candidate = $setting->learn($ctx, $subject);
            if ($candidate === null) {
                $outcome = ['status' => LearnedStatus::THIN];
            } else {
                self::checkShape($candidate->value, $default, $key);
                LearnedRow::encode($candidate->value);
                $evidence = ['count' => $candidate->evidenceCount] + $candidate->evidence;
                LearnedRow::encode($evidence);
                $backtest = $setting->backtest($ctx, $subject, $candidate);
                $verdict = PairedGate::judge($backtest);
                $outcome = [
                    'status' => $verdict->accepted ? LearnedStatus::LEARNED : LearnedStatus::DEFAULT,
                    'value' => $verdict->accepted ? $candidate->value : null,
                    'evidence' => $evidence,
                    'verdict' => self::verdictJson($verdict, $backtest),
                ];
            }
        } catch (LearningOutOfTime) {
            return self::OUT_OF_TIME;
        } catch (\Throwable $e) {
            error_log("p202 learning: {$key} for {$subject->kind} {$subject->id} of account {$ctx->userId} failed: "
                . get_class($e) . ': ' . $e->getMessage());
            $outcome = ['status' => LearnedStatus::FAILED, 'reason' => get_class($e) . ': ' . $e->getMessage()];
        }

        $written = $this->store->recordOutcome($ctx->userId, $key, $subject, $now,
            static function (?LearnedRow $prev) use ($ctx, $key, $subject, $version, $default, $now, $outcome): LearnedRow {
                if ($outcome['status'] === LearnedStatus::FAILED) {
                    $failures = ($prev?->failures ?? 0) + 1;
                    $keep = $prev !== null && Resolution::usesLearned($prev, $version, $now);

                    return new LearnedRow(
                        $ctx->userId, $key, $subject, $version, LearnedStatus::FAILED,
                        $keep ? $prev->value : null,
                        $default,
                        $keep ? $prev->evidence : null,
                        $keep ? $prev->verdict : null,
                        $outcome['reason'],
                        $now,
                        $keep ? $prev->fittedAt : null,
                        $failures,
                        $now + self::backoffSeconds($failures),
                    );
                }
                $learned = $outcome['status'] === LearnedStatus::LEARNED;

                return new LearnedRow(
                    $ctx->userId, $key, $subject, $version, $outcome['status'],
                    $outcome['value'] ?? null,
                    $default,
                    $outcome['evidence'] ?? null,
                    $outcome['verdict'] ?? null,
                    null,
                    $now,
                    $learned ? $now : null,
                    0,
                    $now + self::REFRESH_DAYS * 86400,
                );
            });

        return $written ? $outcome['status'] : self::HELD;
    }

    /**
     * A learned value has the default's shape: the same top-level keys.
     *
     * @param array<string, mixed> $value
     * @param array<string, mixed> $default
     */
    private static function checkShape(array $value, array $default, string $key): void
    {
        $have = array_map('strval', array_keys($value));
        $want = array_map('strval', array_keys($default));
        sort($have);
        sort($want);
        if ($have !== $want) {
            throw new \UnexpectedValueException("The value learned for {$key} has the fields [" . implode(', ', $have)
                . '], not the expert default\'s [' . implode(', ', $want) . ']');
        }
    }

    /** @return array<string, mixed> */
    private static function verdictJson(GateVerdict $v, Backtest $b): array
    {
        $n = $b->units();

        return [
            'accepted' => $v->accepted,
            'units' => $v->units,
            'unit' => $b->unit,
            'metric' => $b->metric,
            'mean_gain' => $v->meanGain,
            'standard_error' => $v->standardError,
            'loss_default' => $n > 0 ? array_sum($b->lossDefault) / $n : null,
            'loss_learned' => $n > 0 ? array_sum($b->lossLearned) / $n : null,
            'reason' => $v->reason,
        ];
    }
}
