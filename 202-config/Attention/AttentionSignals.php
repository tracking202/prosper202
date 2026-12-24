<?php

declare(strict_types=1);

namespace Prosper202\Attention;

use Api\V3\Controllers\ReportsController;
use Prosper202\Alerts\AlertRun;
use Prosper202\Alerts\AlertText;
use Prosper202\Alerts\MysqlAlertStore;
use Prosper202\Conversion\PostbackAuth\PostbackAuthNotice;
use Prosper202\Database\Connection;
use Prosper202\Notifications\OutboxBacklog;
use Prosper202\OfflineConversion\LegacyGoogleFeedFetches;

/**
 * What needs attention on an account, one read per signal: Home's panel and
 * notices, and GET /dashboard/attention (AttentionList), ask here, so the two
 * say the same. A read that fails throws; what to do then is the caller's.
 */
final class AttentionSignals
{
    /** The money-loss alerts raised in the last ALERT_DAYS. */
    public const ALERTS = 'alerts';
    /** Conversion postbacks queued for traffic sources and left unsent. */
    public const POSTBACKS_UNSENT = 'postbacks_unsent';
    /** Postbacks and pixels accepted without the account's token, or refused for want of it. */
    public const POSTBACK_TOKEN = 'postback_token';
    /** Google Ads still fetching a conversion feed that no longer sends any. */
    public const GOOGLE_FEED = 'google_feed';
    /** Campaigns Analyze › Wasted Spend is sure lose money, over the last LOSING_DAYS. */
    public const LOSING_CAMPAIGNS = 'losing_campaigns';

    /** Every signal, in the order they are listed. */
    public const SIGNALS = [
        self::ALERTS, self::POSTBACKS_UNSENT, self::POSTBACK_TOKEN, self::GOOGLE_FEED, self::LOSING_CAMPAIGNS,
    ];

    public const ALERT_DAYS = 7;
    public const LOSING_DAYS = 7;
    /** The most of each signal a list shows. */
    public const LISTED = 10;

    public const GOOGLE_FEED_PAGE = 'tracking202/setup/offline_conversions.php#old-feed';
    public const POSTBACKS_UNSENT_PAGE = '202-account/administration.php#autocron';

    public function __construct(private readonly Connection $conn, private readonly int $userId)
    {
    }

    /** @return list<array<string, mixed>> MysqlAlertStore::recent()'s rows */
    public function alertRows(int $now, bool $withDismissed, int $limit = self::LISTED): array
    {
        return (new MysqlAlertStore($this->conn))
            ->recent($this->userId, $now - self::ALERT_DAYS * 86400, $limit, $withDismissed);
    }

    /** @param array<string, mixed> $alert a row of MysqlAlertStore::recent() */
    public static function alertItem(array $alert, int $now): AttentionItem
    {
        $kind = $alert['kind'];

        return (new AttentionItem(
            self::ALERTS,
            $alert['kind_key'],
            $alert['alert_id'],
            $alert['alert_id'],
            $kind === null ? 'Alert' : $kind->title(),
            $alert['message'],
            AlertRun::isGoingOn($alert['last_seen_at'], $now),
            $alert['campaign_id'],
            $kind === null ? '202-account/account.php#money-loss-alerts' : $kind->page($alert['campaign_id']),
            $kind === null ? 'Open your alerts' : $kind->pageLabel(),
            $alert['first_seen_at'],
            $alert['last_seen_at'],
            $alert['actions'],
        ))->dismissed($alert['dismissed_at'], null);
    }

    public function postbacksUnsent(int $now): ?AttentionItem
    {
        $backlog = OutboxBacklog::read($this->conn, $now, $this->userId);
        if ($backlog['warning'] === null) {
            return null;
        }
        // The cron job's last run: a queue that is sent and then stops again is another incident.
        $incident = $backlog['cron_last_run'] ?? 0;

        return new AttentionItem(
            self::POSTBACKS_UNSENT,
            self::POSTBACKS_UNSENT,
            $incident,
            $incident,
            'Conversion postbacks are not being sent',
            $backlog['warning'],
            true,
            0,
            self::POSTBACKS_UNSENT_PAGE,
            'Open Settings',
            $backlog['oldest_due_at'],
            $now,
        );
    }

    public function postbackToken(int $now, \DateTimeZone $zone, string $logAs): ?AttentionItem
    {
        $notice = PostbackAuthNotice::read($this->conn, $this->userId, $now, $zone, $logAs);

        return $notice === null ? null : self::postbackTokenItem($notice);
    }

    public static function postbackTokenItem(PostbackAuthNotice $notice): AttentionItem
    {
        return new AttentionItem(
            self::POSTBACK_TOKEN,
            $notice->kind,
            $notice->incident,
            $notice->incident,
            $notice->title,
            $notice->text,
            true,
            0,
            PostbackAuthNotice::PAGE,
            $notice->linkLabel,
        );
    }

    public function googleFeed(int $now): ?AttentionItem
    {
        $waiting = (new LegacyGoogleFeedFetches($this->conn))->waiting($this->userId, $now);
        if ($waiting === 0) {
            return null;
        }

        return new AttentionItem(
            self::GOOGLE_FEED,
            self::GOOGLE_FEED,
            $waiting,
            $waiting,
            'Your Google Ads conversion uploads have stopped.',
            'Google Ads is still fetching ' . ($waiting === 1 ? 'a scheduled feed' : $waiting . ' scheduled feeds')
                . ' from before your upgrade, which no longer ' . ($waiting === 1 ? 'sends' : 'send') . ' conversions.',
            true,
            0,
            self::GOOGLE_FEED_PAGE,
            'Move ' . ($waiting === 1 ? 'it' : 'them') . ' over',
        );
    }

    /**
     * The campaigns Analyze › Wasted Spend judges are losing money (GET
     * /reports/waste, its `waste` verdict), the biggest loss first. Clicks
     * with no campaign are left out: there is no campaign to look at.
     *
     * @return list<AttentionItem>
     * @throws \Api\V3\Exception\ValidationException when they cannot be judged (revenue in several currencies)
     */
    public function losingCampaigns(ReportsController $reports, int $now): array
    {
        $report = $reports->waste([
            'breakdown' => 'campaign',
            'period' => 'last' . self::LOSING_DAYS,
            'verdict' => 'waste',
            'limit' => (string) ReportsController::BREAKDOWN_MAX_LIMIT,
        ], $now);
        $currency = (string) $report['currency'];
        $items = [];
        foreach ($report['data'] as $row) {
            $campaignId = (int) $row['id'];
            if ($campaignId <= 0) {
                continue;
            }
            $figures = [
                'total_cost' => round((float) $row['total_cost'], 2),
                'total_income' => round((float) $row['total_income'], 2),
                'total_leads' => (int) $row['total_leads'],
                'overspend' => round((float) $row['overspend'], 2),
                'sure' => (int) $row['sure'],
                'currency' => $currency,
                'days' => self::LOSING_DAYS,
            ];
            $items[] = new AttentionItem(
                self::LOSING_CAMPAIGNS,
                'losing_campaign',
                $campaignId,
                0,
                'Campaign losing money',
                sprintf(
                    '%s (campaign #%d) cost %s in the last %d days and brought in %s, from %s conversion%s:'
                    . ' %d%% sure it is losing money, about %s of it wasted.',
                    (string) ($row['name'] ?? 'A campaign'),
                    $campaignId,
                    AlertText::money($figures['total_cost'], $currency),
                    self::LOSING_DAYS,
                    AlertText::money($figures['total_income'], $currency),
                    number_format($figures['total_leads']),
                    $figures['total_leads'] === 1 ? '' : 's',
                    $figures['sure'],
                    AlertText::money($figures['overspend'], $currency)
                ),
                true,
                $campaignId,
                'tracking202/analyze/wasted_spend.php?breakdown=campaign',
                'See what it wasted (Analyze › Wasted Spend)',
                figures: $figures,
            );
        }

        return $items;
    }
}
