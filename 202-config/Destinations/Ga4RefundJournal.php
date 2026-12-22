<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Api\V3\Support\ServerStateStore;
use Prosper202\Database\Connection;
use Prosper202\Database\InstallId;

/**
 * One GA4 purchase's refund handoffs. Shared by workers, outside database
 * backups. A lost worker leaves an uncertain receipt, even after a restore.
 */
final class Ga4RefundJournal
{
    private string $purchase = '';
    private string $refund = '';
    private string $attempt = '';

    public function __construct(private readonly Connection $conn)
    {
    }

    private function directory(): string
    {
        $root = rtrim(ServerStateStore::operatorDirectory() ?? '', '/');
        $dir = $root . '/ga4-refunds';
        if (!str_starts_with($root, '/') || !is_dir($dir) || !is_readable($dir) || !is_writable($dir)) {
            throw new \RuntimeException('Shared GA4 refund journal unavailable');
        }

        return $dir;
    }

    private function installation(): string
    {
        return hash('sha256', 'ga4-refunds:' . InstallId::of($this->conn->writeConnection()));
    }

    /** Provision once on a new shared volume. Automatic dispatch never initializes an empty mount. */
    public function initialize(): void
    {
        $dir = $this->directory();
        $proofs = dirname($dir) . '/ga4-refund-proofs';
        if ((!is_dir($proofs) && !mkdir($proofs, 0700))
            || scandir($dir) !== ['.', '..'] || scandir($proofs) !== ['.', '..']) {
            throw new \RuntimeException('Provision only unused GA4 refund directories');
        }
        $this->initializeDirectory($proofs);
        $this->initializeDirectory($dir);
        self::syncDirectory(dirname($dir));
    }

    private function initializeDirectory(string $dir): void
    {
        $file = fopen($dir . '/installation', 'xb');
        if (!$file) {
            throw new \RuntimeException('Cannot initialize GA4 refund directory');
        }
        try {
            if (fwrite($file, $this->installation()) !== 64 || !fflush($file) || !fsync($file)) {
                throw new \RuntimeException('Cannot initialize GA4 refund directory');
            }
        } finally {
            fclose($file);
        }
        self::syncDirectory($dir);
    }

    private static function syncDirectory(string $dir): void
    {
        $handle = fopen($dir, 'r');
        if (!$handle) {
            throw new \RuntimeException('Cannot open GA4 journal directory');
        }
        try {
            if (!fsync($handle)) {
                throw new \RuntimeException('Cannot sync GA4 journal directory');
            }
        } finally {
            fclose($handle);
        }
    }

    /** A reversal reference survives a replay which allocated a new local sale id. */
    public static function key(string $dedupeKey): string
    {
        if ($dedupeKey === '') {
            throw new DestinationConsentWithdrawn('withheld: the GA4 reversal has no stable reference');
        }

        return hash('sha256', (string) preg_replace('/^rev:[0-9]+:/', 'rev:', $dedupeKey));
    }

    /**
     * Called under the click lock, in the reservation transaction and before
     * transport. Returns prior proof instead of permitting a second dispatch.
     *
     * @param array<string, array{units: int, currency: string}> $counted
     */
    public function reserve(
        int $userId,
        string $target,
        string $transaction,
        string $refund,
        int $units,
        string $currency,
        array $counted
    ): void {
        $this->purchase = hash('sha256', InstallId::of($this->conn->writeConnection()) . "\0$userId\0$target\0$transaction");
        $this->refund = $refund;
        $this->attempt = bin2hex(random_bytes(16));
        try {
            $this->update(function (array &$entries) use ($units, $currency, $counted): void {
                $entry = $entries[$this->refund] ?? null;
                if ($entry !== null && $entry['status'] !== 'unsent') {
                    if ($entry['units'] !== $units || $entry['currency'] !== $currency) {
                        throw new DestinationConsentWithdrawn('withheld: reconcile the previous GA4 refund amount and currency');
                    }
                    $this->attempt = $entry['attempt'];
                    throw new Ga4RefundRecorded($entry['status'] === 'sent', $this->summary($units, $currency));
                }
                // A restored database may also have lost a different partial
                // refund. Do not grant it back to the remaining budget.
                foreach ($entries as $key => $receipt) {
                    if ($receipt['status'] === 'unsent') {
                        continue;
                    }
                    if (($counted[$key]['units'] ?? null) !== $receipt['units']
                        || ($counted[$key]['currency'] ?? null) !== $receipt['currency']) {
                        throw new DestinationConsentWithdrawn('withheld: reconcile missing GA4 refund history for the purchase');
                    }
                }
                foreach ($counted as $key => $prior) {
                    if (!isset($entries[$key]) || $entries[$key]['status'] === 'unsent') {
                        throw new DestinationConsentWithdrawn('withheld: the GA4 journal is missing a previously counted refund');
                    }
                }
                $entries[$this->refund] = [
                    'units' => $units, 'currency' => $currency, 'attempt' => $this->attempt, 'status' => 'uncertain',
                ];
            });
        } catch (Ga4RefundRecorded | DestinationConsentWithdrawn $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new DestinationConsentWithdrawn(
                'withheld: verify the shared GA4 refund journal in P202_SERVER_STATE_DIR/ga4-refunds before retrying',
                0,
                $e
            );
        }
    }

    /** @return array{units: int, currency: string, receipt: string} */
    public function summary(int $units, string $currency): array
    {
        return ['units' => $units, 'currency' => $currency, 'receipt' => "$this->purchase:$this->refund:$this->attempt"];
    }

    /** Only a definitive rejection frees the attempt for another send. */
    public function finish(bool $sent): void
    {
        $this->update(function (array &$entries) use ($sent): void {
            $outcome = $sent ? 'sent' : 'unsent';
            // The database may roll back after the file is written. Repeating
            // the same verdict is safe only until the next attempt claims it.
            if (($entries[$this->refund]['attempt'] ?? null) !== $this->attempt
                || !in_array($entries[$this->refund]['status'], ['uncertain', $outcome], true)) {
                throw new \RuntimeException('GA4 receipt changed; reconcile the order');
            }
            $entries[$this->refund]['status'] = $outcome;
        });
    }

    /**
     * Resolve the current attempt of the account's original reversal. The
     * database may have rolled back to an older, failed handoff.
     *
     * @return array{conversion_id: int, refund: array{units: int, currency: string, receipt: string}, status: string}
     */
    public function inspect(int $userId, int $deliveryId, bool $lock = false): array
    {
        $stmt = $this->conn->prepareWrite("SELECT conv_id, summary FROM 202_destination_deliveries
            WHERE user_id = ? AND delivery_id = ? AND kind = 'correction' AND status = 'failed' AND last_error = ?"
            . ($lock ? ' FOR UPDATE' : ''));
        $this->conn->bind($stmt, 'iis', [$userId, $deliveryId, Ga4Destination::REFUND_HANDOFF]);
        $row = $this->conn->fetchOne($stmt);
        $proof = json_decode((string) ($row['summary'] ?? ''), true)['ga4_refund'] ?? null;
        if (!preg_match('/\A([a-f0-9]{64}):([a-f0-9]{64}):[a-f0-9]{32}\z/', $proof['receipt'] ?? '', $parts)) {
            throw new \RuntimeException('This delivery does not have an unconfirmed receipt');
        }
        [, $this->purchase, $this->refund] = $parts;
        $status = '';
        $this->update(function (array $entries) use ($proof, &$status): void {
            $entry = $entries[$this->refund] ?? null;
            if ($entry === null || $entry['units'] !== $proof['units'] || $entry['currency'] !== $proof['currency']) {
                throw new \RuntimeException('The GA4 receipt is missing or its amount has changed');
            }
            $this->attempt = $entry['attempt'];
            $status = $entry['status'];
        }, true);

        return ['conversion_id' => (int) $row['conv_id'], 'refund' => $this->summary($proof['units'], $proof['currency']),
            'status' => $status];
    }

    /**
     * An operator verified this precise handoff in GA4, with workers stopped.
     * Never send here. The ordinary worker must validate the entire sale again.
     */
    public function reconcile(int $userId, int $deliveryId, string $receipt, bool $sent): void
    {
        $this->conn->transaction(function () use ($userId, $deliveryId, $receipt, $sent): void {
            $current = $this->inspect($userId, $deliveryId, true);
            if (!hash_equals($current['refund']['receipt'], $receipt)) {
                throw new \RuntimeException('GA4 receipt changed; inspect the current attempt');
            }
            $this->finish($sent);
            $stmt = $this->conn->prepareWrite("UPDATE 202_destination_deliveries
                SET status = ?, last_error = NULL, attempts = 0, next_attempt_at = ?, sent_at = ?, summary = ?
                WHERE user_id = ? AND delivery_id = ? AND status = 'failed' AND last_error = ?");
            $this->conn->bind($stmt, 'siisiis', [$sent ? 'sent' : 'pending', time(), $sent ? time() : null,
                json_encode(['ga4_refund' => $current['refund']], JSON_THROW_ON_ERROR),
                $userId, $deliveryId, Ga4Destination::REFUND_HANDOFF]);
            if ($this->conn->executeUpdate($stmt) !== 1) {
                throw new \RuntimeException('GA4 delivery changed');
            }
        });
    }

    /**
     * Keep the lock on a stable inode while replacing the receipt file.
     * Never create an absent volume or infer "unsent" from unreadable data.
     *
     * @param \Closure(array<string, array{units: int, currency: string, status: string, attempt: string}>): void $change
     */
    private function update(\Closure $change, bool $readOnly = false): void
    {
        $dir = $this->directory();
        $proofs = dirname($dir) . '/ga4-refund-proofs';
        $installation = $this->installation();
        foreach ([$dir, $proofs] as $directory) {
            $marker = $directory . '/installation';
            clearstatcache(true, $marker);
            if (!is_file($marker) || file_get_contents($marker) !== $installation) {
                throw new \RuntimeException('Shared GA4 journal unavailable or belongs to a different installation');
            }
        }
        $proof = "$proofs/$this->purchase";
        $path = "$dir/$this->purchase";
        $lock = fopen($path . '.lock', 'c+');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock GA4 refund journal');
        }
        $temp = $path . '.' . bin2hex(random_bytes(12));
        try {
            clearstatcache(true, $path);
            clearstatcache(true, $proof);
            // Compare all three records before treating even a well-formed
            // receipt as current. Never reconstruct a lost digest on a retry.
            $exists = file_exists($path);
            $content = $exists ? file_get_contents($path) : '';
            $digest = stream_get_contents($lock);
            if ($content === false || $digest === false || ($exists
                ? !is_file($proof) || $digest !== hash('sha256', $content) || file_get_contents($proof) !== $digest
                : $digest !== '' || file_exists($proof))) {
                throw new \RuntimeException('Missing or stale GA4 refund journal');
            }
            $entries = $exists ? json_decode($content, true, 8, JSON_THROW_ON_ERROR) : [];
            if (!is_array($entries) || ($exists && $entries === [])) {
                throw new \RuntimeException('Invalid GA4 refund journal');
            }
            foreach ($entries as $key => $entry) {
                if (!preg_match('/\A[a-f0-9]{64}\z/', (string) $key) || !is_array($entry)
                    || !is_int($entry['units'] ?? null) || $entry['units'] < 1 || !is_string($entry['currency'] ?? null)
                    || !preg_match('/\A[a-f0-9]{32}\z/', $entry['attempt'] ?? '')
                    || !in_array($entry['status'] ?? null, ['sent', 'uncertain', 'unsent'], true)) {
                    throw new \RuntimeException('Invalid GA4 refund receipt');
                }
            }
            $change($entries);
            if ($readOnly) {
                return;
            }
            $data = json_encode($entries, JSON_THROW_ON_ERROR);
            $file = fopen($temp, 'xb');
            if (!$file) {
                throw new \RuntimeException('Cannot create GA4 receipt');
            }
            try {
                if (fwrite($file, $data) !== strlen($data) || !fflush($file) || !fsync($file)) {
                    throw new \RuntimeException('Cannot persist GA4 receipt');
                }
            } finally {
                fclose($file);
            }
            // Advance both independent witnesses before replacing the receipt.
            // A crash between writes leaves a mismatch and blocks transport.
            $next = hash('sha256', $data);
            $witness = fopen($proof, $exists ? 'r+b' : 'xb');
            if (!$witness) {
                throw new \RuntimeException('Cannot open GA4 journal proof');
            }
            try {
                if (fwrite($witness, $next) !== 64 || !fflush($witness) || !fsync($witness)) {
                    throw new \RuntimeException('Cannot persist GA4 journal proof');
                }
            } finally {
                fclose($witness);
            }
            self::syncDirectory($proofs);
            if (!rewind($lock) || fwrite($lock, $next) !== 64 || !fflush($lock) || !fsync($lock)) {
                throw new \RuntimeException('Cannot persist GA4 journal marker');
            }
            if (!rename($temp, $path)) {
                throw new \RuntimeException('Cannot install GA4 receipt');
            }
            self::syncDirectory($dir);
        } finally {
            if (file_exists($temp)) {
                unlink($temp);
            }
            fclose($lock);
        }
    }
}
