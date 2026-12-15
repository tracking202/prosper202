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
    public function forPlan(array $evidence): array
    {
        $sql = 'SELECT geo_id, evidence, report_evidence, target_modifier, expected_criterion, location_signature, status
             FROM 202_google_ads_geo_receipts WHERE user_id = ? AND customer_id = ? AND campaign_id = ?';
        $scope = [$this->userId, $this->customerId, $this->campaignId];
        $rows = $this->conn->fetchAll($this->statement($sql . " AND status = 'pending'", 'iss', $scope));
        foreach (array_chunk($evidence, 500) as $chunk) {
            $filter = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->conn->fetchAll($this->statement($sql . " AND status = 'applied' AND evidence IN ($filter)",
                'iss' . str_repeat('s', count($chunk)), [...$scope, ...$chunk])) as $row) {
                $rows[] = $row;
            }
        }

        return array_map(static fn (array $row): array => [
            'geo_id' => (string) $row['geo_id'],
            'evidence' => (string) $row['evidence'],
            'report_evidence' => (string) $row['report_evidence'],
            'target' => $row['target_modifier'] === null ? null : (float) $row['target_modifier'],
            'criterion' => $row['expected_criterion'] === null ? null : (string) $row['expected_criterion'],
            'signature' => $row['location_signature'] === null ? null : (string) $row['location_signature'],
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
            foreach (array_chunk($claims, 250) as $chunk) {
                $keys = self::claimKeys($chunk);
                $previous = $this->conn->fetchAll($this->statement(
                    'SELECT status FROM 202_google_ads_geo_receipts
                     WHERE user_id = ? AND customer_id = ? AND campaign_id = ? AND ' . $keys['where'] . ' FOR UPDATE',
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
                     (user_id, customer_id, campaign_id, geo_id, evidence, report_evidence, status, start_modifier,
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
                $keys = self::claimKeys($chunk);
                $this->conn->executeUpdate($this->statement(
                    "UPDATE 202_google_ads_geo_receipts SET status = ?, resolved_at = UNIX_TIMESTAMP()
                     WHERE user_id = ? AND customer_id = ? AND campaign_id = ? AND status = 'pending' AND " . $keys['where'],
                    'siss' . $keys['types'],
                    [$status, $this->userId, $this->customerId, $this->campaignId, ...$keys['values']]
                ));
            }
        });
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
