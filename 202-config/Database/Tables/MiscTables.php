<?php
declare(strict_types=1);

namespace Prosper202\Database\Tables;

use Prosper202\Database\Schema\SchemaBuilder;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\Schema\TableRegistry;

/**
 * Miscellaneous table definitions (locations, browsers, devices, export, dataengine, etc.).
 */
final class MiscTables
{
    /**
     * Get all miscellaneous table definitions.
     *
     * @return array<SchemaDefinition>
     */
    public static function getDefinitions(): array
    {
        return [
            // Location tables
            self::ips(),
            self::ipsV6(),
            self::lastIps(),
            self::locationsCity(),
            self::locationsCountry(),
            self::locationsRegion(),
            self::locationsIsp(),
            // Browser/device tables
            self::browsers(),
            self::platforms(),
            self::deviceTypes(),
            self::deviceModels(),
            self::pixelTypes(),
            // Site tables
            self::siteDomains(),
            self::siteUrls(),
            // Data engine tables
            self::dataengine(),
            self::dataengineJob(),
            self::dirtyHours(),
            self::sortBreakdowns(),
            self::charts(),
            // Spend ledger
            self::spendLedger(),
            self::adSpendSync(),
            self::adPlatformConversions(),
            // Export tables
            self::exportAdgroups(),
            self::exportCampaigns(),
            self::exportKeywords(),
            self::exportSessions(),
            self::exportTextads(),
            // Forecast tables
            self::forecastEvents(),
            // Review plans
            self::reviewPlans(),
            self::reviewPlanChecks(),
            self::reviewPlanRuns(),
            // What each account's fatigue history taught its fatigue report
            self::fatigueLearning(),
            // Learned settings
            self::learnedSettings(),
            self::learnedSettingHistory(),
            // Signed updates of the bundled media buyer skills
            self::skillUpdates(),
            // DNI tables
            self::dniNetworks(),
            // What this install owes its receivers, and what became of it
            self::outbox(),
            self::deliveryReceivers(),
            // The Slack notices' own queue, until 1.9.80
            self::slackNotices(),
            // The address lists AI assistants' operators publish
            self::assistantRanges(),
            self::homeOffers(),
            self::homeOfferAnswers(),
            // Bot202 Facebook Pixel tables
            self::bot202FacebookPixelAssistant(),
            self::bot202FacebookPixelContentType(),
            self::bot202FacebookPixelClickEvents(),
            self::bot202FacebookPixelValues(),
            // ChatGPT Ads pixel on a landing page
            self::landingPageOpenAiPixel(),
            // The spend guard on AI agents and its decisions
            self::agentGuard(),
            self::agentGuardLog(),
            // What each account's tracking checks found
            self::setupChecks(),
            self::agentJournal(),
            self::agentGuardPauses(),
        ];
    }

    /**
     * The delivery queue and its log (Prosper202\Delivery\Outbox), written in
     * the transaction of the row each delivery is about. endpoint_id is the
     * channel's own (a webhook's id, an export's, an account's for its one
     * Slack webhook); message_id is the idempotency key the receiver sees,
     * the same on every try and replay; lease_until holds the row for the
     * worker sending it; first_failed_at is when it first failed, 0 for
     * never. From 1.9.80.
     */
    public static function outbox(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::OUTBOX,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::OUTBOX . "` (
                `delivery_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `channel` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `endpoint_id` bigint(20) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `event_name` varchar(100) NOT NULL,
                `message_id` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `payload` mediumtext NOT NULL,
                `status` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `attempts` smallint(5) unsigned NOT NULL DEFAULT '0',
                `next_attempt_at` int(10) unsigned NOT NULL,
                `lease_until` int(10) unsigned NOT NULL DEFAULT '0',
                `replayed_at` int(10) unsigned NOT NULL DEFAULT '0',
                `first_failed_at` int(10) unsigned NOT NULL DEFAULT '0',
                `last_status_code` smallint(5) unsigned DEFAULT NULL,
                `last_response_body` varchar(1000) DEFAULT NULL,
                `created_at` int(10) unsigned NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`delivery_id`),
                UNIQUE KEY `message` (`channel`,`endpoint_id`,`message_id`),
                KEY `endpoint_due` (`channel`,`endpoint_id`,`status`,`next_attempt_at`),
                KEY `queued` (`channel`,`status`,`created_at`),
                KEY `endpoint_log` (`channel`,`endpoint_id`,`delivery_id`),
                KEY `user_log` (`user_id`,`channel`,`delivery_id`),
                KEY `user_status` (`user_id`,`channel`,`status`,`delivery_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Deliveries owed to receivers, and what became of them'"
        );
    }

    /**
     * How the receivers of the three delivery queues have answered lately
     * (Prosper202\Delivery\ReceiverTurns), a row only for one that was ever
     * in trouble. receiver_id is the channel's own: a webhook, an export's
     * account and host (ExportDeliveries::receiver()), an account's
     * Slack webhook, a destination, a traffic source pixel's URL
     * (NotificationOutbox::receiver()).
     * standing is ReceiverTurns' by the last try (0 good, 1 poor, 2 hanging),
     * tried_at when that was, for one not in good standing; failing_since and
     * failures count the tries that failed without a break.
     * From 1.9.80.
     */
    public static function deliveryReceivers(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::DELIVERY_RECEIVERS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::DELIVERY_RECEIVERS . "` (
                `channel` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `receiver_id` bigint(20) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `standing` tinyint(3) unsigned NOT NULL DEFAULT '0',
                `tried_at` int(10) unsigned NOT NULL DEFAULT '0',
                `failing_since` int(10) unsigned NOT NULL DEFAULT '0',
                `failures` int(10) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`channel`,`receiver_id`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='How the receivers of queued deliveries have answered lately'"
        );
    }

    /**
     * Slack notices waiting to be sent, as early builds of 1.9.80 kept them:
     * they are in the delivery queue (outbox()) now, and what is still written
     * here, before the upgrade made that queue, is moved there
     * (Prosper202\Notifications\OldSlackNotices).
     */
    public static function slackNotices(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::SLACK_NOTICES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::SLACK_NOTICES . "` (
                `notice_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `notice` varchar(64) NOT NULL,
                `body` mediumtext NOT NULL,
                `attempts` smallint(5) unsigned NOT NULL DEFAULT '0',
                `next_attempt_at` int(10) unsigned NOT NULL,
                `last_error` varchar(255) DEFAULT NULL,
                `created_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`notice_id`),
                KEY `next_attempt_at` (`next_attempt_at`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Slack notices waiting to be posted to the account''s webhook'"
        );
    }

    /**
     * The address list each AI assistant's operator publishes for its agent
     * (Prosper202\Click\AssistantSources), one row per operator, as the
     * hourly cron job last fetched it (Prosper202\Click\AssistantRangeRefresh):
     * prefixes is a JSON list of address/length, NULL until a fetch has
     * succeeded; a failed fetch keeps the list and records attempted_at and
     * failure. A click naming an assistant is checked against its row
     * (Prosper202\Click\AssistantClaim). From 1.9.80, added by its rung.
     */
    public static function assistantRanges(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::ASSISTANT_RANGES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::ASSISTANT_RANGES . "` (
                `operator` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `prefixes` mediumtext DEFAULT NULL,
                `creation_time` varchar(64) DEFAULT NULL,
                `fetched_at` int(10) unsigned NOT NULL DEFAULT '0',
                `attempted_at` int(10) unsigned NOT NULL DEFAULT '0',
                `failure` varchar(255) DEFAULT NULL,
                PRIMARY KEY (`operator`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Address lists AI assistants'' operators publish, as last fetched'"
        );
    }

    /**
     * Home's Special offers as the ads host last gave them, one row for the
     * install: offers is a JSON list, NULL until a fetch has succeeded; a
     * failed one keeps it and records why. From 1.9.80, added by its rung.
     */
    public static function homeOffers(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::HOME_OFFERS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::HOME_OFFERS . "` (
                `page_id` tinyint(3) unsigned NOT NULL,
                `offers` mediumtext DEFAULT NULL,
                `fetched_at` int(10) unsigned NOT NULL DEFAULT '0',
                `attempted_at` int(10) unsigned NOT NULL DEFAULT '0',
                `failure` varchar(255) DEFAULT NULL,
                PRIMARY KEY (`page_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The Home offers a user hid, why, and until when (0: for good). From
     * 1.9.80, added by its rung.
     */
    public static function homeOfferAnswers(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::HOME_OFFER_ANSWERS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::HOME_OFFER_ANSWERS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `offer_key` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `answer` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `hidden_until` int(10) unsigned NOT NULL DEFAULT '0',
                `answered_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`user_id`,`offer_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function ips(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::IPS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::IPS . "` (
                `ip_id` bigint(20) unsigned NOT NULL auto_increment,
                `ip_address` varchar(15) NOT NULL,
                `location_id` mediumint(8) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`ip_id`),
                KEY `ip_address` (`ip_address`),
                KEY `location_id` (`location_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function ipsV6(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::IPS_V6,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::IPS_V6 . "` (
                `ip_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `ip_address` varbinary(16) NOT NULL DEFAULT '',
                `location_id` mediumint(8) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`ip_id`),
                KEY `ip_address` (`ip_address`),
                KEY `location_id` (`location_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function lastIps(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LAST_IPS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LAST_IPS . "` (
                `user_id` mediumint(9) NOT NULL,
                `ip_id` bigint(20) NOT NULL,
                `time` int(10) unsigned NOT NULL,
                KEY `ip_index` (`user_id`,`ip_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function locationsCity(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LOCATIONS_CITY,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LOCATIONS_CITY . "` (
                `city_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `main_country_id` mediumint(8) unsigned NOT NULL,
                `city_name` varchar(50) NOT NULL DEFAULT '',
                PRIMARY KEY (`city_id`),
                KEY `city_name` (`city_name`,`main_country_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function locationsCountry(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LOCATIONS_COUNTRY,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LOCATIONS_COUNTRY . "` (
                `country_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `country_code` varchar(3) NOT NULL,
                `country_name` varchar(50) NOT NULL,
                PRIMARY KEY (`country_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function locationsRegion(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LOCATIONS_REGION,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LOCATIONS_REGION . "` (
                `region_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `main_country_id` mediumint(8) unsigned NOT NULL,
                `region_name` varchar(50) NOT NULL,
                PRIMARY KEY (`region_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function locationsIsp(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LOCATIONS_ISP,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LOCATIONS_ISP . "` (
                `isp_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `isp_name` varchar(50) NOT NULL DEFAULT '',
                PRIMARY KEY (`isp_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function browsers(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::BROWSERS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::BROWSERS . "` (
                `browser_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `browser_name` varchar(50) NOT NULL,
                PRIMARY KEY (`browser_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function platforms(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::PLATFORMS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::PLATFORMS . "` (
                `platform_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `platform_name` varchar(50) NOT NULL,
                PRIMARY KEY (`platform_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function deviceTypes(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::DEVICE_TYPES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::DEVICE_TYPES . "` (
                `type_id` tinyint(1) unsigned NOT NULL,
                `type_name` varchar(50) NOT NULL,
                PRIMARY KEY (`type_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function deviceModels(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::DEVICE_MODELS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::DEVICE_MODELS . "` (
                `device_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `device_name` varchar(50) NOT NULL,
                `device_type` tinyint(1) NOT NULL,
                PRIMARY KEY (`device_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function pixelTypes(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::PIXEL_TYPES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::PIXEL_TYPES . "` (
                `pixel_type_id` TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `pixel_type` VARCHAR(45) NULL,
                PRIMARY KEY (`pixel_type_id`),
                UNIQUE INDEX `pixel_type_UNIQUE` (`pixel_type` ASC)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function siteDomains(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::SITE_DOMAINS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::SITE_DOMAINS . "` (
                `site_domain_id` bigint(20) unsigned NOT NULL auto_increment,
                `site_domain_host` varchar(100) NOT NULL,
                PRIMARY KEY (`site_domain_id`),
                KEY `site_domain_host` (`site_domain_host`(10))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function siteUrls(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::SITE_URLS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::SITE_URLS . "` (
                `site_url_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `site_domain_id` bigint(20) unsigned NOT NULL,
                `site_url_address` text NOT NULL,
                PRIMARY KEY (`site_url_id`),
                KEY `site_url_address` (`site_url_address`(191)),
                KEY `site_domain_id` (`site_domain_id`,`site_url_address`(191))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function dataengine(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::DATAENGINE,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::DATAENGINE . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `click_id` bigint(20) unsigned NOT NULL,
                `click_time` int(10) NOT NULL DEFAULT '0',
                `ppc_network_id` mediumint(8) unsigned DEFAULT '0',
                `ppc_account_id` mediumint(8) unsigned NOT NULL,
                `aff_network_id` mediumint(8) unsigned DEFAULT '0',
                `aff_campaign_id` mediumint(8) unsigned DEFAULT '0',
                `landing_page_id` mediumint(8) unsigned NOT NULL,
                `keyword_id` bigint(20) unsigned DEFAULT '0',
                `utm_medium_id` bigint(20) unsigned DEFAULT '0',
                `utm_source_id` bigint(20) unsigned DEFAULT '0',
                `utm_campaign_id` bigint(20) unsigned DEFAULT '0',
                `utm_term_id` bigint(20) unsigned DEFAULT '0',
                `utm_content_id` bigint(20) unsigned DEFAULT '0',
                `text_ad_id` mediumint(8) unsigned DEFAULT '0',
                `click_referer_site_url_id` bigint(20) unsigned DEFAULT NULL,
                `country_id` bigint(20) unsigned DEFAULT '0',
                `region_id` bigint(20) unsigned DEFAULT '0',
                `city_id` bigint(20) unsigned DEFAULT '0',
                `isp_id` bigint(20) unsigned DEFAULT '0',
                `browser_id` bigint(20) unsigned DEFAULT '0',
                `device_id` bigint(20) unsigned DEFAULT '0',
                `platform_id` bigint(20) unsigned DEFAULT '0',
                `ip_id` bigint(20) unsigned DEFAULT NULL,
                `c1_id` bigint(20) unsigned DEFAULT '0',
                `c2_id` bigint(20) unsigned DEFAULT '0',
                `c3_id` bigint(20) unsigned DEFAULT '0',
                `c4_id` bigint(20) unsigned DEFAULT '0',
                `variable_set_id` varchar(255) CHARACTER SET utf8mb4 DEFAULT '0',
                `rotator_id` bigint(20) unsigned DEFAULT '0',
                `rule_id` bigint(20) unsigned DEFAULT '0',
                `rule_redirect_id` bigint(20) unsigned DEFAULT '0',
                `click_lead` tinyint(1) NOT NULL DEFAULT '0',
                `click_filtered` tinyint(1) NOT NULL DEFAULT '0',
                `click_bot` tinyint(1) NOT NULL DEFAULT '0',
                `click_alp` tinyint(1) NOT NULL DEFAULT '0',
                `clicks` bigint(21) NOT NULL DEFAULT '0',
                `click_out` decimal(25,0) DEFAULT NULL,
                `leads` decimal(25,0) DEFAULT NULL,
                `payout` decimal(8,2) NOT NULL,
                `income` decimal(35,5) DEFAULT NULL,
                `cost` decimal(29,5) DEFAULT NULL,
                PRIMARY KEY (`click_id`,`click_time`),
                KEY `user_id` (`user_id`,`click_time`),
                KEY `dataenginejob` (`click_time`,`ppc_network_id`,`aff_network_id`,`keyword_id`,`click_referer_site_url_id`,`country_id`,`region_id`,`city_id`,`browser_id`,`device_id`,`platform_id`,`ip_id`,`c1_id`,`c2_id`,`c3_id`,`c4_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function dataengineJob(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::DATAENGINE_JOB,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::DATAENGINE_JOB . "` (
                `time_from` int(10) unsigned NOT NULL DEFAULT '0',
                `time_to` int(10) unsigned NOT NULL DEFAULT '0',
                `processing` tinyint(1) NOT NULL DEFAULT '0',
                `processed` tinyint(1) NOT NULL DEFAULT '0'
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * What an ad platform billed, per external ad per hour
     * (Prosper202\Spend\SpendLedger), from 1.9.80 on. hour_start is the
     * UTC instant the hour begins, so a day is read in the account's zone
     * per row (LocalTime). The key is the account, the platform, its ad
     * account, the ad and the hour: a re-pull of an hour replaces that
     * hour's row. campaign_ref and ad_group_ref are '' when the platform
     * names none. Text key columns are binary: ad ids are case-sensitive.
     */
    public static function spendLedger(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::SPEND_LEDGER,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::SPEND_LEDGER . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `platform` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `account_ref` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `ad_ref` varchar(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `hour_start` int(10) unsigned NOT NULL,
                `campaign_ref` varchar(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
                `ad_group_ref` varchar(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
                `impressions` bigint(20) unsigned NOT NULL DEFAULT '0',
                `platform_clicks` bigint(20) unsigned NOT NULL DEFAULT '0',
                `spend` decimal(16,6) NOT NULL,
                `currency` char(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `created_at` int(10) unsigned NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`user_id`,`platform`,`account_ref`,`ad_ref`,`hour_start`),
                KEY `user_hour` (`user_id`,`hour_start`),
                KEY `user_ad_hour` (`user_id`,`ad_ref`,`hour_start`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Each ad connection's spend sync (Prosper202\Spend\OpenAi\SpendSync),
     * from 1.9.80 on: whether the operator turned it on (no row is off), when
     * the first 30-day backfill finished (null: not yet), the last run and
     * whether it was complete (last_complete), its
     * failure (last_error) and notes (last_note), rows still left out of the
     * ledger (left_out, kept until those hours are read cleanly) and the
     * hours they were in (left_out_hours, hour starts, comma-separated, each
     * read again until it reads cleanly), the first hour the forward read has
     * not reached (pending_from) and the hour it has reached, kept once it
     * reaches now so a run after a pause reads the gap (read_to), the first hour whose conversions are still
     * to read (conversions_from; the first run of a UTC day owes 30 days), and how long a rate-limited platform or a
     * refused key is left alone (rate_limited and key_refusals count each
     * kind's back-offs in a row).
     */
    public static function adSpendSync(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::AD_SPEND_SYNC,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::AD_SPEND_SYNC . "` (
                `connection_id` int(10) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `enabled` tinyint(1) NOT NULL DEFAULT '0',
                `backfilled_at` int(10) unsigned DEFAULT NULL,
                `last_run_at` int(10) unsigned DEFAULT NULL,
                `last_success_at` int(10) unsigned DEFAULT NULL,
                `last_complete` tinyint(1) NOT NULL DEFAULT '0',
                `last_rows` int(10) unsigned NOT NULL DEFAULT '0',
                `last_error` text DEFAULT NULL,
                `last_note` text DEFAULT NULL,
                `left_out` text DEFAULT NULL,
                `left_out_hours` text DEFAULT NULL,
                `pending_from` int(10) unsigned DEFAULT NULL,
                `read_to` int(10) unsigned DEFAULT NULL,
                `conversions_from` int(10) unsigned DEFAULT NULL,
                `rate_limited` smallint(5) unsigned NOT NULL DEFAULT '0',
                `key_refusals` smallint(5) unsigned NOT NULL DEFAULT '0',
                `retry_after` int(10) unsigned NOT NULL DEFAULT '0',
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`connection_id`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The conversions an ad platform reports per ad per day, beside
     * Prosper202's own for reconciliation (Prosper202\Spend\OpenAi\SpendSync),
     * from 1.9.80 on. `day` is a date in the ad account's zone (`timezone`),
     * as the platform reports it; a re-pull replaces the day's row. sales is
     * null when the platform could not value it.
     */
    public static function adPlatformConversions(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::AD_PLATFORM_CONVERSIONS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::AD_PLATFORM_CONVERSIONS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `platform` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `account_ref` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `ad_ref` varchar(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `day` date NOT NULL,
                `timezone` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `conversions` int(10) unsigned NOT NULL,
                `click_through` int(10) unsigned DEFAULT NULL,
                `view_through` int(10) unsigned DEFAULT NULL,
                `sales` decimal(16,6) DEFAULT NULL,
                `sales_currency` char(3) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`user_id`,`platform`,`account_ref`,`ad_ref`,`day`),
                KEY `user_day` (`user_id`,`day`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function dirtyHours(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::DIRTY_HOURS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::DIRTY_HOURS . "` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `ppc_account_id` mediumint(8) unsigned NOT NULL DEFAULT '0',
                `aff_campaign_id` mediumint(8) unsigned NOT NULL DEFAULT '0',
                `user_id` mediumint(8) unsigned NOT NULL,
                `click_time_from` int(10) unsigned NOT NULL,
                `click_time_to` int(10) unsigned NOT NULL,
                `deleted` bit(1) NOT NULL DEFAULT b'0',
                `processed` bit(1) NOT NULL DEFAULT b'0',
                `ppc_network_id` mediumint(8) unsigned DEFAULT '0',
                `aff_network_id` mediumint(8) unsigned DEFAULT '0',
                `landing_page_id` mediumint(8) unsigned NOT NULL,
                `keyword_id` bigint(20) unsigned DEFAULT '0',
                `utm_medium_id` bigint(20) unsigned DEFAULT '0',
                `utm_source_id` bigint(20) unsigned DEFAULT '0',
                `utm_campaign_id` bigint(20) unsigned DEFAULT '0',
                `utm_term_id` bigint(20) unsigned DEFAULT '0',
                `utm_content_id` bigint(20) unsigned DEFAULT '0',
                `text_ad_id` mediumint(8) unsigned DEFAULT '0',
                `click_referer_site_url_id` bigint(20) unsigned DEFAULT '0',
                `country_id` bigint(20) unsigned DEFAULT '0',
                `region_id` bigint(20) unsigned DEFAULT '0',
                `city_id` bigint(20) unsigned DEFAULT '0',
                `isp_id` bigint(20) unsigned DEFAULT '0',
                `browser_id` bigint(20) unsigned DEFAULT '0',
                `device_id` bigint(20) unsigned DEFAULT '0',
                `platform_id` bigint(20) unsigned DEFAULT '0',
                `ip_id` bigint(20) unsigned DEFAULT '0',
                `c1_id` bigint(20) unsigned DEFAULT '0',
                `c2_id` bigint(20) unsigned DEFAULT '0',
                `c3_id` bigint(20) unsigned DEFAULT '0',
                `c4_id` bigint(20) unsigned DEFAULT '0',
                `variable_set_id` varchar(255) DEFAULT '0',
                `click_filtered` tinyint(1) NOT NULL DEFAULT '0',
                `click_bot` tinyint(1) NOT NULL DEFAULT '0',
                `click_alp` tinyint(1) NOT NULL DEFAULT '0',
                PRIMARY KEY (`ppc_account_id`,`aff_campaign_id`,`user_id`,`click_time_from`,`click_time_to`),
                UNIQUE KEY `id` (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function sortBreakdowns(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::SORT_BREAKDOWNS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::SORT_BREAKDOWNS . "` (
                `sort_breakdown_id` int(10) unsigned NOT NULL auto_increment,
                `sort_breakdown_from` int(10) unsigned NOT NULL,
                `sort_breakdown_to` int(10) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `sort_breakdown_clicks` mediumint(8) unsigned NOT NULL,
                `sort_breakdown_click_throughs` mediumint(8) unsigned NOT NULL,
                `sort_breakdown_ctr` decimal(10,2) NOT NULL,
                `sort_breakdown_leads` mediumint(8) unsigned NOT NULL,
                `sort_breakdown_su_ratio` decimal(10,2) NOT NULL,
                `sort_breakdown_payout` decimal(6,2) NOT NULL,
                `sort_breakdown_epc` decimal(10,2) NOT NULL,
                `sort_breakdown_avg_cpc` decimal(7,5) NOT NULL,
                `sort_breakdown_income` decimal(10,2) NOT NULL,
                `sort_breakdown_cost` decimal(13,5) NOT NULL,
                `sort_breakdown_net` decimal(13,5) NOT NULL,
                `sort_breakdown_roi` decimal(10,2) NOT NULL,
                PRIMARY KEY (`sort_breakdown_id`),
                KEY `user_id` (`user_id`),
                KEY `sort_keyword_clicks` (`sort_breakdown_clicks`),
                KEY `sort_breakdown_click_throughs` (`sort_breakdown_click_throughs`),
                KEY `sort_breakdown_ctr` (`sort_breakdown_ctr`),
                KEY `sort_keyword_leads` (`sort_breakdown_leads`),
                KEY `sort_keyword_signup_ratio` (`sort_breakdown_su_ratio`),
                KEY `sort_keyword_payout` (`sort_breakdown_payout`),
                KEY `sort_keyword_epc` (`sort_breakdown_epc`),
                KEY `sort_keyword_cpc` (`sort_breakdown_avg_cpc`),
                KEY `sort_keyword_income` (`sort_breakdown_income`),
                KEY `sort_keyword_cost` (`sort_breakdown_cost`),
                KEY `sort_keyword_net` (`sort_breakdown_net`),
                KEY `sort_keyword_roi` (`sort_breakdown_roi`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function charts(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CHARTS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CHARTS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `data` text NOT NULL,
                `chart_time_range` varchar(255) NOT NULL DEFAULT '',
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function exportAdgroups(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::EXPORT_ADGROUPS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::EXPORT_ADGROUPS . "` (
                `export_session_id` mediumint(8) unsigned NOT NULL,
                `export_campaign_id` mediumint(8) unsigned NOT NULL,
                `export_adgroup_id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
                `export_adgroup_name` varchar(255) NOT NULL,
                `export_adgroup_status` tinyint(1) NOT NULL,
                `export_adgroup_max_search_cpc` decimal(10,2) NOT NULL,
                `export_adgroup_max_content_cpc` decimal(10,2) NOT NULL,
                `export_adgroup_search` tinyint(1) NOT NULL,
                `export_adgroup_content` tinyint(1) NOT NULL,
                PRIMARY KEY (`export_adgroup_id`),
                KEY `export_campaign_id` (`export_campaign_id`),
                KEY `export_session_id` (`export_session_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function exportCampaigns(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::EXPORT_CAMPAIGNS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::EXPORT_CAMPAIGNS . "` (
                `export_session_id` mediumint(8) unsigned NOT NULL,
                `export_campaign_id` mediumint(9) NOT NULL AUTO_INCREMENT,
                `export_campaign_name` varchar(255) NOT NULL,
                `export_campaign_status` tinyint(1) NOT NULL,
                `export_campaign_daily_budget` decimal(10,2) unsigned NOT NULL,
                PRIMARY KEY (`export_campaign_id`),
                KEY `export_session_id` (`export_session_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function exportKeywords(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::EXPORT_KEYWORDS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::EXPORT_KEYWORDS . "` (
                `export_session_id` mediumint(8) unsigned NOT NULL,
                `export_campaign_id` mediumint(8) unsigned NOT NULL,
                `export_adgroup_id` mediumint(8) unsigned NOT NULL,
                `export_keyword_id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
                `export_keyword_status` tinyint(1) NOT NULL,
                `export_keyword` varchar(255) NOT NULL,
                `export_keyword_match` varchar(10) NOT NULL,
                `export_keyword_watchlist` tinyint(1) NOT NULL,
                `export_keyword_max_cpc` decimal(10,2) NOT NULL,
                `export_keyword_destination_url` varchar(255) NOT NULL,
                PRIMARY KEY (`export_keyword_id`),
                KEY `export_session_id` (`export_session_id`),
                KEY `export_campaign_id` (`export_campaign_id`),
                KEY `export_adgroup_id` (`export_adgroup_id`),
                KEY `export_keyword_match` (`export_keyword_match`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function exportSessions(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::EXPORT_SESSIONS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::EXPORT_SESSIONS . "` (
                `export_session_id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
                `export_session_id_public` varchar(255) NOT NULL,
                `export_session_time` int(10) unsigned NOT NULL,
                `export_session_ip` varchar(255) NOT NULL,
                PRIMARY KEY (`export_session_id`),
                KEY `session_id_public` (`export_session_id_public`(5))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function exportTextads(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::EXPORT_TEXTADS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::EXPORT_TEXTADS . "` (
                `export_session_id` mediumint(8) unsigned NOT NULL,
                `export_campaign_id` mediumint(8) unsigned NOT NULL,
                `export_adgroup_id` mediumint(8) unsigned NOT NULL,
                `export_textad_id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
                `export_textad_name` varchar(255) NOT NULL,
                `export_textad_title` varchar(255) NOT NULL,
                `export_textad_description_full` varchar(255) NOT NULL,
                `export_textad_description_line1` varchar(255) NOT NULL,
                `export_textad_description_line2` varchar(255) NOT NULL,
                `export_textad_display_url` varchar(255) NOT NULL,
                `export_textad_destination_url` varchar(255) NOT NULL,
                `export_textad_status` tinyint(1) NOT NULL,
                PRIMARY KEY (`export_textad_id`),
                KEY `export_session_id` (`export_session_id`),
                KEY `export_campaign_id` (`export_campaign_id`),
                KEY `export_adgroup_id` (`export_adgroup_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function forecastEvents(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::FORECAST_EVENTS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::FORECAST_EVENTS . "` (
                `event_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `event_name` varchar(255) NOT NULL,
                `event_date` date NOT NULL,
                `end_date` date DEFAULT NULL,
                `recurrence` enum('none','monthly','yearly','custom') NOT NULL DEFAULT 'none',
                `impact_type` enum('boost','suppress','neutral') NOT NULL DEFAULT 'neutral',
                `expected_impact_pct` decimal(8,2) DEFAULT NULL,
                `lead_days` int(11) NOT NULL DEFAULT 0,
                `lag_days` int(11) NOT NULL DEFAULT 0,
                `tags` varchar(500) DEFAULT NULL,
                `notes` varchar(500) DEFAULT NULL,
                `created_at` int(11) NOT NULL,
                `updated_at` int(11) NOT NULL,
                PRIMARY KEY (`event_id`),
                KEY `user_date` (`user_id`, `event_date`),
                KEY `user_name` (`user_id`, `event_name`(191)),
                KEY `user_recurrence` (`user_id`, `recurrence`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Calendar events for forecast adjustment (holidays, promos, anomalies)'"
        );
    }

    /**
     * A review plan (Prosper202\Report\ReviewPlan): a named set of checks
     * with the account's target, a cost per conversion (cpa) or a return on
     * ad spend (roas), and optionally the monthly budget the pacing check
     * compares spend with.
     */
    public static function reviewPlans(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::REVIEW_PLANS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::REVIEW_PLANS . "` (
                `plan_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `plan_name` varchar(100) NOT NULL,
                `target_mode` varchar(4) NOT NULL,
                `target_value` decimal(16,5) NOT NULL,
                `monthly_budget` decimal(16,2) DEFAULT NULL,
                `created_at` int(10) unsigned NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`plan_id`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * One check of a review plan: which report it reads, how often, and its
     * action points. next_run_at is NULL for a check that never runs by
     * itself (one done at each launch, or a one-time check that has run).
     */
    public static function reviewPlanChecks(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::REVIEW_PLAN_CHECKS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::REVIEW_PLAN_CHECKS . "` (
                `check_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `plan_id` int(10) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `check_key` varchar(32) NOT NULL,
                `check_cadence` varchar(10) NOT NULL,
                `check_position` smallint(5) unsigned NOT NULL,
                `lookback_days` smallint(5) unsigned DEFAULT NULL,
                `skip_recent_days` tinyint(3) unsigned DEFAULT NULL,
                `cut_multiple` decimal(6,3) DEFAULT NULL,
                `scale_multiple` decimal(6,3) DEFAULT NULL,
                `min_cost` decimal(16,2) DEFAULT NULL,
                `min_conversions` smallint(5) unsigned DEFAULT NULL,
                `pace_tolerance_pct` decimal(5,2) DEFAULT NULL,
                `next_run_at` int(10) unsigned DEFAULT NULL,
                `last_run_at` int(10) unsigned DEFAULT NULL,
                PRIMARY KEY (`check_id`),
                KEY `plan_id` (`plan_id`),
                KEY `next_run_at` (`next_run_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * What a check found each time it ran: the window it read, how it ended
     * and the rows past an action point, as JSON (ReviewPlanStore keeps the
     * newest few per check).
     */
    public static function reviewPlanRuns(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::REVIEW_PLAN_RUNS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::REVIEW_PLAN_RUNS . "` (
                `run_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `check_id` int(10) unsigned NOT NULL,
                `plan_id` int(10) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `ran_at` int(10) unsigned NOT NULL,
                `window_from` int(10) unsigned DEFAULT NULL,
                `window_to` int(10) unsigned DEFAULT NULL,
                `run_status` varchar(12) NOT NULL,
                `flagged_rows` smallint(5) unsigned NOT NULL DEFAULT 0,
                `run_result` mediumtext NOT NULL,
                PRIMARY KEY (`run_id`),
                KEY `check_ran` (`check_id`, `ran_at`),
                KEY `plan_id` (`plan_id`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * What an account's own history taught its fatigue report
     * (FatigueLearner's answer, as JSON), one row per account and
     * source of ads, written by FatigueLearningStore and read by GET
     * /reports/fatigue.
     */
    public static function fatigueLearning(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::FATIGUE_LEARNING,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::FATIGUE_LEARNING . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `source` varchar(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `learned_at` int(10) unsigned NOT NULL,
                `learner_version` smallint(5) unsigned NOT NULL,
                `history_from` mediumint(8) unsigned NOT NULL,
                `history_to` mediumint(8) unsigned NOT NULL,
                `basis` varchar(16) NOT NULL,
                `result` mediumtext NOT NULL,
                PRIMARY KEY (`user_id`, `source`),
                KEY `learned_at` (`learned_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * One value learned from an account's own data per setting and subject
     * (Prosper202\Learning): what the last check found (status), the
     * learned value only while status is learned (or a failure keeps the
     * last accepted one, Resolution::STALE_DAYS), the expert default it
     * was judged against, the backtest's verdict and when to check again.
     * held_default is an expert's pin of the default, which the cron leaves.
     */
    public static function learnedSettings(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LEARNED_SETTINGS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LEARNED_SETTINGS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `setting_key` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `subject_kind` varchar(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `subject_id` bigint(20) unsigned NOT NULL,
                `learner_version` int(10) unsigned NOT NULL,
                `status` varchar(12) NOT NULL,
                `value_json` mediumtext DEFAULT NULL,
                `default_json` mediumtext NOT NULL,
                `evidence_json` mediumtext DEFAULT NULL,
                `verdict_json` mediumtext DEFAULT NULL,
                `failure_reason` varchar(255) DEFAULT NULL,
                `checked_at` int(10) unsigned DEFAULT NULL,
                `fitted_at` int(10) unsigned DEFAULT NULL,
                `failures` smallint(5) unsigned NOT NULL DEFAULT 0,
                `next_check_at` int(10) unsigned DEFAULT NULL,
                PRIMARY KEY (`user_id`, `setting_key`, `subject_kind`, `subject_id`),
                KEY `next_check_at` (`next_check_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Signed updates of the media buyer skills that ship with the app
     * (Prosper202\Skills\SkillUpdateStore): per skill, whether updates are
     * fetched (`mode`: auto, pinned or off), the verified envelope in use and
     * its version, and the last check. Install-wide: a skill is the
     * install's, not an account's. From 1.9.80, added by its step.
     */
    public static function skillUpdates(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::SKILL_UPDATES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::SKILL_UPDATES . "` (
                `skill_id` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `mode` varchar(8) NOT NULL DEFAULT 'auto',
                `version` varchar(32) DEFAULT NULL,
                `envelope` mediumtext DEFAULT NULL,
                `installed_at` int(10) unsigned DEFAULT NULL,
                `checked_at` int(10) unsigned DEFAULT NULL,
                `last_problem` varchar(255) DEFAULT NULL,
                PRIMARY KEY (`skill_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Each change of a learned setting's status or value, newest last;
     * LearnedSettingStore keeps the newest HISTORY_KEEP per setting and
     * subject.
     */
    public static function learnedSettingHistory(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LEARNED_SETTING_HISTORY,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LEARNED_SETTING_HISTORY . "` (
                `history_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `setting_key` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `subject_kind` varchar(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `subject_id` bigint(20) unsigned NOT NULL,
                `changed_at` int(10) unsigned NOT NULL,
                `learner_version` int(10) unsigned NOT NULL,
                `status` varchar(12) NOT NULL,
                `value_json` mediumtext DEFAULT NULL,
                `verdict_json` mediumtext DEFAULT NULL,
                PRIMARY KEY (`history_id`),
                KEY `setting_subject` (`user_id`, `setting_key`, `subject_kind`, `subject_id`, `history_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function dniNetworks(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::DNI_NETWORKS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::DNI_NETWORKS . "` (
                `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `networkId` varchar(255) NOT NULL DEFAULT '',
                `shortDescription` varchar(255) NOT NULL,
                `favIcon` varchar(255) NOT NULL,
                `apiKey` varchar(255) NOT NULL,
                `affiliateId` int(11) unsigned DEFAULT NULL,
                `name` varchar(255) NOT NULL DEFAULT '',
                `type` varchar(255) NOT NULL DEFAULT '',
                `time` int(10) unsigned NOT NULL,
                `processed` smallint(1) NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`),
                KEY `networkId` (`networkId`(191))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function bot202FacebookPixelAssistant(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::BOT202_FACEBOOK_PIXEL_ASSISTANT,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::BOT202_FACEBOOK_PIXEL_ASSISTANT . "` (
                `b202_fbpa_id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
                `landing_page_id` mediumint(8) unsigned NOT NULL,
                `b202_fbpa_status` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `b202_fbpa_dynamic_epv` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `b202_fbpa_content_name` varchar(100) COLLATE utf8mb4_bin DEFAULT NULL,
                `b202_fbpa_content_type` tinyint(3) unsigned NOT NULL DEFAULT '0',
                `b202_fbpa_outbound_clicks` tinyint(1) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`b202_fbpa_id`),
                UNIQUE KEY `landing_page_id` (`landing_page_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin"
        );
    }

    /**
     * What an outbound click from each traffic source is worth to the
     * Facebook Pixel Assistant, from 1.9.80 on: worked out each hour by the
     * cron job (Prosper202\Click\FacebookPixelValues), read by the landing
     * page's request. `epv` NULL is no one amount to send.
     */
    public static function bot202FacebookPixelValues(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::BOT202_FACEBOOK_PIXEL_VALUES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::BOT202_FACEBOOK_PIXEL_VALUES . "` (
                `ppc_account_id` mediumint(8) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `epv` decimal(20,2) DEFAULT NULL,
                `currency` varchar(3) NOT NULL DEFAULT '',
                `worked_out_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`ppc_account_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * A simple landing page's ChatGPT Ads pixel switch (Prosper202\Setup\
     * OpenAiPixelSettings), from 1.9.80 on: one row per page that has been
     * saved with it; no row is off. The pixel id is the click's traffic
     * source's ChatGPT Ads Pixel (Conversion\OpenAiPixelId).
     */
    public static function landingPageOpenAiPixel(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LANDING_PAGE_OPENAI_PIXEL,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LANDING_PAGE_OPENAI_PIXEL . "` (
                `landing_page_id` mediumint(8) unsigned NOT NULL,
                `status` tinyint(1) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`landing_page_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function bot202FacebookPixelContentType(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::BOT202_FACEBOOK_PIXEL_CONTENT_TYPE,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::BOT202_FACEBOOK_PIXEL_CONTENT_TYPE . "` (
                `content_type_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
                `content_type` varchar(50) COLLATE utf8mb4_bin DEFAULT NULL,
                `content_type_description` varchar(100) COLLATE utf8mb4_bin DEFAULT NULL,
                PRIMARY KEY (`content_type_id`),
                KEY `content_type_id` (`content_type_id`,`content_type_description`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin"
        );
    }

    public static function bot202FacebookPixelClickEvents(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::BOT202_FACEBOOK_PIXEL_CLICK_EVENTS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::BOT202_FACEBOOK_PIXEL_CLICK_EVENTS . "` (
                `event_type_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
                `event_type` varchar(50) COLLATE utf8mb4_bin DEFAULT NULL,
                `event_type_description` varchar(100) COLLATE utf8mb4_bin DEFAULT NULL,
                PRIMARY KEY (`event_type_id`),
                KEY `event_type_id` (`event_type_id`,`event_type_description`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin"
        );
    }
    /**
     * Each account's spend guard on AI agents (Prosper202\AgentGuard\GuardStore),
     * from 1.9.80 on: whether it is on, which keys it holds (`ai_connections`
     * or every `api_keys`), the policy as JSON, and the kill switch, which
     * only a person resets. No row is the starting policy, on.
     */
    public static function agentGuard(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::AGENT_GUARD,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::AGENT_GUARD . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `enabled` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `applies_to` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'ai_connections',
                `policy` mediumtext NOT NULL,
                `killed` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `killed_at` int(10) unsigned DEFAULT NULL,
                `killed_by` varchar(64) DEFAULT NULL,
                `pauses_due` tinyint(1) unsigned NOT NULL DEFAULT '0' COMMENT 'what agents changed: 0 not asked for, 1 still to list, 2 listed to pause, 3 still to list and turned on by the figures',
                `updated_at` int(10) unsigned NOT NULL,
                `updated_by` varchar(64) NOT NULL DEFAULT '',
                PRIMARY KEY (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='What an AI agent acting through the API may change or spend'"
        );
    }

    public static function setupChecks(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::SETUP_CHECKS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::SETUP_CHECKS . "` (
                `check_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `started_at` int(10) unsigned NOT NULL,
                `finished_at` int(10) unsigned NOT NULL,
                `check_status` varchar(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `failed_step` varchar(24) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `check_result` mediumtext NOT NULL,
                PRIMARY KEY (`check_id`),
                KEY `user_check` (`user_id`,`check_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='What each account''s tracking checks found'"
        );
    }

    /**
     * The spend guard's decisions (Prosper202\AgentGuard\GuardStore), from
     * 1.9.80 on: one row per write a guarded key asked for, checked or
     * proposed, with what the guard decided, why, and whether the write ran
     * (`executed`). The executed rows of the kinds that change spend are the
     * changes the guard counts. Kept 90 days.
     */
    public static function agentGuardLog(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::AGENT_GUARD_LOG,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::AGENT_GUARD_LOG . "` (
                `log_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `created_ms` bigint(20) unsigned NOT NULL,
                `agent` varchar(64) NOT NULL DEFAULT '',
                `source` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `method` varchar(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                `path` varchar(255) NOT NULL DEFAULT '',
                `tool` varchar(64) NOT NULL,
                `kind` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `campaign` varchar(128) DEFAULT NULL,
                `from_value` double DEFAULT NULL,
                `to_value` double DEFAULT NULL,
                `change_pct` double DEFAULT NULL,
                `decision` varchar(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `executed` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `mode` varchar(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `reasons` text NOT NULL,
                `args` text NOT NULL,
                `policy_version` int(10) unsigned NOT NULL DEFAULT '1',
                `note` varchar(255) DEFAULT NULL,
                PRIMARY KEY (`log_id`),
                KEY `user_time` (`user_id`,`created_ms`),
                KEY `user_executed` (`user_id`,`executed`,`created_ms`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='The spend guard''s decisions on what AI agents asked to do'"
        );
    }

    /**
     * What the agent limits' kill switch pauses (Prosper202\AgentGuard\TouchedStore),
     * from 1.9.80 on: a row for each thing an agent changed within the
     * look-back when it went on (`killed_at`), and what came of pausing it.
     * Kept as long as the log it is read from.
     */
    public static function agentGuardPauses(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::AGENT_GUARD_PAUSES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::AGENT_GUARD_PAUSES . "` (
                `pause_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `killed_at` int(10) unsigned NOT NULL,
                `platform` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `connection_id` int(10) unsigned NOT NULL DEFAULT '0',
                `level` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `object_id` varchar(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `agent` varchar(64) NOT NULL DEFAULT '',
                `tool` varchar(64) NOT NULL DEFAULT '',
                `changed_ms` bigint(20) unsigned NOT NULL,
                `status` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `attempts` smallint(5) unsigned NOT NULL DEFAULT '0',
                `next_try_at` int(10) unsigned DEFAULT NULL,
                `detail` varchar(255) DEFAULT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`pause_id`),
                UNIQUE KEY `round_object` (`user_id`,`killed_at`,`platform`,`connection_id`,`level`,`object_id`),
                KEY `due` (`status`,`next_try_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='What the agents'' kill switch pauses, and what came of it'"
        );
    }

    /**
     * What agents proposed, changed and tried on an account
     * (Prosper202\Agent\Journal), from 1.9.80 on.
     */
    public static function agentJournal(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::AGENT_JOURNAL,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::AGENT_JOURNAL . "` (
                `entry_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `kind` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `status` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `title` varchar(200) NOT NULL,
                `body` text NOT NULL,
                `agent` varchar(64) NOT NULL DEFAULT '',
                `subject_type` varchar(40) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `subject_ref` varchar(64) DEFAULT NULL,
                `related_id` int(10) unsigned DEFAULT NULL,
                `tags` text NOT NULL,
                `hypothesis` text DEFAULT NULL,
                `metric` varchar(64) DEFAULT NULL,
                `expected` varchar(200) DEFAULT NULL,
                `horizon_days` smallint(5) unsigned DEFAULT NULL,
                `outcome` text DEFAULT NULL,
                `revenue` decimal(17,5) DEFAULT NULL,
                `currency` char(3) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `revenue_state` varchar(12) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `occurred_at` int(10) unsigned NOT NULL,
                `created_at` int(10) unsigned NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`entry_id`),
                KEY `user_date` (`user_id`,`occurred_at`),
                KEY `user_status` (`user_id`,`status`,`occurred_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='What AI agents proposed, changed and tried'"
        );
    }
}
