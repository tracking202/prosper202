<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Delivery\RetryPolicy;

/**
 * What Google decided about the events it took (202_destination_verdicts):
 * the Data Manager API answers a send with a request id and decides later.
 * A delivery is `sent` from the moment Google took it; its row here is the
 * question still open, asked by the minutely cron half an hour after the
 * send and then up to hourly for a day, and gone once it is answered. A
 * conversion Google refused becomes `failed` with Google's reason, or goes
 * out again when a later try can change it.
 *
 * While a question is open nothing else is sent of the same order
 * (openUntil()): Google does not say which of two events it reads last.
 */
final class DestinationVerdicts
{
    /** Google has an answer 30 minutes after a request at the earliest. */
    public const FIRST_CHECK = 1800;
    public const LONGEST_WAIT = 3600;
    private const BACKOFF = 1.3;
    /** Google decides within a day; still undecided then, the delivery stays sent, saying so. */
    public const DECIDED_WITHIN = 86400;
    /** How long a question Google could not be asked (its connection broken) stays open. */
    public const ASK_FOR = 7 * 86400;
    /** The cron's budget, beside the sends'. */
    public const RUN_SECONDS = 10;

    private readonly DestinationStore $store;

    public function __construct(private readonly Connection $conn, ?DestinationStore $store = null)
    {
        $this->store = $store ?? new DestinationStore($conn);
    }

    /** Whether the upgrade has made the table: an event Google decides on later is not sent before. */
    public static function available(Connection $conn): bool
    {
        return self::whenMade(static function () use ($conn): bool {
            $conn->prepareWrite('SELECT delivery_id FROM `' . TableRegistry::DESTINATION_VERDICTS . '` LIMIT 0')->close();

            return true;
        }, false);
    }

    /** Record the question, in the transaction that marks the delivery sent. A delivery sent again asks about the newer request. */
    public static function ask(Connection $conn, int $userId, int $destinationId, int $deliveryId, string $requestId, int $now): void
    {
        $stmt = $conn->prepareWrite('INSERT INTO `' . TableRegistry::DESTINATION_VERDICTS . '`
            (delivery_id, user_id, destination_id, request_id, accepted_at, check_at, checks) VALUES (?, ?, ?, ?, ?, ?, 0)
            ON DUPLICATE KEY UPDATE request_id = ?, accepted_at = ?, check_at = ?, checks = 0');
        $conn->bind($stmt, 'iiisiisii', [$deliveryId, $userId, $destinationId, $requestId, $now, $now + self::FIRST_CHECK, $requestId, $now, $now + self::FIRST_CHECK]);
        $conn->executeUpdate($stmt);
    }

    /**
     * When the question about order $eventId of the click is next asked, or
     * null when none is open. Whatever became of the delivery since: one
     * queued again for a newer value still has its last event undecided.
     */
    public static function openUntil(Connection $conn, int $userId, int $destinationId, int $clickId, string $eventId): ?int
    {
        $stmt = $conn->prepareWrite("SELECT v.check_at, q.summary FROM 202_destination_verdicts v
            JOIN 202_destination_deliveries q ON q.delivery_id = v.delivery_id AND q.user_id = v.user_id
            JOIN 202_conversion_logs cl ON cl.conv_id = q.conv_id AND cl.user_id = q.user_id
            WHERE v.user_id = ? AND v.destination_id = ? AND cl.click_id = ?");
        $conn->bind($stmt, 'iii', [$userId, $destinationId, $clickId]);
        $until = null;
        foreach ($conn->fetchAll($stmt) as $row) {
            $order = json_decode((string) $row['summary'], true)['order_id'] ?? null;
            // A summary that names no order may be this one.
            if ($order === null || $order === $eventId) {
                $until = max($until ?? 0, (int) $row['check_at']);
            }
        }

        return $until;
    }

    /** A deleted destination's questions: its credentials are gone, so they cannot be asked. */
    public static function forget(Connection $conn, int $userId, int $destinationId): void
    {
        self::whenMade(static function () use ($conn, $userId, $destinationId): int {
            $stmt = $conn->prepareWrite('DELETE FROM `' . TableRegistry::DESTINATION_VERDICTS . '` WHERE user_id = ? AND destination_id = ?');
            $conn->bind($stmt, 'ii', [$userId, $destinationId]);

            return $conn->executeUpdate($stmt);
        }, 0);
    }

    /**
     * Ask Google about what is due, the longest waiting first: at most
     * $limit requests, none begun after $seconds.
     *
     * @return array{counted: int, retrying: int, failed: int, undecided: int}
     */
    public function checkDue(int $limit, int $seconds = self::RUN_SECONDS, ?int $now = null): array
    {
        $stopAt = microtime(true) + max(1, $seconds);
        $now ??= time();
        $out = ['counted' => 0, 'retrying' => 0, 'failed' => 0, 'undecided' => 0];
        $rows = self::whenMade(function () use ($now, $limit): array {
            $stmt = $this->conn->prepareWrite('SELECT v.delivery_id, v.user_id, v.destination_id, v.request_id, v.accepted_at, v.checks
                FROM `' . TableRegistry::DESTINATION_VERDICTS . '` v WHERE v.check_at <= ? ORDER BY v.check_at LIMIT ?');
            $this->conn->bind($stmt, 'ii', [$now, max(1, $limit)]);

            return $this->conn->fetchAll($stmt);
        }, []);
        $destinations = [];
        /** @var array<string, array{state: string, reason: string, status: int}> $unread destinations Google does not answer for now */
        $unread = [];
        foreach ($rows as $row) {
            if (microtime(true) >= $stopAt) {
                break;
            }
            // Dated on before it is asked, so a second run passes over it and a row that always fails holds up no other.
            $checks = (int) $row['checks'];
            $claim = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_VERDICTS . '` SET checks = ?, check_at = ?
                WHERE delivery_id = ? AND user_id = ? AND request_id = ? AND checks = ?');
            $this->conn->bind($claim, 'iiiisi', [$checks + 1, $now + self::nextWait($checks), (int) $row['delivery_id'], (int) $row['user_id'], (string) $row['request_id'], $checks]);
            if ($this->conn->executeUpdate($claim) !== 1) {
                continue;
            }
            $key = (int) $row['user_id'] . ':' . (int) $row['destination_id'];
            if (!array_key_exists($key, $destinations)) {
                $destinations[$key] = $this->destination((int) $row['user_id'], (int) $row['destination_id']);
            }
            $destination = $destinations[$key];
            $verdict = $unread[$key] ?? ($destination === null
                ? ['state' => GoogleDataManager::UNREAD, 'reason' => 'the destination cannot be read', 'status' => 0]
                : $destination['adapter']->verdict($destination['credentials'], (string) $row['request_id'], $now));
            $done = $this->closeQuestion($row, $verdict, $now);
            if ($done !== null) {
                $out[$done]++;
            }
            if ($verdict['state'] === GoogleDataManager::UNREAD && (in_array($verdict['status'], [0, 401, 403, 429], true) || $verdict['status'] >= 500)) {
                // The destination's connection or its limit, not this request: its other questions are passed over until their next turn.
                $unread[$key] = $verdict;
            }
        }

        return $out;
    }

    /** Seconds from check number $checks to the one after it. */
    private static function nextWait(int $checks): int
    {
        return (int) min(self::LONGEST_WAIT, self::FIRST_CHECK * self::BACKOFF ** min($checks + 1, 10));
    }

    /** @return array{credentials: array<string, mixed>, adapter: GoogleAdsDestination}|null */
    private function destination(int $userId, int $destinationId): ?array
    {
        try {
            $destination = $this->store->forSending($userId, $destinationId);
            $adapter = $destination === null ? null : $this->store->type($destination['type']);
        } catch (QueryException | \mysqli_sql_exception $e) {
            throw $e;
        } catch (DestinationInputException | \RuntimeException | \JsonException $e) {
            error_log('destinations: destination ' . $destinationId . ' cannot be read to ask Google about its conversions: ' . $e->getMessage());

            return null;
        }

        return $adapter instanceof GoogleAdsDestination ? ['credentials' => $destination['credentials'], 'adapter' => $adapter] : null;
    }

    /**
     * Close the question when Google decided, or when it is too old to ask.
     * The delivery is changed only while it is the one that was asked about:
     * still `sent`, under this request.
     *
     * @param array<string, mixed> $row
     * @param array{state: string, reason: string, status: int} $verdict
     * @return 'counted'|'retrying'|'failed'|'undecided'|null null while the question stays open
     */
    private function closeQuestion(array $row, array $verdict, int $now): ?string
    {
        $age = $now - (int) $row['accepted_at'];
        $state = $verdict['state'];
        if (($state === GoogleDataManager::PENDING && $age < self::DECIDED_WITHIN) || ($state === GoogleDataManager::UNREAD && $age < self::ASK_FOR)) {
            return null;
        }

        return $this->conn->transaction(function () use ($row, $verdict, $state, $now): ?string {
            $deliveryId = (int) $row['delivery_id'];
            $userId = (int) $row['user_id'];
            $close = $this->conn->prepareWrite('DELETE FROM `' . TableRegistry::DESTINATION_VERDICTS . '` WHERE delivery_id = ? AND user_id = ? AND request_id = ?');
            $this->conn->bind($close, 'iis', [$deliveryId, $userId, (string) $row['request_id']]);
            if ($this->conn->executeUpdate($close) !== 1) {
                return null;
            }
            $read = $this->conn->prepareWrite('SELECT kind, attempts, last_error, summary FROM `' . TableRegistry::DESTINATION_DELIVERIES
                . "` WHERE delivery_id = ? AND user_id = ? AND status = 'sent' FOR UPDATE");
            $this->conn->bind($read, 'ii', [$deliveryId, $userId]);
            $delivery = $this->conn->fetchOne($read);
            if ($delivery === null) {
                return null;
            }
            // A sale put at 0 goes on saying so.
            $zeroed = str_starts_with((string) $delivery['last_error'], GoogleAdsDestination::VALUE_ZEROED) ? GoogleAdsDestination::VALUE_ZEROED : '';
            $also = static fn (string $reason): string => implode('; ', array_filter([$zeroed, $reason], static fn (string $s): bool => $s !== ''));
            $correction = $delivery['kind'] === DestinationQueue::KIND_CORRECTION;
            if ($state === GoogleDataManager::DUPLICATE && !$correction) {
                // As the Google Ads API's duplicates are logged: Google keeps the conversion it holds, so no correction is sent of it.
                $this->write($deliveryId, $userId, 'sent', GoogleAdsDestination::ALREADY_IN_GOOGLE_ADS . $verdict['reason'], $now, self::flagged($delivery['summary']));

                return 'counted';
            }
            if ($state === GoogleDataManager::COUNTED) {
                $this->write($deliveryId, $userId, 'sent', $also($verdict['reason']), $now);

                return 'counted';
            }
            if ($state === GoogleDataManager::RETRY && (int) $delivery['attempts'] < RetryPolicy::MAX_ATTEMPTS) {
                $this->write($deliveryId, $userId, 'pending', 'Google did not count it yet: ' . $verdict['reason'], $now + GoogleAdsDestination::CLICK_HOLD);

                return 'retrying';
            }
            if ($state === GoogleDataManager::PENDING || $state === GoogleDataManager::UNREAD) {
                $this->write($deliveryId, $userId, 'sent', $also('Google took it but never said whether it counted it'
                    . ($verdict['reason'] !== '' ? ': ' . $verdict['reason'] : '') . '; look for it in Google Ads › Goals › Conversions'), $now);

                return 'undecided';
            }
            $this->write($deliveryId, $userId, 'failed', ($correction ? 'Google did not take the new value: ' : 'Google did not count it: ') . $verdict['reason'], $now);

            return 'failed';
        });
    }

    private function write(int $deliveryId, int $userId, string $status, string $reason, int $next, ?string $summary = null): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES . "` SET status = ?, last_error = ?, next_attempt_at = ?,
            summary = COALESCE(?, summary), sent_at = IF(? = 'sent', sent_at, NULL) WHERE delivery_id = ? AND user_id = ? AND status = 'sent'");
        $this->conn->bind($stmt, 'ssissii', [$status, $reason === '' ? null : mb_strimwidth($reason, 0, 255, '…', 'UTF-8'), $next, $summary, $status, $deliveryId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    /** The delivery's summary, saying Google held the conversion already; null (kept as it is) when it cannot be read or would not fit. */
    private static function flagged(?string $summary): ?string
    {
        $read = json_decode((string) $summary, true);
        if (!is_array($read)) {
            return null;
        }
        $json = json_encode(['already_in_google_ads' => true] + $read, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        return mb_strlen($json, 'UTF-8') <= 1000 ? $json : null;
    }

    /**
     * $work, or $before while the upgrade has not made the table.
     *
     * @template T
     * @param callable(): T $work
     * @param T $before
     * @return T
     */
    private static function whenMade(callable $work, mixed $before): mixed
    {
        try {
            return $work();
        } catch (\Throwable $e) {
            if (Connection::isMysqlError($e, 1146, "doesn't exist")) {
                return $before;
            }
            throw $e;
        }
    }
}
