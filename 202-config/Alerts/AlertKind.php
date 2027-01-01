<?php

declare(strict_types=1);

namespace Prosper202\Alerts;

/**
 * The money-loss alerts, each named by the webhook event it is queued as
 * (MysqlWebhookRepository::KNOWN_EVENTS lists every value). A new alert adds a
 * case and an AlertDetector.
 */
enum AlertKind: string
{
    case ConversionsStopped = 'alert.conversions_stopped';
    case SpendWithoutConversions = 'alert.spend_without_conversions';
    case PostbackRefusalsSpiked = 'alert.postback_refusals_spiked';
    case ClickIdsMissing = 'alert.click_ids_missing';
    case LinkDown = 'alert.link_down';
    case LinkChanged = 'alert.link_changed';
    /** The settings card's "Send a test alert": no detector raises it. */
    case Test = 'alert.test';

    /** The alerts a detector raises: what a webhook subscribes to to hear of a problem. */
    public const DETECTED = [
        self::ConversionsStopped, self::SpendWithoutConversions, self::PostbackRefusalsSpiked, self::ClickIdsMissing,
        self::LinkDown, self::LinkChanged,
    ];

    /** The key 202_alert_state records the incident under. */
    public function stateKey(): string
    {
        return substr($this->value, strlen('alert.'));
    }

    public function title(): string
    {
        return match ($this) {
            self::ConversionsStopped => 'Conversions stopped',
            self::SpendWithoutConversions => 'Spend with no conversions',
            self::PostbackRefusalsSpiked => 'Postback refusals jumped',
            self::ClickIdsMissing => 'Click IDs missing',
            self::LinkDown => 'Link down',
            self::LinkChanged => 'Link goes somewhere new',
            self::Test => 'Test alert',
        };
    }

    /**
     * The page that shows the problem, from the install's root: the inbound
     * log for conversions that stopped arriving or are refused, the
     * campaign for one that spends without converting, the link checker for
     * clicks that stopped carrying their ad platform's click id, and the
     * links that are watched for one that is down or goes somewhere new.
     */
    public function page(int $campaignId): string
    {
        return match ($this) {
            self::ConversionsStopped => 'tracking202/setup/inbound_log.php',
            self::PostbackRefusalsSpiked => 'tracking202/setup/inbound_log.php?outcome=refused',
            self::SpendWithoutConversions => 'tracking202/setup/aff_campaigns.php?edit_aff_campaign_id=' . $campaignId,
            self::ClickIdsMissing => 'tracking202/setup/check_links.php',
            self::LinkDown, self::LinkChanged => 'tracking202/setup/check_links.php#watched-links',
            self::Test => AlertNotifier::SETTINGS_PAGE,
        };
    }

    public function pageLabel(): string
    {
        return match ($this) {
            self::ConversionsStopped => 'See what its postbacks and pixels last sent (Setup › Inbound Log)',
            self::PostbackRefusalsSpiked => 'See the refused requests and why (Setup › Inbound Log)',
            self::SpendWithoutConversions => 'Open the campaign (Setup › Campaigns)',
            self::ClickIdsMissing => 'Check the ad\'s link (Setup › Check Links)',
            self::LinkDown, self::LinkChanged => 'See the links being watched (Setup › Check Links)',
            self::Test => 'Open your alert settings',
        };
    }
}
