<?php

declare(strict_types=1);

namespace Prosper202\Database\Tables;

use Prosper202\Database\Schema\SchemaBuilder;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\Schema\TableRegistry;

/**
 * Referral keys and the signed event ledger (Prosper202\Referral;
 * the referral spec, v1). From 1.9.83.
 */
final class ReferralTables
{
    /** @return array<SchemaDefinition> */
    public static function getDefinitions(): array
    {
        return [
            self::referralKeys(),
            self::ledgerState(),
            self::ledgerRecords(),
            self::ledgerEntries(),
            self::ledgerCheckpoints(),
        ];
    }

    /** The install's public keys, oldest first; the secret half of the newest is in 202_integration_secrets. */
    public static function referralKeys(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::REFERRAL_KEYS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::REFERRAL_KEYS . "` (
                `key_no` smallint(5) unsigned NOT NULL,
                `key_id` char(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `public_key` binary(32) NOT NULL,
                `valid_from` int(10) unsigned NOT NULL,
                `valid_until` int(10) unsigned DEFAULT NULL,
                `revoked` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `handover` text CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                PRIMARY KEY (`key_no`),
                UNIQUE KEY `key_id` (`key_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Referral signing: the public keys this install has used'"
        );
    }

    /** One row: the chain's end, locked by whoever adds to it, and how far the clicks and conversions were read. */
    public static function ledgerState(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LEDGER_STATE,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LEDGER_STATE . "` (
                `state_id` tinyint(3) unsigned NOT NULL,
                `enabled` tinyint(1) unsigned NOT NULL DEFAULT '1',
                `seq` bigint(20) unsigned NOT NULL DEFAULT '0',
                `head` binary(32) NOT NULL,
                `started_at` int(10) unsigned NOT NULL,
                `clicks_through` int(10) unsigned NOT NULL,
                `swept_at` int(10) unsigned NOT NULL,
                `conversions_through` int(11) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`state_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Event ledger: its head and its readers'' places'"
        );
    }

    /**
     * What each commitment was made to: conv_id 0 is the click itself.
     * Deleted with the click or the account; the entry stays.
     */
    public static function ledgerRecords(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LEDGER_RECORDS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LEDGER_RECORDS . "` (
                `record_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `click_id` bigint(20) unsigned NOT NULL,
                `conv_id` int(11) unsigned NOT NULL DEFAULT '0',
                `nonce` binary(16) NOT NULL,
                `record` varchar(1000) NOT NULL,
                `commitment` binary(32) NOT NULL,
                `recorded_at` int(10) unsigned NOT NULL,
                `sealed_seq` bigint(20) unsigned DEFAULT NULL,
                PRIMARY KEY (`record_id`),
                UNIQUE KEY `click_conversion` (`click_id`,`conv_id`),
                KEY `unsealed` (`sealed_seq`,`record_id`),
                KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Event ledger: the records behind the commitments'"
        );
    }

    /** The chain. Commitments only, so nothing here is ever deleted. */
    public static function ledgerEntries(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LEDGER_ENTRIES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LEDGER_ENTRIES . "` (
                `seq` bigint(20) unsigned NOT NULL,
                `kind` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `sealed_at` int(10) unsigned NOT NULL,
                `commitment` binary(32) NOT NULL,
                `entry_hash` binary(32) NOT NULL,
                PRIMARY KEY (`seq`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Event ledger: the hash chain'"
        );
    }

    /** The chain's head as signed at each point, and what a witness answered for it. */
    public static function ledgerCheckpoints(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::LEDGER_CHECKPOINTS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::LEDGER_CHECKPOINTS . "` (
                `seq` bigint(20) unsigned NOT NULL,
                `head` binary(32) NOT NULL,
                `envelope` text CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `signed_at` int(10) unsigned NOT NULL,
                `witnessed_at` int(10) unsigned DEFAULT NULL,
                `witness_receipt` text CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
                PRIMARY KEY (`seq`),
                KEY `unwitnessed` (`witnessed_at`,`seq`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Event ledger: signed heads'"
        );
    }
}
