<?php

declare(strict_types=1);

namespace Prosper202\Database\Tables;

use Prosper202\Database\Schema\SchemaBuilder;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\Schema\TableRegistry;

/**
 * The extensions each account installed (Prosper202\Extension). An
 * extension's own records are never here: it keeps them in its own service.
 * From 1.9.83, added by its rung; purged with the account (UserDataPurge).
 */
final class ExtensionTables
{
    /** @return array<SchemaDefinition> */
    public static function getDefinitions(): array
    {
        return [
            self::extensions(),
            self::extensionVersions(),
            self::extensionEvents(),
        ];
    }

    /**
     * One row per extension an account installed. granted_scopes is what the
     * account allowed, never more than the manifest asks; publisher_key is
     * the key its first signed version was trusted with, NULL when unsigned;
     * checked_for is the core its compatibility was last checked against.
     */
    public static function extensions(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::EXTENSIONS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::EXTENSIONS . "` (
                `installation_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `extension_key` varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `version` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `status` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `status_reason` varchar(500) DEFAULT NULL,
                `granted_scopes` text CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `publisher_key` varchar(44) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `webhook_id` bigint(20) unsigned DEFAULT NULL,
                `settings` mediumtext DEFAULT NULL,
                `requests_per_minute` int(10) unsigned NOT NULL,
                `checked_for` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                `health_status` varchar(16) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `health_message` varchar(500) DEFAULT NULL,
                `health_checked_at` int(10) unsigned DEFAULT NULL,
                `installed_by` mediumint(8) unsigned NOT NULL,
                `created_at` int(10) unsigned NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`installation_id`),
                UNIQUE KEY `user_extension` (`user_id`,`extension_key`),
                KEY `status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Extensions installed per account'"
        );
    }

    /**
     * Every version installed, its manifest as the exact text that was
     * signed, and the version it replaced, which a rollback returns to.
     */
    public static function extensionVersions(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::EXTENSION_VERSIONS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::EXTENSION_VERSIONS . "` (
                `installation_id` int(10) unsigned NOT NULL,
                `version` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `manifest` mediumtext NOT NULL,
                `signature` varchar(88) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `granted_scopes` text CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `replaced_version` varchar(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `installed_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`installation_id`,`version`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Installed extension versions, for rollback'"
        );
    }

    /**
     * What was done to an account's extensions, by whom. Kept after an
     * uninstall, so extension_key names the extension rather than the id.
     */
    public static function extensionEvents(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::EXTENSION_EVENTS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::EXTENSION_EVENTS . "` (
                `event_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `extension_key` varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `action` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `version` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `actor_user_id` mediumint(8) unsigned DEFAULT NULL,
                `detail` varchar(1000) DEFAULT NULL,
                `created_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`event_id`),
                KEY `user_extension` (`user_id`,`extension_key`,`event_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Extension lifecycle log'"
        );
    }
}
