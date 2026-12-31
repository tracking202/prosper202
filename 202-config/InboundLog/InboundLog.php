<?php

declare(strict_types=1);

namespace Prosper202\InboundLog;

use Prosper202\Conversion\PostbackAuth\PostbackAuthGate;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Edge\EdgeDelivery;
use Prosper202\Integrations\Registry;

/**
 * The postbacks, pixels and payment notifications this install answered
 * (202_inbound_log): written once per request, read by Setup › Inbound Log
 * and GET /conversions/inbound-log, pruned hourly to each account's newest
 * KEEP_PER_ACCOUNT requests that wrote something (BACKED_OUTCOMES) and its
 * newest KEEP_REFUSED others, and KEEP_UNATTRIBUTED for requests no account
 * was found for. A flood of refusals or of replays (duplicate, already_lead)
 * never evicts a request that wrote a conversion or event.
 *
 * Writing never fails the request it records: one insert, and any error is
 * logged and dropped. A request that wrote nothing (no account, refused, or
 * a replay) is written at most UNBACKED_PER_MINUTE times a minute per
 * account, so a flood cannot outgrow the prune. Only a request that wrote a
 * row, which a sender cannot repeat at will, goes uncapped.
 */
final class InboundLog
{
    public const KEEP_PER_ACCOUNT = 5000;
    /** An account's refused requests kept, apart from its accepted ones. */
    public const KEEP_REFUSED = 5000;
    /** Rows kept for requests no account could be found for (user_id 0). */
    public const KEEP_UNATTRIBUTED = 1000;
    /** Unattributed or refused requests logged per account a minute; the rest are not logged. */
    public const UNBACKED_PER_MINUTE = 60;
    private const UNBACKED_WINDOW_SECONDS = 60;
    private const RETENTION_BUCKETS = 'SELECT accepted, COUNT(*) AS kept, MIN(received_at) AS oldest FROM '
        . TableRegistry::INBOUND_LOG . ' WHERE user_id = ? GROUP BY accepted';
    /** How long one prune may run before it leaves the rest to the next hour. */
    public const PRUNE_SECONDS = 30.0;
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 500;
    /** Rows a prune pass deletes per statement, so no delete holds the table long. */
    public const PRUNE_BATCH = 5000;

    /** Outcomes that leave nothing to fix; every other one is listed as refused. */
    public const ACCEPTED_OUTCOMES = [
        'queued', 'recorded', 'reversed', 'restored', 'duplicate', 'test', 'ignored', 'event_recorded', 'counted',
    ];

    /**
     * Accepted outcomes that wrote a conversion or event, or a receipt that is
     * to become one (the accepted column is 1). The others, a replayed transaction id included, wrote nothing and
     * can be sent at any rate, so they are capped and pruned with the refusals.
     */
    public const BACKED_OUTCOMES = ['queued', 'recorded', 'reversed', 'restored', 'event_recorded'];

    /**
     * Refusals of a conversion that named no click of the account: an unknown
     * subid, none at all, or one that is not a click id. A report's unmatched
     * conversions (unmatched()).
     */
    public const UNMATCHED_OUTCOMES = ['unknown_click', 'no_click', 'malformed_click'];

    /** The classic postbacks and pixels, which the account's postback authentication decides. */
    public const POSTBACK_ENDPOINTS = ['pb', 'gpb', 'px', 'gpx', 'upx'];

    /** The request fields a search reads, beside the row's own click, conversion and transaction id. */
    public const SEARCHED_FIELDS = [
        'subid', 'sid', 'txid', 'transaction_id', 'transactionid', 'order_id', 'orderid', 'oid', 't202txid',
        'ctransreceipt', 'custom_subid', 'invoice_id',
    ];
    public const MAX_SEARCH = 255;

    /** The seconds whose undelivered conversions are said to be all listed, or not. */
    public const UNDELIVERED_WINDOW = 7 * 86400;

    /** How long a "record it now" in progress keeps another from starting on the same row. */
    public const REPLAY_CLAIM_SECONDS = 120;

    private const COLUMNS = 'inbound_id, user_id, received_at, endpoint, method, http_status, outcome, reason,'
        . ' click_id, conversion_id, transaction_id, fields, auth, replayed_at, replay_done, match_method, postback_id';

    public function __construct(private readonly \mysqli $db)
    {
    }

    /** @return list<string> the endpoints a row can name: the postbacks and pixels, then the integrations' */
    public static function endpoints(): array
    {
        return [...self::POSTBACK_ENDPOINTS, ...array_keys(Registry::inbound())];
    }

    /** Answers whether the row was written. */
    public function append(Entry $entry, ?int $now = null): bool
    {
        return $this->insert($entry, $now) !== null;
    }

    /** The row's id, or null when it was not written. */
    public function insert(Entry $entry, ?int $now = null): ?int
    {
        try {
            $now ??= time();
            $userId = max(0, $entry->userId);
            $conn = new Connection($this->db);
            $accepted = $userId > 0 && in_array($entry->outcome, self::BACKED_OUTCOMES, true);
            if (!$accepted && $this->unbackedCapReached($conn, $userId, $now)) {
                if ($userId === 0 || $this->canOmitCappedReceipt($conn, $userId, $now)) {
                    return null;
                }
            }
            // Named only when there is one: until the 1.9.80 upgrade has made the column, no request can name one.
            $onPostback = $entry->postbackId !== null;
            $stmt = $conn->prepareWrite(
                'INSERT INTO ' . TableRegistry::INBOUND_LOG
                . ' (user_id, received_at, endpoint, method, http_status, outcome, accepted, reason, click_id, conversion_id, transaction_id, fields, auth, match_method'
                . ($onPostback ? ', postback_id' : '') . ')'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?' . ($onPostback ? ', ?' : '') . ')'
            );
            $conn->bind($stmt, 'iissisisiissss' . ($onPostback ? 'i' : ''), [
                $userId,
                $now,
                substr($entry->endpoint, 0, 24),
                substr($entry->method, 0, 8),
                $entry->httpStatus,
                substr($entry->outcome, 0, 32),
                $accepted ? 1 : 0,
                mb_substr(Redactor::sentence($entry->reason), 0, 500, 'UTF-8'),
                $entry->clickId,
                $entry->conversionId,
                $entry->transactionId === null ? null : mb_substr(Redactor::scalar($entry->transactionId), 0, 255, 'UTF-8'),
                Redactor::encode($entry->fields),
                in_array($entry->auth, PostbackAuthGate::PRESENTED, true) ? $entry->auth : '',
                $entry->matchMethod === null ? null : substr($entry->matchMethod, 0, 16),
                ...($onPostback ? [$entry->postbackId] : []),
            ]);
            $inboundId = $conn->executeInsert($stmt);
        } catch (\Throwable $e) {
            error_log('Inbound log: the ' . $entry->endpoint . ' request could not be logged: ' . $e->getMessage());

            return null;
        }
        try {
            EdgeDelivery::ofRequest($_SERVER, $conn, $now)?->note($conn, $inboundId, self::settles($entry->outcome));
        } catch (\Throwable $e) {
            error_log('Inbound log: request ' . $inboundId . ' could not be noted as one the edge passed on: ' . $e->getMessage());
        }

        return $inboundId;
    }

    /** Whether the outcome leaves an edge's delivery nothing to report: a duplicate recorded nothing for it. */
    private static function settles(string $outcome): bool
    {
        return $outcome !== 'duplicate' && in_array($outcome, self::ACCEPTED_OUTCOMES, true);
    }

    /**
     * The conversions an edge accepted from the network and this install did
     * not record, newest first: rows of list() an edge passed on whose latest
     * answer recorded nothing, a sale already on file included, and that
     * neither an earlier answer nor "record it now" has settled. `complete`
     * is false when the log may have dropped one of the last
     * UNDELIVERED_WINDOW (its cap a minute, or its prune).
     *
     * @return array{rows: list<array<string, mixed>>, complete: bool} each row with edge: {delivery_id, accepted_at}
     */
    public function undelivered(int $userId, bool $withUnattributed, int $limit, int $now, ?int $before = null): array
    {
        $conn = new Connection($this->db);
        $columns = 'l.' . implode(', l.', explode(', ', self::COLUMNS));
        $stmt = $conn->prepareRead(
            'SELECT ' . $columns . ', d.delivery_id, d.accepted_at FROM 202_inbound_log AS l'
            . ' JOIN 202_edge_deliveries AS d ON d.inbound_id = l.inbound_id'
            . ' WHERE ' . ($withUnattributed ? '(l.user_id = ? OR l.user_id = 0)' : 'l.user_id = ?')
            . ' AND d.settled = 0 AND l.replay_done = 0 AND d.inbound_id < ? ORDER BY d.inbound_id DESC LIMIT ?'
        );
        $conn->bind($stmt, 'iii', [$userId, $before ?? PHP_INT_MAX, $limit]);

        $stored = $conn->fetchAll($stmt);
        $names = self::postbackNames($conn, $userId, $stored);

        return [
            'rows' => array_map(static fn (array $row): array => self::row($row, $names) + [
                'edge' => ['delivery_id' => (string) $row['delivery_id'], 'accepted_at' => (int) $row['accepted_at']],
            ], $stored),
            'complete' => $this->keptEveryUnbacked($conn, $userId, $now - self::UNDELIVERED_WINDOW, null),
        ];
    }

    /** What became of a request logged as `queued` (PostbackWorker). */
    public function complete(int $userId, int $inboundId, string $outcome, ?int $conversionId, string $reason): void
    {
        $conn = new Connection($this->db);
        $stmt = $conn->prepareWrite(
            'UPDATE ' . TableRegistry::INBOUND_LOG . ' SET outcome = ?, accepted = ?, conversion_id = ?, reason = ?'
            . " WHERE inbound_id = ? AND user_id = ? AND outcome IN ('queued', 'failed')"
        );
        $conn->bind($stmt, 'siisii', [
            $outcome,
            in_array($outcome, self::BACKED_OUTCOMES, true) ? 1 : 0,
            $conversionId,
            mb_substr($reason, 0, 500, 'UTF-8'),
            $inboundId,
            $userId,
        ]);
        $conn->executeUpdate($stmt);
    }

    /**
     * The account's conversions refused for naming no click
     * (UNMATCHED_OUTCOMES) received from $from to $to, both included (null:
     * unbounded), and whether that count is every one of them. The log keeps
     * KEEP_REFUSED unbacked rows and caps the rate at UNBACKED_PER_MINUTE.
     * `complete` is false when recorded omissions or the retained rows
     * show that the window may be incomplete. The count is then a floor.
     *
     * @return array{conversions: int, complete: bool}
     */
    public function unmatched(int $userId, ?int $from, ?int $to): array
    {
        $conn = new Connection($this->db);
        $outcomes = implode(', ', array_fill(0, count(self::UNMATCHED_OUTCOMES), '?'));
        $stmt = $conn->prepareRead(
            'SELECT COUNT(*) AS n FROM ' . TableRegistry::INBOUND_LOG
            . " WHERE user_id = ? AND accepted = 0 AND outcome IN ($outcomes)"
            . ' AND received_at >= ? AND received_at <= ?'
        );
        $conn->bind($stmt, 'i' . str_repeat('s', count(self::UNMATCHED_OUTCOMES)) . 'ii', [
            $userId,
            ...self::UNMATCHED_OUTCOMES,
            $from ?? 0,
            $to ?? PHP_INT_MAX,
        ]);
        $row = $conn->fetchOne($stmt);
        if ($row === null) {
            throw new \RuntimeException('Inbound log: the count of unmatched conversions answered no row');
        }

        return ['conversions' => (int) $row['n'], 'complete' => $this->keptEveryUnbacked($conn, $userId, $from, $to)];
    }

    /** The first second in the window that retention can still cover. */
    public static function retainedSince(Connection $conn, int $userId, int $from): int
    {
        return self::retentionStart(self::retentionBuckets($conn, $userId), $from);
    }

    /**
     * completeForAuthReadiness() for a saved postback, no request of which can
     * predate $createdAt: the log is whole from the later of the two.
     */
    public static function completeForPostbackReadiness(Connection $conn, int $userId, int $from, int $to, int $createdAt): bool
    {
        return self::hasAuthenticationLogCoverage($conn, $userId, max($from, $createdAt), $to, current: false);
    }

    /**
     * Whether retention and the cap allow this inclusive window to support an
     * authentication mode change. Called on the primary inside the switch
     * transaction so an existing transaction snapshot cannot hide newer rows.
     */
    public static function completeForAuthSwitch(
        Connection $conn,
        int $userId,
        int $from,
        int $to,
        ?int $evidenceFrom
    ): bool {
        // Prunes in the second provenance was enabled may have used the old writer.
        if ($evidenceFrom === null || $evidenceFrom >= self::unbackedLookbackStart($from)) {
            return false;
        }

        return self::hasAuthenticationLogCoverage($conn, $userId, $from, $to, current: true);
    }

    /** Check the same evidence for an advisory without locking rows used by writers. */
    public static function completeForAuthReadiness(Connection $conn, int $userId, int $from, int $to): bool
    {
        try {
            $stmt = $conn->prepareWrite('SELECT switch_evidence_from FROM ' . TableRegistry::POSTBACK_AUTH
                . " WHERE user_id = ? AND auth_mode = 'off' AND token_required_from IS NOT NULL");
        } catch (\Throwable $e) {
            if (self::coverageSchemaUnavailable($e)) {
                return false;
            }
            throw $e;
        }
        $conn->bind($stmt, 'i', [$userId]);
        $schedule = $conn->fetchOne($stmt);
        if ($schedule !== null
            && ($schedule['switch_evidence_from'] === null || (int) $schedule['switch_evidence_from'] >= self::unbackedLookbackStart($from))) {
            return false;
        }

        return self::hasAuthenticationLogCoverage($conn, $userId, $from, $to, current: false);
    }

    private static function hasAuthenticationLogCoverage(Connection $conn, int $userId, int $from, int $to, bool $current): bool
    {
        $lookbackStart = self::unbackedLookbackStart($from);
        $checkCap = false;
        foreach (self::retentionBuckets($conn, $userId, $current) as $bucket) {
            $backed = (int) $bucket['accepted'] === 1;
            // The unbacked bucket must also retain rows needed to decide
            // whether the cap could have hidden evidence at the start.
            $fromForBucket = $backed ? $from : $lookbackStart;
            if (self::bucketCoverageStart($bucket) > $fromForBucket) {
                return false;
            }
            if (!$backed && (int) $bucket['kept'] >= self::UNBACKED_PER_MINUTE) {
                $checkCap = true;
            }
        }

        if ($checkCap && self::hasUnbackedBurst(
            $conn,
            $userId,
            $lookbackStart,
            $to,
            self::UNBACKED_WINDOW_SECONDS - 1,
            $current
        )) {
            return false;
        }

        // Match the pruner's lock order: inbound rows, then removal evidence.
        $evidence = self::coverageWatermarks($conn, $userId, $current);
        if ($evidence === null) {
            return false;
        }
        foreach ($evidence as $bucket) {
            $fromForBucket = (int) $bucket['accepted'] === 1 ? $from : $lookbackStart;
            if ((int) $bucket['removed_through'] >= $fromForBucket) {
                return false;
            }
            if ($bucket['capped_through'] !== null && (int) $bucket['capped_through'] >= $from) {
                return false;
            }
        }

        return true;
    }

    /** @return list<array<string, mixed>>|null Null while the installation has no coverage schema. */
    private static function coverageWatermarks(Connection $conn, int $userId, bool $current = false): ?array
    {
        try {
            $stmt = $conn->prepareWrite('SELECT accepted, removed_through, capped_through FROM ' . TableRegistry::INBOUND_LOG_PRUNE
                . ' WHERE user_id = ?' . ($current ? ' LOCK IN SHARE MODE' : ''));
        } catch (\Throwable $e) {
            if (self::coverageSchemaUnavailable($e)) {
                return null;
            }
            throw $e;
        }
        $conn->bind($stmt, 'i', [$userId]);

        return $conn->fetchAll($stmt);
    }

    /** @return list<array<string, mixed>> */
    private static function retentionBuckets(Connection $conn, int $userId, bool $current = false): array
    {
        $stmt = $current
            ? $conn->prepareWrite(self::RETENTION_BUCKETS . ' LOCK IN SHARE MODE')
            : $conn->prepareRead(self::RETENTION_BUCKETS);
        $conn->bind($stmt, 'i', [$userId]);

        return $conn->fetchAll($stmt);
    }

    /** @param list<array<string, mixed>> $buckets */
    private static function retentionStart(array $buckets, int $from): int
    {
        foreach ($buckets as $bucket) {
            $from = max($from, self::bucketCoverageStart($bucket));
        }

        return $from;
    }

    /** @param array<string, mixed> $bucket */
    private static function bucketCoverageStart(array $bucket): int
    {
        $cap = (int) $bucket['accepted'] === 1 ? self::KEEP_PER_ACCOUNT : self::KEEP_REFUSED;

        // A removed row can share the oldest survivor's second.
        return (int) $bucket['kept'] >= $cap ? (int) $bucket['oldest'] + 1 : 0;
    }

    /** Whether neither the prune nor the per-minute cap can have dropped an unbacked row from $from to $to. */
    private function keptEveryUnbacked(Connection $conn, int $userId, ?int $from, ?int $to): bool
    {
        foreach (self::coverageWatermarks($conn, $userId) ?? [] as $evidence) {
            // An omission can precede the latest recorded one, even when
            // the latest lies beyond this report's end.
            $removed = (int) $evidence['removed_through'];
            if ((int) $evidence['accepted'] === 0
                && (($removed > 0 && $removed >= ($from ?? 0))
                    || ($evidence['capped_through'] !== null && (int) $evidence['capped_through'] >= ($from ?? 0)))) {
                return false;
            }
        }
        $bucket = $conn->prepareRead(
            'SELECT COUNT(*) AS n, MIN(received_at) AS oldest FROM ' . TableRegistry::INBOUND_LOG
            . ' WHERE user_id = ? AND accepted = 0'
        );
        $conn->bind($bucket, 'i', [$userId]);
        $kept = $conn->fetchOne($bucket);
        if ($kept === null) {
            throw new \RuntimeException('Inbound log: the unbacked rows could not be counted');
        }
        // The prune keeps the newest KEEP_REFUSED: once the bucket is that
        // full, only a window starting after the oldest kept row is whole.
        if ((int) $kept['n'] >= self::KEEP_REFUSED && ($from === null || (int) $kept['oldest'] >= $from)) {
            return false;
        }

        // Include the full minute before the report starts. Its earliest
        // second can be needed to recognize a burst inserted out of order.
        $lookbackStart = max(0, ($from ?? 0) - self::UNBACKED_WINDOW_SECONDS);

        return (int) $kept['n'] < self::UNBACKED_PER_MINUTE
            || !self::hasUnbackedBurst($conn, $userId, $lookbackStart, $to, self::UNBACKED_WINDOW_SECONDS);
    }

    /** The writer counts only rows strictly newer than one minute ago. */
    private static function unbackedLookbackStart(int $from): int
    {
        return max(0, $from - self::UNBACKED_WINDOW_SECONDS + 1);
    }

    /** Whether an insertion-order run of unbacked receipts reached the cap within the given span. */
    private static function hasUnbackedBurst(
        Connection $conn,
        int $userId,
        int $from,
        ?int $to,
        int $maxSpanSeconds,
        bool $current = false
    ): bool {
        $sql = 'SELECT received_at FROM ' . TableRegistry::INBOUND_LOG
            . ' WHERE user_id = ? AND accepted = 0 AND received_at >= ? AND received_at <= ? ORDER BY inbound_id';
        $times = $current ? $conn->prepareWrite($sql . ' LOCK IN SHARE MODE') : $conn->prepareRead($sql);
        $conn->bind($times, 'iii', [$userId, $from, $to ?? PHP_INT_MAX]);
        $run = [];
        foreach ($conn->fetchAll($times) as $r) {
            $run[] = (int) $r['received_at'];
            if (count($run) > self::UNBACKED_PER_MINUTE) {
                array_shift($run);
            }
            if (count($run) === self::UNBACKED_PER_MINUTE && $run[count($run) - 1] - $run[0] <= $maxSpanSeconds) {
                return true;
            }
        }

        return false;
    }

    /** UNBACKED_PER_MINUTE of the account's unbacked rows (accepted = 0) arrived in the last minute. */
    private function unbackedCapReached(Connection $conn, int $userId, int $now): bool
    {
        $stmt = $conn->prepareWrite(
            'SELECT received_at FROM ' . TableRegistry::INBOUND_LOG
            . ' WHERE user_id = ? AND accepted = 0 ORDER BY inbound_id DESC LIMIT 1 OFFSET ' . (self::UNBACKED_PER_MINUTE - 1)
        );
        $conn->bind($stmt, 'i', [$userId]);
        $row = $conn->fetchOne($stmt);

        return $row !== null && (int) $row['received_at'] > $now - self::UNBACKED_WINDOW_SECONDS;
    }

    /** An attributed omission needs a durable receipt time once coverage is available. */
    private function canOmitCappedReceipt(Connection $conn, int $userId, int $now): bool
    {
        $stmt = null;
        try {
            $stmt = $conn->prepareWrite('INSERT INTO ' . TableRegistry::INBOUND_LOG_PRUNE
                . ' (user_id, accepted, removed_through, capped_through) VALUES (?, 0, 0, ?)'
                . ' ON DUPLICATE KEY UPDATE capped_through = GREATEST(COALESCE(capped_through, 0), ?)');
            $conn->bind($stmt, 'iii', [$userId, $now, $now]);
            $conn->executeUpdate($stmt);

            return true;
        } catch (\Throwable $e) {
            // An older schema still caps receipts. The upgrade starts a new
            // coverage window before its history can authorize a switch.
            if ($stmt === null && self::coverageSchemaUnavailable($e)) {
                return true;
            }
            // Keep the receipt when the omission could not be made durable.
            error_log('Inbound log: could not record a capped receipt: ' . $e->getMessage());

            return false;
        }
    }

    /** MySQL reports these when the coverage table or a column has not been installed. */
    private static function coverageSchemaUnavailable(\Throwable $e): bool
    {
        return Connection::isMysqlError($e, 1146, '') || Connection::isMysqlError($e, 1054, '');
    }

    /**
     * The newest rows first. An admin's list includes the requests no account
     * could be found for (user_id 0), which only an admin sees. With
     * $withUnverifiedShopify the list also has the Shopify webhooks no stored
     * secret verified, for an account that stores one: nothing proves whose
     * they are, so they come without their fields, and a search, which reads
     * the values those rows withhold, never runs over them: a search lists
     * only the account's own rows, or an admin's whole view.
     *
     * @param array{outcome?: string, endpoint?: string|non-empty-list<string>, before?: int, search?: string, click_id?: int, postback_id?: int} $filters
     *        outcome: 'refused' (anything not in ACCEPTED_OUTCOMES), 'accepted', or one outcome name;
     *        search: a subid (click id), conversion id or transaction id, matched whole;
     *        click_id: only the requests the endpoint found that click for;
     *        postback_id: only the requests whose URL named that saved postback
     * @return list<array<string, mixed>>
     */
    public function list(
        int $userId,
        bool $withUnattributed,
        array $filters = [],
        int $limit = self::DEFAULT_LIMIT,
        bool $withUnverifiedShopify = false
    ): array {
        $where = $withUnattributed ? '(user_id = ? OR user_id = 0)' : 'user_id = ?';
        $searching = isset($filters['search']) && $filters['search'] !== '';
        if (!$withUnattributed && $withUnverifiedShopify && !$searching) {
            $where = "(user_id = ? OR (user_id = 0 AND endpoint = 'shopify' AND outcome = 'unverified'))";
        }
        $types = 'i';
        $values = [$userId];
        $outcome = $filters['outcome'] ?? null;
        $accepted = "'" . implode("', '", self::ACCEPTED_OUTCOMES) . "'";
        if ($outcome === 'refused') {
            $where .= ' AND outcome NOT IN (' . $accepted . ')';
        } elseif ($outcome === 'accepted') {
            $where .= ' AND outcome IN (' . $accepted . ')';
        } elseif ($outcome !== null) {
            $where .= ' AND outcome = ?';
            $types .= 's';
            $values[] = $outcome;
        }
        if (isset($filters['endpoint'])) {
            $endpoints = (array) $filters['endpoint'];
            $where .= ' AND endpoint IN (' . implode(', ', array_fill(0, count($endpoints), '?')) . ')';
            $types .= str_repeat('s', count($endpoints));
            array_push($values, ...$endpoints);
        }
        if (isset($filters['search']) && $filters['search'] !== '') {
            [$clause, $searchTypes, $searchValues] = self::searchClause($filters['search']);
            $where .= ' AND ' . $clause;
            $types .= $searchTypes;
            array_push($values, ...$searchValues);
        }
        if (isset($filters['click_id'])) {
            $where .= ' AND click_id = ?';
            $types .= 'i';
            $values[] = $filters['click_id'];
        }
        if (isset($filters['postback_id'])) {
            $where .= ' AND postback_id = ?';
            $types .= 'i';
            $values[] = $filters['postback_id'];
        }
        if (isset($filters['before'])) {
            $where .= ' AND inbound_id < ?';
            $types .= 'i';
            $values[] = $filters['before'];
        }
        $types .= 'i';
        $values[] = max(1, min(self::MAX_LIMIT, $limit));

        $conn = new Connection($this->db);
        $stmt = $conn->prepareRead(
            'SELECT ' . self::COLUMNS . ' FROM ' . TableRegistry::INBOUND_LOG
            . ' WHERE ' . $where . ' ORDER BY inbound_id DESC LIMIT ?'
        );
        $conn->bind($stmt, $types, $values);

        $stored = $conn->fetchAll($stmt);
        $names = self::postbackNames($conn, $userId, $stored);
        $rows = array_map(static fn (array $row): array => self::row($row, $names), $stored);
        if (!$withUnattributed) {
            foreach ($rows as $i => $row) {
                if ($row['user_id'] === null) {
                    $rows[$i]['fields'] = null;
                    $rows[$i]['transaction_id'] = null;
                }
            }
        }

        return $rows;
    }

    /**
     * The account's newest $rows requests, newest first, without what they
     * carried: what a connection's health is counted from.
     *
     * @return list<array{inbound_id: int, received_at: int, endpoint: string, outcome: string}>
     */
    public function newest(int $userId, int $rows): array
    {
        $conn = new Connection($this->db);
        $stmt = $conn->prepareRead('SELECT inbound_id, received_at, endpoint, outcome FROM ' . TableRegistry::INBOUND_LOG
            . ' FORCE INDEX (user_recent) WHERE user_id = ? ORDER BY inbound_id DESC LIMIT ?');
        $conn->bind($stmt, 'ii', [$userId, $rows]);

        return array_map(static fn (array $row): array => [
            'inbound_id' => (int) $row['inbound_id'],
            'received_at' => (int) $row['received_at'],
            'endpoint' => (string) $row['endpoint'],
            'outcome' => (string) $row['outcome'],
        ], $conn->fetchAll($stmt));
    }

    /** Why one of the account's requests was answered as it was, or null when it is no longer kept. */
    public function reasonOf(int $userId, int $inboundId): ?string
    {
        $conn = new Connection($this->db);
        $stmt = $conn->prepareRead('SELECT reason FROM ' . TableRegistry::INBOUND_LOG . ' WHERE inbound_id = ? AND user_id = ?');
        $conn->bind($stmt, 'ii', [$inboundId, $userId]);
        $row = $conn->fetchOne($stmt);

        return $row === null ? null : (string) $row['reason'];
    }

    /**
     * The rows a search finds: the value is the row's click, conversion or
     * transaction id, or the subid or order number the request carried. A
     * request refused before its click was read keeps the subid only in its
     * fields, so those are read too. The log is bounded per account, so the
     * LIKEs read a bounded range.
     *
     * @return array{0: string, 1: string, 2: list<int|string>}
     */
    private static function searchClause(string $search): array
    {
        $search = mb_substr(trim($search), 0, self::MAX_SEARCH, 'UTF-8');
        $clauses = ['transaction_id = ?'];
        $types = 's';
        $values = [$search];
        $json = json_encode($search, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (is_string($json)) {
            // LIKE's wildcards, after JSON's escaping; | escapes, since a backslash is JSON's own.
            $like = str_replace(['|', '%', '_'], ['||', '|%', '|_'], $json);
            foreach (self::SEARCHED_FIELDS as $name) {
                $clauses[] = "fields LIKE ? ESCAPE '|'";
                $types .= 's';
                $values[] = '%"' . $name . '":' . $like . '%';
            }
        }
        if (preg_match('/\A[1-9][0-9]{0,17}\z/D', $search) === 1) {
            $clauses[] = 'click_id = ?';
            $clauses[] = 'conversion_id = ?';
            $types .= 'ii';
            $values[] = (int) $search;
            $values[] = (int) $search;
        }

        return ['(' . implode(' OR ', $clauses) . ')', $types, $values];
    }

    /**
     * One of the account's own rows, or null. A request no account was found
     * for is nobody's to act on, so user 0's rows are never answered.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $userId, int $inboundId): ?array
    {
        if ($userId <= 0 || $inboundId <= 0) {
            return null;
        }
        $conn = new Connection($this->db);
        $stmt = $conn->prepareWrite(
            'SELECT ' . self::COLUMNS . ' FROM ' . TableRegistry::INBOUND_LOG . ' WHERE inbound_id = ? AND user_id = ?'
        );
        $conn->bind($stmt, 'ii', [$inboundId, $userId]);
        $row = $conn->fetchOne($stmt);

        return $row === null ? null : self::row($row, self::postbackNames($conn, $userId, [$row]));
    }

    /**
     * The names of the saved postbacks the rows came in on, deleted ones
     * included, by id: the account's own only.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, array{name: string, deleted: bool}>
     */
    private static function postbackNames(Connection $conn, int $userId, array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (array $row): int => (int) ($row['postback_id'] ?? 0), $rows))));
        if ($ids === []) {
            return [];
        }
        $stmt = $conn->prepareRead('SELECT postback_id, name, deleted_at FROM ' . TableRegistry::SAVED_POSTBACKS
            . ' WHERE user_id = ? AND postback_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')');
        $conn->bind($stmt, str_repeat('i', count($ids) + 1), [$userId, ...$ids]);
        $names = [];
        foreach ($conn->fetchAll($stmt) as $row) {
            $names[(int) $row['postback_id']] = ['name' => (string) $row['name'], 'deleted' => $row['deleted_at'] !== null];
        }

        return $names;
    }

    /**
     * Take the row for one "record it now" (InboundReplay): true for the one
     * caller that may write. A row already recorded this way, or that another
     * caller took less than REPLAY_CLAIM_SECONDS ago, is not taken.
     */
    public function claimReplay(int $userId, int $inboundId, int $now): bool
    {
        $conn = new Connection($this->db);
        $stmt = $conn->prepareWrite(
            'UPDATE ' . TableRegistry::INBOUND_LOG . ' SET replayed_at = ?'
            . ' WHERE inbound_id = ? AND user_id = ? AND replay_done = 0 AND (replayed_at IS NULL OR replayed_at < ?)'
        );
        $conn->bind($stmt, 'iiii', [$now, $inboundId, $userId, $now - self::REPLAY_CLAIM_SECONDS]);

        return $conn->executeUpdate($stmt) === 1;
    }

    /**
     * The row is recorded: with the conversion a "record it now" recorded or
     * found on file, or none (an event that reached no goal, a payment a
     * recorder of its own settled).
     */
    public function finishReplay(int $userId, int $inboundId, ?int $conversionId, int $now): void
    {
        $conn = new Connection($this->db);
        $stmt = $conn->prepareWrite(
            'UPDATE ' . TableRegistry::INBOUND_LOG . ' SET conversion_id = COALESCE(?, conversion_id), replayed_at = ?, replay_done = 1'
            . ' WHERE inbound_id = ? AND user_id = ?'
        );
        $conn->bind($stmt, 'iiii', [$conversionId, $now, $inboundId, $userId]);
        $conn->executeUpdate($stmt);
    }

    /** Give the row back after a "record it now" that recorded nothing, so it can be asked again. */
    public function releaseReplay(int $userId, int $inboundId, int $claimedAt): void
    {
        $conn = new Connection($this->db);
        $stmt = $conn->prepareWrite(
            'UPDATE ' . TableRegistry::INBOUND_LOG . ' SET replayed_at = NULL'
            . ' WHERE inbound_id = ? AND user_id = ? AND replay_done = 0 AND replayed_at = ?'
        );
        $conn->bind($stmt, 'iii', [$inboundId, $userId, $claimedAt]);
        $conn->executeUpdate($stmt);
    }

    /**
     * Deletes each account's backed rows beyond its newest KEEP_PER_ACCOUNT,
     * its other ones beyond KEEP_REFUSED and the unattributed ones beyond
     * KEEP_UNATTRIBUTED, until caught up or $seconds have passed; answers how
     * many rows went. Each round takes one batch from every bucket over its
     * cap, the unattributed rows last, so no account waits on another's backlog.
     */
    public function prune(float $seconds = self::PRUNE_SECONDS): int
    {
        $conn = new Connection($this->db);
        $deadline = microtime(true) + $seconds;
        $deleted = 0;
        // First: what an earlier hour's prune left, however little time this one has.
        try {
            EdgeDelivery::prune($conn);
        } catch (\Throwable $e) {
            error_log('Inbound log: the notes of what the edge passed on could not be pruned: ' . $e->getMessage());
        }
        do {
            $behind = false;
            $over = $conn->prepareWrite(
                'SELECT user_id, accepted FROM ' . TableRegistry::INBOUND_LOG . ' GROUP BY user_id, accepted'
                . ' HAVING COUNT(*) > IF(user_id = 0, ?, IF(accepted = 1, ?, ?)) ORDER BY user_id = 0, user_id, accepted DESC'
            );
            $conn->bind($over, 'iii', [self::KEEP_UNATTRIBUTED, self::KEEP_PER_ACCOUNT, self::KEEP_REFUSED]);
            foreach ($conn->fetchAll($over) as $row) {
                $userId = (int) $row['user_id'];
                $accepted = (int) $row['accepted'];
                $keep = $userId === 0 ? self::KEEP_UNATTRIBUTED : ($accepted === 1 ? self::KEEP_PER_ACCOUNT : self::KEEP_REFUSED);
                $gone = $this->pruneBatch($conn, $userId, $accepted, $keep);
                $deleted += $gone;
                $behind = $behind || $gone === self::PRUNE_BATCH;
                if (microtime(true) >= $deadline) {
                    return $deleted;
                }
            }
        } while ($behind);

        return $deleted;
    }

    /** One delete of the bucket's rows older than its newest $keep. */
    private function pruneBatch(Connection $conn, int $userId, int $accepted, int $keep): int
    {
        $cut = $conn->prepareWrite(
            'SELECT inbound_id FROM ' . TableRegistry::INBOUND_LOG
            . ' WHERE user_id = ? AND accepted = ? ORDER BY inbound_id DESC LIMIT 1 OFFSET ?'
        );
        $conn->bind($cut, 'iii', [$userId, $accepted, $keep - 1]);
        $oldestKept = $conn->fetchOne($cut);
        if ($oldestKept === null) {
            return 0;
        }
        $cutoff = (int) $oldestKept['inbound_id'];
        if ($userId !== 0) {
            return $conn->transaction(fn (): int => $this->pruneTrackedBatch($conn, $userId, $accepted, $cutoff));
        }

        $delete = $conn->prepareWrite(
            'DELETE FROM ' . TableRegistry::INBOUND_LOG
            . ' WHERE user_id = ? AND accepted = ? AND inbound_id < ? LIMIT ' . self::PRUNE_BATCH
        );
        $conn->bind($delete, 'iii', [$userId, $accepted, $cutoff]);

        return $conn->executeUpdate($delete);
    }

    /** Delete and record exactly the same rows, even if insertion and receive times differ. */
    private function pruneTrackedBatch(Connection $conn, int $userId, int $accepted, int $cutoff): int
    {
        $stmt = $conn->prepareWrite('SELECT inbound_id, received_at FROM ' . TableRegistry::INBOUND_LOG
            . ' WHERE user_id = ? AND accepted = ? AND inbound_id < ? ORDER BY inbound_id'
            . ' LIMIT ' . self::PRUNE_BATCH . ' FOR UPDATE');
        $conn->bind($stmt, 'iii', [$userId, $accepted, $cutoff]);
        $rows = $conn->fetchAll($stmt);
        if ($rows === []) {
            return 0;
        }

        $ids = array_map('intval', array_column($rows, 'inbound_id'));
        $count = count($ids);
        $delete = $conn->prepareWrite('DELETE FROM ' . TableRegistry::INBOUND_LOG
            . ' WHERE user_id = ? AND accepted = ? AND inbound_id IN (' . implode(',', array_fill(0, $count, '?')) . ')');
        $conn->bind($delete, str_repeat('i', $count + 2), [$userId, $accepted, ...$ids]);
        if ($conn->executeUpdate($delete) !== $count) {
            throw new \RuntimeException('Inbound log prune did not delete the selected rows');
        }

        $removedThrough = (int) max(array_column($rows, 'received_at'));
        $evidence = $conn->prepareWrite('INSERT INTO ' . TableRegistry::INBOUND_LOG_PRUNE
            . ' (user_id, accepted, removed_through) VALUES (?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE removed_through = GREATEST(removed_through, ?)');
        $conn->bind($evidence, 'iiii', [$userId, $accepted, $removedThrough, $removedThrough]);
        $conn->executeUpdate($evidence);

        return $count;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, array{name: string, deleted: bool}> $postbacks the account's saved postbacks the rows name
     * @return array<string, mixed>
     */
    private static function row(array $row, array $postbacks): array
    {
        $fields = null;
        if (is_string($row['fields'] ?? null) && $row['fields'] !== '') {
            $decoded = json_decode($row['fields'], true);
            $fields = is_array($decoded) ? $decoded : null;
        }
        $userId = (int) $row['user_id'];
        $conversionId = $row['conversion_id'] === null ? null : (int) $row['conversion_id'];
        $replayedAt = ($row['replayed_at'] ?? null) === null ? null : (int) $row['replayed_at'];
        $auth = (string) ($row['auth'] ?? '');
        $done = (int) ($row['replay_done'] ?? 0) === 1;
        $shaped = self::shape($row, $fields, $userId, $conversionId, $replayedAt, $auth, $done, $postbacks);

        return $shaped + [
            'fix' => InboundFix::of($shaped),
            'can_record' => InboundReplay::refusalOf($shaped) === null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<array-key, mixed>|null $fields
     * @param array<int, array{name: string, deleted: bool}> $postbacks
     * @return array<string, mixed>
     */
    private static function shape(
        array $row,
        ?array $fields,
        int $userId,
        ?int $conversionId,
        ?int $replayedAt,
        string $auth,
        bool $done,
        array $postbacks,
    ): array {
        $status = (int) $row['http_status'];
        $postbackId = ($row['postback_id'] ?? null) === null ? null : (int) $row['postback_id'];

        return [
            'inbound_id' => (int) $row['inbound_id'],
            'received_at' => (int) $row['received_at'],
            'endpoint' => (string) $row['endpoint'],
            'method' => (string) $row['method'],
            'http_status' => $status,
            'accepted' => in_array((string) $row['outcome'], self::ACCEPTED_OUTCOMES, true),
            'outcome' => (string) $row['outcome'],
            'reason' => (string) $row['reason'],
            'user_id' => $userId === 0 ? null : $userId,
            'click_id' => $row['click_id'] === null ? null : (int) $row['click_id'],
            'conversion_id' => $conversionId,
            'transaction_id' => $row['transaction_id'] === null ? null : (string) $row['transaction_id'],
            'fields' => $fields,
            // What a postback or pixel presented; null where that was not read.
            'auth' => $auth === '' ? null : $auth,
            // When "record it now" recorded the row's conversion; null for a row never recorded that way.
            'recorded_later_at' => $done ? $replayedAt : null,
            'record_started_at' => $done ? null : $replayedAt,
            // How the endpoint found the click (a MatchMethod value), where it said before answering.
            'match_method' => ($row['match_method'] ?? null) === null ? null : (string) $row['match_method'],
            // The saved postback the URL named; null when it named none, an id of null when that is none of the account's.
            'postback' => $postbackId === null ? null : [
                'postback_id' => isset($postbacks[$postbackId]) ? $postbackId : null,
                'name' => $postbacks[$postbackId]['name'] ?? null,
                'deleted' => $postbacks[$postbackId]['deleted'] ?? false,
            ],
        ];
    }
}
