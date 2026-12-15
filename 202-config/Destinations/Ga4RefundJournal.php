<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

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
     * An operator verified this precise handoff in GA4, with workers stopped.
     * Never send here. The ordinary worker must validate the entire sale again.
     */
    public function reconcile(int $userId, int $deliveryId, string $receipt, bool $sent): void
    {
        if (!preg_match('/\A([a-f0-9]{64}):([a-f0-9]{64}):([a-f0-9]{32})\z/', $receipt, $parts)) {
            throw new \InvalidArgumentException('Invalid GA4 receipt');
        }
        [, $this->purchase, $this->refund, $this->attempt] = $parts;
        $this->conn->transaction(function () use ($userId, $deliveryId, $receipt, $sent): void {
            $stmt = $this->conn->prepareWrite("SELECT summary FROM 202_destination_deliveries
                WHERE user_id = ? AND delivery_id = ? AND kind = 'correction' AND status = 'failed' AND last_error = ? FOR UPDATE");
            $this->conn->bind($stmt, 'iis', [$userId, $deliveryId, Ga4Destination::REFUND_HANDOFF]);
            $row = $this->conn->fetchOne($stmt);
            $proof = json_decode((string) ($row['summary'] ?? ''), true)['ga4_refund'] ?? null;
            if (($proof['receipt'] ?? null) !== $receipt) {
                throw new \RuntimeException('This delivery does not have that unconfirmed receipt');
            }
            $this->finish($sent);
            $stmt = $this->conn->prepareWrite("UPDATE 202_destination_deliveries
                SET status = ?, last_error = NULL, attempts = 0, next_attempt_at = ?, sent_at = ?
                WHERE user_id = ? AND delivery_id = ? AND status = 'failed' AND last_error = ?");
            $this->conn->bind($stmt, 'siiiis', [$sent ? 'sent' : 'pending', time(), $sent ? time() : null,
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
    private function update(\Closure $change): void
    {
        $root = rtrim(trim((string) getenv('P202_SERVER_STATE_DIR')), '/');
        $dir = $root . '/ga4-refunds';
        if (!str_starts_with($root, '/') || !is_dir($dir) || !is_readable($dir) || !is_writable($dir)) {
            throw new \RuntimeException('Shared GA4 refund journal unavailable');
        }
        $path = "$dir/$this->purchase";
        $lock = fopen($path . '.lock', 'c+');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock GA4 refund journal');
        }
        $temp = $path . '.' . bin2hex(random_bytes(12));
        try {
            clearstatcache(true, $path);
            if (fread($lock, 1) === '1' && !is_file($path)) {
                throw new \RuntimeException('Missing GA4 refund journal');
            }
            $entries = file_exists($path) ? json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR) : [];
            if (!is_array($entries)) {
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
            if (!rewind($lock) || fwrite($lock, '1') !== 1 || !fflush($lock) || !fsync($lock)) {
                throw new \RuntimeException('Cannot persist GA4 journal marker');
            }
            if (!rename($temp, $path)) {
                throw new \RuntimeException('Cannot install GA4 receipt');
            }
        } finally {
            if (file_exists($temp)) {
                unlink($temp);
            }
            fclose($lock);
        }
    }
}
