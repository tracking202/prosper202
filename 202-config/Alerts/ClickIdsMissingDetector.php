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
 * Each source is compared with itself at the same hours of the 7 days
 * before, and the recent hours are tested for a drop below half its usual
 * share (ClickIdShare, which holds the method and its numbers). A source
 * that never carried an id is never alerted (the link checker is for that),
 * and the ids are the ones the click path already keeps (202_google).
 *
 * The recent read takes at most SAMPLE of the account's latest real clicks
 * in the last RECENT_HOURS, and each day before at most BASELINE_SAMPLE, so
 * an account with millions of clicks a day costs the same bounded reads.
 *
 * The alert is about the account (campaign 0, "all campaigns"). Which
 * families of which sources have an open incident is kept in
 * 202_alert_state, one row per source and family under the source's id with
 * the kind `click_ids_missing.<family>` and the hour it opened as its key;
 * the row is removed the first hour the source is clear again. The alert is
 * told once per incident: again for a source that starts failing, or for
 * one that recovered and fails again, and not every day while one lasts.
 */
final class ClickIdsMissingDetector implements AlertDetector
{
    public const RECENT_HOURS = ClickIdShare::RECENT_HOURS;
    public const BASELINE_DAYS = ClickIdShare::BASELINE_DAYS;
    public const SAMPLE = 20000;
    public const BASELINE_SAMPLE = 5000;
    /** The prefix of the kind each open incident's row of 202_alert_state is kept under. */
    public const OPEN_KIND = 'click_ids_missing.';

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
        $userId = $activity->userId;
        $families = array_keys(self::FAMILIES);

        $baseline = [];
        for ($day = 1; $day <= self::BASELINE_DAYS; $day++) {
            $to = $now - $day * 86400;
            foreach ($this->counts($conn, $userId, $to - self::RECENT_HOURS * 3600, $to, self::BASELINE_SAMPLE, null) as $networkId => $row) {
                $baseline[$networkId][$day] = $row[0];
            }
        }
        if ($baseline === []) {
            return [];
        }
        $recent = $this->counts($conn, $userId, $now - self::RECENT_HOURS * 3600, $now, self::SAMPLE, $now);

        $store = new MysqlAlertStore($conn);
        $open = [];
        $storedKey = null;
        foreach ($store->sentIncidents($userId) as $id => [$key]) {
            if (preg_match('/\A' . preg_quote(self::OPEN_KIND, '/') . '([a-z]+):([0-9]+)\z/D', $id, $m) === 1) {
                $open[$m[2] . ':' . $m[1]] = $key;
            } elseif ($id === AlertKind::ClickIdsMissing->stateKey() . ':0') {
                $storedKey = $key;
            }
        }

        $hour = intdiv($now, 3600);
        $decision = ClickIdShare::decide($recent, $baseline, $open, $storedKey, $hour, $families);
        foreach (array_diff_key($open, $decision['open']) as $pair => $_) {
            [$networkId, $family] = explode(':', $pair);
            $store->closeWatch($userId, (int) $networkId, self::OPEN_KIND . $family);
        }
        foreach (array_diff_key($decision['open'], $open) as $pair => $since) {
            [$networkId, $family] = explode(':', $pair);
            $store->openWatch($userId, (int) $networkId, self::OPEN_KIND . $family, $since, $now);
        }
        $dropped = $decision['dropped'];
        if ($dropped === [] || $decision['key'] === null) {
            return [];
        }

        $names = $this->sourceNames(
            $conn,
            $userId,
            array_values(array_unique(array_column($dropped, 'ppc_network_id')))
        );
        $lines = [];
        $sources = [];
        foreach ($dropped as $d) {
            $family = self::FAMILIES[$d['family']];
            $name = $names[$d['ppc_network_id']] ?? 'traffic source ' . $d['ppc_network_id'];
            $lines[] = sprintf(
                '%s (%s): %s of %s clicks in the last %s, against a usual %s at these hours over the %d days before',
                $name,
                self::idsText($family['ids']),
                self::percent($d['share']),
                number_format($d['clicks']),
                $d['hours'] === 1 ? 'hour' : $d['hours'] . ' hours',
                self::percent($d['usual_share']),
                self::BASELINE_DAYS
            );
            $sources[] = [
                'ppc_network_id' => $d['ppc_network_id'],
                'traffic_source' => $name,
                'platform' => $family['platform'],
                'click_ids' => $family['ids'],
                'hours' => $d['hours'],
                'clicks' => $d['clicks'],
                'clicks_with_id' => $d['with_id'],
                'share_with_id' => round($d['share'], 4),
                'usual_share_with_id' => round($d['usual_share'], 4),
                'p_value' => (float) sprintf('%.3g', $d['p']),
                'since' => $d['since_hour'] * 3600,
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
            $userId,
            0,
            'all campaigns',
            $decision['key'],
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
                'baseline_days' => self::BASELINE_DAYS,
                'sources' => $encoded,
            ]
        )];
    }

    /**
     * Per traffic source, the window's real clicks (at their latest visit,
     * at most $sample of the latest) and how many carry each family's id:
     * in one bucket (index 0), or with $now, in hourly buckets by hours ago.
     *
     * @return array<int, array<int, array<string, int>>>
     */
    private function counts(Connection $conn, int $userId, int $from, int $to, int $sample, ?int $now): array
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
        $bucket = $now === null ? '0' : 'FLOOR((? - c.click_time) / 3600)';

        $stmt = $conn->prepareRead(
            'SELECT s.ppc_network_id, s.ago, COUNT(*) AS clicks, ' . implode(', ', $flags)
            // The ids are read for the sampled clicks only: in the derived
            // table's select list they were read for every click before the
            // LIMIT.
            . ' FROM (SELECT c.click_id, a.ppc_network_id, ' . $bucket . ' AS ago'
            . ' FROM 202_clicks AS c'
            . ' INNER JOIN 202_ppc_accounts AS a ON a.ppc_account_id = c.ppc_account_id AND a.user_id = c.user_id'
            . ' WHERE c.user_id = ? AND c.click_time >= ? AND c.click_time < ? AND c.click_filtered = 0'
            . ' AND ' . LatestVisit::isLatest('c')
            . ' ORDER BY c.click_time DESC LIMIT ' . $sample . ') AS s'
            . ' GROUP BY s.ppc_network_id, s.ago'
        );
        if ($now === null) {
            $conn->bind($stmt, 'iii', [$userId, $from, $to]);
        } else {
            $conn->bind($stmt, 'iiii', [$now, $userId, $from, $to]);
        }
        $out = [];
        foreach (AccountActivity::withTimeLimit($conn, AccountActivity::READ_MS, static fn (): array => $conn->fetchAll($stmt)) as $row) {
            $counts = ['clicks' => (int) $row['clicks']];
            foreach (array_keys(self::FAMILIES) as $family) {
                $counts[$family] = (int) $row[$family];
            }
            $out[(int) $row['ppc_network_id']][(int) $row['ago']] = $counts;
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
