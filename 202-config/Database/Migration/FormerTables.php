<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

use Prosper202\Database\Schema\SchemaDefinition;

/**
 * Tables as a shipped step of the ladder makes them, where the installer has
 * since stopped making them or makes more of them: what an upgrade from before
 * that step has until a later one takes it on. Copied from the step;
 * LadderTest holds the two equal.
 */
final class FormerTables
{
    private function __construct()
    {
    }

    public static function dashboardContent(): SchemaDefinition
    {
        return new SchemaDefinition('202_dashboard_content', <<<'SQL'
            CREATE TABLE IF NOT EXISTS `202_dashboard_content` (
                `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
                `content_type` enum('alerts','tweets','posts','meetups','sponsors') NOT NULL,
                `external_id` varchar(100) DEFAULT NULL,
                `title` varchar(500) DEFAULT NULL,
                `description` text,
                `link` varchar(500) DEFAULT NULL,
                `image_url` varchar(500) DEFAULT NULL,
                `published_at` timestamp NULL DEFAULT NULL,
                `data` json DEFAULT NULL,
                `last_updated` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                `is_active` tinyint(1) NOT NULL DEFAULT '1',
                PRIMARY KEY (`id`),
                KEY `content_type_active_published` (`content_type`,`is_active`,`published_at`),
                UNIQUE KEY `unique_content` (`content_type`,`external_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
            SQL);
    }

    public static function dashboardSync(): SchemaDefinition
    {
        return new SchemaDefinition('202_dashboard_sync', <<<'SQL'
            CREATE TABLE IF NOT EXISTS `202_dashboard_sync` (
                `content_type` varchar(50) NOT NULL,
                `last_sync` timestamp NULL DEFAULT NULL,
                `last_success` timestamp NULL DEFAULT NULL,
                `error_count` int(11) NOT NULL DEFAULT '0',
                `last_error` text,
                PRIMARY KEY (`content_type`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
            SQL);
    }

    public static function messagingConversations(): SchemaDefinition
    {
        return new SchemaDefinition('202_messaging_conversations', <<<'SQL'
            CREATE TABLE IF NOT EXISTS `202_messaging_conversations` (
                `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `external_id` varchar(100) NOT NULL,
                `type` enum('conversation','broadcast') NOT NULL DEFAULT 'conversation',
                `subject` varchar(255) DEFAULT NULL,
                `status` enum('open','closed') NOT NULL DEFAULT 'open',
                `last_message_at` timestamp NULL DEFAULT NULL,
                `last_message_preview` varchar(255) DEFAULT NULL,
                `local_only` tinyint(1) NOT NULL DEFAULT '0',
                `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `user_external` (`user_id`,`external_id`),
                KEY `user_recent` (`user_id`,`last_message_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
            SQL);
    }

    public static function messagingMessages(): SchemaDefinition
    {
        return new SchemaDefinition('202_messaging_messages', <<<'SQL'
            CREATE TABLE IF NOT EXISTS `202_messaging_messages` (
                `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
                `conversation_id` int(11) unsigned NOT NULL,
                `external_id` varchar(100) DEFAULT NULL,
                `client_token` varchar(64) DEFAULT NULL,
                `direction` enum('inbound','outbound') NOT NULL,
                `author` enum('team','system','user') NOT NULL DEFAULT 'team',
                `body` mediumtext NOT NULL,
                `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `read_at` timestamp NULL DEFAULT NULL,
                `receipt_sent` tinyint(1) NOT NULL DEFAULT '0',
                `delivery_status` enum('pending','sent','delivered','failed') NOT NULL DEFAULT 'delivered',
                `sync_attempts` int(11) NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`),
                UNIQUE KEY `conv_external` (`conversation_id`,`external_id`),
                KEY `conv_created` (`conversation_id`,`created_at`),
                KEY `conv_token` (`conversation_id`,`client_token`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
            SQL);
    }

    public static function messagingEvents(): SchemaDefinition
    {
        return new SchemaDefinition('202_messaging_events', <<<'SQL'
            CREATE TABLE IF NOT EXISTS `202_messaging_events` (
                `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `event_name` varchar(255) NOT NULL,
                `metadata` json DEFAULT NULL,
                `occurred_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `client_token` varchar(64) NOT NULL,
                `delivery_status` enum('pending','sent','failed') NOT NULL DEFAULT 'pending',
                `sync_attempts` int(11) NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`),
                KEY `user_pending` (`user_id`,`delivery_status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
            SQL);
    }

    public static function messagingAttributes(): SchemaDefinition
    {
        return new SchemaDefinition('202_messaging_attributes', <<<'SQL'
            CREATE TABLE IF NOT EXISTS `202_messaging_attributes` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `data` json DEFAULT NULL,
                `dirty` tinyint(1) NOT NULL DEFAULT '0',
                `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
            SQL);
    }
}
