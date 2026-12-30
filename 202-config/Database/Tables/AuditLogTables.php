<?php

declare(strict_types=1);

namespace Prosper202\Database\Tables;

use Prosper202\Database\Schema\SchemaBuilder;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\Schema\TableRegistry;

/** The append-only audit log (Prosper202\Audit). */
final class AuditLogTables
{
    /** @return array<string, SchemaDefinition> */
    public static function getDefinitions(): array
    {
        return [
            TableRegistry::AUDIT_LOG => self::log(),
            TableRegistry::AUDIT_CHAIN => self::chain(),
            TableRegistry::AUDIT_STATE => self::state(),
        ];
    }

    /** The lines. Inserted, never changed; removed only by AuditRetention. */
    public static function log(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::AUDIT_LOG,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::AUDIT_LOG . "` (
                `audit_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `nonce` binary(16) NOT NULL,
                `user_id` int(10) unsigned NOT NULL,
                `actor_kind` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `actor_user_id` int(10) unsigned NOT NULL,
                `actor_ref` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `surface` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `operation` varchar(191) COLLATE utf8mb4_bin NOT NULL,
                `entity` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `entity_id` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `action` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `fields` text NOT NULL,
                `details` text NOT NULL,
                `row_count` int(10) unsigned NOT NULL,
                `created_at` int(10) unsigned NOT NULL,
                `commitment` binary(32) NOT NULL,
                PRIMARY KEY (`audit_id`),
                KEY `created_at` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Audit log: its lines'"
        );
    }

    /** The hash chain over the lines, kept when a line is removed. */
    public static function chain(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::AUDIT_CHAIN,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::AUDIT_CHAIN . "` (
                `seq` bigint(20) unsigned NOT NULL,
                `audit_id` bigint(20) unsigned NOT NULL,
                `user_id` int(10) unsigned NOT NULL,
                `sealed_at` int(10) unsigned NOT NULL,
                `commitment` binary(32) NOT NULL,
                `entry_hash` binary(32) NOT NULL,
                PRIMARY KEY (`seq`),
                UNIQUE KEY `audit_id` (`audit_id`),
                KEY `account_seq` (`user_id`,`seq`),
                KEY `sealed_at` (`sealed_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Audit log: the hash chain'"
        );
    }

    /** One row: where the chain ends, and how long lines are kept. */
    public static function state(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::AUDIT_STATE,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::AUDIT_STATE . "` (
                `state_id` tinyint(3) unsigned NOT NULL,
                `seq` bigint(20) unsigned NOT NULL DEFAULT 0,
                `head` binary(32) NOT NULL,
                `sealed_through` bigint(20) unsigned NOT NULL DEFAULT 0,
                `swept_at` int(10) unsigned NOT NULL DEFAULT 0,
                `retention_days` int(10) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`state_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Audit log: the end of the chain and the retention setting'"
        );
    }
}
