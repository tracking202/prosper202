<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use InvalidArgumentException;
use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\Ledger\LedgerReportSql;
use Prosper202\Database\Connection;
use RuntimeException;
use Throwable;

/** Account-owned configuration and inputs for a single, read-only recommendation pass. */
final class MysqlOfferPoolRepository
{
    // The conversion writer records reversals as adjustments. A negative adjustment
    // without a linked sale in this account must never cancel a different purchase.
    private const SALE_JOIN = " LEFT JOIN 202_conversion_logs sale
        ON sale.user_id = cl.user_id AND sale.click_id = cl.click_id AND sale.conv_id = cl.reverses_conv_id
        AND ";
    private const ORIGINAL_EVENT_JOIN = " LEFT JOIN 202_revenue_events original
        ON original.user_id = sale.user_id AND original.conv_id = sale.conv_id AND original.amount > 0";
    // The reversal can carry a later campaign or a different customer reference.
    private const CAMPAIGN = 'IF(cl.reverses_conv_id IS NULL, cl.campaign_id, sale.campaign_id)';
    private const BUYER = 'IF(cl.reverses_conv_id IS NULL, re.customer_id, original.customer_id)';
    private const VISIT_WINDOW_DAYS = 90;
    // A campaign count bounds the ranking maps. A separate byte cap bounds TEXT URLs.
    private const COMPARISON_CATALOG_ROWS = 60000;
    private const COMPARISON_CAMPAIGN_BYTES = 16 * 1024 * 1024;
    private const LIVE_CAMPAIGNS = ' FROM 202_aff_campaigns WHERE user_id = ? AND aff_campaign_deleted = 0';

    public const CHANGED = 'Offer pools changed in another session. Reload before saving.';

    public function __construct(private readonly Connection $conn)
    {
    }

    /** Only a genuinely unconfigured account can use the legacy recommender. */
    public function current(int $userId): ?array
    {
        $row = $this->rows('SELECT revision, policy FROM 202_offer_pools WHERE user_id = ?', $userId)[0] ?? null;
        if ($row === null) {
            return null;
        }
        $policy = json_decode($row['policy'], true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($policy['pools'] ?? null) || !is_array($policy['offers'] ?? null)) {
            throw new RuntimeException('Invalid stored offer pool settings.');
        }

        return ['revision' => (int) $row['revision'], 'policy' => $policy];
    }

    /**
     * Publish a validated graph, preventing lost updates including two concurrent first saves.
     *
     * @param (callable(list<string>): void)|null $mayLeaveOut told what the save removes, before the write. The
     *        revision the write asks for is the one compared, so nothing changes in between.
     */
    public function save(int $userId, int $revision, array $draft, ?callable $mayLeaveOut = null): array
    {
        $policy = OfferPoolPolicy::validate($draft, $this->catalog($userId));
        $encoded = json_encode($policy, JSON_THROW_ON_ERROR);
        $conflict = self::CHANGED;
        if ($mayLeaveOut !== null && $revision > 0) {
            $current = $this->current($userId);
            if ($current !== null && $current['revision'] === $revision) {
                $mayLeaveOut(OfferPoolPolicy::leftOut($current['policy'], $policy));
            }
        }
        if ($revision === 0) {
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_offer_pools (user_id, revision, policy, updated_at) VALUES (?, 1, ?, ?)'
            );
            $this->conn->bind($stmt, 'isi', [$userId, $encoded, time()]);
        } else {
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_offer_pools SET policy = ?, updated_at = ?, revision = revision + 1
                 WHERE user_id = ? AND revision = ?'
            );
            $this->conn->bind($stmt, 'siii', [$encoded, time(), $userId, $revision]);
        }
        try {
            if ($this->conn->executeUpdate($stmt) !== 1) {
                throw new LtvConflictException($conflict);
            }
        } catch (Throwable $e) {
            if (Connection::isMysqlError($e, 1062, 'Duplicate entry')) {
                throw new LtvConflictException($conflict);
            }
            throw $e;
        }

        return ['revision' => $revision + 1, 'policy' => $policy];
    }

    /** Choices for Setup. Only live campaigns and this account's catalog can be assigned. */
    public function catalog(int $userId): array
    {
        return [
            'campaigns' => $this->campaigns($userId),
            'categories' => array_column($this->rows(
                'SELECT aff_network_id AS id, aff_network_name AS name FROM 202_aff_networks
                 WHERE user_id = ? AND aff_network_deleted = 0 ORDER BY aff_network_name',
                $userId
            ), null, 'id'),
            'products' => array_column($this->rows(
                'SELECT product_id AS id, COALESCE(NULLIF(name, ""), external_product_id) AS name, sku
                 FROM 202_products WHERE user_id = ? ORDER BY name',
                $userId
            ), null, 'id'),
            'plans' => array_column($this->rows(
                "SELECT DISTINCT BINARY plan_name AS name FROM 202_subscriptions
                 WHERE user_id = ? AND plan_name IS NOT NULL AND plan_name <> '' ORDER BY name",
                $userId
            ), 'name'),
        ];
    }

    /** Run all relevant pools in one pass, or one requested source. No impressions or writes. */
    public function decisions(
        int $userId,
        int $customerId,
        array $policy,
        int $now,
        ?string $source = null,
        ?array $landing = null,
        bool $single = false,
        bool $beforeAssignment = false
    ): array {
        if (!$policy['pools']) {
            return [];
        }
        $customer = $this->rows(
            'SELECT first_click_id FROM 202_customers
             WHERE user_id = ? AND customer_id = ? AND merged_into_customer_id IS NULL',
            $userId,
            $customerId
        )[0] ?? null;
        if ($customer === null) {
            throw new RecordNotFoundException('Choose an existing customer in this account.');
        }
        $campaigns = $this->campaigns($userId);
        $engine = new OfferPoolEngine($policy, $campaigns);
        if ($landing !== null) {
            $source = $this->landingPool($engine, $userId, $landing);
            if ($source === null) {
                return [];
            }
        }
        // A same-second purchase is an outcome. It cannot change ownership
        // or sales ranking for this assignment. Keep visit and exposure
        // clocks and the lower edge of the sales window at delivery time.
        $revenueThrough = $beforeAssignment ? $now - 1 : $now;
        $facts = $this->history($userId, $customerId, (int) $customer['first_click_id'], $now, $revenueThrough);
        // A replay consumes no new slot. Discount exactly the sealed visit's timestamp
        // from the rolling count, even if another impression happened in the same second.
        $replay = $landing['replay'] ?? null;
        if ($replay && $source === $replay['pool']) {
            $id = $replay['campaign'];
            $index = array_search($replay['at'], $facts['shown'][$source][$id] ?? [], true);
            if ($index !== false) {
                unset($facts['shown'][$source][$id][$index]);
            }
        }
        return $this->rank($userId, $policy, $engine, $facts, $now, $revenueThrough, $source, single: $single);
    }

    /**
     * Use identical ownership and scoring on both sides of a comparison and on
     * delivery. The purchase sequences differ: a comparison reads the daily
     * 202_offer_transitions, preview and assignment the live ledger.
     */
    private function rank(
        int $userId,
        array $policy,
        OfferPoolEngine $engine,
        array $facts,
        int $now,
        int $revenueThrough,
        ?string $source,
        ?array $stats = null,
        bool $single = false,
        ?int $comparisonCustomer = null
    ): array {
        $sources = $engine->sources($facts, $source);
        if (!$sources || ($single && count($sources) !== 1)) {
            return [];
        }
        if ($comparisonCustomer !== null) {
            return $engine->rank(
                $sources,
                $facts,
                $stats ?? [],
                [],
                $now,
                comparison: true,
                streamPaths: fn (array $origins, callable $accept) => $this->streamComparisonPaths($userId, $origins, $now, $accept),
                impressions: fn (string $pool, int $cutoff): array =>
                    $this->comparisonImpressions($userId, $comparisonCustomer, $pool, $cutoff)
            );
        }
        $pools = array_column($policy['pools'], null, 'id');
        $automatic = array_filter($sources, static fn ($key) => $pools[$key]['mode'] !== 'manual');
        if (!$automatic) {
            return $engine->rank($sources, $facts, [], [], $now);
        }
        $stats ??= $this->sales($userId, $now, $policy['offers'], $revenueThrough);
        $paths = [];
        $owned = array_keys($facts['paid']);
        if ($owned) {
            foreach ($this->transitions($userId, $owned, $revenueThrough) as $row) {
                $paths[$row['to_campaign_id']][$row['from_campaign_id']] = $row;
            }
        }

        return $engine->rank($sources, $facts, $stats, $paths, $now);
    }

    private function transitions(int $userId, array $owned, int $through): array
    {
        $placeholders = implode(',', array_fill(0, count($owned), '?'));
        // Preview and assignment need the same ledger clock, even across
        // daily rebuilds. Only pair purchases by buyers of an owned campaign.
        return $this->rows(
            "WITH origins AS (
                 SELECT re.customer_id, cl.campaign_id, MIN(re.occurred_at) AS first_at
                 FROM 202_revenue_events re
                 JOIN 202_conversion_logs cl ON cl.conv_id = re.conv_id AND cl.user_id = re.user_id
                   AND cl.campaign_id IN ($placeholders)
                 WHERE re.user_id = ? AND re.occurred_at <= ? AND re.source IN ('conversion','import')
                   AND re.event_type IN ('purchase','one_time') AND re.amount > 0
                   AND " . OfferSaleSql::original() . "
                 GROUP BY re.customer_id, cl.campaign_id
             ), follow_ons AS (
                 SELECT a.customer_id, a.campaign_id AS origin_id, cl.campaign_id, MIN(re.occurred_at) AS first_at
                 FROM origins a
                 JOIN 202_revenue_events re ON re.customer_id = a.customer_id AND re.user_id = ?
                 JOIN 202_conversion_logs cl ON cl.conv_id = re.conv_id AND cl.user_id = re.user_id
                 WHERE re.occurred_at <= ? AND re.source IN ('conversion','import')
                   AND re.event_type IN ('purchase','one_time') AND re.amount > 0
                   AND cl.campaign_id <> a.campaign_id AND " . OfferSaleSql::original() . "
                 GROUP BY a.customer_id, a.campaign_id, a.first_at, cl.campaign_id
                 HAVING MIN(re.occurred_at) > a.first_at
             )
             SELECT b.origin_id AS from_campaign_id, b.campaign_id AS to_campaign_id,
                    COUNT(*) AS transition_count, t.from_total AS from_customers, MAX(b.first_at) AS last_seen_at
             FROM follow_ons b
             JOIN (SELECT campaign_id, COUNT(*) AS from_total FROM origins GROUP BY campaign_id) t
               ON t.campaign_id = b.origin_id
             GROUP BY b.origin_id, b.campaign_id, t.from_total",
            ...[...$owned, $userId, $through, $userId, $through]
        );
    }

    /** Stream only this pool's paid origins, leaving eligible-destination aggregation to the scorer. */
    private function streamComparisonPaths(int $userId, array $origins, int $now, callable $accept): void
    {
        $placeholders = implode(',', array_fill(0, count($origins), '?'));
        $stmt = $this->conn->prepareWrite(
            "SELECT t.to_campaign_id, t.transition_count, t.from_customers, t.last_seen_at
             FROM 202_offer_transitions t
             JOIN 202_aff_campaigns ac ON ac.user_id = t.user_id AND ac.aff_campaign_id = t.to_campaign_id
                 AND ac.aff_campaign_deleted = 0
             WHERE t.user_id = ? AND t.last_seen_at >= ? AND t.from_campaign_id IN ($placeholders)"
        );
        $this->conn->bind($stmt, 'ii' . str_repeat('i', count($origins)), [
            $userId, $now - OfferPoolEngine::TRANSITION_WINDOW_SECONDS, ...$origins,
        ]);
        $this->conn->eachRow($stmt, $accept);
    }

    /** Count one source's rolling deliveries without retaining individual exposure rows. */
    private function comparisonImpressions(int $userId, int $customerId, string $pool, int $cutoff): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT e.campaign_id, COUNT(*) AS impressions FROM 202_offer_exposures e
             JOIN 202_aff_campaigns ac ON ac.user_id = e.user_id AND ac.aff_campaign_id = e.campaign_id
                 AND ac.aff_campaign_deleted = 0
             WHERE e.user_id = ? AND e.customer_id = ? AND e.pool = BINARY ? AND e.shown_at > ?
             GROUP BY e.campaign_id'
        );
        $this->conn->bind($stmt, 'iisi', [$userId, $customerId, $pool, $cutoff]);
        $counts = [];
        $this->conn->eachRow($stmt, static function (array $row) use (&$counts): void {
            $counts[(int) $row['campaign_id']] = (int) $row['impressions'];
        });

        return $counts;
    }

    public function compare(
        int $userId,
        ?array $current,
        ?array $draft,
        int $after,
        int $limit,
        int $now
    ): array {
        $customers = $this->rows(
            'SELECT customer_id, first_click_id FROM 202_customers WHERE user_id = ?
             AND merged_into_customer_id IS NULL AND customer_id > ? ORDER BY customer_id LIMIT ?',
            $userId,
            $after,
            $limit + 1
        );
        $more = count($customers) > $limit;
        $customers = array_slice($customers, 0, $limit);
        $saved = $current['policy'] ?? null;
        $campaigns = $draft !== null || ($customers && !empty($saved['pools']))
            ? $this->comparisonCampaigns($userId) : [];
        if ($draft !== null) {
            $draft = $this->comparisonDraft($userId, $draft, $campaigns);
        }
        $before = $this->explainCohortSide($userId, $saved, $campaigns, $customers, $now);
        $afterDraft = $draft === null ? $before : $this->explainCohortSide($userId, $draft, $campaigns, $customers, $now);
        $rows = [];
        $distribution = ['before' => ['none' => 0], 'after' => ['none' => 0]];
        $changed = 0;
        foreach ($customers as $customer) {
            $id = (int) $customer['customer_id'];
            $row = ['customer_id' => $id, 'before' => $before[$id], 'after' => $afterDraft[$id]];
            foreach (['before', 'after'] as $side) {
                $bucket = $row[$side]['campaign_id'] ?? 'none';
                $distribution[$side][$bucket] = ($distribution[$side][$bucket] ?? 0) + 1;
            }
            $row['changed'] = $row['before']['campaign_id'] !== $row['after']['campaign_id']
                || $row['before']['pool'] !== $row['after']['pool'];
            $changed += (int) $row['changed'];
            $rows[] = $row;
            $after = $id;
        }

        return [
            'revision' => $current['revision'] ?? 0, 'as_of' => $now, 'count' => count($rows),
            'changed' => $changed, 'distribution' => $distribution, 'customers' => $rows,
            'next_after' => $more ? $after : null,
        ];
    }

    private function comparisonCampaigns(int $userId): array
    {
        $size = $this->rows(
            'SELECT COUNT(*) AS row_count, SUM(OCTET_LENGTH(aff_campaign_name) + OCTET_LENGTH(aff_campaign_url)) AS bytes'
            . self::LIVE_CAMPAIGNS,
            $userId
        )[0];
        $this->checkComparisonSize('live campaigns', (int) $size['row_count'], (int) $size['bytes']);

        // Keep the host, not the URL: the comparison never shows a destination URL.
        $stmt = $this->conn->prepareWrite(
            'SELECT aff_campaign_id AS id, aff_network_id AS category, aff_campaign_name AS name, aff_campaign_url AS url'
            . self::LIVE_CAMPAIGNS . ' ORDER BY aff_campaign_name'
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $campaigns = [];
        $hosts = [];
        $this->conn->eachRow($stmt, static function (array $row) use (&$campaigns, &$hosts): void {
            $host = OfferPoolPolicy::host((string) $row['url']);
            $campaigns[$row['id']] = [
                'category' => $row['category'], 'name' => $row['name'], 'host' => $hosts[$host] ??= $host,
            ];
        });

        return $campaigns;
    }

    private function comparisonDraft(int $userId, array $draft, array $campaigns): array
    {
        $catalog = ['campaigns' => $campaigns];
        foreach ([
            'categories' => ['aff_network_id', '202_aff_networks WHERE user_id = ? AND aff_network_deleted = 0'],
            'products' => ['product_id', '202_products WHERE user_id = ?'],
        ] as $kind => [$id, $filter]) {
            $count = $this->rows("SELECT COUNT(*) AS row_count FROM $filter", $userId)[0];
            $this->checkComparisonSize($kind, (int) $count['row_count']);
            $catalog[$kind] = $this->indexedRows("SELECT $id AS id FROM $filter", 'id', [$userId], keysOnly: true);
        }
        try {
            return OfferPoolPolicy::validate($draft, $catalog);
        } catch (InvalidArgumentException $e) {
            throw new LtvInputException('policy', 'Invalid offer pool policy', $e->getMessage());
        }
    }

    private function checkComparisonSize(string $catalog, int $count, int $bytes = 0): void
    {
        $limit = match (true) {
            $count > self::COMPARISON_CATALOG_ROWS => number_format(self::COMPARISON_CATALOG_ROWS) . " $catalog",
            $bytes > self::COMPARISON_CAMPAIGN_BYTES => intdiv(self::COMPARISON_CAMPAIGN_BYTES, 1024 * 1024)
                . ' MiB of campaign names and URLs',
            default => null,
        };
        if ($limit === null) {
            return;
        }
        throw new LtvInputException(
            'policy',
            'Offer pool comparison catalog is too large.',
            "The comparison limit is $limit. Use the customer and pool preview to inspect individual decisions."
        );
    }

    /** Build one policy's engine and sales map at a time within the page's transaction. */
    private function explainCohortSide(int $userId, ?array $policy, array $campaigns, array $customers, int $now): array
    {
        if (!$customers) {
            return [];
        }
        $engine = $policy === null || !$policy['pools'] ? null : new OfferPoolEngine($policy, $campaigns);
        $stats = $engine === null ? [] : $this->sales($userId, $now, $policy['offers'], $now, liveCampaignsOnly: true);
        $legacy = $policy === null ? new MysqlRecommendationRepository($this->conn) : null;
        $rows = [];
        foreach ($customers as $customer) {
            unset($facts);
            $id = (int) $customer['customer_id'];
            $historyBudget = new OfferCohortHistory($id);
            $facts = $this->history($userId, $id, (int) $customer['first_click_id'], $now, $now, $historyBudget);
            if ($engine !== null) {
                $rows[$id] = self::explain(
                    $this->rank($userId, $policy, $engine, $facts, $now, $now, null, $stats, comparisonCustomer: $id),
                    $facts
                );
                continue;
            }
            $offer = $legacy?->legacyCohortOffer($userId, $id, $now, $historyBudget);
            $rows[$id] = self::explain([], $facts, $offer);
            if ($offer === null && $legacy?->unmappedSubscriber($userId, $id)) {
                $rows[$id]['reason'] = 'Subscription has no configured offer mapping';
            }
        }

        return $rows;
    }

    /** Restrict a hosted page to decision facts. Never include contacts or destination URLs. */
    private static function explain(array $decisions, array $facts, ?array $legacy = null): array
    {
        $choice = count($decisions) === 1 ? reset($decisions) : null;
        $offer = $choice['offer'] ?? $legacy;
        $why = $offer['why'] ?? [];
        $excludedCount = 0;
        $sample = [];
        foreach ($decisions as $decision) {
            $excludedCount += $decision['excluded_total'];
            foreach ($decision['excluded'] as $excluded) {
                if (count($sample) >= OfferPoolEngine::COMPARISON_EXCLUSIONS) {
                    break;
                }
                $sample[] = ['pool' => $decision['pool'], 'campaign_id' => $excluded['campaign_id'], 'reason' => $excluded['reason']];
            }
        }
        $reason = $why['reason'] ?? $why['basis'] ?? match (count($decisions)) {
            0 => 'No matching business or customer evidence',
            1 => $choice['paused'] ? 'Pool paused' : 'No eligible offer',
            default => 'Multiple businesses match. Choose a pool before delivery.',
        };

        return [
            'campaign_id' => $offer['campaign_id'] ?? null,
            'pool' => $choice['pool'] ?? null, 'reason' => $reason,
            'evidence' => [
                'owned_signals' => count($facts['owned']), 'blocked_signals' => count($facts['blocked']),
                'visited_campaigns' => count($facts['interest']) - (int) isset($facts['interest'][0]),
                'paid_campaigns' => count($facts['paid']),
                'pool_visit_window_days' => self::VISIT_WINDOW_DAYS,
                'legacy_selection' => $legacy === null ? null : [
                    'basis' => $why['basis'] ?? null, 'window_days' => $why['window_days'] ?? null,
                    'last_engaged_at' => $why['last_engaged_at'] ?? null,
                ],
                'matching_pools' => count($decisions), 'buyers' => $why['buyers'] ?? null,
                'follow_on' => $why['follow_on'] ?? null, 'paid_rows' => $why['paid_rows'] ?? null,
                'impressions' => $why['shown'] ?? null,
            ],
            'excluded_count' => $excludedCount, 'excluded' => $sample,
        ];
    }

    private function campaigns(int $userId): array
    {
        return array_column($this->rows(
            'SELECT aff_campaign_id AS id, aff_network_id AS category, aff_campaign_name AS name,
                    aff_campaign_url AS url
             FROM 202_aff_campaigns WHERE user_id = ? AND aff_campaign_deleted = 0 ORDER BY aff_campaign_name',
            $userId
        ), null, 'id');
    }

    /** The browser origin must agree with a site attached to the server-minted click. */
    private function landingPool(OfferPoolEngine $engine, int $userId, array $landing): ?string
    {
        $host = OfferPoolPolicy::host($landing['origin']);
        if ($host === '' || !$landing['click']) {
            return null;
        }
        $row = $this->rows(
            'SELECT c.aff_campaign_id, l.landing_page_url FROM ' . LatestVisit::of('?') . ' c
             LEFT JOIN 202_landing_pages l ON l.landing_page_id = c.landing_page_id AND l.user_id = c.user_id
                AND l.landing_page_deleted = 0
             WHERE c.user_id = ? AND c.click_filtered = 0',
            $landing['click'],
            $userId
        )[0] ?? null;

        return $row === null ? null : $engine->landingPool(
            (int) $row['aff_campaign_id'],
            OfferPoolPolicy::host((string) $row['landing_page_url']),
            $host
        );
    }

    /** Signals are keyed by their namespace. Repeated charges never vote more than once for ownership. */
    private function history(
        int $userId,
        int $customerId,
        int $first,
        int $now,
        int $revenueThrough,
        ?OfferCohortHistory $budget = null
    ): array
    {
        $facts = ['owned' => [], 'blocked' => [], 'paid' => [], 'interest' => [], 'shown' => []];
        $read = $budget === null
            ? $this->rows(...)
            : fn (string $sql, int ...$ids): array => $budget->rows($this->conn, $sql, str_repeat('i', count($ids)), $ids);
        $counted = '(' . OfferSaleSql::original() . ' OR (cl.reverses_conv_id IS NOT NULL AND cl.superseded_by IS NULL AND '
            . LedgerReportSql::countedPredicate('cl') . '))';
        // A reversal without item detail settles the original sale as a whole.
        // Aggregate before joining its lines so a multi-item order cannot multiply
        // credits. An unspecified partial does not tell us which SKU was returned.
        $live = LedgerReportSql::countedPredicate('rev');
        $buyer = self::BUYER;
        // Start both branches from one customer's indexed events. The second
        // finds credits whose own customer reference differs from the sale's.
        $orders = $read(
            "SELECT DISTINCT " . self::CAMPAIGN . " AS campaign_id, li.product_id, BINARY COALESCE(NULLIF(li.sku, ''), p.sku) AS sku,
                    (re.conv_id IS NOT NULL AND re.amount > 0 AND re.amount <= COALESCE((
                    SELECT SUM(ABS(credit.amount))
                    FROM 202_conversion_logs rev
                    JOIN 202_revenue_events credit ON credit.user_id = rev.user_id AND credit.conv_id = rev.conv_id
                    WHERE rev.user_id = re.user_id AND rev.reverses_conv_id = re.conv_id
                      AND rev.click_id = cl.click_id AND rev.superseded_by IS NULL AND {$live}
                      AND credit.currency = re.currency
                      AND credit.occurred_at <= ? AND (credit.event_type IN ('refund','chargeback')
                         OR (credit.event_type = 'adjustment' AND credit.amount < 0))
                ), 0)) AS fully_returned,
                    BINARY s.plan_name AS plan_name,
                    IF(re.event_type = 'adjustment', 'refund', re.event_type) AS event_type
             FROM (
                 SELECT user_id, event_id FROM 202_revenue_events
                 WHERE user_id = ? AND customer_id = ? AND occurred_at <= ?
                 UNION ALL
                 SELECT refund.user_id, refund.event_id FROM 202_revenue_events purchase
                 JOIN 202_conversion_logs rev ON rev.user_id = purchase.user_id AND rev.reverses_conv_id = purchase.conv_id
                 JOIN 202_revenue_events refund ON refund.user_id = rev.user_id AND refund.conv_id = rev.conv_id
                 WHERE purchase.user_id = ? AND purchase.customer_id = ?
                   AND refund.customer_id <> purchase.customer_id AND refund.occurred_at <= ?
             ) candidates JOIN 202_revenue_events re ON re.user_id = candidates.user_id AND re.event_id = candidates.event_id
             LEFT JOIN 202_conversion_logs cl ON cl.user_id = re.user_id AND cl.conv_id = re.conv_id"
             . self::SALE_JOIN . OfferSaleSql::original('sale') . self::ORIGINAL_EVENT_JOIN . "
                AND original.occurred_at <= ? AND original.event_type IN ('purchase','one_time','renewal')
             LEFT JOIN 202_revenue_line_items li ON li.user_id = re.user_id AND li.event_id = re.event_id
             LEFT JOIN 202_products p ON p.user_id = li.user_id AND p.product_id = li.product_id
             LEFT JOIN 202_subscriptions s ON s.user_id = re.user_id AND s.customer_id = {$buyer}
                AND s.subscription_id = re.subscription_id
             WHERE re.user_id = ? AND {$buyer} = ?
               AND (re.conv_id IS NULL OR ({$counted}))
               AND ((re.event_type IN ('purchase','one_time','renewal') AND re.amount > 0)
                    OR re.event_type IN ('refund','chargeback')
                    OR (re.event_type = 'adjustment' AND re.amount < 0 AND original.event_id IS NOT NULL))",
            $revenueThrough,
            $userId,
            $customerId,
            $revenueThrough,
            $userId,
            $customerId,
            $revenueThrough,
            $revenueThrough,
            $userId,
            $customerId
        );
        $returned = [];
        foreach ($orders as $row) {
            $adverse = in_array($row['event_type'], ['refund', 'chargeback'], true);
            $campaign = (int) $row['campaign_id'];
            if ($campaign && !$adverse) {
                $facts['paid'][$campaign] = true;
            }
            foreach (
                ['campaign_id' => 'campaign', 'product_id' => 'product', 'sku' => 'sku',
                'plan_name' => 'plan'] as $column => $kind
            ) {
                if ($row[$column] !== null && $row[$column] !== '') {
                    $key = $kind . ':' . $row[$column];
                    if ($row['fully_returned'] && ($kind === 'product' || $kind === 'sku')) {
                        $returned[$key] = 'refund';
                    } elseif ($adverse) {
                        $facts['blocked'][$key] = $row['event_type'];
                    } else {
                        $facts['owned'][$key] = 'purchased';
                    }
                }
            }
        }
        unset($orders);
        // Suppress a returned item as a new pitch, but respect another live purchase.
        $facts['blocked'] += array_diff_key($returned, $facts['owned']);
        foreach (array_keys($facts['paid']) as $campaign) {
            if (isset($facts['blocked']["campaign:$campaign"])) {
                unset($facts['paid'][$campaign]);
            }
        }
        $inactive = [];
        $active = [];
        foreach (
            $read(
                "SELECT plan_name, status FROM 202_subscriptions
             WHERE user_id = ? AND customer_id = ? AND plan_name IS NOT NULL AND plan_name <> ''
             ORDER BY updated_at ASC, subscription_id ASC",
                $userId,
                $customerId
            ) as $sub
        ) {
            $key = 'plan:' . $sub['plan_name'];
            if ($sub['status'] === 'active' || $sub['status'] === 'trialing') {
                if (($active[$key] ?? '') !== 'active') {
                    $active[$key] = $sub['status'];
                }
            } else {
                $inactive[$key] = $sub['status'];
            }
        }
        // Customers can start a new subscription after cancelling an earlier one.
        $facts['owned'] = $active + $facts['owned'];
        $facts['blocked'] += array_diff_key($inactive, $active);
        $latest = LatestVisit::isLatest('ck');
        foreach (
            $read(
                "SELECT ck.aff_campaign_id AS id, MAX(ck.click_time) AS last_at
             FROM (SELECT click_id FROM 202_clicks_tracking WHERE customer_id = ? UNION SELECT ?) visits
             JOIN 202_clicks ck ON ck.click_id = visits.click_id AND ck.user_id = ?
             WHERE ck.click_time BETWEEN ? AND ? AND ck.click_filtered = 0 AND {$latest}
             GROUP BY ck.aff_campaign_id",
                $customerId,
                $first,
                $userId,
                $now - self::VISIT_WINDOW_DAYS * 86400,
                $now
            ) as $row
        ) {
            $facts['interest'][(int) $row['id']] = (int) $row['last_at'];
        }
        if ($budget !== null) {
            return $facts;
        }
        foreach (
            $this->rows(
                'SELECT pool, campaign_id, shown_at FROM 202_offer_exposures
             WHERE user_id = ? AND customer_id = ? AND shown_at > ? AND shown_at <= ?',
                $userId,
                $customerId,
                $now - 365 * 86400,
                $now
            ) as $row
        ) {
            $facts['shown'][$row['pool']][$row['campaign_id']][] = (int) $row['shown_at'];
        }

        return $facts;
    }

    /** Paid orders and corrections only. Never count a tracked goal as a sale. */
    private function sales(int $userId, int $now, array $offers, int $revenueThrough, bool $liveCampaignsOnly = false): array
    {
        $since = $now - 180 * 86400;
        // Settle refunds per buyer and currency first. A customer who paid in two
        // currencies counts once. No monetary total leaves SQL for a mixed item.
        $counted = '(' . OfferSaleSql::original() . ' OR (cl.reverses_conv_id IS NOT NULL AND cl.superseded_by IS NULL AND '
            . LedgerReportSql::countedPredicate('cl') . '))';
        // Missing stamps cannot justify netting two transactions. Keep each event
        // separate for buyer evidence and leave amounts out of ranking.
        $unit = "re.currency, IF(re.currency REGEXP '^[A-Z]{3}$', 0, re.event_id)";
        $buyer = self::BUYER;
        $liveCampaign = $liveCampaignsOnly
            ? ' JOIN 202_aff_campaigns ac ON ac.user_id = cl.user_id AND ac.aff_campaign_deleted = 0
                AND ac.aff_campaign_id = ' . self::CAMPAIGN
            : '';
        $aggregate = "SELECT item, COUNT(DISTINCT IF(net > 0, customer_id, NULL)) AS buyers,
                     SUM(orders) AS orders,
                     IF(MIN(currency) = MAX(currency), MIN(currency), NULL) AS currency,
                     IF(MIN(currency) = MAX(currency), SUM(GREATEST(net, 0)), NULL) AS net FROM (";
        $sql = $aggregate . "SELECT " . self::CAMPAIGN . " AS item, {$buyer} AS customer_id, COALESCE(re.currency, '') AS currency,
                    SUM(IF(re.amount > 0 AND re.event_type IN ('purchase','one_time'), 1, 0)) AS orders,
                    SUM(IF(re.event_type IN ('refund','chargeback'), -ABS(re.amount), re.amount)) AS net
             FROM 202_revenue_events re
             JOIN 202_conversion_logs cl ON cl.user_id = re.user_id AND cl.conv_id = re.conv_id"
             . self::SALE_JOIN . OfferSaleSql::original('sale') . self::ORIGINAL_EVENT_JOIN . "
                AND original.event_type IN ('purchase','one_time') AND original.occurred_at BETWEEN ? AND ?
             $liveCampaign
             WHERE re.user_id = ? AND re.occurred_at BETWEEN ? AND ?
               AND {$counted}
               AND (cl.reverses_conv_id IS NULL OR original.event_id IS NOT NULL)
               AND ((re.event_type IN ('purchase','one_time') AND re.amount > 0) OR re.event_type IN ('refund','chargeback')
                    OR (re.event_type = 'adjustment' AND re.amount < 0 AND original.event_id IS NOT NULL))
             GROUP BY item, {$buyer}, {$unit}) AS paid GROUP BY item";
        $params = [$since, $revenueThrough, $userId, $since, $revenueThrough];
        $stats = $liveCampaignsOnly ? $this->indexedRows($sql, 'item', $params)
            : array_column($this->rows($sql, ...$params), null, 'item');

        // Learn from itemized API orders even without attribution. Pick one identifier per
        // offer and prefer attributed sales so an order cannot vote twice for one campaign.
        foreach (['product' => 'li.product_id', 'sku' => 'BINARY li.sku'] as $field => $column) {
            $wanted = [];
            foreach ($offers as $offer) {
                if (!isset($stats[$offer['campaign']]) && $offer[$field] !== 0 && $offer[$field] !== '') {
                    $wanted[$offer[$field]][] = $offer['campaign'];
                }
            }
            if (!$wanted) {
                continue;
            }
            $ids = array_keys($wanted);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->conn->prepareWrite(
                $aggregate . "SELECT {$column} AS item, re.customer_id, COALESCE(re.currency, '') AS currency,
                        COUNT(DISTINCT IF(re.event_type IN ('purchase','one_time') AND li.amount > 0,
                            re.event_id, NULL)) AS orders,
                        SUM(CASE WHEN re.event_type IN ('refund','chargeback') THEN -ABS(li.amount)
                                 ELSE li.amount END) AS net
                 FROM 202_revenue_events re
                 JOIN 202_revenue_line_items li ON li.event_id = re.event_id AND li.user_id = re.user_id
                 WHERE re.user_id = ? AND re.occurred_at BETWEEN ? AND ? AND re.conv_id IS NULL
                    AND re.event_type IN ('purchase','one_time','refund','chargeback')
                    AND (re.amount > 0 OR re.event_type IN ('refund','chargeback'))
                    AND {$column} IN ($placeholders)
                 GROUP BY {$column}, re.customer_id, {$unit}) AS paid GROUP BY item"
            );
            $this->conn->bind($stmt, 'iii' . str_repeat($field === 'sku' ? 's' : 'i', count($ids)), [
                $userId, $since, $revenueThrough, ...$ids,
            ]);
            foreach ($this->conn->fetchAll($stmt) as $row) {
                foreach ($wanted[$row['item']] as $id) {
                    $stats[$id] = $row;
                }
            }
        }

        return $stats;
    }

    /** Read from the writer so a recently paused pool or newly owned product takes effect immediately. */
    private function rows(string $sql, int ...$ids): array
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, str_repeat('i', count($ids)), $ids);

        return $this->conn->fetchAll($stmt);
    }

    /** @param list<int> $ids */
    private function indexedRows(string $sql, string $key, array $ids, bool $keysOnly = false): array
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, str_repeat('i', count($ids)), $ids);
        $rows = [];
        $this->conn->eachRow($stmt, static function (array $row) use (&$rows, $key, $keysOnly): void {
            $rows[$row[$key]] = $keysOnly ? true : $row;
        });

        return $rows;
    }
}
