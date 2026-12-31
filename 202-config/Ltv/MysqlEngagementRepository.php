<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Prosper202\Bridge\EventBridge;
use Prosper202\Click\LatestVisit;
use Prosper202\Database\Connection;

/**
 * Engagement / ABM reads over the customer-stamped click stream
 * (202_clicks_tracking.customer_id, stamped at conversion time and — since
 * the personalization beacon — at pageview time for recognized customers).
 *
 * ABM views group customers by the CRM `company` field, turning per-person
 * browsing into account-level interest: which offers is each target account
 * engaging with, how often, and how recently.
 *
 * A click is counted once, at its latest visit (LatestVisit::isLatest()): a
 * redirector re-click is the same click, now on the offer it was sent to.
 */
final class MysqlEngagementRepository
{
    public function __construct(private Connection $conn)
    {
    }

    /**
     * Record a manually instrumented engagement event ("pricing_viewed",
     * "demo_requested", ...). Event names are normalized to a strict slug —
     * an invalid name throws, it is never silently mangled into something
     * else (CLAUDE.md #4).
     *
     * One transaction with the bridge event, the caller's if it holds one.
     *
     * @return int engagement_id
     */
    public function recordEvent(
        int $userId,
        int $customerId,
        string $eventName,
        string $source = 'api',
        ?int $clickId = null,
        ?int $occurredAt = null,
        ?float $eventValue = null
    ): int {
        $eventName = self::normalizeEventName($eventName);
        if (!in_array($source, ['api', 'site'], true)) {
            throw new \RuntimeException('event source must be api or site');
        }
        if ($eventValue !== null) {
            // Depth metrics: seconds on page, scroll/video percentages.
            // Client-supplied, so clamp defensively to the column's range.
            $eventValue = max(0.0, min(999999999.999, $eventValue));
        }
        $now = time();
        $occurredAt = $occurredAt !== null && $occurredAt > 0 ? $occurredAt : $now;
        $write = fn (): int => $this->write($userId, $customerId, $eventName, $source, $clickId, $occurredAt, $eventValue, $now);

        return $this->conn->inTransaction() ? $this->conn->joinTransaction($write) : $this->conn->transaction($write);
    }

    private function write(
        int $userId,
        int $customerId,
        string $eventName,
        string $source,
        ?int $clickId,
        int $occurredAt,
        ?float $eventValue,
        int $now
    ): int {
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_engagement_events
                (user_id, customer_id, event_name, source, click_id, event_value, occurred_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $this->conn->bind($stmt, 'iissidii', [
            $userId,
            $customerId,
            $eventName,
            $source,
            $clickId !== null && $clickId > 0 ? $clickId : null,
            $eventValue,
            $occurredAt,
            $now,
        ]);
        $eventId = $this->conn->executeInsert($stmt);

        // Engagement recency: manual events count as activity too.
        $touch = $this->conn->prepareWrite(
            'UPDATE 202_customers SET last_activity_time = GREATEST(last_activity_time, ?), updated_at = ?
             WHERE customer_id = ? AND user_id = ?'
        );
        $this->conn->bind($touch, 'iiii', [$occurredAt, $now, $customerId, $userId]);
        $this->conn->executeUpdate($touch);

        // Landing Page Optimizer bridge: OFF by default — only emits once the signed remote
        // bridge config explicitly enables engagement.recorded (or '*').
        EventBridge::emitIfEnabled($this->conn, $userId, 'engagement.recorded', [
            'engagement_id' => $eventId,
            'customer_id' => $customerId,
            'event_name' => $eventName,
            'source' => $source,
            'click_id' => $clickId !== null && $clickId > 0 ? $clickId : null,
            'event_value' => $eventValue,
            'occurred_at' => $occurredAt,
        ]);

        return $eventId;
    }

    /**
     * Normalize an event name to a strict lowercase slug (a-z, 0-9, _ . -),
     * 1-64 chars. Throws on anything that does not survive normalization
     * intact enough to be meaningful.
     */
    public static function normalizeEventName(string $eventName): string
    {
        $normalized = strtolower(trim($eventName));
        $normalized = (string) preg_replace('/\s+/', '_', $normalized);
        if ($normalized === '' || strlen($normalized) > 64
            || preg_match('/^[a-z0-9_.\-]+$/', $normalized) !== 1) {
            throw new LtvInputException(
                'event',
                'Invalid event name; use 1-64 chars of a-z, 0-9, underscore, dot or dash'
            );
        }

        return $normalized;
    }

    /**
     * A customer's recent manually instrumented events, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function customerEvents(int $userId, int $customerId, int $days = 90, int $limit = 50): array
    {
        $since = time() - max(1, $days) * 86400;

        $stmt = $this->conn->prepareRead(
            'SELECT event_name, source, event_value, occurred_at, click_id
             FROM 202_engagement_events
             WHERE user_id = ? AND customer_id = ? AND occurred_at >= ?
             ORDER BY occurred_at DESC, engagement_id DESC
             LIMIT ?'
        );
        $this->conn->bind($stmt, 'iiii', [$userId, $customerId, $since, $limit]);

        // A number, not the DECIMAL string mysqli hands back ("75.000").
        return array_map(static function (array $row): array {
            $row['event_value'] = $row['event_value'] === null ? null : (float) $row['event_value'];

            return $row;
        }, $this->conn->fetchAll($stmt));
    }

    /**
     * What one customer has been browsing: campaigns (and their landing
     * pages) with click counts and recency, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function customerEngagement(int $userId, int $customerId, int $days = 90, int $limit = 25): array
    {
        $since = time() - max(1, $days) * 86400;

        $stmt = $this->conn->prepareRead(
            'SELECT c.aff_campaign_id AS campaign_id,
                    ac.aff_campaign_name AS campaign_name,
                    lp.landing_page_nickname AS landing_page,
                    COUNT(*) AS clicks,
                    MAX(c.click_time) AS last_seen,
                    SUM(c.click_lead) AS conversions
             FROM 202_clicks_tracking ct
             JOIN 202_clicks c ON c.click_id = ct.click_id AND c.user_id = ?
             LEFT JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = c.aff_campaign_id AND ac.user_id = c.user_id
             LEFT JOIN 202_landing_pages lp ON lp.landing_page_id = c.landing_page_id AND lp.user_id = c.user_id
             WHERE ct.customer_id = ? AND c.click_time >= ? AND ' . LatestVisit::isLatest('c') . '
             GROUP BY c.aff_campaign_id, ac.aff_campaign_name, lp.landing_page_nickname
             ORDER BY last_seen DESC
             LIMIT ?'
        );
        $this->conn->bind($stmt, 'iiii', [$userId, $customerId, $since, $limit]);

        // A count, not the DECIMAL string SUM() answers ("1").
        return array_map(static function (array $row): array {
            $row['conversions'] = (int) $row['conversions'];

            return $row;
        }, $this->conn->fetchAll($stmt));
    }

    /**
     * ABM account rollup: customers grouped by non-empty CRM company —
     * contacts, engagement volume/recency in the window (tracked-link clicks
     * PLUS manually instrumented events), revenue, MRR, each account's
     * most-browsed campaign, and its most frequent custom event.
     *
     * @return list<array<string, mixed>>
     */
    public function abmBreakdown(int $userId, int $days = 90, int $limit = 50, int $offset = 0): array
    {
        return $this->conn->atOneMoment(fn (): array => $this->abmBreakdownNow($userId, $days, $limit, $offset));
    }

    /** @return list<array<string, mixed>> abmBreakdown()'s answer */
    private function abmBreakdownNow(int $userId, int $days, int $limit, int $offset): array
    {
        $since = time() - max(1, $days) * 86400;
        $cur = LtvCurrencies::of($this->conn, $userId);

        $stmt = $this->conn->prepareRead(
            "SELECT cu.company, MAX(cu.first_contact) AS first_contact,
                    MAX(cu.contacts) AS contacts,
                    COALESCE(MAX(cu.total_revenue), 0) AS total_revenue,
                    COALESCE(MAX(cu.mrr), 0) AS mrr,
                    MAX(cu.last_activity) AS last_activity,
                    COALESCE(MAX(cu.clicks), 0) + COALESCE(MAX(cu.events), 0) AS engagements,
                    COALESCE(MAX(cu.events), 0) AS custom_events,
                    MAX(cu.top_campaign_name) AS top_campaign_name,
                    MAX(cu.top_event_name) AS top_event_name,
                    COALESCE(MAX(cu.avg_time_on_page), 0) AS avg_time_on_page,
                    COALESCE(MAX(cu.avg_scroll_depth), 0) AS avg_scroll_depth,
                    COALESCE(MAX(cu.avg_video_pct), 0) AS avg_video_pct
             FROM (
                 SELECT cu1.company, MIN(cu1.customer_id) AS first_contact, COUNT(*) AS contacts, SUM(cu1.total_revenue) AS total_revenue,
                        SUM(cu1.mrr) AS mrr, MAX(cu1.last_activity_time) AS last_activity,
                        NULL AS clicks, NULL AS top_campaign_name, NULL AS events, NULL AS top_event_name,
                        NULL AS avg_time_on_page, NULL AS avg_scroll_depth, NULL AS avg_video_pct
                 FROM {$cur->customers('cu1')}
                 WHERE cu1.user_id = ? AND cu1.company IS NOT NULL AND cu1.company <> ''
                   AND cu1.merged_into_customer_id IS NULL
                 GROUP BY cu1.company
                 UNION ALL
                 SELECT cu2.company, NULL, NULL, NULL, NULL, NULL, COUNT(*),
                        SUBSTRING_INDEX(GROUP_CONCAT(ac.aff_campaign_name ORDER BY c.click_time DESC SEPARATOR ','), ',', 1),
                        NULL, NULL, NULL, NULL, NULL
                 FROM 202_customers cu2
                 JOIN 202_clicks_tracking ct ON ct.customer_id = cu2.customer_id
                 JOIN 202_clicks c ON c.click_id = ct.click_id AND c.user_id = cu2.user_id AND c.click_time >= ?
                 LEFT JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = c.aff_campaign_id AND ac.user_id = c.user_id
                 WHERE cu2.user_id = ? AND cu2.company IS NOT NULL AND cu2.company <> ''
                   AND cu2.merged_into_customer_id IS NULL AND " . LatestVisit::isLatest('c') . "
                 GROUP BY cu2.company
                 UNION ALL
                 SELECT cu3.company, NULL, NULL, NULL, NULL, NULL, NULL, NULL, COUNT(*),
                        SUBSTRING_INDEX(GROUP_CONCAT(ee.event_name ORDER BY ee.occurred_at DESC SEPARATOR ','), ',', 1),
                        AVG(CASE WHEN ee.event_name = 'time_on_page' THEN ee.event_value END),
                        AVG(CASE WHEN ee.event_name = 'scroll_depth' THEN ee.event_value END),
                        AVG(CASE WHEN ee.event_name = 'video_viewed' THEN ee.event_value END)
                 FROM 202_customers cu3
                 JOIN 202_engagement_events ee ON ee.customer_id = cu3.customer_id
                    AND ee.user_id = cu3.user_id AND ee.occurred_at >= ?
                 WHERE cu3.user_id = ? AND cu3.company IS NOT NULL AND cu3.company <> ''
                   AND cu3.merged_into_customer_id IS NULL
                 GROUP BY cu3.company
             ) cu
             GROUP BY cu.company
             ORDER BY engagements DESC, total_revenue DESC, cu.company ASC
             LIMIT ? OFFSET ?"
        );
        $this->conn->bind($stmt, 'iiiiiii', [$userId, $since, $userId, $since, $userId, $limit, $offset]);

        $rows = $this->conn->fetchAll($stmt);
        // A company is its first contact here, so names the collation holds equal are one.
        $others = $cur->byKey(
            'g.first_contact',
            "202_customers c INNER JOIN (SELECT cu3.company, MIN(cu3.customer_id) AS first_contact
                FROM 202_customers cu3
                WHERE cu3.user_id = ? AND cu3.company IS NOT NULL AND cu3.company <> '' AND cu3.merged_into_customer_id IS NULL
                GROUP BY cu3.company) g ON g.company = c.company",
            'WHERE c.user_id = ? AND c.merged_into_customer_id IS NULL',
            'ii',
            [$userId, $userId]
        );
        $now = time();
        $weights = $this->scoreWeights($userId);
        foreach ($rows as &$row) {
            $first = (string) $row['first_contact'];
            unset($row['first_contact']);
            $row = $cur->stated(self::abmNumbers($row), $others[$first] ?? []);
            $row['engagement_score'] = self::engagementScore($row, $now, $weights);
        }
        unset($row);

        return $rows;
    }

    /**
     * An ABM row's money, averages, counts and times as numbers (LtvNumbers).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function abmNumbers(array $row): array
    {
        return LtvNumbers::integers(
            LtvNumbers::decimals($row, ['total_revenue', 'mrr', 'avg_time_on_page', 'avg_scroll_depth', 'avg_video_pct']),
            ['contacts', 'order_count', 'engagements', 'custom_events', 'last_activity', 'last_activity_time']
        );
    }

    /**
     * Default engagement-score component weights (points each component can
     * contribute; they sum to 100). Tunable per account via the
     * user_ltv_score_weights pref.
     */
    public const DEFAULT_SCORE_WEIGHTS = [
        'volume' => 40,
        'time' => 20,
        'scroll' => 15,
        'video' => 15,
        'recency' => 10,
    ];

    /**
     * Parse + validate a score-weights pref string like
     * "volume:40,time:20,scroll:15,video:15,recency:10". Strict contract:
     * every component must be present, each an integer 0-100, and the total
     * exactly 100 (so the score keeps meaning "out of 100"). Empty string
     * means account defaults. Anything else throws — a malformed pref must
     * be rejected at save time, never silently reinterpreted.
     *
     * @return array<string, int>
     */
    public static function parseScoreWeights(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return self::DEFAULT_SCORE_WEIGHTS;
        }

        $weights = [];
        foreach (explode(',', $raw) as $entry) {
            $parts = explode(':', trim($entry), 2);
            if (count($parts) !== 2) {
                throw new \RuntimeException('Score weights must look like volume:40,time:20,scroll:15,video:15,recency:10');
            }
            $key = trim($parts[0]);
            $value = trim($parts[1]);
            if (!array_key_exists($key, self::DEFAULT_SCORE_WEIGHTS)) {
                throw new \RuntimeException(
                    'Unknown score component "' . $key . '"; expected: ' . implode(', ', array_keys(self::DEFAULT_SCORE_WEIGHTS))
                );
            }
            if (isset($weights[$key])) {
                throw new \RuntimeException('Score component "' . $key . '" is listed twice');
            }
            if (preg_match('/^\d{1,3}$/', $value) !== 1 || (int) $value > 100) {
                throw new \RuntimeException('Score component "' . $key . '" must be an integer 0-100');
            }
            $weights[$key] = (int) $value;
        }

        if (count($weights) !== count(self::DEFAULT_SCORE_WEIGHTS)) {
            throw new \RuntimeException(
                'All score components are required: ' . implode(', ', array_keys(self::DEFAULT_SCORE_WEIGHTS))
            );
        }
        if (array_sum($weights) !== 100) {
            throw new \RuntimeException('Score weights must sum to exactly 100 (got ' . array_sum($weights) . ')');
        }

        return $weights;
    }

    /**
     * The account's configured weights. An empty pref means defaults; a
     * corrupted value (only reachable by editing the DB directly — the
     * settings UI validates on save) is logged and defaulted rather than
     * taking every report down.
     *
     * @return array<string, int>
     */
    public function scoreWeights(int $userId): array
    {
        try {
            $stmt = $this->conn->prepareRead(
                'SELECT user_ltv_score_weights FROM 202_users_pref WHERE user_id = ? LIMIT 1'
            );
            $this->conn->bind($stmt, 'i', [$userId]);
            $row = $this->conn->fetchOne($stmt);
        } catch (\RuntimeException $e) {
            // Only the deploy window degrades to defaults: code at 1.9.70
            // with the pref column not yet added (unknown column / 1054).
            // Every other DB failure must surface — silently-wrong scores
            // would mask a real outage.
            if (Connection::isMysqlError($e, 1054, 'Unknown column')) {
                error_log('ltv score weights column missing for user ' . $userId
                    . ' (run the 1.9.70 upgrade; using defaults): ' . $e->getMessage());

                return self::DEFAULT_SCORE_WEIGHTS;
            }
            throw $e;
        }

        try {
            return self::parseScoreWeights((string) ($row['user_ltv_score_weights'] ?? ''));
        } catch (\RuntimeException $e) {
            error_log('ltv score weights invalid for user ' . $userId . ' (using defaults): ' . $e->getMessage());

            return self::DEFAULT_SCORE_WEIGHTS;
        }
    }

    /**
     * Deterministic engagement score, 0-100, computed from a window's
     * aggregates. Explainable by construction (defaults shown; weights are
     * per-account tunable):
     *   volume:  up to 40 pts — (weight/10) pts per engagement per contact
     *   time:    up to 20 pts — avg visible time on page vs a 5-minute ceiling
     *   scroll:  up to 15 pts — avg scroll depth percentage
     *   video:   up to 15 pts — avg video completion percentage
     *   recency: 10 pts within 7 days, half within 30, else 0
     *
     * @param array<string, mixed> $aggregates keys: engagements, contacts
     *        (default 1), avg_time_on_page, avg_scroll_depth, avg_video_pct,
     *        last_activity
     * @param array<string, int>|null $weights component weights summing to
     *        100 (see parseScoreWeights); null = defaults
     */
    public static function engagementScore(array $aggregates, ?int $now = null, ?array $weights = null): int
    {
        $now = $now ?? time();
        $w = $weights ?? self::DEFAULT_SCORE_WEIGHTS;
        $contacts = max(1, (int) ($aggregates['contacts'] ?? 1));
        $engagements = (float) ($aggregates['engagements'] ?? 0);
        $avgTime = (float) ($aggregates['avg_time_on_page'] ?? 0);
        $avgScroll = (float) ($aggregates['avg_scroll_depth'] ?? 0);
        $avgVideo = (float) ($aggregates['avg_video_pct'] ?? 0);
        $lastActivity = (int) ($aggregates['last_activity'] ?? 0);

        $volumeMax = (float) ($w['volume'] ?? 40);
        $timeMax = (float) ($w['time'] ?? 20);
        $scrollMax = (float) ($w['scroll'] ?? 15);
        $videoMax = (float) ($w['video'] ?? 15);
        $recencyMax = (float) ($w['recency'] ?? 10);

        // The volume ceiling is reached at 10 engagements per contact, the
        // time ceiling at a 5-minute average — same saturation points
        // regardless of how the weights are tuned.
        $score = min($volumeMax, ($engagements / $contacts) * ($volumeMax / 10.0))
            + min($timeMax, ($avgTime / 300.0) * $timeMax)
            + min($scrollMax, ($avgScroll / 100.0) * $scrollMax)
            + min($videoMax, ($avgVideo / 100.0) * $videoMax);

        $age = $now - $lastActivity;
        if ($lastActivity > 0 && $age <= 7 * 86400) {
            $score += $recencyMax;
        } elseif ($lastActivity > 0 && $age <= 30 * 86400) {
            $score += $recencyMax / 2.0;
        }

        return (int) round(min(100.0, max(0.0, $score)));
    }

    /**
     * One customer's depth aggregates for scoring: engagement volume plus
     * averages of the auto-instrumented metrics in the window.
     *
     * @return array<string, mixed>
     */
    public function customerEngagementAggregates(int $userId, int $customerId, int $days = 90): array
    {
        $since = time() - max(1, $days) * 86400;

        $clickStmt = $this->conn->prepareRead(
            'SELECT COUNT(*) AS clicks, MAX(c.click_time) AS last_click
             FROM 202_clicks_tracking ct
             JOIN 202_clicks c ON c.click_id = ct.click_id AND c.user_id = ?
             WHERE ct.customer_id = ? AND c.click_time >= ? AND ' . LatestVisit::isLatest('c')
        );
        $this->conn->bind($clickStmt, 'iii', [$userId, $customerId, $since]);
        $clicks = $this->conn->fetchOne($clickStmt) ?? [];

        $eventStmt = $this->conn->prepareRead(
            "SELECT COUNT(*) AS events, MAX(occurred_at) AS last_event,
                    AVG(CASE WHEN event_name = 'time_on_page' THEN event_value END) AS avg_time_on_page,
                    AVG(CASE WHEN event_name = 'scroll_depth' THEN event_value END) AS avg_scroll_depth,
                    AVG(CASE WHEN event_name = 'video_viewed' THEN event_value END) AS avg_video_pct
             FROM 202_engagement_events
             WHERE user_id = ? AND customer_id = ? AND occurred_at >= ?"
        );
        $this->conn->bind($eventStmt, 'iii', [$userId, $customerId, $since]);
        $events = $this->conn->fetchOne($eventStmt) ?? [];

        return [
            'contacts' => 1,
            'engagements' => (int) ($clicks['clicks'] ?? 0) + (int) ($events['events'] ?? 0),
            'avg_time_on_page' => (float) ($events['avg_time_on_page'] ?? 0),
            'avg_scroll_depth' => (float) ($events['avg_scroll_depth'] ?? 0),
            'avg_video_pct' => (float) ($events['avg_video_pct'] ?? 0),
            'last_activity' => max((int) ($clicks['last_click'] ?? 0), (int) ($events['last_event'] ?? 0)),
        ];
    }

    /**
     * One account's contacts with their individual engagement and value.
     *
     * @return list<array<string, mixed>>
     */
    public function abmCompanyDetail(int $userId, string $company, int $days = 90): array
    {
        return $this->conn->atOneMoment(fn (): array => $this->abmCompanyDetailNow($userId, $company, $days));
    }

    /** @return list<array<string, mixed>> abmCompanyDetail()'s answer */
    private function abmCompanyDetailNow(int $userId, string $company, int $days): array
    {
        $now = time();
        $since = $now - max(1, $days) * 86400;

        // One set-based query: clicks and instrumented events are aggregated
        // per customer in the window so each row carries the full score
        // inputs — no per-contact follow-up queries. Both aggregates start
        // from the company's own contacts: company has no index, so left to
        // itself the server reads the whole account's clicks for one company.
        $cur = LtvCurrencies::of($this->conn, $userId);
        $stmt = $this->conn->prepareRead(
            "SELECT cu.customer_id, cu.first_name, cu.last_name, cu.email,
                    cu.order_count, cu.total_revenue, cu.mrr, cu.last_activity_time,
                    COALESCE(eng.clicks, 0) + COALESCE(ev.events, 0) AS engagements,
                    COALESCE(ev.avg_time_on_page, 0) AS avg_time_on_page,
                    COALESCE(ev.avg_scroll_depth, 0) AS avg_scroll_depth,
                    COALESCE(ev.avg_video_pct, 0) AS avg_video_pct,
                    GREATEST(COALESCE(eng.last_click, 0), COALESCE(ev.last_event, 0)) AS last_activity
             FROM {$cur->customers('cu')}
             LEFT JOIN (
                 SELECT ct.customer_id, COUNT(*) AS clicks, MAX(c.click_time) AS last_click
                 FROM 202_customers cu2
                 STRAIGHT_JOIN 202_clicks_tracking ct ON ct.customer_id = cu2.customer_id
                 STRAIGHT_JOIN 202_clicks c ON c.click_id = ct.click_id AND c.user_id = cu2.user_id AND c.click_time >= ?
                 WHERE cu2.user_id = ? AND cu2.company = ? AND cu2.merged_into_customer_id IS NULL
                   AND " . LatestVisit::isLatest('c') . "
                 GROUP BY ct.customer_id
             ) eng ON eng.customer_id = cu.customer_id
             LEFT JOIN (
                 SELECT ee.customer_id, COUNT(*) AS events, MAX(ee.occurred_at) AS last_event,
                        AVG(CASE WHEN ee.event_name = 'time_on_page' THEN ee.event_value END) AS avg_time_on_page,
                        AVG(CASE WHEN ee.event_name = 'scroll_depth' THEN ee.event_value END) AS avg_scroll_depth,
                        AVG(CASE WHEN ee.event_name = 'video_viewed' THEN ee.event_value END) AS avg_video_pct
                 FROM 202_customers cu3
                 STRAIGHT_JOIN 202_engagement_events ee ON ee.user_id = cu3.user_id
                    AND ee.customer_id = cu3.customer_id AND ee.occurred_at >= ?
                 WHERE cu3.user_id = ? AND cu3.company = ? AND cu3.merged_into_customer_id IS NULL
                 GROUP BY ee.customer_id
             ) ev ON ev.customer_id = cu.customer_id
             WHERE cu.user_id = ? AND cu.company = ? AND cu.merged_into_customer_id IS NULL
             ORDER BY engagements DESC, cu.total_revenue DESC, cu.customer_id ASC"
        );
        $this->conn->bind($stmt, 'iisiisis', [$since, $userId, $company, $since, $userId, $company, $userId, $company]);
        $rows = $this->conn->fetchAll($stmt);

        $others = $cur->byCustomer(array_map(static fn (array $r): int => (int) $r['customer_id'], $rows));
        $weights = $this->scoreWeights($userId);
        foreach ($rows as &$row) {
            $row = $cur->stated(self::abmNumbers($row), $others[(string) $row['customer_id']] ?? []);
            $row['engagement_score'] = self::engagementScore($row, $now, $weights);
        }
        unset($row);

        return $rows;
    }
}
