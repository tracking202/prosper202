<?php

declare(strict_types=1);

namespace Prosper202\Setup;

use Prosper202\Database\Connection;
use Prosper202\Setup\TrackingCheck\TrackingCheck;

/**
 * How far an account is from its first recorded conversion, read from its own
 * records: the one answer behind Home's "Get started", GET /setup/progress
 * and `p202 setup progress`.
 *
 * `complete` is the checklist done, which a test conversion through the
 * network's URL is enough for. The install's own check is not: it says the
 * install works, not that the network was given a URL that does.
 * `activated` is stricter: a click and a conversion of the account's own, not
 * the test account's.
 */
final class SetupProgress
{
    /** In the order they are done. */
    public const STEPS = ['traffic_source', 'campaign', 'link', 'click', 'conversion'];
    public const REAL = 'real';
    public const TEST = 'test';

    /** Where each step is done, from the install's directory. */
    private const PAGES = [
        'traffic_source' => 'tracking202/setup/ppc_accounts.php',
        'campaign' => 'tracking202/setup/aff_campaigns.php',
        'link' => 'tracking202/setup/get_trackers.php',
        'click' => 'tracking202/setup/get_trackers.php',
        'conversion' => 'tracking202/setup/get_postback.php#test-conversion',
    ];

    private function __construct()
    {
    }

    /**
     * @return array{complete: bool, activated: bool, activated_at: int|null, done: int, total: int, next: string|null, steps: list<array<string, mixed>>}
     */
    public static function read(Connection $conn, int $userId): array
    {
        // A source or category that was removed, or is another account's, leaves its rows unusable.
        $source = self::first($conn, $userId, 'SELECT a.ppc_account_id AS id, a.ppc_account_name AS name FROM 202_ppc_accounts a'
            . ' JOIN 202_ppc_networks n ON a.ppc_network_id = n.ppc_network_id AND n.user_id = a.user_id'
            . ' WHERE a.user_id = ? AND a.ppc_account_deleted = 0 AND n.ppc_network_deleted = 0 ORDER BY a.ppc_account_id LIMIT 1');
        $campaign = self::first($conn, $userId, 'SELECT c.aff_campaign_id AS id, c.aff_campaign_name AS name FROM 202_aff_campaigns c'
            . ' JOIN 202_aff_networks n ON c.aff_network_id = n.aff_network_id AND n.user_id = c.user_id'
            . ' WHERE c.user_id = ? AND c.aff_campaign_deleted = 0 AND n.aff_network_deleted = 0 ORDER BY c.aff_campaign_id LIMIT 1');
        $link = self::link($conn, $userId, self::id($campaign) ?? 0);
        $click = self::click($conn, $userId);
        $conversion = self::conversion($conn, $userId)
            // A lead older than the ledger has no row there until the backfill reaches its click.
            ?? self::first($conn, $userId, 'SELECT NULL AS id, NULL AS at FROM DUAL WHERE EXISTS (SELECT 1 FROM 202_clicks WHERE user_id = ? AND click_lead = 1)');
        $test = $userId >= 1 && $userId <= TestAccount::MAX_OPERATOR ? self::conversion(
            $conn,
            TestAccount::idFor($userId),
            " AND (transaction_id IS NULL OR transaction_id NOT LIKE '" . TrackingCheck::OWN_TRANSACTION . "%')"
        ) : null;

        $counted = $conversion ?? $test;
        $steps = [
            self::step('traffic_source', $source !== null, null, ['ppc_account_id' => self::id($source), 'name' => $source['name'] ?? null]),
            self::step('campaign', $campaign !== null, null, ['aff_campaign_id' => self::id($campaign), 'name' => $campaign['name'] ?? null]),
            self::step('link', $link !== null, null, ['tracker_id' => self::id($link)]),
            // Clicks past the retention cut-off are deleted; the conversion one led to says there was one.
            self::step('click', $click !== null || $conversion !== null, self::at($click), ['click_id' => self::id($click)]),
            self::step('conversion', $counted !== null, self::at($counted), [
                'conversion_id' => self::id($counted),
                'from' => $conversion !== null ? self::REAL : ($test !== null ? self::TEST : null),
            ]),
        ];
        $left = array_values(array_filter($steps, static fn (array $step): bool => !$step['done']));

        return [
            'complete' => $left === [],
            'activated' => $conversion !== null,
            'activated_at' => self::at($conversion),
            'done' => count($steps) - count($left),
            'total' => count($steps),
            'next' => $left[0]['id'] ?? null,
            'steps' => $steps,
        ];
    }

    /**
     * The link to put in the ad: a tracker stays when a record it names is
     * removed, and its redirect still sends visitors there, so only one whose
     * records are all usable counts. The named campaign's comes first.
     *
     * @return array<string, mixed>|null
     */
    private static function link(Connection $conn, int $userId, int $campaignId): ?array
    {
        return self::first($conn, $userId, 'SELECT t.tracker_id AS id FROM 202_trackers t'
            . ' LEFT JOIN 202_aff_campaigns c ON c.aff_campaign_id = t.aff_campaign_id AND c.user_id = t.user_id AND c.aff_campaign_deleted = 0'
            . ' LEFT JOIN 202_aff_networks cn ON cn.aff_network_id = c.aff_network_id AND cn.user_id = t.user_id AND cn.aff_network_deleted = 0'
            . ' LEFT JOIN 202_landing_pages lp ON lp.landing_page_id = t.landing_page_id AND lp.user_id = t.user_id AND lp.landing_page_deleted = 0'
            . ' LEFT JOIN 202_rotators r ON r.id = t.rotator_id AND r.user_id = t.user_id'
            . ' LEFT JOIN 202_ppc_accounts a ON a.ppc_account_id = t.ppc_account_id AND a.user_id = t.user_id AND a.ppc_account_deleted = 0'
            . ' LEFT JOIN 202_ppc_networks an ON an.ppc_network_id = a.ppc_network_id AND an.user_id = t.user_id AND an.ppc_network_deleted = 0'
            . ' WHERE t.user_id = ?'
            . ' AND (t.aff_campaign_id = 0 OR cn.aff_network_id IS NOT NULL)'
            . ' AND (t.landing_page_id = 0 OR lp.landing_page_id IS NOT NULL)'
            . ' AND (t.rotator_id = 0 OR r.id IS NOT NULL)'
            . ' AND (t.ppc_account_id = 0 OR an.ppc_network_id IS NOT NULL)'
            . ' ORDER BY t.aff_campaign_id = ? DESC, t.tracker_id LIMIT 1', $campaignId);
    }

    /** @return array<string, mixed>|null the account's first click, at its first visit: read off user_click_time */
    private static function click(Connection $conn, int $userId): ?array
    {
        $row = self::first($conn, $userId, 'SELECT MIN(click_id) AS id, MIN(click_time) AS at FROM 202_clicks WHERE user_id = ?'
            . ' AND click_time = (SELECT MIN(click_time) FROM 202_clicks WHERE user_id = ?)', $userId);

        return isset($row['id']) ? $row : null;
    }

    /**
     * The account's first conversion in the ledger: no refund, and no goal
     * that pays nothing. One replaced since still arrived.
     *
     * @return array<string, mixed>|null
     */
    private static function conversion(Connection $conn, int $userId, string $and = ''): ?array
    {
        return self::first($conn, $userId, 'SELECT conv_id AS id, conv_time AS at FROM 202_conversion_logs'
            . ' WHERE user_id = ? AND deleted = 0 AND payable = 1 AND reverses_conv_id IS NULL' . $and . ' ORDER BY conv_time LIMIT 1');
    }

    /** @return array<string, mixed>|null */
    private static function first(Connection $conn, int $userId, string $sql, int ...$more): ?array
    {
        $stmt = $conn->prepareWrite($sql);
        $conn->bind($stmt, 'i' . str_repeat('i', count($more)), [$userId, ...array_values($more)]);

        return $conn->fetchOne($stmt);
    }

    /**
     * @param array<string, mixed> $facts
     * @return array<string, mixed>
     */
    private static function step(string $id, bool $done, ?int $at, array $facts): array
    {
        return ['id' => $id, 'done' => $done, 'at' => $at, 'page' => self::PAGES[$id]] + $facts;
    }

    /** @param array<string, mixed>|null $row */
    private static function id(?array $row): ?int
    {
        return isset($row['id']) ? (int) $row['id'] : null;
    }

    /** @param array<string, mixed>|null $row */
    private static function at(?array $row): ?int
    {
        return isset($row['at']) ? (int) $row['at'] : null;
    }
}
