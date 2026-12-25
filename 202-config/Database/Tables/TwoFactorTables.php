<?php

declare(strict_types=1);

namespace Prosper202\Database\Tables;

use Prosper202\Database\Schema\SchemaBuilder;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\Schema\TableRegistry;

/**
 * Two-factor sign-in (Prosper202\User\TwoFactor). The authenticator secret
 * is not here: it is sealed in 202_integration_secrets. From 1.9.84, added
 * by its rung; a user's rows are purged with the user (UserDataPurge).
 */
final class TwoFactorTables
{
    /** @return array<SchemaDefinition> */
    public static function getDefinitions(): array
    {
        return [
            self::userTwoFactor(),
            self::recoveryCodes(),
            self::policy(),
        ];
    }

    /**
     * A row is a user whose sign-in asks for a code. last_step is the last
     * 30-second step a code was accepted for, so no code is accepted twice.
     */
    public static function userTwoFactor(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::USER_TWO_FACTOR,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::USER_TWO_FACTOR . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `enabled_at` int(10) unsigned NOT NULL,
                `last_step` bigint(20) unsigned NOT NULL,
                `failed_codes` int(10) unsigned NOT NULL DEFAULT '0',
                `locked_until` int(10) unsigned DEFAULT NULL,
                PRIMARY KEY (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='The users who sign in with a code as well as a password'"
        );
    }

    /** code_hash is a SHA-256 of the user and the code (RecoveryCodes::hash()); used_at NULL is one still good. */
    public static function recoveryCodes(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::USER_RECOVERY_CODES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::USER_RECOVERY_CODES . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `code_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `created_at` int(10) unsigned NOT NULL,
                `used_at` int(10) unsigned DEFAULT NULL,
                PRIMARY KEY (`user_id`,`code_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='The single-use codes that sign a user in without their phone, hashed'"
        );
    }

    /** One row, policy_id 1: whether every user of the install signs in with a code. None is no. */
    public static function policy(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::TWO_FACTOR_POLICY,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::TWO_FACTOR_POLICY . "` (
                `policy_id` tinyint(3) unsigned NOT NULL,
                `required` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `updated_at` int(10) unsigned NOT NULL,
                `updated_by` int(10) unsigned DEFAULT NULL,
                PRIMARY KEY (`policy_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Whether every user must sign in with two-factor'"
        );
    }
}
