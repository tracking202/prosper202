<?php

declare(strict_types=1);

namespace Prosper202\Database\Tables;

use Prosper202\Database\Schema\SchemaBuilder;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\Schema\TableRegistry;

/**
 * What an install with an edge in front of it keeps: the edge's keys, a
 * receipt for each click the edge sent, the running totals of them, the
 * clicks refused, which rows of the inbound log the edge passed on, and
 * which configuration it should be redirecting from. All stay empty on an
 * install with no edge.
 */
final class EdgeTables
{
    /** @return list<SchemaDefinition> */
    public static function getDefinitions(): array
    {
        return [self::edgeKeys(), self::edgeClicks(), self::edgeState(), self::edgeRefusals(), self::edgeDeliveries(),
            self::edgeConfig(), self::edgeConfigChanges()];
    }

    /**
     * Prosper202\Edge\EdgeKeys. expires_at is 0 for the active key and the
     * end of its grace for one that was replaced; revoked_at 0 until revoked.
     */
    public static function edgeKeys(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::EDGE_KEYS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::EDGE_KEYS . "` (
                `edge_key_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `key_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `key_prefix` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `created_by` mediumint(8) unsigned NOT NULL,
                `created_at` int(10) unsigned NOT NULL,
                `last_used_at` int(10) unsigned NOT NULL DEFAULT '0',
                `expires_at` int(10) unsigned NOT NULL DEFAULT '0',
                `revoked_at` int(10) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`edge_key_id`),
                UNIQUE KEY `key_hash` (`key_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Prosper202\Edge\EdgeLedger: one row a visit the edge sent. kind is 0
     * for a click and 1 for a re-click; fingerprint is the SHA-256 of what
     * was sent; finished is 0 until what follows the click's own rows (its
     * report rows, its visitor's link) is written. The time's index counts them
     * by the hour (EdgeLedger::heldByHour()). Deleted with the click by a
     * deletion by date; kept when the click is deleted by name (keepReceipts()).
     */
    public static function edgeClicks(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::EDGE_CLICKS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::EDGE_CLICKS . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `kind` tinyint(3) unsigned NOT NULL,
                `fingerprint` binary(32) NOT NULL,
                `click_time` int(10) unsigned NOT NULL,
                `stored_at` int(10) unsigned NOT NULL,
                `finished` tinyint(1) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`click_id`,`kind`,`fingerprint`),
                KEY `click_time` (`click_time`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * One row, state_id 1: every click the edge sent that was ever stored,
     * the highest ids of its two ranges, and the time clicks from before
     * have been deleted up to (ClickRetention), 0 for never.
     */
    public static function edgeState(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::EDGE_STATE,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::EDGE_STATE . "` (
                `state_id` tinyint(3) unsigned NOT NULL,
                `clicks_stored` bigint(20) unsigned NOT NULL DEFAULT '0',
                `highest_click_id` bigint(20) unsigned NOT NULL DEFAULT '0',
                `highest_fallback_click_id` bigint(20) unsigned NOT NULL DEFAULT '0',
                `clicks_deleted_before` int(10) unsigned NOT NULL DEFAULT '0',
                `updated_at` int(10) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`state_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Clicks the install refused, the latest EdgeLedger::REFUSALS_KEPT;
     * click_id is 0 for one that carried no id. It keeps no address and no URL.
     */
    public static function edgeRefusals(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::EDGE_REFUSALS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::EDGE_REFUSALS . "` (
                `refusal_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `click_id` bigint(20) unsigned NOT NULL,
                `reason` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `message` varchar(255) NOT NULL,
                `click_time` int(10) unsigned NOT NULL DEFAULT '0',
                `first_at` int(10) unsigned NOT NULL,
                `last_at` int(10) unsigned NOT NULL,
                `times` int(10) unsigned NOT NULL DEFAULT '1',
                PRIMARY KEY (`refusal_id`),
                UNIQUE KEY `click_reason` (`click_id`,`reason`),
                KEY `last_at` (`last_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * The rows of 202_inbound_log an edge had answered for the network before
     * it passed them on (Prosper202\Edge\EdgeDelivery): one note a delivery,
     * of its latest answer; settled once it is recorded. Pruned with the log.
     */
    public static function edgeDeliveries(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::EDGE_DELIVERIES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::EDGE_DELIVERIES . "` (
                `delivery_id` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `inbound_id` bigint(20) unsigned NOT NULL,
                `accepted_at` int(10) unsigned NOT NULL,
                `settled` tinyint(1) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`delivery_id`),
                KEY `inbound` (`inbound_id`),
                KEY `open` (`settled`,`inbound_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /** The configuration published to the edge (Prosper202\Edge\EdgeConfig): one row, made at the first request for it. */
    public static function edgeConfig(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::EDGE_CONFIG,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::EDGE_CONFIG . "` (
                `config_id` tinyint(3) unsigned NOT NULL,
                `version` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                `published_at` int(10) unsigned NOT NULL DEFAULT '0',
                `checked_at` int(10) unsigned NOT NULL DEFAULT '0',
                `digest` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                PRIMARY KEY (`config_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /** One row a write of what the edge redirects from (ConfigChanges), until a version is published for it. */
    public static function edgeConfigChanges(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::EDGE_CONFIG_CHANGES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::EDGE_CONFIG_CHANGES . "` (
                `change_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `changed_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`change_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }
}
