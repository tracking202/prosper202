<?php

declare(strict_types=1);

namespace Prosper202\Database;

use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Database\Tables\AdNetworkTables;
use Prosper202\Database\Tables\AppTables;
use Prosper202\Database\Tables\AttributionTables;
use Prosper202\Database\Tables\AuditLogTables;
use Prosper202\Database\Tables\BenchmarkTables;
use Prosper202\Database\Tables\CampaignTables;
use Prosper202\Database\Tables\ClickTables;
use Prosper202\Database\Tables\ConversionTables;
use Prosper202\Database\Tables\CoreTables;
use Prosper202\Database\Tables\ExtensionTables;
use Prosper202\Database\Tables\EdgeTables;
use Prosper202\Database\Tables\GoalTables;
use Prosper202\Database\Tables\IdentityTables;
use Prosper202\Database\Tables\LtvTables;
use Prosper202\Database\Tables\MiscTables;
use Prosper202\Database\Tables\ReferralTables;
use Prosper202\Database\Tables\RotatorTables;
use Prosper202\Database\Tables\SecretTables;
use Prosper202\Database\Tables\SyncTables;
use Prosper202\Database\Tables\TrackingTables;
use Prosper202\Database\Tables\UserTables;

/**
 * Takes a database an early build of this version stamped through the
 * version's upgrade step again. The ladder compares versions, so without this
 * such a database never gets what the step gained after it was stamped.
 *
 * Work first numbered 1.9.81 to 1.9.84 is part of 1.9.80, and none of the
 * four was released, so a database stamped with one of them is an early build
 * of this version and not a newer one: it takes the step again and is stamped
 * 1.9.80. Those builds recorded themselves as schema-<version>. PREFIX is
 * another, so a released 1.9.81 to come is told from them by its record; its
 * own STAMPED must list these numbers too.
 *
 * 202_schema_repairs holds, under trigger(), the revision() of the last build
 * whose step finished here; the installer and a finished upgrade write it.
 * Another revision, or none, is a repair to run: upgrade_needed() says so and
 * UPGRADE::ladder() starts at REPLAY_FROM, under the upgrade lock.
 *
 * A later change registers itself:
 *  - a table: its definition is part of the revision. List it in the step, as
 *    for any upgrade.
 *  - a data step: name its function in DATA_STEPS, and raise the number when
 *    what it does changes. The step has to be safe to run twice.
 * PrereleaseRepairTest holds the upgrade step to both.
 */
final class PrereleaseRepair
{
    /** The stored version whose step is the first one taken again. */
    public const string REPLAY_FROM = '1.9.79';

    /** The versions an unreleased build can have stamped; the first is the code's. */
    public const array STAMPED = ['1.9.80', '1.9.81', '1.9.82', '1.9.83', '1.9.84'];

    /** What the step does besides making tables, and which form of it. */
    public const array DATA_STEPS = [
        '_upgrade_1956_baseline' => 1,
        '_upgrade_purlink_carryover' => 1,
        '_upgrade_campaign_currency_notice' => 1,
        '_upgrade_currency_history_start' => 1,
        '_upgrade_postback_auth_table' => 1,
        '_upgrade_seed_bot202_facebook_pixel_lookups' => 1,
        '_upgrade_complete_landing_page_urls' => 1,
        '_upgrade_openai_pixel_type' => 1,
        '_upgrade_shopify_secret_into_store' => 1,
        '_upgrade_publisher_grants' => 1,
        '_upgrade_retire_hide_login' => 1,
        '_upgrade_schedule_postback_token' => 1,
        '_upgrade_trim_rotator_criteria' => 1,
        '_upgrade_drop_revcontent_credentials' => 1,
        '_upgrade_consent_banner' => 1,
        '_upgrade_privacy_switches' => 1,
        'OutboxSchema::repair' => 1,
        'SettlementSchema::repair' => 1,
        'NotificationSchema::repair' => 1,
        'IngestionTime::repair' => 1,
        'RollupCurrencySchema::repair' => 1,
        'ProviderReceiptSchema::repair' => 1,
        'SavedPostbackSchema::repair' => 1,
        'OpenAiDeliverySchema::repair' => 1,
    ];

    private const string PREFIX = 'upgrade-';

    /** Before the name of a part of the step (_upgrade_once()), and what its record says until it has finished. */
    private const string PART = 'part-';
    private const string BEGUN = 'begun';

    private static ?string $revision = null;

    private function __construct()
    {
    }

    /** The name this version's repair is recorded under. */
    public static function trigger(): string
    {
        return self::PREFIX . self::version();
    }

    private static function version(): string
    {
        return self::STAMPED[0];
    }

    /** What this build's step brings a database to. */
    public static function revision(): string
    {
        if (self::$revision === null) {
            $parts = array_map(
                static fn (SchemaDefinition $table): string => $table->createStatement,
                self::definitions()
            );
            foreach (self::DATA_STEPS as $step => $form) {
                $parts[] = $step . '/' . $form;
            }
            self::$revision = self::fingerprint($parts);
        }

        return self::$revision;
    }

    /** @param list<string> $parts */
    public static function fingerprint(array $parts): string
    {
        $hash = hash_init('sha256');
        foreach ($parts as $part) {
            hash_update($hash, strlen($part) . ':' . $part);
        }

        return hash_final($hash);
    }

    /**
     * Whether a database stored at $storedVersion has to take the step again.
     * False for any version not in STAMPED: an older one climbs the ladder
     * anyway, and a newer one is not this code's to change. Nor is one a newer
     * release finished, whatever version it is stored at, or began on: the
     * records say so.
     *
     * @throws QueryException when the record cannot be read
     */
    public static function needed(\mysqli $db, string $storedVersion): bool
    {
        if (!in_array($storedVersion, self::STAMPED, true)) {
            return false;
        }
        $recorded = self::recorded($db);
        if ($storedVersion !== self::version() && isset($recorded[self::trigger()])) {
            // This version's step finished here, so a later release moved it on, though its own has not finished.
            return false;
        }
        foreach (array_keys($recorded) as $trigger) {
            if (str_starts_with($trigger, self::PREFIX)
                && version_compare(substr($trigger, strlen(self::PREFIX)), self::version(), '>')) {
                return false;
            }
        }

        return $storedVersion !== self::version() || ($recorded[self::trigger()] ?? null) !== self::revision();
    }

    /** Whether any build of this version finished its step here: one row, for a reader on the click path. */
    public static function finished(Connection $conn): bool
    {
        try {
            $stmt = $conn->prepareRead('SELECT 1 FROM `' . TableRegistry::SCHEMA_REPAIRS . '` WHERE `repair` = ? LIMIT 1');
            $conn->bind($stmt, 's', [self::trigger()]);

            return $conn->fetchOne($stmt) !== null;
        } catch (\RuntimeException $e) {
            if (Connection::isMysqlError($e, 1146, '')) {
                return false;
            }
            throw $e;
        }
    }

    /** needed() for a caller already answering a failure: null when it cannot tell. */
    public static function neededOrUnknown(\mysqli $db, string $storedVersion): ?bool
    {
        try {
            return self::needed($db, $storedVersion);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Record that this build's step finished here. The caller has seen it finish.
     *
     * @throws QueryException when the record cannot be written
     */
    public static function record(\mysqli $db): void
    {
        self::write(new Connection($db), self::trigger(), self::revision());
    }

    /**
     * Whether a run of a part that a finished one must not repeat was begun
     * here and has not finished (_upgrade_once()).
     *
     * @throws QueryException when the record cannot be read
     */
    public static function partBegun(\mysqli $db, string $part): bool
    {
        return (self::recorded($db)[self::PART . $part] ?? null) === self::BEGUN;
    }

    /** @throws QueryException when the record cannot be written */
    public static function beginPart(\mysqli $db, string $part): void
    {
        $conn = new Connection($db);
        $conn->executeUpdate($conn->prepareWrite(CoreTables::schemaRepairs()->createStatement));
        self::write($conn, self::PART . $part, self::BEGUN);
    }

    /** @throws QueryException when the record cannot be written */
    public static function endPart(\mysqli $db, string $part): void
    {
        self::write(new Connection($db), self::PART . $part, 'done');
    }

    private static function write(Connection $conn, string $repair, string $revision): void
    {
        $stmt = $conn->prepareWrite('INSERT INTO `' . TableRegistry::SCHEMA_REPAIRS . '`'
            . ' (`repair`, `revision`, `completed_at`) VALUES (?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE `revision` = VALUES(`revision`), `completed_at` = VALUES(`completed_at`)');
        $conn->bind($stmt, 'ssi', [$repair, $revision, time()]);
        $conn->executeUpdate($stmt);
    }

    /** @return list<SchemaDefinition> every table the installer makes */
    private static function definitions(): array
    {
        return array_values([
            ...CoreTables::getDefinitions(),
            ...SyncTables::getDefinitions(),
            ...UserTables::getDefinitions(),
            ...ClickTables::getDefinitions(),
            ...TrackingTables::getDefinitions(),
            ...CampaignTables::getDefinitions(),
            ...ConversionTables::getDefinitions(),
            ...IdentityTables::getDefinitions(),
            ...AttributionTables::getDefinitions(),
            ...LtvTables::getDefinitions(),
            ...RotatorTables::getDefinitions(),
            ...AdNetworkTables::getDefinitions(),
            ...AppTables::getDefinitions(),
            ...GoalTables::getDefinitions(),
            ...SecretTables::getDefinitions(),
            ...MiscTables::getDefinitions(),
            ...BenchmarkTables::getDefinitions(),
            ...ExtensionTables::getDefinitions(),
            ...AuditLogTables::getDefinitions(),
            ...ReferralTables::getDefinitions(),
            ...EdgeTables::getDefinitions(),
        ]);
    }

    /** @return array<string, string> trigger => revision; none when there is no table to hold one (1146) */
    private static function recorded(\mysqli $db): array
    {
        try {
            $result = $db->query('SELECT `repair`, `revision` FROM `' . TableRegistry::SCHEMA_REPAIRS . '`');
        } catch (\mysqli_sql_exception $e) {
            if ($e->getCode() === 1146) {
                return [];
            }
            throw $e;
        }
        if (!$result instanceof \mysqli_result) {
            if ($db->errno === 1146) {
                return [];
            }
            throw new QueryException('the schema repair record could not be read: ' . $db->error . ' [errno ' . $db->errno . ']');
        }
        $recorded = array_column($result->fetch_all(MYSQLI_ASSOC), 'revision', 'repair');
        $result->free();

        return $recorded;
    }
}
