<?php

namespace Prosper202\OrderAttribution\Orders;

defined('ABSPATH') || exit;

/** The one rule that decides which ad gets an order. */
final class Credit
{
    /**
     * The last proven ad click (is_ad 2) at or before the order and no older than the window; only when there is
     * none, the last arrival that could be an ad (is_ad 1). Both ends of the window count. Of two arrivals in one
     * second the one stored later (the higher touch_id) is the later one.
     *
     * @param array<int, array<string, mixed>> $touches rows with touch_id, touched_gmt ('Y-m-d H:i:s', UTC) and is_ad, in any order
     * @return array{ad_touch_id: int, last_touch_id: int, first_touch_id: int} 0 where there is none
     */
    public static function pick(array $touches, int $orderTime, int $windowDays): array
    {
        $ad = $maybe = $last = $first = null;
        foreach ($touches as $touch) {
            $at = strtotime($touch['touched_gmt'] . ' UTC');
            if ($at === false || $at > $orderTime || $at < $orderTime - $windowDays * 86400) {
                continue;
            }
            $place = array($at, (int) $touch['touch_id']);
            $kind = (int) $touch['is_ad'];
            if ($kind === 2 && ($ad === null || $place > $ad)) {
                $ad = $place;
            }
            if ($kind === 1 && ($maybe === null || $place > $maybe)) {
                $maybe = $place;
            }
            if ($last === null || $place > $last) {
                $last = $place;
            }
            if ($first === null || $place < $first) {
                $first = $place;
            }
        }
        $ad = $ad ?? $maybe;
        return array(
            'ad_touch_id' => $ad[1] ?? 0,
            'last_touch_id' => $last[1] ?? 0,
            'first_touch_id' => $first[1] ?? 0,
        );
    }
}
