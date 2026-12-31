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
 * next_check_at has come; a held row is never run. A setting whose
 * subjects could not be listed is backed off the same way, in a row of its
 * own (LearningRun::listingKey()). The cron calls due(), the API and the
 * page call account().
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

    /** True in due() until its first subject starts: only that one, or a listing before it, had the whole budget, so only its running out of time counts. */
    private bool $firstOfRun = false;

    public function __construct(
        private readonly Connection $conn,
        private readonly Registry $registry,
        private readonly LearnedSettingStore $store,
    ) {
        $this->run = new LearningRun($store);
    }

    /**
     * Every active account's due subjects, the account checked least
     * recently first, until $deadline (microtime). An account another
     * session is learning is skipped. The first subject started is the only
     * one whose running out of time is recorded (LearningRun): it had the
     * whole budget, so it is backed off and, OUT_OF_TIME_LIMIT times in a
     * row, failed; one cut short by others stays due.
     *
     * @return array{accounts: int, busy: int, outcomes: array<string, int>}
     */
    public function due(int $now, float $deadline): array
    {
        $tally = ['accounts' => 0, 'busy' => 0, 'outcomes' => []];
        if ($this->registry->all() === []) {
            return $tally;
        }
        $this->firstOfRun = true;
        try {
            foreach ($this->accounts() as $userId) {
                if (microtime(true) + self::MIN_SECONDS_LEFT > $deadline) {
                    break;
                }
                $tally['accounts']++;
                $ran = $this->locked($userId, $now, $deadline, null, null, false);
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
        } finally {
            $this->firstOfRun = false;
        }

        return $tally;
    }

    /**
     * One account's subjects, under its lock: those due, or with $force
     * every one that is not held; only $onlyKey's and only $onlySubject when
     * given. A subject that runs out of time here records nothing and stays
     * due for the cron.
     *
     * @return array{ran: false}|array{ran: true, results: list<array{key: string, subject: ?Subject, outcome: string, reason?: string}>}
     */
    public function account(int $userId, int $now, float $deadline, ?string $onlyKey, ?Subject $onlySubject, bool $force): array
    {
        $this->firstOfRun = false;

        return $this->locked($userId, $now, $deadline, $onlyKey, $onlySubject, $force);
    }

    /** @return array{ran: false}|array{ran: true, results: list<array{key: string, subject: ?Subject, outcome: string, reason?: string}>} */
    private function locked(int $userId, int $now, float $deadline, ?string $onlyKey, ?Subject $onlySubject, bool $force): array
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
            $listing = $this->listing($ctx, $setting, $force);
            if (!isset($listing['subjects'])) {
                $results[] = ['key' => $key, 'subject' => null] + $listing;
                continue;
            }
            $subjects = $listing['subjects'];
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
                    $row = null; // unreadable: learned again, and recordOutcome() replaces it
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
                $countOutOfTime = $this->firstOfRun;
                $this->firstOfRun = false;
                try {
                    $outcome = $this->run->subject($ctx, $setting, $subject, $countOutOfTime);
                    $results[] = ['key' => $key, 'subject' => $subject, 'outcome' => $outcome === LearningRun::OUT_OF_TIME ? self::LEFT : $outcome];
                } catch (\Throwable $e) {
                    $this->firstOfRun = $countOutOfTime; // nothing was recorded, so the next subject takes the slot
                    error_log("p202 learning: {$key} for {$subject->kind} {$subject->id} of account {$userId} could not be recorded: "
                        . $e->getMessage());
                    $results[] = ['key' => $key, 'subject' => $subject, 'outcome' => self::ERROR, 'reason' => $e->getMessage()];
                }
            }
        }

        return $results;
    }

    /**
     * The setting's subjects, or why there are none to run. A listing that
     * failed is not tried again before its backoff ends. One that ran out of
     * time, or left none to start a subject in, is recorded only when it had
     * the whole budget; unrecorded, its account would be first in every run
     * and take the budget of all the others.
     *
     * @return array{subjects: list<Subject>}|array{outcome: string, reason?: string}
     */
    private function listing(LearningContext $ctx, LearnedSetting $setting, bool $force): array
    {
        $what = "p202 learning: the subjects of {$setting->key()} for account {$ctx->userId}";
        if (microtime(true) + self::MIN_SECONDS_LEFT > $ctx->deadline) {
            return ['outcome' => self::LEFT];
        }
        try {
            $before = $this->store->find($ctx->userId, LearningRun::listingKey($setting->key()), Subject::account());
        } catch (\UnexpectedValueException) {
            $before = null; // unreadable: listed again, and what comes of it replaces it
        }
        $failedBefore = $before !== null && $before->failures > 0;
        if (
            !$force && $failedBefore && $before->learnerVersion === $setting->version()
            && $before->nextCheckAt > $ctx->now->getTimestamp()
        ) {
            return ['outcome' => self::NOT_DUE];
        }
        $started = microtime(true);
        $reason = null;
        $subjects = [];
        try {
            $subjects = self::listedSubjects($setting, $ctx);
            $outOfTime = microtime(true) + self::MIN_SECONDS_LEFT > $ctx->deadline;
        } catch (LearningOutOfTime) {
            $outOfTime = true;
        } catch (\Throwable $e) {
            $outOfTime = false;
            $reason = $e->getMessage();
            error_log("{$what} could not be listed: {$reason}");
        }
        $answer = $reason !== null ? ['outcome' => self::ERROR, 'reason' => $reason] : ['outcome' => self::LEFT];
        if ($outOfTime && $this->firstOfRun) {
            $reason = 'Listing what to learn ran out of time after '
                . (int) round(microtime(true) - $started)
                . ' seconds';
            error_log("{$what} were not listed in time: {$reason}");
        }
        try {
            if ($reason !== null) {
                $this->run->listingFailed($ctx, $setting, $reason);
            } elseif (!$outOfTime && $failedBefore) {
                $this->run->listingFinished($ctx, $setting);
            }
        } catch (\Throwable $e) {
            error_log("{$what}: what came of listing them could not be recorded: " . $e->getMessage());
        }

        return $reason !== null || $outOfTime ? $answer : ['subjects' => $subjects];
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

    /**
     * @return list<int> active accounts, the one checked least recently (or
     *   never) first, so one that took the last run's budget goes after the rest
     */
    private function accounts(): array
    {
        $stmt = $this->conn->prepareRead(
            // Table names written out so AccountScopedJoinTest reads the tie.
            'SELECT u.user_id FROM 202_users u'
            . ' LEFT JOIN 202_learned_settings l ON l.user_id = u.user_id AND l.status <> \'held_default\''
            . ' WHERE u.user_active = 1 AND u.user_deleted = 0'
            . ' GROUP BY u.user_id'
            . ' ORDER BY COALESCE(MAX(l.checked_at), 0), COALESCE(MIN(l.next_check_at), 0), u.user_id'
        );

        return array_map(static fn (array $r): int => (int) $r['user_id'], $this->conn->fetchAll($stmt));
    }
}
