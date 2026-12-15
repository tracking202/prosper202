<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Database\Connection;

/**
 * A short transaction persists the full claim before a Google request. The
 * session lock serializes campaign operations across aliases without a
 * database transaction spanning the network call.
 *
 * @phpstan-type Claim array{geo_id: string, evidence: string, report_evidence: string, start: ?float, target: ?float}
 * @phpstan-type Receipt array{geo_id: string, evidence: string, report_evidence: string, target: ?float, status: 'applied'|'pending'}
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

    /** @param list<string> $evidence @return list<Receipt> */
    public function forPlan(array $evidence, string $reportEvidence): array
    {
        $matchingEvidence = 'report_evidence = ?';
        if ($evidence !== []) {
            $matchingEvidence .= ' OR evidence IN (' . implode(',', array_fill(0, count($evidence), '?')) . ')';
        }
        $rows = $this->conn->fetchAll($this->statement(
            "SELECT geo_id, evidence, report_evidence, target_modifier, status FROM 202_google_ads_geo_receipts
             WHERE user_id = ? AND customer_id = ? AND campaign_id = ?
               AND (status = 'pending' OR (status = 'applied' AND (" . $matchingEvidence . ')))',
            'isss' . str_repeat('s', count($evidence)),
            [$this->userId, $this->customerId, $this->campaignId, $reportEvidence, ...$evidence]
        ));

        return array_map(static fn (array $row): array => [
            'geo_id' => (string) $row['geo_id'],
            'evidence' => (string) $row['evidence'],
            'report_evidence' => (string) $row['report_evidence'],
            'target' => $row['target_modifier'] === null ? null : (float) $row['target_modifier'],
            'status' => $row['status'] === 'pending' ? 'pending' : 'applied',
        ], $rows);
    }

    /** @param list<Claim> $claims */
    public function reserve(array $claims): void
    {
        if ($claims === []) {
            return;
        }
        $this->conn->transaction(function () use ($claims): void {
            foreach ($claims as $claim) {
                $previous = $this->conn->fetchOne($this->statement(
                    'SELECT status FROM 202_google_ads_geo_receipts
                     WHERE user_id = ? AND customer_id = ? AND campaign_id = ? AND geo_id = ? AND evidence = ? FOR UPDATE',
                    'issss',
                    [$this->userId, $this->customerId, $this->campaignId, $claim['geo_id'], $claim['evidence']]
                ));
                if ($previous === null) {
                    $this->conn->executeUpdate($this->statement(
                        "INSERT INTO 202_google_ads_geo_receipts
                         SET user_id = ?, customer_id = ?, campaign_id = ?, geo_id = ?, evidence = ?, report_evidence = ?, status = 'pending',
                             start_modifier = ?, target_modifier = ?, attempted_at = UNIX_TIMESTAMP()",
                        'isssssdd',
                        [$this->userId, $this->customerId, $this->campaignId, $claim['geo_id'], $claim['evidence'],
                            $claim['report_evidence'], $claim['start'], $claim['target']]
                    ));
                    continue;
                }
                if ($previous['status'] !== 'retryable') {
                    throw new \RuntimeException('Google Ads geo recommendation is already reserved.');
                }
                $this->conn->executeUpdate($this->statement(
                    "UPDATE 202_google_ads_geo_receipts
                     SET status = 'pending', report_evidence = ?, start_modifier = ?, target_modifier = ?, attempted_at = UNIX_TIMESTAMP(), resolved_at = NULL
                     WHERE user_id = ? AND customer_id = ? AND campaign_id = ? AND geo_id = ? AND evidence = ?",
                    'sddissss',
                    [$claim['report_evidence'], $claim['start'], $claim['target'], $this->userId, $this->customerId, $this->campaignId, $claim['geo_id'], $claim['evidence']]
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
            foreach ($claims as $claim) {
                $this->conn->executeUpdate($this->statement(
                    "UPDATE 202_google_ads_geo_receipts SET status = ?, resolved_at = UNIX_TIMESTAMP()
                     WHERE user_id = ? AND customer_id = ? AND campaign_id = ? AND geo_id = ? AND evidence = ? AND status = 'pending'",
                    'sissss',
                    [$status, $this->userId, $this->customerId, $this->campaignId, $claim['geo_id'], $claim['evidence']]
                ));
            }
        });
    }

    /** @param list<int|float|string|null> $values */
    private function statement(string $sql, string $types, array $values): \mysqli_stmt
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, $types, $values);

        return $stmt;
    }
}
