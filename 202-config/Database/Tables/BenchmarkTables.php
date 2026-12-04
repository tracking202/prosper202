<?php
declare(strict_types=1);

namespace Prosper202\Database\Tables;

use Prosper202\Database\Schema\SchemaBuilder;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\Schema\TableRegistry;

/**
 * Shared benchmarks (Prosper202\Benchmarks): each account's choice to
 * contribute, per tool, and the record of everything sent. Every row is an
 * account's, and is purged with it. From 1.9.81, added by its rung; every
 * tool starts switched off, since a missing switch row reads as off.
 */
final class BenchmarkTables
{
    /** @return array<SchemaDefinition> */
    public static function getDefinitions(): array
    {
        return [
            self::benchmarkSettings(),
            self::benchmarkTools(),
            self::benchmarkSends(),
            self::benchmarkReads(),
            self::benchmarkSourceKinds(),
        ];
    }

    /**
     * The account's group (business type and region, both NULL until picked)
     * and the random id it contributes under, made the first time a tool is
     * switched on (NULL before).
     */
    public static function benchmarkSettings(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::BENCHMARK_SETTINGS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::BENCHMARK_SETTINGS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `contributor_id` char(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `business_type` varchar(32) DEFAULT NULL,
                `region` varchar(32) DEFAULT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`user_id`),
                UNIQUE KEY `contributor_id` (`contributor_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Shared benchmarks: the account''s group and contributor id'"
        );
    }

    /** One row per account and tool switched on or off at least once; no row is off. */
    public static function benchmarkTools(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::BENCHMARK_TOOLS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::BENCHMARK_TOOLS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `tool` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `enabled` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `changed_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`user_id`, `tool`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Shared benchmarks: which tools each account contributes from'"
        );
    }

    /**
     * Everything sent, newest last: a period's contribution (kind
     * contribute; revision 0 first, then one row per replacement within the
     * period, each retried in place) or a request to delete (kind delete,
     * tool '*' for every tool; period and version NULL). payload is the body
     * without its identity block, byte for byte; status is queued (not sent
     * yet, or the service could not be reached), stored, already_stored or
     * replaced (acknowledged), deleted (a delete's receipt), refused (the
     * service answered no; error says why), expired (still queued when its
     * period closed, so never sent) or withdrawn (an acknowledged
     * contribution of a closed period, deleted on request: its payload is
     * gone and the row stays as the record that the period's release may
     * have used it). A delete row carries the contributor id it deletes and
     * the install hash it is sent under, so it is retried and its receipt
     * kept after the account itself is deleted (DeletedUserBenchmarks): the
     * account's purge removes its contributions and keeps its deletes.
     */
    public static function benchmarkSends(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::BENCHMARK_SENDS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::BENCHMARK_SENDS . "` (
                `send_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `contributor_id` char(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `install_hash` varchar(255) DEFAULT NULL,
                `kind` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `tool` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `tool_version` smallint(5) unsigned DEFAULT NULL,
                `period` char(7) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
                `revision` smallint(5) unsigned NOT NULL DEFAULT '0',
                `payload` mediumtext NOT NULL,
                `status` varchar(16) NOT NULL,
                `receipt_id` varchar(64) DEFAULT NULL,
                `answer` text DEFAULT NULL,
                `error` varchar(255) DEFAULT NULL,
                `attempts` smallint(5) unsigned NOT NULL DEFAULT '0',
                `created_at` int(10) unsigned NOT NULL,
                `sent_at` int(10) unsigned DEFAULT NULL,
                `answered_at` int(10) unsigned DEFAULT NULL,
                PRIMARY KEY (`send_id`),
                UNIQUE KEY `contribution` (`user_id`, `kind`, `tool`, `tool_version`, `period`, `revision`),
                KEY `status` (`status`, `kind`),
                KEY `contributor_id` (`contributor_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Shared benchmarks: every contribution and delete sent, as sent'"
        );
    }

    /**
     * The service's answers to /read and /accepted, kept a day per account
     * and request: request_key is the SHA-256 of the request body without
     * its identity (contributor, tool, version and the whole group), so a
     * change of group asks again. A benchmark, or why there is none; a
     * transport failure is never kept. Cleared for a tool when the account's
     * contribution to it is acknowledged or deleted, since either can change
     * the answer.
     */
    public static function benchmarkReads(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::BENCHMARK_READS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::BENCHMARK_READS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `request_key` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `tool` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `answer` mediumtext NOT NULL,
                `fetched_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`user_id`, `request_key`),
                KEY `tool` (`user_id`, `tool`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Shared benchmarks: the service''s answers to reads, kept a day'"
        );
    }

    /**
     * The kind of traffic (Definitions\SourceType) the account says each of
     * its traffic sources is, which the tools' sources read to name the
     * kind of the account's largest share (the source_type group field). It
     * is picked on the sharing page, never worked out from a source's name;
     * a source with no row has no kind.
     */
    public static function benchmarkSourceKinds(): SchemaDefinition
    {
        return SchemaBuilder::fromRawSql(
            TableRegistry::BENCHMARK_SOURCE_KINDS,
            "CREATE TABLE IF NOT EXISTS `" . TableRegistry::BENCHMARK_SOURCE_KINDS . "` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `ppc_network_id` mediumint(8) unsigned NOT NULL,
                `kind` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `updated_at` int(10) unsigned NOT NULL,
                PRIMARY KEY (`user_id`, `ppc_network_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
              COMMENT='Shared benchmarks: the kind of traffic of each traffic source, as the account picked it'"
        );
    }
}
