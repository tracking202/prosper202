<?php

namespace Prosper202\OrderAttribution\Capture;

defined('ABSPATH') || exit;

/**
 * Whether this store's tag manager ever brings a banner. Until that is known a click waits until a page has been open ten
 * seconds, and a visit of short pages is lost. So the store learns it, for each time zone by itself, since a banner may be
 * for some countries only: from many visitors whose pages were open that long and stayed without one. One banner seen by
 * anybody ends it, for everywhere and for long.
 *
 * Anybody can send either. A banner that is not there only makes clicks wait. For the other the store counts networks as
 * it sees them itself, on several days.
 */
final class TagManager
{
    /** How many networks a time zone takes, and on how many days. */
    const VISITORS = 20;
    const DAYS = 3;
    /** For how long one banner seen keeps the store from learning. */
    const OFF_SECONDS = 90 * DAY_IN_SECONDS;
    const ZONES_MAX = 60;

    /** The option with what was learned, since when, and when a click last had to wait for it. */
    const LEARNED = 'prosper202_oa_no_banner';
    /** The option that says when a banner was last seen in a page. Its own, so that two requests at once cannot undo it. */
    const SEEN = 'prosper202_oa_banner_in_page';

    /** Whether a click from this time zone need not wait the ten seconds. Notes that one asked. */
    public static function isFree(string $zone): bool
    {
        $known = self::learned();
        if ((int) $known['at'] < time() - DAY_IN_SECONDS) {
            $known['at'] = time();
            update_option(self::LEARNED, $known, false);
        }
        return self::seenAt() === 0 && self::isLearned($known['zones'][$zone] ?? array());
    }

    /** Notes a click whose page was open ten seconds, had a tag manager and showed no banner. */
    public static function noteNone(string $zone): void
    {
        $from = self::seenAt() === 0 && self::isZone($zone) ? Visit::network() : '';
        $known = self::learned();
        $of = $known['zones'][$zone] ?? array('from' => array(), 'days' => array());
        if ($from === '' || self::isLearned($of) || !isset($known['zones'][$zone]) && count($known['zones']) >= self::ZONES_MAX) {
            return;
        }
        $was = $of;
        $of['from'] = array_slice(array_values(array_unique(array_merge($of['from'], array($from)))), 0, self::VISITORS);
        $of['days'] = array_slice(array_values(array_unique(array_merge($of['days'], array(intdiv(time(), DAY_IN_SECONDS))))), 0, self::DAYS);
        if ($of !== $was) {
            $known['zones'][$zone] = $of;
            update_option(self::LEARNED, $known, false);
        }
    }

    /** Notes a banner somebody was shown, or a banner plugin, whose place a tag's banner may take. */
    public static function noteBanner(): void
    {
        if ((int) get_option(self::SEEN, 0) < time() - DAY_IN_SECONDS) {
            update_option(self::SEEN, time(), false);
        }
    }

    /**
     * For the owner: whether clicks had to wait for a tag manager of late, when a banner was last seen, the time zones
     * learned, and how far the next one is.
     *
     * @return array{waits: bool, seen: int, zones: string[], next: string, visitors: int, days: int}
     */
    public static function report(): array
    {
        $known = self::learned();
        $next = '';
        $most = array('from' => array(), 'days' => array());
        $zones = array();
        foreach ($known['zones'] as $zone => $of) {
            if (self::isLearned($of)) {
                $zones[] = (string) $zone;
            } elseif (count($of['from']) > count($most['from'])) {
                $next = (string) $zone;
                $most = $of;
            }
        }
        return array('waits' => (int) $known['at'] > time() - 7 * DAY_IN_SECONDS, 'seen' => self::seenAt(), 'zones' => $zones, 'next' => $next, 'visitors' => count($most['from']), 'days' => count($most['days']));
    }

    private static function isLearned(array $of): bool
    {
        return count($of['from'] ?? array()) >= self::VISITORS && count($of['days'] ?? array()) >= self::DAYS;
    }

    /** When a banner was last seen, or 0 once that is so long ago that it no longer counts. */
    private static function seenAt(): int
    {
        $at = (int) get_option(self::SEEN, 0);
        return $at > time() - self::OFF_SECONDS ? $at : 0;
    }

    /** What was learned since the last banner. */
    private static function learned(): array
    {
        $known = (array) get_option(self::LEARNED, array()) + array('since' => time(), 'at' => 0, 'zones' => array());
        return (int) get_option(self::SEEN, 0) >= (int) $known['since'] ? array('since' => time(), 'zones' => array()) + $known : $known;
    }

    /** Of a place. Browsers that hide theirs all say UTC. */
    private static function isZone(string $zone): bool
    {
        return strpos($zone, '/') !== false && strpos($zone, 'Etc/') !== 0 && in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true);
    }
}
