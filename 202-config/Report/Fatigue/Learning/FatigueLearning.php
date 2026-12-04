<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

/**
 * What FatigueLearner learned, applied to a read: the account's bar for a
 * flag as FatigueModel::analyze()'s `fall` option (only when it was held,
 * FatigueThresholds), its prior as the `prior` option (only when it
 * passed FatiguePairedGate on the account's own replay, FatigueInstallPool),
 * and each ad's calibrated crossing range (`warn`: FatigueWarnings, or the
 * install's pooled calibration) beside the model's own.
 */
final class FatigueLearning
{
    private function __construct()
    {
    }

    /**
     * @param ?array<string, mixed> $learned FatigueLearner::conclude()'s answer, or null for none
     * @return array<string, mixed> analyze() options
     */
    public static function options(?array $learned): array
    {
        if ($learned === null || ($learned['basis'] ?? null) !== 'account') {
            return [];
        }
        $out = [];
        if ($learned['fall']['held'] === true) {
            $out['fall'] = ['chance' => (float) $learned['fall']['chance'], 'week' => (float) $learned['fall']['week']];
        }
        if ($learned['prior']['used'] === true) {
            $out['prior'] = $learned['prior']['estimate'];
        }

        return $out;
    }

    /**
     * analyze()'s answer with each ad's calibrated range (`warn`) where the
     * account's forecasts are calibrated, or else the model's own range
     * widened by the install's pooled calibration where that holds.
     *
     * @param array<string, mixed> $model
     * @param ?array<string, mixed> $learned
     * @return array<string, mixed>
     */
    public static function annotate(array $model, ?array $learned): array
    {
        $cal = $learned['warnings']['calibrated'] ?? null;
        $pooled = $learned['warnings']['pooled'] ?? null;
        if ($cal === null && $pooled === null) {
            return $model;
        }
        foreach ($model['ads'] as $i => $a) {
            if (!isset($a['fit']) || !is_int($a['crossIn'] ?? null) || $a['crossIn'] < 1) {
                continue;
            }
            if ($cal === null) {
                $model['ads'][$i]['warn'] = FatigueInstallPool::widen(
                    $a['crossIn'],
                    $a['crossLo'],
                    $a['crossHi'],
                    (float) $pooled['q'],
                    $pooled['open'] === true
                );
                continue;
            }
            $win = $a['win'];
            $winImpr = 0.0;
            $n7 = 0;
            foreach ($win as $r) {
                $winImpr += $r['impr'];
                $n7 += $r['d'] > $a['last'] - 7 ? 1 : 0;
            }
            $model['ads'][$i]['warn'] = FatigueWarnings::range(
                $a['crossIn'],
                $winImpr / max(1, count($win)),
                (float) $a['impr7'] / max(1, $n7),
                $cal
            );
        }

        return $model;
    }
}
