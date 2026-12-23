<?php

declare(strict_types=1);

namespace Prosper202\Delivery;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * Whose delivery a run sends next, so that a receiver that hangs, or fails at
 * volume, costs the others little, and other accounts less. A receiver stands
 * by its last try:
 *
 * - GOOD, it went through in under SLOW_SECONDS, or was never tried: first.
 *   The account that has used least of the run is next, and of its receivers
 *   the one that has, each its own oldest due row. An account one of whose
 *   receivers began to hang in the last HUNG_LATELY seconds waits behind those
 *   with none: its next receiver may hang too, and a hang can take a whole run.
 * - POOR, it failed fast or went through slowly: after those.
 * - HANGING, it failed slowly: last.
 *
 * Of the last two kinds the account tried longest ago is next, and its
 * receiver tried longest ago; one row of each is tried every run, however busy
 * it is, so a receiver that is back is noticed.
 *
 * A run is longer by the try that found a receiver hanging, up to
 * EXTRA_SECONDS. One made with $hard is not: it ends at its time, each send is
 * given seconds() of it, and a share is kept back for the POOR and HANGING try.
 *
 * The standing is kept (202_delivery_receivers), since a run is one try long
 * when that try hangs.
 */
final class ReceiverTurns
{
    /** A try this long is slow, whatever its answer. */
    public const SLOW_SECONDS = 2;
    public const EXTRA_SECONDS = 20;
    /** How long an account waits behind the others after one of its receivers began to hang: a few runs. */
    public const HUNG_LATELY = 300;
    /** The part of a hard run kept back for the POOR try, and for the HANGING one. */
    private const SHARES = 5;
    /** Rows read of a receiver at a time. */
    private const PAGE = 20;
    private const GOOD = 0;
    private const POOR = 1;
    private const HANGING = 2;
    private const IN_ORDER = ' FORCE INDEX (receiver_due)';

    private readonly Outbox $writer;
    private readonly float $hardStop;

    /** @var array<int, array{user_id: int, standing: int, tried_at: int, failing_since: int, failures: int, used: float, due: int,
     *      rests: bool, rows: list<array<string, mixed>>, had: array<int, true>, after: array{int, int}}> */
    private array $line = [];
    /** @var array<int, array{used: float, hung_at: int, tried_at: array<int, int>}> by account; tried_at by standing */
    private array $accounts = [];
    private readonly float $share;
    /** Seconds of a hard run the row given last leaves to the failing receivers behind it. */
    private float $behind = 0.0;
    private bool $kept = true;
    private ?int $current = null;
    private float $started = 0.0;
    /** Whether the caller said what became of the row given last. */
    private bool $answered = false;
    private int $given = 0;
    private int $tries = 0;
    /** @var array<int, true> the standings a row was given to */
    private array $served = [];
    private bool $more = false;

    /**
     * @param \Closure(): (int|float) $clock
     * @param float $stopAt no row is given after this, but for the run's first and, unless $hard, one POOR and one HANGING receiver's
     * @param int $limit tries in the run
     * @param float $perTry what a try costs its receiver besides its seconds, so a limit is shared as the time is
     * @param bool $hard whether the run ends at $stopAt: then each send takes seconds() at most
     */
    public function __construct(
        private readonly Connection $conn,
        private readonly string $channel,
        private readonly \Closure $clock,
        private float $stopAt,
        private readonly int $limit = PHP_INT_MAX,
        private readonly float $perTry = 0.001,
        int $extraSeconds = self::EXTRA_SECONDS,
        private readonly bool $hard = false,
    ) {
        $this->writer = new Outbox($conn);
        $this->hardStop = $stopAt + ($hard ? 0 : $extraSeconds);
        $this->share = max(0.0, $stopAt - (float) $clock()) / self::SHARES;
    }

    /**
     * The rows of the run, each given once. Between two of them the caller
     * says what became of the first: tried(), rest(), or neither when nothing
     * was sent.
     *
     * @param array<int, array{user_id: int, due: int}> $waiting receiver id => its account, and when its oldest waiting row was due
     * @param \Closure(int, array{int, int}, int): list<array<string, mixed>> $page a receiver's next due rows in the
     *        order of (`next_attempt_at`, `turn_id`) after that pair, at most so many, given in the order they come in;
     *        each has those two
     * @return \Generator<int, array<string, mixed>>
     */
    public function rows(array $waiting, \Closure $page): \Generator
    {
        $known = $this->known();
        foreach ($waiting as $id => $of) {
            $this->line[$id] = $of + ($known[$id] ?? ['standing' => self::GOOD, 'tried_at' => 0, 'failing_since' => 0, 'failures' => 0])
                + ['used' => 0.0, 'rests' => false, 'rows' => [], 'had' => [], 'after' => [0, 0]];
            $this->accounts[$of['user_id']] ??= ['used' => 0.0, 'hung_at' => 0, 'tried_at' => []];
        }
        while (($id = $this->next()) !== null) {
            $r = &$this->line[$id];
            while ($r['rows'] === []) {
                // Until none is found, not until few are: sending one can queue another (a sale's refund).
                $found = $page($id, $r['after'], self::PAGE);
                if ($found === []) {
                    break;
                }
                foreach ($found as $row) {
                    $r['after'] = max($r['after'], [(int) $row['next_attempt_at'], (int) $row['turn_id']]);
                    // A row queued again by its own send waits for the next run, whose time is a later one.
                    if (!isset($r['had'][(int) $row['turn_id']])) {
                        $r['rows'][] = $row;
                    }
                }
            }
            if ($r['rows'] === []) {
                unset($r, $this->line[$id]);
                continue;
            }
            $row = array_shift($r['rows']);
            $r['had'][(int) $row['turn_id']] = true;
            $this->current = $id;
            $this->started = (float) ($this->clock)();
            $this->answered = false;
            $this->given++;
            $this->served[$r['standing']] = true;
            yield $row;
            if (!$this->answered && $r['standing'] !== self::GOOD) {
                // Nothing was sent, but it was its turn: the next one of its standing is not kept waiting by it.
                $r['tried_at'] = (int) ($this->clock)();
                $this->keep($id, $r);
            }
            $used = (float) ($this->clock)() - $this->started + $this->perTry;
            $r['used'] += $used;
            $this->accounts[$r['user_id']]['used'] += $used;
            unset($r);
            $this->current = null;
        }
    }

    /** The row just given was sent, and went through or not. */
    public function tried(bool $ok): void
    {
        $r = &$this->line[$this->current ?? throw new \LogicException('no row was given')];
        $now = (int) ($this->clock)();
        $took = (float) ($this->clock)() - $this->started;
        $slow = $took >= self::SLOW_SECONDS;
        $this->answered = true;
        $this->tries++;
        $before = $r;
        $r['standing'] = $slow && !$ok ? self::HANGING : ($slow || !$ok ? self::POOR : self::GOOD);
        $r['tried_at'] = $r['standing'] === self::GOOD ? 0 : $now;
        $r['failing_since'] = $ok ? 0 : ($r['failing_since'] ?: max(1, $now));
        $r['failures'] = $ok ? 0 : $r['failures'] + 1;
        if ($slow && $r['standing'] > $before['standing']) {
            $this->stopAt = min($this->stopAt + $took, max($this->stopAt, $this->hardStop));
        }
        if ($r['standing'] === self::HANGING && !$this->hard) {
            $this->served[self::HANGING] = true;
        }
        if ($r !== $before) {
            $this->keep((int) $this->current, $r);
        }
    }

    /**
     * The seconds a send of the row just given may take in a hard run, of the
     * $most it is given: what is left of it, less what is kept back.
     */
    public function seconds(int $most): int
    {
        return max(1, min($most, (int) floor($this->stopAt - (float) ($this->clock)() - $this->behind)));
    }

    /** The receiver of the row just given gets no more turns in this run; $hangs: it is where another was found hanging. */
    public function rest(bool $hangs = false): void
    {
        $r = &$this->line[$this->current ?? throw new \LogicException('no row was given')];
        $this->answered = true;
        $r['rests'] = true;
        if ($hangs && $r['standing'] !== self::HANGING) {
            $r['standing'] = self::HANGING;
            $r['tried_at'] = (int) ($this->clock)();
            $this->keep((int) $this->current, $r);
        }
    }

    /** Whether the receiver of the row just tried has failed without a break for as long as it is given (RetryPolicy). */
    public function hasGivenUp(): bool
    {
        $r = $this->line[$this->current ?? throw new \LogicException('no row was given')];

        return $r['failures'] >= RetryPolicy::MAX_ATTEMPTS
            && (int) ($this->clock)() - $r['failing_since'] >= RetryPolicy::GIVE_UP_SECONDS;
    }

    /** Whether rows were left that a longer run would have sent. */
    public function leftMore(): bool
    {
        return $this->more;
    }

    /** @return list<int> the receivers that rest() left to the next run */
    public function resting(): array
    {
        return array_keys(array_filter($this->line, static fn (array $r): bool => $r['rests']));
    }

    private function next(): ?int
    {
        $now = (float) ($this->clock)();
        /** @var array<int, array{0: int, 1: array{int, int|float, int|float, int, int}}> $first by standing: the receiver, its rank */
        $first = [];
        foreach ($this->line as $id => $r) {
            if ($r['rests']) {
                continue;
            }
            $account = $this->accounts[$r['user_id']];
            $rank = $r['standing'] === self::GOOD
                ? [$now - $account['hung_at'] < self::HUNG_LATELY ? 1 : 0, $account['used'], $r['used'], $r['due'], $id]
                : [0, $account['tried_at'][$r['standing']] ?? 0, $r['tried_at'], $r['due'], $id];
            if (!isset($first[$r['standing']]) || $rank < $first[$r['standing']][1]) {
                $first[$r['standing']] = [$id, $rank];
            }
        }
        $left = $this->limit - $this->tries;
        foreach ([self::GOOD, self::POOR, self::HANGING] as $standing) {
            if (!isset($first[$standing])) {
                continue;
            }
            // One try of each kind behind this one that had none is kept for it.
            $owed = count(array_filter([self::POOR, self::HANGING], fn (int $behind): bool =>
                $behind > $standing && isset($first[$behind]) && !isset($this->served[$behind])));
            $due = $standing !== self::GOOD && !isset($this->served[$standing]);
            $behind = $this->hard ? $owed * $this->share : 0.0;
            $inTime = $this->given === 0 || match (true) {
                // Time to answer as a GOOD one does, or for one that is back to say so.
                $this->hard => $this->stopAt - $behind - $now >= ($due ? 1 : self::SLOW_SECONDS),
                default => $due || $now < $this->stopAt,
            };
            if ($left > ($due ? 0 : min($owed, $this->limit - 1)) && $inTime) {
                $this->behind = $behind;

                return $first[$standing][0];
            }
        }
        $this->more = $first !== [];

        return null;
    }

    /**
     * What is kept of the channel's receivers, and with it how their accounts stand.
     *
     * @return array<int, array{standing: int, tried_at: int, failing_since: int, failures: int}>
     */
    private function known(): array
    {
        try {
            $stmt = $this->conn->prepareWrite('SELECT receiver_id, user_id, standing, tried_at, failing_since, failures FROM 202_delivery_receivers WHERE channel = ?');
        } catch (\Throwable $e) {
            // Code deployed before the upgrade made the table: known for this run only.
            if (!Connection::isMysqlError($e, 1146, TableRegistry::DELIVERY_RECEIVERS)) {
                throw $e;
            }
            $this->kept = false;

            return [];
        }
        $this->conn->bind($stmt, 's', [$this->channel]);
        $known = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $known[(int) $row['receiver_id']] = ['standing' => (int) $row['standing'], 'tried_at' => (int) $row['tried_at'],
                'failing_since' => (int) $row['failing_since'], 'failures' => (int) $row['failures']];
            $this->stands((int) $row['user_id'], (int) $row['standing'], (int) $row['tried_at'], (int) $row['failing_since']);
        }

        return $known;
    }

    /** An account's receiver last tried at $triedAt stands so; one that hangs began to at $since. */
    private function stands(int $userId, int $standing, int $triedAt, int $since = 0): void
    {
        $account = $this->accounts[$userId] ?? ['used' => 0.0, 'hung_at' => 0, 'tried_at' => []];
        $account['tried_at'][$standing] = max($account['tried_at'][$standing] ?? 0, $triedAt);
        $account['hung_at'] = max($account['hung_at'], $standing === self::HANGING ? $since : 0);
        $this->accounts[$userId] = $account;
    }

    /** @param array{user_id: int, standing: int, tried_at: int, failing_since: int, failures: int, ...} $r */
    private function keep(int $id, array $r): void
    {
        $this->stands($r['user_id'], $r['standing'], $r['tried_at']);
        if (!$this->kept) {
            return;
        }
        $this->writer->write(
            'INSERT INTO 202_delivery_receivers (channel, receiver_id, user_id, standing, tried_at, failing_since, failures)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE standing = VALUES(standing), tried_at = VALUES(tried_at),
                failing_since = VALUES(failing_since), failures = VALUES(failures)',
            'siiiiii',
            [$this->channel, $id, $r['user_id'], $r['standing'], $r['tried_at'], $r['failing_since'], $r['failures']]
        );
    }

    /**
     * The receivers with a row due at $now, for rows().
     *
     * @param list<array<string, mixed>> $receivers each its id in $id, its `user_id`, and in `due` when its oldest pending row is, null for none
     * @return array<int, array{user_id: int, due: int}>
     */
    public static function due(array $receivers, string $id, int $now): array
    {
        $waiting = [];
        foreach ($receivers as $row) {
            if ($row['due'] !== null && (int) $row['due'] <= $now) {
                $waiting[(int) $row[$id]] = ['user_id' => (int) $row['user_id'], 'due' => (int) $row['due']];
            }
        }

        return $waiting;
    }

    /**
     * Prepare a read of a queue that names its `receiver_due` index, since a
     * server left to choose may walk all that waits for others to find a
     * receiver's first row. Without the name before the upgrade adds the index.
     */
    public static function prepare(Connection $conn, string $sql): \mysqli_stmt
    {
        try {
            return $conn->prepareWrite($sql);
        } catch (\Throwable $e) {
            if (!Connection::isMysqlError($e, 1176, "Key 'receiver_due' doesn't exist")) {
                throw $e;
            }

            return $conn->prepareWrite(str_replace(self::IN_ORDER, '', $sql));
        }
    }

    /**
     * Forget a channel's receivers not tried since $before, for one whose
     * receivers are not records of their own that go when they are deleted.
     */
    public static function forgetOld(Connection $conn, string $channel, int $before): void
    {
        try {
            $stmt = $conn->prepareWrite('SELECT receiver_id, user_id FROM 202_delivery_receivers WHERE channel = ? AND tried_at < ?');
        } catch (\Throwable $e) {
            if (!Connection::isMysqlError($e, 1146, TableRegistry::DELIVERY_RECEIVERS)) {
                throw $e;
            }

            return;
        }
        $conn->bind($stmt, 'si', [$channel, $before]);
        foreach ($conn->fetchAll($stmt) as $row) {
            self::forget($conn, $channel, (int) $row['user_id'], (int) $row['receiver_id']);
        }
    }

    /** Forget what is known of a receiver: it is set up anew, or gone. */
    public static function forget(Connection $conn, string $channel, int $userId, int $receiverId): void
    {
        try {
            (new Outbox($conn))->write('DELETE FROM 202_delivery_receivers WHERE channel = ? AND receiver_id = ? AND user_id = ?',
                'sii', [$channel, $receiverId, $userId]);
        } catch (\Throwable $e) {
            if (!Connection::isMysqlError($e, 1146, TableRegistry::DELIVERY_RECEIVERS)) {
                throw $e;
            }
        }
    }
}
