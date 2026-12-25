<?php
declare(strict_types=1);

namespace Prosper202\Database\Tables;

use Prosper202\Database\Schema\SchemaBuilder;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\Schema\TableRegistry;

/**
 * LTV (customer lifetime value) table definitions: customer identity + CRM,
 * alias resolution, custom fields, the unified revenue ledger, products/line
 * items, subscriptions, and integration/webhook configuration.
 *
 * Keep these definitions in sync with 202-config/migrations/create_ltv_tables.sql
 * and the corresponding block in functions-upgrade.php, which converge existing
 * installs onto the same schema.
 */
final class LtvTables
{
    /**
     * Get all LTV-related table definitions.
     *
     * @return array<SchemaDefinition>
     */
    public static function getDefinitions(): array
    {
        return [
            self::customers(),
            self::customerAliases(),
            self::customerFields(),
            self::customerFieldValues(),
            self::revenueEvents(),
            self::revenueReceipts(),
            self::revenueReferenceRepairs(),
            self::products(),
            self::revenueLineItems(),
            self::subscriptions(),
            self::ltvIntegrations(),
            self::ltvWebhooks(),
            self::ltvWebhookDeliveries(),
            self::personalizationTokens(),
            self::offerPools(),
            self::offerExposures(),
            self::offerTests(),
            self::offerDecisions(),
            self::offerTransitions(),
            self::offerRecommendations(),
            self::engagementEvents(),
            self::companies(),
            self::paybackLearning(),
        ];
    }

    /** An account publishes its entire cross-sell graph in a single atomic write. */
    public static function offerPools(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::OFFER_POOLS,
            "CREATE TABLE IF NOT EXISTS `202_offer_pools` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `revision` int(10) unsigned NOT NULL,
                `policy` mediumtext NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /** The approval pins all goal and offer versions. Pausing retains the original snapshot. */
    public static function offerTests(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::OFFER_TESTS,
            "CREATE TABLE IF NOT EXISTS `202_offer_tests` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `approval` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `pool` varchar(40) COLLATE utf8mb4_bin NOT NULL,
                `campaign_id` mediumint(8) unsigned NOT NULL,
                `experiment` varchar(72) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `revision` int unsigned NOT NULL,
                `active` tinyint unsigned DEFAULT NULL,
                `snapshot` mediumtext NOT NULL,
                `published_at` int unsigned NOT NULL,
                `recorded_count` bigint unsigned NOT NULL DEFAULT 0,
                `paused_at` int unsigned DEFAULT NULL,
                PRIMARY KEY (`user_id`,`approval`),
                UNIQUE KEY `versioned` (`user_id`,`pool`,`campaign_id`,`revision`),
                UNIQUE KEY `live_offer` (`user_id`,`pool`,`campaign_id`,`active`),
                UNIQUE KEY `live_experiment` (`user_id`,`experiment`,`active`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    public static function offerDecisions(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::OFFER_DECISIONS,
            "CREATE TABLE IF NOT EXISTS `202_offer_decisions` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `decision` char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `approval` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `assignment` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `customer_id` bigint unsigned NOT NULL,
                `click_id` bigint unsigned NOT NULL,
                `campaign_id` mediumint(8) unsigned NOT NULL,
                `variant` varchar(191) COLLATE utf8mb4_bin NOT NULL,
                `rendered` tinyint unsigned NOT NULL,
                `shown_at` int unsigned NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `account_decision` (`user_id`,`decision`),
                UNIQUE KEY `one_assignment` (`user_id`,`assignment`),
                UNIQUE KEY `one_visit` (`user_id`,`click_id`,`campaign_id`),
                KEY `click_retention` (`click_id`),
                KEY `report` (`user_id`,`approval`,`id`),
                KEY `enrolled` (`user_id`,`customer_id`,`approval`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /** Individual deliveries for rolling windows. The lifetime totals cannot answer a window query. */
    public static function offerExposures(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::OFFER_EXPOSURES,
            "CREATE TABLE IF NOT EXISTS `202_offer_exposures` (
                `exposure_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `customer_id` bigint(20) unsigned NOT NULL,
                `pool` varchar(40) COLLATE utf8mb4_bin NOT NULL,
                `campaign_id` mediumint(8) unsigned NOT NULL,
                `shown_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`exposure_id`),
                KEY `recent` (`user_id`,`customer_id`,`shown_at`),
                KEY `retention` (`shown_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The payback model fitted from each account's own customers
     * (Prosper202\Ltv\Payback\Learning\PaybackLearner): one row per account
     * and currency, the fit as JSON with its backtests, refreshed by the
     * hourly maintenance once a day and on demand, so a report reads it without fitting.
     * status is 'fitted', 'failed' (message says why) or 'pending' (a first
     * fit is running). tried_at is the last attempt, fitted or not, so an
     * account whose fit keeps failing waits behind the others; failures
     * counts the attempts that failed since the last fit, which the
     * maintenance backs off by, and failure is the last one's reason.
     * running_by and running_since name the fit running now, for the answer
     * to a second one (the fit itself is held to one at a time by a lock).
     */
    public static function paybackLearning(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::PAYBACK_LEARNING,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::PAYBACK_LEARNING . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `currency` char(3) COLLATE utf8mb4_bin NOT NULL,
                `model_version` smallint(5) unsigned NOT NULL,
                `status` varchar(16) NOT NULL,
                `message` varchar(500) DEFAULT NULL,
                `fitted_at` int(10) unsigned NOT NULL,
                `data_through` int(10) unsigned NOT NULL,
                `tried_at` int(10) unsigned NOT NULL DEFAULT 0,
                `failures` smallint(5) unsigned NOT NULL DEFAULT 0,
                `failure` varchar(200) DEFAULT NULL,
                `running_by` varchar(16) NOT NULL DEFAULT '',
                `running_since` int(10) unsigned NOT NULL DEFAULT 0,
                `fit_seconds` decimal(8,2) NOT NULL DEFAULT '0.00',
                `model` mediumtext DEFAULT NULL,
                PRIMARY KEY (`user_id`,`currency`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Recommendation decision log: one rollup row per (user, customer,
     * campaign, surface) recording how often a next-offer suggestion actually
     * REACHED the customer (personalization seal, API-delivered sends) and
     * whether they converted on it afterward. This is the substrate every
     * serving policy reads: the fatigue rule keys on times_shown/first_shown,
     * and future adaptive/MVT policies would derive their own scoring
     * aggregates from the same rows — SUM(times_shown) and COUNT(converted_at)
     * per campaign are the per-campaign inputs those policies would score on;
     * `policy` records which serving policy made each decision so policies
     * can be compared offline.
     */
    public static function offerRecommendations(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::OFFER_RECOMMENDATIONS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::OFFER_RECOMMENDATIONS . "` (
                `rec_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `customer_id` bigint(20) unsigned NOT NULL,
                `campaign_id` mediumint(8) unsigned NOT NULL,
                `surface` varchar(20) NOT NULL DEFAULT 'lp',
                `basis` varchar(30) NOT NULL DEFAULT '',
                `policy` varchar(30) NOT NULL DEFAULT 'default',
                `times_shown` int(10) unsigned NOT NULL DEFAULT '1',
                `first_shown_at` int(10) unsigned NOT NULL,
                `last_shown_at` int(10) unsigned NOT NULL,
                `converted_at` int(10) unsigned DEFAULT NULL,
                PRIMARY KEY (`rec_id`),
                UNIQUE KEY `uniq_rec` (`user_id`,`customer_id`,`campaign_id`,`surface`),
                KEY `arm_aggregates` (`user_id`,`campaign_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * First-class company (ABM account) records. Customers attach via
     * 202_customers.company_id; the legacy free-text 202_customers.company
     * column is kept in sync (renames rewrite it) so string-grouped reports
     * keep working for rows that predate the entity. normalized_name is the
     * lowercased, whitespace-collapsed form that dedups "Acme" / "acme ";
     * domain enables auto-attach from a new customer's email domain.
     */
    public static function companies(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::COMPANIES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::COMPANIES . "` (
                `company_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `name` varchar(255) NOT NULL,
                `normalized_name` varchar(191) NOT NULL,
                `domain` varchar(191) DEFAULT NULL,
                `created_at` int(10) unsigned NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`company_id`),
                UNIQUE KEY `uniq_user_name` (`user_id`,`normalized_name`),
                UNIQUE KEY `uniq_user_domain` (`user_id`,`domain`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Manually instrumented ABM/engagement events ("pricing_viewed",
     * "whitepaper_downloaded", "demo_requested", ...) tied to a customer.
     * Written by the authenticated /ltv/events API (source 'api') and by the
     * public token-authenticated site beacon (source 'site' — the
     * personalization token proves the browser belongs to the customer
     * without exposing any enumerable id).
     */
    public static function engagementEvents(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::ENGAGEMENT_EVENTS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::ENGAGEMENT_EVENTS . "` (
                `engagement_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `customer_id` bigint(20) unsigned NOT NULL,
                `event_name` varchar(64) NOT NULL,
                `source` enum('api','site') NOT NULL DEFAULT 'api',
                `click_id` bigint(20) unsigned DEFAULT NULL,
                `event_value` decimal(12,3) DEFAULT NULL,
                `occurred_at` int(10) unsigned NOT NULL,
                `created_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`engagement_id`),
                KEY `customer_time` (`user_id`,`customer_id`,`occurred_at`),
                KEY `event_lookup` (`user_id`,`event_name`,`occurred_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Account-scoped offer-transition statistics ("customers who converted on
     * A later converted on B"), rebuilt from the revenue ledger by the
     * ltv_maintenance cronjob. Drives the deterministic next-offer
     * recommendation:
     *   transition_count — distinct customers who converted on A then EVER on B
     *   adjacent_count   — subset whose very next distinct campaign was B
     *   from_customers   — distinct customers who converted on A at all
     *                      (the denominator for transition confidence)
     *   last_seen_at     — most recent B-conversion among those transitions
     *                      (drives recency decay in the scorer)
     */
    public static function offerTransitions(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::OFFER_TRANSITIONS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::OFFER_TRANSITIONS . "` (
                `transition_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `from_campaign_id` mediumint(8) unsigned NOT NULL,
                `to_campaign_id` mediumint(8) unsigned NOT NULL,
                `transition_count` int(10) unsigned NOT NULL DEFAULT '0',
                `adjacent_count` int(10) unsigned NOT NULL DEFAULT '0',
                `from_customers` int(10) unsigned NOT NULL DEFAULT '0',
                `last_seen_at` int(10) unsigned NOT NULL DEFAULT '0',
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`transition_id`),
                UNIQUE KEY `uniq_transition` (`user_id`,`from_campaign_id`,`to_campaign_id`),
                KEY `from_lookup` (`user_id`,`from_campaign_id`,`transition_count`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Landing-page personalization tokens: random bearer capabilities minted
     * at redirect time for cookie-verified customers. The raw token is never
     * stored — only its SHA-256. On first redemption the response payload is
     * sealed into `snapshot`; replays return the snapshot verbatim until
     * replay_until, so a leaked token can never reveal anything beyond what
     * the visitor already saw.
     */
    public static function personalizationTokens(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::PERSONALIZATION_TOKENS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::PERSONALIZATION_TOKENS . "` (
                `p13n_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `token_hash` binary(32) NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `customer_id` bigint(20) unsigned NOT NULL,
                `click_id` bigint(20) unsigned DEFAULT NULL,
                `created_at` int(10) unsigned NOT NULL,
                `first_use_deadline` int(10) unsigned NOT NULL,
                `replay_until` int(10) unsigned NOT NULL,
                `redeemed_at` int(10) unsigned DEFAULT NULL,
                `snapshot` text DEFAULT NULL,
                PRIMARY KEY (`p13n_id`),
                UNIQUE KEY `uniq_token_hash` (`token_hash`),
                KEY `customer_lookup` (`customer_id`),
                KEY `purge_sweep` (`replay_until`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Customer identity + CRM fields + cached rollups.
     *
     * The rollup columns (order_count, total_revenue, refunded_amount,
     * active_subscription_count, mrr) are a derived cache of 202_revenue_events
     * — bumped transactionally on ingest for freshness and reconciled from the
     * ledger by the ltv_maintenance cronjob. The ledger is the source of truth.
     */
    public static function customers(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CUSTOMERS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CUSTOMERS . "` (
                `customer_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `merged_into_customer_id` bigint(20) unsigned DEFAULT NULL,
                `primary_ref` varchar(255) NOT NULL,
                `first_name` varchar(100) DEFAULT NULL,
                `last_name` varchar(100) DEFAULT NULL,
                `email` varchar(255) DEFAULT NULL,
                `email_hash` binary(32) DEFAULT NULL,
                `phone` varchar(50) DEFAULT NULL,
                `company` varchar(255) DEFAULT NULL,
                `company_id` bigint(20) unsigned DEFAULT NULL,
                `address_line1` varchar(255) DEFAULT NULL,
                `address_line2` varchar(255) DEFAULT NULL,
                `city` varchar(100) DEFAULT NULL,
                `region` varchar(100) DEFAULT NULL,
                `postal_code` varchar(20) DEFAULT NULL,
                `country` char(2) DEFAULT NULL,
                `first_seen_time` int(10) unsigned NOT NULL,
                `last_activity_time` int(10) unsigned NOT NULL,
                `first_click_id` bigint(20) unsigned DEFAULT NULL,
                `order_count` int(10) unsigned NOT NULL DEFAULT '0',
                `total_revenue` decimal(16,5) NOT NULL DEFAULT '0.00000',
                `refunded_amount` decimal(16,5) NOT NULL DEFAULT '0.00000',
                `active_subscription_count` int(10) unsigned NOT NULL DEFAULT '0',
                `mrr` decimal(14,5) NOT NULL DEFAULT '0.00000',
                `status` varchar(20) NOT NULL DEFAULT 'active',
                `created_at` int(10) unsigned NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`customer_id`),
                KEY `user_email_hash` (`user_id`,`email_hash`),
                KEY `user_last_activity` (`user_id`,`last_activity_time`),
                KEY `user_first_click` (`user_id`,`first_click_id`),
                KEY `merged_into` (`merged_into_customer_id`),
                KEY `user_company` (`user_id`,`company_id`),
                KEY `user_company_string` (`user_id`,`company_id`,`merged_into_customer_id`,`company`(1))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Resolution index: many external identifiers map to one internal customer.
     * alias_hash is SHA-256 of alias_value so the unique key stays inside the
     * InnoDB index-size limit regardless of value length or charset.
     */
    public static function customerAliases(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CUSTOMER_ALIASES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CUSTOMER_ALIASES . "` (
                `alias_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `customer_id` bigint(20) unsigned NOT NULL,
                `alias_type` varchar(50) NOT NULL,
                `alias_value` varchar(255) NOT NULL,
                `alias_hash` binary(32) NOT NULL,
                `created_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`alias_id`),
                UNIQUE KEY `uniq_user_alias` (`user_id`,`alias_type`,`alias_hash`),
                KEY `customer_lookup` (`customer_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * User-defined custom field definitions for customers.
     */
    public static function customerFields(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CUSTOMER_FIELDS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CUSTOMER_FIELDS . "` (
                `field_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `field_key` varchar(64) NOT NULL,
                `label` varchar(255) NOT NULL,
                `field_type` enum('text','number','date','boolean','select','email','url') NOT NULL DEFAULT 'text',
                `options` json DEFAULT NULL,
                `is_required` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `sort_order` int(10) unsigned NOT NULL DEFAULT '0',
                `created_at` int(10) unsigned NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`field_id`),
                UNIQUE KEY `uniq_user_field_key` (`user_id`,`field_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Typed custom field values (one row per customer per field). Number and
     * date filters are index-backed; text filters scan within the
     * (user_id, field_id) slice.
     */
    public static function customerFieldValues(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CUSTOMER_FIELD_VALUES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CUSTOMER_FIELD_VALUES . "` (
                `value_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `customer_id` bigint(20) unsigned NOT NULL,
                `field_id` bigint(20) unsigned NOT NULL,
                `value_text` varchar(1000) DEFAULT NULL,
                `value_number` decimal(20,5) DEFAULT NULL,
                `value_date` int(10) unsigned DEFAULT NULL,
                PRIMARY KEY (`value_id`),
                UNIQUE KEY `uniq_customer_field` (`customer_id`,`field_id`),
                KEY `user_field_number` (`user_id`,`field_id`,`value_number`),
                KEY `user_field_date` (`user_id`,`field_id`,`value_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Unified revenue ledger — the single source of truth for money.
     *
     * Idempotency is per source: conversion-sourced events are unique per
     * conv_id (one purchase event per conversion; upstream dedup on
     * (click_id, transaction_id) already gates replays); api/import events
     * dedup on the caller-supplied idempotency_key. MySQL unique keys ignore
     * NULLs, so rows without the respective key are unaffected.
     * idempotency_key is utf8mb4_bin: the caller chose it, so `Key-A` and
     * `key-a` are two requests, and under the table's case-insensitive
     * collation the second was answered as a replay of the first and its
     * revenue dropped (CLAUDE.md #17).
     */
    public static function revenueEvents(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::REVENUE_EVENTS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::REVENUE_EVENTS . "` (
                `event_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `customer_id` bigint(20) unsigned NOT NULL,
                `event_type` enum('purchase','renewal','one_time','refund','chargeback','adjustment') NOT NULL,
                `amount` decimal(16,5) NOT NULL,
                `currency` char(3) NOT NULL DEFAULT 'USD',
                `occurred_at` int(10) unsigned NOT NULL,
                `source` enum('conversion','subscription','api','import') NOT NULL,
                `conv_id` int(11) unsigned DEFAULT NULL,
                `subscription_id` bigint(20) unsigned DEFAULT NULL,
                `click_id` bigint(20) unsigned DEFAULT NULL,
                `external_ref` varchar(255) DEFAULT NULL,
                `transaction_id` varchar(255) DEFAULT NULL,
                `idempotency_key` varchar(191) COLLATE utf8mb4_bin DEFAULT NULL,
                `created_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`event_id`),
                UNIQUE KEY `uniq_conv` (`conv_id`),
                UNIQUE KEY `uniq_user_idempotency` (`user_id`,`idempotency_key`),
                KEY `user_customer_time` (`user_id`,`customer_id`,`occurred_at`),
                KEY `user_transaction` (`user_id`,`transaction_id`(80)),
                KEY `user_customer_event` (`user_id`,`customer_id`,`event_id`),
                KEY `user_time` (`user_id`,`occurred_at`),
                KEY `user_currency` (`user_id`,`currency`,`customer_id`),
                KEY `subscription_lookup` (`subscription_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /** A resumable approval journal. No names, email addresses, keys or raw exports. */
    public static function revenueReceipts(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::REVENUE_RECEIPTS,
            "CREATE TABLE IF NOT EXISTS `202_revenue_receipts` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `batch_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `export_hash` char(64) NOT NULL,
                `receipt` mediumtext NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`user_id`,`batch_hash`),
                KEY `expires` (`updated_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /** Each reference filled on a ledger event that lacked it, what it was checked against and why. */
    public static function revenueReferenceRepairs(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::REVENUE_REFERENCE_REPAIRS,
            "CREATE TABLE IF NOT EXISTS `202_revenue_reference_repairs` (
                `repair_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `event_id` bigint(20) unsigned NOT NULL,
                `transaction_id` varchar(255) DEFAULT NULL,
                `external_ref` varchar(255) DEFAULT NULL,
                `verified` text NOT NULL,
                `reason` varchar(255) NOT NULL,
                `created_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`repair_id`),
                KEY `user_event` (`user_id`,`event_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Product catalog, upserted on ingest (external_product_id is the
     * merchant-side id, e.g. a Shopify variant id). The merchant chose the
     * id, so it is compared exactly (utf8mb4_bin), as external_sub_id is.
     */
    public static function products(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::PRODUCTS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::PRODUCTS . "` (
                `product_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `external_product_id` varchar(191) COLLATE utf8mb4_bin NOT NULL,
                `sku` varchar(191) DEFAULT NULL,
                `name` varchar(255) DEFAULT NULL,
                `price` decimal(14,5) DEFAULT NULL,
                `currency` char(3) NOT NULL DEFAULT 'USD',
                `created_at` int(10) unsigned NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`product_id`),
                UNIQUE KEY `uniq_user_external_product` (`user_id`,`external_product_id`),
                KEY `user_sku` (`user_id`,`sku`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Per-order product line items, attached to ledger events. product_name is
     * a snapshot at sale time — later catalog renames must not rewrite history.
     */
    public static function revenueLineItems(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::REVENUE_LINE_ITEMS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::REVENUE_LINE_ITEMS . "` (
                `line_item_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `event_id` bigint(20) unsigned NOT NULL,
                `product_id` bigint(20) unsigned DEFAULT NULL,
                `sku` varchar(191) DEFAULT NULL,
                `product_name` varchar(255) DEFAULT NULL,
                `quantity` decimal(12,3) NOT NULL DEFAULT '1.000',
                `unit_price` decimal(14,5) DEFAULT NULL,
                `amount` decimal(16,5) NOT NULL DEFAULT '0.00000',
                `created_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`line_item_id`),
                KEY `event_lookup` (`event_id`),
                KEY `user_product` (`user_id`,`product_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Subscription lifecycle. mrr is the amount normalized to a monthly figure
     * at write time. billing_interval is deliberately not named `interval`
     * (MySQL reserved word). external_sub_id is the billing system's id
     * (Stripe's sub_… ids are case-sensitive), so it is compared exactly
     * (utf8mb4_bin): under the table collation two subscriptions whose ids
     * differ only in case were upserted into one row.
     */
    public static function subscriptions(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::SUBSCRIPTIONS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::SUBSCRIPTIONS . "` (
                `subscription_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `customer_id` bigint(20) unsigned NOT NULL,
                `external_sub_id` varchar(191) COLLATE utf8mb4_bin NOT NULL,
                `plan_name` varchar(255) DEFAULT NULL,
                `amount` decimal(14,5) NOT NULL DEFAULT '0.00000',
                `currency` char(3) NOT NULL DEFAULT 'USD',
                `billing_interval` enum('day','week','month','year') NOT NULL DEFAULT 'month',
                `billing_interval_count` int(10) unsigned NOT NULL DEFAULT '1',
                `status` enum('trialing','active','past_due','paused','canceled') NOT NULL DEFAULT 'active',
                `mrr` decimal(14,5) NOT NULL DEFAULT '0.00000',
                `started_at` int(10) unsigned NOT NULL,
                `current_period_start` int(10) unsigned NOT NULL,
                `current_period_end` int(10) unsigned NOT NULL,
                `grace_days` int(10) unsigned NOT NULL DEFAULT '3',
                `canceled_at` int(10) unsigned DEFAULT NULL,
                `status_before_cancel` enum('trialing','active','past_due','paused') DEFAULT NULL,
                `created_at` int(10) unsigned NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`subscription_id`),
                UNIQUE KEY `uniq_user_external_sub` (`user_id`,`external_sub_id`),
                KEY `user_status` (`user_id`,`status`),
                KEY `customer_lookup` (`customer_id`),
                KEY `period_end_sweep` (`status`,`current_period_end`),
                KEY `user_currency` (`user_id`,`currency`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Connected 3rd-party providers (ESP, membership, billing). config holds
     * the field/hash mapping JSON (e.g. which alias_type the provider sends).
     */
    public static function ltvIntegrations(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LTV_INTEGRATIONS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LTV_INTEGRATIONS . "` (
                `integration_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `provider` varchar(50) NOT NULL,
                `name` varchar(255) NOT NULL,
                `config` json DEFAULT NULL,
                `api_key_id` varchar(250) DEFAULT NULL,
                `status` varchar(20) NOT NULL DEFAULT 'active',
                `created_at` int(10) unsigned NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`integration_id`),
                KEY `user_provider` (`user_id`,`provider`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Outbound webhook endpoints. Payloads are signed HMAC-SHA256 with
     * webhook_secret (Prosper202\Webhooks\StandardWebhook, and the older
     * X-P202-Signature); URLs are validated against SSRF (https only, no
     * private/loopback/link-local hosts) at registration and dispatch.
     * previous_secret is the one a rotation replaced, which also signs every
     * delivery until previous_secret_expires_at (1.9.81).
     */
    public static function ltvWebhooks(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LTV_WEBHOOKS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LTV_WEBHOOKS . "` (
                `webhook_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `webhook_url` varchar(500) NOT NULL,
                `webhook_secret` varchar(255) NOT NULL,
                `previous_secret` varchar(255) DEFAULT NULL,
                `previous_secret_expires_at` int(10) unsigned DEFAULT NULL,
                `webhook_headers` text DEFAULT NULL,
                `subscribed_events` varchar(500) NOT NULL DEFAULT '',
                `status` enum('active','disabled','dead') NOT NULL DEFAULT 'active',
                `extension_id` int(10) unsigned DEFAULT NULL,
                `created_at` int(10) unsigned NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`webhook_id`),
                KEY `user_status` (`user_id`,`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Outbound webhook delivery queue, dispatched by the minutely cron
     * (Prosper202\Ltv\WebhookDispatcher; never inline in ingest). Retries
     * with exponential backoff; after the
     * final attempt the delivery is marked failed and the webhook may be
     * marked dead. Response bodies are stored truncated.
     */
    public static function ltvWebhookDeliveries(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LTV_WEBHOOK_DELIVERIES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LTV_WEBHOOK_DELIVERIES . "` (
                `delivery_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `webhook_id` bigint(20) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `event_name` varchar(100) NOT NULL,
                `payload` mediumtext NOT NULL,
                `status` enum('pending','delivered','failed') NOT NULL DEFAULT 'pending',
                `attempts` int(10) unsigned NOT NULL DEFAULT '0',
                `next_attempt_at` int(10) unsigned NOT NULL DEFAULT '0',
                `last_status_code` int(11) DEFAULT NULL,
                `last_response_body` varchar(1000) DEFAULT NULL,
                `created_at` int(10) unsigned NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`delivery_id`),
                KEY `dispatch_queue` (`status`,`next_attempt_at`),
                KEY `webhook_lookup` (`webhook_id`),
                KEY `user_lookup` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }
}
