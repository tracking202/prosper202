<?php

declare(strict_types=1);

namespace Prosper202\Alerts;

use Prosper202\Click\AdClickIdColumns;
use Prosper202\Click\LatestVisit;
use Prosper202\Database\Connection;

/**
 * A traffic source whose clicks carried an ad platform's click id (gclid,
 * msclkid, fbclid, ttclid, ChatGPT Ads' oppref) and have stopped: auto-tagging
 * turned off, a tracking template or redirect that drops the query, a
 * tracking link rewritten without the parameter. The clicks still arrive and
 * cost the same, but a conversion has no click id to be sent back to the
 * platform with (Setup › Offline Conversions, Destinations), so its bidding
 * runs on conversions it never hears of.
 *
 * What a source is expected to send is its own history: a family of ids
 * carried by at least BASELINE_SHARE of its real clicks in the
 * BASELINE_HOURS before the last RECENT_HOURS. It is alerted when the recent
 * window holds at least MIN_RECENT_CLICKS real clicks and their share with
 * the id has fallen to DROP_FACTOR of the baseline's or below. A source that
 * never carried an id is never alerted (the link checker is for that), and
 * nothing new is stored: the ids are the ones the click path already keeps
 * (202_google).
 *
 * Each window reads at most SAMPLE of the account's latest real clicks in
 * it, so an account with millions of clicks a day costs the same bounded
 * read. The alert is about the account (campaign 0, "all campaigns") and is
 * sent at most once a UTC day while it lasts.
 */
final class ClickIdsMissingDetector implements AlertDetector
{
    public const RECENT_HOURS = 3;
    public const BASELINE_HOURS = 24;
    public const SAMPLE = 20000;
    public const MIN_BASELINE_CLICKS = 50;
    public const BASELINE_SHARE = 0.8;
    public const MIN_RECENT_CLICKS = 20;
    public const DROP_FACTOR = 0.5;

    /**
     * The id families, each the ids one platform adds (Google's three are one
     * family: a click carries whichever applies).
     *
     * @var array<string, array{platform: string, ids: list<string>}>
     */
    public const FAMILIES = [
        'google' => ['platform' => 'Google Ads', 'ids' => ['gclid', 'gbraid', 'wbraid']],
        'microsoft' => ['platform' => 'Microsoft Ads', 'ids' => ['msclkid']],
        'meta' => ['platform' => 'Meta', 'ids' => ['fbclid']],
        'tiktok' => ['platform' => 'TikTok', 'ids' => ['ttclid']],
        'chatgpt' => ['platform' => 'ChatGPT Ads', 'ids' => ['oppref']],
    ];

    public function kind(): AlertKind
    {
        return AlertKind::ClickIdsMissing;
    }

    public function detect(Connection $conn, AccountActivity $activity, AlertSettings $settings): array
    {
        $now = $activity->now;
        $recentStart = $now - self::RECENT_HOURS * 3600;
        $baselineStart = $recentStart - self::BASELINE_HOURS * 3600;

        $baseline = $this->shares($conn, $activity->userId, $baselineStart, $recentStart);
        $expected = [];
        foreach ($baseline as $networkId => $row) {
            if ($row['clicks'] < self::MIN_BASELINE_CLICKS) {
                continue;
            }
            foreach (self::FAMILIES as $family => $_) {
                if ($row[$family] / $row['clicks'] >= self::BASELINE_SHARE) {
                    $expected[$networkId][$family] = $row[$family] / $row['clicks'];
                }
            }
        }
        if ($expected === []) {
            return [];
        }

        $recent = $this->shares($conn, $activity->userId, $recentStart, $now);
        $dropped = [];
        foreach ($expected as $networkId => $families) {
            $row = $recent[$networkId] ?? null;
            if ($row === null || $row['clicks'] < self::MIN_RECENT_CLICKS) {
                continue;
            }
            foreach ($families as $family => $usualShare) {
                $share = $row[$family] / $row['clicks'];
                if ($share <= $usualShare * self::DROP_FACTOR) {
                    $dropped[] = [
                        'ppc_network_id' => $networkId,
                        'family' => $family,
                        'clicks' => $row['clicks'],
                        'with_id' => $row[$family],
                        'share' => $share,
                        'usual_share' => $usualShare,
                    ];
                }
            }
        }
        if ($dropped === []) {
            return [];
        }

        $names = $this->sourceNames(
            $conn,
            $activity->userId,
            array_values(array_unique(array_column($dropped, 'ppc_network_id')))
        );
        $lines = [];
        $sources = [];
        foreach ($dropped as $d) {
            $family = self::FAMILIES[$d['family']];
            $name = $names[$d['ppc_network_id']] ?? 'traffic source ' . $d['ppc_network_id'];
            $lines[] = sprintf(
                '%s (%s): %s of %s clicks in the last %d hours, against %s in the %d hours before',
                $name,
                self::idsText($family['ids']),
                self::percent($d['share']),
                number_format($d['clicks']),
                self::RECENT_HOURS,
                self::percent($d['usual_share']),
                self::BASELINE_HOURS
            );
            $sources[] = [
                'ppc_network_id' => $d['ppc_network_id'],
                'traffic_source' => $name,
                'platform' => $family['platform'],
                'click_ids' => $family['ids'],
                'clicks' => $d['clicks'],
                'clicks_with_id' => $d['with_id'],
                'share_with_id' => round($d['share'], 4),
                'usual_share_with_id' => round($d['usual_share'], 4),
            ];
        }
        $encoded = json_encode($sources, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            throw new \RuntimeException(
                'The missing click id alert\'s sources could not be encoded: ' . json_last_error_msg()
            );
        }

        return [new Alert(
            AlertKind::ClickIdsMissing,
            $activity->userId,
            0,
            'all campaigns',
            intdiv($now, 86400),
            sprintf(
                '%s stopped carrying the ad platform\'s click ID. Share of real clicks with one: %s. Without it, their'
                . ' conversions can\'t be sent back to the platform, which then bids without them. Check that'
                . ' auto-tagging is on and that no tracking template or redirect drops the parameter: paste the ad\'s'
                . ' link into Setup › Check Links.',
                count($dropped) === 1
                    ? 'Clicks from one traffic source'
                    : 'Clicks from ' . count($dropped) . ' traffic sources',
                implode('; ', $lines)
            ),
            [
                'recent_hours' => self::RECENT_HOURS,
                'baseline_hours' => self::BASELINE_HOURS,
                'sources' => $encoded,
            ]
        )];
    }

    /**
     * Per traffic source, the window's real clicks (at their latest visit,
     * at most SAMPLE of the latest) and how many carry each family's id.
     *
     * @return array<int, array<string, int>>
     */
    private function shares(Connection $conn, int $userId, int $from, int $to): array
    {
        $flags = [];
        foreach (self::FAMILIES as $family => $spec) {
            $has = array_map(
                static fn (string $id): string
                    => "COALESCE(" . AdClickIdColumns::sql($id, 's.click_id') . ", '') <> ''",
                $spec['ids']
            );
            $flags[] = 'SUM(' . implode(' OR ', $has) . ') AS ' . $family;
        }

        $stmt = $conn->prepareRead(
            'SELECT /*+ MAX_EXECUTION_TIME(' . AccountActivity::READ_MS . ') */'
            . ' s.ppc_network_id, COUNT(*) AS clicks, ' . implode(', ', $flags)
            // The ids are read for the sampled clicks only: in the derived
            // table's select list they were read for every click before the
            // LIMIT.
            . ' FROM (SELECT c.click_id, a.ppc_network_id'
            . ' FROM 202_clicks AS c'
            . ' INNER JOIN 202_ppc_accounts AS a ON a.ppc_account_id = c.ppc_account_id AND a.user_id = c.user_id'
            . ' WHERE c.user_id = ? AND c.click_time >= ? AND c.click_time < ? AND c.click_filtered = 0'
            . ' AND ' . LatestVisit::isLatest('c')
            . ' ORDER BY c.click_time DESC LIMIT ' . self::SAMPLE . ') AS s'
            . ' GROUP BY s.ppc_network_id'
        );
        $conn->bind($stmt, 'iii', [$userId, $from, $to]);
        $out = [];
        foreach ($conn->fetchAll($stmt) as $row) {
            $counts = ['clicks' => (int) $row['clicks']];
            foreach (array_keys(self::FAMILIES) as $family) {
                $counts[$family] = (int) $row[$family];
            }
            $out[(int) $row['ppc_network_id']] = $counts;
        }

        return $out;
    }

    /**
     * @param list<int> $networkIds
     * @return array<int, string>
     */
    private function sourceNames(Connection $conn, int $userId, array $networkIds): array
    {
        $stmt = $conn->prepareRead(
            'SELECT ppc_network_id, ppc_network_name FROM 202_ppc_networks WHERE user_id = ? AND ppc_network_id IN ('
            . implode(', ', array_fill(0, count($networkIds), '?')) . ')'
        );
        $conn->bind($stmt, 'i' . str_repeat('i', count($networkIds)), [$userId, ...$networkIds]);
        $names = [];
        foreach ($conn->fetchAll($stmt) as $row) {
            $names[(int) $row['ppc_network_id']] = (string) $row['ppc_network_name'];
        }

        return $names;
    }

    /** @param list<string> $ids */
    private static function idsText(array $ids): string
    {
        if (count($ids) === 1) {
            return $ids[0];
        }

        return implode(', ', array_slice($ids, 0, -1)) . ' or ' . $ids[count($ids) - 1];
    }

    private static function percent(float $share): string
    {
        $pct = $share * 100;

        return number_format($pct, $pct > 0 && $pct < 10 ? 1 : 0) . '%';
    }
}
