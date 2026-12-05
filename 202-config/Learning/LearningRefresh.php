<?php

declare(strict_types=1);

namespace Prosper202\Learning;

use DateTimeImmutable;
use DateTimeZone;
use Prosper202\Database\Connection;
use Prosper202\Report\AccountZone;

/**
 * Runs the registered settings over accounts, one subject at a time, under
 * each account's lock (LearningLock) and a deadline. A subject is due when
 * nothing is stored for it, its row is of another learner version, or its
 * next_check_at has come; a held row is never run. The cron calls due(),
 * the API and the page call account().
 */
final class LearningRefresh
{
    /** Seconds the hourly cron spends learning, at most, before it stops starting subjects. */
    public const int CRON_BUDGET_SECONDS = 45;

    /** Seconds a refresh asked for through the API or the page may take before it stops starting subjects. */
    public const int REQUEST_BUDGET_SECONDS = 25;

    /** Seconds that must be left for a subject to be started. */
    public const float MIN_SECONDS_LEFT = 2.0;

    public const string NOT_DUE = 'not_due';
    public const string LEFT = 'left_for_later';
    public const string ERROR = 'error';

    private readonly LearningRun $run;

    public function __construct(
        private readonly Connection $conn,
        private readonly Registry $registry,
        private readonly LearnedSettingStore $store,
    ) {
        $this->run = new LearningRun($store);
    }

    /**
     * Every active account's due subjects, the accounts whose earliest check
     * is the oldest first, until $deadline (microtime). An account another
     * session is learning is skipped.
     *
     * @return array{accounts: int, busy: int, outcomes: array<string, int>}
     */
    public function due(int $now, float $deadline): array
    {
        $tally = ['accounts' => 0, 'busy' => 0, 'outcomes' => []];
        if ($this->registry->all() === []) {
            return $tally;
        }
        foreach ($this->accounts() as $userId) {
            if (microtime(true) + self::MIN_SECONDS_LEFT > $deadline) {
                break;
            }
            $tally['accounts']++;
            $ran = $this->account($userId, $now, $deadline, null, null, false);
            if ($ran['ran'] === false) {
                $tally['busy']++;
                continue;
            }
            foreach ($ran['results'] as $r) {
                if ($r['outcome'] !== self::NOT_DUE) {
                    $tally['outcomes'][$r['outcome']] = ($tally['outcomes'][$r['outcome']] ?? 0) + 1;
                }
            }
        }

        return $tally;
    }

    /**
     * One account's subjects, under its lock: those due, or with $force
     * every one that is not held; only $onlyKey's and only $onlySubject when
     * given.
     *
     * @return array{ran: false}|array{ran: true, results: list<array{key: string, subject: ?Subject, outcome: string, reason?: string}>}
     */
    public function account(int $userId, int $now, float $deadline, ?string $onlyKey, ?Subject $onlySubject, bool $force): array
    {
        $locked = LearningLock::run($this->conn, $userId, fn (): array => $this->subjects($userId, $now, $deadline, $onlyKey, $onlySubject, $force));
        if ($locked['ran'] === false) {
            return ['ran' => false];
        }

        return ['ran' => true, 'results' => $locked['result']];
    }

    /**
     * @return list<array{key: string, subject: ?Subject, outcome: string, reason?: string}>
     */
    private function subjects(int $userId, int $now, float $deadline, ?string $onlyKey, ?Subject $onlySubject, bool $force): array
    {
        $zone = new DateTimeZone(AccountZone::read($this->conn, $userId));
        $ctx = new LearningContext($this->conn, $userId, $zone, (new DateTimeImmutable('@' . $now))->setTimezone($zone), $deadline);
        $results = [];
        foreach ($this->registry->all() as $setting) {
            $key = $setting->key();
            if ($onlyKey !== null && $key !== $onlyKey) {
                continue;
            }
            try {
                $subjects = self::listedSubjects($setting, $ctx);
            } catch (\Throwable $e) {
                error_log("p202 learning: the subjects of {$key} for account {$userId} could not be listed: " . $e->getMessage());
                $results[] = ['key' => $key, 'subject' => null, 'outcome' => self::ERROR, 'reason' => $e->getMessage()];
                continue;
            }
            foreach ($subjects as $subject) {
                if ($onlySubject !== null && !$subject->equals($onlySubject)) {
                    continue;
                }
                if (microtime(true) + self::MIN_SECONDS_LEFT > $deadline) {
                    $results[] = ['key' => $key, 'subject' => $subject, 'outcome' => self::LEFT];
                    continue;
                }
                try {
                    $row = $this->store->find($userId, $key, $subject);
                } catch (\UnexpectedValueException) {
                    $row = null; // unreadable: learned again, and record() replaces it
                }
                if ($row !== null && $row->isHeld()) {
                    $results[] = ['key' => $key, 'subject' => $subject, 'outcome' => LearningRun::HELD];
                    continue;
                }
                if (!$force && $row !== null && $row->learnerVersion === $setting->version()
                    && $row->nextCheckAt !== null && $row->nextCheckAt > $now) {
                    $results[] = ['key' => $key, 'subject' => $subject, 'outcome' => self::NOT_DUE];
                    continue;
                }
                try {
                    $outcome = $this->run->subject($ctx, $setting, $subject);
                    $results[] = ['key' => $key, 'subject' => $subject, 'outcome' => $outcome === LearningRun::OUT_OF_TIME ? self::LEFT : $outcome];
                } catch (\Throwable $e) {
                    error_log("p202 learning: {$key} for {$subject->kind} {$subject->id} of account {$userId} could not be recorded: "
                        . $e->getMessage());
                    $results[] = ['key' => $key, 'subject' => $subject, 'outcome' => self::ERROR, 'reason' => $e->getMessage()];
                }
            }
        }

        return $results;
    }

    /** @return list<Subject> */
    public static function listedSubjects(LearnedSetting $setting, LearningContext $ctx): array
    {
        $subjects = $setting->subjects($ctx);
        if (!array_is_list($subjects)) {
            throw new \UnexpectedValueException($setting->key() . '\'s subjects() did not answer a list');
        }
        $seen = [];
        foreach ($subjects as $subject) {
            if (!$subject instanceof Subject) {
                throw new \UnexpectedValueException($setting->key() . '\'s subjects() answered something that is not a Subject');
            }
            $id = $subject->kind . ':' . $subject->id;
            if (isset($seen[$id])) {
                throw new \UnexpectedValueException($setting->key() . "'s subjects() named {$id} twice");
            }
            $seen[$id] = true;
        }

        return $subjects;
    }

    /** @return list<int> active accounts, the one whose earliest check is oldest (or never made) first */
    private function accounts(): array
    {
        $stmt = $this->conn->prepareRead(
            // Table names written out so AccountScopedJoinTest reads the tie.
            'SELECT u.user_id FROM 202_users u'
            . ' LEFT JOIN (SELECT l.user_id, MIN(l.next_check_at) AS next_at FROM 202_learned_settings l'
            . " WHERE l.status <> 'held_default' GROUP BY l.user_id) s ON s.user_id = u.user_id"
            . ' WHERE u.user_active = 1 AND u.user_deleted = 0'
            . ' ORDER BY COALESCE(s.next_at, 0), u.user_id'
        );

        return array_map(static fn (array $r): int => (int) $r['user_id'], $this->conn->fetchAll($stmt));
    }
}
