<?php

declare(strict_types=1);

namespace Prosper202\Report\Fatigue\Learning;

use Prosper202\Report\Fatigue\FatigueModel;

/**
 * The fatigue model as it would have read each past day: for every day of
 * a span, the account's ads over the 30 days before it (the report's default
 * window), read by FatigueModel::reads(). What each fitted ad's read said is
 * kept, packed, for FatigueGrader to grade against what then happened.
 *
 * A read costs about 2.3 ms an ad, so the replay is bounded by ad-reads
 * (an ad read on one day): past the bound, only the newest days are
 * replayed. The bound, not a clock, decides, so a replay is the same on
 * every run.
 */
final class FatigueReplay
{
    /** Days each read covers: the report's default window. */
    public const int WINDOW = 30;

    /** The packed read of one ad on one day, by position. */
    public const int P = 0;      // chance its own rate is falling
    public const int W = 1;      // its own change per week
    public const int B = 2;      // its whole rate's slope a day (the crossing's)
    public const int SE = 3;     // that slope's error
    public const int CPA = 4;    // cost per sale now, or -1 for none
    public const int CROSS = 5;  // days to the target (INF beyond the horizon), or -1 for none
    public const int IMPR_WIN = 6; // mean exposures a day over the trend's window
    public const int IMPR_7 = 7; // mean exposures a day over its last 7 days
    public const int RATE = 8;   // its rate now (the fit's)
    public const int PHI = 9;    // the fit's dispersion
    public const int DF = 10;    // the days' worth of weight it was read from
    public const int OWN_SE = 11; // its own change's error, a day

    private function __construct()
    {
    }

    /**
     * @param array{ads: list<array{name: string, has_conv?: bool, days: list<array<string, int|float>>}>,
     *   has_spend: bool, has_conv: bool, first: int, last: int} $history every day of the span, each ad's in order
     * @param int $from the first day to replay, $to the last
     * @param int $maxAdReads the most ad-reads to spend; the newest days are kept
     * @param array<string, mixed> $prior FatigueModel::analyze()'s `prior` option the reads are made with
     * @return array{days: array<int, array<string, list<float>>>, from: int, to: int, ad_reads: int, cut: bool}
     */
    public static function run(
        array $history,
        ?float $target,
        int $from,
        int $to,
        int $maxAdReads,
        array $prior = []
    ): array
    {
        if ($to < $from) {
            return ['days' => [], 'from' => $from, 'to' => $to, 'ad_reads' => 0, 'cut' => false];
        }
        // Each ad's days by day number, and the span it ran.
        $byDay = [];
        $span = [];
        foreach ($history['ads'] as $k => $ad) {
            foreach ($ad['days'] as $r) {
                $byDay[$k][$r['d']] = $r;
            }
            if (isset($byDay[$k])) {
                $span[$k] = [array_key_first($byDay[$k]), array_key_last($byDay[$k])];
            }
        }
        // The days the bound allows, newest first.
        $start = $to + 1;
        $cost = 0;
        $cut = false;
        for ($d = $to; $d >= $from; $d--) {
            $n = 0;
            foreach ($span as [$lo, $hi]) {
                $n += $lo <= $d && $hi > $d - self::WINDOW ? 1 : 0;
            }
            if ($cost + $n > $maxAdReads) {
                $cut = true;
                break;
            }
            $cost += $n;
            $start = $d;
        }
        $out = [];
        for ($d = $start; $d <= $to; $d++) {
            $out[$d] = self::readDay($history, $byDay, $span, $d, $target, $prior);
        }

        return ['days' => $out, 'from' => $start, 'to' => $to, 'ad_reads' => $cost, 'cut' => $cut];
    }

    /**
     * @param array<string, mixed> $history
     * @param array<int, array<int, array<string, int|float>>> $byDay
     * @param array<int, array{0: int, 1: int}> $span
     * @param array<string, mixed> $prior
     * @return array<string, list<float>>
     */
    private static function readDay(
        array $history,
        array $byDay,
        array $span,
        int $d,
        ?float $target,
        array $prior
    ): array
    {
        $ads = [];
        $first = PHP_INT_MAX;
        $last = PHP_INT_MIN;
        foreach ($span as $k => [$lo, $hi]) {
            if ($lo > $d || $hi <= $d - self::WINDOW) {
                continue;
            }
            $rows = [];
            for ($t = max($lo, $d - self::WINDOW + 1); $t <= min($hi, $d); $t++) {
                if (isset($byDay[$k][$t])) {
                    $rows[] = $byDay[$k][$t];
                }
            }
            if ($rows === []) {
                continue;
            }
            $first = min($first, $rows[0]['d']);
            $last = max($last, $rows[count($rows) - 1]['d']);
            $ad = $history['ads'][$k];
            $ads[] = ['name' => $ad['name'], 'days' => $rows] + (isset($ad['has_conv']) ? ['has_conv' => $ad['has_conv']] : []);
        }
        if ($ads === []) {
            return [];
        }
        $reads = FatigueModel::reads(
            ['ads' => $ads, 'has_spend' => $history['has_spend'], 'has_conv' => $history['has_conv'],
                'first' => $first, 'last' => $last],
            ['target' => $target] + ($prior === [] ? [] : ['prior' => $prior])
        );
        $out = [];
        foreach ($reads['ads'] as $a) {
            if (!isset($a['own'], $a['fit']) || $a['last'] !== $d) {
                continue;
            }
            $winImpr = 0.0;
            foreach ($a['win'] as $r) {
                $winImpr += $r['impr'];
            }
            $cross = $a['crossIn'];
            $out[$a['name']] = [
                (float) $a['own']['pDown'],
                (float) $a['own']['week'],
                (float) $a['fit']['b'],
                (float) $a['fit']['se'],
                $a['cpaNow'] === null || !is_finite((float) $a['cpaNow']) ? -1.0 : (float) $a['cpaNow'],
                $cross === null ? -1.0 : (float) $cross,
                $winImpr / max(1, count($a['win'])),
                (float) $a['impr7'] / max(1, count(array_filter(
                    $a['win'],
                    static fn (array $r): bool => $r['d'] > $d - 7
                ))),
                (float) $a['ctrNow'],
                (float) $a['fit']['phi'],
                (float) $a['fit']['df'],
                (float) $a['own']['se'],
            ];
        }

        return $out;
    }
}
