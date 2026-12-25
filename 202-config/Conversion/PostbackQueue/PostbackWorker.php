<?php

declare(strict_types=1);

namespace Prosper202\Conversion\PostbackQueue;

use Prosper202\Audit\AuditedMysqli;
use Prosper202\Click\ReClickBackfill;
use Prosper202\Conversion\Ledger\AmountOutOfRange;
use Prosper202\DataEngine\ClickRollupSql;
use Prosper202\Database\Connection;
use Prosper202\InboundLog\InboundLog;
use Prosper202\InboundLog\RequestLog;

/**
 * Records the receipts of PostbackQueue through p202RecordConversion(), the
 * writer the endpoints call. Run after a postback's answer (PHP-FPM,
 * LiteSpeed), by the cron job every minute, and for one click before anything
 * else writes a conversion on it (settleClick()).
 */
final class PostbackWorker
{
    /** How many requests may work the queue after their answer at once; the others leave theirs to these. */
    public const SLOTS = 3;
    private const BATCH = 20;

    /** While a receipt is being recorded, the writer does not settle the click it is on. */
    private static bool $recording = false;

    private readonly PostbackQueue $queue;
    /** @var callable(): int */
    private $clock;

    /** @param (callable(): int)|null $clock */
    public function __construct(private readonly Connection $conn, ?callable $clock = null)
    {
        $this->queue = new PostbackQueue($conn);
        $this->clock = $clock ?? time(...);
    }

    /**
     * Record what is due until nothing is or $seconds have passed.
     *
     * @return array{recorded: list<int>, done: int, waiting: int, failed: int} recorded: the new conversions' ids
     */
    public function drain(float $seconds): array
    {
        $until = microtime(true) + $seconds;
        $done = ['recorded' => [], 'done' => 0, 'waiting' => 0, 'failed' => 0];
        do {
            // Every receipt a round takes leaves the selection: claimed, or taken by another worker.
            $due = $this->queue->due(($this->clock)(), self::BATCH);
            foreach ($due as $row) {
                if (microtime(true) >= $until) {
                    return $done;
                }
                $result = $this->process($row);
                if ($result === null) {
                    continue;
                }
                $done[$result['state']]++;
                if ($result['conversion_id'] !== null) {
                    $done['recorded'][] = $result['conversion_id'];
                }
            }
        } while ($due !== [] && microtime(true) < $until);

        return $done;
    }

    /**
     * drain() in one of SLOTS places, so a burst of postbacks does not hold
     * every PHP process. A request that finds them all taken leaves its receipt
     * to them: each looks again after giving its place up.
     *
     * @return list<int> the new conversions' ids
     */
    public function drainInASlot(float $seconds): array
    {
        $until = microtime(true) + $seconds;
        $recorded = [];
        do {
            $slot = $this->takeSlot();
            if ($slot === null) {
                return $recorded;
            }
            try {
                array_push($recorded, ...$this->drain($until - microtime(true))['recorded']);
            } finally {
                $this->lock('SELECT RELEASE_LOCK(?) AS got', $slot);
            }
        } while (microtime(true) < $until && $this->queue->due(($this->clock)(), 1) !== []);

        return $recorded;
    }

    /** The accepted request's log line is written: say in it what became of the receipt, if that is known already. */
    public function logged(int $userId, int $receiptId, int $inboundId): void
    {
        $ended = $this->queue->nameInboundRow($userId, $receiptId, $inboundId);
        if ($ended !== null) {
            $reason = $ended['last_error'] !== '' ? $ended['last_error']
                : (RequestLog::LEGACY_REASONS[$ended['outcome']] ?? RequestLog::RECORDED);
            (new InboundLog($this->conn->writeConnection()))->complete($userId, $inboundId, $ended['outcome'], $ended['conversion_id'], $reason);
        }
    }

    private function takeSlot(): ?string
    {
        $row = $this->conn->fetchOne($this->conn->prepareWrite('SELECT DATABASE() AS db'));
        // Server-wide, and at most 64 characters: the database by its hash.
        $prefix = 'p202_pbq_' . sha1((string) ($row['db'] ?? '')) . '_';
        for ($slot = 1; $slot <= self::SLOTS; $slot++) {
            if ($this->lock('SELECT GET_LOCK(?, 0) AS got', $prefix . $slot)) {
                return $prefix . $slot;
            }
        }

        return null;
    }

    private function lock(string $sql, string $name): bool
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, 's', [$name]);

        return (int) ($this->conn->fetchOne($stmt)['got'] ?? 0) === 1;
    }

    /**
     * Record the click's waiting receipts, oldest first, before something else
     * writes on it: a refund finds its sale, and the click's conversions keep the
     * order they came in. False when one is still not recorded, or that is not known.
     */
    public static function settleClick(Connection $conn, int $clickId): bool
    {
        if (self::$recording || $clickId <= 0 || $conn->inTransaction()) {
            return true;
        }
        try {
            $worker = new self($conn);
            for ($i = 0; $i < 2 * PostbackQueue::MAX_PER_CLICK; $i++) {
                $row = $worker->queue->oldestOf($clickId);
                if ($row === null) {
                    return true;
                }
                $result = $worker->process($row, false);
                if ($result !== null && $result['state'] === 'waiting') {
                    return false;
                }
            }
        } catch (\Throwable $e) {
            if (Connection::isMysqlError($e, 1146, "doesn't exist")) {
                return true;
            }
            error_log('p202 postback queue: the receipts waiting on click ' . $clickId . ' could not be settled: ' . $e->getMessage());
        }

        return false;
    }

    /**
     * One try of one receipt; null when another worker took it since it was read.
     *
     * @param array<string, mixed> $row
     * @param bool $counted false for a try made ahead of its time: a failure leaves the receipt's tries and its wait as they were
     * @return array{state: 'done'|'waiting'|'failed', conversion_id: int|null}|null
     */
    private function process(array $row, bool $counted = true): ?array
    {
        $id = (int) $row['receipt_id'];
        $tries = (int) $row['attempts'];
        $now = ($this->clock)();
        if (!$this->queue->claim((int) $row['user_id'], $id, $tries, $now)) {
            return null;
        }
        $tries++;
        // A try is counted before it is made and a failure that is told stops at MAX_TRIES, so the last one ended its process.
        if ($tries > PostbackQueue::MAX_TRIES) {
            return $this->failed($row, 'failed', 'The last try ended before it could say why; the server\'s error log may.'
                . ((string) $row['last_error'] === '' ? '' : ' One before it said: ' . $row['last_error']));
        }
        try {
            $receipt = Receipt::decode($row['payload'] === null ? null : (string) $row['payload']);
            $written = $this->asTheEndpoint(fn (): array => $this->write($receipt));
        } catch (UnreadableReceipt $e) {
            return $this->failed($row, 'failed', $e->getMessage());
        } catch (AmountOutOfRange $e) {
            return $this->failed($row, 'amount_out_of_range', $e->getMessage());
        } catch (\Throwable $e) {
            return $this->tryLater($row, $tries, $counted || (int) $row['next_attempt_at'] <= $now, $e);
        }

        $conversionId = $written['conv_id'] > 0 ? $written['conv_id'] : null;
        if ($conversionId === null && !$written['duplicate']) {
            return $this->failed($row, 'unknown_click', RequestLog::LEGACY_REASONS['unknown_click']);
        }
        $new = $conversionId !== null && !$written['duplicate'];
        if (!$new && $tries > 1) {
            // An earlier try may have recorded it and ended before it said so.
            $own = $this->recordedByAnEarlierTry($receipt);
            if ($own !== null) {
                $conversionId = $own;
                $new = true;
                $this->rollUp($receipt->clickId());
            }
        }
        // Before the receipt is done: a link that is lost here is tried again with it.
        // gpb.php links only a click whose conversion is on file, pb.php a converted click too.
        if ($conversionId !== null || $row['endpoint'] === 'pb') {
            $this->asTheEndpoint(fn (): ?int => p202LinkConversionIdentity(
                $this->conn->writeConnection(),
                $receipt->clickId(),
                $receipt->identity
            ));
        }
        $outcome = $new ? 'recorded' : ($conversionId !== null ? 'duplicate' : 'already_lead');
        if ($this->queue->finish((int) $row['user_id'], $id, $outcome, $conversionId, ($this->clock)())) {
            $this->settleInboundRow($row, $outcome, $conversionId, $new ? RequestLog::RECORDED : RequestLog::LEGACY_REASONS[$outcome]);
        }

        return ['state' => 'done', 'conversion_id' => $new ? $conversionId : null];
    }

    /** @return array{conv_id: int, duplicate: bool} */
    private function write(Receipt $receipt): array
    {
        $matchedBy = $receipt->matchedBy;

        return p202RecordConversion(
            $this->conn->writeConnection(),
            ['ip' => (string) ($receipt->log['ip'] ?? ''), 'confirmed_by' => $receipt->confirmedBy] + $receipt->log,
            $matchedBy,
            $receipt->clickCpa,
            $receipt->usePixelPayout,
            $receipt->clickPayout,
            $receipt->transactionId,
            $receipt->customer,
            $receipt->items
        );
    }

    /**
     * The sender's write, as pb.php's own is: not a change of whoever's request
     * or job this is, nor a line of the request that settles its click.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     */
    private function asTheEndpoint(callable $write): mixed
    {
        require_once dirname(__DIR__, 2) . '/static-endpoint-helpers.php';
        $db = $this->conn->writeConnection();
        $resume = $db instanceof AuditedMysqli ? $db->pause() : null;
        self::$recording = true;
        try {
            return RequestLog::aside($write);
        } finally {
            self::$recording = false;
            if ($resume !== null) {
                $resume();
            }
        }
    }

    private function recordedByAnEarlierTry(Receipt $receipt): ?int
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT conv_id FROM 202_conversion_logs WHERE click_id = ? AND user_id = ? AND conv_time = ? AND pixel_type = ?'
            . ' AND transaction_id <=> ? AND reverses_conv_id IS NULL ORDER BY conv_id LIMIT 1'
        );
        $this->conn->bind($stmt, 'iiiis', [
            $receipt->clickId(), $receipt->userId(), (int) $receipt->log['conv_time'], (int) $receipt->log['pixel_type'],
            $receipt->transactionId === '' ? null : $receipt->transactionId,
        ]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : (int) $row['conv_id'];
    }

    /** What the writer does after its commit, which the try that committed may not have reached. */
    private function rollUp(int $clickId): void
    {
        try {
            ClickRollupSql::rollUpClick($this->conn, $clickId);
        } catch (\Throwable $e) {
            error_log('p202 postback queue: click ' . $clickId . '\'s report row was not refreshed: ' . $e->getMessage() . '; '
                . ClickRollupSql::queueRetry($this->conn, $clickId));
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{state: 'waiting'|'failed', conversion_id: null}
     */
    private function tryLater(array $row, int $tries, bool $counted, \Throwable $e): array
    {
        require_once dirname(__DIR__, 2) . '/mysql-error-args.php';
        $now = ($this->clock)();
        $why = p202FailedQueryMessage(self::errno($e), $e->getMessage());
        $givesUp = $counted && $tries >= PostbackQueue::MAX_TRIES
            && (!self::isTheServers($e) || $now - (int) $row['received_at'] >= PostbackQueue::OUTAGE_SECONDS);
        error_log('p202 postback queue: receipt ' . $row['receipt_id'] . ' on click ' . $row['click_id'] . ' was not recorded (try ' . $tries
            . ($givesUp ? ', the last' : '') . '): ' . $why);
        if ($givesUp) {
            return $this->failed($row, 'failed', $why);
        }
        if (!$counted) {
            $this->queue->retryAt((int) $row['user_id'], (int) $row['receipt_id'], $why, (int) $row['next_attempt_at'], $tries - 1);
        } else {
            $waits = PostbackQueue::WAITS;
            $this->queue->retryAt(
                (int) $row['user_id'],
                (int) $row['receipt_id'],
                $why,
                $now + $waits[min($tries, count($waits)) - 1],
                min($tries, PostbackQueue::MAX_TRIES - 1)
            );
        }

        return ['state' => 'waiting', 'conversion_id' => null];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{state: 'failed', conversion_id: null}
     */
    private function failed(array $row, string $outcome, string $why): array
    {
        if ($this->queue->fail((int) $row['user_id'], (int) $row['receipt_id'], $outcome, $why, ($this->clock)())) {
            $this->settleInboundRow($row, $outcome, null, $why);
        }

        return ['state' => 'failed', 'conversion_id' => null];
    }

    /** @param array<string, mixed> $row */
    private function settleInboundRow(array $row, string $outcome, ?int $conversionId, string $reason): void
    {
        $receiptId = (int) $row['receipt_id'];
        try {
            $inboundId = $this->queue->inboundRowOf($receiptId);
            if ($inboundId !== null) {
                (new InboundLog($this->conn->writeConnection()))->complete((int) $row['user_id'], $inboundId, $outcome, $conversionId, $reason);
            }
        } catch (\Throwable $e) {
            error_log('Inbound log: what became of receipt ' . $receiptId . ' could not be written: ' . $e->getMessage());
        }
    }

    private static function errno(\Throwable $e): int
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $errno = $current instanceof \mysqli_sql_exception ? (int) $current->getCode()
                : (preg_match('/ \[errno (\d+)\]\z/', $current->getMessage(), $m) === 1 ? (int) $m[1] : 0);
            if ($errno > 0) {
                return $errno;
            }
        }

        return 0;
    }

    /** Any server error but the ones about a row's own values: a lock, an outage, a missing table. It says nothing about the receipt. */
    private static function isTheServers(\Throwable $e): bool
    {
        $errno = self::errno($e);

        return $errno > 0 && !in_array($errno, ReClickBackfill::CLICK_ERRNOS, true);
    }
}
