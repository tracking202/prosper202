<?php
declare(strict_types=1);

namespace Prosper202\Database\Tables;

use Prosper202\Database\Schema\SchemaBuilder;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\Schema\TableRegistry;

/**
 * Campaign and category table definitions.
 */
final class CampaignTables
{
    /**
     * Get all campaign-related table definitions.
     *
     * @return array<SchemaDefinition>
     */
    public static function getDefinitions(): array
    {
        return [
            self::affCampaigns(),
            self::affNetworks(),
            self::ppcAccounts(),
            self::ppcNetworks(),
            self::ppcAccountPixels(),
            self::landingPages(),
            self::landingPageChecks(),
            self::landingPageLastSeen(),
            self::landingPageSplitTests(),
            self::landingPageAiSteps(),
            self::textAds(),
            self::campaignEconomics(),
        ];
    }

    public static function affCampaigns(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::AFF_CAMPAIGNS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::AFF_CAMPAIGNS . "` (
                `aff_campaign_id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
                `aff_campaign_id_public` int(10) unsigned DEFAULT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `aff_network_id` mediumint(8) unsigned NOT NULL,
                `aff_campaign_deleted` tinyint(1) NOT NULL DEFAULT '0',
                `aff_campaign_name` varchar(50) NOT NULL,
                `aff_campaign_url` text NOT NULL,
                `aff_campaign_url_2` text DEFAULT NULL,
                `aff_campaign_url_3` text DEFAULT NULL,
                `aff_campaign_url_4` text DEFAULT NULL,
                `aff_campaign_url_5` text DEFAULT NULL,
                `aff_campaign_payout` decimal(8,2) NOT NULL,
                `aff_campaign_cloaking` tinyint(1) NOT NULL DEFAULT '0',
                `aff_campaign_time` int(10) unsigned NOT NULL,
                `aff_campaign_rotate` tinyint(1) NOT NULL DEFAULT '0',
                `aff_campaign_currency` char(3) NOT NULL DEFAULT 'USD',
                `aff_campaign_foreign_payout` decimal(8,2) NOT NULL,
                `attribution_model_id` int(11) DEFAULT NULL,
                `payout_mode` enum('replace','accumulate') NOT NULL DEFAULT 'replace',
                `identity_signals` tinyint(1) NOT NULL DEFAULT '1',
                `app_registration_id` int(10) unsigned DEFAULT NULL,
                `aff_campaign_currency_notice` tinyint(1) NOT NULL DEFAULT '0',
                PRIMARY KEY (`aff_campaign_id`),
                KEY `aff_network_id` (`aff_network_id`),
                KEY `aff_campaign_deleted` (`aff_campaign_deleted`),
                KEY `user_id` (`user_id`),
                KEY `idx_attribution_model` (`attribution_model_id`),
                KEY `aff_campaign_name` (`aff_campaign_name`(5)),
                KEY `aff_campaign_id_public` (`aff_campaign_id_public`),
                KEY `aff_campaign_id` (`aff_campaign_id`,`aff_campaign_name`),
                KEY `app_registration_id` (`app_registration_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function affNetworks(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::AFF_NETWORKS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::AFF_NETWORKS . "` (
                `aff_network_id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
                `dni_network_id` mediumint(8) DEFAULT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `aff_network_name` varchar(50) NOT NULL,
                `aff_network_deleted` tinyint(1) NOT NULL DEFAULT '0',
                `aff_network_time` int(10) unsigned NOT NULL,
                PRIMARY KEY (`aff_network_id`),
                KEY `user_id` (`user_id`),
                KEY `aff_network_deleted` (`aff_network_deleted`),
                KEY `aff_network_name` (`aff_network_name`(5)),
                KEY `dni_network_id` (`dni_network_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function ppcAccounts(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::PPC_ACCOUNTS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::PPC_ACCOUNTS . "` (
                `ppc_account_id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `ppc_network_id` mediumint(8) unsigned NOT NULL,
                `ppc_account_name` varchar(50) NOT NULL,
                `ppc_account_deleted` tinyint(1) NOT NULL DEFAULT '0',
                `ppc_account_time` int(10) unsigned NOT NULL,
                `ppc_account_default` tinyint(1) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`ppc_account_id`),
                KEY `ppc_network_id` (`ppc_network_id`),
                KEY `ppc_account_deleted` (`ppc_account_deleted`),
                KEY `user_id` (`user_id`),
                KEY `ppc_account_name` (`ppc_account_name`(5)),
                KEY `ppc_account_default` (`ppc_account_default`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function ppcNetworks(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::PPC_NETWORKS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::PPC_NETWORKS . "` (
                `ppc_network_id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `ppc_network_deleted` tinyint(1) NOT NULL DEFAULT '0',
                `ppc_network_name` varchar(50) NOT NULL,
                `ppc_network_time` int(10) unsigned NOT NULL,
                `ppc_network_platform` varchar(32) NOT NULL DEFAULT '',
                PRIMARY KEY (`ppc_network_id`),
                KEY `user_id` (`user_id`),
                KEY `ppc_network_deleted` (`ppc_network_deleted`),
                KEY `ppc_network_name` (`ppc_network_name`(5))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function ppcAccountPixels(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::PPC_ACCOUNT_PIXELS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::PPC_ACCOUNT_PIXELS . "` (
                `pixel_id` mediumint(8) unsigned NOT NULL auto_increment,
                `pixel_code` text NOT NULL,
                `pixel_type_id` mediumint(8) unsigned NOT NULL,
                `ppc_account_id` mediumint(8) unsigned NOT NULL,
                PRIMARY KEY (`pixel_id`),
                KEY `ppc_account_id` (`ppc_account_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function landingPages(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LANDING_PAGES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LANDING_PAGES . "` (
                `landing_page_id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `landing_page_id_public` int(10) unsigned DEFAULT NULL,
                `aff_campaign_id` mediumint(8) unsigned NOT NULL,
                `landing_page_nickname` varchar(50) NOT NULL,
                `landing_page_url` varchar(255) NOT NULL,
                `leave_behind_page_url` varchar(255) DEFAULT '',
                `landing_page_deleted` tinyint(1) NOT NULL DEFAULT '0',
                `landing_page_time` int(10) unsigned NOT NULL,
                `landing_page_type` tinyint(1) NOT NULL DEFAULT '0',
                PRIMARY KEY (`landing_page_id`),
                KEY `landing_page_id_public` (`landing_page_id_public`),
                KEY `aff_campaign_id` (`aff_campaign_id`),
                KEY `landing_page_deleted` (`landing_page_deleted`),
                KEY `user_id` (`user_id`),
                KEY `landing_page_type` (`landing_page_type`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * What the last code check of a landing page found
     * (Prosper202\Setup\LandingPageCheckStore): one row per page checked,
     * from 1.9.80 on. checked_url is the URL the check fetched; a page whose
     * URL has changed since reads as unchecked.
     */
    public static function landingPageChecks(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LANDING_PAGE_CHECKS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LANDING_PAGE_CHECKS . "` (
                `landing_page_id` mediumint(8) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `checked_url` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `check_status` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `check_message` text NOT NULL,
                `checked_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`landing_page_id`),
                KEY `user_id` (`user_id`),
                KEY `checked_at` (`checked_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * When each landing page last had a click (Prosper202\Click\
     * LandingPageLastSeen): one row per page, from 1.9.81 on, written by the
     * click writer after the click commits, at most once a minute a page.
     * A page with no click since its install's 1.9.81 upgrade has no row.
     */
    public static function landingPageLastSeen(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LANDING_PAGE_LAST_SEEN,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LANDING_PAGE_LAST_SEEN . "` (
                `landing_page_id` mediumint(8) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `last_click_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`landing_page_id`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * A landing page's split test (Prosper202\Setup\LandingPageSplitTest):
     * whether it is on, its variants as a JSON list of {name, weight}, and
     * whether the variant replaces a C4 the visit already has. One row per
     * page, from 1.9.81 on; a page with no row has no test.
     */
    public static function landingPageSplitTests(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LANDING_PAGE_SPLIT_TESTS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LANDING_PAGE_SPLIT_TESTS . "` (
                `landing_page_id` mediumint(8) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `split_status` tinyint(1) NOT NULL DEFAULT '0',
                `split_overwrite_c4` tinyint(1) NOT NULL DEFAULT '0',
                `split_variants` text NOT NULL,
                `split_updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`landing_page_id`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * What a landing page shows visitors from an AI ad (Prosper202\Setup\
     * LandingPageAiStep): whether it is on, and its questions and themed
     * wording as JSON. One row per page, from 1.9.81 on; a page with no row
     * shows nothing of it.
     */
    public static function landingPageAiSteps(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LANDING_PAGE_AI_STEPS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LANDING_PAGE_AI_STEPS . "` (
                `landing_page_id` mediumint(8) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `ai_step_status` tinyint(1) NOT NULL DEFAULT '0',
                `ai_step_config` text NOT NULL,
                PRIMARY KEY (`landing_page_id`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * A campaign's unit economics (Prosper202\Bids\CampaignEconomics): what
     * a new customer is worth and costs, from which Analyze › Target Bids
     * and GET /reports/bids work out the bids. One row per campaign, from
     * 1.9.81 on. Every figure is NULL until the owner gives it, and a NULL
     * is filled from the campaign's own traffic and customers or a default
     * when the bids are worked out. Rates are percent (0 to 100);
     * `platforms` is a JSON list of {name, ctr_pct, converts_pct}.
     */
    public static function campaignEconomics(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CAMPAIGN_ECONOMICS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CAMPAIGN_ECONOMICS . "` (
                `aff_campaign_id` mediumint(8) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `econ_model` varchar(12) DEFAULT NULL,
                `econ_order_value` decimal(16,5) DEFAULT NULL,
                `econ_monthly_churn_pct` decimal(8,5) DEFAULT NULL,
                `econ_repeat_orders_per_year` decimal(10,5) DEFAULT NULL,
                `econ_horizon_months` tinyint(3) unsigned DEFAULT NULL,
                `econ_gross_margin_pct` decimal(8,5) DEFAULT NULL,
                `econ_payment_fees_pct` decimal(8,5) DEFAULT NULL,
                `econ_refund_rate_pct` decimal(8,5) DEFAULT NULL,
                `econ_fixed_cost_per_customer` decimal(16,5) DEFAULT NULL,
                `econ_conv_rate_pct` decimal(8,5) DEFAULT NULL,
                `econ_close_rate_pct` decimal(8,5) DEFAULT NULL,
                `econ_keep_profit_pct` decimal(8,5) DEFAULT NULL,
                `econ_platforms` text DEFAULT NULL,
                `econ_updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`aff_campaign_id`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function textAds(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::TEXT_ADS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::TEXT_ADS . "` (
                `text_ad_id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `aff_campaign_id` mediumint(8) unsigned NOT NULL,
                `landing_page_id` mediumint(8) unsigned NOT NULL,
                `text_ad_deleted` tinyint(1) NOT NULL DEFAULT '0',
                `text_ad_name` varchar(100) NOT NULL,
                `text_ad_headline` varchar(100) NOT NULL,
                `text_ad_description` varchar(100) NOT NULL,
                `text_ad_display_url` varchar(100) NOT NULL,
                `text_ad_time` int(10) unsigned NOT NULL,
                `text_ad_type` tinyint(1) NOT NULL DEFAULT '0',
                PRIMARY KEY (`text_ad_id`),
                KEY `aff_campaign_id` (`aff_campaign_id`),
                KEY `text_ad_deleted` (`text_ad_deleted`),
                KEY `user_id` (`user_id`),
                KEY `text_ad_type` (`text_ad_type`),
                KEY `landing_page_id` (`landing_page_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }
}
