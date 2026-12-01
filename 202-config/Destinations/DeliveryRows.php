<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Notifications\NotificationOutbox;

/**
 * The one writer of 202_destination_deliveries (DeliveryRowsWrittenOnlyByTheOwnerTest).
 *
 * Every statement that changes a row's status names the states it may leave
 * in its own WHERE (DeliveryStatus::next()), so a row someone else moved
 * first is left as they left it and the caller is told (false, or 0 rows).
 *
 * A sender holds a row by its claim: a token the claim writes (claim_token)
 * and every write of that send's answer names, and clears. What it writes
 * when the send did not deliver is refused once the claim is no longer the
 * row's (a later run claimed it, the operator put it back, or it left
 * pending). A send that delivered is recorded from any state but sent: the
 * platform has it. A row with a token is one whose send is out (or whose
 * worker died in it): nothing but its answer and the next claim touches its
 * due time.
 */
final class DeliveryRows
{
    public const DESTINATION_DELETED = 'the destination was deleted before this was sent';

    /** Back to the queue as a new row is: every try, due now, nothing said of the last send. */
    private const REQUEUE = ' SET status = ?, attempts = 0, next_attempt_at = ?, last_status_code = NULL, last_error = NULL, sent_at = NULL, claim_token = NULL';

    public function __construct(private readonly Connection $conn)
    {
    }

    /** Queue a conversion for a destination, once: 1 when it was queued, 0 when it already was. */
    public function queue(int $userId, int $destinationId, int $convId, int $now): int
    {
        // ON DUPLICATE KEY, not IGNORE: a replayed conversion queues once, and nothing is truncated in silence.
        $stmt = $this->conn->prepareWrite('INSERT INTO `' . TableRegistry::DESTINATION_DELIVERIES
            . '` (user_id, destination_id, conv_id, kind, status, attempts, next_attempt_at, created_at) VALUES (?, ?, ?, ?, ?, 0, ?, ?)
             ON DUPLICATE KEY UPDATE delivery_id = delivery_id');
        $this->conn->bind($stmt, 'iiissii', [$userId, $destinationId, $convId, DestinationQueue::KIND_CONVERSION, DeliveryStatus::Pending->value, $now, $now]);

        return $this->conn->executeUpdate($stmt);
    }

    /**
     * Log a test send as it ended. Returns its delivery id.
     *
     * @param array<string, mixed> $summary
     */
    public function logTest(int $userId, int $destinationId, SendResult $result, array $summary, int $now): int
    {
        $stmt = $this->conn->prepareWrite('INSERT INTO `' . TableRegistry::DESTINATION_DELIVERIES
            . '` (user_id, destination_id, conv_id, kind, status, attempts, next_attempt_at, last_status_code, last_error, summary, created_at, sent_at)
             VALUES (?, ?, NULL, ?, ?, 1, ?, ?, ?, ?, ?, ?)');
        $status = $result->delivered ? DeliveryStatus::Sent : DeliveryStatus::Failed;
        $this->conn->bind($stmt, 'iissiissii', [$userId, $destinationId, DestinationQueue::KIND_TEST, $status->value, $now,
            $result->status, self::clip($result->reason), self::summaryJson($summary), $now,
            $status === DeliveryStatus::Sent ? $now : null]);

        return $this->conn->executeInsert($stmt);
    }

    /**
     * Take a pending row that is due for one try: its try counted, and not
     * due again before the try's backoff. $attempts is the count the caller
     * read; null when the row has moved on since. Due is asked here too: a
     * wait gives its try back, which is the count another run may have read.
     * Returns the claim's token, which the send's answer names.
     */
    public function claim(int $userId, int $deliveryId, int $attempts, int $now): ?int
    {
        $token = random_int(1, PHP_INT_MAX);
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . '` SET attempts = ?, next_attempt_at = ?, claim_token = ? WHERE delivery_id = ? AND user_id = ? AND status = ? AND attempts = ? AND next_attempt_at <= ?');
        $this->conn->bind($stmt, 'iiiiisii', [$attempts + 1, $now + NotificationOutbox::backoff($attempts + 1), $token, $deliveryId, $userId, DeliveryStatus::Pending->value, $attempts, $now]);

        return $this->conn->executeUpdate($stmt) === 1 ? $token : null;
    }

    /** A claimed row that waits: its try given back, due again at $until. $claim is the claim's token. */
    public function wait(int $userId, int $deliveryId, int $claim, SendResult $result, int $until): bool
    {
        // attempts >= 1 always holds under a token (only a claim sets one, and it counts a try); asked so an unsigned column is never driven below 0.
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . '` SET attempts = attempts - 1, next_attempt_at = ?, last_status_code = ?, last_error = ?, summary = COALESCE(?, summary), claim_token = NULL
             WHERE delivery_id = ? AND user_id = ? AND status = ? AND claim_token = ? AND attempts >= 1');
        $this->conn->bind($stmt, 'iissiisi', [$until, $result->status, $result->reason === '' ? null : self::clip($result->reason),
            self::summaryJson($result->summary), $deliveryId, $userId, DeliveryStatus::Pending->value, $claim]);

        return $this->conn->executeUpdate($stmt) === 1;
    }

    /**
     * A claimed row whose try did not deliver and is tried again at the
     * claim's backoff: it stays pending and says why. $claim is the claim's
     * token; false when it is no longer the row's.
     *
     * @param array<string, mixed>|null $summary
     */
    public function retryLater(int $userId, int $deliveryId, int $claim, ?int $code, string $reason, ?array $summary): bool
    {
        // The token is cleared, so the write always changes the row it matched: 1 is "written", 0 "not this claim's".
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . '` SET last_status_code = ?, last_error = ?, summary = COALESCE(?, summary), sent_at = NULL, claim_token = NULL
             WHERE delivery_id = ? AND user_id = ? AND status = ? AND claim_token = ?');
        $this->conn->bind($stmt, 'issiisi', [$code, $reason === '' ? null : self::clip($reason), self::summaryJson($summary ?? []),
            $deliveryId, $userId, DeliveryStatus::Pending->value, $claim]);

        return $this->conn->executeUpdate($stmt) === 1;
    }

    /**
     * Move a row to $to: where a send ended, or a cancel. False when the row
     * may not make the move from where it is now, or (a send that did not
     * deliver) $claimed is no longer its claim; it is left as it is.
     *
     * @param int|null $claim the token of the caller's claim; null when it claimed nothing
     * @param array<string, mixed>|null $summary
     */
    public function finish(int $userId, int $deliveryId, DeliveryStatus $to, ?int $claim, ?int $code, string $reason, ?array $summary, int $now): bool
    {
        if ($to === DeliveryStatus::Pending) {
            throw new \LogicException('A delivery is put back in the queue by resend(), not finish().');
        }
        $from = DeliveryStatus::whereMayMoveTo($to, 'status');
        $byClaim = $claim !== null && $to !== DeliveryStatus::Sent;
        // A move ends whatever claim the row had: the row is no longer waiting, and its token names nothing.
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . '` SET status = ?, last_status_code = ?, last_error = ?, summary = COALESCE(?, summary), sent_at = ?, claim_token = NULL
             WHERE delivery_id = ? AND user_id = ? AND ' . $from['sql'] . ($byClaim ? ' AND claim_token = ?' : ''));
        $this->conn->bind($stmt, 'sissiii' . $from['types'] . ($byClaim ? 'i' : ''), [$to->value, $code, $reason === '' ? null : self::clip($reason),
            self::summaryJson($summary ?? []), $to === DeliveryStatus::Sent ? $now : null, $deliveryId, $userId, ...$from['binds'], ...($byClaim ? [$claim] : [])]);

        return $this->conn->executeUpdate($stmt) === 1;
    }

    /** Put one of a destination's conversions back in the queue with all its tries. Returns how many (0 or 1). */
    public function resendOne(int $userId, int $destinationId, int $deliveryId, int $now): int
    {
        $from = DeliveryStatus::whereMayMoveTo(DeliveryStatus::Pending, 'status');
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES . '`' . self::REQUEUE
            . ' WHERE user_id = ? AND destination_id = ? AND kind = ? AND ' . $from['sql'] . ' AND delivery_id = ?');
        $this->conn->bind($stmt, 'siiis' . $from['types'] . 'i', [DeliveryStatus::Pending->value, $now, $userId, $destinationId,
            DestinationQueue::KIND_CONVERSION, ...$from['binds'], $deliveryId]);

        return $this->conn->executeUpdate($stmt);
    }

    /** Put a destination's conversions in $from, made since $since, back in the queue: at most $limit, oldest first. */
    public function resendAll(int $userId, int $destinationId, DeliveryStatus $from, int $since, int $limit, int $now): int
    {
        $from->moveTo(DeliveryStatus::Pending);
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES . '`' . self::REQUEUE
            . ' WHERE user_id = ? AND destination_id = ? AND kind = ? AND status = ? AND created_at >= ? ORDER BY delivery_id LIMIT ' . max(1, $limit));
        $this->conn->bind($stmt, 'siiissi', [DeliveryStatus::Pending->value, $now, $userId, $destinationId, DestinationQueue::KIND_CONVERSION, $from->value, $since]);

        return $this->conn->executeUpdate($stmt);
    }

    /** Put the account's conversions withheld for $reason back in the queue. Returns how many. */
    public function release(int $userId, WithheldFor $reason, int $now): int
    {
        DeliveryStatus::Withheld->moveTo(DeliveryStatus::Pending);
        // The reason is the row's last_error, whole: the column that says why a row is where it is.
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES . '`' . self::REQUEUE
            . ' WHERE user_id = ? AND kind = ? AND status = ? AND last_error = ?');
        $this->conn->bind($stmt, 'siisss', [DeliveryStatus::Pending->value, $now, $userId, DestinationQueue::KIND_CONVERSION, DeliveryStatus::Withheld->value, $reason->value]);

        return $this->conn->executeUpdate($stmt);
    }

    /** Cancel what a deleted destination had queued and not sent, in the delete's transaction. Returns how many. */
    public function cancelForDeletedDestination(int $userId, int $destinationId): int
    {
        $from = DeliveryStatus::whereMayMoveTo(DeliveryStatus::Cancelled, 'status');
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . '` SET status = ?, last_error = ?, claim_token = NULL WHERE destination_id = ? AND user_id = ? AND ' . $from['sql']);
        $this->conn->bind($stmt, 'ssii' . $from['types'], [DeliveryStatus::Cancelled->value, self::DESTINATION_DELETED, $destinationId, $userId, ...$from['binds']]);

        return $this->conn->executeUpdate($stmt);
    }

    /**
     * Every waiting conversion of a destination that waits for its operator
     * (a send answered SendResult::FOR_OPERATOR): held until $until and
     * marked with that answer, so makeDue() finds it. A row due later than
     * $until, or whose send is out, is left as it is.
     */
    public function holdUntil(int $userId, int $destinationId, int $until, ?int $code, string $reason): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . '` SET next_attempt_at = ?, last_status_code = ?, last_error = ?
             WHERE destination_id = ? AND user_id = ? AND status = ? AND kind = ? AND claim_token IS NULL AND next_attempt_at < ?');
        $this->conn->bind($stmt, 'iisiissi', [$until, $code, self::clip($reason), $destinationId, $userId, DeliveryStatus::Pending->value, DestinationQueue::KIND_CONVERSION, $until]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * A destination's conversions withheld waiting for its operator are due
     * now: only those (their reason begins SendResult::FOR_OPERATOR), and
     * none whose send is out. A row backing off after a send keeps its time.
     */
    public function makeDue(int $userId, int $destinationId, int $now): void
    {
        // FOR_OPERATOR holds no LIKE wildcard; the column's collation reads it as waiting() does.
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . '` SET next_attempt_at = ? WHERE destination_id = ? AND user_id = ? AND status = ? AND kind = ? AND next_attempt_at > ?
             AND claim_token IS NULL AND last_error LIKE ?');
        $this->conn->bind($stmt, 'iiissis', [$now, $destinationId, $userId, DeliveryStatus::Pending->value, DestinationQueue::KIND_CONVERSION, $now, SendResult::FOR_OPERATOR . '%']);
        $this->conn->executeUpdate($stmt);
    }

    /** @param array<string, mixed> $summary */
    private static function summaryJson(array $summary): ?string
    {
        if ($summary === []) {
            return null;
        }
        $json = json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        // A summary too long for its column is dropped whole, never cut into invalid JSON.
        return strlen($json) <= 1000 ? $json : null;
    }

    /** A reason cut to last_error's width (VARCHAR(255)). */
    public static function clip(string $text): string
    {
        return mb_strimwidth($text, 0, 255, '…', 'UTF-8');
    }
}
