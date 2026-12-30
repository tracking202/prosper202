<?php
declare(strict_types=1);

namespace Prosper202\Database\Tables;

use Prosper202\Database\Schema\SchemaBuilder;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\Schema\TableRegistry;

/**
 * The identity graph (plan §6.2): which clicks belong to one person.
 * Written by Prosper202\Identity\IdentityGraph; read by the attribution
 * engine's journeys.
 */
final class IdentityTables
{
    /**
     * @return array<SchemaDefinition>
     */
    public static function getDefinitions(): array
    {
        return [
            self::identityKeys(),
            self::identityVisitors(),
            self::identitySignals(),
            self::identityObservations(),
            self::identityMerges(),
            self::clicksVisitor(),
            self::privacyRequests(),
        ];
    }

    /** Per-account secrets: the signal hashing key and the customer-id linking key. */
    public static function identityKeys(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::IDENTITY_KEYS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::IDENTITY_KEYS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `hash_key` char(64) NOT NULL,
                `link_key` char(64) NOT NULL,
                `created_at` int(10) unsigned NOT NULL,
                `rotated_at` int(10) unsigned DEFAULT NULL,
                `hash_key_no` int(10) unsigned NOT NULL DEFAULT '0',
                `old_hash_key` char(64) DEFAULT NULL,
                `hash_rotated_at` int(10) unsigned DEFAULT NULL,
                PRIMARY KEY (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /** One row per visitor key; alias_of names the canonical key a merged key now belongs to. */
    public static function identityVisitors(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::IDENTITY_VISITORS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::IDENTITY_VISITORS . "` (
                `visitor_key` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `alias_of` bigint(20) unsigned DEFAULT NULL,
                `created_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`visitor_key`),
                KEY `user_alias` (`user_id`,`alias_of`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Each distinct signal an account has seen, as a keyed hash, and the
     * visitor key it names. withdrawn_at (1.9.83) marks a browser signal whose
     * visitor refused consent: it links nothing again, and names key 0 once
     * their rows are gone (Prosper202\Identity\VisitorWithdrawal).
     */
    public static function identitySignals(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::IDENTITY_SIGNALS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::IDENTITY_SIGNALS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `signal_type` varchar(8) NOT NULL,
                `signal_hash` char(64) NOT NULL,
                `visitor_key` bigint(20) unsigned NOT NULL,
                `merges` int(10) unsigned NOT NULL DEFAULT '0',
                `quarantined_at` int(10) unsigned DEFAULT NULL,
                `created_at` int(10) unsigned NOT NULL,
                `withdrawn_at` int(10) unsigned DEFAULT NULL,
                `key_no` int(10) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`user_id`,`signal_type`,`signal_hash`),
                KEY `visitor_key` (`visitor_key`),
                KEY `quarantined` (`user_id`,`quarantined_at`),
                KEY `withdrawn` (`withdrawn_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /** Which click carried which signal: the evidence a journey view explains a link with. */
    public static function identityObservations(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::IDENTITY_OBSERVATIONS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::IDENTITY_OBSERVATIONS . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `signal_type` varchar(8) NOT NULL,
                `signal_hash` char(64) NOT NULL,
                `observed_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`click_id`,`signal_type`,`signal_hash`),
                KEY `signal` (`signal_type`,`signal_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Append-only record of every merge; requeued_at is set once MTA
     * re-queued what it changed.
     *
     * The rest is the attribution worker's queue of merges
     * (AttributionWorker::requeueMerges()): `requeue_failures` counts the
     * re-queues in a row that failed, `requeue_retry_at` is when the merge
     * is next taken (0 until one has failed), `requeue_error` says why the
     * last one failed. `requeue_retired_at` is what 1.9.79 set on a merge
     * it would not try again (a person with more visitor keys than one
     * statement takes values); from 1.9.80 nothing sets it, and the worker
     * takes such a merge again and clears it.
     */
    public static function identityMerges(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::IDENTITY_MERGES,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::IDENTITY_MERGES . "` (
                `merge_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `from_key` bigint(20) unsigned NOT NULL,
                `into_key` bigint(20) unsigned NOT NULL,
                `click_id` bigint(20) unsigned NOT NULL,
                `signal_type` varchar(8) NOT NULL,
                `signal_hash` char(64) NOT NULL,
                `merged_at` int(10) unsigned NOT NULL,
                `requeued_at` int(10) unsigned DEFAULT NULL,
                `requeue_failures` smallint(5) unsigned NOT NULL DEFAULT '0',
                `requeue_retry_at` int(10) unsigned NOT NULL DEFAULT '0',
                `requeue_error` varchar(255) DEFAULT NULL,
                `requeue_retired_at` int(10) unsigned DEFAULT NULL,
                PRIMARY KEY (`merge_id`),
                KEY `pending` (`requeued_at`),
                KEY `user_into` (`user_id`,`into_key`),
                KEY `requeue_due` (`requeued_at`,`requeue_retired_at`,`requeue_retry_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * A click's visitor key, written in the click's own transaction. A click
     * attribute kept off the hot 202_clicks row; journeys read it by
     * (user_id, visitor_key, click_time).
     */
    public static function clicksVisitor(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::CLICKS_VISITOR,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::CLICKS_VISITOR . "` (
                `click_id` bigint(20) unsigned NOT NULL,
                `user_id` mediumint(8) unsigned NOT NULL,
                `visitor_key` bigint(20) unsigned NOT NULL,
                `click_time` int(10) unsigned NOT NULL,
                PRIMARY KEY (`click_id`),
                KEY `user_visitor_time` (`user_id`,`visitor_key`,`click_time`),
                KEY `user_time` (`user_id`,`click_time`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    /**
     * Each request to export or delete one person's data
     * (Prosper202\Privacy\PrivacyRequests): who asked, when, and what was
     * done. The person is named only by the account's keyed hash. pending
     * holds the row ids a deletion found until it is complete, so one that
     * stopped part way is finished by the next.
     */
    public static function privacyRequests(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::PRIVACY_REQUESTS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::PRIVACY_REQUESTS . "` (
                `request_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `action` varchar(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `source` varchar(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `state` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `actor` varchar(191) NOT NULL DEFAULT '',
                `subject_kind` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `subject_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `clicks` int(10) unsigned NOT NULL DEFAULT '0',
                `conversions` int(10) unsigned NOT NULL DEFAULT '0',
                `customers` int(10) unsigned NOT NULL DEFAULT '0',
                `requested_at` int(10) unsigned NOT NULL,
                `started_at` int(10) unsigned DEFAULT NULL,
                `finished_at` int(10) unsigned DEFAULT NULL,
                `pending` mediumtext,
                PRIMARY KEY (`request_id`),
                KEY `user_state` (`user_id`,`state`,`request_id`),
                KEY `user_subject` (`user_id`,`subject_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }
}
