<?php

declare(strict_types=1);

namespace Prosper202\Notifications;

use Prosper202\Conversion\AdPlatformConsent;
use Prosper202\Conversion\Ledger\ConsentWithheld;
use Prosper202\Conversion\TrafficSourcePixels;
use Prosper202\Database\Connection;
use Prosper202\Delivery\ReceiverTurns;
use Prosper202\Delivery\RetryPolicy;

/**
 * The traffic-source notification outbox (plan §5.2 step 6, §5.5, §5.10):
 * every server-to-server postback for a goal outcome, web clicks (PR 4b)
 * and app installs (PR 5) alike.
 *
 * Writes happen inside the caller's transaction, beside the ledger row they
 * announce, so a conversion and its queued postback commit or roll back
 * together; a process killed after the commit leaves the row for the worker
 * rather than nothing, and a replayed install finds the row already queued
 * (UNIQUE (conv_id, pixel_id, destination, kind, generation)) rather than queuing it
 * twice.
 *
 * What is queued: one `reached` row per destination — per URL — of each
 * server-to-server pixel (type 4) of the click's traffic-source account. A
 * pixel's code may hold several space-separated URLs, and each is tracked on
 * its own row (`destination` is its position in the code), because a retry
 * that restarted a multi-URL row at its first URL would resend the
 * conversion to every endpoint that had already accepted it. The browser
 * pixel types (image, iframe, script, raw) are markup a page renders, so
 * they are not queued (a web intake a browser loads renders them itself,
 * TrafficSourceNotifier; an app install has no page). The URL is resolved
 * at queue time by TrafficSourcePixels (the tracker's rules) with the
 * click's tokens — [[subid]], [[c1]]–[[c4]], [[t202kw]], [[gclid]],
 * [[gbraid]], [[wbraid]], [[ttclid]], [[msclkid]], [[fbclid]], [[oppref]], the utm_*
 * tokens, [[cpc]], [[referer]], [[timestamp]], [[random]] — and the
 * row's own: [[sourceid]], [[payout]] (this row's amount as a network reads
 * money, `4.00`, not the click's total), [[transactionid]] / [[t202txid]]
 * (the network's id, else the ledger key), [[p202_goal]], [[p202_goal_id]]
 * and [[p202_goal_value]] — so what is sent is what the transaction decided.
 *
 * A traffic source is told about an outcome once (onReplaced()), decided
 * per destination: where the replaced row's `reached` is still pending and
 * unattempted it is cancelled and the replacement's own `reached` goes out
 * instead; where it went out (or may have: an attempt was made, or the row
 * is itself a replacement whose predecessor had gone out, which its
 * `correction` row records) it cannot be recalled, so the replacement's
 * `reached` for that destination — and only that one — is cancelled and a
 * `correction` — or, with no replacement, a `retraction` — is recorded
 * (amend(), below). An
 * event a replay moved to another n is announced once per destination too
 * (onAnnouncedBefore(), below). The full table is in plan §5.10.
 *
 * Announced-ness belongs to the outcome, not the row (plan §5.7): a traffic
 * source's knowledge is per (subject, goal, n) and per destination.
 * - A revived row keeps its conv_id, so its `reached` already exists and is
 *   never queued a second time (onRevived()). A retraction of it that is
 *   still pending and unattempted is cancelled, and so is one stored
 *   `suppressed` (neither went out, so the network still holds the revived
 *   value); one that was delivered — sent, failed, or attempted — is
 *   answered by a `correction` with previous value 0. A `reached` the
 *   retirement cancelled unsent, at a destination nothing else announced
 *   the outcome to, is queued again: that network has heard nothing.
 * - A new row for an (subject, goal, n) that some earlier row — retired rows
 *   included, whatever their version — announced at a destination is a
 *   `correction` there, not a fresh `reached` (onAnnouncedBefore()).
 * Every correction and retraction follows one rule (amend()): sent to the
 * destination's correction URL when it has one, stored `suppressed` with the
 * reason otherwise. The correction URLs are the operator's, set per server
 * pixel on Setup › Traffic Sources (CorrectionUrls: one per pixel URL,
 * matched by position, only while the pixel's owner set it); that is the
 * resolver every outbox gets unless a test hands it another, so production
 * can never be built with one that answers "none" for everything. `generation` numbers the
 * corrections and retractions of one conversion at one destination, so a
 * row retired, revived and retired again records each step instead of the
 * second retraction being swallowed by the first one's key.
 *
 * Sending (sendDue()) is the worker's: never on the request path, which
 * makes no external calls (plan §7.3). Each row is claimed with a
 * compare-and-set on its attempt count before the send, so two workers
 * never send one row concurrently; one that fails is tried again by
 * RetryPolicy's rules, and a row whose attempts run out, or whose receiver
 * answers 410, is `failed` with its last error. The transport lease records an outstanding request
 * separately from retry backoff. Retractions wait for that lease to end.
 * A late success on a cancelled row may require another retraction.
 * A row whose URL the sender refuses (PostbackSender:
 * an address it does not call, here or at a redirect) is `failed` at once,
 * with the reason: every later try would be refused the same way.
 *
 * Nothing is sent about a conversion whose visitor refused consent
 * (AdPlatformConsent, the rule the destinations follow): its `reached` rows
 * are stored `withheld` with the reason, and a `reached` or `correction`
 * whose visitor refuses before it goes out (a later visit of the click) is
 * `withheld` when its turn comes. A retraction still goes: it takes back
 * what the network was told before the refusal.
 */
final class NotificationOutbox implements OutcomeNotificationSink
{
    private const ATTEMPT_RESULT_SQL = ', attempt_evidence = JSON_SET(attempt_evidence, ?, JSON_ARRAY(?, ?))';

    public const MAX_ATTEMPTS = RetryPolicy::MAX_ATTEMPTS;
    /** A row is not replayed past this many attempts: each keeps its evidence in the row. */
    private const REPLAY_CEILING = 500;
    /** The receivers' name among those of the other queues (202_delivery_receivers). */
    private const RECEIVERS = 'postback';
    /** A receiver is a pixel's URL at one position: pixel_id times this, plus destination (a smallint). */
    private const URLS_PER_PIXEL = 65536;
    private const TRANSPORT_LEASE_SECONDS = PostbackSender::TIMEOUT + 5;
    public const KIND_REACHED = 'reached';
    public const KIND_CORRECTION = 'correction';
    public const KIND_RETRACTION = 'retraction';
    private const NO_CORRECTION_URL = 'no correction URL is configured for this traffic source; a sent postback cannot be recalled';

    /** @var callable(string): (bool|PostbackResult) */
    private $fetch;

    /** @var callable(int, int): ?string */
    private $correctionUrl;

    /**
     * @param (callable(): int)|null $clock
     * @param (callable(string): (bool|PostbackResult))|null $fetch
     * @param (callable(int, int): ?string)|null $correctionUrl a destination's
     *        correction URL (pixel id, destination), or null where it has
     *        none; by default the configured ones (CorrectionUrls::resolver())
     */
    public function __construct(private Connection $conn, private $clock = null, ?callable $fetch = null, ?callable $correctionUrl = null)
    {
        $this->fetch = $fetch ?? (new PostbackSender())->send(...);
        $this->correctionUrl = $correctionUrl ?? CorrectionUrls::resolver($conn);
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    /**
     * Queue the `reached` postbacks for a new ledger row, in the caller's
     * transaction. Returns how many rows were recorded: `withheld` ones, for
     * a visitor who refused consent ($requestRefused: the writer's request
     * did), are counted too.
     */
    public function queueReached(
        int $userId,
        int $convId,
        int $clickId,
        string $goalName,
        string $amount,
        string $dedupeKey,
        ?string $transactionId,
        ?int $goalId = null,
        bool $requestRefused = false,
    ): int {
        $click = TrafficSourcePixels::clickTokens($this->conn, $userId, $clickId, true);
        if ($click === null || $click['ppc_account_id'] <= 0) {
            return 0;
        }
        $stmt = $this->conn->prepareWrite(
            'SELECT pixel_id, pixel_code FROM 202_ppc_account_pixels WHERE ppc_account_id = ? AND pixel_type_id = 4 ORDER BY pixel_id'
        );
        $this->conn->bind($stmt, 'i', [$click['ppc_account_id']]);
        $pixels = $this->conn->fetchAll($stmt);
        if ($pixels === []) {
            return 0;
        }

        $money = self::money($amount);
        $tokens = [
            'sourceid' => (string) $click['ppc_account_id'],
            'timestamp' => (string) $this->now(),
            'payout' => $money,
            'transactionid' => $transactionId !== null && $transactionId !== '' ? $transactionId : $dedupeKey,
            'p202_goal' => $goalName,
            'p202_goal_id' => $goalId !== null ? (string) $goalId : null,
            'p202_goal_value' => $money,
        ] + $click['tokens'];

        $consent = AdPlatformConsent::ofConversion($this->conn, $userId, $convId, $requestRefused, true);
        $status = $consent->allows() ? 'pending' : 'withheld';
        $reason = $consent->reason();
        $note = $reason !== null ? mb_strimwidth($reason, 0, 255, '…', 'UTF-8') : null;
        $queued = 0;
        $now = $this->now();
        foreach ($pixels as $pixel) {
            foreach (self::destinations((string) $pixel['pixel_code']) as $destination => $url) {
                $queued += $this->insert($userId, $convId, (int) $pixel['pixel_id'], $destination, self::KIND_REACHED, 0, $status, self::replaceTokens($url, $tokens), $note, $now);
            }
        }

        return $queued;
    }

    /**
     * The ledger row $oldConvId was replaced by $newConvId (a replay or a
     * re-evaluation moved the outcome), or retired with no replacement
     * ($newConvId null). In the caller's transaction.
     */
    public function onReplaced(int $userId, int $oldConvId, ?int $newConvId): void
    {
        // The replaced row's reached rows and its corrections. A correction
        // on this row means its own reached was cancelled because a
        // predecessor had already announced the outcome at that destination:
        // the destination has heard it although this row's reached never
        // went out.
        $old = array_values(array_filter(
            $this->lockConversionNotifications($oldConvId),
            static fn (array $row): bool => (int) $row['user_id'] === $userId
                && in_array($row['kind'], [self::KIND_REACHED, self::KIND_CORRECTION], true)
        ));
        if ($old === []) {
            return;
        }
        $now = $this->now();
        [$pending, $announced] = self::retirementReachedState($old);
        $cancelReason = $newConvId !== null
            ? 'the outcome was replaced by conversion ' . $newConvId . ' before this was sent'
            : 'the outcome was retired before this was sent';
        foreach ($pending as $notificationId) {
            $this->setStatus($notificationId, 'cancelled', $cancelReason);
        }

        // A row retired twice with nothing in its place — an operator's
        // delete (MysqlConversionRepository::softDeleteLocked()) and then the
        // engine retiring the same outcome — must not tell a destination
        // "0" twice: one whose open retraction (the latest, with no
        // correction after it) still stands is left as it is.
        $retracted = $newConvId === null ? $this->openRetractions($oldConvId) : [];

        foreach ($announced as $key => [$pixelId, $destination]) {
            if (isset($retracted[$key])) {
                continue;
            }
            if ($newConvId !== null) {
                // This destination already heard the outcome: the
                // replacement's own "reached" there would count it twice
                // upstream. Only there — a destination the replaced row never
                // reached still gets the replacement's.
                $this->cancelUnsentReached(
                    $newConvId,
                    $pixelId,
                    $destination,
                    'conversion ' . $oldConvId . ' already announced this outcome here; a correction is recorded instead'
                );
            }
            $this->amend(
                $userId,
                $newConvId ?? $oldConvId,
                $pixelId,
                $destination,
                $newConvId !== null ? self::KIND_CORRECTION : self::KIND_RETRACTION,
                $oldConvId,
                null,
                'announced by conversion ' . $oldConvId,
                $now
            );
        }
    }

    /** Stop pending deliveries for every conversion of a deleted click, in the caller's click transaction. */
    public function retireClick(int $userId, int $clickId): void
    {
        $replacements = [];
        foreach ($this->lockClickConversions($userId, $clickId) as $row) {
            $replacements[(int) $row['conv_id']] = $row['replacement'] !== null ? (int) $row['replacement'] : null;
        }
        [$pending, $retractions] = $this->planClickRetirement($userId, $replacements, true);
        foreach ($pending as $notificationId) {
            $this->setStatus($notificationId, 'cancelled', 'the click was deleted before another delivery could be sent');
        }
        $now = $this->now();
        foreach ($retractions as [$convId, $pixelId, $destination]) {
            $this->amend($userId, $convId, $pixelId, $destination, self::KIND_RETRACTION,
                $convId, null, 'announced by conversion ' . $convId, $now);
        }
    }

    /**
     * Count pending cancellations and new retractions without writing to the outbox.
     *
     * @param array<int, int|null> $replacements conversion IDs and their goal replacements
     * @return array{postbacks_unsent_cancelled: int, postbacks_may_have_been_sent: int}
     */
    public function previewRetirements(int $userId, array $replacements): array
    {
        [$pending, $retractions] = $this->planClickRetirement($userId, $replacements, false);

        return ['postbacks_unsent_cancelled' => count($pending), 'postbacks_may_have_been_sent' => count($retractions)];
    }

    /**
     * An explicit goal replacement is still one outcome at each destination.
     * Different outcomes on the same click can each have been sent there.
     *
     * @param array<int, int|null> $replacements
     * @return array{list<int>, list<array{int, int, int}>}
     */
    private function planClickRetirement(int $userId, array $replacements, bool $lock): array
    {
        $ids = array_keys($replacements);
        $parents = self::replacementParents($replacements);
        $rows = [];
        $evidence = $ids !== [] && $this->hasNotificationColumn('attempt_evidence') ? 'attempt_evidence' : 'NULL';
        $lease = $ids !== [] && $this->hasNotificationColumn('transport_lease_until') ? 'transport_lease_until' : 'NULL';
        foreach (array_chunk($ids, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $select = static fn (string $sequence): string =>
                "SELECT notification_id, conv_id, pixel_id, destination, kind, status, attempts,
                         created_at, next_attempt_at, sent_at, $sequence AS acknowledgement_sequence,
                         $evidence AS attempt_evidence, $lease AS transport_lease_until
                 FROM 202_notification_pending
                 WHERE user_id = ? AND conv_id IN ($placeholders) AND kind IN ('reached', 'correction', 'retraction')
                 ORDER BY conv_id, notification_id" . ($lock ? ' FOR UPDATE' : '');
            try {
                $stmt = $this->conn->prepareWrite($select('acknowledgement_sequence'));
            } catch (\Throwable $error) {
                if (!Connection::isMysqlError($error, 1054, 'Unknown column')) {
                    throw $error;
                }
                $stmt = $this->conn->prepareWrite($select('NULL'));
            }
            $this->conn->bind($stmt, 'i' . str_repeat('i', count($chunk)), [$userId, ...$chunk]);
            foreach ($this->conn->fetchAll($stmt) as $row) {
                $rows[] = $row;
            }
        }

        $legacy = $this->legacyGoalLinks($userId, $rows);
        if ($lock && $evidence !== 'NULL' && $legacy !== []) {
            // Preserve the predecessor while the goal history still exists.
            // Only an actual acknowledgement will activate the link.
            foreach ($rows as $row) {
                $key = $row['pixel_id'] . ':' . $row['destination'];
                $original = $legacy[$key][(int) $row['conv_id']] ?? null;
                if ($original === null || $row['kind'] !== self::KIND_CORRECTION
                    || !empty($row['sent_at']) || (int) $row['attempts'] === 0) {
                    continue;
                }
                $save = $this->conn->prepareWrite(
                    "UPDATE 202_notification_pending SET attempt_evidence = JSON_SET(
                         COALESCE(attempt_evidence, JSON_OBJECT('legacy_through', attempts, 'legacy_at', ?)), ?, ?)
                     WHERE user_id = ? AND notification_id = ? AND JSON_EXTRACT(attempt_evidence, ?) IS NULL"
                );
                $path = '$' . '.corrects';
                $this->conn->bind($save, 'isiiis', [
                    NotificationAttemptEvidence::legacyClaimTime($row), $path, $original, $userId,
                    (int) $row['notification_id'], $path,
                ]);
                $this->conn->executeUpdate($save);
            }
        }
        $links = self::correctionLinks($parents, $rows, $legacy);
        $byOutcome = [];
        foreach ($rows as $row) {
            $root = self::replacementRoot($parents, (int) $row['conv_id']);
            $key = $row['pixel_id'] . ':' . $row['destination'];
            if (isset($links[$key][$root])) {
                $root = self::replacementRoot($links[$key], $root);
            }
            $byOutcome[$root][] = $row;
        }

        return $this->planRetirementOutcomes($byOutcome);
    }

    /**
     * GoalEngine::rowsForN can link two versions without a ledger pointer.
     * Before the upgrade, recover only unambiguous, acknowledged predecessors
     * for the same click, subject, goal, ordinal and destination. Outcome IDs
     * identify versions here, never the order in which messages arrived.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<int, int>>
     */
    private function legacyGoalLinks(int $userId, array $rows): array
    {
        $legacy = [];
        $heard = [];
        foreach ($rows as $row) {
            if ($row['kind'] === self::KIND_RETRACTION) {
                continue;
            }
            $id = (int) $row['conv_id'];
            $key = $row['pixel_id'] . ':' . $row['destination'];
            if (!empty($row['sent_at'])) {
                $heard[$id][$key] = true;
            }
            if ($row['kind'] === self::KIND_CORRECTION && (!empty($row['sent_at']) || (int) $row['attempts'] > 0)) {
                $attempt = json_decode((string) $row['attempt_evidence'], true);
                if (!isset($attempt['corrects'])) {
                    $legacy[$id][$key] = true;
                }
            }
        }
        if ($legacy === []) {
            return [];
        }

        $history = [];
        $subjects = [];
        foreach (array_chunk(array_keys($heard + $legacy), 500) as $ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->conn->prepareWrite(
                "SELECT c.click_id, o.outcome_id, o.conversion_id, o.subject_type, o.subject_id, o.goal_id, o.n
                 FROM 202_goal_outcomes o JOIN 202_conversion_logs c ON c.conv_id = o.conversion_id AND c.user_id = o.user_id
                 WHERE o.user_id = ? AND o.payable = 1 AND c.source = 'goal' AND o.conversion_id IN ($placeholders)"
            );
            $this->conn->bind($stmt, 'i' . str_repeat('i', count($ids)), [$userId, ...$ids]);
            foreach ($this->conn->fetchAll($stmt) as $outcome) {
                $id = (int) $outcome['conversion_id'];
                $group = implode(':', [$outcome['click_id'], $outcome['subject_type'], $outcome['subject_id'], $outcome['goal_id'], $outcome['n']]);
                $subjects[$id][$group] = true;
                $history[(int) $outcome['outcome_id']] = [$id, $group];
            }
        }

        ksort($history);
        $links = [];
        $prior = [];
        foreach ($history as [$id, $group]) {
            if (count($subjects[$id]) !== 1) {
                continue;
            }
            foreach (($heard[$id] ?? []) + ($legacy[$id] ?? []) as $key => $_) {
                $previous = $prior[$group][$key] ?? null;
                if ($previous !== null && $previous !== $id && isset($legacy[$id][$key])) {
                    $links[$key][$id] = $previous;
                }
                // A pre-upgrade attempted correction belongs to this same
                // lineage. It does not prove delivery. Only a subsequent
                // acknowledgement can join it to the earlier receipt.
                if (isset($heard[$id][$key]) || isset($links[$key][$id])) {
                    $prior[$group][$key] = $id;
                }
            }
        }

        return $links;
    }

    /**
     * A correction joins the two versions only where it was acknowledged.
     * The same rule applies when the receipt arrives during click deletion.
     *
     * @param array<int, int> $parents
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, array<int, int>> $legacy
     * @return array<string, array<int, int>>
     */
    private static function correctionLinks(array &$parents, array $rows, array $legacy = []): array
    {
        $edges = [];
        $confirmed = [];
        foreach ($rows as $row) {
            if ($row['kind'] !== self::KIND_CORRECTION) {
                continue;
            }
            $key = $row['pixel_id'] . ':' . $row['destination'];
            $id = (int) $row['conv_id'];
            $attempt = json_decode((string) $row['attempt_evidence'], true);
            $original = $attempt['corrects'] ?? $legacy[$key][$id] ?? null;
            if ((!is_int($original) && !is_string($original)) || !isset($parents[$original])) {
                continue;
            }
            if (!empty($row['sent_at'])) {
                $confirmed[$key][$id] = true;
            } elseif (is_array($attempt) && empty($attempt['legacy_through'])) {
                // A send still in flight has its own live claim. A finished
                // uncertain one is bridged once a later version is acknowledged.
                $delivery = NotificationAttemptEvidence::announcement($row);
                if ($delivery['possible'] && !$delivery['ordered']) {
                    continue;
                }
            }
            $edges[$key][$id] = (int) $original;
        }

        // Follow the lineage backwards only from a confirmed correction.
        // Rejected versions bridge receipts without becoming receipts
        // themselves. Each edge is visited at most once per destination.
        $links = [];
        foreach ($confirmed as $key => $ids) {
            foreach (array_keys($ids) as $id) {
                $to = self::replacementRoot($parents, $id);
                $links[$key][$to] ??= $to;
                while (isset($edges[$key][$id])) {
                    $previous = $edges[$key][$id];
                    unset($edges[$key][$id]);
                    $from = self::replacementRoot($parents, $previous);
                    $links[$key][$from] ??= $from;
                    $links[$key][self::replacementRoot($links[$key], $from)] = self::replacementRoot($links[$key], $to);
                    $id = $previous;
                }
            }
        }

        return $links;
    }

    /**
     * @param array<int, array<int, array<string, mixed>>> $byOutcome
     * @return array{list<int>, list<array{int, int, int}>}
     */
    private function planRetirementOutcomes(array $byOutcome): array
    {
        $pending = [];
        $retractions = [];
        $canCorrect = [];
        foreach ($byOutcome as $rows) {
            foreach ($rows as &$row) {
                $row['delivery'] = $row['kind'] === self::KIND_RETRACTION
                    ? ['at' => (int) $row['sent_at'] ?: null, 'sequence' => $row['acknowledgement_sequence']]
                    : NotificationAttemptEvidence::announcement($row);
            }
            unset($row);
            usort(
                $rows,
                static fn (array $a, array $b): int => [
                    $b['delivery']['at'] ?? (int) $b['created_at'], (int) $b['delivery']['sequence'], (int) $b['notification_id'],
                ] <=> [
                    $a['delivery']['at'] ?? (int) $a['created_at'], (int) $a['delivery']['sequence'], (int) $a['notification_id'],
                ]
            );
            // Clock skew cannot reverse confirmed receipts. Keep unsequenced
            // evidence in its time slots rather than mixing two incompatible
            // orderings in one comparator.
            $confirmed = [];
            foreach ($rows as $slot => $row) {
                if ($row['delivery']['sequence'] !== null && ($row['delivery']['ordered'] ?? true)) {
                    $confirmed[$slot] = $row;
                }
            }
            $slots = array_keys($confirmed);
            usort($confirmed, static fn (array $a, array $b): int => $b['delivery']['sequence'] <=> $a['delivery']['sequence']);
            foreach ($slots as $index => $slot) {
                $rows[$slot] = $confirmed[$index];
            }
            $announcements = [];
            $acknowledgedConversions = [];
            $standing = [];
            $liveRetractions = [];
            $liveIds = [];
            foreach ($rows as $row) {
                $kind = (string) $row['kind'];
                $status = (string) $row['status'];
                $pixel = (int) $row['pixel_id'];
                $destination = (int) $row['destination'];
                $key = $pixel . ':' . $destination;
                if ($kind === self::KIND_RETRACTION) {
                    if ($status === 'pending') {
                        $id = (int) $row['notification_id'];
                        $convId = (int) $row['conv_id'];
                        $liveIds[] = $id;
                        $first = $liveRetractions[$key][$convId] ?? $id;
                        $liveRetractions[$key][$convId] = min($id, $first);
                    } elseif ($row['delivery']['at'] !== null || $status === 'sent') {
                        $standing[$key][] = $row;
                    } elseif ($status === 'suppressed') {
                        $canCorrect[$key] ??= trim((string) ($this->correctionUrl)($pixel, $destination)) !== '';
                        if (!$canCorrect[$key]) {
                            $standing[$key][] = $row;
                        }
                    }
                    continue;
                }
                if ($status === 'pending') {
                    $pending[] = (int) $row['notification_id'];
                }
                if ($row['delivery']['possible']) {
                    $announcements[$key][] = $row;
                    if ((int) $row['sent_at'] > 0 || $status === 'sent') {
                        $acknowledgedConversions[$key][(int) $row['conv_id']] = true;
                    }
                }
            }
            $keep = [];
            foreach ($announcements as $key => $atDestination) {
                // Keep one retraction for this outcome and destination. A
                // later retry may have reopened it, even on an older row.
                foreach ($atDestination as $announcement) {
                    $convId = (int) $announcement['conv_id'];
                    $matching = $liveRetractions[$key][$convId] ?? null;
                    foreach ($standing[$key] ?? [] as $retraction) {
                        // A zero sent for a rejected replacement cannot undo the
                        // transaction that the destination actually accepted.
                        $retractedConvId = (int) $retraction['conv_id'];
                        if ($retractedConvId !== $convId && !isset($acknowledgedConversions[$key][$retractedConvId])) {
                            continue;
                        }
                        if ($matching !== null && $retraction['status'] === 'suppressed') {
                            continue;
                        }
                        if (self::coversAnnouncement($retraction, $announcement)) {
                            continue 2;
                        }
                    }
                    if ($matching !== null) {
                        // A live retry for this conversion can still deliver
                        // its existing retraction at its scheduled time.
                        $keep[$matching] = true;
                    } else {
                        $retractions[] = [$convId, (int) $announcement['pixel_id'], (int) $announcement['destination']];
                    }
                    break;
                }
            }
            foreach ($liveIds as $id) {
                if (!isset($keep[$id])) {
                    $pending[] = $id;
                }
            }
        }

        return [$pending, $retractions];
    }

    /**
     * An ID orders enqueues, so it cannot prove a retraction followed an
     * attempt in the same second or one missing reliable timestamps.
     *
     * @param array<string, mixed> $retraction
     * @param array<string, mixed> $announcement
     */
    private static function coversAnnouncement(array $retraction, array $announcement): bool
    {
        $announcedAt = $announcement['delivery']['at'];
        $retractedAt = $retraction['delivery']['at'];
        if ($retractedAt !== null) {
            // The locked watermark includes every zero already acknowledged
            // when the worker reported its uncertain result, even on clock rollback.
            $after = $announcement['delivery']['after_sequence'] ?? null;
            if ($after !== null) {
                return $announcement['delivery']['ordered']
                    && (int) $retraction['delivery']['sequence'] > max($after, (int) $announcement['delivery']['sequence']);
            }
            $bothSequenced = $retraction['delivery']['sequence'] !== null && $announcement['delivery']['sequence'] !== null;
            if ($bothSequenced) {
                return $announcement['delivery']['ordered']
                    && (int) $retraction['delivery']['sequence'] > (int) $announcement['delivery']['sequence'];
            }

            return $announcement['delivery']['ordered'] && $announcedAt !== null && $retractedAt > $announcedAt;
        }
        if ($retraction['status'] !== 'suppressed'
            || (int) $retraction['conv_id'] !== (int) $announcement['conv_id']) {
            return false;
        }
        // A suppressed retraction records a decision for this conversion
        // unless a known retry of its announcement followed it.
        return (int) $retraction['notification_id'] > (int) $announcement['notification_id']
            && ($announcedAt === null || (int) $retraction['created_at'] >= $announcedAt);
    }

    /**
     * @param array<int, int|null> $replacements
     * @return array<int, int>
     */
    private static function replacementParents(array $replacements): array
    {
        $ids = array_keys($replacements);
        $parents = array_combine($ids, $ids);
        foreach ($replacements as $convId => $replacement) {
            if ($replacement !== null && isset($parents[$replacement])) {
                $from = self::replacementRoot($parents, $convId);
                $parents[$from] = self::replacementRoot($parents, $replacement);
            }
        }
        return $parents;
    }

    /** @return list<array<string, mixed>> */
    private function lockClickConversions(int $userId, int $clickId): array
    {
        $stmt = $this->conn->prepareWrite(
            "SELECT conv_id, deleted, CASE WHEN source = 'goal' AND superseded_reason IN ('replay', 'reevaluation')
                    THEN superseded_by ELSE NULL END AS replacement
             FROM 202_conversion_logs WHERE user_id = ? AND click_id = ? ORDER BY conv_id FOR UPDATE"
        );
        $this->conn->bind($stmt, 'ii', [$userId, $clickId]);

        return $this->conn->fetchAll($stmt);
    }

    /** @param array<int, int> $parents */
    private static function replacementRoot(array &$parents, int $convId): int
    {
        while ($parents[$convId] !== $convId) {
            $parents[$convId] = $parents[$parents[$convId]];
            $convId = $parents[$convId];
        }

        return $convId;
    }

    /**
     * Divide reached rows into unsent notifications and destinations that may have heard the outcome.
     * A correction also proves the destination heard an earlier version.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{list<int>, array<string, array{int, int}>}
     */
    private static function retirementReachedState(array $rows): array
    {
        $pending = [];
        $announced = [];
        foreach ($rows as $row) {
            $kind = (string) $row['kind'];
            $status = (string) $row['status'];
            $attempts = (int) $row['attempts'];
            $at = [(int) $row['pixel_id'], (int) $row['destination']];
            if ($kind !== self::KIND_REACHED && $kind !== self::KIND_CORRECTION) {
                continue;
            }
            $reached = $kind === self::KIND_REACHED;
            if ($reached && $status === 'pending' && $attempts === 0) {
                $pending[] = (int) $row['notification_id'];
            }
            $neverAttempted = $attempts === 0 && in_array($status, ['pending', 'withheld'], true);
            if (!$reached || (!$neverAttempted && $status !== 'cancelled')) {
                $announced[$at[0] . ':' . $at[1]] = $at;
            }
        }

        return [$pending, $announced];
    }

    /**
     * The destinations ('pixel:destination') where a retraction of $convId
     * stands: the latest retraction there is not cancelled and no
     * correction was recorded after it. Read under the caller's lock.
     *
     * @return array<string, true>
     */
    private function openRetractions(int $convId): array
    {
        return self::standingRetractions(array_values(array_filter(
            $this->lockConversionNotifications($convId),
            static fn (array $row): bool => in_array($row['kind'], [self::KIND_RETRACTION, self::KIND_CORRECTION], true)
        )));
    }

    /** Cancel the conversion's own announcement at one destination, when it has not been tried yet. */
    private function cancelUnsentReached(int $convId, int $pixelId, int $destination, string $note): void
    {
        foreach ($this->lockConversionNotifications($convId) as $row) {
            if (
                (int) $row['pixel_id'] === $pixelId && (int) $row['destination'] === $destination
                && $row['kind'] === self::KIND_REACHED && $row['status'] === 'pending' && (int) $row['attempts'] === 0
            ) {
                $this->setStatus((int) $row['notification_id'], 'cancelled', $note);
            }
        }
    }

    /**
     * A conversion's notifications, in id order and locked by their ids. A
     * locking read by conversion also locks the gaps beside its rows, where
     * other conversions' notifications go (CLAUDE.md #36). The look for the
     * ids misses none: they are added only under the lock on the
     * conversion's click or install, which the caller holds.
     *
     * @return list<array<string, mixed>>
     */
    private function lockConversionNotifications(int $convId): array
    {
        $find = $this->conn->prepareWrite('SELECT notification_id FROM 202_notification_pending WHERE conv_id = ? ORDER BY notification_id');
        $this->conn->bind($find, 'i', [$convId]);
        $rows = [];
        foreach ($this->conn->fetchAll($find) as $found) {
            $stmt = $this->conn->prepareWrite(
                'SELECT notification_id, user_id, pixel_id, destination, kind, status, attempts FROM 202_notification_pending
                 WHERE notification_id = ? AND conv_id = ? FOR UPDATE'
            );
            $this->conn->bind($stmt, 'ii', [(int) $found['notification_id'], $convId]);
            $row = $this->conn->fetchOne($stmt);
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows Rows in notification ID order for one conversion.
     * @return array<string, true>
     */
    private static function standingRetractions(array $rows): array
    {
        $open = [];
        foreach ($rows as $row) {
            $kind = (string) $row['kind'];
            if ($kind === self::KIND_REACHED) {
                continue;
            }
            $key = (int) $row['pixel_id'] . ':' . (int) $row['destination'];
            if ($kind === self::KIND_RETRACTION && (string) $row['status'] !== 'cancelled') {
                $open[$key] = true;
            } else {
                unset($open[$key]);
            }
        }

        return $open;
    }

    /**
     * Ledger row $convId, retired earlier, counts again (plan §5.7 (1)): the
     * engine revived its outcome and restored the row. It keeps its conv_id,
     * so its `reached` already exists and is never queued a second time.
     * Decided per destination, in the caller's transaction:
     * - its open retraction (the latest, with no correction after it)
     *   pending and unattempted, or `suppressed`: cancelled — it never went
     *   out, so the network still holds the value it was told;
     * - delivered (sent, failed, or pending after an attempt — any of which
     *   may have landed): a retrying one is stopped, since a later success
     *   would zero what the correction restores, and a `correction` with
     *   previous value 0 is recorded under the correction-URL rule;
     * - no open retraction, and its `reached` cancelled unsent with no
     *   correction beside it (the retirement stopped it before it went out,
     *   and no earlier row announced the outcome there): queued again;
     * - otherwise nothing.
     */
    public function onRevived(int $userId, int $convId): void
    {
        /** @var array<string, array{pixel: int, destination: int, reached: array<string, mixed>|null, retraction: array<string, mixed>|null, corrected: bool}> $at */
        $at = [];
        foreach ($this->lockConversionNotifications($convId) as $row) {
            $key = (int) $row['pixel_id'] . ':' . (int) $row['destination'];
            $at[$key] ??= ['pixel' => (int) $row['pixel_id'], 'destination' => (int) $row['destination'], 'reached' => null, 'retraction' => null, 'corrected' => false];
            $kind = (string) $row['kind'];
            if ($kind === self::KIND_REACHED) {
                $at[$key]['reached'] = $row;
            } elseif ($kind === self::KIND_RETRACTION) {
                // In id order: the latest retraction is the open one unless
                // a correction follows it.
                $at[$key]['retraction'] = $row;
            } elseif ($kind === self::KIND_CORRECTION) {
                $at[$key]['corrected'] = true;
                $at[$key]['retraction'] = null;
            }
        }
        $now = $this->now();
        foreach ($at as $d) {
            $retraction = $d['retraction'];
            if ($retraction !== null && (string) $retraction['status'] !== 'cancelled') {
                $status = (string) $retraction['status'];
                $attempts = (int) $retraction['attempts'];
                if ($status === 'suppressed' || ($status === 'pending' && $attempts === 0)) {
                    $this->setStatus((int) $retraction['notification_id'], 'cancelled',
                        'the outcome was revived before this retraction went out; the network still holds its value');
                    continue;
                }
                if ($status === 'pending') {
                    $this->setStatus((int) $retraction['notification_id'], 'cancelled',
                        'the outcome was revived while this retraction was retrying; a correction follows');
                }
                $this->amend($userId, $convId, $d['pixel'], $d['destination'], self::KIND_CORRECTION, $convId, '0',
                    'conversion ' . $convId . ' was revived after its retraction was delivered', $now);
                continue;
            }
            $reached = $d['reached'];
            if ($reached !== null && !$d['corrected'] && $retraction === null
                && (string) $reached['status'] === 'cancelled' && (int) $reached['attempts'] === 0) {
                $restore = $this->conn->prepareWrite(
                    "UPDATE 202_notification_pending SET status = 'pending', next_attempt_at = ?, last_error = NULL
                     WHERE notification_id = ? AND status = 'cancelled' AND attempts = 0"
                );
                $this->conn->bind($restore, 'ii', [$now, (int) $reached['notification_id']]);
                if ($this->conn->executeUpdate($restore) !== 1) {
                    throw new \RuntimeException('notification ' . (int) $reached['notification_id'] . ' of revived conversion ' . $convId . ' could not be queued again');
                }
            }
        }
    }

    /**
     * Ledger row $newConvId is new, and $priorConvIds are the other rows
     * ever written for its (subject, goal, n) — retired ones included,
     * whatever their version (plan §5.7 (2)) — and the retired rows whose
     * reaching event had reached the same goal (a replay that shifts n moves
     * an announced event to a new n: $5, $10 and a late $1 become $1, $5,
     * $10, and the $10 must not be announced twice). At every destination where
     * one of them was announced — its `reached` sent, failed or attempted,
     * or a correction or retraction recorded for it there — this row is a
     * `correction`, not a fresh `reached`: its pending, unattempted
     * `reached` there is cancelled and a correction recorded, whose previous
     * value is what the network last heard there. A destination where this
     * row already carries a correction (onReplaced() recorded it a moment
     * earlier in the same transaction: a new row has no older one) is left
     * as it is. In the caller's transaction; returns whether any destination
     * was withheld.
     *
     * @param list<int> $priorConvIds
     */
    public function onAnnouncedBefore(int $userId, int $newConvId, array $priorConvIds): bool
    {
        $priorConvIds = array_values(array_unique(array_filter($priorConvIds, static fn (int $c): bool => $c !== $newConvId)));
        if ($priorConvIds === []) {
            return false;
        }
        $evidence = $this->hasNotificationColumn('attempt_evidence') ? 'attempt_evidence' : 'NULL';
        $stmt = $this->conn->prepareWrite(
            "SELECT conv_id, pixel_id, destination, kind, status, attempts, sent_at, created_at, next_attempt_at,
                    $evidence AS attempt_evidence FROM 202_notification_pending
             WHERE user_id = ? AND conv_id IN (" . implode(',', array_fill(0, count($priorConvIds), '?')) . ') ORDER BY notification_id'
        );
        $this->conn->bind($stmt, 'i' . str_repeat('i', count($priorConvIds)), [$userId, ...$priorConvIds]);
        /** @var array<string, array{pixel: int, destination: int, last: array{0: int, 1: bool}|null}> $announced last: [conversion, retracted] */
        $announced = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $kind = (string) $row['kind'];
            $status = (string) $row['status'];
            $delivered = $status === 'sent' || $status === 'failed' || (int) $row['attempts'] > 0;
            if ($kind === self::KIND_CORRECTION && $delivered
                && !NotificationAttemptEvidence::announcement($row)['possible']) {
                // A definitive refusal did not replace the earlier value.
                // A timeout, an open claim or a legacy attempt still might have.
                continue;
            }
            if ($kind === self::KIND_REACHED && !$delivered) {
                continue;
            }
            $key = (int) $row['pixel_id'] . ':' . (int) $row['destination'];
            $announced[$key] ??= ['pixel' => (int) $row['pixel_id'], 'destination' => (int) $row['destination'], 'last' => null];
            // What the network last heard there: a delivered reached or
            // correction is that row's value, a delivered retraction zero.
            // A suppressed or unsent amendment changed nothing upstream, but
            // a correction marks a row whose predecessor was heard.
            if ($delivered) {
                $announced[$key]['last'] = [(int) $row['conv_id'], $kind === self::KIND_RETRACTION];
            } elseif ($announced[$key]['last'] === null && $kind === self::KIND_CORRECTION) {
                $announced[$key]['last'] = [(int) $row['conv_id'], false];
            }
        }
        if ($announced === []) {
            return false;
        }
        $now = $this->now();
        $note = mb_strimwidth('an earlier row for this goal and n (conversion ' . implode(', ', $priorConvIds) . ') was announced here; a correction is recorded instead', 0, 255, '…', 'UTF-8');
        foreach ($announced as $d) {
            $has = $this->conn->prepareWrite(
                "SELECT COUNT(*) AS n FROM 202_notification_pending WHERE conv_id = ? AND pixel_id = ? AND destination = ? AND kind = 'correction'"
            );
            $this->conn->bind($has, 'iii', [$newConvId, $d['pixel'], $d['destination']]);
            if ((int) ($this->conn->fetchOne($has)['n'] ?? 0) > 0) {
                continue;
            }
            $this->cancelUnsentReached($newConvId, $d['pixel'], $d['destination'], $note);
            // A retraction-only history (its reached cancelled, a correction
            // suppressed) still names the row the network heard of.
            [$lastConv, $retracted] = $d['last'] ?? [$priorConvIds[0], false];
            $this->amend($userId, $newConvId, $d['pixel'], $d['destination'], self::KIND_CORRECTION, $lastConv,
                $retracted ? '0' : null, 'this goal and n were announced by conversion ' . $lastConv, $now);
            // Preserve the predecessor even after a successful retry clears
            // last_error. The worker appends attempt results to this object.
            if ($this->hasNotificationColumn('attempt_evidence')) {
                $link = $this->conn->prepareWrite(
                    "UPDATE 202_notification_pending SET attempt_evidence = JSON_OBJECT('corrects', ?)
                     WHERE user_id = ? AND conv_id = ? AND pixel_id = ? AND destination = ?
                       AND kind = 'correction' AND attempts = 0 AND attempt_evidence IS NULL"
                );
                $this->conn->bind($link, 'iiiii', [$lastConv, $userId, $newConvId, $d['pixel'], $d['destination']]);
                $this->conn->executeUpdate($link);
            }
        }

        return true;
    }

    /**
     * Each receiver with a pending row, and when its oldest is due: one
     * step through the index a receiver, however many rows wait.
     *
     * @return list<array{receiver: int, user_id: int, due: int}>
     */
    private function oldestOfEach(): array
    {
        $oldest = [];
        $pixel = $destination = -1;
        while (true) {
            $row = null;
            foreach (['n.pixel_id = ? AND n.destination > ?' => [$pixel, $destination], 'n.pixel_id > ?' => [$pixel]] as $where => $values) {
                $stmt = ReceiverTurns::prepare($this->conn, "SELECT n.pixel_id, n.destination, n.user_id, n.next_attempt_at FROM 202_notification_pending n FORCE INDEX (receiver_due)
                    WHERE n.status = 'pending' AND $where ORDER BY n.status, n.pixel_id, n.destination, n.next_attempt_at LIMIT 1");
                $this->conn->bind($stmt, str_repeat('i', count($values)), $values);
                if (($row = $this->conn->fetchOne($stmt)) !== null) {
                    break;
                }
            }
            if ($row === null) {
                return $oldest;
            }
            [$pixel, $destination] = [(int) $row['pixel_id'], (int) $row['destination']];
            $oldest[] = ['receiver' => $pixel * self::URLS_PER_PIXEL + $destination, 'user_id' => (int) $row['user_id'], 'due' => (int) $row['next_attempt_at']];
        }
    }

    /**
     * oldestOfEach() of these conversions.
     *
     * @param non-empty-list<int> $convIds
     * @return list<array{receiver: int, user_id: int, due: int}>
     */
    private function oldestOfEachFor(array $convIds): array
    {
        $stmt = $this->conn->prepareWrite("SELECT n.pixel_id, n.destination, MIN(n.user_id) AS user_id, MIN(n.next_attempt_at) AS due FROM 202_notification_pending n
            WHERE n.status = 'pending' AND n.conv_id IN (" . implode(',', array_fill(0, count($convIds), '?')) . ')
            GROUP BY n.pixel_id, n.destination');
        $this->conn->bind($stmt, str_repeat('i', count($convIds)), $convIds);
        $oldest = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $oldest[] = ['receiver' => (int) $row['pixel_id'] * self::URLS_PER_PIXEL + (int) $row['destination'],
                'user_id' => (int) $row['user_id'], 'due' => (int) $row['due']];
        }

        return $oldest;
    }

    /**
     * Send what is due: pending rows whose next attempt has come, at most
     * $limit. Optionally only rows of the given conversions. The traffic
     * sources take turns (ReceiverTurns, one receiver per pixel URL), those
     * that failed or were slow last, and a host that gave no answer is not
     * asked again in the same run, so one that is down cannot hold up the
     * rest. No row is claimed after $seconds, but for one of a source in
     * trouble when the run came to none.
     *
     * A `reached` or `correction` whose visitor has refused consent by now
     * (AdPlatformConsent) is not sent: it is `withheld`, with the reason.
     *
     * @param list<int>|null $convIds
     * @return array{sent: int, failed: int, retrying: int, withheld: int}
     */
    public function sendDue(int $limit, ?array $convIds = null, int $seconds = 50): array
    {
        $unanswered = [];
        $now = $this->now();
        $tracksTransport = $this->hasNotificationColumn('transport_lease_until');
        $tracksEvidence = $tracksTransport && $this->hasNotificationColumn('attempt_evidence');
        // The refusal is read beside each row; the ledger row is the account's own.
        $select = static fn (string $parts): string => 'SELECT n.notification_id, n.notification_id AS turn_id, n.user_id, n.conv_id,
                cl.click_id, n.pixel_id, n.created_at, n.next_attempt_at,
                n.destination, n.url, n.attempts, n.kind, '
            . ($tracksEvidence ? 'n.attempt_evidence, ' : 'NULL AS attempt_evidence, ') . $parts
            . " FROM 202_notification_pending AS n" . ($convIds === null ? ' FORCE INDEX (receiver_due)' : '') . "
                LEFT JOIN 202_conversion_logs AS cl ON cl.conv_id = n.conv_id AND cl.user_id = n.user_id
                WHERE n.status = 'pending' AND n.next_attempt_at <= ?
                  AND (n.kind = 'retraction' OR cl.deleted = 0)";
        $sql = '';
        $types = 'i';
        $binds = [$now];
        if ($tracksTransport) {
            // After deletion no new announcement can claim a deleted
            // conversion. Wait for claims already committed at this click
            // and destination, even if the planner cancelled their rows.
            // The ids differ anyway; said, MariaDB looks each one up and does not read the whole table once a page.
            $sql = " AND (n.transport_lease_until IS NULL OR n.transport_lease_until <= ?)
                     AND (n.kind = 'retraction' OR NOT EXISTS (
                        SELECT 1 FROM 202_notification_pending zeroing
                        WHERE zeroing.conv_id = n.conv_id AND zeroing.user_id = n.user_id
                          AND zeroing.pixel_id = n.pixel_id AND zeroing.destination = n.destination
                          AND zeroing.kind = 'retraction' AND zeroing.transport_lease_until > ?
                          AND zeroing.notification_id <> n.notification_id
                     ))
                     AND (n.kind <> 'retraction' OR NOT EXISTS (
                        SELECT 1 FROM 202_conversion_logs sibling
                        JOIN 202_notification_pending flight ON flight.conv_id = sibling.conv_id
                            AND flight.user_id = sibling.user_id
                        WHERE sibling.user_id = n.user_id AND sibling.click_id = cl.click_id AND sibling.deleted = 1
                          AND flight.pixel_id = n.pixel_id AND flight.destination = n.destination
                          AND flight.kind IN ('reached', 'correction') AND flight.transport_lease_until > ?
                          AND flight.notification_id <> n.notification_id
                     ))";
            $types .= 'iii';
            array_push($binds, $now, $now, $now);
        }
        if ($convIds !== null) {
            if ($convIds === []) {
                return ['sent' => 0, 'failed' => 0, 'retrying' => 0, 'withheld' => 0];
            }
            $sql .= ' AND n.conv_id IN (' . implode(',', array_fill(0, count($convIds), '?')) . ')';
            $types .= str_repeat('i', count($convIds));
            array_push($binds, ...$convIds);
        }
        $sql .= ' AND n.pixel_id = ? AND n.destination = ? AND n.next_attempt_at >= ?
                  AND (n.next_attempt_at > ? OR n.notification_id > ?) ORDER BY n.next_attempt_at, n.notification_id LIMIT ?';
        $types .= 'iiiiii';
        $parts = ConsentWithheld::partsSql();
        $page = function (int $receiver, array $after, int $rows) use ($select, $sql, $types, $binds, &$parts): array {
            try {
                $stmt = ReceiverTurns::prepare($this->conn, $select($parts) . $sql);
            } catch (\Throwable $e) {
                // Before the 1.9.80 upgrade no refusal is kept to read; queueReached() held back the writer's own.
                if (!ConsentWithheld::storageMissing($e)) {
                    throw $e;
                }
                $parts = "'0' AS refused_request, '0' AS refused_replaced, '0' AS refused_visit";
                $stmt = ReceiverTurns::prepare($this->conn, $select($parts) . $sql);
            }
            $this->conn->bind($stmt, $types, [...$binds, intdiv($receiver, self::URLS_PER_PIXEL), $receiver % self::URLS_PER_PIXEL,
                $after[0], $after[0], $after[1], $rows]);
            $found = $this->conn->fetchAll($stmt);
            // What was said of a conversion first goes first, where both are due.
            usort($found, static fn (array $a, array $b): int => (int) $a['notification_id'] <=> (int) $b['notification_id']);

            return $found;
        };
        $due = ReceiverTurns::due($convIds === null ? $this->oldestOfEach() : $this->oldestOfEachFor($convIds), 'receiver', $now);
        $limit = max(1, $limit);
        $seconds = max(1, $seconds);
        $clock = $this->clock === null ? static fn (): float => microtime(true) : \Closure::fromCallable($this->clock);
        // No longer run for a source that begins to hang: this one fits several such tries.
        $turns = new ReceiverTurns($this->conn, self::RECEIVERS, $clock, $clock() + $seconds, $limit, $seconds / $limit, 0);

        $out = ['sent' => 0, 'failed' => 0, 'retrying' => 0, 'withheld' => 0];
        foreach ($turns->rows($due, $page) as $row) {
            $origin = PostbackSender::origin((string) $row['url']);
            if (isset($unanswered[$origin])) {
                $turns->rest(true);
                continue;
            }
            $id = (int) $row['notification_id'];
            $userId = (int) $row['user_id'];
            $consent = AdPlatformConsent::fromParts($row);
            if ((string) $row['kind'] !== self::KIND_RETRACTION && !$consent->allows()) {
                $hold = $this->conn->prepareWrite(
                    "UPDATE 202_notification_pending SET status = 'withheld', last_error = ?
                     WHERE notification_id = ? AND user_id = ? AND status = 'pending' AND attempts = ?"
                    . ($tracksTransport ? ' AND (transport_lease_until IS NULL OR transport_lease_until <= ?)' : '')
                );
                $holdValues = [mb_strimwidth((string) $consent->reason(), 0, 255, '…', 'UTF-8'), $id, $userId, (int) $row['attempts']];
                $this->conn->bind($hold, $tracksTransport ? 'siiii' : 'siii',
                    $tracksTransport ? [...$holdValues, $now] : $holdValues);
                if ($this->conn->executeUpdate($hold) === 1) {
                    $out['withheld']++;
                }
                continue;
            }
            $attempts = (int) $row['attempts'] + 1;
            $lastTry = NotificationAttemptEvidence::lastTry($row['attempt_evidence']);
            $recordsAttempt = $tracksEvidence && $row['kind'] !== self::KIND_RETRACTION && $attempts <= $lastTry;
            // Claim: only the worker that moves the attempt count sends.
            $claimedAt = $this->now();
            $leaseSet = $tracksTransport ? ', n.transport_lease_until = ?' : '';
            $evidenceSet = $recordsAttempt ? ", n.attempt_evidence = JSON_SET(
                IF(JSON_VALID(n.attempt_evidence), n.attempt_evidence, JSON_OBJECT('legacy_through', ?, 'legacy_at', ?)),
                ?, JSON_ARRAY('open', ?))" : '';
            $available = $tracksTransport ? ' AND (n.transport_lease_until IS NULL OR n.transport_lease_until <= ?)' : '';
            // A revival can cancel a zero already in transport. Recheck its
            // lease in the claim itself, including on a stale worker page.
            $waitForZero = $tracksTransport && $row['kind'] !== self::KIND_RETRACTION;
            $join = '';
            if ($waitForZero) {
                $join = " LEFT JOIN 202_notification_pending zeroing
                    ON zeroing.conv_id = n.conv_id AND zeroing.user_id = n.user_id
                    AND zeroing.pixel_id = n.pixel_id AND zeroing.destination = n.destination
                    AND zeroing.kind = 'retraction' AND zeroing.transport_lease_until > ?";
                $available .= ' AND zeroing.notification_id IS NULL';
            }
            $claim = $this->conn->prepareWrite(
                "UPDATE 202_notification_pending n$join SET n.attempts = ?, n.next_attempt_at = ?$leaseSet$evidenceSet
                 WHERE n.notification_id = ? AND n.user_id = ? AND n.status = 'pending' AND n.attempts = ?$available
                   AND (n.kind = 'retraction' OR EXISTS (
                       SELECT 1 FROM 202_conversion_logs cl WHERE cl.conv_id = n.conv_id
                         AND cl.user_id = n.user_id AND cl.deleted = 0
                   ))"
            );
            // A replayed row's waits start over with its tries.
            $try = $attempts - ($lastTry - self::MAX_ATTEMPTS);
            $next = $claimedAt + self::backoff($try);
            $claimValues = $waitForZero ? [$claimedAt, $attempts, $next] : [$attempts, $next];
            if ($tracksTransport) {
                $claimValues[] = $claimedAt + self::TRANSPORT_LEASE_SECONDS;
            }
            if ($recordsAttempt) {
                array_push($claimValues, $attempts - 1, NotificationAttemptEvidence::legacyClaimTime($row),
                    NotificationAttemptEvidence::path($attempts), $claimedAt);
            }
            array_push($claimValues, $id, $userId, $attempts - 1);
            if ($tracksTransport) {
                $claimValues[] = $claimedAt;
            }
            $this->conn->bind($claim, ($waitForZero ? 'i' : '') . ($tracksTransport ? 'iii' : 'ii') . ($recordsAttempt ? 'iisi' : '')
                . ($tracksTransport ? 'iiii' : 'iii'), $claimValues);
            if ($this->conn->executeUpdate($claim) !== 1) {
                continue;
            }

            // One row, one URL (queueReached()): a retry resends only the
            // destination that did not accept it.
            $url = (string) $row['url'];
            $result = PostbackResult::of(($this->fetch)($url));
            $turns->tried($result->isDelivered());
            if ($result->isDelivered()) {
                $sent = $this->recordAcknowledgement($id, $userId, $attempts, $tracksTransport, $recordsAttempt);
                if ($sent === 0 && $tracksTransport) {
                    $this->recordLateAcknowledgement($row, $attempts, $recordsAttempt);
                }
                $out['sent'] += $sent;
                continue;
            }
            // A host that gave no answer (a timeout, no connection) or asked to be
            // left alone waits for the next run; one that only answered an error is not slow.
            if (!$result->isRefused() && ($result->status === null || ($result->retryAfter ?? 0) > 0)) {
                $unanswered[$origin] = true;
                $turns->rest();
            }
            $error = mb_strimwidth($result->reason, 0, 255, '…', 'UTF-8');
            if ($result->isRefused()) {
                // The host only: the path and query can carry the network's key.
                error_log('traffic source postback refused for pixel ' . (int) $row['pixel_id']
                    . ' (notification ' . $id . ', ' . PostbackSender::origin($url) . '): ' . $result->reason);
            }
            $status = $result->isRefused() || $result->status === RetryPolicy::GONE || $attempts >= $lastTry ? 'failed' : 'pending';
            $release = $tracksTransport ? ', transport_lease_until = NULL' : '';
            $outcome = $result->definitiveNonDelivery ? NotificationAttemptEvidence::REJECTED : NotificationAttemptEvidence::UNCERTAIN;
            $finishedAt = $recordsAttempt ? $this->now() : null;
            $evidenceSet = $recordsAttempt ? self::ATTEMPT_RESULT_SQL : '';
            // Before the evidence column, a claim's time is read back from its unshortened wait (legacyClaimTime()).
            $waitSet = $tracksEvidence ? ', next_attempt_at = ?' : '';
            $wait = $tracksEvidence ? [$this->now() + RetryPolicy::delay($try, $result->retryAfter)] : [];
            $mark = $this->conn->prepareWrite(
                // An older attempt's receipt can land while this one runs.
                "UPDATE 202_notification_pending SET status = IF(sent_at IS NULL, ?, 'sent'),
                    last_error = IF(sent_at IS NULL, ?, NULL)$waitSet$release$evidenceSet
                 WHERE notification_id = ? AND user_id = ? AND status = 'pending' AND attempts = ?"
            );
            $evidenceValues = $recordsAttempt ? [NotificationAttemptEvidence::path($attempts), $outcome, $finishedAt] : [];
            $this->conn->bind($mark, 'ss' . ($wait === [] ? '' : 'i') . ($recordsAttempt ? 'ssi' : '') . 'iii',
                [$status, $error, ...$wait, ...$evidenceValues, $id, $userId, $attempts]);
            $changed = $this->conn->executeUpdate($mark);
            if ($changed === 0 && $recordsAttempt) {
                $this->recordLateFailure($row, $attempts, $outcome, $finishedAt);
            } elseif ($changed === 0 && $tracksTransport) {
                $releaseCancelled = $this->conn->prepareWrite(
                    "UPDATE 202_notification_pending SET transport_lease_until = NULL
                     WHERE notification_id = ? AND user_id = ? AND status = 'cancelled' AND attempts = ?"
                );
                $this->conn->bind($releaseCancelled, 'iii', [$id, $userId, $attempts]);
                $this->conn->executeUpdate($releaseCancelled);
            }
            if ($changed === 0 && $status === 'pending') {
                // Repeating the same error can leave the row unchanged.
                // Count the retry only while its claim still stands.
                $current = $this->conn->prepareWrite(
                    "SELECT notification_id FROM 202_notification_pending
                     WHERE notification_id = ? AND user_id = ? AND status = 'pending' AND attempts = ?"
                );
                $this->conn->bind($current, 'iii', [$id, $userId, $attempts]);
                $changed = $this->conn->fetchOne($current) !== null ? 1 : 0;
            }
            $out[$status === 'failed' ? 'failed' : 'retrying'] += $changed;
        }

        return $out;
    }

    /**
     * Put a failed row back in the queue with all its tries, once what it says
     * still stands: its conversion lives (a retraction's was retired) and no
     * later message about it went to the same destination. The attempts go on
     * counting, since retiring the conversion reads what each may have told
     * the traffic source (NotificationAttemptEvidence). Null when it is
     * queued, else why it is not.
     */
    public function replay(int $userId, int $id): ?string
    {
        if (!$this->hasNotificationColumn('attempt_evidence')) {
            return 'the database upgrade has not finished';
        }
        $find = $this->conn->prepareWrite(
            'SELECT n.conv_id, n.pixel_id, n.destination, n.kind, cl.click_id FROM 202_notification_pending n
             JOIN 202_conversion_logs cl ON cl.conv_id = n.conv_id AND cl.user_id = n.user_id
             WHERE n.notification_id = ? AND n.user_id = ?'
        );
        $this->conn->bind($find, 'ii', [$id, $userId]);
        $row = $this->conn->fetchOne($find);
        if ($row === null) {
            return 'its conversion is no longer on file';
        }
        $convId = (int) $row['conv_id'];
        $retraction = $row['kind'] === self::KIND_RETRACTION;

        return $this->conn->transaction(function () use ($userId, $id, $row, $convId, $retraction): ?string {
            $conversions = array_column($this->lockClickConversions($userId, (int) $row['click_id']), null, 'conv_id');
            $retired = !isset($conversions[$convId]) || (int) $conversions[$convId]['deleted'] === 1;
            if ($retired !== $retraction) {
                return $retraction ? 'its conversion counts again' : 'its conversion was deleted or replaced';
            }
            $rows = $this->lockOutcomeNotifications($userId, $retraction ? array_keys($conversions) : [$convId],
                (int) $row['pixel_id'], (int) $row['destination'], true);
            $failed = $rows[$id] ?? null;
            if ($failed === null || $failed['status'] !== 'failed') {
                return 'its status changed; read the log again';
            }
            foreach ($rows as $other => $later) {
                if ($other > $id && $later['status'] !== 'cancelled') {
                    return 'a later message about the same conversion follows it';
                }
            }
            $attempts = (int) $failed['attempts'];
            if ($attempts >= self::REPLAY_CEILING) {
                return 'it was tried ' . $attempts . ' times already';
            }
            $queue = $this->conn->prepareWrite(
                "UPDATE 202_notification_pending SET attempt_evidence = JSON_SET(IF(JSON_VALID(attempt_evidence), attempt_evidence,
                        JSON_OBJECT('legacy_through', attempts, 'legacy_at', ?)), ?, ?), status = 'pending', next_attempt_at = ?
                 WHERE notification_id = ? AND user_id = ? AND status = 'failed'"
            );
            $this->conn->bind($queue, 'isiiii', [NotificationAttemptEvidence::legacyClaimTime($failed), '$' . '.' . NotificationAttemptEvidence::LAST_TRY,
                $attempts + self::MAX_ATTEMPTS, $this->now(), $id, $userId]);
            if ($this->conn->executeUpdate($queue) !== 1) {
                throw new \RuntimeException('notification ' . $id . ' could not be queued again');
            }

            return null;
        });
    }

    private function hasNotificationColumn(string $column): bool
    {
        try {
            $probe = $this->conn->prepareWrite("SELECT $column FROM 202_notification_pending LIMIT 0");
            $probe->close();
        } catch (\Throwable $error) {
            if (!Connection::isMysqlError($error, 1054, 'Unknown column')) {
                throw $error;
            }
            return false;
        }

        return true;
    }

    /**
     * Persist the normal receipt and its account-local order together.
     * Take the notification row first, as account purge does. A cancelled
     * claim is reconciled separately without changing its status.
     */
    private function recordAcknowledgement(int $id, int $userId, int $attempts, bool $tracksTransport, bool $recordsAttempt): int
    {
        $sentAt = $this->now();
        $release = $tracksTransport ? ', transport_lease_until = NULL' : '';
        $evidenceSet = $recordsAttempt ? self::ATTEMPT_RESULT_SQL : '';
        $evidenceValues = $recordsAttempt ? [NotificationAttemptEvidence::path($attempts), NotificationAttemptEvidence::ACKNOWLEDGED, $sentAt] : [];
        $record = function () use ($id, $userId, $attempts, $sentAt, $release, $evidenceSet, $evidenceValues): int {
            $done = $this->conn->prepareWrite(
                "UPDATE 202_notification_pending SET status = 'sent', sent_at = ?, last_error = NULL$release$evidenceSet
                 WHERE notification_id = ? AND user_id = ? AND status = 'pending' AND attempts = ?"
            );
            $this->conn->bind($done, 'i' . ($evidenceValues === [] ? '' : 'ssi') . 'iii', [$sentAt, ...$evidenceValues, $id, $userId, $attempts]);
            if ($this->conn->executeUpdate($done) !== 1) {
                return 0;
            }
            if ($evidenceSet !== '' && $attempts > 1) {
                $this->coverEarlierTimeouts($id, $userId);
            }
            $this->stampAcknowledgement($id, $userId);
            return 1;
        };

        return $this->conn->inTransaction() ? $this->conn->joinTransaction($record) : $this->conn->transaction($record);
    }

    /** A confirmed retry follows already completed timeouts, even across a clock rollback. */
    private function coverEarlierTimeouts(int $id, int $userId): void
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT attempt_evidence FROM 202_notification_pending WHERE notification_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'ii', [$id, $userId]);
        $raw = $this->conn->fetchOne($stmt)['attempt_evidence'] ?? null;
        $covered = $raw === null ? null : NotificationAttemptEvidence::coverUncertainties($raw);
        if ($covered !== null) {
            $update = $this->conn->prepareWrite(
                'UPDATE 202_notification_pending SET attempt_evidence = ? WHERE notification_id = ? AND user_id = ?'
            );
            $this->conn->bind($update, 'sii', [$covered, $id, $userId]);
            $this->conn->executeUpdate($update);
        }
    }

    /** The caller holds the notification row and commits the receipt with its order. */
    private function stampAcknowledgement(int $id, int $userId): void
    {
        try {
            $advance = $this->conn->prepareWrite(
                'INSERT INTO 202_notification_ack_counters (user_id, last_sequence) VALUES (?, 1)
                 ON DUPLICATE KEY UPDATE last_sequence = last_sequence + 1'
            );
            $stamp = $this->conn->prepareWrite(
                'UPDATE 202_notification_pending SET acknowledgement_sequence = ? WHERE notification_id = ? AND user_id = ?'
            );
        } catch (\Throwable $error) {
            if (!Connection::isMysqlError($error, 1146, "doesn't exist")
                && !Connection::isMysqlError($error, 1054, 'Unknown column')) {
                throw $error;
            }
            // Code first in a rolling upgrade: preserve the receipt.
            return;
        }
        $this->conn->bind($advance, 'i', [$userId]);
        $this->conn->executeUpdate($advance);
        // A restore may leave even a nonempty counter behind its receipts.
        // The upsert holds this account's counter until we commit the stamp.
        $read = $this->conn->prepareWrite(
            'SELECT last_sequence, GREATEST(last_sequence, (
                SELECT COALESCE(MAX(acknowledgement_sequence), 0) + 1
                FROM 202_notification_pending WHERE user_id = ?
             )) AS next_sequence FROM 202_notification_ack_counters WHERE user_id = ?'
        );
        $this->conn->bind($read, 'ii', [$userId, $userId]);
        $counter = $this->conn->fetchOne($read);
        $sequence = $counter['next_sequence'] ?? null;
        if ($sequence === null) {
            throw new \RuntimeException('The notification acknowledgement sequence could not be read');
        }
        if ((string) $sequence !== (string) $counter['last_sequence']) {
            $resume = $this->conn->prepareWrite(
                'UPDATE 202_notification_ack_counters SET last_sequence = ? WHERE user_id = ?'
            );
            $this->conn->bind($resume, 'si', [(string) $sequence, $userId]);
            $this->conn->executeUpdate($resume);
        }
        $this->conn->bind($stamp, 'sii', [(string) $sequence, $id, $userId]);
        $this->conn->executeUpdate($stamp);
    }

    /**
     * Record a successful send whose claim was cancelled or overtaken.
     * Keep the newer attempt's status and lease. When this closes an outcome
     * already retired, replace the older queued retraction for its destination.
     *
     * @param array<string, mixed> $row
     */
    private function recordLateAcknowledgement(array $row, int $attempts, bool $recordsAttempt): void
    {
        $id = (int) $row['notification_id'];
        $userId = (int) $row['user_id'];
        $convId = (int) $row['conv_id'];
        $clickId = (int) ($row['click_id'] ?? 0);
        $pixel = (int) $row['pixel_id'];
        $destination = (int) $row['destination'];
        $now = $this->now();
        $record = function () use ($id, $userId, $convId, $clickId, $pixel, $destination, $attempts, $now, $recordsAttempt): void {
            // Match click retirement by locking conversions before notifications.
            // Like account purge, take the acknowledgement counter after the notifications.
            $conversions = array_column($this->lockClickConversions($userId, $clickId), null, 'conv_id');
            if (!isset($conversions[$convId])) {
                return;
            }
            $deleted = (int) $conversions[$convId]['deleted'] === 1;
            $ids = $deleted ? array_keys($conversions) : [$convId];
            $notifications = $this->lockOutcomeNotifications($userId, $ids, $pixel, $destination, $deleted);
            if (!isset($notifications[$id]) || (int) $notifications[$id]['attempts'] < $attempts) {
                return;
            }

            $evidenceSet = $recordsAttempt ? self::ATTEMPT_RESULT_SQL : '';
            $evidenceValues = $recordsAttempt ? [NotificationAttemptEvidence::path($attempts), NotificationAttemptEvidence::ACKNOWLEDGED, $now] : [];
            $settles = "status IN ('pending', 'failed') AND (transport_lease_until IS NULL OR transport_lease_until <= ?)";
            $receipt = $this->conn->prepareWrite(
                // A newer attempt that already finished, even with a refusal,
                // leaves nothing to retry. One still holding its lease settles
                // the row itself when it finishes. Assignments run in order.
                "UPDATE 202_notification_pending SET
                    last_error = IF($settles, NULL, last_error),
                    status = IF($settles, 'sent', status),
                    sent_at = ?,
                    transport_lease_until = IF(attempts = ?, NULL, transport_lease_until)$evidenceSet
                 WHERE notification_id = ? AND user_id = ?"
            );
            $this->conn->bind($receipt, 'iiii' . ($recordsAttempt ? 'ssi' : '') . 'ii', [$now, $now, $now, $attempts, ...$evidenceValues, $id, $userId]);
            $this->conn->executeUpdate($receipt);
            if ($recordsAttempt && (int) $notifications[$id]['attempts'] > 1) {
                $this->coverEarlierTimeouts($id, $userId);
            }
            $this->stampAcknowledgement($id, $userId);
            if ($notifications[$id]['kind'] === self::KIND_RETRACTION) {
                // A slow zero can arrive after revival, even after a second
                // worker delivered the restoration on expiry of the lease.
                if ($deleted) {
                    // Another worker can have queued a replacement while this
                    // zero was in flight. Its new receipt can cover that work.
                    $fresh = $this->lockOutcomeNotifications($userId, $ids, $pixel, $destination, true);
                    $chain = self::retiredOutcome($conversions, $convId, $fresh);
                    [$cancel] = $this->planRetirementOutcomes([$chain]);
                    foreach ($cancel as $pendingId) {
                        $pending = $chain[$pendingId];
                        if ($pending['kind'] === self::KIND_RETRACTION && $pending['transport_lease_until'] === null) {
                            $this->setStatus($pendingId, 'cancelled', 'a later retraction receipt settled the announcement');
                        }
                    }
                } elseif ($conversions[$convId]['replacement'] === null) {
                    foreach ($notifications as $notification) {
                        if ($notification['kind'] === self::KIND_CORRECTION && $notification['status'] === 'pending'
                            && $notification['transport_lease_until'] === null) {
                            return;
                        }
                    }
                    $this->amend($userId, $convId, $pixel, $destination, self::KIND_CORRECTION,
                        $convId, '0', 'the retraction reached its destination after revival', $now);
                }
                return;
            }
            if (!$deleted) {
                return;
            }

            $notifications[$id]['sent_at'] = $now;
            $notifications = self::retiredOutcome($conversions, $convId, $notifications);
            $waiting = false;
            foreach ($notifications as $notificationId => $notification) {
                if ($notification['kind'] !== self::KIND_RETRACTION || $notification['status'] !== 'pending') {
                    continue;
                }
                if (!$waiting && (int) $notification['conv_id'] === $convId && $notification['transport_lease_until'] === null) {
                    $waiting = true;
                    continue;
                }
                // An older sibling targets the wrong transaction. A claimed
                // retraction may have gone out already and must not retry.
                $this->setStatus($notificationId, 'cancelled', 'another retraction follows the last acknowledged announcement');
            }
            if (!$waiting) {
                $this->amend($userId, $convId, $pixel, $destination, self::KIND_RETRACTION,
                    $convId, null, 'the cancelled announcement reached its destination', $now);
            }
        };
        if ($this->conn->inTransaction()) {
            $this->conn->joinTransaction($record);
        } else {
            $this->conn->transaction($record);
        }
    }

    /** @param array<string, mixed> $row */
    private function recordLateFailure(array $row, int $attempts, string $outcome, int $finishedAt): void
    {
        $id = (int) $row['notification_id'];
        $userId = (int) $row['user_id'];
        $convId = (int) $row['conv_id'];
        $clickId = (int) ($row['click_id'] ?? 0);
        $pixel = (int) $row['pixel_id'];
        $destination = (int) $row['destination'];
        $record = function () use ($id, $userId, $convId, $clickId, $pixel, $destination, $attempts, $outcome, $finishedAt): void {
            $conversions = array_column($this->lockClickConversions($userId, $clickId), null, 'conv_id');
            if (!isset($conversions[$convId])) {
                return;
            }
            $replan = (int) $conversions[$convId]['deleted'] === 1;
            $ids = $replan ? array_keys($conversions) : [$convId];
            $notifications = $this->lockOutcomeNotifications($userId, $ids, $pixel, $destination, $replan);
            if (!isset($notifications[$id]) || (int) $notifications[$id]['attempts'] < $attempts) {
                return;
            }

            // All notifications for this click and receiver are locked. This
            // ordinal is a lower bound, never a receipt for a timed-out send.
            $watermark = null;
            if ($replan && $outcome === NotificationAttemptEvidence::UNCERTAIN) {
                $watermark = max([0, ...array_map('intval', array_column($notifications, 'acknowledgement_sequence'))]);
            }
            $mark = $this->conn->prepareWrite(
                'UPDATE 202_notification_pending SET transport_lease_until = IF(attempts = ?, NULL, transport_lease_until),
                    attempt_evidence = JSON_SET(attempt_evidence, ?, JSON_ARRAY(?, ?, ?))
                 WHERE notification_id = ? AND user_id = ?'
            );
            $this->conn->bind($mark, 'issiiii', [$attempts, NotificationAttemptEvidence::path($attempts),
                $outcome, $finishedAt, $watermark, $id, $userId]);
            $this->conn->executeUpdate($mark);
            if (!$replan) {
                return;
            }

            // Deletion planned while this attempt still could have reached its
            // destination. Replan only this replacement chain and destination.
            $read = $this->conn->prepareWrite('SELECT attempt_evidence FROM 202_notification_pending WHERE notification_id = ?');
            $this->conn->bind($read, 'i', [$id]);
            $notifications[$id]['attempt_evidence'] = $this->conn->fetchOne($read)['attempt_evidence'] ?? null;
            $notifications = self::retiredOutcome($conversions, $convId, $notifications);
            [$cancel, $retractions] = $this->planRetirementOutcomes([$notifications]);
            foreach ($cancel as $notificationId) {
                if ($notifications[$notificationId]['kind'] === self::KIND_RETRACTION) {
                    $this->setStatus($notificationId, 'cancelled', 'a completed announcement attempt changed the required retraction');
                }
            }
            foreach ($retractions as [$target, $targetPixel, $targetDestination]) {
                $this->amend($userId, $target, $targetPixel, $targetDestination, self::KIND_RETRACTION,
                    $target, null, 'announced by conversion ' . $target, $finishedAt);
            }
        };
        if ($this->conn->inTransaction()) {
            $this->conn->joinTransaction($record);
        } else {
            $this->conn->transaction($record);
        }
    }

    /**
     * Lock this click's rows at a single destination before following
     * correction links. An active conversion needs only its own rows.
     *
     * @param list<int> $chain
     * @return array<int, array<string, mixed>>
     */
    private function lockOutcomeNotifications(int $userId, array $chain, int $pixel, int $destination, bool $withEvidence = false): array
    {
        $notifications = [];
        $sequence = $withEvidence && $this->hasNotificationColumn('acknowledgement_sequence') ? 'acknowledgement_sequence' : 'NULL';
        $attempts = $withEvidence && $this->hasNotificationColumn('attempt_evidence') ? 'attempt_evidence' : 'NULL';
        $evidence = $withEvidence ? ", pixel_id, destination, created_at, next_attempt_at, sent_at, $attempts AS attempt_evidence,
            $sequence AS acknowledgement_sequence" : '';
        foreach (array_chunk($chain, 500) as $ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->conn->prepareWrite(
                "SELECT notification_id, conv_id, kind, status, attempts, transport_lease_until$evidence
                 FROM 202_notification_pending WHERE user_id = ? AND pixel_id = ? AND destination = ?
                   AND conv_id IN ($placeholders)
                 ORDER BY conv_id, notification_id FOR UPDATE"
            );
            $this->conn->bind($stmt, 'iii' . str_repeat('i', count($ids)), [$userId, $pixel, $destination, ...$ids]);
            foreach ($this->conn->fetchAll($stmt) as $notification) {
                $notifications[(int) $notification['notification_id']] = $notification;
            }
        }

        return $notifications;
    }

    /**
     * A click deletion retires every conversion in the chain. A single
     * conversion deletion must leave its still-live siblings alone.
     *
     * @param array<int, array<string, mixed>> $conversions
     * @param array<int, array<string, mixed>> $notifications locked rows for one destination
     * @return array<int, array<string, mixed>>
     */
    private static function retiredOutcome(array $conversions, int $convId, array $notifications): array
    {
        $replacements = [];
        foreach ($conversions as $id => $conversion) {
            $replacements[$id] = $conversion['replacement'] !== null ? (int) $conversion['replacement'] : null;
        }
        $parents = self::replacementParents($replacements);
        foreach (self::correctionLinks($parents, $notifications) as $links) {
            $parents = $links + $parents;
        }
        $root = self::replacementRoot($parents, $convId);
        $chain = [];
        foreach ($conversions as $id => $conversion) {
            if (self::replacementRoot($parents, $id) !== $root) {
                continue;
            }
            if ((int) $conversion['deleted'] === 0) {
                $chain = [$convId => true];
                break;
            }
            $chain[$id] = true;
        }

        return array_filter($notifications, static fn (array $row): bool => isset($chain[(int) $row['conv_id']]));
    }

    /** The longest wait after attempt $n fails, and what a claim holds the row for. */
    public static function backoff(int $attempt): int
    {
        return RetryPolicy::backoff($attempt);
    }

    /**
     * The URL with its known tokens filled, each value rawurlencoded as
     * replaceTokens() does (with @ kept), and a known token that has no
     * value emptied. Unknown [[tokens]] are left as they are. The rules are
     * TrafficSourcePixels' (the tracker's and gpb's), so a queued postback
     * reads exactly as an immediate one would.
     *
     * @param array<string, scalar|null> $tokens
     */
    public static function replaceTokens(string $url, array $tokens): string
    {
        return TrafficSourcePixels::replaceTokens($url, $tokens, 1);
    }

    /**
     * A ledger amount ("12.50000") as a network reads money: at least two
     * decimals, and no trailing zeros past them ("12.50", "0.12345").
     */
    public static function money(string $amount): string
    {
        if (preg_match('/^(-?\d+)(?:\.(\d*))?$/D', $amount, $m) !== 1) {
            return $amount;
        }
        $fraction = rtrim($m[2] ?? '', '0');

        return $m[1] . '.' . str_pad($fraction, 2, '0');
    }

    /**
     * What the outbox holds for a conversion's `reached` announcement:
     * rows in all, rows neither cancelled nor withheld (queued, sent or
     * failed), rows still waiting to go out, and rows withheld for consent.
     *
     * @return array{total: int, live: int, pending: int, withheld: int}
     */
    public function reachedState(int $convId): array
    {
        $stmt = $this->conn->prepareWrite(
            "SELECT COUNT(*) AS total, COALESCE(SUM(status NOT IN ('cancelled', 'withheld')), 0) AS live,
                    COALESCE(SUM(status = 'pending'), 0) AS pending, COALESCE(SUM(status = 'withheld'), 0) AS withheld
             FROM 202_notification_pending WHERE conv_id = ? AND kind = 'reached'"
        );
        $this->conn->bind($stmt, 'i', [$convId]);
        $row = $this->conn->fetchOne($stmt) ?? [];

        return [
            'total' => (int) ($row['total'] ?? 0), 'live' => (int) ($row['live'] ?? 0),
            'pending' => (int) ($row['pending'] ?? 0), 'withheld' => (int) ($row['withheld'] ?? 0),
        ];
    }

    /**
     * A pixel's destinations: its code's space-separated URLs, numbered by
     * position. Blank runs between them are not destinations, so a doubled
     * space does not shift the numbers of the URLs after it.
     *
     * @return list<string>
     */
    public static function destinations(string $pixelCode): array
    {
        $urls = [];
        foreach (explode(' ', $pixelCode) as $url) {
            if (trim($url) !== '') {
                $urls[] = trim($url);
            }
        }

        return $urls;
    }

    private function insert(int $userId, int $convId, int $pixelId, int $destination, string $kind, int $generation, string $status, string $url, ?string $note, int $now): int
    {
        $stmt = $this->conn->prepareWrite(
            // ON DUPLICATE KEY, not IGNORE: IGNORE would also turn a value
            // the column refuses into a silently truncated row.
            'INSERT INTO 202_notification_pending
                (user_id, conv_id, pixel_id, destination, kind, generation, status, url, attempts, next_attempt_at, last_error, created_at, sent_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, NULL)
             ON DUPLICATE KEY UPDATE notification_id = notification_id'
        );
        $this->conn->bind($stmt, 'iiiisissisi', [$userId, $convId, $pixelId, $destination, $kind, $generation, $status, $url, $now, $note, $now]);

        return $this->conn->executeUpdate($stmt);
    }

    /**
     * Record a correction or retraction of $convId at one destination, as
     * its next generation there: queued for the destination's correction URL
     * when it has one — tokens [[subid]], [[p202_goal_value]] and [[payout]]
     * (the value the network should now hold, 0 for a retraction),
     * [[p202_previous_value]], [[p202_conv_id]], [[p202_original_conv_id]],
     * [[p202_notification]] (the kind), [[transactionid]] / [[t202txid]],
     * [[timestamp]], [[random]] — and stored `suppressed`, with why,
     * otherwise. $previousValue null means $originalConvId's value; the
     * ledger is read only for a URL, so a suppressed amendment needs no row.
     */
    private function amend(int $userId, int $convId, int $pixelId, int $destination, string $kind, int $originalConvId, ?string $previousValue, string $why, int $now): void
    {
        // Locked only when there is one: a locking read of none locks the gap
        // other conversions' notifications go into (CLAUDE.md #36).
        $generation = 0;
        foreach (['', ' FOR UPDATE'] as $lock) {
            $gen = $this->conn->prepareWrite(
                'SELECT generation + 1 AS g FROM 202_notification_pending
                 WHERE conv_id = ? AND pixel_id = ? AND destination = ? AND kind = ? ORDER BY generation DESC LIMIT 1' . $lock
            );
            $this->conn->bind($gen, 'iiis', [$convId, $pixelId, $destination, $kind]);
            $generation = (int) ($this->conn->fetchOne($gen)['g'] ?? 0);
            if ($generation === 0) {
                break;
            }
        }

        $template = ($this->correctionUrl)($pixelId, $destination);
        if ($template === null || trim($template) === '') {
            $status = 'suppressed';
            $url = '';
            $note = mb_strimwidth(self::NO_CORRECTION_URL . ' (' . $why . ')', 0, 255, '…', 'UTF-8');
        } else {
            $row = $this->conversion($convId);
            $holds = $kind === self::KIND_RETRACTION ? '0.00' : self::money($row['value']);
            $status = 'pending';
            $note = null;
            // The amendment's own tokens exist only on a correction URL, so
            // they are filled here rather than added to the tracker's list,
            // where every pixel would blank them; the rest by its rules.
            $own = [
                'p202_previous_value' => self::money($previousValue ?? $this->conversion($originalConvId)['value']),
                'p202_conv_id' => (string) $convId,
                'p202_original_conv_id' => (string) $originalConvId,
                'p202_notification' => $kind,
            ];
            $url = (string) preg_replace_callback(
                '/\[\[(p202_previous_value|p202_conv_id|p202_original_conv_id|p202_notification)\]\]/i',
                static fn (array $m): string => (string) TrafficSourcePixels::encode($own[strtolower($m[1])]),
                trim($template)
            );
            $url = self::replaceTokens($url, [
                'subid' => (string) $row['click_id'],
                'payout' => $holds,
                'p202_goal_value' => $holds,
                'transactionid' => $row['transaction_id'] ?? $row['dedupe_key'],
                'timestamp' => (string) $now,
                'random' => (string) random_int(1000000, 9999999),
            ]);
        }
        if ($this->insert($userId, $convId, $pixelId, $destination, $kind, $generation, $status, $url, $note, $now) !== 1) {
            // Only a concurrent writer at the same generation lands here, and
            // the engine's subject lock rules that out: refused, not lost.
            throw new \RuntimeException('the ' . $kind . ' of conversion ' . $convId . ' at pixel ' . $pixelId . ' destination ' . $destination
                . ' (generation ' . $generation . ') was not recorded');
        }
    }

    /**
     * What an amendment says about a ledger row: its click, its value, and
     * its transaction id or ledger key.
     *
     * @return array{click_id: int, value: string, transaction_id: string|null, dedupe_key: string}
     */
    private function conversion(int $convId): array
    {
        $stmt = $this->conn->prepareWrite('SELECT click_id, click_payout, transaction_id, dedupe_key FROM 202_conversion_logs WHERE conv_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'i', [$convId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            // The user purge deletes a conversion's notifications with it: a
            // notification without its row is a broken link, and an
            // amendment carrying a made-up value would be worse than none.
            throw new \RuntimeException('conversion ' . $convId . ' has notifications but no ledger row');
        }

        return [
            'click_id' => (int) $row['click_id'],
            'value' => (string) $row['click_payout'],
            'transaction_id' => $row['transaction_id'] !== null && $row['transaction_id'] !== '' ? (string) $row['transaction_id'] : null,
            'dedupe_key' => (string) $row['dedupe_key'],
        ];
    }

    private function setStatus(int $id, string $status, string $note): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE 202_notification_pending SET status = ?, last_error = ? WHERE notification_id = ?');
        $this->conn->bind($stmt, 'ssi', [$status, mb_strimwidth($note, 0, 255, '…', 'UTF-8'), $id]);
        $this->conn->executeUpdate($stmt);
    }

}
