<?php

declare(strict_types=1);

namespace Tests\Click;

use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickRollupSql;
use Tests\Report\ScratchReportDatabase;

/**
 * Real clicks, repeat visits and their outcomes on the scratch database, as
 * the click path and the conversion writer leave them: conversions go
 * through MysqlConversionRepository, a postback's click side through
 * p202ApplyConversionClickSide(), and every click is rolled up.
 */
trait RepeatVisitFixture
{
    use ScratchReportDatabase;

    private const USER = 990871;
    private const OTHER = 990872;
    private const CAMPAIGN = 990871;
    private const SECOND_CAMPAIGN = 990872;
    private const OTHERS_CAMPAIGN = 990873;
    private const ACCUMULATE_CAMPAIGN = 990874;
    private const FIRST_CLICK = 99087100;
    private const LAST_CLICK = 99087199;
    private const GOAL = 990871;
    private const VISITOR = 990871;
    private const IP = 990871;
    private const SECOND_IP = 990872;
    private const ADDRESSES = [self::IP, self::SECOND_IP];

    private static int $base = 0;

    private static function conn(): Connection
    {
        return new Connection(self::requireScratch());
    }

    private static function cleanUp(): void
    {
        $clicks = self::FIRST_CLICK . ' AND ' . self::LAST_CLICK;
        foreach (['202_clicks', '202_clicks_spy', '202_clicks_advance', '202_clicks_record', '202_clicks_tracking',
            '202_clicks_site', '202_clicks_rotator', '202_click_latest_visits', '202_dataengine', '202_clicks_visitor',
            '202_clicks_filter_reason', '202_cpa_trackers', '202_conversion_logs', '202_repeat_visit_outcomes',
            '202_repeat_visit_superseded'] as $table) {
            self::q("DELETE FROM $table WHERE click_id BETWEEN $clicks");
        }
        foreach ([self::USER, self::OTHER] as $user) {
            foreach (['202_aff_campaigns', '202_dirty_hours', '202_users', '202_users_pref', '202_goals',
                '202_goal_outcomes', '202_rotators', '202_click_filter_settings'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $user");
            }
        }
        self::q('DELETE FROM 202_ips WHERE ip_id IN (' . implode(', ', self::ADDRESSES) . ')');
        self::q('DELETE FROM 202_repeat_visit_backfill');
    }

    private static function seedAccounts(): void
    {
        self::$base = (intdiv(time(), 86400) - 3) * 86400 + 10 * 3600;
        foreach ([self::USER, self::OTHER] as $user) {
            self::user($user);
            self::row('202_users_pref', ['user_id' => $user, 'user_account_currency' => 'USD', 'user_pref_show' => 'real',
                'user_pref_limit' => 50, 'user_pref_breakdown' => 'day', 'user_pref_time_predefined' => 'last7']);
        }
        $campaigns = [[self::CAMPAIGN, self::USER, 'replace'], [self::SECOND_CAMPAIGN, self::USER, 'replace'],
            [self::OTHERS_CAMPAIGN, self::OTHER, 'replace'], [self::ACCUMULATE_CAMPAIGN, self::USER, 'accumulate']];
        foreach ($campaigns as [$id, $user, $mode]) {
            self::row('202_aff_campaigns', [
                'aff_campaign_id' => $id, 'user_id' => $user, 'aff_network_id' => 0, 'aff_campaign_name' => "Offer $id",
                'aff_campaign_url' => 'https://offer.example/' . $id, 'aff_campaign_payout' => 10,
                'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => self::$base, 'payout_mode' => $mode,
            ]);
        }
        self::row('202_goals', ['goal_id' => self::GOAL, 'user_id' => self::USER, 'scope' => 'account', 'name' => 'Trial started',
            'current_version' => 1, 'created_at' => self::$base, 'updated_at' => self::$base]);
        foreach (self::ADDRESSES as $i => $ip) {
            self::row('202_ips', ['ip_id' => $ip, 'ip_address' => '198.51.100.' . ($i + 1), 'location_id' => 0]);
        }
        self::row('202_rotators', ['id' => self::USER, 'public_id' => self::USER, 'user_id' => self::USER, 'name' => 'Rotator']);
    }

    /**
     * A click at $minute past the base hour, id FIRST_CLICK + $n.
     *
     * @param array{user?: int, campaign?: int, reason?: string|null, bot?: int, visitor?: int|null, ip?: int, cpc?: string, cpa?: bool, lead?: int, payout?: string, rule?: int, redirect?: int} $o
     */
    private static function click(int $n, int $minute, array $o = []): int
    {
        $id = self::FIRST_CLICK + $n;
        $user = $o['user'] ?? self::USER;
        $reason = $o['reason'] ?? null;
        $bot = $o['bot'] ?? 0;
        $row = [
            'click_id' => $id, 'user_id' => $user, 'aff_campaign_id' => $o['campaign'] ?? self::CAMPAIGN, 'landing_page_id' => 0,
            'ppc_account_id' => 0, 'click_cpc' => $o['cpc'] ?? '0.50000', 'click_payout' => $o['payout'] ?? '10',
            'click_time' => self::$base + $minute * 60, 'click_filtered' => $reason !== null || $bot === 1 ? 1 : 0,
            'click_bot' => $bot, 'click_lead' => $o['lead'] ?? 0,
        ];
        self::row('202_clicks', $row);
        self::row('202_clicks_spy', $row);
        self::row('202_clicks_advance', ['click_id' => $id, 'text_ad_id' => 0, 'keyword_id' => 0, 'ip_id' => $o['ip'] ?? self::IP,
            'country_id' => 0, 'region_id' => 0, 'city_id' => 0, 'platform_id' => 0, 'browser_id' => 0, 'device_id' => 0]);
        self::row('202_clicks_tracking', ['click_id' => $id, 'c1_id' => 0, 'c2_id' => 0, 'c3_id' => 0, 'c4_id' => 0]);
        self::row('202_clicks_record', ['click_id' => $id, 'click_id_public' => $id, 'click_out' => 1]);
        self::row('202_clicks_site', ['click_id' => $id]);
        self::row('202_clicks_rotator', ['click_id' => $id, 'rotator_id' => self::USER, 'rule_id' => $o['rule'] ?? 0,
            'rule_redirect_id' => $o['redirect'] ?? 0]);
        LatestVisit::refresh(self::conn(), $id);
        $visitor = array_key_exists('visitor', $o) ? $o['visitor'] : self::VISITOR;
        if ($visitor !== null) {
            self::row('202_clicks_visitor', ['click_id' => $id, 'user_id' => $user, 'visitor_key' => $visitor, 'click_time' => $row['click_time']]);
        }
        if ($reason !== null) {
            self::row('202_clicks_filter_reason', ['click_id' => $id, 'filter_reason' => $reason]);
        }
        if ($o['cpa'] ?? false) {
            self::row('202_cpa_trackers', ['click_id' => $id, 'tracker_id_public' => 1]);
        }
        ClickRollupSql::rollUpClick(self::conn(), $id);

        return $id;
    }

    /** @param array<string, mixed> $data @param string|null $cpa the postback's click side, with its cost per action ('' none) */
    private static function convert(int $click, string $amount, array $data = [], int $user = self::USER, ?string $cpa = null): int
    {
        $repository = new MysqlConversionRepository(self::conn());
        $side = $cpa === null ? null : static function (int $id) use ($cpa): void {
            self::assertTrue(p202ApplyConversionClickSide(self::requireScratch(), $id, $cpa));
        };
        $result = $repository->record($user, $data + [
            'click_id' => $click, 'payout' => $amount, 'source' => 'postback', 'conv_time' => self::$base + 7200,
        ], MatchMethod::CLICK_ID, $side);
        self::assertTrue($result['clickFound']);

        return (int) $result['convId'];
    }

    /** The goal reached on the click: its outcome row and the unpaid ledger row GoalEngine writes with it. */
    private static function reachGoal(int $click): int
    {
        $conv = self::convert($click, '0', ['source' => 'goal', 'source_ref' => 'goal:' . self::GOAL . ':1', 'payable' => false,
            'dedupe_key' => 'goal:' . self::GOAL . ':1:1:' . $click, 'skip_ltv' => true, 'skip_bridge' => true]);
        self::row('202_goal_outcomes', ['user_id' => self::USER, 'subject_type' => 'click', 'subject_id' => $click,
            'goal_id' => self::GOAL, 'goal_version' => 1, 'n' => 1, 'event_id' => 'e' . $click, 'reached_at' => self::$base + 7200,
            'value_source' => 'none', 'conversion_id' => $conv, 'created_at' => self::$base]);

        return $conv;
    }

    /** @return array{from: int, to: int} */
    private static function window(): array
    {
        return ['from' => self::$base - 86400, 'to' => self::$base + 86400];
    }
}
