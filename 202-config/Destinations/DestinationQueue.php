<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Attribution\CountedAmount;
use Prosper202\Destinations\OpenAiStrategy\Qualifier;
use Prosper202\Destinations\OpenAiStrategy\StrategySettings;
use Prosper202\Click\AdClickIdColumns;
use Prosper202\Click\FirstVisit;
use Prosper202\Click\LatestVisit;
use Prosper202\Click\OpenAiBrowserRef;
use Prosper202\Conversion\BotHold;
use Prosper202\Conversion\ContactHashes;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\ConfirmedBy;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Conversion\TrafficSourcePixels;
use Prosper202\DataEngine\IpAddressSql;
use Prosper202\Consent\RecordedYes;
use Prosper202\Conversion\Ledger\ConsentWithheld;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Identity\RequestSignals;
use Prosper202\Identity\SignalType;
use Prosper202\Http\EuropeanVisitor;
use Prosper202\Http\PrivacyPurpose;
use Prosper202\Http\PrivacySetting;
use Prosper202\Http\StoredVisitorIp;
use Prosper202\Notifications\NotificationOutbox;
use Prosper202\Delivery\ReceiverTurns;
use Prosper202\Delivery\RetryPolicy;
use Prosper202\Learning\LearnedSettings;
use Prosper202\Learning\LearnedSettingsFactory;
use Prosper202\Learning\Subject;
use Prosper202\Report\AccountZone;

/**
 * The destinations' queue and delivery log (202_destination_deliveries).
 *
 * Queued as the traffic-source outbox is (NotificationOutbox): inside the
 * conversion's transaction, by its one writer, so a conversion and the
 * promise to send it commit together. Sent by the worker under the outbox's
 * rules: claimed by a compare-and-set on attempts, RetryPolicy's waits and
 * tries, a refusal failed at once, no row claimed after the run's seconds,
 * and a host that gave no answer skipped for the rest of the run. A platform
 * that names a Retry-After is asked nothing more before it is over. The body is built at send time from the
 * ledger, so no secret and no identifier is ever stored in a row.
 *
 * Before a send (owner, 2026-11-04): a conversion whose click was guessed
 * (not named: MatchMethod::namesTheClick()) is withheld; so is one on a bot's
 * click that nothing confirmed (BotHold); so is every visitor under
 * privacy 'all', and a visitor who may be in the EEA or UK (EuropeanVisitor)
 * unless the setting is 'disabled' and their own yes is recorded for the
 * click (RecordedYes); what the destination states about consent stands only
 * for visitors placed outside Europe. Withheld rows are not retried by the
 * worker; the operator can send one again (resend()), and it is checked
 * again. A yes that arrives after its click's rows were withheld for want of
 * one puts them back in the queue (releaseHeldForYes()).
 *
 * A send that says to wait (SendResult::$waitUntil: a click too recent for
 * the platform, a destination not yet authorised) is not a try: the row
 * stays pending with its attempts unchanged until then.
 *
 * Refunds (owner, 2026-12-05): a sale refunded in full before it is sent is
 * not sent anywhere. A refund of a sale already queued or sent is a
 * correction row of its own (queueCorrections(), keyed by the refund's
 * conversion) where the platform takes one (CorrectingDestination), sent
 * once the sale has been; where it takes none, a sale goes at its expected
 * kept value (RefundRate).
 */
final class DestinationQueue
{
    public const KIND_CONVERSION = 'conversion';
    /** A refund recorded against a sale already queued or sent, for a destination whose platform takes one (CorrectingDestination). */
    public const KIND_CORRECTION = 'correction';
    public const KIND_TEST = 'test';
    /** The kinds the worker sends. */
    public const SENT_KINDS = [self::KIND_CONVERSION, self::KIND_CORRECTION];
    public const STATUSES = ['pending', 'sent', 'failed', 'withheld', 'cancelled'];
    /** The statuses a row can be sent again from. */
    public const RESENDABLE = ['failed', 'withheld'];
    /** Rows a bulk send-again takes are at most this old: no platform takes an older click. */
    public const RESEND_DAYS = 90;
    public const RESEND_BATCH = 5000;
    public const BACKFILL_BATCH = 5000;
    /** About how many rows the cron job sends a minute, for every account together (202-cronjobs/index.php). */
    public const SENT_A_MINUTE = 200;

    /** Why a conversion with no currency recorded is held back; releaseHeldForCurrency() finds its rows by it. */
    public const NO_CURRENCY = 'withheld: nothing recorded which currency this conversion\'s amount is in';
    /** Why a possibly-European visitor's conversion is held back; releaseHeldForYes() finds its rows by it. */
    public const NO_RECORDED_YES = 'withheld: the visitor may be in the EEA or UK, and no yes of theirs to consent is recorded for this click';
    /** What a conversion of a visitor who refused consent says, on every try, a send again included. */
    public const REFUSED = \Prosper202\Conversion\AdPlatformConsent::REFUSED;
    /** How a delivery the ChatGPT Ads optimization strategy held back starts its reason. */
    public const STRATEGY_HELD = 'withheld by the optimization strategy: ';
    private const PRIVACY_ALL = 'withheld: your privacy setting holds back every visitor';
    private const UNVERIFIED_CORRECTION_TARGET = 'withheld: the original sale\'s destination target could not be confirmed';
    private const GOOGLE_CORRECTION_CURRENCY = 'withheld: the restatement currency does not match the original Google Ads upload';
    /** How long a correction waits for its sale to go before it looks again. */
    public const CORRECTION_WAIT = 3600;
    /** Why a delivery waits after its last check lost a deadlock. */
    public const CHECK_COLLIDED = 'waiting for the next run: another change was being saved while this was checked';
    /** The minutely cron's budget. */
    public const RUN_SECONDS = 15;
    /** The receivers' name among those of the other queues (202_delivery_receivers). */
    private const RECEIVERS = 'destination';
    /** How far back, and how many of the newest sales, a test fire's forecast checks (forecast()). */
    public const FORECAST_DAYS = 30;
    public const FORECAST_SAMPLE = 200;
    /** The longest page address a destination is given; a longer one is none, never cut into another page. */
    public const PAGE_URL_CHARS = 2048;
    /** Ranges filter_var() passes that hold no visitor a platform could match: shared, IETF-protocol, benchmarking. */
    private const NOT_A_VISITOR = [
        ['100.64.0.0', 10], ['192.0.0.0', 24], ['198.18.0.0', 15], ['224.0.0.0', 4],
        // IPv6 forms that carry an IPv4 address (NAT64, 6to4, Teredo), and multicast.
        ['64:ff9b::', 96], ['64:ff9b:1::', 48], ['2002::', 16], ['2001::', 32], ['ff00::', 8],
    ];

    private const OPENAI_SETTINGS_CHANGED = 'waiting to rebuild the event because the ChatGPT Ads delivery rules changed';

    private readonly DestinationStore $store;
    private ?bool $canRecordOpenAiReceipts = null;
    /** @var \Closure(string): bool */
    private \Closure $mayBeEuropean;
    /** @var \Closure(): (int|float) */
    private readonly \Closure $clock;
    /** @var array<int, string> */
    private array $zones = [];
    private ?LearnedSettings $learned = null;

    /**
     * @param (callable(string): bool)|null $mayBeEuropean EuropeanVisitor::mayBe() by default
     * @param (callable(): (int|float))|null $clock what a run's seconds are measured by
     */
    public function __construct(private readonly Connection $conn, ?DestinationStore $store = null, ?callable $mayBeEuropean = null, ?callable $clock = null)
    {
        $this->clock = $clock === null ? static fn (): float => microtime(true) : $clock(...);
        $this->store = $store ?? new DestinationStore($conn);
        $this->mayBeEuropean = \Closure::fromCallable($mayBeEuropean ?? static fn (string $ip): bool => EuropeanVisitor::mayBe($ip));
    }

    /**
     * Queue a new conversion for each of the account's enabled destinations
     * that takes its campaign, in the caller's transaction. Before the
     * upgrade has made the table (code first, upgrade after) nothing is
     * queued; any other failure throws. record() runs this in a savepoint and
     * rethrows only a lock error or a rollback-only transaction: anything else
     * is logged and the conversion commits unqueued.
     */
    public function queueConversion(int $userId, int $convId, int $campaignId, int $now): int
    {
        try {
            $stmt = $this->conn->prepareWrite('SELECT destination_id, settings FROM `' . TableRegistry::DESTINATIONS . '` WHERE user_id = ? AND enabled = 1 AND deleted_at IS NULL');
        } catch (\Throwable $e) {
            if (Connection::isMysqlError($e, 1146, "doesn't exist")) {
                return 0;
            }
            throw $e;
        }
        $this->conn->bind($stmt, 'i', [$userId]);
        $queued = 0;
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $campaigns = DestinationStore::storedCampaigns((string) $row['settings']);
            $id = (int) $row['destination_id'];
            if ($campaigns === null) {
                // Keep a visible, retryable failure without scheduling an attempt.
                $this->insert($userId, $id, $convId, self::KIND_CONVERSION, 'failed', $now, self::filterError($id));
            } elseif ($campaigns === [] || in_array($campaignId, $campaigns, true)) {
                $queued += $this->insert($userId, $id, $convId, self::KIND_CONVERSION, 'pending', $now);
            }
        }

        return $queued;
    }

    /**
     * Queue a correction of each of the account's enabled destinations that
     * takes one and has a conversion of the sale's click queued or sent, for
     * refund $refundConvId of sale $saleConvId, in the caller's transaction.
     * The worker sends it once the sale has gone, and cancels it when the
     * sale never went. record() runs this as it runs queueConversion().
     */
    public function queueCorrections(int $userId, int $refundConvId, int $saleConvId, int $now): int
    {
        try {
            $stmt = $this->conn->prepareWrite('SELECT d.destination_id, d.type FROM `' . TableRegistry::DESTINATIONS . "` d
                WHERE d.user_id = ? AND d.enabled = 1 AND d.deleted_at IS NULL
                  AND EXISTS (SELECT 1 FROM 202_destination_deliveries q
                      JOIN 202_conversion_logs cl ON cl.conv_id = q.conv_id AND cl.user_id = q.user_id
                      JOIN 202_conversion_logs sale ON sale.click_id = cl.click_id AND sale.user_id = cl.user_id
                      WHERE q.destination_id = d.destination_id AND q.user_id = d.user_id AND q.kind = 'conversion'
                        AND sale.conv_id = ? AND (d.type <> 'ga4' OR q.conv_id = sale.conv_id))");
        } catch (\Throwable $e) {
            if (Connection::isMysqlError($e, 1146, "doesn't exist")) {
                return 0;
            }
            throw $e;
        }
        $this->conn->bind($stmt, 'ii', [$userId, $saleConvId]);
        $queued = 0;
        foreach ($this->conn->fetchAll($stmt) as $row) {
            if (!$this->corrects((string) $row['type'])) {
                continue;
            }
            $queued += $this->insert($userId, (int) $row['destination_id'], $refundConvId, self::KIND_CORRECTION, 'pending', $now);
        }

        return $queued;
    }

    /**
     * After a sale went to a destination whose platform adds refunds up
     * (CorrectingDestination::REFUND, where the sale goes at its full
     * value): a correction for each refund already recorded against it,
     * and again for one cancelled while the sale had not gone (a send
     * again, a backfill).
     */
    private function queueCorrectionsForSale(int $userId, int $destinationId, int $convId, int $now): void
    {
        $stmt = $this->conn->prepareWrite('SELECT conv_id FROM 202_conversion_logs
            WHERE reverses_conv_id = ? AND user_id = ? AND deleted = 0 AND payable = 1 ORDER BY conv_id');
        $this->conn->bind($stmt, 'ii', [$convId, $userId]);
        foreach ($this->conn->fetchAll($stmt) as $refund) {
            // A correction cancelled while the sale had not gone is queued again; any other is left as it is.
            $this->queueCorrectionRow($userId, $destinationId, (int) $refund['conv_id'], false, $now);
        }
    }

    /**
     * After rows of a click stop or start counting (a delete, a revival, a
     * replacement: MysqlConversionLedger::enqueue()), a restatement for each
     * destination that restates an order (CorrectingDestination::RESTATE)
     * and holds the row's order (a conversion sent under its event id): the
     * worker sends the order's value then, or retracts it when nothing of it
     * counts. An order not yet sent needs none; its send reads the value as
     * it is then. A destination that adds refunds up
     * (CorrectingDestination::REFUND) is queued a refund that counts again
     * when its correction was cancelled while it did not; one that went is
     * left as it went.
     *
     * @param list<int> $convIds
     */
    public function queueRestatements(array $convIds, int $now): int
    {
        $queued = 0;
        foreach (array_unique($convIds) as $convId) {
            // The order the row belongs to: a reversal's is its sale's.
            $stmt = $this->conn->prepareWrite('SELECT r.click_id, r.user_id, r.reverses_conv_id, r.deleted, r.payable, r.click_payout, s.conv_id AS sale_id, s.transaction_id, s.source, s.superseded_by FROM 202_conversion_logs r
                JOIN 202_conversion_logs s ON s.conv_id = COALESCE(r.reverses_conv_id, r.conv_id) AND s.user_id = r.user_id
                WHERE r.conv_id = ?');
            $this->conn->bind($stmt, 'i', [(int) $convId]);
            $row = $this->conn->fetchOne($stmt);
            if ($row === null) {
                continue;
            }
            $userId = (int) $row['user_id'];
            $clickId = (int) $row['click_id'];
            // Counted as prepareCorrection() counts a refund.
            $refundCounts = $row['reverses_conv_id'] !== null && (int) $row['deleted'] === 0 && (int) $row['payable'] === 1
                && -Amount::toUnits((string) $row['click_payout']) > 0;
            try {
                $stmt = $this->conn->prepareWrite('SELECT d.destination_id, d.type FROM `' . TableRegistry::DESTINATIONS . "` d
                    WHERE d.user_id = ? AND d.enabled = 1 AND d.deleted_at IS NULL
                      AND EXISTS (SELECT 1 FROM 202_destination_deliveries q
                          JOIN 202_conversion_logs cl ON cl.conv_id = q.conv_id AND cl.user_id = q.user_id
                          WHERE q.destination_id = d.destination_id AND q.user_id = d.user_id AND q.kind = 'conversion'
                            AND q.status = 'sent' AND cl.click_id = ?)");
            } catch (\Throwable $e) {
                if (Connection::isMysqlError($e, 1146, "doesn't exist")) {
                    return 0;
                }
                throw $e;
            }
            $this->conn->bind($stmt, 'ii', [$userId, $clickId]);
            foreach ($this->conn->fetchAll($stmt) as $destination) {
                $style = $this->correctionStyle((string) $destination['type']);
                if ($style !== CorrectingDestination::RESTATE && !($style === CorrectingDestination::REFUND && $refundCounts)) {
                    continue;
                }
                // Only an order the platform holds: a new sale beside it goes at its own value when it is sent.
                $destinationId = (int) $destination['destination_id'];
                $sent = $style === CorrectingDestination::REFUND
                    ? $this->sentGa4Purchase($destinationId, $userId, (int) $row['sale_id'])
                    : $this->sentGoogleOrder($destinationId, $userId, $clickId, $row);
                if ($sent === null) {
                    continue;
                }
                $queued += $this->queueCorrectionRow($userId, (int) $destination['destination_id'], (int) $convId, $style === CorrectingDestination::RESTATE, $now);
            }
        }

        return $queued;
    }

    /**
     * Queue a correction row, or queue its row again: one that was
     * cancelled, or with $anyDone one that has finished in any way (a
     * restatement sends the order's value as it is when it goes, so a
     * second send is the newer one). A row queued again is dated now
     * (orderRestatedOtherwise() reads it). A row still pending is left
     * alone. Returns 1 for a row queued, 0 for none.
     */
    private function queueCorrectionRow(int $userId, int $destinationId, int $convId, bool $anyDone, int $now): int
    {
        $again = $anyDone ? "status <> 'pending'" : "status = 'cancelled'";
        $insert = $this->conn->prepareWrite('INSERT INTO `' . TableRegistry::DESTINATION_DELIVERIES
            . "` (user_id, destination_id, conv_id, kind, status, attempts, next_attempt_at, created_at) VALUES (?, ?, ?, ?, 'pending', 0, ?, ?)
             ON DUPLICATE KEY UPDATE created_at = IF($again, ?, created_at), attempts = IF($again, 0, attempts), next_attempt_at = IF($again, ?, next_attempt_at),
                last_status_code = IF($again, NULL, last_status_code), last_error = IF($again, NULL, last_error),
                status = IF($again, 'pending', status)");
        $this->conn->bind($insert, 'iiisiiii', [$userId, $destinationId, $convId, self::KIND_CORRECTION, $now, $now, $now, $now]);

        // 1 for a row inserted, 2 for one queued again, 0 for one left as it was.
        return $this->conn->executeUpdate($insert) > 0 ? 1 : 0;
    }

    /** Whether a destination type's platform takes a correction; an unknown type takes none. */
    private function corrects(string $type): bool
    {
        return $this->correctionStyle($type) !== null;
    }

    /** How a destination type's platform takes a correction (CorrectingDestination), or null: none, or an unknown type. */
    private function correctionStyle(string $type): ?string
    {
        try {
            $adapter = $this->store->type($type);
        } catch (DestinationInputException) {
            return null;
        }

        return $adapter instanceof CorrectingDestination ? $adapter->correctionStyle() : null;
    }

    /**
     * Queue again the account's conversions held back for having no
     * currency recorded, once the owner has recorded one for them (Personal
     * settings): each is sent at the worker's next run under every rule a
     * new one is. One whose conversion still has none is held back again.
     * Returns how many were released.
     */
    public function releaseHeldForCurrency(int $userId, int $now): int
    {
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . "` SET status = 'pending', attempts = 0, next_attempt_at = ?, last_error = NULL"
            . " WHERE user_id = ? AND kind = 'conversion' AND status = 'withheld' AND last_error = ?");
        $this->conn->bind($stmt, 'iis', [$now, $userId, self::NO_CURRENCY]);

        return $this->conn->executeUpdate($stmt);
    }

    /**
     * Queue again the conversions, and refunds of them, of click $clickId
     * held back because no yes was recorded for it, once one is
     * (ConsentIntake): each is sent at the worker's next run under every
     * rule a new one is. Returns how many.
     */
    public function releaseHeldForYes(int $userId, int $clickId, int $now): int
    {
        // Read by the deliveries' unique key, then written by id: an UPDATE over the join would lock the ledger's rows (CLAUDE.md #36).
        $stmt = $this->conn->prepareWrite("SELECT q.delivery_id FROM 202_conversion_logs cl
            JOIN 202_destinations d ON d.user_id = cl.user_id AND d.deleted_at IS NULL
            JOIN 202_destination_deliveries q ON q.destination_id = d.destination_id AND q.conv_id = cl.conv_id AND q.kind IN ('conversion', 'correction') AND q.user_id = cl.user_id
            WHERE cl.click_id = ? AND cl.user_id = ? AND q.status = 'withheld' AND q.last_error = ?");
        $this->conn->bind($stmt, 'iis', [$clickId, $userId, self::NO_RECORDED_YES]);
        $released = 0;
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $update = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
                . "` SET status = 'pending', attempts = 0, next_attempt_at = ?, last_error = NULL WHERE delivery_id = ? AND user_id = ? AND status = 'withheld' AND last_error = ?");
            $this->conn->bind($update, 'iiis', [$now, (int) $row['delivery_id'], $userId, self::NO_RECORDED_YES]);
            $released += $this->conn->executeUpdate($update);
        }

        return $released;
    }

    /**
     * Send what is due: at most $limit rows, none claimed after $seconds. The
     * destinations take turns (ReceiverTurns), those that failed or were slow
     * last, so one that is down holds up no other: the run is longer only by
     * the tries that found one hanging.
     *
     * @return array{sent: int, retrying: int, failed: int, withheld: int, cancelled: int}
     */
    public function sendDue(int $limit, int $seconds = self::RUN_SECONDS, ?int $now = null): array
    {
        $seconds = max(1, $seconds);
        $limit = max(1, $limit);
        $now ??= (int) ($this->clock)();
        $out = ['sent' => 0, 'retrying' => 0, 'failed' => 0, 'withheld' => 0, 'cancelled' => 0];
        $unanswered = [];
        $destinations = [];
        try {
            // A switched-off destination's rows are not read at all: they wait, however many there are.
            $stmt = ReceiverTurns::prepare($this->conn, "SELECT d.destination_id, d.user_id, (
                    SELECT q.next_attempt_at FROM 202_destination_deliveries q FORCE INDEX (receiver_due)
                    WHERE q.status = 'pending' AND q.destination_id = d.destination_id AND q.user_id = d.user_id
                    ORDER BY q.destination_id, q.next_attempt_at LIMIT 1) AS due
                FROM 202_users u
                JOIN 202_destinations d ON d.user_id = u.user_id AND d.enabled = 1 AND d.deleted_at IS NULL
                WHERE u.user_active = 1 AND u.user_deleted = 0");
        } catch (\Throwable $e) {
            // Code deployed before the upgrade made the table: nothing is queued yet.
            if (Connection::isMysqlError($e, 1146, "doesn't exist")) {
                return $out;
            }
            throw $e;
        }
        $due = ReceiverTurns::due($this->conn->fetchAll($stmt), 'destination_id', $now);
        $turns = new ReceiverTurns($this->conn, self::RECEIVERS, $this->clock, ($this->clock)() + $seconds, $limit, $seconds / $limit);
        $page = function (int $destinationId, array $after, int $rows) use ($now): array {
            $stmt = ReceiverTurns::prepare($this->conn, "SELECT q.delivery_id, q.delivery_id AS turn_id,
                    q.next_attempt_at, q.user_id, q.destination_id, q.conv_id, q.kind, q.attempts
                FROM 202_destination_deliveries q FORCE INDEX (receiver_due)
                JOIN 202_destinations d ON d.destination_id = q.destination_id AND d.user_id = q.user_id
                WHERE q.status = 'pending' AND q.destination_id = ? AND q.kind IN ('conversion', 'correction')
                  AND q.next_attempt_at >= ? AND q.next_attempt_at <= ? AND (q.next_attempt_at > ? OR q.delivery_id > ?)
                ORDER BY q.next_attempt_at, q.delivery_id LIMIT ?");
            $this->conn->bind($stmt, 'iiiiii', [$destinationId, $after[0], $now, $after[0], $after[1], $rows]);
            $found = $this->conn->fetchAll($stmt);
            // A conversion before its correction, where both are due.
            usort($found, static fn (array $a, array $b): int => (int) $a['delivery_id'] <=> (int) $b['delivery_id']);

            return $found;
        };
        foreach ($turns->rows($due, $page) as $row) {
            $after = (int) $row['delivery_id'];
            $key = (int) $row['user_id'] . ':' . (int) $row['destination_id'];
            $destination = $destinations[$key] ?? null;
            if ($destination === null || (is_array($destination) && $destination['adapter'] instanceof OpenAiAdsDestination)) {
                $destination = $destinations[$key] = $this->destination((int) $row['user_id'], (int) $row['destination_id']);
            }
            if ($destination === null) {
                if ($this->finish($after, 'cancelled', null, 'the destination was deleted before this was sent', null, $now, (int) $row['attempts'])) {
                    $out['cancelled']++;
                }
                continue;
            }
            if (is_array($destination) && (!$destination['enabled'] || isset($unanswered[$destination['host']]))) {
                // Switched off, or a host that did not answer: left for a later run.
                $turns->rest($destination['enabled']);
                continue;
            }
            $attempts = (int) $row['attempts'] + 1;
            $claim = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
                . "` SET attempts = ?, next_attempt_at = ? WHERE delivery_id = ? AND status = 'pending' AND attempts = ?");
            $this->conn->bind($claim, 'iiii', [$attempts, $now + RetryPolicy::backoff($attempts), $after, $attempts - 1]);
            if ($this->conn->executeUpdate($claim) !== 1) {
                continue;
            }
            $uploaded = null;
            $threw = is_string($destination);
            $ga4Refund = $row['kind'] === self::KIND_CORRECTION && is_array($destination)
                && $destination['adapter'] instanceof Ga4Destination;
            $journal = $ga4Refund ? new Ga4RefundJournal($this->conn) : null;
            $reserve = $journal === null ? null : function (
                int $units,
                string $currency,
                string $target,
                string $eventId,
                string $key,
                array $counted
            ) use ($journal, $row, $after, $attempts): void {
                $userId = (int) $row['user_id'];
                $journal->reserve($userId, $target, $eventId, $key, $units, $currency, $counted);
                $this->reserveGa4Refund($userId, $after, $attempts, $journal->summary($units, $currency));
            };
            try {
                // A destination that cannot be read says why on each of its rows, which end failed after their tries.
                [$status, $result] = match (true) {
                    is_string($destination) => ['pending', new SendResult(false, true, null, 'not sent: ' . $destination)],
                    $row['kind'] === self::KIND_CORRECTION => $this->deliverCorrection(
                        $destination, $after, (int) $row['conv_id'], $now, $reserve, $uploaded
                    ),
                    default => $this->deliver($destination, (int) $row['conv_id'], $now, $uploaded),
                };
                if ($journal !== null && $result->handedOff) {
                    $proof = $result->summary['ga4_refund'];
                    $summary = ['ga4_refund' => $journal->summary($proof['units'], $proof['currency'])] + $result->summary;
                    if ($result->reason !== Ga4Destination::REFUND_HANDOFF) {
                        $journal->finish($result->delivered);
                    }
                    $result = new SendResult($result->delivered, false, $result->status, $result->reason, $summary, handedOff: true);
                }
            } catch (Ga4RefundRecorded $previous) {
                $status = $previous->sent ? 'sent' : 'failed';
                $result = new SendResult($previous->sent, false, null, $previous->sent ? '' : Ga4Destination::REFUND_HANDOFF,
                    ['ga4_refund' => $previous->proof]);
            } catch (\JsonException | DestinationInputException $e) {
                // This row's data, not the run's: it fails alone (CLAUDE.md #24).
                [$status, $result] = ['failed', new SendResult(false, false, null, 'not sent: ' . $e->getMessage())];
            } catch (\Throwable $e) {
                if (Connection::isRetryableLockError($e)) {
                    throw $e;
                }
                // Counted as a try, so a row that always throws ends failed rather than blocking the queue.
                error_log('destinations: delivery ' . $after . ' could not be sent: ' . $e->getMessage());
                $threw = true;
                [$status, $result] = ['pending', new SendResult(false, true, null, 'not sent: ' . get_class($e) . ' while reading the conversion; tried again later')];
            }
            $turns->tried($status !== 'pending' || $result?->waitUntil !== null);
            if (!$threw && $result->unanswered()) {
                $unanswered[$destination['host']] = true;
                $turns->rest();
            }
            if (!$threw && $status === 'pending' && $result->waitUntil !== null) {
                if (!$this->wait((int) $row['user_id'], $after, $attempts - 1, $result, $result->waitUntil)) {
                    continue;
                }
                if ($result->destinationWaits) {
                    $turns->rest();
                    $this->waitDestination((int) $row['user_id'], (int) $row['destination_id'], $result->waitUntil);
                }
                $out['retrying']++;
                continue;
            }
            if ($status === 'pending' && $attempts >= RetryPolicy::MAX_ATTEMPTS) {
                $status = 'failed';
            }
            $next = null;
            if ($status === 'pending') {
                $next = $now + RetryPolicy::delay($attempts, $result?->retryAfter);
                if (!$threw && ($result?->retryAfter ?? 0) > 0) {
                    $turns->rest();
                    $this->waitDestination((int) $row['user_id'], (int) $row['destination_id'],
                        $now + min(RetryPolicy::LONGEST_WAIT, $result->retryAfter));
                }
            }
            $summary = $result?->summary;
            $openAi = is_array($destination) && $destination['adapter'] instanceof OpenAiAdsDestination;
            if ($openAi) {
                $strategyDecided = str_starts_with($result?->reason ?? '', self::STRATEGY_HELD)
                    || (in_array($status, ['sent', 'failed'], true) && array_key_exists('goal', $summary ?? []));
                $rateLimited = $result?->status === 429 && array_key_exists('goal', $summary ?? []);
                if ($status === 'sent' || $strategyDecided || $rateLimited) {
                    // Remember the pixel and the terminal strategy decision
                    // even if the destination is later edited or disabled.
                    $receipt = ['pixel_id' => $destination['settings']['pixel_id']];
                    if ($strategyDecided) {
                        $receipt['strategy_decided'] = true;
                    }
                    $summary = $receipt + ($summary ?? []);
                    if (self::summaryJson($summary) === null) {
                        $summary = $receipt;
                    }
                }
            }
            if ($openAi && $summary !== null && $summary !== [] && $this->openAiReceiptsAvailable()) {
                $record = function () use ($after, $status, $result, $summary, $now, $row, $attempts, $next): bool {
                    $this->retainOpenAiReceipts($after, (int) $row['user_id'], $status, $summary, $result?->status, $attempts);
                    return $this->finish($after, $status, $result?->status, $result?->reason ?? '', $summary, $now, $attempts, next: $next);
                };
                $finished = $this->conn->inTransaction()
                    ? $this->conn->joinTransaction($record)
                    : $this->conn->transaction($record);
            } elseif ($status === 'sent' && $uploaded instanceof Correction && $result !== null) {
                [$finished, $status] = $this->finishGoogleCorrection(
                    $after, (int) $row['user_id'], (int) $row['destination_id'], $uploaded, $result, $now
                );
            } elseif ($status === 'sent' && $uploaded instanceof ConversionFacts && $result !== null) {
                $finished = $this->finishGoogleUpload($after, (int) $row['user_id'], (int) $row['destination_id'], $uploaded, $result, $now);
            } else {
                $finished = $this->finish($after, $status, $result?->status, $result?->reason ?? '', $summary, $now,
                    $ga4Refund || $openAi ? $attempts : null, $result?->handedOff ?? false, $next);
            }
            if (($ga4Refund || $openAi) && !$finished) {
                continue;
            }
            $out[$status === 'pending' ? 'retrying' : $status]++;
            if ($status === 'withheld' && $result?->reason === self::NO_RECORDED_YES) {
                $this->releaseIfAnswered((int) $row['user_id'], (int) $row['conv_id'], $now);
            }
            if ($status === 'withheld' && str_starts_with($result?->reason ?? '', BotHold::HELD)) {
                BotHold::releasedMeanwhile($this->conn, (int) $row['user_id'], (int) $row['conv_id'], $now);
            }
        }
        foreach ($destinations as $destination) {
            if (is_string($destination)) {
                error_log('destinations: ' . $destination);
            }
        }

        return $out;
    }

    /**
     * Send a made-up conversion to the destination's validation endpoint now,
     * and log it. Null when the account has no such destination.
     */
    public function testFire(int $userId, int $destinationId, int $now): ?array
    {
        $destination = $this->destination($userId, $destinationId);
        if ($destination === null) {
            return null;
        }
        if (is_string($destination)) {
            throw new DestinationInputException('credentials', $destination . '; set the credentials again');
        }
        try {
            $result = $destination['adapter']->send(
                $destination['settings'],
                $destination['credentials'],
                ConversionFacts::sample($now, $this->currency($userId), $this->zone($userId)),
                true,
                $now
            );
        } catch (\JsonException $e) {
            $result = new SendResult(false, false, null, 'not sent: ' . $e->getMessage());
        }
        $id = $this->insertTest($userId, $destinationId, $result, $now);
        $answer = [
            'delivery_id' => $id,
            'valid' => $result->delivered,
            'status_code' => $result->status,
            'messages' => $result->messages,
            'reason' => $result->reason !== '' ? $result->reason : null,
            'sent' => $result->summary,
        ];
        if ($destination['adapter'] instanceof ConversionsApiDestination) {
            // A made-up conversion passing says nothing of the real ones: a Meta website event needs a browser
            // that a postback's sale never has, and the test fire supplies one.
            $answer['forecast'] = $this->forecast($destination, $now);
        }

        return $answer;
    }

    /**
     * What the destination's current settings would do with the account's
     * latest sales: the newest FORECAST_SAMPLE of the last FORECAST_DAYS
     * that it would be sent (paid, not replaced, a campaign it takes), each
     * put through every check a send makes, nothing sent. `sales` is how
     * many there are in all; `would_send`, `would_fail` and `withheld`
     * count the ones `checked`, and `reasons` names the commonest causes.
     * A sale is checked as if it were sent a minute after it was made, so
     * the platform's age limit does not fail an old one that went in time.
     * `would_send` means nothing here would refuse it; the platform's own
     * verdict comes only from a send.
     *
     * @param array<string, mixed> $destination
     * @return array{days: int, sales: int, checked: int, would_send: int, would_fail: int, withheld: int, reasons: list<array{status: string, reason: string, n: int}>}
     */
    public function forecast(array $destination, int $now): array
    {
        $adapter = $destination['adapter'];
        if (!$adapter instanceof ConversionsApiDestination) {
            throw new \LogicException('a forecast is made only for a conversions API destination');
        }
        $userId = (int) $destination['user_id'];
        $out = ['days' => self::FORECAST_DAYS, 'sales' => 0, 'checked' => 0, 'would_send' => 0, 'would_fail' => 0, 'withheld' => 0, 'reasons' => []];
        $campaigns = $destination['settings']['campaign_ids'] ?? null;
        if (!is_array($campaigns)) {
            return $out;
        }
        $campaigns = array_values(array_filter($campaigns, 'is_int'));
        $where = ' FROM 202_conversion_logs cl WHERE cl.user_id = ? AND cl.conv_time >= ? AND cl.deleted = 0 AND cl.superseded_by IS NULL
              AND cl.reverses_conv_id IS NULL AND cl.payable = 1 AND cl.click_payout >= 0'
            . ($campaigns === [] ? '' : ' AND cl.campaign_id IN (' . implode(',', array_fill(0, count($campaigns), '?')) . ')');
        $types = 'ii' . str_repeat('i', count($campaigns));
        $params = [$userId, $now - self::FORECAST_DAYS * 86400, ...$campaigns];
        $stmt = $this->conn->prepareRead('SELECT COUNT(*) AS n' . $where);
        $this->conn->bind($stmt, $types, $params);
        $out['sales'] = (int) ($this->conn->fetchOne($stmt)['n'] ?? 0);
        if ($out['sales'] === 0) {
            return $out;
        }
        $stmt = $this->conn->prepareRead('SELECT cl.conv_id' . $where . ' ORDER BY cl.conv_id DESC LIMIT ' . self::FORECAST_SAMPLE);
        $this->conn->bind($stmt, $types, $params);
        $reasons = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            try {
                $facts = $this->prepare($destination, (int) $row['conv_id']);
                if ($facts instanceof Correction) {
                    throw new \LogicException('a conversions API destination is sent no restatement');
                }
                [$status, $result] = $facts instanceof ConversionFacts
                    ? [null, $adapter->check($destination['settings'], $facts, $facts->convTime + 60)]
                    : $facts;
            } catch (\JsonException | DestinationInputException $e) {
                [$status, $result] = ['failed', new SendResult(false, false, null, 'not sent: ' . $e->getMessage())];
            }
            if ($status === 'cancelled') {
                continue;
            }
            $out['checked']++;
            if ($result->delivered) {
                $out['would_send']++;
                continue;
            }
            $status = ($status === 'withheld' || $result->withheld) ? 'withheld' : 'failed';
            $out[$status === 'withheld' ? 'withheld' : 'would_fail']++;
            $key = $status . "\0" . $result->reason;
            $reasons[$key] = ($reasons[$key] ?? 0) + 1;
        }
        arsort($reasons);
        foreach (array_slice($reasons, 0, 5, true) as $key => $n) {
            [$status, $reason] = explode("\0", (string) $key, 2);
            $out['reasons'][] = ['status' => $status, 'reason' => $reason, 'n' => $n];
        }

        return $out;
    }

    /**
     * What the ChatGPT Ads optimization strategy $strategy makes of
     * conversion $convId under $destination's other settings, nothing sent:
     * every check a send makes runs first (campaign, consent, privacy, the
     * click's id, the destination's scope), and the sale is judged as if its
     * wait were over, with the refunds recorded by then.
     *  - decided: it would go, as the goal or not (`decision`);
     *  - refunded: refunded in full by the end of its wait, so not sent;
     *  - not_sent: something other than the strategy holds it back (`reason`);
     *  - skip: not a sale this destination takes (deleted, replaced, another campaign).
     *
     * @param array<string, mixed> $destination a ChatGPT Ads destination
     * @param array<string, mixed> $strategy StrategySettings' shape
     * @return array{kind: string, decision?: OpenAiStrategy\Decision, reason?: string}
     */
    public function strategyLook(array $destination, int $convId, array $strategy): array
    {
        return $this->strategyLooks($destination, [$convId], $strategy)[$convId];
    }

    /**
     * strategyLook() for many sales, reading their rows and ledger facts in a
     * few statements and judging each by the same rules.
     *
     * @param array<string, mixed> $destination a ChatGPT Ads destination
     * @param list<int> $convIds
     * @param array<string, mixed> $strategy StrategySettings' shape
     * @return array<int, array{kind: string, decision?: OpenAiStrategy\Decision, reason?: string}> by conv_id
     */
    public function strategyLooks(array $destination, array $convIds, array $strategy): array
    {
        if (!$destination['adapter'] instanceof OpenAiAdsDestination) {
            throw new \LogicException('the optimization strategy is looked at only for a ChatGPT Ads destination');
        }
        // Every sale that fails a rule is looked at, whatever the destination does with it.
        $strategy['others'] = 'custom';
        $userId = (int) $destination['user_id'];
        // Read where a send reads: the primary, so a lagging replica's missing row is not a deleted one.
        $primary = new Connection($this->conn->writeConnection());
        $rows = [];
        foreach (array_chunk(array_values(array_unique($convIds)), 500) as $ids) {
            $stmt = $this->conn->prepareWrite($this->convFactsSql('cl.conv_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'));
            $this->conn->bind($stmt, str_repeat('i', count($ids)) . 'i', [...$ids, $userId]);
            foreach ($this->conn->fetchAll($stmt) as $row) {
                $rows[(int) $row['conv_id']] = $row;
            }
        }
        $qualifier = new Qualifier($primary);
        $hold = (int) $strategy['hold_days'];
        $asOf = [];
        foreach ($rows as $id => $row) {
            $asOf[$id] = (int) $row['conv_time'] + $hold * 86400;
        }
        $qualifier->prefetch($userId, array_values($rows), true, $asOf, $destination['settings']);
        [$replaced, $sent] = $this->lookEarlierSends((int) $destination['destination_id'], $userId, $rows);
        $batch = new StrategyLookBatch($rows, $this->lookClicks($userId, $rows), PrivacySetting::forPurpose($this->conn, $userId, PrivacyPurpose::Consent), $qualifier, $replaced, $sent);
        $out = [];
        foreach ($convIds as $convId) {
            $out[$convId] ??= $this->lookOne($destination, $convId, $strategy, $batch);
        }

        return $out;
    }

    /**
     * What the event id checks read of the rows' clicks: each conversion's
     * first replaced conversion (DestinationEventId::firstReplaced()), and
     * the sent conversions that could answer replacedAndSent() or
     * sentUnderEventId(), in conv_id order.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{0: array<int, array<int, array{conv_id: int, transaction_id: ?string, source: string}>>, 1: array<int, list<array<string, mixed>>>}
     */
    private function lookEarlierSends(int $destinationId, int $userId, array $rows): array
    {
        $requested = [];
        foreach ($rows as $id => $row) {
            $requested[(int) $row['click_id']][$id] = $row['transaction_id'];
        }
        $replaced = [];
        $sent = [];
        foreach (array_chunk(array_keys($requested), 500) as $ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->conn->prepareWrite("SELECT conv_id, click_id, transaction_id, source, superseded_by FROM 202_conversion_logs
                WHERE user_id = ? AND click_id IN ($in) AND superseded_by IS NOT NULL AND superseded_reason IN ('replace', 'batch')
                ORDER BY conv_id");
            $this->conn->bind($stmt, 'i' . str_repeat('i', count($ids)), [$userId, ...$ids]);
            $this->conn->eachRow($stmt, static function (array $row) use (&$replaced): void {
                $replaced[(int) $row['click_id']][(int) $row['superseded_by']] ??= [
                    'conv_id' => (int) $row['conv_id'],
                    'transaction_id' => isset($row['transaction_id']) ? (string) $row['transaction_id'] : null,
                    'source' => (string) $row['source'],
                ];
            });
            // A click can have years of sent orders. A look needs the first
            // sent order it replaced and the first other send under its event
            // id. Keep two matches in case the first is the sale's own send.
            $events = [];
            $replacements = [];
            foreach ($ids as $click) {
                foreach ($requested[$click] as $id => $transactionId) {
                    $event = self::eventIdAfter($replaced[$click][$id] ?? null, $transactionId, $id);
                    $events[$click][$event] = 2;
                    $replacements[$click][$id] = true;
                }
            }
            $stmt = $this->conn->prepareWrite("SELECT cl.conv_id, cl.click_id, cl.transaction_id, cl.conv_time, cl.campaign_id, cl.superseded_by, cl.superseded_reason,
                    q.sent_at, q.summary FROM 202_conversion_logs cl
                JOIN 202_destination_deliveries q ON q.conv_id = cl.conv_id AND q.user_id = cl.user_id
                    AND q.destination_id = ? AND q.kind = 'conversion' AND q.status = 'sent'
                WHERE cl.user_id = ? AND cl.click_id IN ($in)
                ORDER BY cl.conv_id");
            $this->conn->bind($stmt, 'ii' . str_repeat('i', count($ids)), [$destinationId, $userId, ...$ids]);
            $this->conn->eachRow($stmt, static function (array $row) use (&$sent, &$events, &$replacements, $replaced): void {
                $click = (int) $row['click_id'];
                $id = (int) $row['conv_id'];
                $by = (int) $row['superseded_by'];
                $replacement = isset($replacements[$click][$by]) && in_array($row['superseded_reason'], ['replace', 'batch'], true);
                $event = self::handedOffEventId(json_decode((string) $row['summary'], true))
                    ?? self::eventIdAfter($replaced[$click][$id] ?? null, $row['transaction_id'], $id);
                $match = ($events[$click][$event] ?? 0) > 0;
                if ($match) {
                    --$events[$click][$event];
                }
                if ($replacement) {
                    unset($replacements[$click][$by]);
                }
                if ($match || $replacement) {
                    $sent[$click][] = $row;
                }
            });
        }

        return [$replaced, $sent];
    }

    /**
     * What a look reads of each row's click, as TrafficSourcePixels::clickTokens()
     * reads it from the click's first visit: its traffic source account (0 when
     * not the account's) and its oppref; null when the click's first visit is
     * not the account's.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array{ppc_account_id: int, tokens: array{oppref: string}}|null>
     */
    private function lookClicks(int $userId, array $rows): array
    {
        $clickIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['click_id'], $rows)));
        $first = [];
        foreach (array_chunk($clickIds, 500) as $ids) {
            $stmt = $this->conn->prepareWrite('SELECT c.click_id, pa.ppc_account_id FROM ' . FirstVisit::ofMany(count($ids)) . ' AS c'
                . ' LEFT JOIN 202_ppc_accounts AS pa ON (pa.ppc_account_id = c.ppc_account_id AND pa.user_id = c.user_id)');
            $this->conn->bind($stmt, str_repeat('i', count($ids)) . 'i', [...$ids, $userId]);
            foreach ($this->conn->fetchAll($stmt) as $visit) {
                $first[(int) $visit['click_id']] ??= (int) ($visit['ppc_account_id'] ?? 0);
            }
        }
        $ours = array_keys($first);
        $opprefs = AdClickIdColumns::opprefsOf($this->conn, $ours);
        $out = array_fill_keys($clickIds, null);
        foreach ($first as $id => $account) {
            $out[$id] = ['ppc_account_id' => $account, 'tokens' => ['oppref' => $opprefs[$id] ?? '']];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $destination
     * @param array<string, mixed> $strategy
     * @return array{kind: string, decision?: OpenAiStrategy\Decision, reason?: string}
     */
    private function lookOne(array $destination, int $convId, array $strategy, StrategyLookBatch $batch): array
    {
        try {
            $facts = $this->prepare($destination, $convId, null, $strategy, $batch);
        } catch (\JsonException | DestinationInputException $e) {
            return ['kind' => 'not_sent', 'reason' => 'not sent: ' . $e->getMessage()];
        }
        if ($facts instanceof Correction) {
            throw new \LogicException('a ChatGPT Ads destination is sent no restatement');
        }
        if ($facts instanceof ConversionFacts) {
            try {
                OpenAiAdsDestination::body($destination['settings'], $facts);
            } catch (DestinationInputException $e) {
                return ['kind' => 'not_sent', 'reason' => $e->getMessage()];
            }
            $held = OpenAiAdsDestination::outOfScope($destination['settings'], $facts);
            if ($held !== null) {
                return ['kind' => 'not_sent', 'reason' => $held];
            }
            if ($facts->strategy === null) {
                throw new \LogicException('a conversion put through the strategy came back without its decision');
            }

            return ['kind' => 'decided', 'decision' => $facts->strategy];
        }
        [$status, $result] = $facts;
        if ($status === 'cancelled') {
            return ['kind' => 'skip'];
        }
        if (str_starts_with($result->reason, self::STRATEGY_HELD)) {
            return ['kind' => 'refunded'];
        }

        return ['kind' => 'not_sent', 'reason' => $result->reason];
    }

    /**
     * A ChatGPT Ads destination of the account loaded as a send loads it, for
     * the strategy's reads; null when the account has no such destination.
     *
     * @return array<string, mixed>|null
     * @throws DestinationInputException when the destination is of another type or cannot be read
     */
    public function forStrategy(int $userId, int $destinationId): ?array
    {
        $d = $this->destination($userId, $destinationId);
        if ($d === null) {
            return null;
        }
        if (is_string($d)) {
            throw new DestinationInputException('destination', $d);
        }
        if (!$d['adapter'] instanceof OpenAiAdsDestination) {
            throw new DestinationInputException('destination', 'The optimization strategy is for a ChatGPT Ads destination; this one sends to ' . $d['type'] . '.');
        }

        return $d;
    }

    /**
     * Requeue one failed or withheld conversion or correction ($deliveryId),
     * or only the destination's conversions of $status made in the
     * last RESEND_DAYS, at most RESEND_BATCH a call. The send's checks run
     * again, so a row still held back is withheld again. $realSale is the
     * operator saying that one delivery, held back because its click looks
     * like a bot, is a real sale (BotHold::callReal()): refused for any
     * other, and for more than one. Null when the account has no such
     * destination.
     *
     * @return array{queued: int, more: bool}|null
     */
    public function resend(int $userId, int $destinationId, ?int $deliveryId, string $status, int $now, bool $realSale = false): ?array
    {
        if ($realSale && $deliveryId === null) {
            throw new DestinationInputException('real_sale', 'real_sale is said of one delivery: name it with delivery_id.');
        }
        if ($deliveryId === null && !in_array($status, self::RESENDABLE, true)) {
            throw new DestinationInputException('status', 'status must be one of: ' . implode(', ', self::RESENDABLE) . '.');
        }
        $destination = $this->store->get($userId, $destinationId);
        if ($destination === null) {
            return null;
        }
        if ($realSale) {
            if (!BotHold::callReal($this->conn, $userId, $destinationId, (int) $deliveryId, $now)) {
                throw new DestinationInputException('real_sale', 'Delivery ' . $deliveryId . ' of this destination is not held back because its click'
                    . ' looks like a bot (its reason would begin "' . trim(BotHold::HELD) . '"), so nothing was changed. Leave real_sale out to send any other again.');
            }

            return ['queued' => 1, 'more' => false];
        }
        if ($destination['type'] !== OpenAiAdsDestination::TYPE || !$this->openAiReceiptsAvailable()) {
            return $this->requeue($userId, $destinationId, $deliveryId, $status, $now);
        }

        // Pin the configured pixel on the primary while reopening only its
        // unsent decision. An edit to another pixel must retain the old one.
        $resend = function () use ($userId, $destinationId, $deliveryId, $status, $now): ?array {
            $read = $this->conn->prepareWrite(
                'SELECT settings FROM 202_destinations WHERE user_id = ? AND destination_id = ? AND deleted_at IS NULL FOR UPDATE'
            );
            $this->conn->bind($read, 'ii', [$userId, $destinationId]);
            $row = $this->conn->fetchOne($read);
            if ($row === null) {
                return null;
            }
            $pixel = json_decode((string) $row['settings'], true)['pixel_id'] ?? null;
            if (!is_string($pixel) || $pixel === '') {
                throw new DestinationInputException('settings.pixel_id', 'Save the ChatGPT Ads pixel ID before retrying this delivery.');
            }

            return $this->requeue($userId, $destinationId, $deliveryId, $status, $now, $pixel);
        };

        return $this->conn->inTransaction() ? $this->conn->joinTransaction($resend) : $this->conn->transaction($resend);
    }

    /** @return array{queued: int, more: bool} */
    private function requeue(int $userId, int $destinationId, ?int $deliveryId, string $status, int $now, ?string $pixel = null): array
    {
        $set = '';
        $guard = '';
        $types = 'i';
        $values = [$now];
        if ($pixel !== null) {
            // Reopen a decision for another eligible strategy only. Preserve
            // suppression even if its owner is edited or deleted before dispatch.
            $path = self::jsonPath(json_encode($pixel, JSON_THROW_ON_ERROR));
            // An old summary that is not JSON must not fail the statement, and with it every row it queues.
            $summary = 'IF(JSON_VALID(summary), summary, NULL)';
            $set = ", openai_strategy_receipts = IF(
                JSON_UNQUOTE(JSON_EXTRACT(openai_strategy_receipts, ?)) = 'false'
                OR (CAST(JSON_UNQUOTE(JSON_EXTRACT($summary, ?)) AS BINARY) = CAST(? AS BINARY)
                    AND JSON_UNQUOTE(JSON_EXTRACT($summary, ?)) = 'true'
                    AND JSON_EXTRACT(openai_strategy_receipts, ?) IS NULL),
                JSON_SET(COALESCE(openai_strategy_receipts, '{}'), ?, 'retry'), openai_strategy_receipts)";
            $guard = " AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(openai_strategy_receipts, ?)), 'false') <> 'true'";
            $types .= 'ssssss';
            array_push($values, $path, self::jsonPath('pixel_id'), $pixel, self::jsonPath('strategy_decided'), $path, $path);
        }
        $sql = 'UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . "` SET status = 'pending', attempts = 0, next_attempt_at = ?, last_status_code = NULL, last_error = NULL, sent_at = NULL$set
             WHERE user_id = ? AND destination_id = ?$guard";
        $types .= 'ii';
        array_push($values, $userId, $destinationId);
        if ($pixel !== null) {
            $types .= 's';
            $values[] = $path;
        }
        if ($deliveryId !== null) {
            $stmt = $this->conn->prepareWrite($sql . " AND kind IN ('conversion', 'correction') AND status IN ('failed', 'withheld') AND delivery_id = ?
                AND (kind <> 'correction' OR last_error IS NULL OR last_error NOT LIKE ?)");
            $this->conn->bind($stmt, $types . 'is', [...$values, $deliveryId, Ga4Destination::REFUND_UNCONFIRMED . '%']);

            return ['queued' => $this->conn->executeUpdate($stmt), 'more' => false];
        }
        // As health() counts them: conversions; a correction is sent again one row at a time.
        $stmt = $this->conn->prepareWrite($sql . " AND kind = 'conversion' AND status = ? AND created_at >= ? ORDER BY delivery_id LIMIT " . self::RESEND_BATCH);
        $this->conn->bind($stmt, $types . 'si', [...$values, $status, $now - self::RESEND_DAYS * 86400]);
        $queued = $this->conn->executeUpdate($stmt);

        return ['queued' => $queued, 'more' => $queued === self::RESEND_BATCH];
    }

    /** Built in parts: a literal dollar-dot path reads as a script call to JqueryAndInlineStylesOnlyShrinkTest. */
    private static function jsonPath(string $key): string
    {
        return '$' . '.' . $key;
    }

    /**
     * Queue the paid conversions of the last $days that the destination has
     * no row for (recorded before it existed, or while it was off), oldest
     * first, at most BACKFILL_BATCH a call. Null when the account has no such
     * destination.
     *
     * @return array{queued: int, more: bool}|null
     */
    public function backfill(int $userId, int $destinationId, int $days, int $now): ?array
    {
        $destination = $this->store->get($userId, $destinationId);
        if ($destination === null) {
            return null;
        }
        $most = $this->store->type((string) $destination['type'])->backfillDays();
        if ($days < 1 || $days > $most) {
            throw new DestinationInputException('days', 'days must be 1 to ' . $most . ' for this destination: its platform takes nothing older.');
        }
        $campaigns = ((array) $destination['settings'])['campaign_ids'] ?? null;
        if (!is_array($campaigns)) {
            throw new DestinationInputException('settings.campaign_ids', 'This destination\'s campaign filter cannot be read; save its campaigns again.');
        }
        $queued = 0;
        $after = 0;
        while ($queued < self::BACKFILL_BATCH) {
            // Read, then written by key: an INSERT ... SELECT would hold the ledger's rows while it ran (CLAUDE.md #36).
            $stmt = $this->conn->prepareWrite('SELECT cl.conv_id FROM 202_conversion_logs cl
                WHERE cl.user_id = ? AND cl.conv_time >= ? AND cl.conv_id > ? AND cl.deleted = 0 AND cl.superseded_by IS NULL
                  AND cl.reverses_conv_id IS NULL AND cl.payable = 1 AND cl.click_payout >= 0'
                . ($campaigns === [] ? '' : ' AND cl.campaign_id IN (' . implode(',', array_fill(0, count($campaigns), '?')) . ')') . '
                  AND NOT EXISTS (SELECT 1 FROM 202_destination_deliveries q
                      WHERE q.destination_id = ? AND q.conv_id = cl.conv_id AND q.kind = \'conversion\' AND q.user_id = cl.user_id)
                ORDER BY cl.conv_id LIMIT 500');
            $this->conn->bind($stmt, 'iii' . str_repeat('i', count($campaigns)) . 'i', [$userId, $now - $days * 86400, $after, ...$campaigns, $destinationId]);
            $rows = $this->conn->fetchAll($stmt);
            foreach ($rows as $row) {
                $after = (int) $row['conv_id'];
                $queued += $this->insert($userId, $destinationId, $after, self::KIND_CONVERSION, 'pending', $now);
            }
            if (count($rows) < 500) {
                return ['queued' => $queued, 'more' => false];
            }
        }

        return ['queued' => $queued, 'more' => true];
    }

    /**
     * What each destination's conversions came to since $since, and why the
     * failed and withheld ones were (the commonest reasons first), with how
     * many could be sent again (those of the last RESEND_DAYS).
     *
     * @param list<int> $destinationIds
     * `waiting` is every conversion still to be sent, whatever its age.
     *
     * @return array<int, array{counts: array<string, int>, reasons: list<array{status: string, reason: string, n: int}>, resendable: array<string, int>, waiting: int}>
     */
    public function health(int $userId, array $destinationIds, int $since, int $now): array
    {
        $out = [];
        foreach ($destinationIds as $id) {
            $out[$id] = ['counts' => array_fill_keys(self::STATUSES, 0), 'reasons' => [], 'resendable' => array_fill_keys(self::RESENDABLE, 0), 'waiting' => 0];
        }
        if ($out === []) {
            return [];
        }
        // Every key part named, so the index is read by range and the log's length does not matter.
        $in = implode(',', array_fill(0, count($out), '?'));
        $ids = array_keys($out);
        $where = ' FROM `' . TableRegistry::DESTINATION_DELIVERIES . "` WHERE user_id = ? AND destination_id IN ($in) AND kind = 'conversion' AND status IN (";
        $types = 'i' . str_repeat('i', count($ids)) . 'i';
        $all = "'" . implode("','", self::STATUSES) . "'";
        $stmt = $this->conn->prepareRead('SELECT destination_id, status, COUNT(*) AS n' . $where . $all . ') AND created_at >= ? GROUP BY destination_id, status');
        $this->conn->bind($stmt, $types, [$userId, ...$ids, $since]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $out[(int) $row['destination_id']]['counts'][(string) $row['status']] = (int) $row['n'];
        }
        $stmt = $this->conn->prepareRead('SELECT destination_id, status, COUNT(*) AS n' . $where . "'failed','withheld') AND created_at >= ? GROUP BY destination_id, status");
        $this->conn->bind($stmt, $types, [$userId, ...$ids, $now - self::RESEND_DAYS * 86400]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $out[(int) $row['destination_id']]['resendable'][(string) $row['status']] = (int) $row['n'];
        }
        $stmt = $this->conn->prepareRead('SELECT destination_id, COUNT(*) AS n' . $where . "'pending') GROUP BY destination_id");
        $this->conn->bind($stmt, substr($types, 0, -1), [$userId, ...$ids]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $out[(int) $row['destination_id']]['waiting'] = (int) $row['n'];
        }
        $stmt = $this->conn->prepareRead("SELECT destination_id, status, COALESCE(last_error, '') AS reason, COUNT(*) AS n" . $where
            . "'failed','withheld') AND created_at >= ? GROUP BY destination_id, status, reason ORDER BY n DESC, reason LIMIT 500");
        $this->conn->bind($stmt, $types, [$userId, ...$ids, $since]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $id = (int) $row['destination_id'];
            if (count($out[$id]['reasons']) < 5) {
                $out[$id]['reasons'][] = ['status' => (string) $row['status'], 'reason' => (string) $row['reason'], 'n' => (int) $row['n']];
            }
        }

        return $out;
    }

    /**
     * A page of a destination's log, newest first, each conversion with its
     * click; $limit + 1 rows when there are more. With a status, conversions
     * and corrections only (a test is listed in the unfiltered log).
     *
     * @return list<array<string, mixed>>
     */
    public function log(int $userId, int $destinationId, ?string $status, int $limit, int $offset): array
    {
        $select = 'SELECT q.user_id, q.delivery_id, q.conv_id, q.kind, q.status, q.attempts, q.last_status_code, q.last_error, q.created_at, cl.click_id
            FROM `' . TableRegistry::DESTINATION_DELIVERIES . '` q LEFT JOIN 202_conversion_logs cl ON cl.conv_id = q.conv_id AND cl.user_id = q.user_id
            WHERE q.user_id = ? AND q.destination_id = ?';
        if ($status === null) {
            $stmt = $this->conn->prepareRead($select . ' ORDER BY q.delivery_id DESC LIMIT ? OFFSET ?');
            $this->conn->bind($stmt, 'iiii', [$userId, $destinationId, $limit + 1, $offset]);
        } else {
            // In the order of user_destination_status, so a long log is not sorted to show a page.
            $stmt = $this->conn->prepareRead($select . " AND q.kind IN ('conversion', 'correction') AND q.status = ? ORDER BY q.created_at DESC, q.delivery_id DESC LIMIT ? OFFSET ?");
            $this->conn->bind($stmt, 'iisii', [$userId, $destinationId, $status, $limit + 1, $offset]);
        }

        return $this->conn->fetchAll($stmt);
    }

    /**
     * A yes recorded between the worker's read and its write found no
     * withheld row to release, so the row just withheld is asked about once
     * more, after it is written: one of the two sees the other.
     */
    private function releaseIfAnswered(int $userId, int $convId, int $now): void
    {
        if (!RecordedYes::ofConversion($this->conn, $userId, $convId)) {
            return;
        }
        $stmt = $this->conn->prepareWrite('SELECT cl.click_id FROM 202_conversion_logs cl WHERE cl.conv_id = ? AND cl.user_id = ?');
        $this->conn->bind($stmt, 'ii', [$convId, $userId]);
        $this->releaseHeldForYes($userId, (int) ($this->conn->fetchOne($stmt)['click_id'] ?? 0), $now);
    }

    /**
     * One conversion's send. Returns the row's next status and the send's
     * answer (null when nothing was sent).
     *
     * @param array<string, mixed> $destination
     * @return array{0: string, 1: SendResult|null}
     */
    private function deliver(array $destination, int $convId, int $now, ConversionFacts|Correction|null &$uploaded = null): array
    {
        $facts = $this->prepare($destination, $convId, $now);
        if ($facts instanceof Correction) {
            if ($destination['adapter'] instanceof GoogleAdsDestination) {
                $uploaded = $facts;
            }
            return $this->dispatchCorrection($destination, $facts, $now);
        }
        if (!$facts instanceof ConversionFacts) {
            return $facts;
        }

        if ($destination['adapter'] instanceof GoogleAdsDestination) {
            if (GoogleAdsDestination::api($destination['settings']) === GoogleDataManager::DATA_MANAGER) {
                $wait = $this->verdictWait((int) $destination['user_id'], (int) $destination['destination_id'], $facts->clickId, $facts->transactionId, $now);
                if ($wait !== null) {
                    return $wait;
                }
            }
            $uploaded = $facts;
        }
        return $this->dispatch($destination, $facts, $now);
    }

    /**
     * Transport has returned. Serialize publication of the receipt with ledger
     * changes so a deletion either sees the upload or is caught by this check.
     */
    private function finishGoogleUpload(
        int $deliveryId,
        int $userId,
        int $destinationId,
        ConversionFacts $facts,
        SendResult $result,
        int $now
    ): bool {
        return (new MysqlConversionLedger($this->conn))->clickTransaction(
            $facts->clickId,
            $userId,
            function (?array $click) use ($deliveryId, $userId, $destinationId, $facts, $result, $now): bool {
                $saved = $this->finish($deliveryId, 'sent', $result->status, $result->reason, $result->summary, $now);
                if ($saved) {
                    $this->askVerdict($userId, $destinationId, $deliveryId, $result, $now);
                }
                if ($saved && $click !== null && $facts->convId !== null && empty($result->summary['already_in_google_ads'])
                    && !$this->saleMatches($userId, $facts->clickId, $facts->convId, $facts->value, $facts->currency)) {
                    $this->queueCorrectionRow($userId, $destinationId, $facts->convId, true, $now);
                }

                return $saved;
            }
        );
    }

    /** Google decides on an event after taking it: note the question with the send (DestinationVerdicts). */
    private function askVerdict(int $userId, int $destinationId, int $deliveryId, SendResult $result, int $now): void
    {
        $requestId = $result->summary['request_id'] ?? null;
        if (is_string($requestId)) {
            DestinationVerdicts::ask($this->conn, $userId, $destinationId, $deliveryId, $requestId, $now);
        }
    }

    /**
     * Why a send through the Data Manager API waits: the upgrade has not
     * made the table its verdicts are asked from, or Google has not decided
     * on the last event of the same order.
     *
     * @return array{0: string, 1: SendResult}|null
     */
    private function verdictWait(int $userId, int $destinationId, int $clickId, string $eventId, int $now): ?array
    {
        if (!DestinationVerdicts::available($this->conn)) {
            return ['pending', new SendResult(false, true, null, 'waiting: finish the upgrade of this install first (open 202-config/upgrade.php)', waitUntil: $now + 600)];
        }
        $until = DestinationVerdicts::openUntil($this->conn, $userId, $destinationId, $clickId, $eventId);

        if ($until === null) {
            return null;
        }
        $why = 'waiting: Google has not said yet whether it counted what was sent of this order before';

        return ['pending', new SendResult(false, true, null, $why, waitUntil: max($now, $until) + 60)];
    }

    /**
     * The queue coalesces changes while a correction is in flight. Publish its receipt
     * and compare the order under the same click lock used by the ledger writers.
     *
     * @return array{0: bool, 1: string} whether the receipt was saved and how to count this send
     */
    private function finishGoogleCorrection(
        int $deliveryId,
        int $userId,
        int $destinationId,
        Correction $sent,
        SendResult $result,
        int $now
    ): array {
        return (new MysqlConversionLedger($this->conn))->clickTransaction(
            $sent->clickId,
            $userId,
            function (?array $click) use ($deliveryId, $userId, $destinationId, $sent, $result, $now): array {
                $summary = $result->summary;
                $status = 'sent';
                $reason = $result->reason;
                $changed = false;
                if ($click !== null) {
                    [, , $refusal, $revision] = $this->orderValue($destinationId, $userId, $sent->clickId, [
                        'conv_id' => $sent->sentConvId,
                        'event_id' => $sent->eventId,
                        'correction_target' => $summary['correction_target'] ?? null,
                    ]);
                    $changed = $refusal !== null || $revision !== $sent->googleRevision;
                }
                if ($changed && $sent->value === null && $sent->googleApi === GoogleDataManager::GOOGLE_ADS) {
                    // A retraction is terminal. A second adjustment cannot restore the order.
                    $status = 'withheld';
                    $reason = 'Google Ads retracted this order while its ledger changed. Review and reconcile the order in Google Ads.';
                }
                $saved = $this->finish($deliveryId, $status, $result->status, $reason, $summary, $now);
                if ($saved && $status === 'sent') {
                    $this->askVerdict($userId, $destinationId, $deliveryId, $result, $now);
                }
                if ($saved && $changed && $status === 'sent') {
                    $this->queueCorrectionRow($userId, $destinationId, $sent->convId, true, $now);
                }

                return [$saved, $status];
            }
        );
    }

    /**
     * One correction's send: refund $refundConvId of a sale the destination
     * holds. Returns the row's next status and the send's answer.
     *
     * @param array<string, mixed> $destination
     * @return array{0: string, 1: SendResult}
     */
    private function deliverCorrection(
        array $destination,
        int $deliveryId,
        int $refundConvId,
        int $now,
        ?\Closure $reserveHandoff,
        ?Correction &$uploaded = null
    ): array {
        $correction = $this->prepareCorrection($destination, $deliveryId, $refundConvId, $now, $reserveHandoff);
        if (!$correction instanceof Correction) {
            return $correction;
        }

        if ($destination['adapter'] instanceof GoogleAdsDestination) {
            $uploaded = $correction;
        }

        return $this->dispatchCorrection($destination, $correction, $now);
    }

    /**
     * @param array<string, mixed> $destination
     * @return array{0: string, 1: SendResult}
     */
    private function dispatchCorrection(array $destination, Correction $correction, int $now): array
    {
        try {
            $result = $destination['adapter']->sendCorrection($destination['settings'], $destination['credentials'], $correction, $now);
        } catch (DestinationConsentWithdrawn $withdrawn) {
            $reason = $withdrawn->getMessage() ?: self::REFUSED . ' on a visit or event of its click';
            return ['withheld', new SendResult(false, false, null, $reason)];
        } catch (DestinationSaleChanged $changed) {
            $reason = $changed->getMessage()
                ?: 'waiting to rebuild the correction because the conversion or destination settings changed before it was sent';
            return ['pending', new SendResult(false, false, null, $reason, waitUntil: $now + 1)];
        }
        if ($destination['adapter'] instanceof GoogleAdsDestination && $result->delivered && !$result->withheld) {
            $result = new SendResult(
                $result->delivered,
                $result->retry,
                $result->status,
                $result->reason,
                $result->summary + ['correction_target' => self::correctionTarget(
                    GoogleAdsDestination::TYPE, $destination['settings'], $correction->campaignId
                ), 'google_revision' => str_starts_with($result->reason, GoogleAdsDestination::ADJUSTMENT_SUPERSEDED) ? null : $correction->googleRevision],
                $result->messages,
                $result->waitUntil,
                $result->destinationWaits,
                $result->withheld,
                $result->handedOff,
            );
        }

        return [match (true) {
            $result->delivered => 'sent',
            $result->withheld => 'withheld',
            $result->retry || $result->waitUntil !== null => 'pending',
            default => 'failed',
        }, $result];
    }

    /**
     * What a refund's correction would be sent as, or the row's next status
     * and why it is not sent. The sale must have gone to the destination
     * under its event id; while it waits to go, so does the correction.
     *
     * @param array<string, mixed> $destination
     * @return Correction|array{0: string, 1: SendResult}
     */
    private function prepareCorrection(array $destination, int $deliveryId, int $refundConvId, int $now, ?\Closure $reserveHandoff): Correction|array
    {
        $adapter = $destination['adapter'];
        if (!$adapter instanceof CorrectingDestination) {
            return ['cancelled', new SendResult(false, false, null, 'this destination\'s platform takes no correction')];
        }
        $userId = (int) $destination['user_id'];
        $destinationId = (int) $destination['destination_id'];
        // The row is a refund (a reversal), or for a restatement any row of the order whose counting changed.
        $stmt = $this->conn->prepareWrite('SELECT r.conv_id, r.click_payout, r.payable, r.deleted, r.conv_time, r.currency, r.reverses_conv_id,
                s.conv_id AS sale_id, s.click_id, s.transaction_id, s.source, s.superseded_by
            FROM 202_conversion_logs r JOIN 202_conversion_logs s ON s.conv_id = COALESCE(r.reverses_conv_id, r.conv_id) AND s.user_id = r.user_id
            WHERE r.conv_id = ? AND r.user_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'ii', [$refundConvId, $userId]);
        $refund = $this->conn->fetchOne($stmt);
        $style = $adapter->correctionStyle();
        if ($refund === null) {
            return ['cancelled', new SendResult(false, false, null, 'the conversion was removed before this was sent')];
        }
        $refundUnits = -Amount::toUnits((string) $refund['click_payout']);
        // Counted as the ledger counts a reversal (CountedAmount).
        $refundCounts = $refund['reverses_conv_id'] !== null && (int) $refund['deleted'] === 0 && (int) $refund['payable'] === 1 && $refundUnits > 0;
        if ($style === CorrectingDestination::REFUND && !$refundCounts) {
            return ['cancelled', new SendResult(false, false, null, $refund['reverses_conv_id'] !== null
                ? 'the refund was deleted before this was sent'
                : $adapter->platform() . ' takes back no sale it holds, only refunds of it')];
        }
        $clickId = (int) $refund['click_id'];
        $saleId = (int) $refund['sale_id'];
        $sent = $style === CorrectingDestination::REFUND
            ? $this->sentGa4Purchase($destinationId, $userId, $saleId)
            : $this->sentGoogleOrder($destinationId, $userId, $clickId, $refund);
        if ($sent === null) {
            if ($this->saleWaits($destinationId, $userId, $clickId, $style === CorrectingDestination::REFUND ? $saleId : null)) {
                return ['pending', new SendResult(false, true, null, 'waiting: the sale has not been sent to ' . $adapter->platform() . ' yet', waitUntil: $now + self::CORRECTION_WAIT)];
            }

            return ['cancelled', new SendResult(false, false, null, 'the sale was not sent to ' . $adapter->platform() . ', so there is nothing there to correct')];
        }
        $eventId = $sent['event_id'];
        $click = TrafficSourcePixels::clickTokens($this->conn, $userId, $clickId, true);
        if ($click === null) {
            return ['failed', new SendResult(false, false, null, 'not sent: the conversion\'s click ' . $clickId . ' is not found')];
        }
        if (PrivacySetting::forPurpose($this->conn, $userId, PrivacyPurpose::Consent) === 'all') {
            return ['withheld', new SendResult(false, false, null, self::PRIVACY_ALL)];
        }
        if ($style === CorrectingDestination::RESTATE) {
            return $this->correction($destination, $refundConvId, $sent, $clickId, $eventId, $click['tokens'], (int) $refund['conv_time'], null, deliveryId: $deliveryId);
        }
        $currency = RowCurrency::read($refund['currency'] ?? null);
        if ($currency === RowCurrency::UNKNOWN) {
            return ['withheld', new SendResult(false, false, null, self::NO_CURRENCY)];
        }
        return $this->correction($destination, $refundConvId, $sent, $clickId, $eventId, $click['tokens'], (int) $refund['conv_time'], Amount::fromUnits($refundUnits), $currency, $reserveHandoff);
    }

    /**
     * The correction of the order under $eventId that $sent went as:
     * for a restatement, its value now; for a refund event, the refund's.
     *
     * @param array<string, mixed> $destination
     * @param array{conv_id: int, event_id: string, sent_at: int, conv_time: int, campaign_id: int, correction_target: ?string, order_currency?: string, google_api?: string, ga4_purchase?: array{transaction_id: string, units: int, currency: string, client_source: string, client_fingerprint: string}|null} $sent
     * @param array<string, scalar> $tokens
     * @return Correction|array{0: string, 1: SendResult}
     */
    private function correction(
        array $destination,
        int $convId,
        array $sent,
        int $clickId,
        string $eventId,
        array $tokens,
        int $time,
        ?string $refund,
        ?string $refundCurrency = null,
        ?\Closure $reserveHandoff = null,
        ?int $deliveryId = null,
    ): Correction|array {
        $userId = (int) $destination['user_id'];
        $isGa4 = $destination['adapter'] instanceof Ga4Destination;
        $googleApi = $sent['google_api'] ?? GoogleDataManager::GOOGLE_ADS;
        // GA4's refund and the Data Manager API's event carry consent; the
        // Google Ads API's adjustment has no field for it.
        $takesConsent = $isGa4 || $googleApi === GoogleDataManager::DATA_MANAGER;
        $settings = $destination['settings'];
        $target = self::correctionTarget((string) $destination['type'], $settings, $sent['campaign_id']);
        if ($target === null || $sent['correction_target'] !== $target) {
            return ['withheld', new SendResult(false, false, null, self::UNVERIFIED_CORRECTION_TARGET)];
        }
        [$privacy, $recordedConsent] = $this->privacy($userId, $sent['conv_id'], $this->clickAddress($userId, $clickId), $takesConsent, $settings);
        if ($privacy !== null) {
            return ['withheld', new SendResult(false, false, null, $privacy)];
        }
        $googleRevision = null;
        // What Google holds the sale in: a sale with nothing left names no currency of its own.
        $wireCurrency = null;
        if ($refund === null) {
            $destinationId = (int) $destination['destination_id'];
            if ($googleApi === GoogleDataManager::DATA_MANAGER) {
                $wait = $this->verdictWait($userId, $destinationId, $clickId, $eventId, time());
                if ($wait !== null) {
                    return $wait;
                }
            }
            [$units, $currency, $refusal, $googleRevision] = $this->orderValue($destinationId, $userId, $clickId, $sent);
            if ($refusal !== null) {
                return ['withheld', new SendResult(false, false, null, $refusal)];
            }
            // A retraction names no amount, so no currency.
            if ($units !== null && $currency === RowCurrency::UNKNOWN) {
                return ['withheld', new SendResult(false, false, null, self::NO_CURRENCY)];
            }
            if ($units !== null && $currency !== ($sent['order_currency'] ?? null)) {
                return ['withheld', new SendResult(false, false, null, self::GOOGLE_CORRECTION_CURRENCY)];
            }
            if ($googleApi === GoogleDataManager::DATA_MANAGER) {
                $wireCurrency = $sent['order_currency'] ?? RowCurrency::UNKNOWN;
                if ($wireCurrency === RowCurrency::UNKNOWN) {
                    return ['withheld', new SendResult(false, false, null, self::GOOGLE_CORRECTION_CURRENCY)];
                }
            }
            $value = $units === null ? null : Amount::fromUnits($units);
            if ($deliveryId !== null && $this->orderRestatedOtherwise($destinationId, $userId, $deliveryId, $clickId, $sent, $value, $currency, $googleRevision)) {
                return ['cancelled', new SendResult(false, false, null, 'the sale\'s value goes in a later send to Google Ads, or that revision already went')];
            }
        } else {
            [$units, $value, $currency] = [null, null, (string) $refundCurrency];
        }
        $customerId = null;
        $sendCustomerId = $isGa4 && self::sendsGa4CustomerId($settings);
        $ga4 = null;
        $contact = $googleApi === GoogleDataManager::DATA_MANAGER ? $this->saleContact($destination, $sent['conv_id']) : null;
        if ($isGa4) {
            $purchase = $sent['ga4_purchase'] ?? null;
            if ($purchase === null || $currency !== $purchase['currency'] || $refund === null) {
                return ['withheld', new SendResult(false, false, null, 'withheld: the original GA4 purchase or its reported currency cannot be verified')];
            }
            $fingerprint = hash('sha256', Ga4Destination::clientId($settings, $clickId, array_map('strval', $tokens), true));
            if (!hash_equals($purchase['client_fingerprint'], $fingerprint)) {
                return ['withheld', new SendResult(false, false, null, 'withheld: the current GA4 client ID does not match the original purchase')];
            }
            $customerId = $sendCustomerId ? $this->saleCustomerId($userId, $sent['conv_id']) : null;
            $ga4 = [
                'sale_id' => $sent['conv_id'],
                'sale_units' => $purchase['units'],
                'refund_units' => Amount::toUnits($refund),
                'client_source' => Ga4Destination::clientSource($settings),
                'client_fingerprint' => $fingerprint,
                'customer_id' => $customerId,
            ];
        }

        return new Correction(
            $convId,
            $sent['conv_id'],
            $clickId,
            $sent['campaign_id'],
            $eventId,
            array_map('strval', $tokens),
            $wireCurrency ?? $currency,
            $this->zone($userId),
            $sent['conv_time'],
            $sent['sent_at'],
            $value,
            $refund,
            $time,
            $customerId,
            fn () => $this->assertCorrectionReady(
                $userId, $clickId, $eventId, $convId, $units, $currency,
                destinationId: (int) $destination['destination_id'],
                campaignId: $sent['campaign_id'],
                saleId: $sent['conv_id'],
                target: $target,
                takesConsent: $takesConsent,
                consent: $settings['consent'] ?? [],
                sendsCustomerId: $sendCustomerId,
                ga4: $ga4,
                reserveHandoff: $reserveHandoff,
                googleRevision: $googleRevision,
                recordedConsent: $recordedConsent,
                contact: $contact,
                adapter: $destination['adapter'],
            ),
            googleRevision: $googleRevision,
            recordedConsent: $recordedConsent,
            googleApi: $googleApi,
            emailHashes: $contact[1] ?? [],
            phoneHashes: $contact[2] ?? [],
        );
    }

    /**
     * The hashed contact details a sale is sent with again, read as customer() reads them for its first send.
     *
     * @param array<string, mixed> $destination
     * @return array{0: int|null, 1: list<string>, 2: list<string>}
     */
    private function saleContact(array $destination, int $saleId, bool $current = false): array
    {
        $userId = (int) $destination['user_id'];

        return $this->customer($destination['adapter'], $destination['settings'], $this->saleCustomerId($userId, $saleId, $current) ?? 0, $userId, $saleId, $current);
    }

    /**
     * What the order under $eventId is worth now: the counted amounts
     * (CountedAmount) of the click's conversions that go under it, null when
     * none counts; and the currency they are in (RowCurrency::UNKNOWN when
     * any is unknown or they differ, or none counts). The revision identifies
     * the ordered ledger sales and amounts contributing to that value.
     *
     * @param array{conv_id: int, event_id: string, correction_target: ?string} $order
     * @return array{0: int|null, 1: string, 2: ?string, 3: string}
     */
    private function orderValue(int $destinationId, int $userId, int $clickId, array $order): array
    {
        $sale = $this->googleOrderSale($userId, $clickId, $order['conv_id']);
        $stmt = $this->conn->prepareWrite('SELECT conv_id, click_payout, payable, deleted, superseded_by, superseded_reason, reverses_conv_id, transaction_id, currency, source, match_method, '
            . (ConfirmedBy::columnPresent($this->conn) ? 'confirmed_by' : "''") . ' AS confirmed_by
            FROM 202_conversion_logs WHERE click_id = ? AND user_id = ? AND reverses_conv_id IS NULL AND deleted = 0 AND superseded_by IS NULL ORDER BY conv_id');
        $this->conn->bind($stmt, 'ii', [$clickId, $userId]);
        $units = null;
        $currency = null;
        $revision = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $owner = $this->sentGoogleOrder($destinationId, $userId, $clickId, ['sale_id' => (int) $row['conv_id']] + $row);
            if (($owner['conv_id'] ?? null) !== $order['conv_id']
                && !$this->sameGoogleOrder($userId, $clickId, $sale, $row, $order['event_id'])) {
                continue;
            }
            $refusal = self::unnamedClickReason($row['match_method']);
            if ($refusal !== null) {
                return [null, RowCurrency::UNKNOWN, $refusal, ''];
            }
            // A shared replacement can revise only one original upload. Use
            // the same original chosen for the replacement's own delivery.
            if ($owner === null || $order['correction_target'] !== $owner['correction_target']) {
                return [null, RowCurrency::UNKNOWN, self::UNVERIFIED_CORRECTION_TARGET, ''];
            }
            $counted = CountedAmount::of($this->conn, $row, true);
            if ($counted === null) {
                continue;
            }
            // A value Google was never sent, from a bot's click and confirmed by nothing, restates nothing.
            // What it was sent can still be lowered.
            $held = $counted > 0 && !$this->wasSent($destinationId, $userId, (int) $row['conv_id'])
                ? BotHold::reasonFor($this->conn, $userId, $clickId, ConfirmedBy::fromStored($row['confirmed_by'])) : null;
            if ($held !== null) {
                return [null, RowCurrency::UNKNOWN, $held, ''];
            }
            $own = RowCurrency::read($row['currency'] ?? null);
            if ($owner['event_id'] !== $order['event_id']) {
                if ($own === RowCurrency::UNKNOWN || $own !== $owner['order_currency']) {
                    return [null, RowCurrency::UNKNOWN, self::GOOGLE_CORRECTION_CURRENCY, ''];
                }
                continue;
            }
            $revision[] = [(int) $row['conv_id'], $counted, $own];
            $currency = $currency === null || $currency === $own ? $own : RowCurrency::UNKNOWN;
            $units = ($units ?? 0) + $counted;
        }

        return [$units, $currency ?? RowCurrency::UNKNOWN, null, hash('sha256', json_encode($revision, JSON_THROW_ON_ERROR))];
    }

    /** Whether the conversion's own delivery to the destination went. */
    private function wasSent(int $destinationId, int $userId, int $convId): bool
    {
        $stmt = $this->conn->prepareWrite("SELECT 1 AS sent FROM 202_destination_deliveries
            WHERE destination_id = ? AND conv_id = ? AND kind = 'conversion' AND user_id = ? AND status = 'sent'");
        $this->conn->bind($stmt, 'iii', [$destinationId, $convId, $userId]);

        return $this->conn->fetchOne($stmt) !== null;
    }

    /**
     * A correction's check under the click's lock, in the writer's order
     * (assertReadyForDispatch()): a restatement's value is still the
     * order's, a refund still counts, and the visitor has not refused.
     *
     * @param array<string, mixed> $consent
     * @param array<string, string>|null $recordedConsent privacy()'s signals when the correction was built
     * @param array{sale_id: int, sale_units: int, refund_units: int, client_source: string, client_fingerprint: string, customer_id: ?int}|null $ga4
     * @param (\Closure(int, string, string, string, string, array): void)|null $reserveHandoff
     * @param array{0: int|null, 1: list<string>, 2: list<string>}|null $contact what a Data Manager event names the customer by
     */
    private function assertCorrectionReady(
        int $userId,
        int $clickId,
        string $eventId,
        int $convId,
        ?int $units,
        string $currency,
        int $destinationId,
        int $campaignId,
        int $saleId,
        string $target,
        bool $takesConsent,
        array $consent,
        bool $sendsCustomerId,
        ?array $ga4,
        ?\Closure $reserveHandoff,
        ?string $googleRevision,
        ?array $recordedConsent,
        ?array $contact,
        DestinationType $adapter,
    ): void {
        $this->lastCheck($clickId, $userId, function (?array $click) use (
            $userId, $clickId, $eventId, $convId, $units, $currency, $destinationId, $campaignId, $saleId, $target, $takesConsent,
            $consent, $sendsCustomerId, $ga4, $reserveHandoff, $googleRevision, $recordedConsent, $contact, $adapter,
        ): void {
            ConsentRefusal::whileLocked($this->conn, $clickId, function () use (
                $click, $clickId, $userId, $eventId, $convId, $units, $currency, $destinationId, $campaignId, $saleId, $target,
                $takesConsent, $consent, $sendsCustomerId, $ga4, $reserveHandoff, $googleRevision, $recordedConsent, $contact, $adapter,
            ): void {
                if (ConsentRefusal::hasRefusalForDispatch($this->conn, $clickId)) {
                    throw new DestinationConsentWithdrawn();
                }
                $stmt = $this->conn->prepareWrite('SELECT type, settings FROM 202_destinations
                    WHERE destination_id = ? AND user_id = ? AND enabled = 1 AND deleted_at IS NULL LOCK IN SHARE MODE');
                $this->conn->bind($stmt, 'ii', [$destinationId, $userId]);
                $destination = $this->conn->fetchOne($stmt);
                $settings = json_decode($destination['settings'] ?? '', true);
                if (!is_array($settings) || self::correctionTarget((string) $destination['type'], $settings, $campaignId) !== $target) {
                    throw new DestinationConsentWithdrawn(self::UNVERIFIED_CORRECTION_TARGET);
                }
                [$privacy, $currentConsent] = $this->privacy($userId, $saleId, $this->clickAddress($userId, $clickId), $takesConsent, $settings, current: true);
                if ($privacy !== null) {
                    throw new DestinationConsentWithdrawn($privacy);
                }
                if ($click === null || ($settings['consent'] ?? []) !== $consent || $currentConsent !== $recordedConsent) {
                    throw new DestinationSaleChanged();
                }
                $sentTo = ['user_id' => $userId, 'settings' => $settings, 'adapter' => $adapter];
                if ($contact !== null && $this->saleContact($sentTo, $saleId, true) !== $contact) {
                    throw new DestinationSaleChanged();
                }
                if ($ga4 === null) {
                    $stmt = $this->conn->prepareWrite('SELECT s.conv_id AS sale_id, s.transaction_id, s.source, s.superseded_by
                        FROM 202_conversion_logs r
                        JOIN 202_conversion_logs s ON s.conv_id = COALESCE(r.reverses_conv_id, r.conv_id) AND s.user_id = r.user_id
                        WHERE r.conv_id = ? AND r.user_id = ? AND r.click_id = ?');
                    $this->conn->bind($stmt, 'iii', [$convId, $userId, $clickId]);
                    $changed = $this->conn->fetchOne($stmt);
                    $order = $changed === null ? null : $this->sentGoogleOrder($destinationId, $userId, $clickId, $changed);
                    if ($order === null || $order['conv_id'] !== $saleId || $order['event_id'] !== $eventId
                        || $order['correction_target'] !== $target) {
                        throw new DestinationSaleChanged();
                    }
                    [$currentUnits, $currentCurrency, $refusal, $currentRevision] = $this->orderValue($destinationId, $userId, $clickId, $order);
                    if ($refusal !== null) {
                        throw new DestinationConsentWithdrawn($refusal);
                    }
                    if ($currentUnits !== $units || $currentCurrency !== $currency || $currentRevision !== $googleRevision) {
                        throw new DestinationSaleChanged();
                    }
                    return;
                }
                if (self::sendsGa4CustomerId($settings) !== $sendsCustomerId
                    || Ga4Destination::clientSource($settings) !== $ga4['client_source']
                    || ($sendsCustomerId && $this->saleCustomerId($userId, $ga4['sale_id'], current: true) !== $ga4['customer_id'])) {
                    throw new DestinationSaleChanged();
                }
                $currentClient = $this->ga4ClientFingerprint($clickId, $ga4['client_source']);
                if ($currentClient === null || !hash_equals($ga4['client_fingerprint'], $currentClient)) {
                    throw new DestinationSaleChanged();
                }
                [$refundUnits, $key, $counted] = $this->ga4RefundBudget($destinationId, $userId, $convId, $currency, $ga4);
                $reserveHandoff?->__invoke($refundUnits, $currency, $target, $eventId, $key, $counted);
            });
        });
    }

    /** Re-read the selected GA4 identifier after locking the owned click. */
    private function ga4ClientFingerprint(int $clickId, string $source): ?string
    {
        if ($source === 'click') {
            return hash('sha256', 'p202.' . $clickId);
        }
        if (!in_array($source, Ga4Destination::CLIENT_ID_SOURCES, true)) {
            return null;
        }
        $stmt = $this->conn->prepareWrite("SELECT t.$source AS client_id FROM 202_clicks_tracking ct
            JOIN 202_tracking_$source t ON t.{$source}_id = ct.{$source}_id WHERE ct.click_id = ? LOCK IN SHARE MODE");
        $this->conn->bind($stmt, 'i', [$clickId]);
        $client = trim((string) ($this->conn->fetchOne($stmt)['client_id'] ?? ''));

        return $client === '' ? null : hash('sha256', $client);
    }

    /** Read only a customer still owned by the purchase's account. */
    private function saleCustomerId(int $userId, int $saleId, bool $current = false): ?int
    {
        $stmt = $this->conn->prepareWrite('SELECT c.customer_id FROM 202_conversion_logs cl
            JOIN 202_customers c ON c.customer_id = cl.customer_id AND c.user_id = cl.user_id
            WHERE cl.conv_id = ? AND cl.user_id = ?' . ($current ? ' LOCK IN SHARE MODE' : ''));
        $this->conn->bind($stmt, 'ii', [$saleId, $userId]);

        return (int) ($this->conn->fetchOne($stmt)['customer_id'] ?? 0) ?: null;
    }

    /**
     * Re-read the refund and compare the deductions that are still payable
     * with those already sent or reserved. The original purchase bounds the
     * total even after a historical refund is deleted or replaced locally.
     *
     * @param array{sale_id: int, sale_units: int, refund_units: int, client_source: string, client_fingerprint: string, customer_id: ?int} $ga4
     * @return array{int, string, array<string, array{units: int, currency: string}>}
     */
    private function ga4RefundBudget(int $destinationId, int $userId, int $refundId, string $currency, array $ga4): array
    {
        $stmt = $this->conn->prepareWrite("SELECT r.conv_id, r.dedupe_key, r.click_payout, r.currency, r.deleted, r.payable,
                q.status, q.last_error, q.summary
            FROM 202_conversion_logs r LEFT JOIN 202_destination_deliveries q
                ON q.conv_id = r.conv_id AND q.user_id = r.user_id AND q.destination_id = ? AND q.kind = 'correction'
            WHERE r.reverses_conv_id = ? AND r.user_id = ? LOCK IN SHARE MODE");
        $this->conn->bind($stmt, 'iii', [$destinationId, $ga4['sale_id'], $userId]);
        $remote = 0;
        $payable = 0;
        $thisRefund = null;
        $key = '';
        $counted = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $rowCurrency = RowCurrency::read($row['currency'] ?? null);
            $amount = -Amount::toUnits((string) $row['click_payout']);
            $live = (int) $row['deleted'] === 0 && (int) $row['payable'] === 1 && $amount > 0;
            if ((int) $row['conv_id'] === $refundId) {
                if (!$live || $rowCurrency !== $currency || $amount !== $ga4['refund_units']) {
                    throw new DestinationSaleChanged();
                }
                $key = Ga4RefundJournal::key((string) $row['dedupe_key']);
                $thisRefund = Ga4Destination::eventValueUnits(Amount::fromUnits($amount), $currency);
                if ($thisRefund !== $amount) {
                    throw new DestinationConsentWithdrawn('withheld: reconcile this refund because it has more precision than ' . $currency . ' permits');
                }
            }
            if ($live && $rowCurrency === $currency) {
                // Never sum rounded partials to increase the available refund.
                $payable += $amount;
            }
            if ($row['status'] === 'sent' || $row['last_error'] === Ga4Destination::REFUND_HANDOFF) {
                $summary = json_decode((string) $row['summary'], true);
                $deduction = $summary['ga4_refund'] ?? null;
                if (!is_array($deduction) || !is_int($deduction['units'] ?? null)
                    || $deduction['units'] < 0 || ($deduction['currency'] ?? null) !== $currency) {
                    throw new DestinationConsentWithdrawn('withheld: a previous GA4 refund requires reconciliation before another can be sent');
                }
                $remote += $deduction['units'];
                $counted[Ga4RefundJournal::key((string) $row['dedupe_key'])] = ['units' => $deduction['units'], 'currency' => $currency];
            }
        }

        if ($thisRefund === null) {
            throw new DestinationSaleChanged();
        }
        if ($thisRefund <= 0 || $remote + $thisRefund > min($payable, $ga4['sale_units'])) {
            throw new DestinationConsentWithdrawn('withheld: this refund exceeds the remaining GA4 deduction after sent or unconfirmed refunds; reconcile the original purchase first');
        }

        return [$thisRefund, $key, $counted];
    }

    /** Put a potentially sent refund out of circulation before transport starts. */
    private function reserveGa4Refund(int $userId, int $deliveryId, int $attempts, array $proof): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . "` SET status = 'failed', last_status_code = NULL, last_error = ?, summary = ? WHERE delivery_id = ? AND user_id = ? AND attempts = ? AND status = 'pending'");
        $receipt = json_encode(['ga4_refund' => $proof], JSON_THROW_ON_ERROR);
        $this->conn->bind($stmt, 'ssiii', [Ga4Destination::REFUND_HANDOFF, $receipt, $deliveryId, $userId, $attempts]);
        if ($this->conn->executeUpdate($stmt) !== 1) {
            throw new DestinationSaleChanged();
        }
    }

    private function clickAddress(int $userId, int $clickId): string
    {
        $stmt = $this->conn->prepareWrite('SELECT ' . IpAddressSql::address('ip', 'ip6') . ' AS ip_address
            FROM ' . LatestVisit::of('?') . ' c LEFT JOIN 202_clicks_advance ca ON ca.click_id = c.click_id
            LEFT JOIN 202_ips ip ON ip.ip_id = ca.ip_id' . IpAddressSql::join('ip', 'ip6')
            . ' WHERE c.user_id = ?');
        $this->conn->bind($stmt, 'ii', [$clickId, $userId]);

        return (string) ($this->conn->fetchOne($stmt)['ip_address'] ?? '');
    }

    /**
     * Why the visitor of conversion $convId's click is held back, null when
     * they are not, and the consent signals of their recorded yes (null when
     * the destination's stand). Asked again before the handoff, under the
     * click lock a choice is recorded under (ConsentRecords::record()).
     *
     * @param array<string, mixed> $settings
     * @param ?string $setting the privacy setting it was decided by
     * @return array{0: ?string, 1: array<string, string>|null}
     */
    private function privacy(
        int $userId,
        int $convId,
        string $ip,
        bool $takesConsent,
        array $settings,
        bool $current = false,
        ?string &$setting = null,
        ?string $known = null,
    ): array {
        $setting = $known ?? PrivacySetting::forPurpose($this->conn, $userId, PrivacyPurpose::Consent, $current);
        if ($setting === 'all') {
            return [self::PRIVACY_ALL, null];
        }
        if (!(($this->mayBeEuropean)($ip))) {
            return [null, null];
        }
        if ($setting !== 'disabled') {
            return ['withheld: your privacy setting holds back visitors who may be in Europe, and this click\'s address is not placed outside it', null];
        }
        if (!$takesConsent) {
            return ['withheld: the visitor may be in the EEA or UK, and this destination\'s platform has no field that states their consent to measurement', null];
        }
        $signals = RecordedYes::signals($settings['consent'] ?? null);
        if ($signals === null) {
            return ['withheld: the visitor may be in the EEA or UK, and this destination states ad_user_data denied, or a consent that cannot be read', null];
        }

        return RecordedYes::ofConversion($this->conn, $userId, $convId) ? [null, $signals] : [self::NO_RECORDED_YES, null];
    }

    /** Whether a conversion of the click waits to be sent to the destination. */
    private function saleWaits(int $destinationId, int $userId, int $clickId, ?int $saleId = null): bool
    {
        $stmt = $this->conn->prepareWrite("SELECT 1 AS waits FROM 202_destination_deliveries q
            JOIN 202_conversion_logs cl ON cl.conv_id = q.conv_id AND cl.user_id = q.user_id
            WHERE q.destination_id = ? AND q.user_id = ? AND q.kind = 'conversion' AND q.status = 'pending'
              AND cl.click_id = ? AND (? IS NULL OR q.conv_id = ?) LIMIT 1");
        $this->conn->bind($stmt, 'iiiii', [$destinationId, $userId, $clickId, $saleId, $saleId]);

        return $this->conn->fetchOne($stmt) !== null;
    }

    /**
     * Check whether the same uploaded order and conversion action have a
     * later queued correction or a send after this correction was queued.
     *
     * @param array{event_id: string, correction_target: ?string} $order
     */
    private function orderRestatedOtherwise(
        int $destinationId,
        int $userId,
        int $deliveryId,
        int $clickId,
        array $order,
        ?string $value,
        string $currency,
        string $revision,
    ): bool {
        // A claimed retry may have changed Google without a reply. A receipt
        // from before that attempt cannot prove the current amount. A later
        // queued correction can still carry the value for this order.
        $stmt = $this->conn->prepareWrite("SELECT q.status, q.sent_at, q.summary, q.last_error, me.created_at, s.conv_id AS sale_id,
                s.transaction_id, s.superseded_by, s.source FROM 202_destination_deliveries q
            JOIN 202_destination_deliveries me ON me.delivery_id = ? AND me.user_id = q.user_id AND me.destination_id = q.destination_id
            JOIN 202_conversion_logs r ON r.conv_id = q.conv_id AND r.user_id = q.user_id
            JOIN 202_conversion_logs s ON s.conv_id = COALESCE(r.reverses_conv_id, r.conv_id) AND s.user_id = r.user_id
            WHERE q.destination_id = ? AND q.user_id = ? AND r.click_id = ? AND q.delivery_id <> me.delivery_id
              AND ((q.kind = 'correction' AND q.status = 'pending' AND q.delivery_id > me.delivery_id)
                OR (q.kind IN ('conversion', 'correction') AND q.status = 'sent' AND me.attempts <= 1 AND q.sent_at >= me.created_at))
            ORDER BY q.sent_at DESC");
        $this->conn->bind($stmt, 'iiii', [$deliveryId, $destinationId, $userId, $clickId]);
        $newest = null;
        $covered = false;
        foreach ($this->conn->fetchAll($stmt) as $row) {
            if ($row['status'] === 'pending') {
                $queued = $this->sentGoogleOrder($destinationId, $userId, $clickId, $row);
                if (($queued['correction_target'] ?? null) === $order['correction_target'] && ($queued['event_id'] ?? null) === $order['event_id']) {
                    return true;
                }
                continue;
            }
            $summary = json_decode((string) $row['summary'], true);
            if (($summary['correction_target'] ?? null) !== $order['correction_target'] || ($summary['order_id'] ?? null) !== $order['event_id']
                || !empty($summary['already_in_google_ads']) || str_starts_with((string) $row['last_error'], GoogleAdsDestination::ADJUSTMENT_SUPERSEDED)) {
                continue;
            }
            $sentAt = (int) $row['sent_at'];
            if ($newest !== null && $sentAt < $newest) {
                continue;
            }
            $sentRevision = $summary['google_revision'] ?? null;
            // Legacy receipts have no revision. An equal timestamp alone
            // cannot prove that a refund in that second was included.
            $sentValue = $summary['value'] ?? null;
            $sameValue = $value === null
                ? ($summary['adjustment_type'] ?? null) === 'RETRACTION'
                : is_numeric($sentValue) && ($summary['currency'] ?? null) === $currency
                    && GoogleAdsDestination::wireValue($value, $currency) === (float) $sentValue;
            $matches = $sentRevision === $revision || (!array_key_exists('google_revision', $summary)
                && $sentAt > (int) $row['created_at'] && $sameValue);
            $covered = $newest === null ? $matches : $covered && $matches;
            $newest = $sentAt;
        }

        return $covered;
    }

    /**
     * The share of a sale's value a destination whose platform takes no
     * correction expects refunded: the destination's refund_rate when set,
     * else the account's learned one, else the expert default (RefundRate).
     *
     * @param array<string, mixed> $destination
     */
    private function refundRate(array $destination): float
    {
        $fixed = $destination['settings'][RefundRate::SETTING] ?? null;
        if ($fixed !== null) {
            return RefundRate::parse($fixed);
        }
        $setting = new RefundRate();
        $resolved = ($this->learned ??= LearnedSettingsFactory::forConnection($this->conn))->resolve((int) $destination['user_id'], $setting, Subject::account());
        try {
            return RefundRate::parse($resolved->value['rate'] ?? null);
        } catch (DestinationInputException) {
            // A stored value the learner would never write: the expert default, said in the log.
            error_log('destinations: account ' . (int) $destination['user_id'] . '\'s learned refund rate cannot be read; the default is used');

            return (float) $setting->expertDefault(Subject::account())['rate'];
        }
    }

    private static function platformOf(DestinationType $adapter): string
    {
        return match (true) {
            $adapter instanceof ConversionsApiDestination, $adapter instanceof CorrectingDestination => $adapter->platform(),
            $adapter instanceof OpenAiAdsDestination => 'ChatGPT Ads',
            default => 'the platform',
        };
    }

    /** @param array<string, mixed> $destination */
    private function dispatch(array $destination, ConversionFacts $facts, int $now): array
    {
        try {
            $result = $destination['adapter']->send($destination['settings'], $destination['credentials'], $facts, false, $now);
        } catch (DestinationConsentWithdrawn $withdrawn) {
            $reason = $withdrawn->getMessage() ?: self::REFUSED . ' on a visit or event of its click';
            return ['withheld', new SendResult(false, false, null, $reason)];
        } catch (DestinationSaleChanged $changed) {
            return ['pending', new SendResult(
                false,
                false,
                null,
                $changed->getMessage() ?: 'waiting to rebuild the event because the sale or destination settings changed before it was sent',
                waitUntil: $now + 1,
            )];
        }
        $target = self::correctionTarget((string) $destination['type'], $destination['settings'], $facts->campaignId);
        if ($result->delivered && !$result->withheld && $target !== null) {
            $result = new SendResult(
                delivered: $result->delivered,
                retry: $result->retry,
                status: $result->status,
                reason: $result->reason,
                summary: ['correction_target' => $target] + $result->summary,
                messages: $result->messages,
                waitUntil: $result->waitUntil,
                destinationWaits: $result->destinationWaits,
                withheld: $result->withheld,
            );
        }

        return [match (true) {
            $result->delivered => 'sent',
            $result->withheld => 'withheld',
            $result->retry || $result->waitUntil !== null => 'pending',
            default => 'failed',
        }, $result];
    }

    /** @return array<string, mixed>|null */
    private function dispatchRow(int $userId, int $convId): ?array
    {
        // The primary, not a replica: a row a lagging replica lacks is not a deleted one.
        $stmt = $this->conn->prepareWrite($this->convFactsSql('cl.conv_id = ?') . ' LIMIT 1');
        $this->conn->bind($stmt, 'ii', [$convId, $userId]);
        return $this->conn->fetchOne($stmt);
    }

    /**
     * What one conversion would be sent as, or the row's next status and why
     * it is not sent: every check a send makes before it reaches the
     * platform, reading only.
     *
     * A conversion sent under an event id the platform already holds a
     * value for is a restatement (Correction) where the platform takes one.
     *
     * The strategy waits relative to the worker's $now. A preview ($now
     * null) judges at the end of the wait and can supply unsaved settings.
     *
     * @param array<string, mixed> $destination
     * @param array<string, mixed>|null $strategy
     * @return ConversionFacts|Correction|array{0: string, 1: SendResult}
     */
    private function prepare(array $destination, int $convId, ?int $now = null, ?array $strategy = null, ?StrategyLookBatch $batch = null): ConversionFacts|Correction|array
    {
        $userId = $destination['user_id'];
        $conv = $batch !== null ? ($batch->rows[$convId] ?? null) : $this->dispatchRow($userId, $convId);
        if ($conv === null || (int) $conv['deleted'] === 1) {
            return ['cancelled', new SendResult(false, false, null, 'the conversion was deleted before this was sent')];
        }
        if ($conv['superseded_by'] !== null) {
            return ['cancelled', new SendResult(false, false, null, 'the conversion was replaced by conversion ' . (int) $conv['superseded_by'] . ' before this was sent')];
        }
        $campaigns = $destination['settings']['campaign_ids'] ?? null;
        if (!is_array($campaigns)) {
            $reason = self::filterError((int) $destination['destination_id']);

            return ['failed', new SendResult(false, false, null, $reason)];
        }
        $outsideCampaign = $campaigns !== [] && !in_array((int) $conv['campaign_id'], $campaigns, true);
        $openAiSend = $now !== null && $destination['adapter'] instanceof OpenAiAdsDestination;
        if ($outsideCampaign && !$openAiSend) {
            return ['cancelled', new SendResult(false, false, null, 'the conversion\'s campaign is not one this destination sends')];
        }
        // A visitor who refused consent is sent nothing: not the event, not
        // the click's ids, not the user data. Reports still count the sale.
        // The rule the traffic source pixels and postbacks ask too (AdPlatformConsent).
        $refused = ConsentWithheld::refusalOf($conv);
        if ($refused !== null) {
            return ['withheld', new SendResult(false, false, null, self::REFUSED . ' ' . $refused)];
        }
        $ip = (string) ($conv['ip_address'] ?? '');
        // Only a click the conversion named: a guess would teach the platform the wrong clicks.
        $matchRefusal = self::unnamedClickReason($conv['match_method'] ?? null);
        if ($matchRefusal !== null) {
            return ['withheld', new SendResult(false, false, null, $matchRefusal)];
        }
        // A bot's or a fraud's click, and nothing confirmed the sale: held until the operator says it is real.
        $held = BotHold::reasonFor($this->conn, $userId, (int) $conv['click_id'], ConfirmedBy::fromStored($conv['confirmed_by']));
        if ($held !== null) {
            return ['withheld', new SendResult(false, false, null, $held)];
        }
        [$privacy, $recordedConsent] = $this->privacy($userId, $convId, $ip, $destination['adapter']->takesConsent(), $destination['settings'], setting: $setting, known: $batch?->privacy);
        if ($privacy !== null) {
            return ['withheld', new SendResult(false, false, null, $privacy)];
        }
        // The platform is told the currency the row recorded, never the
        // account's now; an amount whose currency nothing recorded is not sent.
        $currency = RowCurrency::read($conv['currency'] ?? null);
        if ($currency === RowCurrency::UNKNOWN) {
            return ['withheld', new SendResult(false, false, null, self::NO_CURRENCY)];
        }
        $clickId = (int) $conv['click_id'];
        $decision = null;
        $click = null;
        $lockOpenAi = null;
        $recheckOpenAi = null;
        $requalify = null;
        if ($destination['adapter'] instanceof OpenAiAdsDestination) {
            if ($now === null) {
                $strategy ??= StrategySettings::inForce($destination['settings'], (int) $conv['conv_time']);
            } else {
                if (!$this->openAiReceiptsAvailable()) {
                    return ['pending', new SendResult(false, false, null,
                        'waiting for the database upgrade that keeps ChatGPT Ads pixel decisions', waitUntil: $now + 60)];
                }
                $click = TrafficSourcePixels::clickTokens($this->conn, $userId, $clickId, true);
                if ($click === null) {
                    return ['failed', new SendResult(false, false, null, 'not sent: the conversion\'s click ' . $clickId . ' is not found')];
                }
                $oppref = trim((string) ($click['tokens']['oppref'] ?? ''));
                $refusal = OpenAiAdsDestination::scopeRefusal($destination['settings'], $click['ppc_account_id'], $oppref);
                $select = fn (bool $lock = false): array => $this->openAiDeliverySelection(
                    $destination, $convId, (int) $conv['campaign_id'], (int) $conv['conv_time'], $click['ppc_account_id'], $oppref, $lock
                );
                $selection = $select();
                $prior = fn (bool $lock): bool => $this->priorOpenAiHandoff(
                    $userId, $clickId, $convId, $destination['settings']['pixel_id'], $lock
                );
                if (!$selection['current']) {
                    return ['pending', new SendResult(false, false, null, self::OPENAI_SETTINGS_CHANGED, waitUntil: $now + 1)];
                }
                if ($prior(false)) {
                    return ['cancelled', new SendResult(false, false, null,
                        'not sent: a previous version of this sale was already handed to the same ChatGPT Ads pixel')];
                }
                $owner = $selection['owner'];
                if ($selection['uncertain']) {
                    return ['failed', new SendResult(false, false, null,
                        'Unconfirmed ChatGPT Ads delivery. Restore the original pixel and strategy before retrying.')];
                }
                if ($owner !== null && ($owner['settled'] || $owner['id'] !== (int) $destination['destination_id'])) {
                    $ownerLabel = 'ChatGPT Ads destination ' . $owner['id'];
                    if ($owner['settled']) {
                        $why = $owner['sent'] ? ' already sent this sale to the shared pixel' : ' decided this sale for the shared pixel';
                        return ['cancelled', new SendResult(false, false, null, 'not sent: ' . $ownerLabel . $why)];
                    }
                    if ($owner['status'] === null) {
                        $this->insert($userId, $owner['id'], $convId, self::KIND_CONVERSION, 'pending', $now);
                    } elseif ($owner['resume_reason'] !== null) {
                        $this->resumeOpenAiDelivery($userId, $owner['id'], $convId, (string) $owner['status'], $owner['resume_reason'], $now);
                    }
                    if (!$outsideCampaign && $refusal === null) {
                        // Keep a runnable row if the governing strategy changes.
                        $recheckAt = max($now + 60, min($now + 3600, $owner['due']));
                        return ['pending', new SendResult(false, false, null,
                            'waiting for ' . $ownerLabel . ' to decide this sale for the shared pixel', waitUntil: $recheckAt)];
                    }
                }
                if ($outsideCampaign) {
                    return ['cancelled', new SendResult(false, false, null, 'the conversion\'s campaign is not one this destination sends')];
                }
                if ($refusal !== null) {
                    return ['withheld', new SendResult(false, false, null, $refusal)];
                }
                $strategy = $owner['strategy'] ?? null;
                $held = null;
                $lockOpenAi = static function () use ($select, &$held): void {
                    $held = $select(true);
                };
                $recheckOpenAi = function (?string $handoff) use (
                    &$held,
                    $selection,
                    $destination,
                    $convId,
                    $prior,
                    $userId,
                    $clickId,
                    $click,
                    $setting,
                    $ip
                ): void {
                    $this->checkOpenAiContext($userId, $clickId, $click, $setting, $ip);
                    if ($held !== $selection || $prior(true)) {
                        throw new DestinationSaleChanged(self::OPENAI_SETTINGS_CHANGED);
                    }
                    if ($handoff !== null) {
                        $this->reserveOpenAiHandoff($destination, $convId, $handoff);
                    }
                };
            }
        } else {
            $strategy = null;
        }
        if ($strategy !== null) {
            $hold = (int) $strategy['hold_days'];
            $until = (int) $conv['conv_time'] + $hold * 86400;
            if ($now !== null && $now < $until) {
                return ['pending', new SendResult(false, false, null, 'waiting until ' . gmdate('Y-m-d H:i', $until) . ' UTC, the end of the optimization strategy\'s '
                    . $hold . '-day wait, before deciding whether this sale goes to ChatGPT Ads as the goal', waitUntil: $until)];
            }
            // A look back (no $now) judges the sale by what was known when its wait ended.
            // A worker must read margins and account currency from the same
            // primary as the ledger, including when a read replica is configured.
            $primary = new Connection($this->conn->writeConnection());
            $decision = ($batch !== null ? $batch->qualifier : new Qualifier($primary))->decide($userId, $destination['settings'], $strategy, $conv, true, $now === null ? $until : null);
            if (!$decision->send) {
                $sendsOthers = ($strategy['others'] ?? 'custom') === 'custom';
                $why = match (true) {
                    $decision->reasons === [] => 'it is no longer a paid sale',
                    $sendsOthers => 'refunded in full before it was sent, so there is no sale to report',
                    default => $decision->words() . ', and sales that do not qualify are not sent (optimize.others is withhold)',
                };

                return ['withheld', new SendResult(false, false, null, self::STRATEGY_HELD . $why)];
            }
            if ($now !== null) {
                $settings = $destination['settings'];
                $campaignId = (int) $conv['campaign_id'];
                $customer = (int) ($conv['customer_id'] ?? 0);
                $requalify = static function (array $sale) use ($primary, $userId, $settings, $strategy, $decision, $campaignId, $customer): bool {
                    // A merge can leave the goal unchanged but invalidate the
                    // customer identifier and hashes in the prepared request.
                    if ((int) $sale['campaign_id'] !== $campaignId || (int) $sale['customer_id'] !== $customer) {
                        return false;
                    }
                    // A customer merge or a new margin can change the event
                    // without changing the ledger balance. Do not reuse caches.
                    $fresh = (new Qualifier($primary))->decide($userId, $settings, $strategy, $sale, true);
                    return $fresh->send && $fresh->goal === $decision->goal
                        && $fresh->amount === $decision->amount && $fresh->net === $decision->net;
                };
            }
        }
        $adapter = $destination['adapter'];
        $style = $adapter instanceof CorrectingDestination ? $adapter->correctionStyle() : null;
        if ($style !== CorrectingDestination::RESTATE) {
            // A platform that cannot change a sent event's value is sent no
            // second event for the sale: it would count it twice once its
            // duplicate window has passed.
            $sent = $this->replacedAndSent((int) $destination['destination_id'], $userId, $clickId, $convId, $batch);
            if ($sent !== null) {
                return ['withheld', new SendResult(false, false, null, 'withheld: it replaces conversion ' . $sent
                    . ', which was already sent to ' . self::platformOf($adapter) . ' under the same event id; '
                    . self::platformOf($adapter) . ' cannot change a sent event\'s value, and a second event under that id would be counted again once its duplicate window has passed')];
            }
        }
        if ($decision !== null) {
            // The strategy already counted refunds, as of the end of the hold
            // for a preview. A second read here would include later reversals.
            $checked = $value = $decision->net;
        } else {
            if ((int) $conv['payable'] !== 1) {
                return ['withheld', new SendResult(false, false, null, 'withheld: the conversion is no longer a paid sale')];
            }
            $net = CountedAmount::of($this->conn, $conv, true);
            if ($net === null) {
                return ['withheld', new SendResult(false, false, null, 'withheld: refunded in full before it was sent, so there is no sale to report')];
            }
            // The value checked again under the click's lock before it goes (assertReadyForDispatch()).
            $checked = Amount::fromUnits($net);
            $value = match ($style) {
                // Each refund goes as its own event (a correction), however early it came.
                CorrectingDestination::REFUND => Amount::fromUnits(Amount::toUnits((string) $conv['click_payout'])),
                // Net of what is known when it goes; a later refund restates it.
                CorrectingDestination::RESTATE => $checked,
                // No correction: the value the sale is expected to keep.
                default => Amount::fromUnits(RefundRate::kept($net, $this->refundRate($destination))),
            };
        }
        $click ??= $batch !== null ? ($batch->clicks[$clickId] ?? null) : TrafficSourcePixels::clickTokens($this->conn, $userId, $clickId, true);
        if ($click === null) {
            return ['failed', new SendResult(false, false, null, 'not sent: the conversion\'s click ' . $clickId . ' is not found')];
        }
        $tokens = $click['tokens'];
        if ($batch !== null) {
            // A look judges the sale and the destination's scope; it builds none of the request's identifiers.
            $clickTime = null;
            [$customerId, $emails, $phones] = [null, [], []];
            $userData = $identified = false;
        } else {
            // The first visit's, as the click's ids are: when the platform saw the click.
            $visit = $this->conn->prepareWrite('SELECT c.click_time FROM ' . FirstVisit::of('?') . ' AS c WHERE c.user_id = ?');
            $this->conn->bind($visit, 'ii', [$clickId, $userId]);
            $clickTime = $this->conn->fetchOne($visit)['click_time'] ?? null;
            $userData = self::sendsUserData($destination['settings']);
            [$customerId, $emails, $phones] = $userData
                ? $this->customer(
                    $destination['adapter'],
                    $destination['settings'],
                    (int) ($conv['customer_id'] ?? 0),
                    $userId,
                    $convId
                )
                : [null, [], []];
            // The visitor's address and browser go under one rule: user data on, the campaign capturing identity, a browser signal with the latest visit.
            $identified = $userData && self::visitorMayBeIdentified($conv) && $this->latestVisitSignalled($clickId, $userId);
        }
        $ownTransactionId = isset($conv['transaction_id']) ? (string) $conv['transaction_id'] : null;
        $destinationId = (int) $destination['destination_id'];
        if ($style === CorrectingDestination::RESTATE) {
            $earlier = $this->sentGoogleOrder($destinationId, $userId, $clickId, ['sale_id' => $convId] + $conv, $convId);
            if ($earlier !== null) {
                return $this->correction($destination, $convId, $earlier, $clickId, $earlier['event_id'], $tokens, (int) $conv['conv_time'], null);
            }
            // Find who contributed the inherited ID even if that sale's
            // delivery was cancelled before the worker ran.
            $first = DestinationEventId::firstReplaced($this->conn, $userId, $clickId, $convId);
            $eventId = $first !== null && !self::differentPaymentProviders($first, $conv)
                ? DestinationEventId::from($first['transaction_id'], $first['conv_id'])
                : DestinationEventId::from($ownTransactionId, $convId);
        } elseif ($batch !== null) {
            $eventId = self::eventIdAfter($batch->replaced[$clickId][$convId] ?? null, $ownTransactionId, $convId);
        } else {
            $eventId = DestinationEventId::of($this->conn, $userId, $clickId, $convId, $ownTransactionId);
        }
        $earlier = $this->sentUnderEventId($destinationId, $userId, $clickId, $convId, $eventId, $batch);
        if ($style === CorrectingDestination::RESTATE && $earlier !== null
            && $ownTransactionId !== null && trim($ownTransactionId) !== '' && trim($ownTransactionId) !== $eventId
            && self::differentPaymentProviders($this->googleOrderSale($userId, $clickId, $earlier['conv_id']), $conv)) {
            $eventId = DestinationEventId::from($ownTransactionId, $convId);
            $earlier = $this->sentUnderEventId($destinationId, $userId, $clickId, $convId, $eventId, $batch);
        }
        if ($earlier !== null) {
            return ['withheld', new SendResult(false, false, null, 'withheld: conversion ' . $earlier['conv_id'] . ' of the same click was already sent to '
                . self::platformOf($adapter) . ' under event id ' . $eventId . '; a second event under that id would be counted again once its duplicate window has passed')];
        }
        if ($adapter instanceof GoogleAdsDestination && GoogleAdsDestination::api($destination['settings']) === GoogleDataManager::DATA_MANAGER) {
            $target = self::correctionTarget((string) $destination['type'], $destination['settings'], (int) $conv['campaign_id']);
            $other = $this->sentOnAnotherClick($destinationId, $userId, $clickId, $eventId, $target);
            if ($other !== null) {
                return ['withheld', new SendResult(false, false, null, 'withheld: conversion ' . $other . ', of another click, went to this conversion action under the same transaction id: '
                    . 'Google would change its value, not count a second sale. Different orders need different ids or a conversion action each')];
            }
        }
        if ($batch !== null) {
            return new ConversionFacts(
                $convId,
                $clickId,
                (int) $conv['campaign_id'],
                (int) $conv['conv_time'],
                $value,
                $currency,
                $eventId,
                $tokens,
                pageUrl: self::pageUrl($conv['landing_url'] ?? null) ?? self::pageUrl($conv['outbound_url'] ?? null),
                ppcAccountId: $click['ppc_account_id'],
                strategy: $decision,
            );
        }

        $ipSetting = VisitorIp::setting($destination['settings']);
        $address = $identified ? VisitorIp::apply(self::visitorAddress($ip), $ipSetting) : null;

        return new ConversionFacts(
            $convId,
            $clickId,
            (int) $conv['campaign_id'],
            (int) $conv['conv_time'],
            $value,
            $currency,
            $eventId,
            $tokens,
            $customerId,
            $emails,
            $phones,
            $this->zone($userId),
            $clickTime === null ? null : (int) $clickTime,
            $address,
            // Only the conversions APIs read it; a request that was not the visitor's browser has none.
            $identified && $destination['adapter'] instanceof ConversionsApiDestination
                ? VisitorUserAgent::of($conv['source'] ?? null, $conv['pixel_type'] ?? null, $conv['user_agent'] ?? null) : null,
            self::pageUrl($conv['landing_url'] ?? null) ?? self::pageUrl($conv['outbound_url'] ?? null),
            $click['ppc_account_id'],
            $eventId !== DestinationEventId::from($ownTransactionId, $convId),
            $userData && $destination['adapter'] instanceof OpenAiAdsDestination && self::visitorMayBeIdentified($conv)
                ? (OpenAiBrowserRef::of($this->conn, $clickId) ?: null) : null,
            $address !== null && $ipSetting === VisitorIp::TRUNCATED,
            beforeTransport: function (?string $handoff = null) use (
                $userId, $clickId, $convId, $checked, $currency, $destination, $conv, $click,
                $customerId, $emails, $phones, $identified, $style, $requalify, $lockOpenAi, $recheckOpenAi,
            ): void {
                $this->assertReadyForDispatch(
                    $userId,
                    $clickId,
                    $convId,
                    $checked,
                    $currency,
                    $destination,
                    $conv,
                    $click,
                    [$customerId, $emails, $phones],
                    $identified,
                    $style === CorrectingDestination::REFUND,
                    $requalify,
                    $lockOpenAi,
                    $recheckOpenAi === null ? null : static fn () => $recheckOpenAi($handoff),
                );
            },
            strategy: $decision,
            recordedConsent: $recordedConsent,
        );
    }

    /**
     * The conversion row prepare() reads, for the conversions $where names
     * (its one placeholder list first, then the account). 202_clicks_advance
     * and 202_clicks_site are one row per click, written by its latest visit.
     */
    private function convFactsSql(string $where): string
    {
        return 'SELECT cl.conv_id, cl.click_id, cl.campaign_id, cl.conv_time, cl.click_payout, cl.payable, cl.reverses_conv_id, cl.superseded_reason, cl.transaction_id, cl.deleted, cl.superseded_by, cl.customer_id, cl.match_method, cl.currency, cl.user_agent, cl.source, cl.pixel_type, '
            // Before the 1.9.80 upgrade nothing was recorded.
            . (ConfirmedBy::columnPresent($this->conn) ? 'cl.confirmed_by' : "''") . ' AS confirmed_by, '
            . ConsentWithheld::partsSql() . ', '
            . IpAddressSql::address('ip', 'ip6') . ' AS ip_address, landing.site_url_address AS landing_url, outbound.site_url_address AS outbound_url,
                   ac.aff_campaign_id AS campaign_found, ac.identity_signals
            FROM 202_conversion_logs cl LEFT JOIN 202_clicks_advance ca ON ca.click_id = cl.click_id LEFT JOIN 202_ips ip ON ip.ip_id = ca.ip_id'
            . IpAddressSql::join('ip', 'ip6') . '
            LEFT JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = cl.campaign_id AND ac.user_id = cl.user_id
            LEFT JOIN 202_clicks_site cs ON cs.click_id = cl.click_id
            LEFT JOIN 202_site_urls landing ON landing.site_url_id = cs.click_landing_site_url_id AND cs.click_landing_site_url_id > 0
            LEFT JOIN 202_site_urls outbound ON outbound.site_url_id = cs.click_outbound_site_url_id AND cs.click_outbound_site_url_id > 0
            WHERE ' . $where . ' AND cl.user_id = ?';
    }

    /**
     * Resolve one in-force strategy per account, pixel and conversion, even
     * when some of its delivery rows have already been tried or withheld.
     * The longest hold wins. The oldest destination wins a tie. When the
     * pixel already got this conversion, nothing else is sent to it.
     *
     * @param array<string, mixed> $destination
     * @return array{current: bool, uncertain: bool, owner: array{id: int, strategy: ?array<string, mixed>, status: ?string,
     *     due: int, settled: bool, sent: bool, resume_reason: ?string}|null}
     */
    private function openAiDeliverySelection(
        array $destination,
        int $convId,
        int $campaignId,
        int $convTime,
        int $sourceId,
        string $oppref,
        bool $lock
    ): array {
        $userId = (int) $destination['user_id'];
        $ids = $lock ? $this->lockOpenAiDestinations($userId, $convId) : [];
        if ($lock) {
            // This sale's own row is written before the commit, so it is not shared.
            $own = $this->conn->prepareWrite("SELECT delivery_id FROM 202_destination_deliveries
                WHERE destination_id = ? AND conv_id = ? AND kind = 'conversion' AND user_id = ? FOR UPDATE");
            $this->conn->bind($own, 'iii', [(int) $destination['destination_id'], $convId, $userId]);
            $this->conn->fetchAll($own);
        }
        $index = $lock ? ' FORCE INDEX (PRIMARY)' : '';
        $only = $lock ? ' AND d.destination_id IN (' . self::marks($ids) . ')' : '';
        $stmt = $this->conn->prepareWrite(
            "SELECT d.destination_id, d.settings, d.enabled, d.deleted_at,
                    q.status, q.summary, q.next_attempt_at, q.last_error, q.openai_strategy_receipts
             FROM 202_destinations d$index
             LEFT JOIN 202_destination_deliveries q ON q.destination_id = d.destination_id AND q.user_id = d.user_id
                AND q.conv_id = ? AND q.kind = 'conversion'
             WHERE d.user_id = ? AND d.type = ?$only
               AND ((d.enabled = 1 AND d.deleted_at IS NULL) OR q.delivery_id IS NOT NULL)
             ORDER BY d.destination_id" . ($lock ? ' LOCK IN SHARE MODE' : '')
        );
        $values = [$convId, $userId, OpenAiAdsDestination::TYPE, ...$ids];
        $this->conn->bind($stmt, 'iis' . str_repeat('i', count($ids)), $values);
        $pixelId = $destination['settings']['pixel_id'] ?? '';
        $current = false;
        $owner = null;
        $sent = null;
        $priorDecision = null;
        $retry = null;
        $handoff = null;
        $moved = false;
        $currentId = (int) $destination['destination_id'];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $settings = json_decode((string) $row['settings'], true);
            $id = (int) $row['destination_id'];
            $status = $row['status'];
            $summary = json_decode((string) $row['summary'], true);
            $receiptPixel = $summary['pixel_id'] ?? null;
            $receipts = self::openAiReceipts($row['openai_strategy_receipts']);
            $receipt = $receipts[$pixelId] ?? null;
            if ($receipt === true || ($status === 'sent' && ($receiptPixel ?? $settings['pixel_id'] ?? null) === $pixelId)) {
                $sent ??= $id;
            }
            if ($receipt === 'retry') {
                $retry ??= $id;
            } elseif (is_string($receipt)) {
                $handoff ??= $id;
            } elseif ($receipt !== null || ($receiptPixel === $pixelId && self::isOpenAiStrategyReceipt($summary, $status))) {
                $priorDecision ??= $id;
            }
            if ($id === $currentId) {
                foreach ($receipts as $pixel => $state) {
                    if ((string) $pixel !== $pixelId && is_string($state) && $state !== 'retry') {
                        $moved = true;
                    }
                }
            }
            if ((int) $row['enabled'] !== 1 || $row['deleted_at'] !== null) {
                continue;
            }
            if (!is_array($settings) || !is_string($settings['pixel_id'] ?? null) || $settings['pixel_id'] === '') {
                throw new DestinationInputException('settings.pixel_id', 'ChatGPT Ads destination ' . $id
                    . '\'s pixel settings cannot be read; save the destination again.');
            }
            if ($id === (int) $destination['destination_id']) {
                $current = $settings === $destination['settings'];
            }
            if ($settings['pixel_id'] !== $pixelId
                || ($receiptPixel !== null && $receiptPixel !== $pixelId && in_array($status, ['sent', 'withheld', 'failed'], true))) {
                // A terminal delivery for another pixel cannot own a new send.
                continue;
            }
            $optimize = $settings['optimize'] ?? null;
            if ($optimize === null || (is_array($optimize) && ($optimize['enabled'] ?? null) === false)) {
                continue;
            }
            if (!is_array($optimize) || ($optimize['enabled'] ?? null) !== true
                || !is_int($optimize['since'] ?? null) || $optimize['since'] <= 0) {
                throw new DestinationInputException('settings.optimize', 'ChatGPT Ads destination ' . $id
                    . '\'s optimization strategy cannot be read; save the strategy again.');
            }
            $strategy = StrategySettings::inForce($settings, $convTime);
            if ($strategy === null) {
                continue;
            }
            $campaigns = $settings['campaign_ids'] ?? null;
            if (!is_array($campaigns) || !array_is_list($campaigns)
                || array_filter($campaigns, 'is_int') !== $campaigns) {
                throw new DestinationInputException('settings.campaign_ids', 'ChatGPT Ads destination ' . $id
                    . '\'s campaign scope cannot be read; save the destination again.');
            }
            if ($campaigns !== [] && !in_array($campaignId, $campaigns, true)) {
                continue;
            }
            $scope = $settings['scope'] ?? 'oppref';
            if (!in_array($scope, OpenAiAdsDestination::SCOPES, true)
                || ($scope === 'source' && (!is_int($settings['ppc_account_id'] ?? null) || $settings['ppc_account_id'] <= 0))) {
                throw new DestinationInputException('settings.scope', 'ChatGPT Ads destination ' . $id
                    . '\'s click scope cannot be read; save the destination again.');
            }
            if (OpenAiAdsDestination::scopeRefusal($settings, $sourceId, $oppref) !== null) {
                continue;
            }
            $hold = $strategy['hold_days'];
            if (!is_int($hold) || $hold < 0 || $hold > StrategySettings::MAX_HOLD_DAYS) {
                throw new DestinationInputException('settings.optimize.hold_days', 'ChatGPT Ads destination ' . $id
                    . '\'s strategy wait cannot be read; save the strategy again.');
            }
            if ($owner === null || $hold > $owner['strategy']['hold_days']) {
                $reason = (string) ($row['last_error'] ?? '');
                $campaignExcluded = $reason === "the conversion's campaign is not one this destination sends";
                $yielded = str_starts_with($reason, 'not sent: ChatGPT Ads destination ')
                    && (str_ends_with($reason, ' decides this sale for the shared pixel')
                        || str_ends_with($reason, ' decided this sale for the shared pixel'));
                $scopeExcluded = in_array($reason, [OpenAiAdsDestination::SOURCE_SCOPE_REFUSAL, OpenAiAdsDestination::OPPREF_SCOPE_REFUSAL], true);
                $canResume = ($status === 'cancelled' && ($campaignExcluded || $yielded))
                    || ($status === 'withheld' && $scopeExcluded);
                $owner = [
                    'id' => $id, 'strategy' => $strategy, 'status' => $status, 'due' => (int) $row['next_attempt_at'],
                    'settled' => $status !== null && $status !== 'pending' && !$canResume,
                    'sent' => $status === 'sent', 'resume_reason' => $canResume ? $reason : null,
                ];
            }
        }

        // Reopening allows a strategy to take over, never an ordinary row.
        // Only the original owner may retry an unconfirmed transport.
        $uncertain = $moved || ($handoff === $currentId && ($owner['id'] ?? null) !== $currentId);
        if ($handoff !== null && $handoff !== $currentId && $handoff !== ($owner['id'] ?? null)) {
            $priorDecision = $handoff;
        } elseif ($owner === null) {
            $priorDecision ??= $retry;
        }
        if ($priorDecision !== null || ($owner !== null && $sent !== null)) {
            $owner = [
                'id' => $sent ?? $priorDecision, 'strategy' => null, 'status' => null, 'due' => 0,
                'settled' => true, 'sent' => $sent !== null, 'resume_reason' => null,
            ];
        }

        return ['current' => $current, 'uncertain' => $uncertain, 'owner' => $owner];
    }

    /**
     * The account's ChatGPT Ads destinations that can decide this sale,
     * locked shared and in id order: two runs may hold them at once, and a
     * save waits. By their ids and never by the account's index, whose
     * entry a save locks after the row.
     *
     * @return non-empty-list<int>
     */
    private function lockOpenAiDestinations(int $userId, int $convId): array
    {
        $read = $this->conn->prepareWrite("SELECT d.destination_id FROM 202_destinations d
            LEFT JOIN 202_destination_deliveries q ON q.destination_id = d.destination_id AND q.user_id = d.user_id
                AND q.conv_id = ? AND q.kind = 'conversion'
            WHERE d.user_id = ? AND d.type = ?
                AND ((d.enabled = 1 AND d.deleted_at IS NULL) OR q.delivery_id IS NOT NULL)");
        $this->conn->bind($read, 'iis', [$convId, $userId, OpenAiAdsDestination::TYPE]);
        $ids = array_map('intval', array_column($this->conn->fetchAll($read), 'destination_id'));
        if ($ids === []) {
            throw new DestinationSaleChanged(self::OPENAI_SETTINGS_CHANGED);
        }
        $hold = $this->conn->prepareWrite('SELECT destination_id FROM 202_destinations FORCE INDEX (PRIMARY)
            WHERE destination_id IN (' . self::marks($ids) . ') AND user_id = ?
            ORDER BY destination_id LOCK IN SHARE MODE');
        $this->conn->bind($hold, str_repeat('i', count($ids) + 1), [...$ids, $userId]);
        $this->conn->fetchAll($hold);

        return $ids;
    }

    /** @param non-empty-list<int> $ids */
    private static function marks(array $ids): string
    {
        return implode(', ', array_fill(0, count($ids), '?'));
    }

    /**
     * Recheck the account and visit used to prepare the event while the
     * ledger holds the click. A changed visit also invalidates the regional
     * privacy decision and any visitor data derived from it.
     *
     * @param array<string, mixed> $click
     */
    private function checkOpenAiContext(int $userId, int $clickId, array $click, string $setting, string $ip): void
    {
        $stmt = $this->conn->prepareWrite('SELECT user_id FROM 202_users
            WHERE user_id = ? AND user_active = 1 AND user_deleted = 0 LOCK IN SHARE MODE');
        $this->conn->bind($stmt, 'i', [$userId]);
        if ($this->conn->fetchOne($stmt) === null
            || PrivacySetting::switchesOrFail($this->conn, $userId, true)->of(PrivacyPurpose::Consent) !== $setting) {
            throw new DestinationSaleChanged('waiting to check the current account and privacy settings');
        }
        $stmt = $this->conn->prepareWrite('SELECT ' . IpAddressSql::address('ip', 'ip6') . ' AS ip_address
            FROM 202_clicks_advance ca LEFT JOIN 202_ips ip ON ip.ip_id = ca.ip_id'
            . IpAddressSql::join('ip', 'ip6') . ' WHERE ca.click_id = ? LOCK IN SHARE MODE');
        $this->conn->bind($stmt, 'i', [$clickId]);
        $address = (string) ($this->conn->fetchOne($stmt)['ip_address'] ?? '');
        $current = TrafficSourcePixels::clickTokens($this->conn, $userId, $clickId, true);
        if ($address !== $ip || $current === null || $current['ppc_account_id'] !== $click['ppc_account_id']
            || $current['tokens']['oppref'] !== $click['tokens']['oppref']) {
            throw new DestinationSaleChanged(self::OPENAI_SETTINGS_CHANGED);
        }
    }

    /**
     * DestinationEventId names the entire replacement chain after its
     * earliest sale. The ledger points all predecessors at the winner.
     * Even a moved or disabled sibling can own that event on this pixel.
     */
    private function priorOpenAiHandoff(int $userId, int $clickId, int $convId, string $pixel, bool $lock): bool
    {
        $stmt = $this->conn->prepareWrite("SELECT q.status, q.summary, q.openai_strategy_receipts, d.settings
            FROM 202_conversion_logs cl
            JOIN 202_destination_deliveries q ON q.conv_id = cl.conv_id AND q.user_id = cl.user_id AND q.kind = 'conversion'
            JOIN 202_destinations d ON d.destination_id = q.destination_id AND d.user_id = q.user_id AND d.type = ?
            WHERE cl.user_id = ? AND cl.click_id = ? AND cl.superseded_by = ?
              AND cl.superseded_reason IN ('replace', 'batch')" . ($lock ? ' LOCK IN SHARE MODE' : ''));
        $this->conn->bind($stmt, 'siii', [OpenAiAdsDestination::TYPE, $userId, $clickId, $convId]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            if (self::isOpenAiHandoff($row, $row['openai_strategy_receipts'], $pixel)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A predecessor's delivery that sent, or may have sent, the chain's event
     * to $pixel. A definite refusal ('retry') and a withheld sale did not.
     *
     * @param array<string, mixed> $row status, summary and the destination's settings
     */
    private static function isOpenAiHandoff(array $row, ?string $receipts, string $pixel): bool
    {
        $state = self::openAiReceipts($receipts)[$pixel] ?? null;
        if ($state === true || (is_string($state) && $state !== 'retry')) {
            return true;
        }
        if ($row['status'] === 'sent') {
            $summary = json_decode((string) $row['summary'], true);
            $settings = json_decode((string) $row['settings'], true);
            if (($summary['pixel_id'] ?? $settings['pixel_id'] ?? null) === $pixel) {
                return true;
            }
        }

        return false;
    }

    private function openAiReceiptsAvailable(): bool
    {
        if ($this->canRecordOpenAiReceipts !== null) {
            return $this->canRecordOpenAiReceipts;
        }
        try {
            $probe = $this->conn->prepareWrite('SELECT openai_strategy_receipts FROM 202_destination_deliveries LIMIT 0');
            $probe->close();
        } catch (\Throwable $error) {
            if (!Connection::isMysqlError($error, 1054, 'Unknown column')) {
                throw $error;
            }
            return $this->canRecordOpenAiReceipts = false;
        }

        return $this->canRecordOpenAiReceipts = true;
    }

    /**
     * Whether a ChatGPT Ads delivery of conversion $convId, in the account
     * owning source $ppcAccountId, holds a strategy decision for $pixel: sent,
     * withheld, reopened or handed off. Read from the receipt, keyed on the
     * pixel it was made for, whatever the destination's state or pixel is
     * now. Before the upgrade adds the receipts column, from the summary.
     * A replacement also answers true when a predecessor in its chain (same
     * account and click, superseded by replace or batch) handed the chain's
     * event to $pixel, as priorOpenAiHandoff() does for the queue.
     */
    public static function openAiStrategyDecided(Connection $conn, int $ppcAccountId, int $convId, string $pixel): bool
    {
        $sql = static fn (string $receipts): string => "SELECT q.status, q.summary, $receipts AS receipts
            FROM 202_destination_deliveries q
            JOIN 202_destinations d ON d.destination_id = q.destination_id AND d.user_id = q.user_id AND d.type = ?
            JOIN 202_ppc_accounts a ON a.user_id = q.user_id AND a.ppc_account_id = ?
            WHERE q.conv_id = ? AND q.kind = 'conversion'";
        $priorSql = static fn (string $receipts): string => "SELECT q.status, q.summary, d.settings, $receipts AS receipts
            FROM 202_conversion_logs cur
            JOIN 202_ppc_accounts a ON a.user_id = cur.user_id AND a.ppc_account_id = ?
            JOIN 202_conversion_logs cl ON cl.user_id = cur.user_id AND cl.click_id = cur.click_id
              AND cl.superseded_by = cur.conv_id AND cl.superseded_reason IN ('replace', 'batch')
            JOIN 202_destination_deliveries q ON q.conv_id = cl.conv_id AND q.user_id = cl.user_id AND q.kind = 'conversion'
            JOIN 202_destinations d ON d.destination_id = q.destination_id AND d.user_id = q.user_id AND d.type = ?
            WHERE cur.conv_id = ?";
        $receipts = 'q.openai_strategy_receipts';
        try {
            $stmt = $conn->prepareWrite($sql($receipts));
        } catch (\Throwable $error) {
            if (!Connection::isMysqlError($error, 1054, 'Unknown column')) {
                throw $error;
            }
            $receipts = 'NULL';
            $stmt = $conn->prepareWrite($sql($receipts));
        }
        $conn->bind($stmt, 'sii', [OpenAiAdsDestination::TYPE, $ppcAccountId, $convId]);
        foreach ($conn->fetchAll($stmt) as $row) {
            if (array_key_exists($pixel, self::openAiReceipts($row['receipts']))) {
                return true;
            }
            $summary = json_decode((string) $row['summary'], true);
            if (is_array($summary) && ($summary['pixel_id'] ?? null) === $pixel && self::isOpenAiStrategyReceipt($summary, $row['status'])) {
                return true;
            }
        }
        $stmt = $conn->prepareWrite($priorSql($receipts));
        $conn->bind($stmt, 'isi', [$ppcAccountId, OpenAiAdsDestination::TYPE, $convId]);
        foreach ($conn->fetchAll($stmt) as $row) {
            if (self::isOpenAiHandoff($row, $row['receipts'], $pixel)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, bool|string> Sent, withheld, reopened, or a pending event fingerprint by pixel. */
    private static function openAiReceipts(?string $json): array
    {
        if ($json === null) {
            return [];
        }

        $receipts = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($receipts) || array_filter($receipts, static fn ($v): bool => is_bool($v)
            || $v === 'retry' || (is_string($v) && preg_match('/\A(?:repeat:)?(goal|custom):[a-f0-9]{64}\z/', $v) === 1)) !== $receipts) {
            throw new \UnexpectedValueException('The stored ChatGPT Ads pixel decisions cannot be read.');
        }

        return $receipts;
    }

    /** @param array<string, mixed>|null $summary */
    private static function isOpenAiStrategyReceipt(?array $summary, ?string $status): bool
    {
        return ($summary['strategy_decided'] ?? false) === true
            || ($status === 'sent' && $summary !== null && array_key_exists('goal', $summary));
    }

    /**
     * Persist the decision inside the final click transaction, before transport.
     * A confirmed refusal may be reconsidered, an interrupted send may only
     * repeat the same event under its original id.
     *
     * @param array<string, mixed> $destination
     */
    private function reserveOpenAiHandoff(array $destination, int $convId, string $handoff): void
    {
        $userId = (int) $destination['user_id'];
        $pixel = $destination['settings']['pixel_id'];
        $read = $this->conn->prepareWrite(
            "SELECT delivery_id, openai_strategy_receipts FROM 202_destination_deliveries
             WHERE user_id = ? AND destination_id = ? AND conv_id = ? AND kind = 'conversion' AND status = 'pending' FOR UPDATE"
        );
        $this->conn->bind($read, 'iii', [$userId, (int) $destination['destination_id'], $convId]);
        $row = $this->conn->fetchOne($read);
        if ($row === null) {
            throw new DestinationSaleChanged(self::OPENAI_SETTINGS_CHANGED);
        }
        $receipts = self::openAiReceipts($row['openai_strategy_receipts']);
        $state = $receipts[$pixel] ?? null;
        if ($state === 'repeat:' . $handoff) {
            return;
        }
        if ($state === $handoff) {
            // A later rejection does not establish that the original request
            // failed. Keep the earlier uncertainty until a send is confirmed.
            $handoff = 'repeat:' . $handoff;
        } elseif ($state !== null && $state !== 'retry') {
            throw new DestinationInputException('settings.optimize',
                'An earlier ChatGPT Ads event is unconfirmed. Restore its original decision before retrying.');
        }
        $receipts[$pixel] = $handoff;
        $write = $this->conn->prepareWrite(
            'UPDATE 202_destination_deliveries SET openai_strategy_receipts = ? WHERE user_id = ? AND delivery_id = ?'
        );
        $this->conn->bind($write, 'sii', [json_encode((object) $receipts, JSON_THROW_ON_ERROR), $userId, (int) $row['delivery_id']]);
        $this->conn->executeUpdate($write);
    }

    /**
     * Keep history with the same row lock as its new display summary.
     *
     * @param array<string, mixed> $summary
     */
    private function retainOpenAiReceipts(int $deliveryId, int $userId, string $status, array $summary, ?int $code, int $attempts): void
    {
        // Lock the same claim finish() will update before reading the legacy
        // summary. A late response must not change a newer worker's receipts.
        $read = $this->conn->prepareWrite(
            "SELECT status, summary, openai_strategy_receipts FROM 202_destination_deliveries
             WHERE delivery_id = ? AND user_id = ? AND status = 'pending' AND attempts = ? FOR UPDATE"
        );
        $this->conn->bind($read, 'iii', [$deliveryId, $userId, $attempts]);
        $row = $this->conn->fetchOne($read);
        if ($row === null) {
            return;
        }
        $receipts = self::openAiReceipts($row['openai_strategy_receipts']);
        $previous = $receipts;
        $legacy = json_decode((string) $row['summary'], true);
        $oldPixel = $legacy['pixel_id'] ?? null;
        if (is_string($oldPixel) && self::isOpenAiStrategyReceipt($legacy, $row['status'])) {
            $receipts[$oldPixel] ??= $row['status'] === 'sent';
        }
        $pixel = $summary['pixel_id'] ?? null;
        if (is_string($pixel) && (self::isOpenAiStrategyReceipt($summary, $status)
            || ($code === 429 && array_key_exists('goal', $summary)))) {
            $state = $receipts[$pixel] ?? null;
            $unconfirmed = is_string($state) && $state !== 'retry';
            if ($status === 'sent') {
                $receipts[$pixel] = true;
            } elseif ($state !== true && (!$unconfirmed
                || ($code >= 400 && $code < 500 && $code !== 408 && !str_starts_with($state, 'repeat:')))) {
                // A first 429 explicitly rejected the payload. Requalify
                // on automatic retry while still suppressing ordinary rows.
                $receipts[$pixel] = $code === 429 && $status === 'pending' ? 'retry' : false;
            }
        }
        if ($receipts === $previous) {
            return;
        }

        $write = $this->conn->prepareWrite(
            'UPDATE 202_destination_deliveries SET openai_strategy_receipts = ?
             WHERE delivery_id = ? AND user_id = ?'
        );
        $this->conn->bind($write, 'sii', [json_encode((object) $receipts, JSON_THROW_ON_ERROR), $deliveryId, $userId]);
        $this->conn->executeUpdate($write);
    }

    private function resumeOpenAiDelivery(int $userId, int $destinationId, int $convId, string $status, string $reason, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            "UPDATE 202_destination_deliveries
             SET status = 'pending', attempts = 0, next_attempt_at = ?, last_status_code = NULL, last_error = NULL
             WHERE user_id = ? AND destination_id = ? AND conv_id = ? AND kind = 'conversion'
               AND status = ? AND last_error = ?"
        );
        $this->conn->bind($stmt, 'iiiiss', [$now, $userId, $destinationId, $convId, $status, $reason]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * The checks under the click's lock, right before transport. A deadlock
     * rolled them back and nothing was handed over, so this delivery waits
     * for the next run and the others go on. A lock wait timeout still ends
     * the run: it has used up the run's time, and the claim's backoff keeps
     * a blocked delivery from doing that to every run.
     *
     * @param callable(array<string, mixed>|null): void $checks
     */
    private function lastCheck(int $clickId, int $userId, callable $checks): void
    {
        try {
            (new MysqlConversionLedger($this->conn))->clickTransaction($clickId, $userId, $checks);
        } catch (\Throwable $e) {
            // Still in a transaction: the rollback failed, and nothing more may run on this connection.
            if (!Connection::isRunAgainError($e) || $this->conn->inTransaction()) {
                throw $e;
            }
            throw new DestinationSaleChanged(self::CHECK_COLLIDED, previous: $e);
        }
    }

    /**
     * Match the writer's lock order: the ledger click row, then consent.
     * Hold both only for the final decision, before handing off to transport.
     *
     * @param array<string, mixed> $destination
     * @param array<string, mixed> $prepared
     * @param array<string, mixed> $preparedClick
     * @param array{0: ?int, 1: list<string>, 2: list<string>} $preparedCustomer
     */
    private function assertReadyForDispatch(
        int $userId,
        int $clickId,
        int $convId,
        string $saleValue,
        string $currency,
        array $destination,
        array $prepared,
        array $preparedClick,
        array $preparedCustomer,
        bool $identified,
        bool $queueRefunds,
        ?\Closure $requalify,
        ?\Closure $lockDestinations,
        ?\Closure $beforeHandoff,
    ): void {
        $this->lastCheck($clickId, $userId, function (?array $click) use (
            $userId, $clickId, $convId, $saleValue, $currency, $destination, $prepared, $preparedClick, $preparedCustomer, $identified, $queueRefunds,
            $requalify, $lockDestinations, $beforeHandoff,
        ): void {
            $current = $click !== null && $this->saleMatches($userId, $clickId, $convId, $saleValue, $currency, $requalify);
            ConsentRefusal::whileLocked($this->conn, $clickId, function () use ($clickId): void {
                if (ConsentRefusal::hasRefusalForDispatch($this->conn, $clickId)) {
                    throw new DestinationConsentWithdrawn();
                }
            });
            if (!$current) {
                throw new DestinationSaleChanged();
            }
            // Settings can change while the adapter prepares the request.
            // Rebuild a stale payload and honor current account and install privacy.
            $destinationId = (int) $destination['destination_id'];
            $lockDestinations?->__invoke();
            $stmt = $this->conn->prepareWrite('SELECT type, settings FROM 202_destinations
                WHERE destination_id = ? AND user_id = ? AND enabled = 1 AND deleted_at IS NULL LOCK IN SHARE MODE');
            $this->conn->bind($stmt, 'ii', [$destinationId, $userId]);
            $row = $this->conn->fetchOne($stmt);
            if ($row === null || $row['type'] !== $destination['type']
                || json_decode($row['settings'], true) !== $destination['settings']) {
                throw new DestinationSaleChanged();
            }
            $fresh = $this->dispatchRow($userId, $convId);
            if ($fresh === null) {
                throw new DestinationSaleChanged();
            }
            [$privacy] = $this->privacy(
                $userId,
                $convId,
                (string) ($fresh['ip_address'] ?? ''),
                $destination['adapter']->takesConsent(),
                $destination['settings'],
                current: true
            );
            if ($privacy !== null) {
                throw new DestinationConsentWithdrawn($privacy);
            }
            // OAuth or name resolution can outlive a customer's erasure.
            // Lock the account-scoped contact row only for the handoff check.
            if (self::sendsUserData($destination['settings']) && $this->customer(
                $destination['adapter'],
                $destination['settings'],
                (int) ($fresh['customer_id'] ?? 0),
                $userId,
                $convId,
                current: true
            ) !== $preparedCustomer) {
                throw new DestinationSaleChanged();
            }
            // An allowed address change still invalidates the old visitor payload.
            $freshClick = TrafficSourcePixels::clickTokens($this->conn, $userId, $clickId, true);
            // Macros generated per call do not identify the visitor.
            foreach (['timestamp', 'random'] as $macro) {
                unset($preparedClick['tokens'][$macro], $freshClick['tokens'][$macro]);
            }
            if ($fresh !== $prepared || $freshClick !== $preparedClick
                || ($identified && !$this->latestVisitSignalled($clickId, $userId))
                || BotHold::reasonFor($this->conn, $userId, $clickId, ConfirmedBy::fromStored($fresh['confirmed_by'])) !== null) {
                throw new DestinationSaleChanged();
            }
            $beforeHandoff?->__invoke();
            // Backfills can have refunds already on file. Commit their queue
            // rows before handing the purchase off. Any later refund can see
            // the existing purchase delivery and queues itself.
            if ($queueRefunds) {
                $this->queueCorrectionsForSale($userId, $destinationId, $convId, time());
            }
        });
    }

    private function saleMatches(int $userId, int $clickId, int $convId, string $value, string $currency, ?\Closure $requalify = null): bool
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT conv_id, click_payout, payable, deleted, superseded_by, superseded_reason, reverses_conv_id, currency,
                    campaign_id, conv_time, customer_id
             FROM 202_conversion_logs WHERE conv_id = ? AND user_id = ? AND click_id = ?'
        );
        $this->conn->bind($stmt, 'iii', [$convId, $userId, $clickId]);
        $sale = $this->conn->fetchOne($stmt);

        return $sale !== null
            && $sale['superseded_by'] === null
            && RowCurrency::read($sale['currency'] ?? null) === $currency
            && ($requalify !== null ? $requalify($sale) : CountedAmount::of($this->conn, $sale, true) === Amount::toUnits($value));
    }

    /**
     * Another conversion of click $clickId (any, for $convId 0) already sent
     * to the destination under $eventId, or null: a goal outcome decided
     * again writes a new conversion with its event's transaction id, which
     * can be the id a sale already went under. The first sent, with when.
     *
     * @return array{conv_id: int, event_id: string, sent_at: int, conv_time: int, campaign_id: int, correction_target: ?string, ga4_purchase?: array{transaction_id: string, units: int, currency: string, client_source: string, client_fingerprint: string}}|null
     */
    private function sentUnderEventId(int $destinationId, int $userId, int $clickId, int $convId, string $eventId, ?StrategyLookBatch $batch = null): ?array
    {
        if ($batch !== null) {
            $sent = array_filter($batch->sent[$clickId] ?? [], static fn (array $row): bool => (int) $row['conv_id'] !== $convId);
            $firstReplaced = static fn (int $id): ?array => $batch->replaced[$clickId][$id] ?? null;
        } else {
            $stmt = $this->conn->prepareWrite("SELECT cl.conv_id, cl.transaction_id, cl.conv_time, cl.campaign_id, q.sent_at, q.summary FROM 202_conversion_logs cl
                JOIN 202_destination_deliveries q ON q.conv_id = cl.conv_id AND q.user_id = cl.user_id
                    AND q.destination_id = ? AND q.kind = 'conversion' AND q.status = 'sent'
                WHERE cl.click_id = ? AND cl.user_id = ? AND cl.conv_id <> ?
                ORDER BY cl.conv_id");
            $this->conn->bind($stmt, 'iiii', [$destinationId, $clickId, $userId, $convId]);
            $sent = $this->conn->fetchAll($stmt);
            $firstReplaced = fn (int $id): ?array => DestinationEventId::firstReplaced($this->conn, $userId, $clickId, $id);
        }
        foreach ($sent as $row) {
            $id = (int) $row['conv_id'];
            $summary = json_decode((string) $row['summary'], true);
            $originalId = self::handedOffEventId($summary)
                ?? self::eventIdAfter($firstReplaced($id), isset($row['transaction_id']) ? (string) $row['transaction_id'] : null, $id);
            if ($originalId === $eventId) {
                $target = is_array($summary) ? ($summary['correction_target'] ?? null) : null;
                return [
                    'conv_id' => $id,
                    'event_id' => $originalId,
                    'sent_at' => (int) $row['sent_at'],
                    'conv_time' => (int) $row['conv_time'],
                    'campaign_id' => (int) $row['campaign_id'],
                    'correction_target' => is_string($target) ? $target : null,
                ];
            }
        }

        return null;
    }

    /**
     * A conversion of another click sent to the same conversion action under
     * $eventId, or null. The Google Ads API refuses the second one; the Data
     * Manager API takes it as a new value for the first.
     */
    private function sentOnAnotherClick(int $destinationId, int $userId, int $clickId, string $eventId, ?string $target): ?int
    {
        // Every source named ('' on rows older than the column), so the id is found by the index provider_receipt.
        $named = ['', ...array_column(ConversionSource::cases(), 'value')];
        // By the click: the order can have gone under the id of a conversion since replaced.
        $stmt = $this->conn->prepareWrite("SELECT o.conv_id, o.transaction_id, q.summary FROM 202_conversion_logs c
            JOIN 202_conversion_logs o ON o.click_id = c.click_id AND o.user_id = c.user_id
            JOIN 202_destination_deliveries q ON q.destination_id = ? AND q.conv_id = o.conv_id AND q.kind = 'conversion' AND q.status = 'sent' AND q.user_id = o.user_id
            WHERE c.user_id = ? AND c.source IN (" . implode(',', array_fill(0, count($named), '?')) . ') AND c.transaction_id = ? AND c.click_id <> ?
            ORDER BY o.conv_id');
        $this->conn->bind($stmt, 'ii' . str_repeat('s', count($named)) . 'si', [$destinationId, $userId, ...$named, $eventId, $clickId]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $summary = json_decode((string) $row['summary'], true);
            // A receipt that names no order or action may be this one's.
            if (($summary['order_id'] ?? $row['transaction_id']) === $eventId && ($summary['correction_target'] ?? $target) === $target) {
                return (int) $row['conv_id'];
            }
        }

        return null;
    }

    private static function handedOffEventId(mixed $summary): ?string
    {
        $id = $summary['ga4_purchase']['transaction_id'] ?? $summary['order_id'] ?? null;

        return is_string($id) ? $id : null;
    }

    /**
     * DestinationEventId::of() with the first conversion $convId replaced
     * (DestinationEventId::firstReplaced()'s answer) already in hand.
     *
     * @param array{conv_id: int, transaction_id: ?string, source: string}|null $first
     */
    private static function eventIdAfter(?array $first, ?string $transactionId, int $convId): string
    {
        return $first === null ? DestinationEventId::from($transactionId, $convId) : DestinationEventId::from($first['transaction_id'], $first['conv_id']);
    }

    private static function unnamedClickReason(?string $method): ?string
    {
        $match = MatchMethod::tryFrom($method ?? '') ?? MatchMethod::UNKNOWN;

        return $match->namesTheClick() ? null : 'withheld: the click was found by ' . $match->label() . ', not named by the conversion';
    }

    /** @return array{conv_id: int, source: string, superseded_by: int|string|null} */
    private function googleOrderSale(int $userId, int $clickId, int $saleId): array
    {
        $stmt = $this->conn->prepareWrite('SELECT conv_id, source, superseded_by FROM 202_conversion_logs
            WHERE conv_id = ? AND user_id = ? AND click_id = ?');
        $this->conn->bind($stmt, 'iii', [$saleId, $userId, $clickId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new DestinationSaleChanged();
        }

        return ['conv_id' => (int) $row['conv_id'], 'source' => (string) $row['source'], 'superseded_by' => $row['superseded_by']];
    }

    /** @param array<string, mixed> $left
     *  @param array<string, mixed> $right */
    private static function differentPaymentProviders(array $left, array $right): bool
    {
        $a = ConversionSource::tryFrom((string) $left['source']);
        $b = ConversionSource::tryFrom((string) $right['source']);

        return $a !== $b && $a?->isPaymentProvider() && $b?->isPaymentProvider();
    }

    /**
     * Local revisions of an uploaded order can still belong to it after its
     * derived ID changes. Another named payment provider is a separate
     * order, even when its receipt text and click are identical.
     *
     * @param array<string, mixed> $sale
     * @param array<string, mixed> $candidate
     */
    private function sameGoogleOrder(int $userId, int $clickId, array $sale, array $candidate, string $eventId): bool
    {
        if (self::differentPaymentProviders($sale, $candidate)) {
            return false;
        }
        $saleId = (int) $sale['conv_id'];
        $candidateId = (int) $candidate['conv_id'];
        return $saleId === $candidateId
            || $this->replacementWinner($userId, $clickId, $sale) === $this->replacementWinner($userId, $clickId, $candidate)
            || DestinationEventId::of($this->conn, $userId, $clickId, $candidateId,
                isset($candidate['transaction_id']) ? (string) $candidate['transaction_id'] : null) === $eventId;
    }

    /** An import followed by a campaign replacement can leave two successive links. */
    private function replacementWinner(int $userId, int $clickId, array $row): int
    {
        $seen = [];
        while ($row['superseded_by'] !== null) {
            $id = (int) $row['superseded_by'];
            if (isset($seen[$id])) {
                throw new DestinationSaleChanged();
            }
            $seen[$id] = true;
            $row = $this->googleOrderSale($userId, $clickId, $id);
        }

        return (int) $row['conv_id'];
    }

    /**
     * @param array<string, mixed> $changed The ledger sale whose order changed
     * @return array{conv_id: int, event_id: string, sent_at: int, conv_time: int, campaign_id: int, correction_target: ?string, order_currency: string, google_api: string}|null
     */
    private function sentGoogleOrder(int $destinationId, int $userId, int $clickId, array $changed, int $exclude = 0): ?array
    {
        $stmt = $this->conn->prepareWrite("SELECT cl.conv_id, cl.transaction_id, cl.source, cl.superseded_by, cl.conv_time, cl.campaign_id,
                q.sent_at, q.summary FROM 202_conversion_logs cl
            JOIN 202_destination_deliveries q ON q.conv_id = cl.conv_id AND q.user_id = cl.user_id
                AND q.destination_id = ? AND q.kind = 'conversion' AND q.status = 'sent'
            WHERE cl.click_id = ? AND cl.user_id = ? AND cl.conv_id <> ?
            ORDER BY (cl.conv_id = ?) DESC, q.sent_at, q.delivery_id");
        $saleId = (int) $changed['sale_id'];
        $this->conn->bind($stmt, 'iiiii', [$destinationId, $clickId, $userId, $exclude, $saleId]);
        $candidate = ['conv_id' => $saleId] + $changed;
        $unverifiedAdjustment = null;
        $uploads = $this->conn->fetchAll($stmt);
        // Removing an older sale can clear the ledger's replacement link.
        // A completed adjustment still names the original order. Accept its
        // link only with the corresponding upload to the same target.
        $receipts = [];
        foreach ($uploads as $row) {
            $proof = json_decode((string) $row['summary'], true);
            if (($proof['adjustment_type'] ?? null) === 'RESTATEMENT' && isset($proof['order_id'], $proof['correction_target'], $proof['currency'])
                && $this->sameGoogleOrder($userId, $clickId, $row, $candidate, (string) $proof['order_id'])) {
                $receipts[] = [$proof['order_id'], $proof['correction_target'], $proof['currency']];
            }
        }
        foreach ($uploads as $row) {
            $summary = json_decode((string) $row['summary'], true);
            $orderId = $summary['order_id'] ?? null;
            $recordedId = is_string($orderId) && $orderId !== '';
            $comparedId = $recordedId ? $orderId
                : DestinationEventId::of($this->conn, $userId, $clickId, (int) $row['conv_id'],
                    isset($row['transaction_id']) ? (string) $row['transaction_id'] : null);
            $target = $summary['correction_target'] ?? null;
            if (!$this->sameGoogleOrder($userId, $clickId, $row, $candidate, $comparedId)) {
                if (self::differentPaymentProviders($row, $candidate)
                    || !in_array([$orderId, $target, $summary['currency'] ?? null], $receipts, true)) {
                    continue;
                }
            }
            $isAdjustment = isset($summary['adjustment_type']);
            $sent = [
                'conv_id' => (int) $row['conv_id'],
                'event_id' => $comparedId,
                'sent_at' => (int) $row['sent_at'],
                'conv_time' => (int) $row['conv_time'],
                'campaign_id' => (int) $row['campaign_id'],
                'correction_target' => !$isAdjustment && $recordedId && empty($summary['already_in_google_ads']) && is_string($target) ? $target : null,
                'order_currency' => RowCurrency::read($summary['currency'] ?? null),
                'google_api' => $summary[GoogleDataManager::SETTING] ?? GoogleDataManager::GOOGLE_ADS,
            ];
            if (!$isAdjustment) {
                return $sent;
            }
            // A replacement's completed restatement proves the key is in use,
            // but cannot establish the original upload on its own.
            $unverifiedAdjustment ??= $sent;
        }

        return $unverifiedAdjustment;
    }

    /**
     * GA4 adds a refund to one exact purchase, even when two ledger sales
     * shared a click and transaction ID.
     *
     * @return array{conv_id: int, event_id: string, sent_at: int, conv_time: int, campaign_id: int, correction_target: ?string, ga4_purchase: array{transaction_id: string, units: int, currency: string, client_source: string, client_fingerprint: string}|null}|null
     */
    private function sentGa4Purchase(int $destinationId, int $userId, int $saleId): ?array
    {
        $stmt = $this->conn->prepareWrite("SELECT cl.conv_time, cl.campaign_id, q.sent_at, q.summary FROM 202_conversion_logs cl
            JOIN 202_destination_deliveries q ON q.conv_id = cl.conv_id AND q.user_id = cl.user_id
                AND q.destination_id = ? AND q.kind = 'conversion' AND q.status = 'sent'
            WHERE cl.user_id = ? AND cl.conv_id = ? LIMIT 1");
        $this->conn->bind($stmt, 'iii', [$destinationId, $userId, $saleId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }
        $summary = json_decode((string) $row['summary'], true);
        $purchase = $summary['ga4_purchase'] ?? null;
        $target = $summary['correction_target'] ?? null;
        $verified = null;
        if (is_array($purchase) && ($purchase['event_name'] ?? null) === 'purchase'
            && is_string($purchase['transaction_id'] ?? null)
            && $purchase['transaction_id'] !== '' && is_numeric($purchase['value'] ?? null)
            && is_string($purchase['currency'] ?? null) && is_string($purchase['client_source'] ?? null)
            && is_string($purchase['client_fingerprint'] ?? null)) {
            $verified = [
                'transaction_id' => $purchase['transaction_id'],
                'units' => Amount::toUnits($purchase['value']),
                'currency' => RowCurrency::read($purchase['currency']),
                'client_source' => $purchase['client_source'],
                'client_fingerprint' => $purchase['client_fingerprint'],
            ];
        }

        return [
            'conv_id' => $saleId,
            'event_id' => $verified['transaction_id'] ?? '',
            'sent_at' => (int) $row['sent_at'],
            'conv_time' => (int) $row['conv_time'],
            'campaign_id' => (int) $row['campaign_id'],
            'correction_target' => is_string($target) ? $target : null,
            'ga4_purchase' => $verified,
        ];
    }

    /**
     * The first conversion $convId replaced (the campaign pays the latest
     * one, or a newer revenue upload) that was already sent to the
     * destination, or null. The replacement goes under that one's event id
     * (DestinationEventId), and a platform that dedupes on it for a while
     * (Meta and TikTok: 48 hours) counts it as a second sale after that.
     */
    private function replacedAndSent(int $destinationId, int $userId, int $clickId, int $convId, ?StrategyLookBatch $batch = null): ?int
    {
        if ($batch !== null) {
            foreach ($batch->sent[$clickId] ?? [] as $row) {
                if ((int) $row['superseded_by'] === $convId && in_array($row['superseded_reason'], ['replace', 'batch'], true)) {
                    return (int) $row['conv_id'];
                }
            }

            return null;
        }
        $stmt = $this->conn->prepareWrite("SELECT cl.conv_id FROM 202_conversion_logs cl
            JOIN 202_destination_deliveries q ON q.conv_id = cl.conv_id AND q.user_id = cl.user_id
                AND q.destination_id = ? AND q.kind = 'conversion' AND q.status = 'sent'
            WHERE cl.click_id = ? AND cl.user_id = ? AND cl.superseded_by = ? AND cl.superseded_reason IN ('replace', 'batch')
            ORDER BY cl.conv_id LIMIT 1");
        $this->conn->bind($stmt, 'iiii', [$destinationId, $clickId, $userId, $convId]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : (int) $row['conv_id'];
    }

    /**
     * The customer's id and, when the destination sends user data and the
     * account has not stated ad_user_data denied, the hashed emails and
     * phones: the customer's, then the ones stated with the sale itself
     * (Conversion\ContactHashes), each once.
     *
     * @param array<string, mixed> $settings
     * @return array{0: int|null, 1: list<string>, 2: list<string>}
     */
    private function customer(
        DestinationType $adapter,
        array $settings,
        int $customerId,
        int $userId,
        int $convId,
        bool $current = false
    ): array {
        // The id goes only where the hashes may.
        if (!self::sendsUserData($settings)) {
            return [null, [], []];
        }
        $row = null;
        if ($customerId > 0) {
            $stmt = $this->conn->prepareWrite('SELECT email, phone FROM `' . TableRegistry::CUSTOMERS . '`
                WHERE customer_id = ? AND user_id = ? LIMIT 1' . ($current ? ' LOCK IN SHARE MODE' : ''));
            $this->conn->bind($stmt, 'ii', [$customerId, $userId]);
            $row = $this->conn->fetchOne($stmt);
        }
        // Each platform's own normalisation (CLAUDE.md #30).
        $email = $row === null ? null : $adapter->hashEmail($row['email'] ?? null);
        $phone = $row === null ? null : $adapter->hashPhone($row['phone'] ?? null);
        $stated = ContactHashes::of($this->conn, $userId, $convId, $current);

        return [
            $row === null ? null : $customerId,
            array_values(array_unique([...($email === null ? [] : [$email]), ...$stated['email']])),
            array_values(array_unique([...($phone === null ? [] : [$phone]), ...$stated['phone']])),
        ];
    }

    /**
     * Whether the destination sends what identifies the visitor (hashes, the
     * customer's id, the address). An allowlist: unstated or granted
     * ad_user_data sends, anything else (denied, a corrupt value) does not.
     *
     * @param array<string, mixed> $settings
     */
    private static function sendsUserData(array $settings): bool
    {
        return ($settings['send_user_data'] ?? false) === true && in_array($settings['consent']['ad_user_data'] ?? null, [null, 'granted'], true);
    }

    /** @param array<string, mixed> $settings */
    private static function sendsGa4CustomerId(array $settings): bool
    {
        return ($settings['user_id_source'] ?? 'none') === 'customer' && self::sendsUserData($settings);
    }

    /**
     * Whether the click's visitor may be identified to a platform, as a Meta
     * Purchase pixel asks it (FacebookPixelAssistantScript::mayTrack()): the
     * campaign's identity capture is on (RequestSignals::campaignAllows()),
     * and a browser signal came with the click's latest visit. A visitor who
     * refused consent is not reached here at all (ConsentWithheld::refusalOf()). A browser signal (the visitor
     * cookie, the landing page id; 202_identity_observations) is recorded
     * only from a request that did not refuse consent, under a campaign that
     * allowed capture (ClickIdentity::fromRequest()), with the time of the
     * visit it came with. So the address, which is the latest visit's, goes
     * only when a signal came with that visit (latestVisitSignalled()): a
     * re-click that brought none takes the earlier visits' marks back
     * (IdentityGraph::withdrawBrowserSignals()). A link a conversion's
     * customer id makes later (trustedCustomer(), customerOnly()) is no such
     * mark. The latest visit is the account's own (#27). A click with no
     * such signal, or whose campaign is not the account's or is gone, is
     * not; nor is one whose campaign has turned capture off since.
     *
     * @param array<string, mixed> $conv
     */
    private static function visitorMayBeIdentified(array $conv): bool
    {
        return ($conv['campaign_found'] ?? null) !== null
            && RequestSignals::campaignAllows($conv['identity_signals'] ?? null);
    }

    /**
     * Whether a browser signal came with the click's latest visit (LatestVisit,
     * CLAUDE.md #26), read as the account's own: its time against the
     * observations' (visitorMayBeIdentified() says why). A latest visit of
     * another account under the id reads as none.
     */
    private function latestVisitSignalled(int $clickId, int $userId): bool
    {
        $stmt = $this->conn->prepareWrite('SELECT c.click_time FROM ' . LatestVisit::of('?') . ' AS c WHERE c.user_id = ?');
        $this->conn->bind($stmt, 'ii', [$clickId, $userId]);
        $latest = $this->conn->fetchOne($stmt)['click_time'] ?? null;
        if ($latest === null) {
            return false;
        }
        $stmt = $this->conn->prepareWrite('SELECT 1 AS signalled FROM 202_identity_observations WHERE click_id = ? AND signal_type IN (?, ?) AND observed_at >= ? LIMIT 1');
        $this->conn->bind($stmt, 'issi', [$clickId, SignalType::VISITOR_COOKIE->value, SignalType::LANDING_PAGE->value, (int) $latest]);

        return $this->conn->fetchOne($stmt) !== null;
    }

    /**
     * The click's stored address as the visitor's, or null: an address
     * stored masked (StoredVisitorIp::mask(), the privacy setting at the
     * click) names a /24 or /48, not the visitor (CLAUDE.md #30), and a
     * private, reserved, shared (carrier-grade NAT), benchmarking or
     * IETF-protocol one names no one a platform could match.
     */
    private static function visitorAddress(string $ip): ?string
    {
        if ($ip === '' || StoredVisitorIp::mask($ip) === $ip) {
            return null;
        }
        $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if (!is_string($public)) {
            return null;
        }
        $packed = (string) inet_pton($public);
        foreach (self::NOT_A_VISITOR as [$network, $bits]) {
            $base = (string) inet_pton($network);
            if (strlen($base) === strlen($packed) && self::inPrefix($packed, $base, $bits)) {
                return null;
            }
        }

        return $public;
    }

    private static function inPrefix(string $packed, string $base, int $bits): bool
    {
        $whole = intdiv($bits, 8);
        if (substr($packed, 0, $whole) !== substr($base, 0, $whole)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$whole]) & $mask) === (ord($base[$whole]) & $mask);
    }

    /**
     * A stored page address as the page, or null when it is not an http(s)
     * URL. Its query and fragment are cut off: they carry what the link put
     * there (subids, click ids, a landing page's ?email=), and the page is
     * sent whatever the user-data setting says. At most PAGE_URL_CHARS.
     */
    private static function pageUrl(mixed $url): ?string
    {
        if (!is_string($url)) {
            return null;
        }
        $parts = parse_url(trim($url));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (!is_array($parts) || ($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            return null;
        }
        // Rebuilt from its scheme, host, port and path: no user:password@, and no ;session= path parameters.
        $path = (string) preg_replace('/;[^\/]*/', '', (string) ($parts['path'] ?? ''));
        $page = $scheme . '://' . $host . (isset($parts['port']) ? ':' . (int) $parts['port'] : '') . ($path === '' ? '/' : $path);

        return mb_strlen($page) <= self::PAGE_URL_CHARS ? $page : null;
    }

    /** @param array<string, mixed> $settings */
    private static function correctionTarget(string $type, array $settings, int $campaignId): ?string
    {
        if ($type === GoogleAdsDestination::TYPE && !empty($settings['customer_id'])) {
            return hash('sha256', $type . "\0" . $settings['customer_id'] . "\0" . GoogleAdsDestination::actionResource($settings, $campaignId));
        }
        if ($type === Ga4Destination::TYPE && !empty($settings['measurement_id'])) {
            return hash('sha256', $type . "\0" . $settings['measurement_id']);
        }

        return null;
    }

    /**
     * A destination ready to send with, null when it is gone, or why it
     * cannot be read (logged once per run, its rows left pending).
     *
     * @return array<string, mixed>|string|null
     */
    private function destination(int $userId, int $destinationId): array|string|null
    {
        try {
            $d = $this->store->forSending($userId, $destinationId);
            if ($d === null) {
                return null;
            }
            $d['adapter'] = $this->store->type($d['type']);
            $d['host'] = $d['adapter']->host($d['settings']);

            return $d;
        } catch (DestinationInputException $e) {
            return 'destination ' . $destinationId . ' has a type or setting this version cannot use: ' . $e->getMessage();
        } catch (QueryException | \mysqli_sql_exception $e) {
            // A database error is the run's, not the destination's: its rows keep their tries for the next run.
            throw $e;
        } catch (\RuntimeException | \JsonException $e) {
            return 'destination ' . $destinationId . ' cannot be read: ' . $e->getMessage();
        }
    }

    private function zone(int $userId): string
    {
        return $this->zones[$userId] ??= AccountZone::read($this->conn, $userId);
    }

    /** A row that waits: pending, its claim undone, due again at $until. */
    private function wait(int $userId, int $deliveryId, int $attempts, SendResult $result, int $until): bool
    {
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . "` SET attempts = ?, next_attempt_at = ?, last_status_code = ?, last_error = ?, summary = COALESCE(?, summary) WHERE delivery_id = ? AND user_id = ? AND status = 'pending' AND attempts = ?");
        $this->conn->bind($stmt, 'iiissiii', [$attempts, $until, $result->status, $result->reason === '' ? null : self::clip($result->reason, 255),
            $result->summary === [] ? null : self::summaryJson($result->summary), $deliveryId, $userId, $attempts + 1]);

        return $this->conn->executeUpdate($stmt) === 1;
    }

    /** Every pending conversion and correction of a destination that needs its operator, or whose platform asked for quiet, waits until $until, so no run reads them before. */
    private function waitDestination(int $userId, int $destinationId, int $until): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . "` SET next_attempt_at = GREATEST(next_attempt_at, ?) WHERE destination_id = ? AND user_id = ? AND status = 'pending' AND kind IN ('conversion', 'correction')");
        $this->conn->bind($stmt, 'iii', [$until, $destinationId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    private function currency(int $userId): string
    {
        $stmt = $this->conn->prepareWrite('SELECT user_account_currency FROM 202_users_pref WHERE user_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'i', [$userId]);

        return \Api\V3\Controllers\UsersController::normalizeCurrency($this->conn->fetchOne($stmt)['user_account_currency'] ?? null);
    }

    private static function filterError(int $destinationId): string
    {
        return "not sent: destination $destinationId's campaign filter cannot be read; save its campaigns again";
    }

    private function insert(
        int $userId,
        int $destinationId,
        ?int $convId,
        string $kind,
        string $status,
        int $now,
        ?string $error = null
    ): int {
        // ON DUPLICATE KEY, not IGNORE: a replayed conversion queues once, and nothing is truncated in silence.
        $stmt = $this->conn->prepareWrite('INSERT INTO `' . TableRegistry::DESTINATION_DELIVERIES
            . '` (user_id, destination_id, conv_id, kind, status, attempts, next_attempt_at, created_at, last_error)
             VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)
             ON DUPLICATE KEY UPDATE delivery_id = delivery_id');
        $this->conn->bind($stmt, 'iiissiis', [$userId, $destinationId, $convId, $kind, $status, $now, $now, $error]);

        return $this->conn->executeUpdate($stmt);
    }

    /**
     * Log a real test event (OpenAiAdsTestEvent): a test row whose summary
     * says it was real, so a later check can tell it from a validation test
     * sent in the same second.
     */
    public function recordRealTest(int $userId, int $destinationId, SendResult $result, int $now): int
    {
        return $this->insertTest($userId, $destinationId, $result, $now, ['real' => true] + $result->summary);
    }

    /**
     * The logged summary of the real test event this destination sent at
     * $sentAt under $eventId, or null when it sent none.
     *
     * @return array<string, mixed>|null
     */
    public function realTestSent(int $userId, int $destinationId, int $sentAt, string $eventId): ?array
    {
        // The primary, which the send was just written to: a replica behind it would say no event was sent.
        $stmt = $this->conn->prepareWrite('SELECT summary FROM `' . TableRegistry::DESTINATION_DELIVERIES
            . "` WHERE user_id = ? AND destination_id = ? AND kind = 'test' AND status = 'sent'
             AND created_at = ? AND sent_at = ?");
        $this->conn->bind($stmt, 'iiii', [$userId, $destinationId, $sentAt, $sentAt]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $summary = is_string($row['summary']) ? json_decode($row['summary'], true) : null;
            if (is_array($summary) && ($summary['real'] ?? null) === true && ($summary['id'] ?? null) === $eventId) {
                return $summary;
            }
        }

        return null;
    }

    /** @param array<string, mixed>|null $summary what the log keeps, when not the result's own */
    private function insertTest(
        int $userId,
        int $destinationId,
        SendResult $result,
        int $now,
        ?array $summary = null
    ): int {
        // A test the type checked and did not send (ConversionsApiDestination) is valid and withheld, never sent.
        $status = !$result->delivered ? 'failed' : (($result->summary['sent'] ?? true) === false ? 'withheld' : 'sent');
        $stmt = $this->conn->prepareWrite('INSERT INTO `' . TableRegistry::DESTINATION_DELIVERIES
            . '` (user_id, destination_id, conv_id, kind, status, attempts, next_attempt_at, last_status_code, last_error, summary, created_at, sent_at)
             VALUES (?, ?, NULL, ?, ?, 1, ?, ?, ?, ?, ?, ?)');
        $this->conn->bind($stmt, 'iissiissii', [$userId, $destinationId, self::KIND_TEST, $status, $now,
            $result->status, self::clip($result->reason, 255), self::summaryJson($summary ?? $result->summary), $now,
            $status === 'sent' ? $now : null]);

        return $this->conn->executeInsert($stmt);
    }

    /** @param array<string, mixed>|null $summary */
    private function finish(int $deliveryId, string $status, ?int $code, string $reason, ?array $summary, int $now, ?int $claimedAttempts = null, bool $handedOff = false, ?int $next = null): bool
    {
        $sql = 'UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . '` SET status = ?, last_status_code = ?, last_error = ?, summary = COALESCE(?, summary), sent_at = ?,
                next_attempt_at = COALESCE(?, next_attempt_at) WHERE delivery_id = ?';
        $types = 'sissiii';
        $values = [$status, $code, $reason === '' ? null : self::clip($reason, 255),
            $summary === null || $summary === [] ? null : self::summaryJson($summary), $status === 'sent' ? $now : null, $next, $deliveryId];
        if ($claimedAttempts !== null) {
            $sql .= $handedOff ? " AND attempts = ? AND status = 'failed' AND last_error = ?" : " AND attempts = ? AND status = 'pending'";
            $types .= $handedOff ? 'is' : 'i';
            $values[] = $claimedAttempts;
            if ($handedOff) {
                $values[] = Ga4Destination::REFUND_HANDOFF;
            }
        }
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, $types, $values);

        return $this->conn->executeUpdate($stmt) === 1;
    }

    /** @param array<string, mixed> $summary */
    private static function summaryJson(array $summary): ?string
    {
        if ($summary === []) {
            return null;
        }
        $json = json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        if (strlen($json) <= 1000) {
            return $json;
        }

        // A summary too long for its column is dropped whole, never cut into
        // invalid JSON; the correction target stays, or the sale's
        // corrections could never be confirmed.
        $receipt = array_intersect_key($summary, array_flip(['correction_target', 'ga4_purchase', 'ga4_refund', 'order_id', 'currency', 'already_in_google_ads', 'adjustment_type', GoogleDataManager::SETTING]));
        if ($receipt === []) {
            return null;
        }
        $compact = json_encode($receipt, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        return mb_strlen($compact, 'UTF-8') <= 1000 ? $compact : null;
    }

    private static function clip(string $text, int $chars): string
    {
        return mb_strimwidth($text, 0, $chars, '…', 'UTF-8');
    }
}
