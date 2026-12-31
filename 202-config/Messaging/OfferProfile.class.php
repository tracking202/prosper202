<?php
// 202-config/Messaging/OfferProfile.class.php
require_once __DIR__ . '/UrlScrubber.class.php';
require_once __DIR__ . '/ConsentPolicy.class.php';

final class OfferProfile
{
    private const NEAR_LIMIT_PCT = 80;

    /** device_type values assigned by connect2.php device detection. */
    private const DEVICE_TYPE_DESKTOP = 1;
    private const DEVICE_TYPE_MOBILE = 2;
    private const DEVICE_TYPE_TABLET = 3;

    /**
     * Pure: assemble one offer entry from a raw joined DB row. An offer that
     * earned in another currency than the account's (ClickCurrencies' columns
     * in $r) has no `epc`: nothing converts it.
     */
    public static function buildOfferRow(array $r): array
    {
        $url = UrlScrubber::scrub((string) ($r['aff_campaign_url'] ?? ''));
        $clicks = (float) ($r['clicks'] ?? 0);
        $income = (float) ($r['income'] ?? 0);
        $leads  = (float) ($r['leads'] ?? 0);
        $offer = [
            'name'      => (string) ($r['aff_campaign_name'] ?? ''),
            'url'       => $url,
            'domain'    => self::domain($url),
            'network'   => (string) ($r['aff_network_name'] ?? ''),
            'payout'    => (float) ($r['aff_campaign_payout'] ?? 0),
            'currency'  => (string) ($r['aff_campaign_currency'] ?? ''),
            'epc'       => $clicks > 0 ? round($income / $clicks, 4) : 0.0,
            'conv_rate' => $clicks > 0 ? round($leads / $clicks, 4) : 0.0,
            'clicks_30d'=> (int) $clicks,
        ];
        if (self::earnedInAnother($r)) {
            unset($offer['epc']);
        }
        return $offer;
    }

    /** Whether a report row holds money in another currency than the account's. */
    private static function earnedInAnother(array $r): bool
    {
        return \Prosper202\DataEngine\ClickCurrencies::hasMoney(\Prosper202\DataEngine\ClickCurrencies::others($r));
    }

    public static function planLimitPct(int $used, int $limit): int
    {
        if ($limit <= 0) { return 0; }
        return (int) floor($used / $limit * 100);
    }

    public static function nearPlanLimit(int $pct): bool
    {
        return $pct >= self::NEAR_LIMIT_PCT;
    }

    /**
     * Pure: bucket a 30-day login count into a cadence label (spec §8).
     * Derived from the essential-tier 'login' events this install records,
     * so fresh installs read 'dormant' until logins accumulate.
     */
    public static function loginCadence(int $logins30d): string
    {
        if ($logins30d <= 0) { return 'dormant'; }
        if ($logins30d >= 20) { return 'daily'; }
        if ($logins30d >= 4) { return 'weekly'; }
        return 'occasional';
    }

    private static function domain(string $url): string
    {
        $h = parse_url($url, PHP_URL_HOST);
        return is_string($h) ? $h : '';
    }

    /**
     * Full profile. $now is the upper time bound (unix); window is 30 days.
     * Each query checks its return value; on any failure the partial-safe
     * defaults are returned (never throws).
     */
    /** The first read failure of the last compute() (its figures are then partial), or null. */
    private static ?string $readFailed = null;

    public static function lastComputeFailed(): ?string
    {
        return self::$readFailed;
    }

    public static function compute(mysqli $db, int $userId, int $now): array
    {
        self::$readFailed = null;
        try {
            // One snapshot: a sale in a new currency between two reads would be added as the account's money.
            return (new \Prosper202\Database\Connection($db))->atOneMoment(static fn (): array => self::read($db, $userId, $now));
        } catch (\Throwable $e) {
            $out = self::read($db, $userId, $now);
            self::$readFailed ??= $e->getMessage();

            return $out;
        }
    }

    /** @return array<string, mixed> */
    private static function read(mysqli $db, int $userId, int $now): array
    {
        $since = $now - 30 * 86400;
        $out = [
            'clicks_30d'=>0,'conversions_30d'=>0,'income_30d'=>0.0,'cost_30d'=>0.0,'net_30d'=>0.0,
            'active_campaigns'=>0,'active_trackers'=>0,'plan_limit_pct'=>0,'near_plan_limit'=>false,
            'first_click_at'=>null,'days_since_signup'=>0,'login_cadence'=>'unknown',
            'networks'=>[],'traffic_source_types'=>[],'top_geos'=>[],
            'device_mix'=>['mobile'=>0,'desktop'=>0,'tablet'=>0],'offers'=>[],
        ];

        $conn = new \Prosper202\Database\Connection($db);

        // What each click earned in another currency than the account's; null when none did.
        $others = null;
        try {
            $others = \Prosper202\DataEngine\ClickCurrencies::forReport(
                $conn, $userId, \Prosper202\Conversion\Ledger\RowCurrency::ofAccount($conn, $userId), $since, null,
                \Prosper202\DataEngine\ShowRows::plain(), 'd');
        } catch (\Throwable $e) {
            self::$readFailed ??= $e->getMessage();
        }
        $otherColumns = $others?->columns();
        $otherJoin = $others === null ? '' : ' ' . $others->join;
        $otherTypes = $others->types ?? '';
        $otherBinds = $others->binds ?? [];

        // --- 30d totals from the report cube ---
        $row = self::one($conn,
            "SELECT COALESCE(SUM(d.clicks),0) c, COALESCE(SUM(d.leads),0) l,
                    COALESCE(SUM(d.income),0) inc, COALESCE(SUM(d.cost),0) cost{$otherColumns}
               FROM `202_dataengine` d{$otherJoin}
              WHERE d.user_id = ? AND d.click_time >= ? AND d.click_time <= ?", $otherTypes . 'iii', [...$otherBinds, $userId, $since, $now]);
        if ($row !== null) {
            $out['clicks_30d'] = (int) ($row['c'] ?? 0);
            $out['conversions_30d'] = (int) ($row['l'] ?? 0);
            $out['income_30d'] = (float) ($row['inc'] ?? 0);
            $out['cost_30d'] = (float) ($row['cost'] ?? 0);
            $out['net_30d'] = $out['income_30d'] - $out['cost_30d'];
            if (self::earnedInAnother($row)) {
                // No amount in one currency. Null, not left out: the stored
                // snapshot keeps the last figure of a key not named.
                $out['income_30d'] = $out['net_30d'] = null;
            }
        }

        // --- lifecycle: first click ever, signup age, login cadence ---
        $row = self::one($conn, "SELECT MIN(click_time) fc FROM `202_dataengine` WHERE user_id = ? AND clicks > 0", 'i', [$userId]);
        // MIN() is NULL when the user has no clicks yet (isset() excludes it).
        $out['first_click_at'] = isset($row['fc']) ? (int) $row['fc'] : null;

        $row = self::one($conn, "SELECT user_time_register FROM `202_users` WHERE user_id = ? LIMIT 1", 'i', [$userId]);
        if ((int) ($row['user_time_register'] ?? 0) > 0) {
            $out['days_since_signup'] = max(0, (int) floor(($now - (int) $row['user_time_register']) / 86400));
        }

        // Cadence from the essential-tier login events this install records
        // (202_messaging_events); 'dormant' until logins accumulate.
        // Sign-ins are essential (sent to run the account); how often the
        // user signs in is profile data, used only with analytics consent.
        if (!ConsentPolicy::analyticsAllowed($db, $userId)) {
            unset($out['login_cadence']);
        } else {
            $row = self::one($conn,
                "SELECT COUNT(*) c FROM `202_messaging_events`
                  WHERE user_id = ? AND event_name = 'login' AND tier = 'essential' AND occurred_at >= ?",
                'is', [$userId, gmdate('Y-m-d H:i:s', $since)]);
            if ($row !== null) {
                $out['login_cadence'] = self::loginCadence((int) ($row['c'] ?? 0));
            }
        }

        $first = static fn (array $rows): array => array_map(static fn (array $r): string => (string) reset($r), $rows);

        // --- networks ---
        $out['networks'] = $first(self::all($conn,
            "SELECT aff_network_name FROM `202_aff_networks`
              WHERE user_id = ? AND aff_network_deleted = 0", 'i', [$userId]));

        // --- traffic source types ---
        $out['traffic_source_types'] = $first(self::all($conn,
            "SELECT ppc_network_name FROM `202_ppc_networks`
              WHERE user_id = ? AND ppc_network_deleted = 0", 'i', [$userId]));

        // --- active campaigns ---
        $out['active_campaigns'] = count(self::all($conn,
            "SELECT aff_campaign_id FROM `202_aff_campaigns`
              WHERE user_id = ? AND aff_campaign_deleted = 0", 'i', [$userId]));

        // --- active trackers (tracking links whose campaign is not deleted) ---
        $out['active_trackers'] = count(self::all($conn,
            "SELECT t.tracker_id FROM `202_trackers` t
               JOIN `202_aff_campaigns` cmp ON cmp.aff_campaign_id = t.aff_campaign_id
                AND cmp.user_id = t.user_id AND cmp.aff_campaign_deleted = 0
              WHERE t.user_id = ?", 'i', [$userId]));

        // --- top geos (top 5 countries by clicks, 30d) ---
        $out['top_geos'] = $first(self::all($conn,
            "SELECT c.country_code
               FROM `202_dataengine` d
               JOIN `202_locations_country` c ON c.country_id = d.country_id
              WHERE d.user_id = ? AND d.click_time >= ?
              GROUP BY c.country_code
              ORDER BY SUM(d.clicks) DESC
              LIMIT 5", 'ii', [$userId, $since]));

        // --- device mix (clicks by device_type, 30d; 1=desktop 2=mobile 3=tablet) ---
        foreach (self::all($conn,
            "SELECT m.device_type, COALESCE(SUM(d.clicks),0) clicks
               FROM `202_dataengine` d
               JOIN `202_device_models` m ON m.device_id = d.device_id
              WHERE d.user_id = ? AND d.click_time >= ?
              GROUP BY m.device_type", 'ii', [$userId, $since]) as $r) {
            $clicks = (int) $r['clicks'];
            switch ((int) $r['device_type']) {
                case self::DEVICE_TYPE_DESKTOP: $out['device_mix']['desktop'] = $clicks; break;
                case self::DEVICE_TYPE_MOBILE:  $out['device_mix']['mobile'] = $clicks; break;
                case self::DEVICE_TYPE_TABLET:  $out['device_mix']['tablet'] = $clicks; break;
                // other types (bots) intentionally excluded from the mix
            }
        }

        // --- offers (full detail, 30d aggregates per campaign) ---
        foreach (self::all($conn,
            "SELECT cmp.aff_campaign_name, cmp.aff_campaign_url, cmp.aff_campaign_payout,
                    cmp.aff_campaign_currency, net.aff_network_name,
                    COALESCE(SUM(d.clicks),0) clicks, COALESCE(SUM(d.income),0) income,
                    COALESCE(SUM(d.leads),0) leads{$otherColumns}
               FROM `202_aff_campaigns` cmp
               LEFT JOIN `202_aff_networks` net ON net.aff_network_id = cmp.aff_network_id AND net.user_id = cmp.user_id
               LEFT JOIN `202_dataengine` d
                      ON d.aff_campaign_id = cmp.aff_campaign_id AND d.user_id = cmp.user_id AND d.click_time >= ?{$otherJoin}
              WHERE cmp.user_id = ? AND cmp.aff_campaign_deleted = 0
              GROUP BY cmp.aff_campaign_id", 'i' . $otherTypes . 'i', [$since, ...$otherBinds, $userId]) as $r) {
            $out['offers'][] = self::buildOfferRow($r);
        }

        // --- LTV account-level aggregates (privacy boundary: aggregates ONLY,
        //     never per-customer rows/names/aliases) ---
        //     avg_ltv is left out where it is no amount in one currency; the
        //     block is replaced whole, so no older figure stands in for it.
        $out['ltv'] = ['total_revenue'=>0.0,'mrr'=>0.0,'arr'=>0.0,'customers'=>0,
                       'avg_ltv'=>0.0,'active_subscriptions'=>0,'uses_ltv'=>false];
        try {
            $repo = new \Prosper202\Ltv\MysqlLtvRepository($conn);
            $summary = $repo->summary(new \Prosper202\Ltv\LtvQuery($userId));
            $mrr = $repo->mrr($userId);
            $out['ltv'] = [
                'total_revenue'        => (float) ($summary['total_revenue'] ?? 0),
                'mrr'                  => (float) ($mrr['mrr'] ?? 0),
                'arr'                  => (float) ($mrr['arr'] ?? 0),
                'customers'            => (int) ($summary['customers'] ?? 0),
                'active_subscriptions' => (int) ($summary['active_subscriptions'] ?? 0),
                'uses_ltv'             => ((int) ($summary['customers'] ?? 0)) > 0,
            ] + (isset($summary['avg_ltv']) ? ['avg_ltv' => (float) $summary['avg_ltv']] : []);
        } catch (\Throwable $e) {
            self::$readFailed ??= 'LTV aggregates: ' . $e->getMessage();
        }

        // --- LPO activation flag ---
        $r = self::one($conn, "SELECT lpo_status, lpo_site_key FROM `202_users_pref` WHERE user_id = ? LIMIT 1", 'i', [$userId]);
        $out['lpo_active'] = (($r['lpo_status'] ?? '') === 'active') && (($r['lpo_site_key'] ?? '') !== '');

        // plan_limit_pct / near_plan_limit stay at their defaults (0 / false):
        // this self-hosted schema has no plan allowance to compare against.

        return $out;
    }

    /**
     * One row, or null when there is none or the read failed (logged).
     *
     * @param list<int|string> $values
     * @return array<string,mixed>|null
     */
    private static function one(\Prosper202\Database\Connection $conn, string $sql, string $types, array $values): ?array
    {
        try {
            $stmt = $conn->prepareRead($sql);
            $conn->bind($stmt, $types, $values);
            return $conn->fetchOne($stmt);
        } catch (\Throwable $e) {
            self::$readFailed ??= $e->getMessage();
            return null;
        }
    }

    /**
     * Every row, or none when the read failed (logged).
     *
     * @param list<int|string> $values
     * @return list<array<string,mixed>>
     */
    private static function all(\Prosper202\Database\Connection $conn, string $sql, string $types, array $values): array
    {
        try {
            $stmt = $conn->prepareRead($sql);
            $conn->bind($stmt, $types, $values);
            return array_values($conn->fetchAll($stmt));
        } catch (\Throwable $e) {
            self::$readFailed ??= $e->getMessage();
            return [];
        }
    }
}
