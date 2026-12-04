<?php

declare(strict_types=1);

namespace Tests\Report\Fatigue\Learning;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\FatigueModel;
use Prosper202\Report\Fatigue\Learning\FatigueReplay;

final class FatigueReplayTest extends TestCase
{
    public function testEachDayIsReadAsTheReportReadItThatDay(): void
    {
        $account = FatigueSimulator::account('few', 7101);
        $history = FatigueEvaluation::history($account, 60);
        $to = $history['last'];
        $replay = FatigueReplay::run($history, $account['target'], $to - 9, $to, 100000);
        self::assertFalse($replay['cut']);
        self::assertSame(range($to - 9, $to), array_keys($replay['days']));
        $day = $to - 4;
        $window = FatigueEvaluation::window($account, $day, $history['first']);
        $reads = FatigueModel::reads($window, ['target' => $account['target']]);
        $checked = 0;
        foreach ($reads['ads'] as $a) {
            if (!isset($a['own'], $a['fit']) || $a['last'] !== $day) {
                self::assertArrayNotHasKey($a['name'], $replay['days'][$day]);
                continue;
            }
            $packed = $replay['days'][$day][$a['name']];
            self::assertSame((float) $a['own']['pDown'], $packed[FatigueReplay::P]);
            self::assertSame((float) $a['own']['week'], $packed[FatigueReplay::W]);
            self::assertSame((float) $a['fit']['b'], $packed[FatigueReplay::B]);
            self::assertSame((float) $a['fit']['phi'], $packed[FatigueReplay::PHI]);
            $checked++;
        }
        self::assertGreaterThan(0, $checked);
    }

    public function testTheBoundKeepsTheNewestDaysAndTheSameReads(): void
    {
        $account = FatigueSimulator::account('few', 7101);
        $history = FatigueEvaluation::history($account, 60);
        $to = $history['last'];
        $whole = FatigueReplay::run($history, $account['target'], $to - 19, $to, 100000);
        $perDay = intdiv($whole['ad_reads'], 20);
        $cut = FatigueReplay::run($history, $account['target'], $to - 19, $to, $whole['ad_reads'] - 2 * $perDay - 1);
        self::assertTrue($cut['cut']);
        self::assertGreaterThan($to - 19, $cut['from']);
        self::assertLessThanOrEqual($whole['ad_reads'] - 2 * $perDay - 1, $cut['ad_reads']);
        foreach ($cut['days'] as $d => $reads) {
            self::assertSame($whole['days'][$d], $reads, "day $d");
        }
        self::assertSame(['days' => [], 'from' => 5, 'to' => 4, 'ad_reads' => 0, 'cut' => false], FatigueReplay::run($history, 1.0, 5, 4, 10));
    }

    public function testTheHoursEachDayShowedAtReachTheModel(): void
    {
        // Every ad known by the hour, one moved to hours that click 30% less half way: the replay reads
        // its days with their hours, as the model reads them, and the moved ad's trend is not its move.
        $account = FatigueSimulator::account('baseline', 7101);
        $history = FatigueEvaluation::history($account, 60);
        $to = $history['last'];
        $live = array_key_first(array_filter($history['ads'], static fn (array $ad): bool => end($ad['days'])['d'] === $to
            && count($ad['days']) >= FatigueReplay::WINDOW));
        $moved = $history['ads'][$live]['name'];
        $byHour = $history;
        foreach ($byHour['ads'] as $k => $ad) {
            foreach ($ad['days'] as $j => $r) {
                $later = $k === $live && $r['d'] > $to - 10;
                $byHour['ads'][$k]['days'][$j]['mix'] = $later ? 0.014 : 0.02;
                if ($later) {
                    $byHour['ads'][$k]['days'][$j]['clicks'] = (int) round($r['clicks'] * 0.7);
                }
            }
        }
        $byDays = $byHour;
        foreach ($byDays['ads'] as $k => $ad) {
            foreach ($ad['days'] as $j => $r) {
                unset($byDays['ads'][$k]['days'][$j]['mix']);
            }
        }
        $hours = FatigueReplay::run($byHour, $account['target'], $to, $to, 1000)['days'][$to][$moved];
        $days = FatigueReplay::run($byDays, $account['target'], $to, $to, 1000)['days'][$to][$moved];
        $window = ['ads' => [], 'has_spend' => $byHour['has_spend'], 'has_conv' => $byHour['has_conv'],
            'first' => max($history['first'], $to - FatigueReplay::WINDOW + 1), 'last' => $to];
        foreach ($byHour['ads'] as $ad) {
            $rows = array_values(array_filter($ad['days'], static fn (array $r): bool => $r['d'] > $to - FatigueReplay::WINDOW));
            if ($rows !== []) {
                $window['ads'][] = ['name' => $ad['name'], 'days' => $rows];
            }
        }
        $read = array_column(FatigueModel::reads($window, ['target' => $account['target']])['ads'], null, 'name')[$moved];
        self::assertSame((float) $read['fit']['b'], $hours[FatigueReplay::B]);
        self::assertLessThan($hours[FatigueReplay::B], $days[FatigueReplay::B], 'read by its days, the move reads as a fall');
    }

    public function testAPriorChangesTheReads(): void
    {
        $account = FatigueSimulator::account('few', 7101);
        $history = FatigueEvaluation::history($account, 60);
        $to = $history['last'];
        $plain = FatigueReplay::run($history, $account['target'], $to, $to, 1000);
        $wider = FatigueReplay::run($history, $account['target'], $to, $to, 1000, ['phi' => 8.0, 'phiWeight' => 30]);
        self::assertSame(array_keys($plain['days'][$to]), array_keys($wider['days'][$to]));
        foreach ($plain['days'][$to] as $name => $read) {
            self::assertGreaterThan($read[FatigueReplay::SE], $wider['days'][$to][$name][FatigueReplay::SE], $name);
        }
    }
}
