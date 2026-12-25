<?php

declare(strict_types=1);

namespace Prosper202\Edge;

use Prosper202\Click\MysqlClickRepository;
use Prosper202\Click\RepeatVisitOutcomes;
use Prosper202\Database\Connection;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\DataEngine\ClickRollupSql;
use Prosper202\Fraud\IpqsScoring;
use Prosper202\Identity\RequestSignals;
use Prosper202\Referral\EventLedger;
use Prosper202\Report\RollupDirty;
use Prosper202\Repository\Mysql\MysqlLookupBatch;

/**
 * Stores batches of clicks the edge redirected, each under the edge's id.
 *
 * Every click sent is answered: stored, already_stored (the same id and
 * contents came before), refused (never stored however often it is sent: a
 * reason and a message) or retry (nothing of it was stored, or nobody can
 * tell; send it again). A batch may always be sent again whole: a receipt is
 * written in each click's own transaction (EdgeLedger).
 *
 * Clicks are written a chunk to a transaction. A click the database refuses
 * is found by halving the chunk under savepoints, undone and answered alone.
 * A lock error ends the whole transaction, so it goes to its owner, which
 * runs a deadlocked chunk again. New clicks come before re-clicks, so a
 * re-click finds a click sent in the same batch.
 *
 * A click reaches the install after the moment it was made, so each thing
 * that took a stretch of time to be complete is told: the attribution
 * rollup's built hours, fraud scoring's cursor, the journeys of conversions
 * its visitor made since, the real click of repeat visits since, and the
 * event ledger.
 *
 * One batch is stored at a time in a database (a named lock), so the receipts
 * read before a chunk are still what is held when it is written.
 */
final class EdgeIngest
{
    public const STORED = 'stored';
    public const ALREADY = 'already_stored';
    public const REFUSED = 'refused';
    public const RETRY = 'retry';

    /** Clicks in one request. */
    public const MOST_CLICKS = 2000;

    /** Clicks in one transaction (measured: documentation/api/34-edge.md). */
    public const CHUNK = 500;

    /** No chunk is started after this many seconds of a request. */
    public const RUN_SECONDS = 15;

    /** A re-click is asked for again this long after it was made while its click is not there. */
    public const RECLICK_WAITS = 86400;

    private const UNFINISHED = 'The click is stored and its report rows are not finished; send it again';
    private const ATTEMPTS = 4;
    /** How often a chunk is read again for visits a refused one may have made repeats; the rest is asked for again. */
    private const ROUNDS = 10;
    private const LOCK_WAIT = 5;

    /**
     * MySQL's words for a value or a row it will not take, and nothing else:
     * a click is given up only for what is wrong with the click. A full disk
     * or a missing table is the install's, and the click is sent again.
     */
    private const THE_CLICKS_OWN = [
        1048 => 'cannot be null', 1062 => 'Duplicate entry', 1264 => 'Out of range value', 1265 => 'Data truncated',
        1292 => 'Incorrect', 1366 => 'Incorrect', 1406 => 'Data too long', 3988 => 'Conversion from collation',
    ];

    private readonly EdgeLedger $ledger;
    private readonly MysqlClickRepository $clicks;
    private readonly EdgeVisitReader $reader;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /** @param (\Closure(): float)|null $clock seconds, for the request's budget */
    public function __construct(
        private readonly \mysqli $db,
        private readonly Connection $conn,
        ?\Closure $clock = null,
        private readonly int $chunk = self::CHUNK
    ) {
        $this->ledger = new EdgeLedger($conn);
        $this->clicks = new MysqlClickRepository($conn);
        $this->reader = new EdgeVisitReader($db, $conn);
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /** Whether MySQL refused something about the click itself. */
    public static function isTheClicksOwn(\Throwable $e): bool
    {
        if ($e instanceof \InvalidArgumentException) {
            return true;
        }
        foreach (self::THE_CLICKS_OWN as $errno => $words) {
            if (Connection::isMysqlError($e, $errno, $words)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<mixed> $sent
     * @return list<array{id: ?int, status: string, reason?: string, message?: string}> in the order sent
     */
    public function store(array $sent, int $now): array
    {
        $started = ($this->clock)();
        $answers = [];
        $clicks = [];
        $reclicks = [];
        $refused = [];
        foreach ($sent as $n => $one) {
            try {
                $click = EdgeClick::read($one, $now);
            } catch (EdgeClickRefused $e) {
                $id = is_array($one) && is_int($one['id'] ?? null) && $one['id'] > 0 ? $one['id'] : null;
                $at = is_array($one) && is_int($one['at'] ?? null) && $one['at'] > 0 ? $one['at'] : null;
                $answers[$n] = $this->refused($id, $at, $e, $now);
                if ($id !== null && ($one['reclick'] ?? false) !== true) {
                    $refused[$id] = true;
                }
                continue;
            }
            $click->reclick ? $reclicks[$n] = $click : $clicks[$n] = $click;
        }

        // A connection takes the server's character set, and one set to three-byte UTF-8 carries no emoji: the
        // chunk of a click with one could never be stored.
        if (!$this->db->set_charset('utf8mb4')) {
            throw new \RuntimeException('The database refused a utf8mb4 connection: ' . $this->db->error);
        }
        if (!$this->lock()) {
            foreach ($clicks + $reclicks as $n => $click) {
                $answers[$n] = self::retry($click->id, 'Another batch is being stored');
            }
            ksort($answers);

            return array_values($answers);
        }
        try {
            foreach ($this->chunks($clicks) as $chunk) {
                $answers += ($this->clock)() - $started < self::RUN_SECONDS
                    ? $this->storeChunk($chunk, $now)
                    : self::later($chunk);
            }
            $retried = [];
            foreach ($clicks as $n => $click) {
                match ($answers[$n]['status']) {
                    self::REFUSED => $refused[$click->id] = true,
                    self::RETRY => $retried[$click->id] = true,
                    default => null,
                };
            }
            uasort($reclicks, static fn (EdgeClick $a, EdgeClick $b): int => $a->at <=> $b->at);
            foreach ($reclicks as $n => $click) {
                $answers += ($this->clock)() - $started < self::RUN_SECONDS
                    ? [$n => $this->storeReClick(
                        $click,
                        $now,
                        !isset($retried[$click->id])
                            && (isset($refused[$click->id]) || $click->at < $now - self::RECLICK_WAITS)
                    )]
                    : self::later([$n => $click]);
            }
        } finally {
            $this->unlock();
        }
        ksort($answers);

        return array_values($answers);
    }

    /**
     * In the order sent. An id sent twice is split across two chunks, so the
     * second is compared with what the first left.
     *
     * @param array<int, EdgeClick> $clicks
     * @return iterable<array<int, EdgeClick>>
     */
    private function chunks(array $clicks): iterable
    {
        $chunk = [];
        $ids = [];
        foreach ($clicks as $n => $click) {
            if (count($chunk) === $this->chunk || isset($ids[$click->id])) {
                yield $chunk;
                $chunk = [];
                $ids = [];
            }
            $chunk[$n] = $click;
            $ids[$click->id] = true;
        }
        if ($chunk !== []) {
            yield $chunk;
        }
    }

    /**
     * @param array<int, EdgeClick> $chunk
     * @return array<int, array{id: ?int, status: string, reason?: string, message?: string}>
     */
    private function storeChunk(array $chunk, int $now): array
    {
        $answers = [];
        $unfinished = [];
        try {
            $held = $this->ledger->held(array_values(array_map(static fn (EdgeClick $c): int => $c->id, $chunk)));
            $deletedBefore = $this->deletedBefore();
            foreach ($chunk as $n => $click) {
                $before = $held[$click->id]['click'] ?? null;
                if ($before === null) {
                    if ($click->at < $deletedBefore) {
                        $answers[$n] = $this->refused($click->id, $click->at, self::deleted($deletedBefore), $now);
                        unset($chunk[$n]);
                    }
                    continue;
                }
                $same = $before === $click->fingerprint();
                if ($same && !$held[$click->id]['finished']) {
                    $answers[$n] = self::retry($click->id, self::UNFINISHED);
                    $unfinished[$n] = $click;
                } else {
                    $answers[$n] = $same
                        ? ['id' => $click->id, 'status' => self::ALREADY]
                        : $this->refused($click->id, $click->at, self::conflict($click->id), $now);
                }
                unset($chunk[$n]);
            }
            if ($this->finishHeld(array_values($unfinished))) {
                foreach ($unfinished as $n => $click) {
                    $answers[$n] = ['id' => $click->id, 'status' => self::ALREADY];
                }
            }
            $positions = [];
            foreach ($chunk as $n => $click) {
                $positions[$click->id] = $n;
            }
            $stored = [];
            $clicks = array_values($chunk);
            for ($round = 0; $clicks !== [] && $round < self::ROUNDS; $round++) {
                $read = $this->reader->read($clicks);
                foreach ($read['refused'] as $n => $why) {
                    $answers[$positions[$clicks[$n]->id]] = $this->refused($clicks[$n]->id, $clicks[$n]->at, $why, $now);
                }
                if ($read['visits'] === []) {
                    $clicks = [];
                    break;
                }
                $written = $this->writeAgain($read['visits'], $now);
                foreach ($written['refused'] as $visit) {
                    $click = $visit->click;
                    $answers[$positions[$click->id]] = $this->refused($click->id, $click->at, new EdgeClickRefused(
                        EdgeClickRefused::DATABASE,
                        'The database refuses a value of the click; the install\'s PHP error log says which'
                    ), $now);
                }
                array_push($stored, ...$written['stored']);
                $clicks = array_map(static fn (EdgeVisit $v): EdgeClick => $v->click, $written['unsure']);
            }
            foreach ($clicks as $click) {
                $answers[$positions[$click->id]] = self::retry($click->id, 'The install could not store it now');
            }
        } catch (\Throwable $e) {
            error_log(p202UncaughtLogLine('Prosper202 edge clicks: a chunk of ' . count($chunk)
                . ' was not stored and is asked for again', $e));

            return $answers + array_map(
                static fn (EdgeClick $c): array => self::retry($c->id, 'The install could not store it now'),
                $chunk
            );
        }
        $finished = $this->finish($stored);
        foreach ($stored as $visit) {
            $answers[$positions[$visit->click->id]] = $finished
                ? ['id' => $visit->click->id, 'status' => self::STORED]
                : self::retry($visit->click->id, self::UNFINISHED);
        }

        return $answers;
    }

    /**
     * What the click path writes after a click's own rows. The clicks are
     * stored whatever happens here: after a failure they are asked for again,
     * and finished then.
     *
     * @param list<EdgeVisit> $visits
     * @param list<EdgeClick> $unread stored clicks that can't be read again
     * @return bool whether they are finished
     */
    private function finish(array $visits, array $unread = []): bool
    {
        $clicks = [...array_map(static fn (EdgeVisit $v): EdgeClick => $v->click, $visits), ...$unread];
        if ($clicks === []) {
            return true;
        }
        try {
            if ($visits !== []) {
                $this->clicks->finishClicks(array_map(static fn (EdgeVisit $v) => $v->record, $visits));
            }
            $this->rollUp($clicks);
            RepeatVisitOutcomes::storedLate(
                $this->conn,
                array_map(static fn (EdgeClick $c): int => $c->id, $clicks),
                min(array_map(static fn (EdgeClick $c): int => $c->at, $clicks))
            );
            $this->rebuildJourneys($clicks);
            EventLedger::lookAgainFrom($this->conn, min(array_map(static fn (EdgeClick $c): int => $c->at, $clicks)), time());
            $this->ledger->finish($clicks);

            return true;
        } catch (\Throwable $e) {
            error_log(p202UncaughtLogLine('Prosper202 edge clicks: ' . count($clicks)
                . ' clicks are stored but not finished', $e));

            return false;
        }
    }

    /**
     * Clicks an earlier request stored and did not finish. One whose link was
     * deleted since is refused by the reader, and its stored rows are what is
     * rolled up all the same.
     *
     * @param list<EdgeClick> $clicks
     */
    private function finishHeld(array $clicks): bool
    {
        $read = $clicks === [] ? ['visits' => [], 'refused' => []] : $this->reader->read($clicks);
        foreach ($read['refused'] as $n => $why) {
            error_log('Prosper202 edge clicks: click ' . $clicks[$n]->id . ' is stored and can no longer be read ('
                . $why->getMessage() . '), so its publisher, request headers and visitor may not be recorded');
        }

        return $this->finish($read['visits'], array_values(array_intersect_key($clicks, $read['refused'])));
    }

    /**
     * @param non-empty-list<EdgeVisit> $visits
     * @return array{stored: list<EdgeVisit>, refused: list<EdgeVisit>, unsure: list<EdgeVisit>}
     */
    private function writeAgain(array $visits, int $now): array
    {
        for ($attempt = 1;; $attempt++) {
            try {
                return $this->conn->transaction(function () use ($visits, $now): array {
                    $written = $this->write($visits, $now);
                    if ($written['stored'] !== []) {
                        $this->ledger->count(
                            array_map(static fn (EdgeVisit $v): int => $v->click->id, $written['stored']),
                            $now
                        );
                    }

                    return $written;
                });
            } catch (\Throwable $e) {
                if ($attempt >= self::ATTEMPTS || !Connection::isMysqlError($e, 1213, 'Deadlock found')) {
                    throw $e;
                }
                usleep(random_int(5_000, 30_000) * $attempt);
            }
        }
    }

    /**
     * @param list<EdgeVisit> $visits in the order they were made
     * @param list<EdgeVisit> $before those refused before them
     * @return array{stored: list<EdgeVisit>, refused: list<EdgeVisit>, unsure: list<EdgeVisit>} unsure are not
     *         written: a visit refused may be what made them a repeat, so they are to be read again
     */
    private function write(array $visits, int $now, array $before = []): array
    {
        $unsure = [];
        foreach ($visits as $n => $visit) {
            if (!$visit->firstFromAddress && self::firstOfItsAddress($visit, $before)) {
                $unsure[] = $visit;
                unset($visits[$n]);
            }
        }
        $visits = array_values($visits);
        if ($visits === []) {
            return ['stored' => [], 'refused' => [], 'unsure' => $unsure];
        }
        try {
            $this->conn->withSavepoint(fn () => $this->writeRows($visits, $now));

            return ['stored' => $visits, 'refused' => [], 'unsure' => $unsure];
        } catch (\Throwable $e) {
            if (Connection::isRetryableLockError($e) || $this->conn->isRollbackOnly() || !self::isTheClicksOwn($e)) {
                throw $e;
            }
            if (count($visits) === 1) {
                error_log('Prosper202 edge clicks: click ' . $visits[0]->click->id . ' is refused: ' . $e->getMessage());

                return ['stored' => [], 'refused' => $visits, 'unsure' => $unsure];
            }
        }
        [$first, $second] = array_chunk($visits, (int) ceil(count($visits) / 2));
        $a = $this->write($first, $now, $before);
        $b = $this->write($second, $now, [...$before, ...$a['refused']]);

        return [
            'stored' => [...$a['stored'], ...$b['stored']],
            'refused' => [...$a['refused'], ...$b['refused']],
            'unsure' => [...$unsure, ...$a['unsure'], ...$b['unsure']],
        ];
    }

    /** @param list<EdgeVisit> $refused */
    private static function firstOfItsAddress(EdgeVisit $visit, array $refused): bool
    {
        foreach ($refused as $one) {
            if ($one->firstFromAddress && $one->record->userId === $visit->record->userId
                && $one->record->ipId === $visit->record->ipId) {
                return true;
            }
        }

        return false;
    }

    /** @param non-empty-list<EdgeVisit> $visits */
    private function writeRows(array $visits, int $now): void
    {
        $this->clicks->recordClicksInTransaction(array_map(static fn (EdgeVisit $v) => $v->record, $visits));
        $this->ledger->receive(array_map(static fn (EdgeVisit $v): EdgeClick => $v->click, $visits), $now);
        $this->rememberAddresses($visits);
        $this->arrivedLate($visits, $now);
        $cpa = [];
        foreach ($visits as $visit) {
            if ($visit->cpaTracker !== 0) {
                array_push($cpa, $visit->click->id, $visit->cpaTracker);
            }
        }
        if ($cpa !== []) {
            $this->execute(
                'INSERT INTO 202_cpa_trackers (click_id, tracker_id_public) VALUES '
                    . implode(', ', array_fill(0, intdiv(count($cpa), 2), '(?, ?)')),
                $cpa
            );
        }
    }

    /** @param non-empty-list<EdgeVisit> $visits */
    private function arrivedLate(array $visits, int $now): void
    {
        $hours = [];
        $earliest = [];
        foreach ($visits as $visit) {
            $userId = $visit->record->userId;
            $earliest[$userId] = min($earliest[$userId] ?? PHP_INT_MAX, $visit->click->at);
            if (RollupDirty::hotPathRewriteNeedsMark($visit->click->at, $now)) {
                $hours[$userId][] = intdiv($visit->click->at, 3600);
            }
        }
        if ($hours !== []) {
            RollupDirty::hourRuns($this->conn, RollupDirty::ofSummedAccounts($this->conn, $hours));
        }
        foreach ($earliest as $userId => $time) {
            IpqsScoring::takeBack($this->conn, $userId, $time);
        }
    }

    /**
     * Conversions made after one of these clicks by its visitor, through
     * another click, take their journeys again: the click is one of its steps.
     *
     * @param non-empty-list<EdgeClick> $clicks
     */
    private function rebuildJourneys(array $clicks): void
    {
        $ids = array_map(static fn (EdgeClick $c): int => $c->id, $clicks);
        $stmt = $this->conn->prepareWrite(
            'SELECT DISTINCT l.conv_id FROM 202_clicks_visitor AS late'
                . ' JOIN 202_clicks_visitor AS v ON v.user_id = late.user_id AND v.visitor_key = late.visitor_key'
                . ' JOIN 202_conversion_logs AS l ON l.click_id = v.click_id AND l.user_id = late.user_id'
                . ' AND l.deleted = 0 AND l.conv_time >= late.click_time'
                . ' WHERE late.click_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') AND v.click_id <> late.click_id'
        );
        $this->conn->bind($stmt, str_repeat('i', count($ids)), $ids);
        $conversions = array_map(static fn (array $row): int => (int) $row['conv_id'], $this->conn->fetchAll($stmt));
        if ($conversions !== []) {
            (new MysqlConversionLedger($this->conn))->enqueue($conversions, 'late_click');
        }
    }

    /**
     * What the repeat check remembers, with the click it was decided for, so
     * one sent again is not its own earlier visit.
     *
     * @param list<EdgeVisit> $visits
     */
    private function rememberAddresses(array $visits): void
    {
        $values = [];
        foreach ($visits as $visit) {
            if ($visit->firstFromAddress) {
                array_push($values, $visit->record->userId, $visit->record->ipId, $visit->click->at);
            }
        }
        if ($values !== []) {
            $this->execute(
                'INSERT INTO 202_last_ips (user_id, ip_id, time) VALUES '
                    . implode(', ', array_fill(0, intdiv(count($values), 3), '(?, ?, ?)')),
                $values
            );
        }
    }

    /**
     * @param non-empty-list<EdgeClick> $clicks
     * @throws \Throwable when the report rows are neither made nor left to the cron job
     */
    private function rollUp(array $clicks): void
    {
        $ids = [];
        $times = [];
        $hours = [];
        foreach ($clicks as $click) {
            $ids[] = $click->id;
            $times[] = $click->at;
            $hours[$click->tracker . ':' . intdiv($click->at, 3600)] = $click->id;
        }
        $sql = ClickRollupSql::forNewClicks('202_dataengine', $ids, min($times), max($times));
        for ($attempt = 1;; $attempt++) {
            try {
                $this->conn->executeUpdate($this->conn->prepareWrite($sql));

                return;
            } catch (\Throwable $e) {
                if ($attempt < self::ATTEMPTS && Connection::isRetryableLockError($e)) {
                    continue;
                }
                error_log('Prosper202 edge clicks: the report rows of ' . count($ids) . ' clicks were not made: '
                    . $e->getMessage());
                foreach ($hours as $clickId) {
                    ClickRollupSql::queueHour($this->conn, $clickId);
                }
                error_log('Prosper202 edge clicks: their hours are queued for the cron job to roll up');

                return;
            }
        }
    }

    /**
     * Clicks from before this time were deleted here; 0 when none were. Read
     * after held() has said a click is not held: a deletion notes its time
     * before it deletes, so one that took the click is seen here.
     */
    private function deletedBefore(): int
    {
        return $this->ledger->totals()['clicks_deleted_before'] ?? 0;
    }

    private static function deleted(int $before): EdgeClickRefused
    {
        return new EdgeClickRefused(
            EdgeClickRefused::DELETED,
            'The install has deleted its clicks from before ' . gmdate('Y-m-d H:i', $before) . ' UTC'
        );
    }

    /**
     * @param bool $ends whether waiting for the click ends here, when the install does not hold it
     * @return array{id: ?int, status: string, reason?: string, message?: string}
     */
    private function storeReClick(EdgeClick $click, int $now, bool $ends): array
    {
        try {
            $held = $this->ledger->held([$click->id])[$click->id] ?? ['click' => null, 'finished' => false, 'reclicks' => []];
            $finished = $held['reclicks'][$click->fingerprint()] ?? null;
            if ($finished !== null) {
                return $finished || $this->finishReClick($click)
                    ? ['id' => $click->id, 'status' => self::ALREADY]
                    : self::retry($click->id, self::UNFINISHED);
            }
            // As rtr.php has it: the first click may be another visitor's of the address, and would be refused for good.
            if (RequestSignals::refused($click->server(), $click->sentParams())) {
                return $this->refused($click->id, $click->at, new EdgeClickRefused(
                    EdgeClickRefused::INVALID,
                    'A visit that refuses (p202_consent or Sec-GPC) is never a re-click; send it as a new click, under an id of its own'
                ), $now);
            }
            if ($held['click'] === null) {
                $deletedBefore = $this->deletedBefore();
                if ($click->at < $deletedBefore) {
                    return $this->refused($click->id, $click->at, self::deleted($deletedBefore), $now);
                }
                if ($ends) {
                    return $this->refused($click->id, $click->at, new EdgeClickRefused(
                        EdgeClickRefused::CLICK,
                        'A re-click of a click the install does not hold and is not being sent'
                    ), $now);
                }

                return self::retry($click->id, 'A re-click of a click the install does not hold; send the click first, or send both again');
            }
            $read = $this->reader->read([$click]);
            if ($read['visits'] === []) {
                return $this->refused($click->id, $click->at, reset($read['refused']), $now);
            }
            $visit = $read['visits'][0];
            if (!$this->clicks->isAccountsClick($visit->record->userId, $click->id)) {
                return $this->refused($click->id, $click->at, new EdgeClickRefused(
                    EdgeClickRefused::NOT_ACCOUNTS,
                    'The click re-clicked is not one of the tracking link\'s account, or was deleted here'
                ), $now);
            }
            $lookups = new MysqlLookupBatch($this->conn);
            $destination = $lookups->siteUrl($click->destination);
            for ($attempt = 1;; $attempt++) {
                try {
                    // The receipt is written where the redirect URL is asked for: in the re-click's own transaction.
                    $this->clicks->recordReClick($visit->record, function () use ($visit, $destination, $now): int {
                        $this->ledger->receive([$visit->click], $now);
                        $this->rememberAddresses([$visit]);
                        IpqsScoring::takeBack($this->conn, $visit->record->userId, $visit->click->at);

                        return $destination;
                    }, true);
                    break;
                } catch (\Throwable $e) {
                    if ($attempt >= self::ATTEMPTS || !Connection::isMysqlError($e, 1213, 'Deadlock found')) {
                        throw $e;
                    }
                    usleep(random_int(5_000, 30_000) * $attempt);
                }
            }
        } catch (\Throwable $e) {
            if (self::isTheClicksOwn($e)) {
                error_log('Prosper202 edge clicks: a re-click of ' . $click->id . ' is refused: ' . $e->getMessage());

                return $this->refused($click->id, $click->at, new EdgeClickRefused(
                    EdgeClickRefused::DATABASE,
                    'The database refuses a value of the re-click; the install\'s PHP error log says which'
                ), $now);
            }
            error_log(p202UncaughtLogLine('Prosper202 edge clicks: a re-click of ' . $click->id
                . ' was not stored and is asked for again', $e));

            return self::retry($click->id, 'The install could not store it now');
        }

        return $this->finishReClick($click)
            ? ['id' => $click->id, 'status' => self::STORED]
            : self::retry($click->id, self::UNFINISHED);
    }

    /** @return bool whether it is finished */
    private function finishReClick(EdgeClick $click): bool
    {
        try {
            try {
                ClickRollupSql::rollUpClick($this->conn, $click->id);
            } catch (\Throwable $e) {
                error_log('Prosper202 edge clicks: ' . $e->getMessage());
                ClickRollupSql::queueHour($this->conn, $click->id);
                error_log('Prosper202 edge clicks: the hour of click ' . $click->id . ' is queued for the cron job to roll up');
            }
            RepeatVisitOutcomes::rolledUp($this->conn, $click->id);
            // The visit may be what names the click's visitor.
            $this->rebuildJourneys([$click]);
            $this->ledger->finish([$click]);

            return true;
        } catch (\Throwable $e) {
            error_log(p202UncaughtLogLine('Prosper202 edge clicks: a re-click of ' . $click->id
                . ' is stored but not finished', $e));

            return false;
        }
    }

    /** @return array{id: ?int, status: string, reason: string, message: string} */
    private function refused(?int $id, ?int $at, EdgeClickRefused $why, int $now): array
    {
        if ($why->reason === EdgeClickRefused::CONFLICT) {
            error_log('Prosper202 edge clicks: ' . $why->getMessage());
        }
        try {
            $this->ledger->refuse($id ?? 0, $at, $why, $now);
        } catch (\Throwable $e) {
            error_log('Prosper202 edge clicks: the refusal of click ' . ($id ?? 'with no id') . ' (' . $why->reason . ': '
                . $why->getMessage() . ') was not recorded: ' . $e->getMessage());
        }

        return ['id' => $id, 'status' => self::REFUSED, 'reason' => $why->reason, 'message' => $why->getMessage()];
    }

    private static function conflict(int $id): EdgeClickRefused
    {
        return new EdgeClickRefused(
            EdgeClickRefused::CONFLICT,
            "Click $id is stored with other contents; what is stored is kept"
        );
    }

    /** @return array{id: int, status: string, message: string} */
    private static function retry(int $id, string $message): array
    {
        return ['id' => $id, 'status' => self::RETRY, 'message' => $message];
    }

    /**
     * @param array<int, EdgeClick> $clicks
     * @return array<int, array{id: int, status: string, message: string}>
     */
    private static function later(array $clicks): array
    {
        return array_map(
            static fn (EdgeClick $c): array => self::retry($c->id, 'The request ran out of time before it was reached'),
            $clicks
        );
    }

    private function lock(): bool
    {
        $stmt = $this->conn->prepareWrite('SELECT GET_LOCK(CONCAT(?, SHA1(DATABASE())), ?) AS got');
        $this->conn->bind($stmt, 'si', ['p202_edge_clicks_', self::LOCK_WAIT]);
        $row = $this->conn->fetchOne($stmt);
        if ((string) ($row['got'] ?? '') === '') {
            throw new \RuntimeException('The lock on storing edge clicks could not be asked for');
        }

        return (string) $row['got'] === '1';
    }

    private function unlock(): void
    {
        try {
            $stmt = $this->conn->prepareWrite('SELECT RELEASE_LOCK(CONCAT(?, SHA1(DATABASE()))) AS released');
            $this->conn->bind($stmt, 's', ['p202_edge_clicks_']);
            $this->conn->fetchOne($stmt);
        } catch (\Throwable $e) {
            // The server drops it with the connection, at the end of the request.
            error_log('Prosper202 edge clicks: the batch lock was not released: ' . $e->getMessage());
        }
    }

    /** @param non-empty-list<int> $values */
    private function execute(string $sql, array $values): void
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, str_repeat('i', count($values)), $values);
        $this->conn->executeUpdate($stmt);
    }
}
