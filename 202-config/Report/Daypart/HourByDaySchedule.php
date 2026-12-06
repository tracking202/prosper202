<?php

declare(strict_types=1);

namespace Prosper202\Report\Daypart;

use Prosper202\Report\TsvCell;

/**
 * A fitted schedule as text to paste into each ad platform: Google Ads'
 * ad schedule (day, from, to, bid adjustment), Microsoft Advertising's
 * (hours and minutes, the adjustment as a whole percent), and the on-hours
 * Meta and TikTok take, which have no bid adjustments. One row for every
 * day is written out for each of the seven. Hours the model did not judge
 * (no exposure in the window) are left out like hours switched off. Nothing
 * here reaches a platform; the person pastes it.
 */
final class HourByDaySchedule
{
    public const array DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    /** @param list<list<array{from: int, to: int, off: bool, idle?: bool, adj: ?float}>> $schedule */
    public static function googleAds(array $schedule): string
    {
        $lines = [];
        foreach (self::byDay($schedule) as [$day, $blocks]) {
            foreach ($blocks as $b) {
                if (self::runs($b)) {
                    $lines[] = TsvCell::line([$day, self::clock($b['from']), self::clock($b['to']), self::percent((float) $b['adj'])]);
                }
            }
        }

        return TsvCell::line(['Day', 'From', 'To', 'Bid adjustment']) . "\n" . implode("\n", $lines);
    }

    /** @param list<list<array{from: int, to: int, off: bool, idle?: bool, adj: ?float}>> $schedule */
    public static function microsoftAds(array $schedule): string
    {
        $lines = [TsvCell::line(['Target', 'From Hour', 'From Minute', 'To Hour', 'To Minute', 'Bid Adjustment'])];
        foreach (self::byDay($schedule) as [$day, $blocks]) {
            foreach ($blocks as $b) {
                if (self::runs($b)) {
                    $lines[] = TsvCell::line([$day, $b['from'], 0, $b['to'], 0, (int) HourByDayModel::jsRound((float) $b['adj'] * 100)]);
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * The hours to run each day, neighbouring running blocks joined, for
     * platforms that take on and off hours only (Meta, TikTok).
     *
     * @param list<list<array{from: int, to: int, off: bool, idle?: bool, adj: ?float}>> $schedule
     */
    public static function onHours(array $schedule): string
    {
        $lines = [];
        foreach ($schedule as $d => $blocks) {
            $on = [];
            foreach ($blocks as $b) {
                if (!self::runs($b)) {
                    continue;
                }
                $l = count($on) - 1;
                if ($l >= 0 && $on[$l]['to'] === $b['from']) {
                    $on[$l]['to'] = $b['to'];
                } else {
                    $on[] = ['from' => $b['from'], 'to' => $b['to']];
                }
            }
            $text = match (true) {
                $on === [] => 'off all day',
                count($on) === 1 && $on[0]['from'] === 0 && $on[0]['to'] === 24 => 'all day',
                default => implode(', ', array_map(static fn (array $x): string => self::clock($x['from']) . ' to ' . self::clock($x['to']), $on)),
            };
            $lines[] = self::dayName(count($schedule), $d) . ": $text";
        }

        return implode("\n", $lines);
    }

    /**
     * Whether a block is pasted as running: not switched off, and not hours
     * the model did not judge (no exposure), which a schedule never turns on.
     *
     * @param array{off: bool, idle?: bool} $b
     */
    public static function runs(array $b): bool
    {
        return !$b['off'] && !($b['idle'] ?? false);
    }

    public static function dayName(int $rows, int $d): string
    {
        return $rows === 1 ? 'Every day' : self::DAYS[$d];
    }

    public static function clock(int $h): string
    {
        return match (true) {
            $h === 0, $h === 24 => '12:00 AM',
            $h === 12 => '12:00 PM',
            $h < 12 => "$h:00 AM",
            default => ($h - 12) . ':00 PM',
        };
    }

    /** "+15%", "-20%", "0%": an ASCII minus, so the text pastes as a number. */
    public static function percent(float $adj): string
    {
        $sign = $adj > 0 ? '+' : ($adj < 0 ? '-' : '');

        return $sign . (int) HourByDayModel::jsRound(abs($adj) * 100) . '%';
    }

    /**
     * @param list<list<array{from: int, to: int, off: bool, idle?: bool, adj: ?float}>> $schedule
     * @return list<array{0: string, 1: list<array{from: int, to: int, off: bool, idle?: bool, adj: ?float}>}>
     */
    private static function byDay(array $schedule): array
    {
        if (count($schedule) === 1) {
            return array_map(static fn (string $day): array => [$day, $schedule[0]], self::DAYS);
        }
        $out = [];
        foreach ($schedule as $d => $blocks) {
            $out[] = [self::DAYS[$d], $blocks];
        }

        return $out;
    }
}
