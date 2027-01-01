<?php
declare(strict_types=1);

namespace Prosper202\Database\Tables;

use Prosper202\Database\Schema\SchemaBuilder;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\Schema\TableRegistry;

/**
 * User and role table definitions.
 */
final class UserTables
{
    /**
     * Get all user-related table definitions.
     *
     * @return array<SchemaDefinition>
     */
    public static function getDefinitions(): array
    {
        return [
            self::users(),
            self::usersPref(),
            self::usersLog(),
            self::roles(),
            self::permissions(),
            self::rolePermission(),
            self::userRole(),
            self::publisherGrants(),
            self::apiKeys(),
            self::authKeys(),
            self::clickFilterSettings(),
            self::clickFilterEntries(),
            self::ipqsScores(),
            self::ipqsProgress(),
            self::apiKeyActivity(),
            self::apiKeyRevocations(),
            self::alertSettings(),
            self::proposalNotices(),
            self::weeklyBriefs(),
            self::alertState(),
            self::alertLog(),
            self::linkChecks(),
            self::linkRuleSwitches(),
            self::currencyChanges(),
        ];
    }

    /**
     * user_session_generation counts the changes that end every session of
     * the user (a new password, a switch-off, a removal): a session holds the
     * value it began with, and connect.php ends one that holds another
     * (Prosper202\User\SessionGeneration). From 1.9.79, added by its rung.
     */
    public static function users(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::USERS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::USERS . "` (
                `user_id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
                `user_fname` varchar(50) DEFAULT NULL,
                `user_lname` varchar(50) DEFAULT NULL,
                `user_name` varchar(50) NOT NULL,
                `user_pass` varchar(255) NOT NULL,
                `user_email` varchar(100) NOT NULL,
                `user_dash_email` varchar(100) NOT NULL,
                `user_public_publisher_id` varchar(10) DEFAULT NULL,
                `user_timezone` varchar(50) NOT NULL DEFAULT 'America/Los_Angeles',
                `user_time_register` int(10) unsigned NOT NULL,
                `user_pass_key` varchar(255) DEFAULT NULL,
                `user_pass_time` int(10) unsigned DEFAULT NULL,
                `user_api_key` varchar(255) DEFAULT NULL,
                `user_stats202_app_key` varchar(255) DEFAULT NULL,
                `user_last_login_ip_id` bigint(20) unsigned DEFAULT NULL,
                `clickserver_api_key` varchar(255) DEFAULT NULL,
                `install_hash` varchar(255) NOT NULL,
                `user_hash` varchar(255) NOT NULL,
                `modal_status` int(1) DEFAULT NULL,
                `vip_perks_status` int(1) DEFAULT NULL,
                `user_active` int(1) NOT NULL DEFAULT '1',
                `user_deleted` int(1) NOT NULL DEFAULT '0',
                `secret_key` char(48) DEFAULT NULL,
                `user_mods_lb` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `p202_customer_api_key` char(60) DEFAULT NULL,
                `user_session_generation` int(10) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`user_id`),
                UNIQUE KEY `user_name_2` (`user_name`),
                KEY `user_name` (`user_name`,`user_pass`),
                KEY `user_pass_key` (`user_pass_key`(5)),
                KEY `user_last_login_ip_id` (`user_last_login_ip_id`),
                KEY `user_public_publisher_id` (`user_public_publisher_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * user_pref_privacy's DEFAULT is a new account's setting: every path that
     * makes an account inserts this row naming user_id alone
     * (NewAccountPrivacyIsTheColumnDefaultTest). 'eu' from 1.9.79, which the
     * 1.9.78 -> 1.9.79 rung sets on an upgraded table; an account made
     * before keeps what it had ('disabled', the default until then).
     *
     * user_pref_privacy_masking, _cookies and _consent (1.9.80) are that
     * setting split by purpose, NULL following user_pref_privacy, which is
     * kept as the strictest of the three (Prosper202\Http\PrivacySwitches).
     *
     * user_pref_consent_signals (1.9.80) is what the click path does with a
     * visitor's consent cookies, NULL following user_pref_consent_tools
     * (Prosper202\Consent\Signals\SignalPolicy); user_pref_visitor_cookie_days
     * is how long p202vid lasts (Prosper202\Identity\VisitorCookieLifetime).
     *
     * user_pref_same_ip_fallback's DEFAULT, off, is a new account's: an
     * account made from 1.9.79 on credits no conversion by address until it
     * turns the guess on (Prosper202\Conversion\SameIpFallback). The 1.9.78
     * -> 1.9.79 rung turns it on for every account already there, which is
     * how they converted until then (_upgrade_same_ip_fallback()).
     *
     * user_pref_click_id_params (1.9.80) is the account's own names for the
     * postback parameter a network sends an ad click id back in, '' for none
     * (Prosper202\Conversion\ClickIdParameters).
     *
     * user_pref_fast_postbacks (1.9.80): whether a server postback is answered
     * before its conversion is recorded, off for every account until it asks
     * (Prosper202\Conversion\PostbackQueue\FastPostbacks).
     *
     * The consent columns (1.9.80, Prosper202\Consent\BannerSettings): the
     * landing page script's built-in banner (on for an account made from
     * 1.9.80 on; the upgrade leaves it off for every account already there,
     * _upgrade_consent_banner()), whether the script reads the page's own
     * consent tool (IAB TCF, Google Consent Mode), and the banner's wording,
     * '' for the default wording.
     *
     * user_request_headers_days (1.9.80) is read on user 1's row only: how
     * many days 202_click_request_flags keeps a click's request headers
     * (Prosper202\Click\RequestFlagsRetention). The upgrade gives a row
     * already there the DEFAULT, as a new install has it.
     */
    public static function usersPref(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::USERS_PREF,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::USERS_PREF . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `user_pref_limit` tinyint(3) unsigned NOT NULL DEFAULT '50',
                `user_pref_show` varchar(25) DEFAULT NULL,
                `user_pref_time_from` int(10) unsigned DEFAULT NULL,
                `user_pref_time_to` int(10) unsigned DEFAULT NULL,
                `user_pref_time_predefined` varchar(25) NOT NULL DEFAULT 'today',
                `user_pref_adv` tinyint(1) DEFAULT NULL,
                `user_pref_ppc_network_id` mediumint(8) unsigned DEFAULT NULL,
                `user_pref_ppc_account_id` mediumint(8) unsigned DEFAULT NULL,
                `user_pref_aff_network_id` mediumint(8) unsigned DEFAULT NULL,
                `user_pref_aff_campaign_id` mediumint(8) unsigned DEFAULT NULL,
                `user_pref_text_ad_id` mediumint(8) unsigned DEFAULT NULL,
                `user_pref_method_of_promotion` varchar(25) DEFAULT NULL,
                `user_pref_landing_page_id` mediumint(8) unsigned DEFAULT NULL,
                `user_pref_country_id` tinyint(3) unsigned DEFAULT NULL,
                `user_pref_region_id` tinyint(3) unsigned DEFAULT NULL,
                `user_pref_device_id` tinyint(3) unsigned DEFAULT NULL,
                `user_pref_browser_id` tinyint(3) unsigned DEFAULT NULL,
                `user_pref_platform_id` tinyint(3) unsigned DEFAULT NULL,
                `user_pref_isp_id` tinyint(3) unsigned DEFAULT NULL,
                `user_pref_subid` bigint(20) unsigned DEFAULT NULL,
                `user_pref_publisher_id` mediumint(8) unsigned DEFAULT NULL,
                `user_pref_ip` varchar(100) DEFAULT NULL,
                `user_pref_dynamic_bid` tinyint(1) NOT NULL DEFAULT '0',
                `user_pref_same_ip_fallback` tinyint(1) NOT NULL DEFAULT '0',
                `user_pref_click_id_params` varchar(255) NOT NULL DEFAULT '',
                `user_pref_fast_postbacks` tinyint(1) NOT NULL DEFAULT '0',
                `user_pref_referer` varchar(100) DEFAULT NULL,
                `user_pref_keyword` varchar(100) DEFAULT NULL,
                `user_pref_breakdown` varchar(100) NOT NULL DEFAULT 'day',
                `user_pref_chart` varchar(255) NOT NULL DEFAULT 'net',
                `user_cpc_or_cpv` char(3) NOT NULL DEFAULT 'cpc',
                `user_keyword_searched_or_bidded` varchar(255) NOT NULL DEFAULT 'searched',
                `user_pref_privacy` varchar(100) NOT NULL DEFAULT 'eu',
                `user_pref_privacy_masking` varchar(8) DEFAULT NULL,
                `user_pref_privacy_cookies` varchar(8) DEFAULT NULL,
                `user_pref_privacy_consent` varchar(8) DEFAULT NULL,
                `user_pref_consent_signals` varchar(10) DEFAULT NULL,
                `user_pref_visitor_cookie_days` smallint(5) unsigned NOT NULL DEFAULT '180',
                `user_pref_consent_banner` tinyint(1) NOT NULL DEFAULT '1',
                `user_pref_consent_tools` tinyint(1) NOT NULL DEFAULT '1',
                `user_consent_title` varchar(80) NOT NULL DEFAULT '',
                `user_consent_text` varchar(600) NOT NULL DEFAULT '',
                `user_consent_accept` varchar(40) NOT NULL DEFAULT '',
                `user_consent_reject` varchar(40) NOT NULL DEFAULT '',
                `user_consent_link` varchar(40) NOT NULL DEFAULT '',
                `user_consent_policy_url` varchar(255) NOT NULL DEFAULT '',
                `user_pref_referer_data` varchar(10) NOT NULL DEFAULT 'browser',
                `user_tracking_domain` varchar(255) NOT NULL DEFAULT '',
                `user_pref_group_2` tinyint(3) DEFAULT NULL,
                `user_pref_group_3` tinyint(3) DEFAULT NULL,
                `user_pref_group_4` tinyint(3) DEFAULT NULL,
                `user_pref_group_1` tinyint(3) DEFAULT NULL,
                `cache_time` varchar(4) NOT NULL DEFAULT '0',
                `cb_key` varchar(250) DEFAULT NULL,
                `cb_verified` tinyint(1) NOT NULL DEFAULT '0',
                `maxmind_isp` tinyint(1) NOT NULL DEFAULT '0',
                `chart_time_range` char(10) DEFAULT 'days',
                `user_slack_incoming_webhook` text DEFAULT NULL,
                `user_pref_cloak_referer` varchar(11) DEFAULT 'origin',
                `auto_cron` tinyint(1) NOT NULL DEFAULT '0',
                `user_daily_email` char(2) NOT NULL DEFAULT '07',
                `user_auto_database_optimization_days` int(11) unsigned DEFAULT '0',
                `user_delete_data_clickid` int(10) unsigned DEFAULT NULL,
                `zaxaa_api_signature` varchar(250) DEFAULT NULL,
                `jvzoo_ipn_secret_key` varchar(250) DEFAULT NULL,
                `jvzoo_roleless_role` varchar(16) NOT NULL DEFAULT 'affiliate',
                `user_account_currency` char(3) NOT NULL DEFAULT 'USD',
                `facebook_ads_linked` int(1) NOT NULL DEFAULT '0',
                `user_pref_ad_settings` varchar(11) NOT NULL DEFAULT 'show_all',
                `ipqs_api_key` varchar(250) DEFAULT NULL,
                `user_ltv_customer_cparam` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `user_ltv_personalization_fields` varchar(500) NOT NULL DEFAULT '',
                `user_ltv_score_weights` varchar(100) NOT NULL DEFAULT '',
                `user_ltv_rec_fatigue` varchar(20) NOT NULL DEFAULT '',
                `user_payback_margin_pct` decimal(5,2) DEFAULT NULL,
                `lpo_site_key` varchar(64) NOT NULL DEFAULT '',
                `lpo_status` varchar(16) NOT NULL DEFAULT '',
                `lpo_bridge_config` text DEFAULT NULL,
                `lpo_ctx_kw` tinyint(1) NOT NULL DEFAULT '1',
                `user_delete_data_before` int(10) unsigned DEFAULT NULL,
                `paykickstart_ipn_secret_keys` text DEFAULT NULL,
                `analytics_consent` enum('granted','denied','unset') NOT NULL DEFAULT 'unset',
                `analytics_consent_at` datetime DEFAULT NULL,
                `analytics_consent_source` varchar(32) DEFAULT NULL,
                `email_marketing_consent` enum('granted','denied','unset') NOT NULL DEFAULT 'unset',
                `email_marketing_consent_at` datetime DEFAULT NULL,
                `eu_consent_prompt_seen` tinyint(1) NOT NULL DEFAULT '0',
                `analytics_geo_is_eu` tinyint(1) DEFAULT NULL,
                `consent_version` bigint unsigned NOT NULL DEFAULT '0',
                `consent_acked_version` bigint unsigned NOT NULL DEFAULT '0',
                `analytics_revoked_version` bigint unsigned NOT NULL DEFAULT '0',
                `user_request_headers_days` smallint(5) unsigned NOT NULL DEFAULT '60',
                `user_retention_clicks_days` smallint(5) unsigned NOT NULL DEFAULT '0',
                `user_retention_conversions_days` smallint(5) unsigned NOT NULL DEFAULT '0',
                `user_retention_ips_days` smallint(5) unsigned NOT NULL DEFAULT '0',
                `user_retention_identity_days` smallint(5) unsigned NOT NULL DEFAULT '0',
                `user_retention_deliveries_days` smallint(5) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function usersLog(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::USERS_LOG,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::USERS_LOG . "` (
                `login_id` mediumint(9) NOT NULL auto_increment,
                `user_name` varchar(255) NOT NULL,
                `user_pass` varchar(255) NOT NULL,
                `ip_address` varchar(255) NOT NULL,
                `login_time` int(10) unsigned NOT NULL,
                `login_success` tinyint(1) NOT NULL,
                `login_error` text NOT NULL,
                `login_server` text NOT NULL,
                `login_session` text NOT NULL,
                PRIMARY KEY (`login_id`),
                KEY `login_pass` (`login_success`),
                KEY `ip_address` (`ip_address`(191)),
                KEY `throttle_user` (`user_name`(64), `login_success`, `login_time`),
                KEY `throttle_ip` (`ip_address`(45), `login_success`, `login_time`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function roles(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::ROLES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::ROLES . "` (
                `role_id` int(11) NOT NULL AUTO_INCREMENT,
                `role_name` varchar(50) NOT NULL,
                PRIMARY KEY (`role_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function permissions(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::PERMISSIONS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::PERMISSIONS . "` (
                `permission_id` int(11) NOT NULL AUTO_INCREMENT,
                `permission_description` varchar(50) NOT NULL,
                PRIMARY KEY (`permission_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function rolePermission(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::ROLE_PERMISSION,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::ROLE_PERMISSION . "` (
                `role_id` int(11) NOT NULL,
                `permission_id` int(11) NOT NULL,
                KEY `role_id` (`role_id`),
                KEY `permission_id` (`permission_id`),
                CONSTRAINT `202_role_permission_ibfk_1` FOREIGN KEY (`role_id`) REFERENCES `202_roles` (`role_id`),
                CONSTRAINT `202_role_permission_ibfk_2` FOREIGN KEY (`permission_id`) REFERENCES `202_permissions` (`permission_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function userRole(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::USER_ROLE,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::USER_ROLE . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `role_id` int(11) NOT NULL,
                UNIQUE KEY `uniq_user_role` (`user_id`,`role_id`),
                KEY `role_id` (`role_id`),
                CONSTRAINT `202_user_role_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `202_users` (`user_id`),
                CONSTRAINT `202_user_role_ibfk_2` FOREIGN KEY (`role_id`) REFERENCES `202_roles` (`role_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The publishers each account's publisher links may credit, from 1.9.80
     * (Prosper202\Click\PublisherCredit): user_id is the link's account,
     * publisher_user_id the publisher. A row is made when the account makes
     * a link for the publisher in Get Links or gives them the Publisher role,
     * and removed in Get Links; the 1.9.80
     * rung grants every pair that could be credited before it.
     */
    public static function publisherGrants(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::PUBLISHER_GRANTS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::PUBLISHER_GRANTS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `publisher_user_id` mediumint(8) unsigned NOT NULL,
                `granted_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`user_id`, `publisher_user_id`),
                KEY `publisher_user_id` (`publisher_user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function apiKeys(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::API_KEYS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::API_KEYS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `api_key` varchar(250) NOT NULL DEFAULT '',
                `scope` text DEFAULT NULL,
                `label` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
                `created_at` int(10) NOT NULL,
                `key_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `key_prefix` varchar(16) DEFAULT NULL,
                `watcher_token` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `last_used_at` int(10) unsigned DEFAULT NULL,
                `last_used_api` varchar(8) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
                `last_used_client` varchar(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
                `ends_at` int(10) unsigned DEFAULT NULL,
                `connect_install` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
                `extension_id` int(10) unsigned DEFAULT NULL,
                `device_name` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
                KEY `202_api_keys_key_hash` (`key_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * When each key last read, wrote and proposed in each area of API v3
     * (Prosper202\User\ApiKeyActivity). From 1.9.80, added by its rung.
     */
    public static function apiKeyActivity(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::API_KEY_ACTIVITY,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::API_KEY_ACTIVITY . "` (
                `key_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `area` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `kind` varchar(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `first_at` int(10) unsigned NOT NULL,
                `last_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`key_hash`,`area`,`kind`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * What is kept of a revoked key for a time (Prosper202\User\RevokedKeys):
     * nothing the key can be told by. activity_id is a random stand-in that
     * its 202_api_key_activity rows carry in place of the key's hash. From
     * 1.9.80, added by its rung.
     */
    public static function apiKeyRevocations(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::API_KEY_REVOCATIONS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::API_KEY_REVOCATIONS . "` (
                `activity_id` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `label` varchar(100) DEFAULT NULL,
                `key_start` varchar(4) NOT NULL,
                `revoked_by` mediumint(8) unsigned NOT NULL,
                `revoked_at` int(10) unsigned NOT NULL,
                `listed` mediumtext NOT NULL,
                PRIMARY KEY (`activity_id`),
                KEY `user_id` (`user_id`,`revoked_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    public static function authKeys(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::AUTH_KEYS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::AUTH_KEYS . "` (
                `user_id` mediumint(8) NOT NULL,
                `auth_key` varchar(64) NOT NULL,
                `expires` int(11) NOT NULL,
                KEY `202_auth_keys_user_id_auth_key` (`user_id`,`auth_key`),
                KEY `202_auth_keys_expires` (`expires`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * An account's click filter switches (Prosper202\Click\Filter\
     * ClickFilterSettings): none for an account that never changed them,
     * which is filtered by the defaults, the same values as the columns'.
     * repeat_window is in seconds, one of ClickFilterSettings::WINDOWS. From
     * 1.9.79, added by its rung.
     */
    public static function clickFilterSettings(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICK_FILTER_SETTINGS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICK_FILTER_SETTINGS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `sign_in_addresses` tinyint(1) unsigned NOT NULL DEFAULT '1',
                `crawler_ranges` tinyint(1) unsigned NOT NULL DEFAULT '1',
                `repeat_visits` tinyint(1) unsigned NOT NULL DEFAULT '1',
                `repeat_window` int(10) unsigned NOT NULL DEFAULT '86400',
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * An account's address list: an IPv4 or IPv6 block (one address is a /32
     * or /128) whose clicks are always counted or always filtered
     * (Prosper202\Click\Filter\ClickFilterEntry). range_start and range_end are
     * the block's first and last address, packed, so the click path asks one
     * index probe; family keeps IPv4 and IPv6 apart in it. One entry per
     * block (user_range). From 1.9.79, added by its rung.
     */
    public static function clickFilterEntries(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICK_FILTER_ENTRIES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICK_FILTER_ENTRIES . "` (
                `entry_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `family` tinyint(1) unsigned NOT NULL,
                `range_start` varbinary(16) NOT NULL,
                `range_end` varbinary(16) NOT NULL,
                `prefix` tinyint(3) unsigned NOT NULL,
                `action` varchar(6) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `note` varchar(255) NOT NULL DEFAULT '',
                `created_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`entry_id`),
                UNIQUE KEY `user_range` (`user_id`, `family`, `range_start`, `prefix`),
                KEY `user_match` (`user_id`, `family`, `range_start`, `range_end`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * IPQualityScore's fraud score of an address, per account
     * (Prosper202\Fraud\IpqsScoring): reused for a day, so a repeat visitor
     * costs one lookup, then deleted; why a click was filtered stays in
     * 202_clicks_filter_reason. ip_id is the click's 202_ips row. From
     * 1.9.80, added by its rung.
     */
    public static function ipqsScores(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::IPQS_SCORES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::IPQS_SCORES . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `ip_id` bigint(20) unsigned NOT NULL,
                `fraud_score` tinyint(3) unsigned NOT NULL,
                `scored_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`user_id`, `ip_id`),
                KEY `scored_at` (`scored_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * How far IPQualityScore scoring has walked an account's clicks (the
     * last click scored, by time and id), and its last failed lookup, which
     * holds the account back until retry_at. From 1.9.80, added by its rung.
     * late_from, from 1.9.80, is the earliest click an edge sent late since
     * the last run started (IpqsScoring::takeBack()); NULL when none was.
     */
    public static function ipqsProgress(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::IPQS_PROGRESS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::IPQS_PROGRESS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `cursor_time` int(10) unsigned NOT NULL DEFAULT '0',
                `cursor_click_id` bigint(20) unsigned NOT NULL DEFAULT '0',
                `last_run_at` int(10) unsigned NOT NULL DEFAULT '0',
                `last_lookup_at` int(10) unsigned DEFAULT NULL,
                `failures` smallint(5) unsigned NOT NULL DEFAULT '0',
                `retry_at` int(10) unsigned NOT NULL DEFAULT '0',
                `last_error` varchar(255) DEFAULT NULL,
                `last_error_at` int(10) unsigned DEFAULT NULL,
                `late_from` int(10) unsigned DEFAULT NULL,
                PRIMARY KEY (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * An account's money-loss alerts (Prosper202\Alerts\AlertSettings): no
     * row is the defaults, which are on; an account that turns them off has
     * a row with enabled 0. From 1.9.80, added by its rung.
     */
    public static function alertSettings(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::ALERT_SETTINGS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::ALERT_SETTINGS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `enabled` tinyint(1) unsigned NOT NULL DEFAULT '1',
                `notify_slack` tinyint(1) unsigned NOT NULL DEFAULT '1',
                `notify_email` tinyint(1) unsigned NOT NULL DEFAULT '1',
                `notify_webhook` tinyint(1) unsigned NOT NULL DEFAULT '1',
                `gap_multiple` tinyint(3) unsigned NOT NULL DEFAULT '5',
                `min_conversions` smallint(5) unsigned NOT NULL DEFAULT '10',
                `daily_cost_cap` decimal(12,2) NOT NULL DEFAULT '0.00',
                `updated_at` int(10) unsigned NOT NULL,
                `check_links` tinyint(1) unsigned NOT NULL DEFAULT '1',
                `open_offer_links` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `switch_off_dead_rules` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `notify_telegram` tinyint(1) unsigned NOT NULL DEFAULT '1',
                PRIMARY KEY (`user_id`),
                KEY `enabled` (`enabled`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Whether a user is told of changes proposed for them, and the proposals
     * waiting for their next notice (Prosper202\Proposals\ProposalNotices).
     * No row is off. From 1.9.80, added by its rung.
     */
    public static function proposalNotices(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::PROPOSAL_NOTICES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::PROPOSAL_NOTICES . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `enabled` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `waiting` int(10) unsigned NOT NULL DEFAULT '0',
                `waiting_since` int(10) unsigned NOT NULL DEFAULT '0',
                `first_change_id` varchar(28) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                `first_expires_at` int(10) unsigned NOT NULL DEFAULT '0',
                `sent_at` int(10) unsigned NOT NULL DEFAULT '0',
                `retry_at` int(10) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`user_id`),
                KEY `waiting_since` (`waiting_since`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Whether a user gets the weekly brief, when the next is due, how often
     * that one was tried, when one last went out, and why the last did not
     * (Prosper202\Brief\BriefSchedule). `proposed_id` is the last change an
     * API key proposed for the user, and `proposed_until` when it expires: how
     * the cron job knows that proposals wait in a store it cannot see. No row
     * is off. From 1.9.80, added by
     * its rung.
     */
    public static function weeklyBriefs(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::WEEKLY_BRIEFS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::WEEKLY_BRIEFS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `enabled` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `next_at` int(10) unsigned NOT NULL DEFAULT '0',
                `tries` tinyint(3) unsigned NOT NULL DEFAULT '0',
                `sent_at` int(10) unsigned NOT NULL DEFAULT '0',
                `problem` varchar(255) NOT NULL DEFAULT '',
                `proposed_id` varchar(64) NOT NULL DEFAULT '',
                `proposed_until` int(10) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`user_id`),
                KEY `enabled_next` (`enabled`,`next_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The last incident each alert was sent for, per campaign: the campaign's
     * last conversion for conversions_stopped, the local day's start for
     * spend_without_conversions, the day (in days since 1970, UTC) for
     * postback_refusals_spiked, and the hour (in hours since 1970) the
     * latest open incident began for click_ids_missing; those two are about
     * the account and are recorded under campaign 0
     * (Prosper202\Alerts\MysqlAlertStore). Each open click_ids_missing
     * incident also has a row under its traffic source's id, kind
     * `click_ids_missing.<family>`, removed when the source recovers. A new
     * incident has another key, so it is sent again. delivered 0 is an
     * incident every channel failed for, tried again until attempts reaches
     * AlertRun::MAX_ATTEMPTS. The run's own rows are user 0's: its cursor,
     * where the install is served (detail holds its path under the document
     * root), which a command-line run cannot tell, and what the cron has
     * said once about a table's partitions (PartitionMaintenance). An account's
     * rows under campaign 0 with no detector's kind time what it may do
     * once in a while (MysqlAlertStore::claimTurn()). From 1.9.80.
     */
    public static function alertState(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::ALERT_STATE,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::ALERT_STATE . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `aff_campaign_id` mediumint(8) unsigned NOT NULL,
                `alert_kind` varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `incident_key` int(10) unsigned NOT NULL,
                `alerted_at` int(10) unsigned NOT NULL,
                `delivered` tinyint(1) unsigned NOT NULL DEFAULT '1',
                `attempts` tinyint(3) unsigned NOT NULL DEFAULT '1',
                `detail` varchar(255) DEFAULT NULL,
                PRIMARY KEY (`user_id`, `aff_campaign_id`, `alert_kind`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The alerts an account was raised, one row per incident, for Home and
     * the settings card to show whatever a channel did with them
     * (Prosper202\Alerts\MysqlAlertStore). last_seen_at is the last hourly
     * run the problem still held at. delivery is 0 not tried yet, 1 a
     * channel took it, 2 every channel tried failed, 3 the account has
     * nowhere to send it; delivery_note says why for each channel that did
     * not take it. Rows are kept AlertRun::LOG_DAYS days. From 1.9.80.
     */
    public static function alertLog(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::ALERT_LOG,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::ALERT_LOG . "` (
                `alert_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `aff_campaign_id` mediumint(8) unsigned NOT NULL,
                `alert_kind` varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `incident_key` int(10) unsigned NOT NULL,
                `message` text NOT NULL,
                `first_seen_at` int(10) unsigned NOT NULL,
                `last_seen_at` int(10) unsigned NOT NULL,
                `delivery` tinyint(3) unsigned NOT NULL DEFAULT '0',
                `attempts` tinyint(3) unsigned NOT NULL DEFAULT '0',
                `sent_by` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                `delivery_note` text DEFAULT NULL,
                `actions` text DEFAULT NULL,
                PRIMARY KEY (`alert_id`),
                UNIQUE KEY `incident` (`user_id`, `aff_campaign_id`, `alert_kind`, `incident_key`),
                KEY `user_seen` (`user_id`, `last_seen_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * What the last hourly check of each link an account sends visitors to
     * found (Prosper202\Links\LinkWatchStore): the address checked, since a
     * change of it starts the link over; how it stands and since when; and
     * the routes it is known to take (LinkState). From 1.9.80.
     */
    public static function linkChecks(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LINK_CHECKS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LINK_CHECKS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `link_kind` varchar(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `link_id` int(10) unsigned NOT NULL,
                `slot` tinyint(3) unsigned NOT NULL,
                `campaign_id` int(10) unsigned NOT NULL DEFAULT '0',
                `label` varchar(500) NOT NULL,
                `checked_url` text NOT NULL,
                `link_status` varchar(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `detail` varchar(500) NOT NULL,
                `failures` smallint(5) unsigned NOT NULL DEFAULT '0',
                `down_since` int(10) unsigned DEFAULT NULL,
                `http_status` smallint(5) unsigned DEFAULT NULL,
                `routes` text NOT NULL,
                `new_route` text DEFAULT NULL,
                `changed_at` int(10) unsigned DEFAULT NULL,
                `change_detail` varchar(500) NOT NULL DEFAULT '',
                `checked_at` int(10) unsigned NOT NULL,
                `opened_at` int(10) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`user_id`, `link_kind`, `link_id`, `slot`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The redirector rules the link check switched off, to be switched on
     * again (Prosper202\Links\RuleFailover). From 1.9.80.
     */
    public static function linkRuleSwitches(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LINK_RULE_SWITCHES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LINK_RULE_SWITCHES . "` (
                `rule_id` int(10) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `rotator_id` int(10) unsigned NOT NULL,
                `switched_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`rule_id`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The account's currency over time, from 1.9.80: each change of it
     * (kind 'change', CurrencyChange::record(), written in the transaction
     * that changes it), each owner's statement of what it was before a date
     * ('owner', RowCurrency::recordBefore()), and where the record begins on
     * an upgraded install ('upgrade': the currency then, nothing known
     * before). RowCurrency::inForceAt() reads it; Personal settings lists
     * the changes.
     */
    public static function currencyChanges(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CURRENCY_CHANGES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CURRENCY_CHANGES . "` (
                `change_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `changed_at` int(10) unsigned NOT NULL,
                `from_currency` char(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `to_currency` char(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `kind` varchar(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'change',
                PRIMARY KEY (`change_id`),
                KEY `user_changed` (`user_id`, `changed_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }
}
