<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Database\Connection;

/**
 * A short transaction persists the full claim before a Google request. The
 * session lock serializes campaign operations across aliases without a
 * database transaction spanning the network call.
 *
 * @phpstan-type Claim array{geo_id: string, evidence: string, report_evidence: string, start: ?float, target: ?float, criterion: ?string, signature: string}
 * @phpstan-type Receipt array{geo_id: string, evidence: string, report_evidence: string, target: ?float, criterion: ?string, signature: ?string, status: 'applied'|'pending'}
 * @phpstan-type PendingTarget array{geo_id: string, target: ?float, criterion: ?string, signature: ?string}
 * @phpstan-type EvidenceSet array{observations: array<string, true>, report_locations: array<int|string, true>}
 */
final class GoogleAdsGeoReceipts
{
    public function __construct(
        private readonly Connection $conn,
        private readonly int $userId,
        private readonly string $customerId,
        private readonly string $campaignId
    ) {
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return array{result: T}|null
     */
    public function locked(callable $work): ?array
    {
        if ($this->conn->inTransaction()) {
            throw new \LogicException('Google Ads receipts require a committed claim before contacting Google.');
        }
        $row = $this->conn->fetchOne($this->conn->prepareWrite('SELECT DATABASE() AS db'));
        $database = $row['db'] ?? null;
        if (!is_string($database) || $database === '') {
            throw new \RuntimeException('Google Ads receipts require a selected database.');
        }
        $name = 'p202geo_' . sha1($database . "\0" . $this->userId . ':' . $this->customerId . ':' . $this->campaignId);
        $row = $this->conn->fetchOne($this->statement('SELECT GET_LOCK(?, 0) AS acquired', 's', [$name]));
        if (($row['acquired'] ?? null) === null) {
            throw new \RuntimeException('Could not acquire the Google Ads geo receipt lock.');
        }
        if ((int) $row['acquired'] !== 1) {
            return null;
        }
        try {
            return ['result' => $work()];
        } finally {
            try {
                $row = $this->conn->fetchOne($this->statement('SELECT RELEASE_LOCK(?) AS released', 's', [$name]));
                if ((int) ($row['released'] ?? 0) !== 1) {
                    error_log('Could not release the Google Ads geo receipt lock.');
                }
            } catch (\Throwable $releaseError) {
                error_log('Could not release the Google Ads geo receipt lock: ' . $releaseError->getMessage());
            }
        }
    }

    /** @return list<PendingTarget> one entry for each distinct change awaiting readback */
    public function pendingTargets(): array
    {
        $targets = [];
        $stmt = $this->statement("SELECT DISTINCT geo_id, target_modifier, expected_criterion, location_signature
            FROM 202_google_ads_geo_receipts WHERE user_id = ? AND ads_account_id = ? AND campaign_id = ?
              AND status = 'pending'", 'iss', $this->scope());
        $this->conn->eachRow($stmt, static function (array $row) use (&$targets): void {
            $targets[] = self::target($row);
        });

        return $targets;
    }

    /**
     * Select only the current report's applied observations, plus matching
     * observations from pending targets the provider has just confirmed.
     *
     * @param list<string> $evidence
     * @param list<PendingTarget> $confirmed
     * @return EvidenceSet
     */
    public function forPlan(array $evidence, string $reportEvidence = '', array $confirmed = []): array
    {
        $confirmedKeys = [];
        foreach ($confirmed as $target) {
            $confirmedKeys[self::targetKey($target)] = true;
        }
        $observations = [];
        $locations = [];
        $sql = 'SELECT geo_id, evidence, report_evidence, target_modifier, expected_criterion, location_signature, status
            FROM 202_google_ads_geo_receipts WHERE user_id = ? AND ads_account_id = ? AND campaign_id = ?';
        $statuses = $confirmedKeys === [] ? "status = 'applied'" : "status IN ('applied', 'pending')";
        foreach (array_chunk($evidence, 500) as $chunk) {
            $filter = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->statement($sql . " AND $statuses AND evidence IN ($filter)",
                'iss' . str_repeat('s', count($chunk)), [...$this->scope(), ...$chunk]);
            $this->conn->eachRow($stmt, static function (array $row) use ($confirmedKeys, $reportEvidence, &$observations, &$locations): void {
                if ($row['status'] === 'pending' && !isset($confirmedKeys[self::targetKey(self::target($row))])) {
                    return;
                }
                $observations[$row['evidence']] = true;
                if ($row['report_evidence'] === $reportEvidence) {
                    $locations[$row['geo_id']] = true;
                }
            });
        }

        if ($confirmedKeys !== []) {
            // The prior plan also consumed a confirmed change's entire report.
            // Keep that marker even when its individual keys are out of scope.
            $stmt = $this->statement("SELECT DISTINCT geo_id, target_modifier, expected_criterion, location_signature
                FROM 202_google_ads_geo_receipts WHERE user_id = ? AND ads_account_id = ? AND campaign_id = ?
                  AND status = 'pending' AND report_evidence = ?", 'isss', [...$this->scope(), $reportEvidence]);
            $this->conn->eachRow($stmt, static function (array $row) use ($confirmedKeys, &$locations): void {
                if (isset($confirmedKeys[self::targetKey(self::target($row))])) {
                    $locations[$row['geo_id']] = true;
                }
            });
        }

        return ['observations' => $observations, 'report_locations' => $locations];
    }

    /**
     * Advance only the still-pending keys for the targets that were read back.
     * The campaign lock held by the caller covers the readback and this write.
     *
     * @param list<PendingTarget> $targets
     */
    public function resolveTargets(array $targets): void
    {
        if ($targets === []) {
            return;
        }
        $this->conn->transaction(function () use ($targets): void {
            foreach ($targets as $target) {
                do {
                    // The exact readback identity selects only this change's
                    // keys. Each statement advances a bounded set of rows.
                    $updated = $this->conn->executeUpdate($this->statement(
                        "UPDATE 202_google_ads_geo_receipts SET status = 'applied', resolved_at = UNIX_TIMESTAMP()
                         WHERE user_id = ? AND ads_account_id = ? AND campaign_id = ? AND status = 'pending'
                           AND geo_id = ? AND target_modifier <=> ? AND expected_criterion <=> ?
                           AND location_signature <=> ?
                         ORDER BY evidence LIMIT 500",
                        'isssdss',
                        [...$this->scope(), $target['geo_id'], $target['target'], $target['criterion'], $target['signature']]
                    ));
                } while ($updated === 500);
            }
        });
    }

    /** @return array{int, string, string} */
    private function scope(): array
    {
        return [$this->userId, $this->customerId, $this->campaignId];
    }

    /** @return PendingTarget */
    private static function target(array $row): array
    {
        return [
            'geo_id' => (string) $row['geo_id'],
            'target' => $row['target_modifier'] === null ? null : (float) $row['target_modifier'],
            'criterion' => $row['expected_criterion'] === null ? null : (string) $row['expected_criterion'],
            'signature' => $row['location_signature'] === null ? null : (string) $row['location_signature'],
        ];
    }

    /** @param PendingTarget $target */
    private static function targetKey(array $target): string
    {
        return json_encode([$target['geo_id'], $target['target'], $target['criterion'], $target['signature']], JSON_THROW_ON_ERROR);
    }

    /** @param list<Claim> $claims */
    public function reserve(array $claims): void
    {
        if ($claims === []) {
            return;
        }
        $this->conn->transaction(function () use ($claims): void {
            foreach (array_chunk($claims, 250) as $chunk) {
                $keys = self::claimKeys($chunk);
                $previous = $this->conn->fetchAll($this->statement(
                    'SELECT status FROM 202_google_ads_geo_receipts
                     WHERE user_id = ? AND ads_account_id = ? AND campaign_id = ? AND ' . $keys['where'] . ' FOR UPDATE',
                    'iss' . $keys['types'],
                    [$this->userId, $this->customerId, $this->campaignId, ...$keys['values']]
                ));
                foreach ($previous as $row) {
                    if ($row['status'] !== 'retryable') {
                        throw new \RuntimeException('Google Ads geo recommendation is already reserved.');
                    }
                }

                $values = [];
                foreach ($chunk as $claim) {
                    array_push($values, $this->userId, $this->customerId, $this->campaignId, $claim['geo_id'], $claim['evidence'],
                        $claim['report_evidence'], $claim['start'], $claim['target'], $claim['criterion'], $claim['signature']);
                }
                $tuples = implode(',', array_fill(0, count($chunk), "(?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?, UNIX_TIMESTAMP())"));
                $this->conn->executeUpdate($this->statement(
                    'INSERT INTO 202_google_ads_geo_receipts
                     (user_id, ads_account_id, campaign_id, geo_id, evidence, report_evidence, status, start_modifier,
                      target_modifier, expected_criterion, location_signature, attempted_at)
                     VALUES ' . $tuples . "
                     ON DUPLICATE KEY UPDATE status = 'pending', report_evidence = VALUES(report_evidence),
                        start_modifier = VALUES(start_modifier), target_modifier = VALUES(target_modifier),
                        expected_criterion = VALUES(expected_criterion), location_signature = VALUES(location_signature),
                        attempted_at = VALUES(attempted_at), resolved_at = NULL",
                    str_repeat('isssssddss', count($chunk)),
                    $values
                ));
            }
        });
    }

    /** @param list<array{geo_id: string, evidence: string}> $claims @param 'applied'|'retryable' $status */
    public function resolve(array $claims, string $status): void
    {
        if ($claims === []) {
            return;
        }
        $this->conn->transaction(function () use ($claims, $status): void {
            foreach (array_chunk($claims, 250) as $chunk) {
                $this->resolveBatch($chunk, $status);
            }
        });
    }

    /** @param list<array{geo_id: string, evidence: string}> $claims @param 'applied'|'retryable' $status */
    private function resolveBatch(array $claims, string $status): void
    {
        $keys = self::claimKeys($claims);
        $this->conn->executeUpdate($this->statement(
            "UPDATE 202_google_ads_geo_receipts SET status = ?, resolved_at = UNIX_TIMESTAMP()
             WHERE user_id = ? AND ads_account_id = ? AND campaign_id = ? AND status = 'pending' AND " . $keys['where'],
            'siss' . $keys['types'],
            [$status, ...$this->scope(), ...$keys['values']]
        ));
    }

    /**
     * @param list<array{geo_id: string, evidence: string}> $claims
     * @return array{where: string, types: string, values: list<string>}
     */
    private static function claimKeys(array $claims): array
    {
        $values = [];
        foreach ($claims as $claim) {
            array_push($values, $claim['evidence'], $claim['geo_id']);
        }

        return [
            'where' => '(evidence, geo_id) IN (' . implode(',', array_fill(0, count($claims), '(?, ?)')) . ')',
            'types' => str_repeat('ss', count($claims)),
            'values' => $values,
        ];
    }

    /** @param list<int|float|string|null> $values */
    private function statement(string $sql, string $types, array $values): \mysqli_stmt
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, $types, $values);

        return $stmt;
    }
}
