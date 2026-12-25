<?php
declare(strict_types=1);

namespace Prosper202\Database\Tables;

use Prosper202\Database\Schema\SchemaBuilder;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\Schema\TableRegistry;

/**
 * Click tracking table definitions.
 */
final class ClickTables
{
    /**
     * Get all click-related table definitions.
     *
     * @return array<SchemaDefinition>
     */
    public static function getDefinitions(): array
    {
        return [
            self::clicks(),
            self::clicksAdvance(),
            self::clicksCounter(),
            self::clicksRecord(),
            self::purLinkExitOrder(),
            self::purLinkPixelFires(),
            self::clicksSite(),
            self::clicksSpy(),
            self::clicksTracking(),
            self::clicksVariable(),
            self::clicksRotator(),
            self::clicksTotal(),
            self::clickLatestVisits(),
            self::clickConsentRefusals(),
            self::clickConsentStates(),
            self::ipRetention(),
            self::clickOpenAiRefs(),
            self::clickRequestFlags(),
            self::clickAgents(),
            self::consentRecords(),
            self::consentNotices(),
            self::reClickBackfill(),
            self::clicksFilterReason(),
            self::repeatVisitOutcomes(),
            self::repeatVisitSuperseded(),
            self::repeatVisitBackfill(),
            self::clicksPublisher(),
            self::clicksAdIds(),
        ];
    }

    public static function clicks(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICKS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICKS . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `aff_campaign_id` mediumint(8) unsigned NOT NULL DEFAULT '0',
                `landing_page_id` mediumint(8) unsigned NOT NULL DEFAULT '0',
                `ppc_account_id` mediumint(8) unsigned NOT NULL,
                `click_cpc` decimal(7,5) NOT NULL,
                `click_payout` decimal(11,5) NOT NULL DEFAULT '0.00000',
                `click_lead` tinyint(1) NOT NULL DEFAULT '0',
                `click_filtered` tinyint(1) NOT NULL DEFAULT '0',
                `click_bot` tinyint(1) NOT NULL DEFAULT '0',
                `click_alp` tinyint(1) NOT NULL DEFAULT '0',
                `click_time` int(10) unsigned NOT NULL,
                `rotator_id` int(10) unsigned NOT NULL DEFAULT '0',
                `rule_id` int(10) unsigned NOT NULL DEFAULT '0',
                KEY `aff_campaign_id` (`aff_campaign_id`),
                KEY `ppc_account_id` (`ppc_account_id`),
                KEY `click_lead` (`click_lead`),
                KEY `click_filtered` (`click_filtered`),
                KEY `click_id` (`click_id`),
                KEY `overview_index` (`user_id`,`click_filtered`,`aff_campaign_id`,`ppc_account_id`),
                KEY `user_id` (`user_id`,`click_lead`),
                KEY `click_alp` (`click_alp`),
                KEY `landing_page_id` (`landing_page_id`),
                KEY `overview_index2` (`user_id`,`click_filtered`,`landing_page_id`,`aff_campaign_id`),
                KEY `rotator_id` (`rotator_id`),
                KEY `user_click_time` (`user_id`,`click_time`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function clicksAdvance(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICKS_ADVANCE,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICKS_ADVANCE . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `text_ad_id` mediumint(8) unsigned NOT NULL DEFAULT '0',
                `keyword_id` bigint(20) unsigned NOT NULL DEFAULT '0',
                `ip_id` bigint(20) unsigned NOT NULL,
                `country_id` bigint(20) unsigned NOT NULL,
                `region_id` bigint(20) unsigned NOT NULL,
                `city_id` bigint(20) unsigned NOT NULL,
                `platform_id` bigint(20) unsigned NOT NULL,
                `browser_id` bigint(20) unsigned NOT NULL,
                `device_id` bigint(20) unsigned NOT NULL,
                `isp_id` bigint(20) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`click_id`),
                KEY `text_ad_id` (`text_ad_id`),
                KEY `keyword_id` (`keyword_id`),
                KEY `ip_id` (`ip_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function clicksCounter(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICKS_COUNTER,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICKS_COUNTER . "` (
                `click_id` bigint(20) unsigned NOT NULL auto_increment,
                PRIMARY KEY (`click_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function clicksRecord(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICKS_RECORD,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICKS_RECORD . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `click_id_public` bigint(20) unsigned NOT NULL,
                `click_cloaking` tinyint(1) NOT NULL default '0',
                `click_in` tinyint(1) NOT NULL default '0',
                `click_out` tinyint(1) NOT NULL default '0',
                `click_reviewed` tinyint(1) NOT NULL default '0',
                PRIMARY KEY (`click_id`),
                KEY `click_id_public` (`click_id_public`),
                KEY `click_in` (`click_in`),
                KEY `click_out` (`click_out`),
                KEY `click_cloak` (`click_cloaking`),
                KEY `click_reviewed` (`click_reviewed`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /** Last accepted PurLink click-out per click, serialized by the click lock. */
    public static function purLinkExitOrder(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::PURLINK_EXIT_ORDER,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::PURLINK_EXIT_ORDER . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `landing_page_id` mediumint(8) unsigned NOT NULL,
                `sequence` int(10) unsigned NOT NULL,
                `campaign_id` mediumint(8) unsigned NOT NULL,
                `expires_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`click_id`),
                KEY `user_id` (`user_id`),
                KEY `expires_at` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Ordering for PurLink exits while their proof is valid'"
        );
    }

    /** Conversions a landing page's deferred pixel has already been given. */
    public static function purLinkPixelFires(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::PURLINK_PIXEL_FIRES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::PURLINK_PIXEL_FIRES . "` (
                `conv_id` int(11) unsigned NOT NULL,
                `click_id` bigint(20) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `expires_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`conv_id`),
                KEY `click_id` (`click_id`),
                KEY `user_id` (`user_id`),
                KEY `expires_at` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Deferred PurLink pixels already fired, while their proof is valid'"
        );
    }

    public static function clicksSite(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICKS_SITE,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICKS_SITE . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `click_referer_site_url_id` bigint(20) unsigned NOT NULL DEFAULT '0',
                `click_landing_site_url_id` bigint(20) unsigned NOT NULL DEFAULT '0',
                `click_outbound_site_url_id` bigint(20) unsigned NOT NULL DEFAULT '0',
                `click_cloaking_site_url_id` bigint(20) unsigned NOT NULL DEFAULT '0',
                `click_redirect_site_url_id` bigint(20) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`click_id`),
                KEY `click_referer_site_url_id` (`click_referer_site_url_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function clicksSpy(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICKS_SPY,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICKS_SPY . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `aff_campaign_id` mediumint(8) unsigned NOT NULL DEFAULT '0',
                `landing_page_id` mediumint(8) unsigned NOT NULL DEFAULT '0',
                `ppc_account_id` mediumint(8) unsigned NOT NULL,
                `click_cpc` decimal(4,2) NOT NULL,
                `click_payout` decimal(8,2) NOT NULL DEFAULT '0.00000',
                `click_lead` tinyint(1) NOT NULL default '0',
                `click_filtered` tinyint(1) NOT NULL default '0',
                `click_bot` tinyint(1) NOT NULL default '0',
                `click_alp` tinyint(1) NOT NULL default '0',
                `click_time` int(10) unsigned NOT NULL,
                KEY `ppc_account_id` (`ppc_account_id`),
                KEY `click_lead` (`click_lead`),
                KEY `click_filtered` (`click_filtered`),
                KEY `click_id` (`click_id`),
                KEY `aff_campaign_id` (`aff_campaign_id`),
                KEY `overview_index` (`user_id`,`click_filtered`,`aff_campaign_id`,`ppc_account_id`,`click_lead`),
                KEY `user_lead` (`user_id`,`click_lead`),
                KEY `click_alp` (`click_alp`),
                KEY `landing_page_id` (`landing_page_id`),
                KEY `overview_index2` (`user_id`,`click_filtered`,`landing_page_id`,`aff_campaign_id`),
                INDEX (click_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function clicksTracking(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICKS_TRACKING,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICKS_TRACKING . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `c1_id` bigint(20) NOT NULL,
                `c2_id` bigint(20) NOT NULL,
                `c3_id` bigint(20) NOT NULL,
                `c4_id` bigint(20) NOT NULL,
                `customer_id` bigint(20) unsigned DEFAULT NULL,
                PRIMARY KEY (`click_id`),
                KEY `customer_id` (`customer_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function clicksVariable(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICKS_VARIABLE,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICKS_VARIABLE . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `variable_set_id` bigint(20) unsigned NOT NULL,
                KEY `custom_variable_id` (`variable_set_id`),
                KEY `click_id` (`click_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function clicksRotator(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICKS_ROTATOR,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICKS_ROTATOR . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `rotator_id` bigint(20) unsigned NOT NULL,
                `rule_id` bigint(20) unsigned NOT NULL,
                `rule_redirect_id` bigint(20) unsigned NOT NULL,
                PRIMARY KEY (`click_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * A re-clicked click's latest visit time (LatestVisit::isLatest()): one
     * row per click with more than one 202_clicks row, kept by the re-click
     * in its transaction, written for the re-clicks before 1.9.79 by
     * ReClickBackfill, and deleted with the click (ClickRetention). click_id
     * is 202_clicks.click_id's type: a narrower key clamps large ids into
     * one row under the app's empty sql_mode.
     */
    public static function clickLatestVisits(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICK_LATEST_VISITS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICK_LATEST_VISITS . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `click_time` int(10) unsigned NOT NULL,
                PRIMARY KEY (`click_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The clicks a request withheld consent for, a visit of the click or a
     * conversion's own request (Prosper202\Identity\ConsentRefusal): one
     * row per such click, from 1.9.80 on, written with the request that
     * withheld and deleted with the click (ClickRetention); refused_at is
     * for the record, no reader decides by it. click_id is 202_clicks.click_id's type.
     */
    public static function clickConsentRefusals(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICK_CONSENT_REFUSALS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICK_CONSENT_REFUSALS . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `refused_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`click_id`),
                KEY `refused_at` (`refused_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * What a click's visitor had answered about consent, from 1.9.83 on
     * (Prosper202\Consent\ConsentState): 'granted', or 'pending' for one the
     * account asks first who had not answered. No row: no answer, and none
     * was needed. A refusal is 202_click_consent_refusals' and wins over a
     * row here. Deleted with the click (ClickRetention).
     */
    public static function clickConsentStates(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICK_CONSENT_STATES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICK_CONSENT_STATES . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `state` varchar(8) NOT NULL,
                `answered_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`click_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * How far each account's address window has shortened its clicks'
     * addresses: every click before through_time is done
     * (Prosper202\Privacy\AccountRetention, 1.9.83).
     */
    public static function ipRetention(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::IP_RETENTION,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::IP_RETENTION . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `through_time` int(10) unsigned NOT NULL,
                PRIMARY KEY (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Each consent choice a visitor made on a landing page, from 1.9.81 on
     * (Prosper202\Consent\ConsentIntake): which click it was made on, the
     * answer (granted, refused, withdrawn), where it came from (the built-in
     * banner, the page's own call, an IAB TCF or Google Consent Mode tool)
     * and, for the banner, the notice the visitor was shown
     * (202_consent_notices). It is the operator's record that consent was
     * given (GDPR art. 7(1)), so it holds no address or identifier beyond
     * the click's id. Deleted with the click (ClickRetention); read by
     * Personal settings' counts by (user_id, created_at).
     */
    public static function consentRecords(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CONSENT_RECORDS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CONSENT_RECORDS . "` (
                `consent_record_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `click_id` bigint(20) unsigned NOT NULL,
                `landing_page_id` mediumint(8) unsigned NOT NULL,
                `choice` varchar(16) NOT NULL,
                `source` varchar(16) NOT NULL,
                `notice_hash` char(64) DEFAULT NULL,
                `created_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`consent_record_id`),
                KEY `click_id` (`click_id`),
                KEY `user_created` (`user_id`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The wording of each consent notice an account's banner showed, by its
     * hash (Prosper202\Consent\BannerSettings::noticeHash()), kept so a
     * record in 202_consent_records shows what the visitor agreed to after
     * the wording changes. Written once, when the first choice is recorded
     * under that wording.
     */
    public static function consentNotices(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CONSENT_NOTICES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CONSENT_NOTICES . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `notice_hash` char(64) COLLATE utf8mb4_bin NOT NULL,
                `notice` text NOT NULL,
                `first_seen` int(10) unsigned NOT NULL,
                PRIMARY KEY (`user_id`, `notice_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The ChatGPT Ads pixel's browser reference (its __obref cookie) for a
     * click whose landing page loads the pixel (Prosper202\Click\
     * OpenAiBrowserRef): one row per click, from 1.9.81 on, written by
     * MysqlClickRepository from the page's request and removed when the
     * visitor withdraws consent there, and deleted with the click
     * (ClickRetention). The ChatGPT Ads destination sends it as user.obref.
     * click_id is 202_clicks.click_id's type.
     */
    public static function clickOpenAiRefs(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICK_OPENAI_REFS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICK_OPENAI_REFS . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `obref` varchar(255) COLLATE utf8mb4_bin NOT NULL,
                `recorded_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`click_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The request headers bot checks read, for a click from 1.9.81 on
     * (Prosper202\Click\RequestHeaderFlags): one row per click, written by
     * MysqlClickRepository, deleted with the click (ClickRetention) or, sooner,
     * once recorded_at (the click's time) is older than user 1's
     * user_request_headers_days (RequestFlagsRetention). Codes, bits and an
     * app's package name only: no raw header is kept. A click a tracking
     * template's hit recorded keeps that request's row, under its own entry;
     * a landing page's script that takes a click already recorded, and any
     * writer that passes no flags, writes none, so no row is "not taken or
     * expired", not "no headers".
     */
    public static function clickRequestFlags(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICK_REQUEST_FLAGS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICK_REQUEST_FLAGS . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `entry` tinyint(3) unsigned NOT NULL,
                `http_version` tinyint(3) unsigned NOT NULL DEFAULT '0',
                `fetch_dest` tinyint(3) unsigned NOT NULL DEFAULT '0',
                `fetch_mode` tinyint(3) unsigned NOT NULL DEFAULT '0',
                `fetch_site` tinyint(3) unsigned NOT NULL DEFAULT '0',
                `ch_platform` tinyint(3) unsigned NOT NULL DEFAULT '0',
                `chrome_major` smallint(5) unsigned NOT NULL DEFAULT '0',
                `flags` smallint(5) unsigned NOT NULL DEFAULT '0',
                `requested_with` varchar(128) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `recorded_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`click_id`),
                KEY `recorded_at` (`recorded_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The AI agent a click came from (Prosper202\Click\ClickAgent), for a
     * click from 1.9.82 on: agent_id is AgentCatalog's, proof 1 when only the
     * request says so and 2 when it came from an address the agent's operator
     * publishes. One row per such click and none for any other, written by
     * MysqlClickRepository and deleted with the click (ClickRetention).
     */
    public static function clickAgents(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICK_AGENTS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICK_AGENTS . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `agent_id` tinyint(3) unsigned NOT NULL,
                `proof` tinyint(3) unsigned NOT NULL,
                PRIMARY KEY (`click_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The 1.9.79 re-click backfill's walk (Prosper202\Click\ReClickBackfill):
     * one row for the installation, written by the upgrade, or none on an
     * install that never had re-clicks written before 1.9.79. stopped_at came
     * in 1.9.81, reconciled by that rung.
     */
    public static function reClickBackfill(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::RECLICK_BACKFILL,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::RECLICK_BACKFILL . "` (
                `backfill_id` tinyint(3) unsigned NOT NULL,
                `next_click_id` bigint(20) unsigned NOT NULL DEFAULT '0',
                `through_click_id` bigint(20) unsigned NOT NULL,
                `started_at` int(10) unsigned NOT NULL,
                `finished_at` int(10) unsigned DEFAULT NULL,
                `reclicked_clicks` bigint(20) unsigned NOT NULL DEFAULT '0',
                `same_second_ties` bigint(20) unsigned NOT NULL DEFAULT '0',
                `mixed_accounts` bigint(20) unsigned NOT NULL DEFAULT '0',
                `failed_click_id` bigint(20) unsigned DEFAULT NULL,
                `failed_runs` int(10) unsigned NOT NULL DEFAULT '0',
                `failing_since` int(10) unsigned DEFAULT NULL,
                `skipped_clicks` bigint(20) unsigned NOT NULL DEFAULT '0',
                `last_skipped_click_id` bigint(20) unsigned DEFAULT NULL,
                `stopped_at` int(10) unsigned DEFAULT NULL,
                PRIMARY KEY (`backfill_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Why a filtered click is filtered (Prosper202\Click\Filter\ClickFilterVerdict):
     * one row per filtered click recorded from 1.9.79 on, written by
     * MysqlClickRepository and deleted with the click (ClickRetention). A
     * filtered click without one was recorded before, or is a bot, which
     * 202_clicks.click_bot says. entry_id is the list entry of a filter_list
     * click, 0 for the others.
     */
    public static function clicksFilterReason(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICKS_FILTER_REASON,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICKS_FILTER_REASON . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `filter_reason` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `entry_id` int(10) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`click_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * What a show=real or show=filtered report reads differently from
     * 202_dataengine: one row for each repeat visit that has a conversion or
     * goal outcome, naming the click it counts on, and one for each real
     * click such outcomes were moved to, with its value once they are
     * combined. Derived by Prosper202\Click\RepeatVisitOutcomes, read by
     * Prosper202\DataEngine\ShowRows, deleted with the click.
     */
    public static function repeatVisitOutcomes(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::REPEAT_VISIT_OUTCOMES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::REPEAT_VISIT_OUTCOMES . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `campaign_id` mediumint(8) unsigned NOT NULL DEFAULT '0',
                `click_time` int(10) unsigned NOT NULL,
                `counted_click_id` bigint(20) unsigned NOT NULL,
                `is_repeat` tinyint(1) unsigned NOT NULL,
                `has_outcomes` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `leads` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `income` decimal(35,5) NOT NULL DEFAULT '0.00000',
                `cost_moved` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `cost_added` decimal(29,5) NOT NULL DEFAULT '0.00000',
                PRIMARY KEY (`click_id`),
                KEY `counted_click_id` (`counted_click_id`),
                KEY `user_click_time` (`user_id`,`click_time`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The conversions that count on the click they were recorded on and not
     * in a show=real report, because another conversion replaces them there
     * once a repeat visit's outcomes are combined with the real click's
     * (Prosper202\Click\RepeatVisitOutcomes). click_id is the click counted on.
     */
    public static function repeatVisitSuperseded(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::REPEAT_VISIT_SUPERSEDED,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::REPEAT_VISIT_SUPERSEDED . "` (
                `conv_id` int(11) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `click_id` bigint(20) unsigned NOT NULL,
                `superseded_by` int(11) unsigned DEFAULT NULL,
                PRIMARY KEY (`conv_id`),
                KEY `click_id` (`click_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * How far the cron job has worked out 202_repeat_visit_outcomes for the
     * repeat visits recorded before 1.9.82 (Prosper202\Click\RepeatVisitBackfill):
     * one row for the installation, written by the upgrade, or none on an
     * install that had no filtered click to look at.
     */
    public static function repeatVisitBackfill(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::REPEAT_VISIT_BACKFILL,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::REPEAT_VISIT_BACKFILL . "` (
                `backfill_id` tinyint(3) unsigned NOT NULL,
                `next_click_id` bigint(20) unsigned NOT NULL DEFAULT '0',
                `through_click_id` bigint(20) unsigned NOT NULL,
                `started_at` int(10) unsigned NOT NULL,
                `finished_at` int(10) unsigned DEFAULT NULL,
                `worked_out_clicks` bigint(20) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`backfill_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The publisher a click arriving on a publisher link (t202pubid) is
     * credited to (Prosper202\Click\PublisherCredit): one row per credited
     * click from 1.9.80 on, written by MysqlClickRepository and deleted with
     * the click (ClickRetention). The click itself stays its link's account's.
     */
    public static function clicksPublisher(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICKS_PUBLISHER,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICKS_PUBLISHER . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `publisher_user_id` mediumint(8) unsigned NOT NULL,
                `tracker_id_public` bigint(20) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`click_id`),
                KEY `publisher_user_id` (`publisher_user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Which clicks carry an ad click id (Prosper202\Click\AdClickIdIndex):
     * a row for each id a click keeps in 202_google, from 1.9.80 on, keyed
     * by the first 8 bytes of the id's SHA-256. Written with the click by
     * MysqlClickRepository and deleted with it (ClickRetention).
     */
    public static function clicksAdIds(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICKS_AD_IDS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICKS_AD_IDS . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `id_hash` binary(8) NOT NULL,
                PRIMARY KEY (`click_id`,`id_hash`),
                KEY `id_hash` (`id_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function clicksTotal(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICKS_TOTAL,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICKS_TOTAL . "` (
                `click_count` int(20) unsigned NOT NULL default '0',
                PRIMARY KEY (`click_count`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }
}
