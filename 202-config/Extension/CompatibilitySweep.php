<?php

declare(strict_types=1);

namespace Prosper202\Extension;

use Prosper202\Database\Connection;

/**
 * Checks the extensions in use against this core once per core version. One
 * that no longer works is quarantined: its key is refused, no event is queued
 * for it and its pages are not shown, while its settings and credentials stay
 * for the version that works. The core's own upgrade never waits for it.
 */
final class CompatibilitySweep
{
    private const int BATCH = 100;

    private readonly ExtensionStore $store;

    /** @param array<string, bool> $features */
    public function __construct(private readonly Connection $conn, private readonly array $features)
    {
        $this->store = new ExtensionStore($conn);
    }

    public static function forInstall(Connection $conn): self
    {
        return new self($conn, (new \Api\V3\Controllers\CapabilitiesController($conn->writeConnection()))->featureSwitches());
    }

    /**
     * Every extension not yet checked against this core. One that cannot be
     * checked is logged and counted, and the others go on.
     *
     * @return array{quarantined: int, restored: int, unchanged: int, failed: int}
     */
    public function run(int $now): array
    {
        $report = ['quarantined' => 0, 'restored' => 0, 'unchanged' => 0, 'failed' => 0];
        $after = 0;
        do {
            $batch = $this->store->uncheckedFor(ExtensionLifecycle::coreIdentity(), $after, self::BATCH);
            foreach ($batch as $row) {
                $after = (int) $row['installation_id'];
                try {
                    $report[$this->check((int) $row['user_id'], $after, $now)]++;
                } catch (\Throwable $e) {
                    $report['failed']++;
                    error_log('p202: extension ' . $row['extension_key'] . ' of user ' . (int) $row['user_id']
                        . ' could not be checked against this version: ' . $e->getMessage());
                }
            }
        } while (count($batch) === self::BATCH);

        return $report;
    }

    /** @return 'quarantined'|'restored'|'unchanged' */
    public function check(int $userId, int $installationId, int $now): string
    {
        return $this->conn->transaction(function () use ($userId, $installationId, $now): string {
            $stmt = $this->conn->prepareWrite(
                'SELECT * FROM 202_extensions WHERE installation_id = ? AND user_id = ? FOR UPDATE'
            );
            $this->conn->bind($stmt, 'ii', [$installationId, $userId]);
            $row = $this->conn->fetchOne($stmt);
            if ($row === null || !in_array($row['status'], [ExtensionStore::ACTIVE, ExtensionStore::QUARANTINED], true)) {
                return 'unchanged';
            }
            $problems = $this->problems($userId, $installationId, (string) $row['version']);
            $this->store->setChecked($userId, $installationId, ExtensionLifecycle::coreIdentity());
            $quarantined = $row['status'] === ExtensionStore::QUARANTINED;
            if ($problems !== [] && !$quarantined) {
                $reason = implode('; ', $problems);
                $this->store->setWebhookStatus($userId, $installationId, 'disabled', $now);
                $this->store->setStatus($userId, $installationId, ExtensionStore::QUARANTINED, $reason, $now);
                $this->store->logEvent($userId, (string) $row['extension_key'], 'quarantined', (string) $row['version'], null, $reason, $now);

                return 'quarantined';
            }
            if ($problems === [] && $quarantined) {
                $this->store->setWebhookStatus($userId, $installationId, 'active', $now);
                $this->store->setStatus($userId, $installationId, ExtensionStore::ACTIVE, null, $now);
                $this->store->logEvent($userId, (string) $row['extension_key'], 'quarantine_ended', (string) $row['version'], null, null, $now);

                return 'restored';
            }

            return 'unchanged';
        });
    }

    /** @return list<string> */
    private function problems(int $userId, int $installationId, string $version): array
    {
        $stored = $this->store->version($userId, $installationId, $version);
        if ($stored === null) {
            return ['its manifest is missing'];
        }
        try {
            $manifest = Manifest::parse((string) $stored['manifest']);
        } catch (ExtensionProblem $e) {
            // A core that no longer reads the manifest cannot run what it describes.
            return ['this version cannot read its manifest: ' . implode('; ', array_map(
                static fn (string $field, string $problem): string => $field . ' ' . $problem,
                array_keys($e->fields),
                $e->fields
            ))];
        }

        return Compatibility::problems($manifest, $this->features);
    }
}
