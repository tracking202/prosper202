<?php

declare(strict_types=1);

namespace Prosper202\Database;

use mysqli;
use Prosper202\Database\Schema\SchemaDefinition;
use Prosper202\Database\Tables\CoreTables;
use Prosper202\Database\Tables\UserTables;
use Prosper202\Database\Tables\ClickTables;
use Prosper202\Database\Tables\TrackingTables;
use Prosper202\Database\Tables\CampaignTables;
use Prosper202\Database\Tables\AttributionTables;
use Prosper202\Database\Tables\ConversionTables;
use Prosper202\Database\Tables\IdentityTables;
use Prosper202\Database\Tables\LtvTables;
use Prosper202\Database\Tables\RotatorTables;
use Prosper202\Database\Tables\AdNetworkTables;
use Prosper202\Database\Tables\BenchmarkTables;
use Prosper202\Database\Tables\ExtensionTables;
use Prosper202\Database\Tables\MiscTables;
use Prosper202\Database\Tables\AppTables;
use Prosper202\Database\Tables\AuditLogTables;
use Prosper202\Database\Tables\EdgeTables;
use Prosper202\Database\Tables\GoalTables;
use Prosper202\Database\Tables\ReferralTables;
use Prosper202\Database\Tables\SecretTables;
use Prosper202\Database\Tables\SyncTables;
use Prosper202\Database\Tables\TwoFactorTables;
use Prosper202\Database\Exceptions\SchemaInstallException;

/**
 * Orchestrates the creation of all database tables.
 */
final class SchemaInstaller
{
    private mysqli $connection;
    /** @var array<string> */
    private array $createdTables = [];
    /** @var array<string> */
    private array $errors = [];

    public function __construct(mysqli $connection)
    {
        $this->connection = $connection;
    }

    /**
     * Install all database tables.
     *
     * @return InstallResult
     */
    public function install(): InstallResult
    {
        $startTime = microtime(true);

        $this->disableStrictMode();
        $empty = false;

        try {
            $empty = $this->holdsNoTables();
            $this->createCoreTables();
            $this->createSyncTables();
            $this->createAuditLogTables();
            $this->createUserTables();
            $this->createClickTables();
            $this->createTrackingTables();
            $this->createCampaignTables();
            $this->createConversionTables();
            $this->createIdentityTables();
            $this->createAttributionTables();
            $this->createLtvTables();
            $this->createRotatorTables();
            $this->createAdNetworkTables();
            $this->createAppTables();
            $this->createGoalTables();
            $this->createSecretTables();
            $this->createMiscTables();
            $this->createBenchmarkTables();
            $this->createExtensionTables();
            $this->createReferralTables();
            $this->createTwoFactorTables();
            $this->createEdgeTables();
            $this->setCollations();
        } catch (SchemaInstallException $e) {
            $this->errors[] = $e->getMessage();
        }

        // CREATE TABLE IF NOT EXISTS leaves a table already there as it is, so
        // only a database that had none is known to hold this build's schema.
        if ($empty && $this->errors === []) {
            try {
                PrereleaseRepair::record($this->connection);
            } catch (\RuntimeException $e) {
                // Unrecorded, the first page asks for the upgrade, which records it.
                error_log('SchemaInstaller: ' . $e->getMessage());
            }
        }

        $executionTime = microtime(true) - $startTime;

        if (count($this->errors) > 0) {
            return InstallResult::failure($this->errors, $this->createdTables, $executionTime);
        }

        return InstallResult::success($this->createdTables, $executionTime);
    }

    /**
     * Whether no 202_ table is here yet.
     *
     * @throws SchemaInstallException when the server cannot say
     */
    private function holdsNoTables(): bool
    {
        $tables = _mysqli_query($this->connection, "SHOW TABLES LIKE '202\\_%'");
        if (!$tables instanceof \mysqli_result) {
            throw new SchemaInstallException('Could not read which tables the database has: ' . $this->connection->error);
        }

        return $tables->num_rows === 0;
    }

    /**
     * Create core system tables.
     */
    public function createCoreTables(): void
    {
        $this->createTablesFromDefinitions(CoreTables::getDefinitions());
    }

    /**
     * Create user and role tables.
     */
    public function createUserTables(): void
    {
        $this->createTablesFromDefinitions(UserTables::getDefinitions());
    }

    /**
     * Create server-side sync orchestration tables.
     */
    public function createSyncTables(): void
    {
        $this->createTablesFromDefinitions(SyncTables::getDefinitions());
    }

    /**
     * Create click tracking tables.
     */
    public function createClickTables(): void
    {
        $this->createTablesFromDefinitions(ClickTables::getDefinitions());
    }

    /**
     * Create tracking and UTM tables.
     */
    public function createTrackingTables(): void
    {
        $this->createTablesFromDefinitions(TrackingTables::getDefinitions());
    }

    /**
     * Create campaign and category tables.
     */
    public function createCampaignTables(): void
    {
        $this->createTablesFromDefinitions(CampaignTables::getDefinitions());
    }

    /**
     * Create the conversion ledger, its MTA outbox and upload batches.
     */
    public function createConversionTables(): void
    {
        $this->createTablesFromDefinitions(ConversionTables::getDefinitions());
    }

    /**
     * Create the identity graph's tables.
     */
    public function createIdentityTables(): void
    {
        $this->createTablesFromDefinitions(IdentityTables::getDefinitions());
    }

    /**
     * Create attribution tables.
     */
    public function createAttributionTables(): void
    {
        $this->createTablesFromDefinitions(AttributionTables::getDefinitions());
    }

    /**
     * Create the tables of an edge in front of the install.
     */
    public function createEdgeTables(): void
    {
        $this->createTablesFromDefinitions(EdgeTables::getDefinitions());
    }

    /**
     * Create LTV tables (customer identity, revenue ledger, subscriptions).
     */
    public function createLtvTables(): void
    {
        $this->createTablesFromDefinitions(LtvTables::getDefinitions());
    }

    /**
     * Create rotator tables.
     */
    public function createRotatorTables(): void
    {
        $this->createTablesFromDefinitions(RotatorTables::getDefinitions());
    }

    /**
     * Create ad network tables.
     */
    public function createAdNetworkTables(): void
    {
        $this->createTablesFromDefinitions(AdNetworkTables::getDefinitions());
    }

    /**
     * Create the app tables (AppTables): registrations, their SKAN
     * encodings, and the Apple postbacks.
     */
    public function createAppTables(): void
    {
        $this->createTablesFromDefinitions(AppTables::getDefinitions());
    }

    /**
     * Create the goals engine's tables.
     */
    public function createGoalTables(): void
    {
        $this->createTablesFromDefinitions(GoalTables::getDefinitions());
    }

    /**
     * Create the installation-wide secrets table (the Android install-token
     * key lives there; INSTALL::install_databases() mints it).
     */
    public function createSecretTables(): void
    {
        $this->createTablesFromDefinitions(SecretTables::getDefinitions());
    }

    /**
     * Create miscellaneous tables.
     */
    public function createMiscTables(): void
    {
        $this->createTablesFromDefinitions(MiscTables::getDefinitions());
    }

    /** Create the shared benchmarks' tables (BenchmarkTables). */
    public function createBenchmarkTables(): void
    {
        $this->createTablesFromDefinitions(BenchmarkTables::getDefinitions());
    }

    /** Create the installed extensions' tables (ExtensionTables). */
    public function createExtensionTables(): void
    {
        $this->createTablesFromDefinitions(ExtensionTables::getDefinitions());
    }

    /** Create the append-only audit log's tables (AuditLogTables). */
    public function createAuditLogTables(): void
    {
        $this->createTablesFromDefinitions(AuditLogTables::getDefinitions());
    }

    /** Create the two-factor sign-in's tables (TwoFactorTables). */
    public function createTwoFactorTables(): void
    {
        $this->createTablesFromDefinitions(TwoFactorTables::getDefinitions());
    }

    /** Create the referral keys' and event ledger's tables (ReferralTables). */
    public function createReferralTables(): void
    {
        $this->createTablesFromDefinitions(ReferralTables::getDefinitions());
    }

    /**
     * Create tables from an array of schema definitions.
     *
     * @param array<SchemaDefinition> $definitions
     */
    private function createTablesFromDefinitions(array $definitions): void
    {
        foreach ($definitions as $definition) {
            // executeStatement() records any failure into $this->errors; the
            // explicit check makes the failed result propagate instead of being
            // silently discarded. Continue so every failure is reported.
            if (!$this->executeStatement($definition->createStatement, $definition->tableName)) {
                continue;
            }
        }
    }

    /**
     * Execute a SQL statement and track the result.
     *
     * Records any failure into $this->errors so it is surfaced by install()
     * rather than silently discarded.
     */
    private function executeStatement(string $sql, ?string $tableName = null): bool
    {
        try {
            $result = _mysqli_query($this->connection, $sql);
        } catch (\mysqli_sql_exception $e) {
            $this->errors[] = 'Failed to create table ' . ($tableName ?? '?') . ': ' . $e->getMessage();
            return false;
        }

        if ($result === false) {
            $this->errors[] = 'Failed to create table ' . ($tableName ?? '?') . ': ' . $this->connection->error;
            return false;
        }

        if ($tableName !== null) {
            $this->createdTables[] = $tableName;
        }

        return true;
    }

    /**
     * Disable MySQL strict mode for compatibility.
     */
    private function disableStrictMode(): void
    {
        $sql = "SET session sql_mode= ''";
        // Logged and carried on, as PartitionInstaller does: a table the
        // server's own mode refuses fails the install where it is created.
        if (_mysqli_query($this->connection, $sql) === false) {
            error_log('SchemaInstaller: clearing sql_mode failed (logged by _mysqli_query()); the install goes on');
        }
    }

    /**
     * Set proper collations on specific tables.
     */
    private function setCollations(): void
    {
        // Set collation for IPv6 table
        $sql = "ALTER TABLE `202_ips_v6` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci";
        // Logged and carried on: the table's CREATE declares the same, and it
        // has no character column for a default to apply to.
        if (_mysqli_query($this->connection, $sql) === false) {
            error_log(
                'SchemaInstaller: setting the collation of 202_ips_v6 failed (logged by _mysqli_query()); '
                . 'the install goes on'
            );
        }
    }

    /**
     * Get the list of created tables.
     *
     * @return array<string>
     */
    public function getCreatedTables(): array
    {
        return $this->createdTables;
    }

    /**
     * Get any errors that occurred.
     *
     * @return array<string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
