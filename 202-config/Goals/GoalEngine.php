<?php

declare(strict_types=1);

namespace Prosper202\Goals;

use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Conversion\Ledger\DedupeKey;
use Prosper202\Conversion\Ledger\LedgerIntegrityException;
use Prosper202\Conversion\Ledger\ConfirmedBy;
use Prosper202\Conversion\Ledger\ConsentWithheld;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Conversion\Ledger\SupersededReason;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Notifications\NotificationOutbox;
use Prosper202\Notifications\OutcomeNotificationSink;
use Throwable;

/**
 * The server evaluator (plan §5.5): stores a subject's events, evaluates
 * them against the subject's goals, and writes what was reached — outcome
 * rows always, and ledger rows through the conversion ledger's own writer
 * when the subject has a click. Never a second writer of conversions: every
 * ledger row goes through MysqlConversionRepository::recordInTransaction(),
 * retireGoalRowInTransaction(), reviveGoalRowInTransaction() or
 * MysqlConversionLedger::supersedeGoalRow(), in the same transaction as the
 * events and outcomes that explain it.
 *
 * Per subject, every write takes the same locks in the same order, so two
 * requests for one subject serialise and cannot deadlock each other: for a
 * click subject the click's (current()), then the subject's lock row
 * (202_goal_subjects, SELECT … FOR UPDATE); for an install subject the
 * install row, then the subject's lock row, with its click's taken between
 * them by current() or after them by the ledger writer.
 *
 * Two evaluation paths, one fold (GoalEvaluator):
 * - an event that sorts after everything stored continues from the stored
 *   progress (the common case, O(goals));
 * - an event that sorts before a stored one is a REPLAY: every event of the
 *   subject is evaluated again in order, and the result is reconciled with
 *   the stored outcomes — new ones written, identical ones untouched, and
 *   one whose n is now reached by a different event superseded
 *   (`replay`), outcome and ledger row alike. Nothing is withdrawn: adding
 *   an event can only add matches.
 *
 * Re-evaluation under a version (reevaluate()) is the explicit form of the
 * same reconciliation: the subject is rebased onto the version, and outcomes
 * the new result does not contain are retired (`reevaluation`), their
 * ledger rows superseded by the replacement or, where there is none,
 * soft-deleted. It re-decides the goal AND every goal whose `after` chain
 * leads to it (its dependents), because a prerequisite's outcomes are
 * what its dependents were evaluated against: outcomes, ledger rows and
 * progress are reconciled for exactly that set, together.
 *
 * What an outcome pays is decided here, per the click's campaign
 * (202_campaign_goals), never by the evaluator. A row that is not paid
 * still carries the value it is reported at, so the breakdown can say
 * "$9.00, not paid" (a goal with no value carries 0):
 * - no campaign term for the goal (a goal shared with the campaign as
 *   tracked, `payable` 0, has none: campaignTerms() reads paid rows
 *   only): tracked at the goal's value, not paid;
 * - a term with a payout: payable, that amount;
 * - otherwise the goal's value: fixed → payable, that amount; none →
 *   tracked; from_property → payable only when the event's path may set a
 *   paid value (revenue_trusted) and the value was readable; an untrusted
 *   value is stored on the row but not credited (payable 0), and an
 *   unreadable one is tracked with its note;
 * - an ineligible outcome (no_click / no_install) is never payable.
 *
 * The built-in install goal (202_goals.builtin = 'install', one per Android
 * registration) is the one exception to the ledger key and the terms: its
 * row IS the intake's install conversion (plan §5.2 step 5) — key
 * `install`, source app_install, pixel_type 4 — so the engine never writes a
 * second `goal:` row for the install, and UNIQUE (click_id, dedupe_key)
 * makes one install conversion per click a database fact. It pays when the
 * campaign lists no goals at all (the default: a campaign that has
 * configured no payable goals pays on install) or lists the install goal,
 * at the listed payout or else the campaign's default payout
 * (installPayability()).
 *
 * Payable outcomes with "notify traffic source" on queue their traffic
 * source's server-to-server postbacks in the notification outbox, in the
 * same transaction as the ledger row (NotificationOutbox) — web clicks
 * (PR 4b) and app installs (PR 5) alike; the worker sends them with
 * retries. A retired or replaced row tells the outbox, which cancels what
 * has not gone out and records what cannot be recalled. A traffic source's
 * knowledge is per (subject, goal, n) (plan §5.7): a revived row tells the
 * outbox (onRevived()), which never announces it twice, and a new row for
 * an n some earlier row was announced for — retired rows and every version
 * included — or for an event a replay moved to another n is a correction,
 * not a fresh `reached` (onAnnouncedBefore(), execute()). The notifier
 * handed to the constructor is told after the commit, for what only the
 * request can do: render browser pixels into its response, and report.
 */
final class GoalEngine
{
    public const MAX_EVENTS_PER_SUBJECT = 10000;
    /** Re-evaluation handles at most this many subjects per call. */
    public const MAX_SUBJECTS_PER_CALL = 1000;
    /**
     * The most live outcomes one subject's reconciliation reads. A goal
     * version reaches at most 10,000 per subject (a count's `each` one per
     * event, a sum's `each` at most its max), so only a subject with many
     * repeating goals gets near it; past it the engine refuses loudly
     * rather than reconciling against a truncated read, which would take
     * the unread outcomes for missing and write them again.
     */
    public const MAX_LIVE_OUTCOMES_PER_SUBJECT = 100000;

    private MysqlGoalRepository $goals;
    private MysqlConversionRepository $conversions;
    private OutcomeNotificationSink $outbox;
    /** @var array<int, array{name: string, builtin: string|null}> goal id => what writeOutcome needs; goals never change either */
    private array $goalMeta = [];

    public function __construct(
        private Connection $conn,
        ?MysqlGoalRepository $goals = null,
        ?MysqlConversionRepository $conversions = null,
        /** @var (callable(): int)|null */
        private $clock = null,
        /** Told about written outcomes after each commit (plan §5.5 "notify traffic source"). */
        private ?OutcomeNotifier $notifier = null,
        ?OutcomeNotificationSink $outbox = null,
    ) {
        $this->goals = $goals ?? new MysqlGoalRepository($conn);
        $this->conversions = $conversions ?? new MysqlConversionRepository($conn);
        $this->outbox = $outbox ?? new NotificationOutbox($conn, $clock);
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    /**
     * The click subject for a click of this user: its time is the `click`
     * anchor, its campaign decides the goal set and the payouts. Both are
     * its latest visit's, the visit a conversion credits.
     */
    public function clickSubject(int $userId, int $clickId): GoalSubject
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT c.click_id, c.click_time, c.aff_campaign_id FROM ' . LatestVisit::of('?') . ' AS c WHERE c.user_id = ?'
        );
        $this->conn->bind($stmt, 'ii', [$clickId, $userId]);
        $click = $this->conn->fetchOne($stmt);
        if ($click === null) {
            throw new GoalEngineException('Click ' . $clickId . ' not found', GoalEngineException::NOT_FOUND);
        }

        return new GoalSubject(
            GoalSubject::CLICK,
            (int) $click['click_id'],
            (int) $click['click_time'],
            null,
            [],
            (int) $click['click_id'],
            (int) $click['aff_campaign_id'],
        );
    }

    /**
     * The install subject for an Android install of this user (plan §2.2):
     * its time is the `install` anchor — Google's server install-begin time,
     * or its receipt when Play gave none — and it has a click (the `click`
     * anchor, where its ledger rows go, whose campaign's payouts apply) only
     * when the install is attributed AND trusted. Any other install is
     * evaluated for the funnel with no click, so it can reach goals but
     * never pay or notify. The click's time and campaign are its latest
     * visit's.
     */
    public function installSubject(int $userId, int $installRowId): GoalSubject
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT i.install_row_id, i.registration_id, i.match_state, i.trusted, i.click_id, i.install_begin_server_at, i.received_at,
                    c.click_time, c.aff_campaign_id
             FROM 202_app_installs i
             LEFT JOIN 202_clicks c ON c.click_id = i.click_id AND c.user_id = i.user_id
             LEFT JOIN 202_clicks_rotator cro ON cro.click_id = c.click_id
             WHERE i.install_row_id = ? AND i.user_id = ? ' . LatestVisit::orderBy('c', 'cro') . ' LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$installRowId, $userId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new GoalEngineException('Install ' . $installRowId . ' not found', GoalEngineException::NOT_FOUND);
        }

        return self::installSubjectFrom($installRowId, $row, $this->fastGoalPolicy($userId, (int) $row['registration_id']));
    }

    /**
     * A registration's fast-goal policy (FastGoalPolicy), read plainly — it
     * is not the install's credit, and no install path locks registrations
     * before installs. A registration that is gone, or whose columns do not
     * read, is the trusting-least policy, named in the log.
     */
    private function fastGoalPolicy(int $userId, int $registrationId): FastGoalPolicy
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT fast_goal_seconds, fast_goal_policy FROM 202_app_registrations WHERE registration_id = ? AND user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$registrationId, $userId]);
        $policy = FastGoalPolicy::fromRow($this->conn->fetchOne($stmt));
        if ($policy->unreadable !== []) {
            error_log('p202 goals: registration ' . $registrationId . '\'s ' . implode(', ', $policy->unreadable)
                . ' could not be read; outcomes of its installs are flagged under ' . $policy->seconds . ' s and held');
        }

        return $policy;
    }

    /**
     * The subject as it is NOW, for a write that is about to take its lock.
     *
     * A caller builds its subject before the transaction (InstallEventsIntake
     * with installSubject(), reevaluate() one per subject id), and what an
     * install subject carries — its click and campaign — is its credit,
     * which a live policy change (accept_test_signals, rejudged by
     * InstallIntake under the install row's lock) can flip in between. A
     * subject read before the lock would then write an outcome with no
     * ledger row for an install that is now credited (a conversion lost for
     * good: the recredit already ran), or a paid row for one that no longer
     * is. So an install subject is read again here: its install row locked
     * FOR UPDATE first — every install path takes it before the click's
     * (the intake, its settler and verifier, and here) and before the
     * subject's lock row — and a locking read returns the latest committed row, never
     * a snapshot older than the lock. A rejudge that has not committed is
     * waited for; one that has is seen.
     *
     * A click subject is read again from the click's lock, taken here, first
     * in the transaction: its outcomes' ledger rows credit the visit that
     * lock reads (MysqlConversionLedger::lockClick()), and a re-click
     * committed after clickSubject() read the click gave the outcomes the
     * previous visit's campaign, goals and time while the ledger credited
     * the new one.
     */
    private function current(int $userId, GoalSubject $subject): GoalSubject
    {
        if ($subject->type === GoalSubject::PURLINK) {
            $click = (new MysqlConversionLedger($this->conn))->lockClick((int) $subject->clickId, $userId);
            if ($click === null) {
                throw new GoalEngineException('PurLink click not found', GoalEngineException::NOT_FOUND);
            }
            $stmt = $this->conn->prepareWrite(
                'SELECT click_id,campaign_id FROM 202_purlink_goal_subjects WHERE subject_id=? AND user_id=?'
            );
            $this->conn->bind($stmt, 'ii', [$subject->id, $userId]);
            $row = $this->conn->fetchOne($stmt);
            if ($row === null || (int) $row['click_id'] !== $subject->clickId || (int) $row['campaign_id'] !== $subject->campaignId) {
                throw new GoalEngineException('PurLink goal subject not found', GoalEngineException::NOT_FOUND);
            }
            return new GoalSubject(GoalSubject::PURLINK, $subject->id, (int) $click['click_time'], null,
                $subject->rebases, $subject->clickId, $subject->campaignId);
        }
        if ($subject->type === GoalSubject::CLICK) {
            $click = (new MysqlConversionLedger($this->conn))->lockClick($subject->id, $userId);
            if ($click === null) {
                throw new GoalEngineException('Click ' . $subject->id . ' not found', GoalEngineException::NOT_FOUND);
            }

            return new GoalSubject(
                GoalSubject::CLICK,
                $subject->id,
                (int) $click['click_time'],
                null,
                $subject->rebases,
                $subject->id,
                (int) $click['aff_campaign_id'],
            );
        }
        if ($subject->type !== GoalSubject::INSTALL) {
            return $subject;
        }

        return $this->lockedInstallSubject($userId, $subject->id, $subject->fastGoals);
    }

    /**
     * An install subject read under its install row's lock and its click's
     * (current()), both taken before anything is read plainly: a click
     * locked after a plain read is refused (MysqlConversionLedger::lockClick()).
     * The click is locked whether or not the install is credited, since its
     * goal rows sit on it either way.
     */
    private function lockedInstallSubject(int $userId, int $installRowId, ?FastGoalPolicy $fastGoals): GoalSubject
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT install_row_id, registration_id, match_state, trusted, click_id, install_begin_server_at, received_at
             FROM 202_app_installs WHERE install_row_id = ? AND user_id = ? LIMIT 1 FOR UPDATE'
        );
        $this->conn->bind($stmt, 'ii', [$installRowId, $userId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new GoalEngineException('Install ' . $installRowId . ' not found', GoalEngineException::NOT_FOUND);
        }
        $row['click_time'] = null;
        $row['aff_campaign_id'] = null;
        if ($row['click_id'] !== null) {
            // The click's latest visit, read under the click's lock, as a
            // click subject's is: the ledger rows credit the visit that lock
            // reads.
            $clickRow = (new MysqlConversionLedger($this->conn))->lockClick((int) $row['click_id'], $userId);
            if ($clickRow !== null) {
                $row['click_time'] = $clickRow['click_time'];
                $row['aff_campaign_id'] = $clickRow['aff_campaign_id'];
            }
        }

        // The registration's fast-goal policy is not credit, so the one the
        // caller's subject carries stands; a subject built without one reads
        // it now.
        return self::installSubjectFrom(
            $installRowId,
            $row,
            $fastGoals ?? $this->fastGoalPolicy($userId, (int) $row['registration_id'])
        );
    }

    /** @param array<string, mixed> $row an install row with its click's click_time and aff_campaign_id (null without one) */
    private static function installSubjectFrom(int $installRowId, array $row, FastGoalPolicy $fastGoals): GoalSubject
    {
        $credited = (string) $row['match_state'] === 'attributed' && $row['trusted'] !== null && (int) $row['trusted'] === 1;
        if ($credited && ($row['click_id'] === null || $row['click_time'] === null)) {
            throw new GoalEngineException('install ' . $installRowId . ' is attributed but its click is gone', GoalEngineException::INTEGRITY);
        }
        $installAt = $row['install_begin_server_at'] !== null ? (int) $row['install_begin_server_at'] : (int) $row['received_at'];

        return new GoalSubject(
            GoalSubject::INSTALL,
            (int) $row['install_row_id'],
            $credited ? (int) $row['click_time'] : null,
            $installAt,
            [],
            $credited ? (int) $row['click_id'] : null,
            $credited ? (int) $row['aff_campaign_id'] : null,
            (int) $row['registration_id'],
            $fastGoals,
        );
    }

    /**
     * The goal set a subject evaluates. A click subject evaluates its
     * campaign's; an install subject its registration's and the account's,
     * plus its click's campaign's when it has one.
     *
     * @return list<GoalSpec>
     */
    public function specsFor(int $userId, GoalSubject $subject): array
    {
        if ($subject->type === GoalSubject::INSTALL) {
            if ($subject->registrationId === null) {
                throw new GoalEngineException('install subject ' . $subject->id . ' has no registration', GoalEngineException::INTEGRITY);
            }

            return $this->goals->specsForInstall($userId, $subject->registrationId, $subject->campaignId);
        }
        if ($subject->campaignId === null) {
            return [];
        }

        return $this->goals->specsForCampaign($userId, $subject->campaignId);
    }

    /**
     * Evaluate an install subject from its stored events (none, when the
     * intake calls this) — the install itself is the first event — inside a
     * transaction the CALLER holds: the intake and the pending-click settler
     * write the install row, its outcomes, the install conversion and the
     * notification outbox rows in one commit (plan §5.2 step 3). The caller
     * hands the returned `post` to finishCommitted() after its commit.
     *
     * Lock order: the caller's install row, then this subject's lock row,
     * then the click (inside the ledger writer) — the order every install
     * path takes.
     *
     * @return array{post: array{ledger: list<array<string, mixed>>, clicks: array<int, true>}, install_conversion_id: int|null, outcomes_written: int}
     */
    public function evaluateInstallInTransaction(int $userId, GoalSubject $subject): array
    {
        if ($subject->type !== GoalSubject::INSTALL) {
            throw new \InvalidArgumentException('evaluateInstallInTransaction() evaluates an install subject');
        }

        return $this->conn->joinTransaction(fn (): array => $this->evaluateInstallLocked($userId, $subject));
    }

    /**
     * evaluateInstallInTransaction()'s work, in the caller's transaction.
     *
     * @return array{post: array{ledger: list<array<string, mixed>>, clicks: array<int, true>},
     *               install_conversion_id: int|null, outcomes_written: int}
     */
    private function evaluateInstallLocked(int $userId, GoalSubject $subject): array
    {
        $now = $this->now();
        $post = ['ledger' => [], 'clicks' => []];
        $row = $this->lockSubject($userId, $subject, $now);
        $subject = $subject->withRebases(self::decodeRebases($row));
        $events = $this->loadEvents($subject);
        $specs = $this->specsFor($userId, $subject);
        $evaluation = GoalEvaluator::evaluateAll($specs, $subject, $events);
        $plan = $this->plan($userId, $subject, $evaluation->outcomes, null, false);
        $counts = $this->execute($userId, $subject, $plan, $events, SupersededReason::REPLAY, $now, $post);
        $this->replaceProgress($userId, $subject, $evaluation->state);

        $installConversion = null;
        foreach ($specs as $spec) {
            if ($spec->builtin !== MysqlGoalRepository::BUILTIN_INSTALL) {
                continue;
            }
            foreach ($this->goals->liveOutcomes($userId, ['subject_type' => $subject->type, 'subject_id' => $subject->id, 'goal_id' => $spec->goalId], 10) as $outcome) {
                if ($outcome['conversion_id'] !== null) {
                    $installConversion = (int) $outcome['conversion_id'];
                }
            }
        }

        return ['post' => $post, 'install_conversion_id' => $installConversion, 'outcomes_written' => $counts['written']];
    }

    // ─── Ingest ─────────────────────────────────────────────────────

    /**
     * Store a subject's events and evaluate them, in one transaction.
     *
     * An event id already stored with the same content is a duplicate
     * (answered, not re-evaluated); with different content it is refused
     * (EVENT_CONFLICT), and so is the whole batch. A subject holds at most
     * MAX_EVENTS_PER_SUBJECT events (EVENT_CAP).
     *
     * `outcomes` lists every outcome written (see OutcomeNotifier for the
     * shape and `kind`); `notifications` is what the notifier did with them
     * after the commit ([] without a notifier).
     *
     * $onStored, when given, runs inside the same transaction once at least
     * one new event has been stored, with the accepted event ids: a caller's
     * own bookkeeping about "this subject has events" then commits with the
     * events or not at all, never ahead of a batch the engine refuses.
     *
     * $matchedBy is how the request found the subject's click: each new
     * event is stored with it, and the ledger row of an outcome a click
     * subject's event reaches carries the method of that event, whenever
     * the row is written (a replay or a re-evaluation writes rows for
     * events stored earlier). An install's click is the one its signed
     * token named, so an install subject's rows are click_id whatever is
     * passed here.
     *
     * @param list<GoalEvent> $events
     * @param (callable(list<string>): void)|null $onStored
     * @param int|null $expectedCampaignId refuse a click event if its locked current campaign differs
     * @return array{accepted: list<string>, duplicates: list<string>, replayed: bool, outcomes_written: int, outcomes_retired: int, outcomes: list<array<string, mixed>>, notifications: list<array<string, mixed>>}
     */
    public function ingest(
        int $userId,
        GoalSubject $subject,
        array $events,
        MatchMethod $matchedBy,
        ?callable $onStored = null,
        ?int $expectedCampaignId = null,
    ): array {
        $visitor = $matchedBy === MatchMethod::VISITOR_ID;
        if ($expectedCampaignId !== null
            && ($subject->type !== GoalSubject::CLICK || $expectedCampaignId < ($visitor ? 0 : 1))) {
            throw new \InvalidArgumentException('Expected campaign requires a click subject and a valid campaign ID');
        }
        $events = array_map(static fn (GoalEvent $event): GoalEvent => $event->matchedBy($matchedBy), $events);
        $work = fn (): array => $this->ingestLocked($userId, $subject, $events, $onStored, $expectedCampaignId, $visitor);
        try {
            // Subjects new at the same moment deadlock on the indexes they share.
            $done = Connection::retryLockErrors(fn (): array => $this->conn->transaction($work));
        } catch (Throwable $failure) {
            // A refusing event whose batch failed (a conflict, the cap) rolled
            // its refusal back with it: the click's refusal is stored on its own.
            $refusing = array_filter($events, static fn (GoalEvent $event): bool => $event->consentWithheld);
            if ($refusing !== [] && $subject->clickId !== null) {
                ConsentRefusal::recordOnItsOwn($this->conn, $subject->clickId, $userId, $this->now());
            }
            throw $failure;
        }
        $result = $done['result'];
        $result['outcomes'] = $done['post']['notices'];
        $result['notifications'] = $this->afterCommit($userId, $subject, $done['post']);

        return $result;
    }

    /**
     * Store an isolated PurLink event inside the caller's click transaction.
     * The caller must resolve the signed route and subject in that transaction,
     * retry the whole transaction on a lock error, and call finishPurLinkIngest
     * only after commit. A failed event rolls the route and subject back too.
     *
     * @param list<GoalEvent> $events
     * @return array<string, mixed> opaque result for finishPurLinkIngest()
     */
    public function ingestPurLinkInTransaction(int $userId, GoalSubject $subject, array $events, MatchMethod $matchedBy): array
    {
        if ($subject->type !== GoalSubject::PURLINK) {
            throw new \InvalidArgumentException('A PurLink goal subject is required');
        }
        $events = array_map(static fn (GoalEvent $event): GoalEvent => $event->matchedBy($matchedBy), $events);
        return $this->conn->joinTransaction(function () use ($userId, $subject, $events): array {
            $done = $this->ingestLocked($userId, $subject, $events);
            $done['subject'] = $subject;
            return $done;
        });
    }

    /** Finish a committed ingest and run its notifications, never inside a transaction. */
    public function finishPurLinkIngest(int $userId, array $done): array
    {
        if ($this->conn->inTransaction() || !isset($done['subject'], $done['result'], $done['post'])
            || !$done['subject'] instanceof GoalSubject || $done['subject']->type !== GoalSubject::PURLINK) {
            throw new \LogicException('A committed PurLink ingest result is required');
        }
        // The event routed its click to the offer, whatever goal it reached.
        $done['post']['clicks'][(int) $done['subject']->clickId] = true;
        $result = $done['result'];
        $result['outcomes'] = $done['post']['notices'];
        $result['notifications'] = $this->afterCommit($userId, $done['subject'], $done['post']);
        return $result;
    }

    /**
     * @param list<GoalEvent> $events
     * @return array{result: array{accepted: list<string>, duplicates: list<string>, replayed: bool, outcomes_written: int, outcomes_retired: int}, post: array{ledger: list<array<string, mixed>>, clicks: array<int, true>, notices: list<array<string, mixed>>}}
     */
    private function ingestLocked(
        int $userId,
        GoalSubject $subject,
        array $events,
        ?callable $onStored = null,
        ?int $expectedCampaignId = null,
        bool $visitor = false,
    ): array {
        $now = $this->now();
        $post = ['ledger' => [], 'clicks' => [], 'notices' => []];
        $subject = $this->current($userId, $subject);
        // Check the locked visit, not the caller's earlier snapshot. An
        // unsigned historical PurLink may only credit its current campaign.
        if ($expectedCampaignId !== null && $subject->campaignId !== $expectedCampaignId) {
            throw new GoalEngineException('Click campaign no longer matches', GoalEngineException::NOT_FOUND);
        }
        if ($visitor && !(new WebEvents($this->conn))->allowsVisitorCapture($userId, (int) $subject->campaignId, true)) {
            throw new GoalEngineException('Visitor capture is disabled', GoalEngineException::NOT_FOUND);
        }
        $row = $this->lockSubject($userId, $subject, $now);
        $subject = $subject->withRebases(self::decodeRebases($row));

        // Duplicates and conflicts, within the batch and against the store.
        $byId = [];
        $duplicates = [];
        foreach ($events as $event) {
            if (isset($byId[$event->eventId])) {
                if ($byId[$event->eventId]->fingerprint() !== $event->fingerprint()) {
                    throw new GoalEngineException(
                        'Event id "' . $event->eventId . '" appears twice in the request with different content.',
                        GoalEngineException::EVENT_CONFLICT
                    );
                }
                $duplicates[] = $event->eventId;
                if ($event->consentWithheld) {
                    // A repeat that refuses tightens; nothing loosens.
                    $byId[$event->eventId] = $event;
                }
                continue;
            }
            $byId[$event->eventId] = $event;
        }
        $stored = $this->storedFingerprints($subject, array_keys($byId));
        $new = [];
        foreach ($byId as $id => $event) {
            $id = (string) $id;
            if (isset($stored[$id])) {
                // A time the intake's clock supplied is not part of what the
                // reporter said: a retry a second later is the same event,
                // so it is compared at the stored time.
                $compared = $event->clockedByServer ? $event->withOccurredAt($stored[$id]['occurred_at']) : $event;
                // Before server-only triggers, receipt hashes carried no API
                // marker. Preserve historical retries without upgrading their
                // eligibility. Browser events never carried trusted revenue.
                if ($stored[$id]['fingerprint'] !== $compared->fingerprint()
                    && (($compared->viaApi && !$stored[$id]['trusted'])
                        || $stored[$id]['fingerprint'] !== $compared->fingerprint(legacy: true))) {
                    throw new GoalEngineException(
                        'Event id "' . $id . '" was already recorded for this ' . $subject->type . ' with different content; '
                        . 'an event id names one event. Send a new event id for a different event.',
                        GoalEngineException::EVENT_CONFLICT
                    );
                }
                $duplicates[] = $id;
                if ($event->consentWithheld) {
                    $this->tightenStoredEvent($userId, $subject, $id);
                }
                if ($event->confirmedBy->authenticated()) {
                    $this->confirmStoredEvent($userId, $subject, $id, $event->confirmedBy);
                }
                continue;
            }
            $new[] = $event;
        }

        $result = ['accepted' => [], 'duplicates' => $duplicates, 'replayed' => false, 'outcomes_written' => 0, 'outcomes_retired' => 0];
        if ($new === []) {
            return ['result' => $result, 'post' => $post];
        }
        $count = (int) $row['event_count'];
        if ($count + count($new) > self::MAX_EVENTS_PER_SUBJECT) {
            throw new GoalEngineException(
                'This ' . $subject->type . ' already holds ' . $count . ' events; a subject holds at most '
                . self::MAX_EVENTS_PER_SUBJECT . ', so ' . count($new) . ' more cannot be recorded.',
                GoalEngineException::EVENT_CAP
            );
        }

        usort($new, [GoalEvent::class, 'compare']);
        foreach ($new as $event) {
            $this->insertEvent($userId, $subject, $event);
            $result['accepted'][] = $event->eventId;
        }
        if ($onStored !== null) {
            $onStored($result['accepted']);
        }

        $last = self::lastEvent($row);
        $replay = $last !== null && GoalEvent::compare($new[0], $last) < 0;
        $newest = $new[count($new) - 1];
        if ($last !== null && GoalEvent::compare($last, $newest) > 0) {
            $newest = $last;
        }

        $specs = $this->specsFor($userId, $subject);
        if ($count === 0 || $replay) {
            $all = $count === 0 ? $new : $this->loadEvents($subject);
            $evaluation = GoalEvaluator::evaluateAll($specs, $subject, $all);
            $plan = $this->plan($userId, $subject, $evaluation->outcomes, null, false);
            $counts = $this->execute($userId, $subject, $plan, $all, SupersededReason::REPLAY, $now, $post);
            $this->replaceProgress($userId, $subject, $evaluation->state);
            $result['replayed'] = $replay;
        } else {
            $state = $this->loadState($userId, $subject);
            $evaluation = GoalEvaluator::continueFrom($specs, $subject, $state, $new);
            $plan = ['keep' => [], 'write' => $evaluation->outcomes, 'retire' => []];
            $counts = $this->execute($userId, $subject, $plan, $new, SupersededReason::REPLAY, $now, $post);
            $this->upsertProgress($userId, $subject, $evaluation->state);
        }
        $result['outcomes_written'] = $counts['written'];
        $result['outcomes_retired'] = $counts['retired'];

        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_goal_subjects SET event_count = event_count + ?, last_effective_at = ?, last_received_at = ?, last_event_id = ?, updated_at = ?
             WHERE subject_type = ? AND subject_id = ?'
        );
        $this->conn->bind($stmt, 'iiisisi', [
            count($new), $newest->effectiveAt(), $newest->receivedAt, $newest->eventId, $now, $subject->type, $subject->id,
        ]);
        if ($this->conn->executeUpdate($stmt) !== 1) {
            throw new GoalEngineException('the goal subject row was not updated', GoalEngineException::INTEGRITY);
        }

        return ['result' => $result, 'post' => $post];
    }

    // ─── Re-evaluation ──────────────────────────────────────────────

    /**
     * Re-evaluate a goal's subjects under one of its versions (default: the
     * current one). With $apply false nothing is written and the answer is
     * the preview: per subject, the outcome rows that would be retired and
     * written and what happens to each retired row's ledger row. With $apply
     * true each subject is re-evaluated in its own transaction and rebased
     * onto the version, so later events and replays keep evaluating the
     * goal under it.
     *
     * Subjects of one type per call ($subjectType), in id order after
     * $after, at most $limit per call; `next_after` continues:
     * - click: the clicks that have events, on the campaigns the goal
     *   applies to (its own campaign and those that attach it);
     * - purlink: per-offer event streams for campaigns the goal applies to;
     * - install: the installs the goal applies to — every install of its
     *   registration (a registration goal), of the account (an account
     *   goal), or whose click is on a campaign it applies to.
     * The default is install for a registration or account goal and click
     * for a campaign goal. The built-in install goal has one version and is
     * never re-evaluated.
     *
     * Per subject, the goal is re-decided together with its dependents: the
     * goals of the subject's set whose `after` names it, directly or through
     * another dependent (any version's `after` counts). They are listed per
     * subject (`goals`) and in total (`goals` at the top), and their retired
     * and written outcomes are in the same `retire` / `write` lists and
     * totals, each naming its goal. Dependents never add subjects — a
     * dependent can only be affected where the goal itself is in the set, so
     * the subject selection and its cap ($limit, at most
     * MAX_SUBJECTS_PER_CALL) are the goal's own. A dependent's version the
     * evaluation cannot use at all (invalid_definition,
     * prerequisite_missing) is left exactly as it is: its outcomes and
     * progress are not re-decided by another goal's re-evaluation.
     *
     * @return array<string, mixed>
     */
    public function reevaluate(int $userId, int $goalId, ?int $version, bool $apply, int $limit = 100, int $after = 0, ?string $subjectType = null): array
    {
        $goal = $this->goals->find($userId, $goalId);
        if ($goal === null) {
            throw new GoalEngineException('Goal ' . $goalId . ' not found', GoalEngineException::NOT_FOUND);
        }
        if (($goal['builtin'] ?? null) !== null) {
            throw new GoalEngineException(
                'Goal ' . $goalId . ' is the built-in ' . (string) $goal['builtin'] . ' goal: it has one definition, so there is nothing to re-evaluate.',
                GoalEngineException::INVALID
            );
        }
        $scope = GoalScope::fromStored($goal['scope']);
        $subjectType ??= $scope === GoalScope::CAMPAIGN ? GoalSubject::CLICK : GoalSubject::INSTALL;
        if (!in_array($subjectType, [GoalSubject::CLICK, GoalSubject::INSTALL, GoalSubject::PURLINK], true)) {
            throw new GoalEngineException('subject_type must be click, install or purlink', GoalEngineException::INVALID, ['subject_type' => 'must be click, install or purlink']);
        }
        $version ??= (int) $goal['current_version'];
        $versionRow = $this->goals->version($goalId, $version);
        if ($versionRow === null) {
            throw new GoalEngineException(
                'Goal ' . $goalId . ' has no version ' . $version . '; it has versions 1 to ' . (int) $goal['current_version'] . '.',
                GoalEngineException::INVALID,
                ['version' => 'must be one of the goal\'s versions (1-' . (int) $goal['current_version'] . ')']
            );
        }
        try {
            GoalDefinition::fromJson($versionRow['definition'], $goalId);
        } catch (InvalidGoalDefinition $e) {
            throw new GoalEngineException(
                'Goal ' . $goalId . ' version ' . $version . ' is stored invalid and cannot be applied: ' . $e->getMessage(),
                GoalEngineException::INVALID
            );
        }
        $limit = max(1, min(self::MAX_SUBJECTS_PER_CALL, $limit));

        $campaigns = array_map(static fn (array $r): int => (int) $r['campaign_id'], $this->goals->campaignsForGoal($userId, $goalId));
        if (GoalScope::fromStored($goal['scope']) === GoalScope::CAMPAIGN) {
            $campaigns[] = (int) $goal['scope_id'];
        }
        $campaigns = array_values(array_unique($campaigns));
        // An account goal that counts on every campaign re-decides every
        // click and PurLink of the account, not only the campaigns that
        // name it by row.
        $everyCampaign = $scope === GoalScope::ACCOUNT && $goal['every_campaign_since'] !== null;
        $campaignFilter = static function (string $column) use ($campaigns, $everyCampaign): array {
            if ($everyCampaign) {
                return ['1 = 1', '', []];
            }

            return [$column . ' IN (' . implode(',', array_fill(0, count($campaigns), '?')) . ')', str_repeat('i', count($campaigns)), $campaigns];
        };
        $anyCampaign = $everyCampaign || $campaigns !== [];

        $page = null;
        if ($subjectType === GoalSubject::INSTALL) {
            // Installs join through their own registration, the account, or
            // the campaign of their click.
            $where = [];
            $types = '';
            $binds = [];
            if ($scope === GoalScope::REGISTRATION) {
                $where[] = 'i.registration_id = ?';
                $types .= 'i';
                $binds[] = (int) $goal['scope_id'];
            } elseif ($scope === GoalScope::ACCOUNT) {
                $where[] = '1 = 1';
            }
            if ($campaigns !== []) {
                $where[] = 'c.aff_campaign_id IN (' . implode(',', array_fill(0, count($campaigns), '?')) . ')';
                $types .= str_repeat('i', count($campaigns));
                array_push($binds, ...$campaigns);
            }
            if ($where !== []) {
                // The click's campaign is its latest visit's (isLatest() holds
                // for an install with no click); DISTINCT, as two visits in one
                // second are both latest.
                $page = function (int $from, int $to) use ($userId, $where, $types, $binds, $limit): array {
                    $stmt = $this->conn->prepareWrite(
                        "SELECT DISTINCT s.subject_id FROM 202_goal_subjects s
                         JOIN 202_app_installs i ON i.install_row_id = s.subject_id AND i.user_id = s.user_id
                         LEFT JOIN 202_clicks c ON c.click_id = i.click_id
                         WHERE s.subject_type = 'install' AND s.user_id = ? AND s.subject_id > ? AND s.subject_id <= ?
                           AND " . LatestVisit::isLatest('c') . ' AND (' . implode(' OR ', $where) . ')
                         ORDER BY s.subject_id LIMIT ?'
                    );
                    $this->conn->bind($stmt, 'iii' . $types . 'i', [$userId, $from, $to, ...$binds, $limit + 1]);

                    return $this->conn->fetchAll($stmt);
                };
            }
        } elseif ($subjectType === GoalSubject::PURLINK && $anyCampaign) {
            [$inCampaigns, $campaignTypes, $campaignBinds] = $campaignFilter('p.campaign_id');
            $binds = [...$campaignBinds, $limit + 1];
            $page = function (int $from, int $to) use ($userId, $inCampaigns, $campaignTypes, $binds): array {
                $stmt = $this->conn->prepareWrite(
                    "SELECT s.subject_id FROM 202_goal_subjects s
                     JOIN 202_purlink_goal_subjects p ON p.subject_id=s.subject_id AND p.user_id=s.user_id
                     WHERE s.subject_type='purlink' AND s.user_id=? AND s.subject_id>? AND s.subject_id<=?
                       AND s.event_count>0 AND $inCampaigns
                       AND EXISTS (SELECT 1 FROM 202_clicks c WHERE c.click_id=p.click_id AND c.user_id=p.user_id)
                     ORDER BY s.subject_id LIMIT ?"
                );
                $this->conn->bind($stmt, 'iii' . $campaignTypes . 'i', [$userId, $from, $to, ...$binds]);

                return $this->conn->fetchAll($stmt);
            };
        } elseif ($subjectType === GoalSubject::CLICK && $anyCampaign) {
            [$inCampaigns, $campaignTypes, $campaignBinds] = $campaignFilter('c.aff_campaign_id');
            $binds = [...$campaignBinds, $limit + 1];
            $page = function (int $from, int $to) use ($userId, $inCampaigns, $campaignTypes, $binds): array {
                $stmt = $this->conn->prepareWrite(
                    "SELECT DISTINCT s.subject_id FROM 202_goal_subjects s
                     JOIN 202_clicks c ON c.click_id = s.subject_id
                     WHERE s.subject_type = 'click' AND s.user_id = ? AND s.subject_id > ? AND s.subject_id <= ?
                       AND s.event_count > 0 AND $inCampaigns AND " . LatestVisit::isLatest('c') . '
                     ORDER BY s.subject_id LIMIT ?'
                );
                $this->conn->bind($stmt, 'iii' . $campaignTypes . 'i', [$userId, $from, $to, ...$binds]);

                return $this->conn->fetchAll($stmt);
            };
        }
        // A campaign's installs and offers are found by its index, in one read.
        $byCampaign = match ($subjectType) {
            GoalSubject::INSTALL => $scope === GoalScope::CAMPAIGN,
            GoalSubject::PURLINK => !$everyCampaign,
            default => false,
        };
        $rows = match (true) {
            $page === null => [],
            $byCampaign => $page($after, PHP_INT_MAX),
            default => $this->firstSubjects($userId, $subjectType, $after, $limit + 1, $page),
        };
        $subjectIds = array_map(static fn (array $r): int => (int) $r['subject_id'], $rows);
        $more = count($subjectIds) > $limit;
        $subjectIds = array_slice($subjectIds, 0, $limit);

        $subjects = [];
        foreach ($subjectIds as $subjectId) {
            $subject = match ($subjectType) {
                GoalSubject::INSTALL => $this->installSubject($userId, $subjectId),
                GoalSubject::PURLINK => (new PurLinkGoalSubjects($this->conn))->find($userId, $subjectId)
                    ?? throw new GoalEngineException('PurLink subject not found', GoalEngineException::NOT_FOUND),
                default => $this->clickSubject($userId, $subjectId),
            };
            if ($apply) {
                $work = fn (): array => $this->reevaluateLocked($userId, $subject, $goalId, $version);
                $done = Connection::retryLockErrors(fn (): array => $this->conn->transaction($work));
                $subjects[] = $done['summary'] + ['notifications' => $this->afterCommit($userId, $subject, $done['post'])];
            } else {
                $subjects[] = $this->reevaluationPlanFor($userId, $subject, $goalId, $version, null)['summary'];
            }
        }

        $reDecided = [];
        foreach ($subjects as $s) {
            foreach ($s['goals'] as $g) {
                $reDecided[$g] = $g;
            }
        }
        sort($reDecided);

        return [
            'goal_id' => $goalId,
            'version' => $version,
            'subject_type' => $subjectType,
            'applied' => $apply,
            'goals' => array_values($reDecided),
            'subjects' => $subjects,
            'totals' => [
                'subjects' => count($subjects),
                'retire' => array_sum(array_map(static fn (array $s): int => count($s['retire']), $subjects)),
                'write' => array_sum(array_map(static fn (array $s): int => count($s['write']), $subjects)),
                'ledger_superseded' => array_sum(array_map(static fn (array $s): int => count(array_filter($s['retire'], static fn (array $r): bool => $r['ledger'] === 'supersede')), $subjects)),
                'ledger_deleted' => array_sum(array_map(static fn (array $s): int => count(array_filter($s['retire'], static fn (array $r): bool => $r['ledger'] === 'delete')), $subjects)),
            ],
            'next_after' => $more && $subjectIds !== [] ? $subjectIds[count($subjectIds) - 1] : null,
        ];
    }

    /**
     * The first $want subjects after $after that $page finds, in id order. The
     * subjects are read a slice at a time, each four times as many as the one
     * before: in one statement over all of them, every page read the whole of
     * 202_clicks, or every install.
     *
     * @param \Closure(int, int): list<array<string, mixed>> $page the first matches after one id and up to another
     * @return list<array<string, mixed>>
     */
    private function firstSubjects(int $userId, string $subjectType, int $after, int $want, \Closure $page): array
    {
        $found = [];
        $slice = $want;
        do {
            $stmt = $this->conn->prepareWrite(
                'SELECT subject_id FROM 202_goal_subjects WHERE user_id = ? AND subject_type = ? AND subject_id > ?
                 ORDER BY subject_id LIMIT 1 OFFSET ?'
            );
            $this->conn->bind($stmt, 'isii', [$userId, $subjectType, $after, $slice - 1]);
            $end = $this->conn->fetchOne($stmt);
            $to = $end === null ? PHP_INT_MAX : (int) $end['subject_id'];
            array_push($found, ...$page($after, $to));
            $after = $to;
            $slice *= 4;
        } while ($end !== null && count($found) < $want);

        return array_slice($found, 0, $want);
    }

    /** @return array{summary: array<string, mixed>, post: array{ledger: list<array<string, mixed>>, clicks: array<int, true>, notices: list<array<string, mixed>>}} */
    private function reevaluateLocked(int $userId, GoalSubject $subject, int $goalId, int $version): array
    {
        $now = $this->now();
        $post = ['ledger' => [], 'clicks' => [], 'notices' => []];
        $subject = $this->current($userId, $subject);
        $row = $this->lockSubject($userId, $subject, $now);
        $rebases = self::decodeRebases($row);
        $rebases[$goalId] = $version;

        $planned = $this->reevaluationPlanFor($userId, $subject->withRebases($rebases), $goalId, $version, $row);
        $this->execute($userId, $planned['subject'], $planned['plan'], $planned['events'], SupersededReason::REEVALUATION, $now, $post);
        // Progress for exactly the goals whose outcomes were reconciled, so
        // the next in-order event continues from the outcomes left live.
        $this->replaceProgressOf($userId, $planned['subject'], $planned['state'], $planned['goals'], $planned['frozen']);

        $stmt = $this->conn->prepareWrite('UPDATE 202_goal_subjects SET rebases = ?, updated_at = ? WHERE subject_type = ? AND subject_id = ?');
        ksort($rebases);
        $this->conn->bind($stmt, 'sisi', [json_encode((object) $rebases, JSON_THROW_ON_ERROR), $now, $subject->type, $subject->id]);
        $this->conn->executeUpdate($stmt);

        return ['summary' => $planned['summary'], 'post' => $post];
    }

    /**
     * @param array<string, mixed>|null $lockedRow the subject row when the caller holds its lock
     * @return array{summary: array<string, mixed>, plan: array{keep: array<string, array<string, mixed>>, write: list<Outcome>, retire: list<array{0: array<string, mixed>, 1: string|null}>}, events: list<GoalEvent>, state: EvaluationState, subject: GoalSubject, goals: list<int>, frozen: array<string, true>}
     */
    private function reevaluationPlanFor(int $userId, GoalSubject $subject, int $goalId, int $version, ?array $lockedRow): array
    {
        if ($lockedRow === null) {
            // Preview: read the stored rebases without locking, and apply
            // this one, exactly as the apply path will.
            $stmt = $this->conn->prepareWrite('SELECT * FROM 202_goal_subjects WHERE subject_type = ? AND subject_id = ? LIMIT 1');
            $this->conn->bind($stmt, 'si', [$subject->type, $subject->id]);
            $rebases = self::decodeRebases($this->conn->fetchOne($stmt) ?? []);
            $rebases[$goalId] = $version;
            $subject = $subject->withRebases($rebases);
        }
        $events = $this->loadEvents($subject);
        $specs = $this->specsFor($userId, $subject);
        $evaluation = GoalEvaluator::evaluateAll($specs, $subject, $events);

        // The goal and every goal whose `after` chain leads to it: their
        // outcomes are all functions of the goal's, so they are re-decided
        // together or the dependents keep answers the goal no longer gives.
        $goals = self::withDependents($specs, $goalId);
        // A dependent's version the evaluation could not use at all is left
        // as it is (its outcomes and progress): it did not recompute them.
        $frozen = [];
        foreach ($evaluation->disabled as $d) {
            if ($d['goal_id'] !== $goalId && in_array($d['goal_id'], $goals, true)
                && in_array($d['reason'], ['invalid_definition', 'prerequisite_missing'], true)) {
                $frozen[$d['goal_id'] . ':' . $d['version']] = true;
            }
        }
        $recomputed = array_values(array_filter($evaluation->outcomes, static fn (Outcome $o): bool => in_array($o->goalId, $goals, true)));
        $plan = $this->plan($userId, $subject, $recomputed, $goals, true, [$goalId => $version], $lockedRow !== null, $frozen);

        $retire = [];
        foreach ($plan['retire'] as [$stored, $replacementKey]) {
            $replacement = $replacementKey !== null ? ($plan['keep'][$replacementKey] ?? null) : null;
            $replacementIsNew = $replacementKey !== null && $replacement === null;
            $ledger = null;
            if ($stored['conversion_id'] !== null) {
                $ledger = $replacementKey !== null && $subject->clickId !== null ? 'supersede' : 'delete';
            }
            $retire[] = [
                'outcome_id' => (int) $stored['outcome_id'],
                'goal_id' => (int) $stored['goal_id'],
                'version' => (int) $stored['goal_version'],
                'n' => (int) $stored['n'],
                'event_id' => (string) $stored['event_id'],
                'conversion_id' => $stored['conversion_id'] !== null ? (int) $stored['conversion_id'] : null,
                'replaced_by' => $replacementKey === null ? null : ($replacementIsNew ? 'new' : (int) $replacement['outcome_id']),
                'ledger' => $ledger,
            ];
        }

        return [
            'summary' => [
                'subject_type' => $subject->type,
                'subject_id' => $subject->id,
                'goals' => $goals,
                'retire' => $retire,
                'write' => array_map(static fn (Outcome $o): array => $o->toArray(), $plan['write']),
                'unchanged' => count($plan['keep']),
            ],
            'plan' => $plan,
            'events' => $events,
            'state' => $evaluation->state,
            'subject' => $subject,
            'goals' => $goals,
            'frozen' => $frozen,
        ];
    }

    /**
     * A goal and its dependents in a goal set: every goal whose `after`, in
     * any of its versions, names the goal or another dependent. Ascending
     * goal ids. A version that does not parse names nothing (the evaluator
     * disables it); a cycle terminates because each goal is visited once.
     *
     * @param list<GoalSpec> $specs
     * @return list<int>
     */
    public static function withDependents(array $specs, int $goalId): array
    {
        $dependents = [];
        foreach ($specs as $spec) {
            foreach ($spec->versions as $v) {
                try {
                    $def = GoalDefinition::parse($v['definition'], $spec->goalId);
                } catch (InvalidGoalDefinition) {
                    continue;
                }
                foreach ($def->after as $prereq) {
                    $dependents[$prereq][$spec->goalId] = true;
                }
            }
        }
        $found = [$goalId => true];
        $queue = [$goalId];
        while ($queue !== []) {
            $next = array_shift($queue);
            foreach (array_keys($dependents[$next] ?? []) as $dependent) {
                if (!isset($found[$dependent])) {
                    $found[$dependent] = true;
                    $queue[] = $dependent;
                }
            }
        }
        $out = array_keys($found);
        sort($out);

        return $out;
    }

    // ─── Reconciliation ─────────────────────────────────────────────

    /**
     * Compare a recomputed set of outcomes with the stored live ones.
     *
     * - A recomputed outcome whose (goal, version, n) is stored with the same
     *   event, time and eligibility is kept.
     * - One stored with a different event is written anew, and the stored
     *   row is retired with the new one as its replacement.
     * - With $retireUnmatched (re-evaluation), every other stored row of the
     *   goals is retired too, replaced by the recomputed outcome with the
     *   same goal and n — at the goal's target version where it has one.
     * - Stored rows of a $frozen goal version are neither kept nor retired:
     *   the evaluation could not recompute them.
     *
     * @param list<Outcome> $recomputed
     * @param list<int>|null $onlyGoals the goals reconciled (null: all)
     * @param array<int, int> $targetVersions goal id => the version it was rebased onto
     * @param array<string, true> $frozen "goal:version" => true
     * @return array{keep: array<string, array<string, mixed>>, write: list<Outcome>, retire: list<array{0: array<string, mixed>, 1: string|null}>}
     */
    private function plan(
        int $userId,
        GoalSubject $subject,
        array $recomputed,
        ?array $onlyGoals,
        bool $retireUnmatched,
        array $targetVersions = [],
        bool $lock = true,
        array $frozen = [],
    ): array {
        $filters = ['subject_type' => $subject->type, 'subject_id' => $subject->id];
        if ($onlyGoals !== null) {
            if ($onlyGoals === []) {
                throw new \LogicException('a reconciliation of no goals');
            }
            $filters['goal_ids'] = $onlyGoals;
        }
        $stored = [];
        foreach ($this->allLiveOutcomes($userId, $subject, $filters, $lock) as $row) {
            if (isset($frozen[$row['goal_id'] . ':' . $row['goal_version']])) {
                continue;
            }
            $key = $row['goal_id'] . ':' . $row['goal_version'] . ':' . $row['n'];
            if (isset($stored[$key])) {
                throw new GoalEngineException(
                    'outcomes ' . $stored[$key]['outcome_id'] . ' and ' . $row['outcome_id'] . ' are both live for goal '
                    . $row['goal_id'] . ' version ' . $row['goal_version'] . ' n ' . $row['n'] . ' of ' . $subject->type . ' ' . $subject->id,
                    GoalEngineException::INTEGRITY
                );
            }
            $stored[$key] = $row;
        }

        $keep = [];
        $write = [];
        $retire = [];
        $recomputedKeys = [];
        foreach ($recomputed as $o) {
            $key = $o->goalId . ':' . $o->version . ':' . $o->n;
            $recomputedKeys[$key] = $o;
            $s = $stored[$key] ?? null;
            if ($s !== null
                && (string) $s['event_id'] === $o->eventId
                && (int) $s['reached_at'] === $o->reachedAt
                && ($s['ineligible_reason'] ?? null) === $o->ineligibleReason) {
                $keep[$key] = $s;
                continue;
            }
            $write[] = $o;
            if ($s !== null) {
                $retire[] = [$s, $key];
                unset($stored[$key]);
            }
        }

        if ($retireUnmatched) {
            foreach ($stored as $key => $s) {
                if (isset($keep[$key])) {
                    continue;
                }
                $replacement = null;
                $n = (int) $s['n'];
                $goal = (int) $s['goal_id'];
                $targetVersion = $targetVersions[$goal] ?? null;
                if ($targetVersion !== null && isset($recomputedKeys[$goal . ':' . $targetVersion . ':' . $n])) {
                    $replacement = $goal . ':' . $targetVersion . ':' . $n;
                } else {
                    foreach ($recomputedKeys as $rk => $o) {
                        if ($o->goalId === $goal && $o->n === $n) {
                            $replacement = $rk;
                        }
                    }
                }
                $retire[] = [$s, $replacement];
            }
        }

        return ['keep' => $keep, 'write' => $write, 'retire' => $retire];
    }

    /**
     * Carry out a plan: write the new outcomes (and their ledger rows), then
     * retire the replaced ones (and supersede or delete theirs).
     *
     * @param array{keep: array<string, array<string, mixed>>, write: list<Outcome>, retire: list<array{0: array<string, mixed>, 1: string|null}>} $plan
     * Each written outcome is also noted in $post['notices'] with the
     * notification decision (OutcomeNotifier), made once the retirements
     * have run, from what the notification outbox then holds. A traffic
     * source hears about an outcome once (plan §5.8, §5.10):
     * - a written outcome that takes the place of a retired one (same goal,
     *   version and n) is announced only if the retired one never was —
     *   its pending postback is cancelled and the replacement's goes out
     *   instead; one that went out cannot be recalled, so the replacement's
     *   is cancelled and a correction recorded (onReplaced());
     * - a written outcome whose reaching event reached the same goal in an
     *   outcome this plan retires is withheld when that one was announced: a
     *   replay that shifts n moves an already-announced event to a new n ($5,
     *   $10 and a late $1 become $1, $5, $10), and announcing the "new" third
     *   outcome would tell the network about the $10 a second time;
     * - a written outcome for an n that any earlier row of the goal — retired
     *   rows and every version included — was announced for is withheld
     *   where that one was heard and recorded as a correction (plan §5.7
     *   (2): at the third step of a funnel whose prerequisite matched,
     *   stopped matching and matched again, the prerequisite's new version
     *   would otherwise be announced twice). These two are one call,
     *   onAnnouncedBefore();
     * - a revived outcome keeps its conversion and is never announced again:
     *   the outbox cancels its unsent retraction, or records a correction
     *   where the retraction went out (onRevived(), plan §5.7 (1)); a
     *   duplicate ledger row is never announced again either.
     *
     * @param list<GoalEvent> $events
     * @param array{ledger: list<array<string, mixed>>, clicks: array<int, true>, notices: list<array<string, mixed>>} $post
     * @return array{written: int, retired: int}
     */
    private function execute(int $userId, GoalSubject $subject, array $plan, array $events, SupersededReason $reason, int $now, array &$post): array
    {
        $eventsById = [];
        foreach ($events as $event) {
            $eventsById[$event->eventId] = $event;
        }
        $terms = $subject->campaignId !== null ? $this->goals->campaignTerms($subject->campaignId, $userId) : [];

        $ids = [];
        foreach ($plan['keep'] as $key => $row) {
            $ids[$key] = ['outcome_id' => (int) $row['outcome_id'], 'conversion_id' => $row['conversion_id'] !== null ? (int) $row['conversion_id'] : null];
        }
        // The outcomes written in place of a retired one, and the ledger
        // rows of retired outcomes by (goal, reaching event): a traffic
        // source may already have been told about them.
        $replacing = [];
        $retiredEvents = [];
        // The fast-goal decision (FastGoalPolicy) of each (goal, reaching
        // event) a retired row carries: an outcome written in its place with
        // the same event keeps it (valuation()'s $decided), so a
        // re-evaluation or a replay neither releases a held outcome nor
        // holds a paid one under a policy changed since. The latest row
        // decides when there are several.
        $decidedFor = [];
        foreach ($plan['retire'] as [$stored, $replacementKey]) {
            if ($replacementKey !== null) {
                $replacing[$replacementKey] = true;
            }
            $decidedKey = (int) $stored['goal_id'] . "\0" . (string) $stored['event_id'];
            if (!isset($decidedFor[$decidedKey]) || (int) $stored['outcome_id'] > (int) $decidedFor[$decidedKey]['outcome_id']) {
                $decidedFor[$decidedKey] = $stored;
            }
            $retiredEvents[(int) $stored['goal_id'] . "\0" . (string) $stored['event_id']][] = $stored['conversion_id'] !== null ? (int) $stored['conversion_id'] : null;
        }
        $writtenAll = [];
        foreach ($plan['write'] as $o) {
            $event = $eventsById[$o->eventId] ?? null;
            if ($event === null && $o->eventId !== GoalEvent::INSTALL_EVENT_ID) {
                // The reaching event is stored but was not handed in: load it.
                $event = $this->loadEvent($subject, $o->eventId);
            }
            $key = $o->goalId . ':' . $o->version . ':' . $o->n;
            $term = $terms[$o->goalId] ?? null;
            $written = $this->writeOutcome($userId, $subject, $o, $term, $event, $now, $post, $decidedFor[$o->goalId . "\0" . $o->eventId] ?? null);
            $ids[$key] = ['outcome_id' => $written['outcome_id'], 'conversion_id' => $written['conversion_id']];
            $writtenAll[] = [$o, $written, $key];
        }

        $ledger = new MysqlConversionLedger($this->conn);
        foreach ($plan['retire'] as [$stored, $replacementKey]) {
            $replacement = $replacementKey !== null ? ($ids[$replacementKey] ?? null) : null;
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_goal_outcomes SET superseded_by = ?, superseded_reason = ?, superseded_at = ?
                 WHERE outcome_id = ? AND superseded_at IS NULL'
            );
            $this->conn->bind($stmt, 'isii', [$replacement['outcome_id'] ?? null, $reason->value, $now, (int) $stored['outcome_id']]);
            if ($this->conn->executeUpdate($stmt) !== 1) {
                throw new GoalEngineException('outcome ' . (int) $stored['outcome_id'] . ' could not be retired', GoalEngineException::INTEGRITY);
            }
            if ($stored['conversion_id'] === null) {
                continue;
            }
            $convId = (int) $stored['conversion_id'];
            // The traffic source hears about an outcome once (plan §5.5):
            // what has not gone out is cancelled, what has is recorded as
            // a correction or retraction that cannot be recalled.
            $this->outbox->onReplaced($userId, $convId, $replacement['conversion_id'] ?? null);
            if ($replacement !== null && $replacement['conversion_id'] !== null) {
                $ledger->supersedeGoalRow($convId, $replacement['conversion_id'], $reason);
                if ($subject->clickId !== null) {
                    $post['clicks'][$subject->clickId] = true;
                }
            } elseif ($reason === SupersededReason::REPLAY) {
                $ledger->supersedeGoalRow($convId, null, $reason);
                if ($subject->clickId !== null) {
                    $post['clicks'][$subject->clickId] = true;
                }
            } else {
                // Retired with nothing in its place: a row cannot be
                // superseded by a row that does not exist, so it is deleted
                // (recomputing the click under its lock), marked with the
                // reason so a later revival knows the engine deleted it.
                $clickId = $this->conversions->retireGoalRowInTransaction($convId, $userId, $reason);
                if ($clickId !== null) {
                    $post['clicks'][$clickId] = true;
                }
            }
        }

        // A refund reported before its sale is taken off it now that every
        // goal the sale reached has its row.
        if ($subject->clickId !== null) {
            foreach ($writtenAll as [, $written]) {
                if ($written['conversion_new'] && $written['payable'] && $written['transaction_id'] !== null) {
                    $this->conversions->settleEarlyRefundsInTransaction($userId, $subject->clickId, $written['transaction_id']);
                }
            }
        }

        // Run after the retirements, so the outbox sees what onReplaced()
        // just recorded and does not record it twice. What a network may
        // have heard for a new row (plan §5.7 (2)): every other row of its
        // (subject, goal, n) — retired ones and every version included, not
        // only the one this plan retires — and the retired rows its event
        // had reached the goal in (a replay that shifted n).
        foreach ($writtenAll as [$o, $written, $key]) {
            $prior = $retiredEvents[$o->goalId . "\0" . $o->eventId] ?? [];
            $history = [];
            if ($written['conversion_id'] !== null && $written['conversion_new']) {
                $history = $this->rowsForN($userId, $subject, $o, $written['conversion_id']);
                $priorConvs = array_values(array_unique(array_merge(
                    array_filter($prior, static fn (?int $c): bool => $c !== null && $c !== $written['conversion_id']),
                    array_keys($history)
                )));
                if ($priorConvs !== []) {
                    $this->outbox->onAnnouncedBefore($userId, $written['conversion_id'], $priorConvs);
                }
            }
            // Without a record in the outbox (browser pixels only), the
            // structural answer: it follows a retired row, its event moved,
            // or an earlier row for its n was payable and may have been sent.
            $follows = isset($replacing[$key]) || $prior !== [] || in_array(true, $history, true);
            $post['notices'][] = $this->notice($o, $written, $subject, $follows);
        }

        return ['written' => count($plan['write']), 'retired' => count($plan['retire'])];
    }

    /**
     * Write one outcome row and, when the subject has a click, its ledger row.
     *
     * @param array<string, mixed>|null $term the campaign_goals row for this goal
     * @param array{ledger: list<array<string, mixed>>, clicks: array<int, true>, notices: list<array<string, mixed>>} $post
     * @return array{outcome_id: int, conversion_id: int|null, revived: bool, conversion_new: bool, payable: bool, amount_units: int|null, transaction_id: string|null, dedupe_key: string|null, notify: bool}
     */
    private function writeOutcome(int $userId, GoalSubject $subject, Outcome $o, ?array $term, ?GoalEvent $event, int $now, array &$post, ?array $decided = null): array
    {
        // A retired row for exactly this outcome is revived rather than
        // duplicated: the UNIQUE key names the event, and a re-evaluation
        // can return to an outcome an earlier one retired.
        // Locked only when it is there: a locking read of a row that is not
        // locks the gap other subjects' outcomes go into, and two such
        // writers deadlock (CLAUDE.md #36).
        $existing = null;
        foreach (['', ' FOR UPDATE'] as $lock) {
            $find = $this->conn->prepareWrite(
                'SELECT outcome_id, conversion_id, superseded_at, payable, too_fast, value_note FROM 202_goal_outcomes
                 WHERE subject_type = ? AND subject_id = ? AND goal_id = ? AND goal_version = ? AND n = ? AND event_id = ? LIMIT 1' . $lock
            );
            $this->conn->bind($find, 'siiiis', [$subject->type, $subject->id, $o->goalId, $o->version, $o->n, $o->eventId]);
            $existing = $this->conn->fetchOne($find);
            if ($existing === null) {
                break;
            }
        }
        // A revived row keeps its own fast-goal decision; a new row takes
        // the one of the retired row it replaces, when it has one.
        $v = $this->valuation($userId, $subject, $o, $term, $event, $existing ?? $decided);
        $payable = $v['payable'];
        $amountUnits = $v['units'];
        $notify = $v['notify'];
        if ($existing !== null) {
            if ($existing['superseded_at'] === null) {
                throw new GoalEngineException(
                    'outcome ' . (int) $existing['outcome_id'] . ' is live but was not matched by the reconciliation',
                    GoalEngineException::INTEGRITY
                );
            }
            $outcomeId = (int) $existing['outcome_id'];
            $revive = $this->conn->prepareWrite(
                'UPDATE 202_goal_outcomes SET superseded_by = NULL, superseded_reason = NULL, superseded_at = NULL
                 WHERE outcome_id = ? AND superseded_at IS NOT NULL'
            );
            $this->conn->bind($revive, 'i', [$outcomeId]);
            if ($this->conn->executeUpdate($revive) !== 1) {
                throw new GoalEngineException('outcome ' . $outcomeId . ' could not be revived', GoalEngineException::INTEGRITY);
            }
            // Its ledger row comes back the way it went: a superseded row is
            // un-superseded, one the engine deleted (a retirement with no
            // replacement) is undeleted, and one an operator deleted stays
            // deleted. A row that is not this outcome's is refused.
            $convId = $existing['conversion_id'] !== null ? (int) $existing['conversion_id'] : null;
            $conversionNew = false;
            $dedupeKey = null;
            // What the row says it is, unless a restatement below rewrites
            // it: the answer reports the row as stored, never a fresh
            // valuation the row does not carry. A row stored unpayable
            // notifies nothing (notice() queues `reached` only for a
            // payable one, and a revived outcome is never announced again).
            $payable = (int) $existing['payable'] === 1;
            $notify = $payable && $v['notify'];
            if ($convId !== null && $subject->clickId !== null) {
                try {
                    $changed = $this->conversions->reviveGoalRowInTransaction(
                        $convId,
                        $userId,
                        $subject->clickId,
                        self::dedupeKeyFor($o, $v['install'], $subject)
                    );
                } catch (LedgerIntegrityException $e) {
                    throw new GoalEngineException(
                        'outcome ' . $outcomeId . ' cannot be revived: ' . $e->getMessage(),
                        GoalEngineException::INTEGRITY,
                        [],
                        $e
                    );
                }
                if ($changed !== null) {
                    $post['clicks'][$changed] = true;
                    // The row counts again under its own conv_id (plan §5.7
                    // (1)): the outbox never re-announces it, and settles a
                    // retraction its retirement queued. A row left deleted
                    // (an operator's) stays retracted.
                    $this->outbox->onRevived($userId, $convId);
                }
            } elseif ($convId !== null || $subject->clickId !== null) {
                // The subject's credit changed while this outcome was retired
                // (an install's trust, under a live registration policy —
                // recreditInstallInTransaction()): revived, it is bound the
                // way the subject is now. Retired with a ledger row and
                // revived without a click, the row stays retired as its
                // retirement left it (the outbox heard then); retired without
                // one and revived with a click, it gains the row a first
                // write would have made.
                if ($convId !== null) {
                    $convId = null;
                } else {
                    [$convId, $conversionNew, $dedupeKey] = $this->attachLedgerRow($userId, $subject, $o, $event, $v, $outcomeId, $post);
                }
                $this->restate($outcomeId, $subject, $v, $convId);
                $payable = $v['payable'];
                $notify = $v['notify'];
            }

            return [
                'outcome_id' => $outcomeId, 'conversion_id' => $convId, 'revived' => true, 'conversion_new' => $conversionNew,
                'payable' => $payable, 'amount_units' => $amountUnits, 'transaction_id' => $event?->transactionId, 'dedupe_key' => $dedupeKey, 'notify' => $notify,
            ];
        }

        $insert = $this->conn->prepareWrite(
            'INSERT INTO 202_goal_outcomes
                (user_id, subject_type, subject_id, goal_id, goal_version, n, event_id, reached_at, value, value_source,
                 value_note, ineligible_reason, payable, too_fast, campaign_id, app_registration_id, conversion_id, superseded_by, superseded_reason, superseded_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, NULL, NULL, ?)'
        );
        $this->conn->bind($insert, 'isiiiisissssiiiii', [
            $userId, $subject->type, $subject->id, $o->goalId, $o->version, $o->n, $o->eventId, $o->reachedAt,
            $amountUnits === null ? null : Amount::fromUnits($amountUnits),
            $v['source'], $v['note'], $o->ineligibleReason, $payable ? 1 : 0, $v['too_fast'] ? 1 : 0, $subject->campaignId, $subject->registrationId, $now,
        ]);
        $outcomeId = $this->conn->executeInsert($insert);
        if ($outcomeId <= 0) {
            throw new GoalEngineException('the outcome insert returned no id', GoalEngineException::INTEGRITY);
        }

        $convId = null;
        $conversionNew = false;
        $dedupeKey = null;
        if ($subject->clickId !== null) {
            // Written in place of a retired row for the same goal and event (a
            // re-evaluation, a replay), it credits the visit that row did, not
            // the click's latest now: what a later visit did is not this sale's.
            // Reporting reads it (the row's click_time: an offline file's click
            // time, the click-age checks); consent does not, a refusal holds
            // for every visit of the click (ConsentRefusal).
            $credited = $decided !== null && $decided['conversion_id'] !== null
                ? $this->creditedVisit($userId, (int) $decided['conversion_id'])
                : null;
            [$convId, $conversionNew, $dedupeKey] = $this->recordLedgerRow(
                $userId,
                $subject,
                $o,
                $event,
                $v,
                $outcomeId,
                $post,
                $credited
            );
        }

        return [
            'outcome_id' => $outcomeId, 'conversion_id' => $convId, 'revived' => false, 'conversion_new' => $conversionNew,
            'payable' => $payable, 'amount_units' => $amountUnits, 'transaction_id' => $event?->transactionId, 'dedupe_key' => $dedupeKey, 'notify' => $notify,
        ];
    }

    /**
     * What an outcome is worth on this subject, and whether it pays and
     * notifies: the install goal by its campaign's install terms, any other
     * goal by the campaign's term for it (none without a click).
     *
     * The fast-goal decision (FastGoalPolicy) is made once, when an outcome
     * of its (goal, reaching event) is first written. $decided is the stored
     * outcome row that decision was made on — the row being restated, given
     * its ledger row or revived, or the retired row a re-evaluation replaces
     * with the same reaching event — and when it is given, its `too_fast`
     * and whether it was held (FastGoalPolicy::decidedOn()) stand, whatever the
     * registration's policy says now: a held outcome stays held, and one
     * that was paid under `count` is not held by a later switch to `hold`.
     *
     * @param int $userId the subject's account: only its own campaign's terms
     *        pay (a click can name another account's campaign, 229df10)
     * @param array<string, mixed>|null $term
     * @param array<string, mixed>|null $decided the stored outcome row whose fast-goal decision stands
     * @return array{payable: bool, units: int|null, source: string, note: string|null, notify: bool, install: bool, name: string, too_fast: bool}
     */
    private function valuation(int $userId, GoalSubject $subject, Outcome $o, ?array $term, ?GoalEvent $event, ?array $decided = null): array
    {
        $meta = $this->goalMeta($o->goalId);
        $isInstallGoal = $meta['builtin'] === MysqlGoalRepository::BUILTIN_INSTALL;
        $notify = $term !== null && (int) $term['notify_traffic_source'] === 1;
        if ($isInstallGoal) {
            $campaignTerms = $subject->campaignId !== null ? $this->goals->campaignTerms($subject->campaignId, $userId) : [];
            $defaultPayout = $subject->campaignId !== null
                ? (new MysqlConversionLedger($this->conn))->campaignTerms($subject->campaignId, $userId)['default_payout']
                : '0';
            [$payable, $amountUnits, $source, $note] = self::installPayability($o, $subject->campaignId, $campaignTerms, $term, $defaultPayout);
            // A campaign that lists no goals pays on install and notifies by
            // default, like a payable goal attached with no options.
            $notify = $term !== null ? (int) $term['notify_traffic_source'] === 1 : $campaignTerms === [];
        } else {
            [$payable, $amountUnits, $source, $note] = self::payability($o, $term, $event);
        }

        // Reached implausibly soon after the install (FastGoalPolicy): always
        // flagged, and under `hold` neither paid nor sent, and marked held
        // (value_note) so every later restatement of it knows. An install
        // subject that carries no policy is judged under the trusting-least
        // one; an outcome decided before keeps that decision.
        $tooFast = false;
        $held = false;
        if ($decided !== null) {
            [$tooFast, $held] = FastGoalPolicy::decidedOn($decided);
        } elseif ($subject->type === GoalSubject::INSTALL && $subject->installAt !== null) {
            $fast = $subject->fastGoals ?? FastGoalPolicy::unreadable();
            $tooFast = $fast->tooFast($o, $subject->installAt);
            $held = $tooFast && $fast->hold;
        }
        if ($held) {
            $payable = false;
            $notify = false;
            $note = FastGoalPolicy::HELD_NOTE;
        }
        // No ad platform is told of a conversion whose click was inferred.
        if ($event?->matchMethod->isInferred() === true) {
            $notify = false;
        }

        return [
            'payable' => $payable, 'units' => $amountUnits, 'source' => $source, 'note' => $note,
            'notify' => $notify, 'install' => $isInstallGoal, 'name' => $meta['name'], 'too_fast' => $tooFast,
        ];
    }

    /**
     * What $event would be paid as the only event of a new click on the
     * campaign: the units of each payable outcome it reaches on its own.
     * Stores nothing. For an event whose click may not be looked for
     * (Prosper202\Conversion\RefusedSales): a goal that needs an earlier
     * event, or more than one, is not reached.
     *
     * @return array{outcomes: int, paid: list<int>}
     */
    public function paidByItself(int $userId, int $campaignId, GoalEvent $event): array
    {
        // The id is only ever compared: nothing of a click is read.
        $subject = new GoalSubject(GoalSubject::CLICK, 1, $event->occurredAt, null, campaignId: $campaignId);
        $terms = $this->goals->campaignTerms($campaignId, $userId);
        $outcomes = GoalEvaluator::evaluateAll($this->goals->specsForCampaign($userId, $campaignId), $subject, [$event])->outcomes;
        $paid = [];
        foreach ($outcomes as $outcome) {
            $value = $this->valuation($userId, $subject, $outcome, $terms[$outcome->goalId] ?? null, $event);
            if ($value['payable']) {
                $paid[] = (int) $value['units'];
            }
        }

        return ['outcomes' => count($outcomes), 'paid' => $paid];
    }

    private static function dedupeKeyFor(Outcome $o, bool $isInstallGoal, GoalSubject $subject): string
    {
        if ($isInstallGoal) {
            return DedupeKey::install();
        }
        return $subject->type === GoalSubject::PURLINK
            ? DedupeKey::purLinkGoal($subject->id, $o->goalId, $o->version, $o->n, $o->eventId)
            : DedupeKey::goal($o->goalId, $o->version, $o->n, $o->eventId);
    }

    /**
     * Write an outcome's ledger row on the subject's click, link it, and
     * queue its notification — the first write of the row.
     *
     * @param array{payable: bool, units: int|null, source: string, note: string|null, notify: bool, install: bool, name: string, too_fast: bool} $v
     * @param array{ledger: list<array<string, mixed>>, clicks: array<int, true>, notices: list<array<string, mixed>>} $post
     * @return array{0: int, 1: bool, 2: string|null} the conversion id, whether the row is new, and its dedupe key
     */
    private function recordLedgerRow(
        int $userId,
        GoalSubject $subject,
        Outcome $o,
        ?GoalEvent $event,
        array $v,
        int $outcomeId,
        array &$post,
        ?int $creditedVisit = null
    ): array {
        if ($subject->clickId === null) {
            throw new \LogicException('a ledger row is written only on a click');
        }
        $payable = $v['payable'];
        $amountUnits = $v['units'];
        $isInstallGoal = $v['install'];
        // The click an install subject's row goes on is the one its signed
        // token named; a click subject's is found as the event that reached
        // the outcome was (ingest()).
        $matchedBy = $subject->type === GoalSubject::INSTALL ? MatchMethod::CLICK_ID : ($event?->matchMethod ?? MatchMethod::UNKNOWN);
        $data = [
            'click_id' => $subject->clickId,
            'source' => ConversionSource::GOAL->value,
            'source_ref' => \Prosper202\Conversion\Ledger\SourceRef::goal($o->goalId, $o->version),
            'event_name' => $event?->name,
            // A fixed campaign payout can be positive even on a free order.
            'goal_paid_revenue' => $event?->viaApi === true && $event->revenueTrusted
                && $event->revenue !== null && Amount::toUnits($event->revenue) > 0,
            'payable' => $payable,
            'payout' => Amount::fromUnits($payable ? (int) $amountUnits : ($amountUnits ?? 0)),
            'payout_defaulted' => $v['source'] === 'campaign_default',
            'dedupe_key' => self::dedupeKeyFor($o, false, $subject),
            'conv_time' => $o->reachedAt,
            // A tracked outcome is not a sale: no revenue event, no bridge.
            'skip_ltv' => !$payable,
            'skip_bridge' => !$payable,
        ];
        if ($subject->type === GoalSubject::PURLINK) {
            // The click may already have converted under another offer; the
            // subject's signed route, not its current visit, owns this row.
            $data['campaign_id'] = $subject->campaignId;
        }
        if ($isInstallGoal) {
            // The install conversion itself (plan §5.2 step 5): one per
            // click by its key, pixel_type 4, at Google's install time.
            $data['source'] = ConversionSource::APP_INSTALL->value;
            $data['source_ref'] = 'install:' . $subject->id;
            $data['event_name'] = 'install';
            $data['dedupe_key'] = DedupeKey::install();
            $data['pixel_type'] = 4;
        }
        if ($event?->transactionId !== null) {
            $data['transaction_id'] = $event->transactionId;
        }
        if ($creditedVisit !== null) {
            $data['click_time'] = $creditedVisit;
        }
        if ($event?->consentWithheld === true) {
            // The request that reported the reaching event refused consent, as
            // stored with the event: the row is never sent to a destination.
            $data['consent_withheld'] = true;
        }
        if ($event !== null) {
            $data['confirmed_by'] = $event->confirmedBy;
        }
        $recorded = $this->conversions->recordInTransaction($userId, $data, $matchedBy);
        if (!$recorded['clickFound']) {
            throw new GoalEngineException('click ' . $subject->clickId . ' is gone; its outcome cannot be recorded', GoalEngineException::INTEGRITY);
        }
        $convId = (int) $recorded['convId'];
        if ($convId <= 0) {
            throw new GoalEngineException('the ledger returned no conversion for outcome ' . $outcomeId, GoalEngineException::INTEGRITY);
        }
        $conversionNew = false;
        if (!$recorded['duplicate']) {
            $post['ledger'][] = $recorded;
            $conversionNew = true;
        } elseif ($isInstallGoal) {
            // Another install already holds this click's install row: the
            // intake classifies that as duplicate_click under the click
            // lock, so reaching here means two writers disagreed.
            throw new GoalEngineException('click ' . $subject->clickId . ' already has an install conversion (' . $convId . ')', GoalEngineException::INTEGRITY);
        }
        $dedupeKey = isset($recorded['dedupeKey']) ? (string) $recorded['dedupeKey'] : null;
        $link = $this->conn->prepareWrite('UPDATE 202_goal_outcomes SET conversion_id = ? WHERE outcome_id = ?');
        $this->conn->bind($link, 'ii', [$convId, $outcomeId]);
        $this->conn->executeUpdate($link);

        // Every subject with a click — a web click (PR 4b) or an app
        // install (PR 5) — announces through the outbox, in this
        // transaction. execute() then decides whether a replay's rows
        // stand (onReplaced, onAnnouncedBefore).
        if (!$recorded['duplicate'] && $payable && $v['notify']) {
            $this->outbox->queueReached(
                $userId,
                $convId,
                $subject->clickId,
                $isInstallGoal ? 'install' : $v['name'],
                Amount::fromUnits((int) $amountUnits),
                (string) ($recorded['dedupeKey'] ?? $data['dedupe_key']),
                $event?->transactionId,
                $o->goalId,
                $event?->consentWithheld === true,
            );
        }

        return [$convId, $conversionNew, $dedupeKey];
    }

    /**
     * Give an outcome that has no ledger row the row it has on the
     * subject's click: the one a withdrawn credit retired, revived (the
     * outbox settles the retraction that retirement queued and never
     * re-announces it), or, when this click never had one, a first write.
     *
     * @param array{payable: bool, units: int|null, source: string, note: string|null, notify: bool, install: bool, name: string, too_fast: bool} $v
     * @param array{ledger: list<array<string, mixed>>, clicks: array<int, true>, notices: list<array<string, mixed>>} $post
     * @return array{0: int, 1: bool, 2: string|null} the conversion id, whether the row is new, and its dedupe key
     */
    private function attachLedgerRow(int $userId, GoalSubject $subject, Outcome $o, ?GoalEvent $event, array $v, int $outcomeId, array &$post): array
    {
        if ($subject->clickId === null) {
            throw new \LogicException('a ledger row is attached only on a click');
        }
        $key = self::dedupeKeyFor($o, $v['install'], $subject);
        // UNIQUE (click_id, dedupe_key) ignores `deleted`: a retired row
        // still holds the slot, so it is found here and never written twice.
        $stmt = $this->conn->prepareWrite('SELECT conv_id FROM 202_conversion_logs WHERE click_id = ? AND dedupe_key = ? AND user_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'isi', [$subject->clickId, $key, $userId]);
        $found = $this->conn->fetchOne($stmt);
        if ($found === null) {
            return $this->recordLedgerRow($userId, $subject, $o, $event, $v, $outcomeId, $post);
        }
        $convId = (int) $found['conv_id'];
        try {
            $changed = $this->conversions->reviveGoalRowInTransaction($convId, $userId, $subject->clickId, $key);
        } catch (LedgerIntegrityException $e) {
            throw new GoalEngineException(
                'outcome ' . $outcomeId . ' cannot take conversion ' . $convId . ': ' . $e->getMessage(),
                GoalEngineException::INTEGRITY,
                [],
                $e
            );
        }
        if ($changed !== null) {
            $post['clicks'][$changed] = true;
            $this->outbox->onRevived($userId, $convId);
        }
        $link = $this->conn->prepareWrite('UPDATE 202_goal_outcomes SET conversion_id = ? WHERE outcome_id = ?');
        $this->conn->bind($link, 'ii', [$convId, $outcomeId]);
        $this->conn->executeUpdate($link);

        return [$convId, false, $key];
    }

    /**
     * Rewrite what an outcome row says about its credit: its campaign, its
     * value and payability as valuation() decides them now — given the row
     * itself as $decided, so a held outcome stays held (FastGoalPolicy) —
     * and the ledger row it names.
     *
     * @param array{payable: bool, units: int|null, source: string, note: string|null, notify: bool, install: bool, name: string, too_fast: bool} $v
     */
    private function restate(int $outcomeId, GoalSubject $subject, array $v, ?int $convId): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_goal_outcomes SET conversion_id = ?, campaign_id = ?, payable = ?, too_fast = ?, value = ?, value_source = ?, value_note = ?
             WHERE outcome_id = ?'
        );
        $this->conn->bind($stmt, 'iiiisssi', [
            $convId, $subject->campaignId, $v['payable'] ? 1 : 0, $v['too_fast'] ? 1 : 0,
            $v['units'] === null ? null : Amount::fromUnits($v['units']), $v['source'], $v['note'], $outcomeId,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Re-decide an install's credit after its trust changed under a live
     * registration policy (accept_test_signals). Only a trusted, attributed
     * install lends its click to its outcomes (installSubject()), so a trust
     * bit flipped on a stored install moves what it reached onto or off its
     * click. Runs in the caller's transaction, which has already written the
     * new bit and holds the install row.
     *
     * - Credit withdrawn: each live outcome's ledger row is retired as a
     *   re-evaluation retires one (a notification not yet sent is
     *   cancelled, one that went out is followed by a retraction), and the
     *   outcome stays live for the funnel, valued as a click-less outcome.
     *   Outcomes of goals the install reached only through its click's
     *   campaign are retired with their rows.
     * - Credit granted: each live outcome gains its row on the click — the
     *   one a withdrawal retired, revived, or a first write, paid and
     *   notified as one — and the click's campaign goals are evaluated.
     *
     * Idempotent: an outcome already bound as the subject's credit says is
     * left as it is.
     *
     * @return array{post: array{ledger: list<array<string, mixed>>, clicks: array<int, true>, notices: list<array<string, mixed>>}, install_conversion_id: int|null}
     */
    public function recreditInstallInTransaction(int $userId, int $installRowId): array
    {
        return $this->conn->joinTransaction(fn (): array => $this->recreditInstallLocked($userId, $installRowId));
    }

    /**
     * recreditInstallInTransaction()'s work, in the caller's transaction.
     *
     * @return array{post: array{ledger: list<array<string, mixed>>, clicks: array<int, true>,
     *               notices: list<array<string, mixed>>}, install_conversion_id: int|null}
     */
    private function recreditInstallLocked(int $userId, int $installRowId): array
    {
        $now = $this->now();
        $post = ['ledger' => [], 'clicks' => [], 'notices' => []];
        $subject = $this->lockedInstallSubject($userId, $installRowId, null);
        $row = $this->lockSubject($userId, $subject, $now);
        $subject = $subject->withRebases(self::decodeRebases($row));
        $events = $this->loadEvents($subject);
        $specs = $this->specsFor($userId, $subject);
        $evaluation = GoalEvaluator::evaluateAll($specs, $subject, $events);
        $plan = $this->plan($userId, $subject, $evaluation->outcomes, null, false);
        if ($subject->clickId === null) {
            $inSet = array_map(static fn (GoalSpec $s): int => $s->goalId, $specs);
            $campaignOnly = array_values(array_diff($this->clickCampaignGoals($userId, $subject, $installRowId), $inSet));
            if ($campaignOnly !== []) {
                $gone = $this->plan($userId, $subject, [], $campaignOnly, true);
                $plan['retire'] = [...$plan['retire'], ...$gone['retire']];
            }
        }

        $recomputed = [];
        foreach ($evaluation->outcomes as $o) {
            $recomputed[$o->goalId . ':' . $o->version . ':' . $o->n] = $o;
        }
        $eventsById = [];
        foreach ($events as $event) {
            $eventsById[$event->eventId] = $event;
        }
        $terms = $subject->campaignId !== null ? $this->goals->campaignTerms($subject->campaignId, $userId) : [];
        foreach ($plan['keep'] as $key => $stored) {
            $o = $recomputed[$key];
            $event = $eventsById[$o->eventId] ?? null;
            $convId = $stored['conversion_id'] !== null ? (int) $stored['conversion_id'] : null;
            if ($subject->clickId === null) {
                if ($convId === null) {
                    continue;
                }
                $this->outbox->onReplaced($userId, $convId, null);
                try {
                    $changed = $this->conversions->retireGoalRowInTransaction($convId, $userId, SupersededReason::REEVALUATION);
                } catch (LedgerIntegrityException $e) {
                    throw new GoalEngineException(
                        'outcome ' . (int) $stored['outcome_id'] . '\'s conversion ' . $convId . ' cannot be retired: ' . $e->getMessage(),
                        GoalEngineException::INTEGRITY,
                        [],
                        $e
                    );
                }
                if ($changed !== null) {
                    $post['clicks'][$changed] = true;
                }
                $this->restate((int) $stored['outcome_id'], $subject, $this->valuation($userId, $subject, $o, null, $event, $stored), null);
                continue;
            }
            if ($convId !== null) {
                continue;
            }
            $v = $this->valuation($userId, $subject, $o, $terms[$o->goalId] ?? null, $event, $stored);
            [$convId, $new] = $this->attachLedgerRow($userId, $subject, $o, $event, $v, (int) $stored['outcome_id'], $post);
            $this->restate((int) $stored['outcome_id'], $subject, $v, $convId);
            if ($new) {
                // Plan §5.7 (2): a row for an n an earlier row was announced
                // for is a correction there, not a second `reached`.
                $prior = array_keys($this->rowsForN($userId, $subject, $o, $convId));
                if ($prior !== []) {
                    $this->outbox->onAnnouncedBefore($userId, $convId, $prior);
                }
            }
        }
        $this->execute($userId, $subject, $plan, $events, SupersededReason::REEVALUATION, $now, $post);
        $this->replaceProgress($userId, $subject, $evaluation->state);

        $installConversion = null;
        foreach ($specs as $spec) {
            if ($spec->builtin !== MysqlGoalRepository::BUILTIN_INSTALL) {
                continue;
            }
            foreach ($this->goals->liveOutcomes($userId, ['subject_type' => $subject->type, 'subject_id' => $subject->id, 'goal_id' => $spec->goalId], 10) as $outcome) {
                if ($outcome['conversion_id'] !== null) {
                    $installConversion = (int) $outcome['conversion_id'];
                }
            }
        }

        return ['post' => $post, 'install_conversion_id' => $installConversion];
    }

    /**
     * The goals an install evaluates only because of its click's campaign:
     * the campaign's goal set minus the registration's and the account's.
     *
     * @return list<int>
     */
    private function clickCampaignGoals(int $userId, GoalSubject $subject, int $installRowId): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT c.aff_campaign_id FROM 202_app_installs i
             JOIN 202_clicks c ON c.click_id = i.click_id AND c.user_id = i.user_id
             LEFT JOIN 202_clicks_rotator cro ON cro.click_id = c.click_id
             WHERE i.install_row_id = ? AND i.user_id = ? ' . LatestVisit::orderBy('c', 'cro') . ' LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$installRowId, $userId]);
        $click = $this->conn->fetchOne($stmt);
        if ($click === null || $subject->registrationId === null) {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn (GoalSpec $s): int => $s->goalId,
            $this->goals->specsForInstall($userId, $subject->registrationId, (int) $click['aff_campaign_id'])
        )));
    }

    /**
     * The ledger rows of every other outcome ever written for this
     * outcome's (subject, goal, n) — retired ones and every version
     * included, since what a network was told outlives the row that told
     * it (plan §5.7 (2)) — each with whether it was payable (a row that
     * never paid was never announced).
     *
     * @return array<int, bool> conversion id => payable
     */
    private function rowsForN(int $userId, GoalSubject $subject, Outcome $o, int $convId): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT conversion_id, payable FROM 202_goal_outcomes
             WHERE user_id = ? AND subject_type = ? AND subject_id = ? AND goal_id = ? AND n = ? AND conversion_id IS NOT NULL AND conversion_id <> ?
             ORDER BY outcome_id'
        );
        $this->conn->bind($stmt, 'isiiii', [$userId, $subject->type, $subject->id, $o->goalId, $o->n, $convId]);
        $out = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $out[(int) $row['conversion_id']] = ($out[(int) $row['conversion_id']] ?? false) || (int) $row['payable'] === 1;
        }

        return $out;
    }

    /**
     * What a written outcome is, for the notifier (see OutcomeNotifier for
     * the kinds). Decided in the transaction that knows which rows are
     * replacements, after the outbox has settled them, so no caller can
     * announce a replacement as a newly reached outcome.
     *
     * With server-to-server postbacks queued, the outbox is the record:
     * `reached` when a queued, sent or failed row stands for this
     * conversion, `suppressed` (consent_withheld) when its visitor refused
     * consent and the rows were withheld, `suppressed` (replacement) when
     * every one was cancelled.
     * With none queued (no traffic source, or only browser pixels) the
     * decision is structural: a written outcome that follows a retired one
     * ($follows) is a replacement.
     *
     * @param array{outcome_id: int, conversion_id: int|null, revived: bool, conversion_new: bool, payable: bool, amount_units: int|null, transaction_id: string|null, dedupe_key: string|null, notify: bool} $written
     * @return array<string, mixed>
     */
    private function notice(Outcome $o, array $written, GoalSubject $subject, bool $follows): array
    {
        $kind = 'none';
        $reason = null;
        $queued = 0;
        if ($written['payable']) {
            $state = $written['conversion_id'] !== null ? $this->outbox->reachedState($written['conversion_id']) : ['total' => 0, 'live' => 0, 'pending' => 0, 'withheld' => 0];
            if (!$written['notify']) {
                $kind = 'off';
            } elseif ($subject->clickId === null) {
                [$kind, $reason] = ['suppressed', 'no_click'];
            } elseif ($written['revived'] || !$written['conversion_new']) {
                [$kind, $reason] = ['suppressed', 'replacement'];
            } elseif ($state['total'] > 0) {
                [$kind, $reason] = match (true) {
                    $state['live'] > 0 => ['reached', null],
                    // The visitor refused consent: nothing is told to the traffic source (AdPlatformConsent).
                    $state['withheld'] > 0 => ['suppressed', 'consent_withheld'],
                    default => ['suppressed', 'replacement'],
                };
                $queued = $state['pending'];
            } elseif ($follows) {
                [$kind, $reason] = ['suppressed', 'replacement'];
            } else {
                $kind = 'reached';
            }
        }

        return [
            'goal_id' => $o->goalId,
            'version' => $o->version,
            'n' => $o->n,
            'event_id' => $o->eventId,
            'outcome_id' => $written['outcome_id'],
            'conversion_id' => $written['conversion_id'],
            'payable' => $written['payable'],
            'amount' => $written['amount_units'] === null ? null : Amount::fromUnits($written['amount_units']),
            'transaction_id' => $written['transaction_id'],
            'dedupe_key' => $written['dedupe_key'],
            'kind' => $kind,
            'reason' => $reason,
            'queued' => $queued,
        ];
    }

    /**
     * Whether an outcome pays on this campaign, and how much (see the class
     * docblock).
     *
     * @param array<string, mixed>|null $term
     * @return array{0: bool, 1: int|null, 2: string, 3: string|null} payable, amount units, value source, note
     */
    public static function payability(Outcome $o, ?array $term, ?GoalEvent $event): array
    {
        if (!$o->isEligible()) {
            return [false, $o->valueUnits, $o->valueSource, $o->valueNote];
        }
        if ($term === null) {
            return [false, $o->valueUnits, $o->valueSource, $o->valueNote ?? 'not_payable_on_campaign'];
        }
        if ($term['payout'] !== null && $term['payout'] !== '') {
            return [true, Amount::toUnits((string) $term['payout']), 'payout', null];
        }
        if ($o->valueSource === Outcome::SOURCE_FIXED) {
            return [true, $o->valueUnits, $o->valueSource, null];
        }
        if ($o->valueSource === Outcome::SOURCE_NONE) {
            return [false, null, $o->valueSource, null];
        }
        if ($o->valueUnits === null) {
            return [false, null, $o->valueSource, $o->valueNote];
        }
        if ($event === null || !$event->revenueTrusted) {
            return [false, $o->valueUnits, $o->valueSource, 'untrusted_value'];
        }

        return [true, $o->valueUnits, $o->valueSource, null];
    }

    /**
     * What the built-in install goal's outcome pays on the click's campaign
     * (plan §5.5, §9 decision 1):
     * - the campaign lists no goals at all: payable, at its default payout;
     * - the campaign lists the install goal: payable, at the listed payout
     *   or, when none is listed, the default payout;
     * - the campaign lists other goals but not this one: tracked, not paid
     *   (`not_payable_on_campaign`) — turning install off is a campaign
     *   setting, not a global one.
     *
     * @param array<int, array<string, mixed>> $campaignTerms the campaign's campaign_goals rows by goal id
     * @param array<string, mixed>|null $term this goal's row among them
     * @return array{0: bool, 1: int|null, 2: string, 3: string|null}
     */
    public static function installPayability(Outcome $o, ?int $campaignId, array $campaignTerms, ?array $term, string $defaultPayout): array
    {
        if (!$o->isEligible()) {
            return [false, null, 'install', $o->valueNote];
        }
        if ($campaignId === null) {
            // No click, so no campaign to pay: the funnel counts the install.
            return [false, null, 'install', null];
        }
        if ($term !== null && $term['payout'] !== null && $term['payout'] !== '') {
            return [true, Amount::toUnits((string) $term['payout']), 'payout', null];
        }
        if ($term !== null || $campaignTerms === []) {
            return [true, Amount::toUnits($defaultPayout), 'campaign_default', null];
        }

        return [false, Amount::toUnits($defaultPayout), 'campaign_default', 'not_payable_on_campaign'];
    }

    /** @return array{name: string, builtin: string|null} */
    private function goalMeta(int $goalId): array
    {
        if (!isset($this->goalMeta[$goalId])) {
            $stmt = $this->conn->prepareWrite('SELECT name, builtin FROM 202_goals WHERE goal_id = ? LIMIT 1');
            $this->conn->bind($stmt, 'i', [$goalId]);
            $row = $this->conn->fetchOne($stmt);
            if ($row === null) {
                throw new GoalEngineException('goal ' . $goalId . ' is gone; its outcome cannot be recorded', GoalEngineException::INTEGRITY);
            }
            $this->goalMeta[$goalId] = ['name' => (string) $row['name'], 'builtin' => $row['builtin'] !== null ? (string) $row['builtin'] : null];
        }

        return $this->goalMeta[$goalId];
    }

    /**
     * What follows a commit that included recordInTransaction() rows: the
     * report rows. Public for the callers that hold
     * the transaction themselves (the Android intake and its settler).
     *
     * @param array{ledger: list<array<string, mixed>>, clicks: array<int, true>} $post
     */
    public function finishCommitted(int $userId, array $post): void
    {
        $this->finishLedger($userId, $post);
    }

    /**
     * The report rows of a committed transaction.
     *
     * @param array{ledger: list<array<string, mixed>>, clicks: array<int, true>} $post
     */
    private function finishLedger(int $userId, array $post): void
    {
        foreach ($post['ledger'] as $recorded) {
            $this->conversions->afterRecordInTransaction($userId, $recorded);
            unset($post['clicks'][(int) $recorded['_prepared']['clickId']]);
        }
        foreach (array_keys($post['clicks']) as $clickId) {
            $this->conversions->refreshClickReport($clickId);
        }
    }

    /**
     * The committed transaction's follow-ups: report rows, bridge events,
     * then the notifier. Nothing here may make the write look failed — it
     * has committed — so a notifier that throws is logged and its notices
     * are reported as `failed` (CLAUDE.md #13: a caller must not retry a
     * write because its announcement failed).
     *
     * @param array{ledger: list<array<string, mixed>>, clicks: array<int, true>, notices: list<array<string, mixed>>} $post
     * @return list<array<string, mixed>> what the notifier did
     */
    private function afterCommit(int $userId, GoalSubject $subject, array $post): array
    {
        $this->finishLedger($userId, $post);
        if ($this->notifier === null || $post['notices'] === []) {
            return [];
        }
        try {
            return $this->notifier->notify($userId, $subject, $post['notices']);
        } catch (Throwable $e) {
            error_log('p202 goals: notifying the traffic source for ' . $subject->type . ' ' . $subject->id . ' failed: ' . $e->getMessage());

            return array_map(static fn (array $n): array => [
                'goal_id' => $n['goal_id'], 'n' => $n['n'], 'outcome_id' => $n['outcome_id'], 'kind' => $n['kind'],
                'status' => $n['kind'] === 'reached' ? 'failed' : 'not_sent',
            ], $post['notices']);
        }
    }

    // ─── Subject state ──────────────────────────────────────────────

    /** @return array<string, mixed> the subject row, locked (created on first sight) */
    private function lockSubject(int $userId, GoalSubject $subject, int $now): array
    {
        $insert = $this->conn->prepareWrite(
            'INSERT INTO 202_goal_subjects (subject_type, subject_id, user_id, event_count, created_at, updated_at)
             VALUES (?, ?, ?, 0, ?, ?) ON DUPLICATE KEY UPDATE subject_id = subject_id'
        );
        $this->conn->bind($insert, 'siiii', [$subject->type, $subject->id, $userId, $now, $now]);
        $this->conn->executeUpdate($insert);

        $stmt = $this->conn->prepareWrite('SELECT * FROM 202_goal_subjects WHERE subject_type = ? AND subject_id = ? LIMIT 1 FOR UPDATE');
        $this->conn->bind($stmt, 'si', [$subject->type, $subject->id]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new GoalEngineException('the goal subject row could not be locked', GoalEngineException::INTEGRITY);
        }
        if ((int) $row['user_id'] !== $userId) {
            throw new GoalEngineException(ucfirst($subject->type) . ' ' . $subject->id . ' not found', GoalEngineException::NOT_FOUND);
        }

        return $row;
    }

    /**
     * Read the versions applied by explicit re-evaluation. Historical
     * reports need the same subject overrides as event replay.
     *
     * @param array<string, mixed> $row
     * @return array<int, int> goal ID to applied version
     */
    public static function decodeRebases(array $row): array
    {
        $raw = $row['rebases'] ?? null;
        if ($raw === null || $raw === '') {
            return [];
        }
        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            throw new GoalEngineException(
                'goal subject ' . ($row['subject_type'] ?? '?') . ' ' . ($row['subject_id'] ?? '?') . ' has unreadable rebases: ' . (string) $raw,
                GoalEngineException::INTEGRITY
            );
        }
        $out = [];
        foreach ($decoded as $goalId => $version) {
            if (!is_int($version) || (int) $goalId <= 0 || (string) (int) $goalId !== (string) $goalId) {
                throw new GoalEngineException(
                    'goal subject ' . ($row['subject_type'] ?? '?') . ' ' . ($row['subject_id'] ?? '?') . ' has unreadable rebases: ' . (string) $raw,
                    GoalEngineException::INTEGRITY
                );
            }
            $out[(int) $goalId] = $version;
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    private static function lastEvent(array $row): ?GoalEvent
    {
        if ((int) ($row['event_count'] ?? 0) === 0 || $row['last_event_id'] === null) {
            return null;
        }
        $effective = (int) $row['last_effective_at'];

        return new GoalEvent((string) $row['last_event_id'], null, $effective, (int) $row['last_received_at'], [], null, false, null);
    }

    /**
     * Which of these event ids the subject already holds — a plain read,
     * outside any lock. For a caller deciding what a batch will cost before
     * it is ingested (InstallEventsIntake's event cap): an id read here as
     * stored stays stored, and one read as new that another request stores
     * first comes back from ingest() among its duplicates, not accepted.
     *
     * @param list<string> $eventIds
     * @return list<string>
     */
    public function storedEventIds(GoalSubject $subject, array $eventIds): array
    {
        return array_map('strval', array_keys($this->storedFingerprints($subject, array_values(array_unique($eventIds)))));
    }

    /**
     * @param list<string> $eventIds
     * @return array<string, array{fingerprint: string, occurred_at: int, trusted: bool}> event id => its stored identity
     */
    private function storedFingerprints(GoalSubject $subject, array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($eventIds, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->conn->prepareWrite(
                "SELECT event_id, fingerprint, occurred_at, revenue_trusted FROM 202_goal_events WHERE subject_type = ? AND subject_id = ? AND event_id IN ($marks)"
            );
            $this->conn->bind($stmt, 'si' . str_repeat('s', count($chunk)), [$subject->type, $subject->id, ...$chunk]);
            foreach ($this->conn->fetchAll($stmt) as $row) {
                $out[(string) $row['event_id']] = [
                    'fingerprint' => (string) $row['fingerprint'], 'occurred_at' => (int) $row['occurred_at'],
                    'trusted' => (bool) $row['revenue_trusted'],
                ];
            }
        }

        return $out;
    }

    private function insertEvent(int $userId, GoalSubject $subject, GoalEvent $event): void
    {
        [$stmt, $named] = MatchMethod::prepareInsert(
            $this->conn,
            'INSERT INTO 202_goal_events
                (subject_type, subject_id, user_id, event_id, name, properties, revenue, currency, revenue_trusted, transaction_id,
                 occurred_at, received_at, fingerprint, match_method)
             VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?)',
            'INSERT INTO 202_goal_events
                (subject_type, subject_id, user_id, event_id, name, properties, revenue, currency, revenue_trusted, transaction_id,
                 occurred_at, received_at, fingerprint)
             VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?)'
        );
        $row = [
            $subject->type, $subject->id, $userId, $event->eventId, (string) $event->name,
            json_encode((object) $event->storedProperties(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $event->revenue === null ? null : json_encode($event->revenue, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            $event->revenueTrusted ? 1 : 0, $event->transactionId,
            $event->occurredAt, $event->receivedAt, $event->fingerprint(),
        ];
        if ($named) {
            $row[] = $event->matchMethod->value;
        }
        $this->conn->bind($stmt, $named ? 'siissssisiiss' : 'siissssisiis', $row);
        $this->conn->executeUpdate($stmt);
        // The request's refusal is stored with its event, in its transaction,
        // for every later evaluation (a replay, a re-evaluation) to carry.
        // Before the 1.9.80 upgrade adds the column no destination exists.
        if ($event->consentWithheld && ConsentWithheld::goalEventsColumnPresent($this->conn)) {
            $refused = $this->conn->prepareWrite('UPDATE 202_goal_events SET consent_withheld = 1'
                . ' WHERE subject_type = ? AND subject_id = ? AND event_id = ?');
            $this->conn->bind($refused, 'sis', [$subject->type, $subject->id, $event->eventId]);
            if ($this->conn->executeUpdate($refused) !== 1) {
                throw new GoalEngineException(
                    'event "' . $event->eventId . '" was not stored with its refusal',
                    GoalEngineException::INTEGRITY
                );
            }
        }
        if ($event->consentWithheld) {
            $this->refuseSubjectsClick($subject, $event->occurredAt);
        }
        // What its request proved, for every later evaluation to carry too.
        if ($event->confirmedBy !== ConfirmedBy::NOT_RECORDED && ConfirmedBy::goalEventsColumnPresent($this->conn)) {
            $proved = $this->conn->prepareWrite('UPDATE 202_goal_events SET confirmed_by = ?'
                . ' WHERE subject_type = ? AND subject_id = ? AND event_id = ? AND user_id = ?');
            $this->conn->bind($proved, 'ssisi', [$event->confirmedBy->value, $subject->type, $subject->id, $event->eventId, $userId]);
            $this->conn->executeUpdate($proved);
        }
    }

    /**
     * A goal event whose own request refused refuses the click its subject is
     * credited to (ConsentRefusal), so no conversion of that click is sent,
     * whichever goal or request it came from. current() locked that click; an
     * install credited to no click has none to refuse.
     */
    private function refuseSubjectsClick(GoalSubject $subject, int $at): void
    {
        if ($subject->clickId !== null) {
            ConsentRefusal::record($this->conn, $subject->clickId, $at);
        }
    }

    /** The visit ledger row $convId of the account credits (its click_time). */
    private function creditedVisit(int $userId, int $convId): int
    {
        $stmt = $this->conn->prepareWrite('SELECT click_time FROM 202_conversion_logs'
            . ' WHERE conv_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'ii', [$convId, $userId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new GoalEngineException(
                'conversion ' . $convId . ' of a retired outcome is gone',
                GoalEngineException::INTEGRITY
            );
        }

        return (int) $row['click_time'];
    }

    /**
     * A stored event reported again by a request that refused consent: the
     * event, every ledger row its outcomes wrote and the subject's click are
     * refused from now on (Ledger\ConsentWithheld, ConsentRefusal), in the
     * ingest's transaction; nothing sets them back. A delivery already sent stays sent. Before the 1.9.80
     * upgrade adds the columns there is no destination to keep them from.
     */
    private function tightenStoredEvent(int $userId, GoalSubject $subject, string $eventId): void
    {
        $this->refuseSubjectsClick($subject, $this->now());
        if (ConsentWithheld::goalEventsColumnPresent($this->conn)) {
            $stmt = $this->conn->prepareWrite('UPDATE 202_goal_events SET consent_withheld = 1'
                . ' WHERE subject_type = ? AND subject_id = ? AND event_id = ? AND user_id = ?'
                . ' AND consent_withheld = 0');
            $this->conn->bind($stmt, 'sisi', [$subject->type, $subject->id, $eventId, $userId]);
            $this->conn->executeUpdate($stmt);
        }
        $this->conversions->withholdGoalRowsInTransaction($userId, $this->conversionsReachedBy($userId, $subject, $eventId));
    }

    /**
     * A stored event an authenticated request reported again: it, and every
     * ledger row its outcomes wrote, are confirmed from now on (BotHold), in
     * the ingest's transaction. Nothing takes that back.
     */
    private function confirmStoredEvent(int $userId, GoalSubject $subject, string $eventId, ConfirmedBy $by): void
    {
        if (ConfirmedBy::goalEventsColumnPresent($this->conn)) {
            $stmt = $this->conn->prepareWrite('UPDATE 202_goal_events SET confirmed_by = ?'
                . ' WHERE subject_type = ? AND subject_id = ? AND event_id = ? AND user_id = ?'
                . " AND confirmed_by IN ('', 'none')");
            $this->conn->bind($stmt, 'ssisi', [$by->value, $subject->type, $subject->id, $eventId, $userId]);
            $this->conn->executeUpdate($stmt);
        }
        $this->conversions->confirmGoalRowsInTransaction($userId, $this->conversionsReachedBy($userId, $subject, $eventId), $by);
    }

    /** @return list<int> the ledger rows of the outcomes this stored event reached that stand */
    private function conversionsReachedBy(int $userId, GoalSubject $subject, string $eventId): array
    {
        $convIds = [];
        $filters = ['subject_type' => $subject->type, 'subject_id' => $subject->id];
        foreach ($this->allLiveOutcomes($userId, $subject, $filters, false) as $row) {
            if ((string) $row['event_id'] === $eventId && $row['conversion_id'] !== null) {
                $convIds[] = (int) $row['conversion_id'];
            }
        }

        return $convIds;
    }

    /** @return list<GoalEvent> */
    private function loadEvents(GoalSubject $subject): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT * FROM 202_goal_events WHERE subject_type = ? AND subject_id = ? ORDER BY event_row_id'
        );
        $this->conn->bind($stmt, 'si', [$subject->type, $subject->id]);

        return array_map([self::class, 'eventFromRow'], $this->conn->fetchAll($stmt));
    }

    private function loadEvent(GoalSubject $subject, string $eventId): GoalEvent
    {
        $stmt = $this->conn->prepareWrite('SELECT * FROM 202_goal_events WHERE subject_type = ? AND subject_id = ? AND event_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'sis', [$subject->type, $subject->id, $eventId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new GoalEngineException('event "' . $eventId . '" of ' . $subject->type . ' ' . $subject->id . ' is not stored', GoalEngineException::INTEGRITY);
        }

        return self::eventFromRow($row);
    }

    /** @param array<string, mixed> $row */
    public static function eventFromRow(array $row): GoalEvent
    {
        $where = 'goal event row ' . (int) $row['event_row_id'];
        $props = json_decode((string) $row['properties'], true);
        if (!is_array($props)) {
            throw new GoalEngineException($where . ' has unreadable properties', GoalEngineException::INTEGRITY);
        }
        $revenue = null;
        if ($row['revenue'] !== null) {
            $revenue = json_decode((string) $row['revenue'], true);
            if (!is_int($revenue) && !is_float($revenue)) {
                throw new GoalEngineException($where . ' has unreadable revenue "' . (string) $row['revenue'] . '"', GoalEngineException::INTEGRITY);
            }
        }

        // No column at all is a table the 1.9.79 upgrade has not reached
        // (SELECT * reads what is there), whose events it will give unknown.
        try {
            $matchMethod = array_key_exists('match_method', $row)
                ? MatchMethod::fromStored($row['match_method'], $where)
                : MatchMethod::UNKNOWN;
        } catch (LedgerIntegrityException $e) {
            throw new GoalEngineException($e->getMessage(), GoalEngineException::INTEGRITY, [], $e);
        }

        $api = ($props[GoalEvent::API_MARKER] ?? false) === true;
        unset($props[GoalEvent::API_MARKER]);
        /** @var array<string, string|int|float|bool> $props */
        return new GoalEvent(
            (string) $row['event_id'],
            (string) $row['name'],
            (int) $row['occurred_at'],
            (int) $row['received_at'],
            $props,
            $revenue,
            (int) $row['revenue_trusted'] === 1,
            $row['transaction_id'] !== null ? (string) $row['transaction_id'] : null,
            false,
            false,
            $matchMethod,
            // A refusal stored with it; no column (before the 1.9.80 upgrade) is none.
            consentWithheld: (string) ($row['consent_withheld'] ?? '0') !== '0',
            viaApi: $api,
            // No column (before the 1.9.80 upgrade) is not recorded.
            confirmedBy: ConfirmedBy::fromStored($row['confirmed_by'] ?? null),
        );
    }

    private function loadState(int $userId, GoalSubject $subject): EvaluationState
    {
        $state = new EvaluationState();
        $stmt = $this->conn->prepareWrite(
            'SELECT goal_id, goal_version, `count`, `sum`, times_reached, reached_at FROM 202_goal_progress WHERE subject_type = ? AND subject_id = ?'
        );
        $this->conn->bind($stmt, 'si', [$subject->type, $subject->id]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $p = &$state->entry((int) $row['goal_id'], (int) $row['goal_version']);
            $p['count'] = (int) $row['count'];
            $p['sum'] = Amount::toUnits((string) $row['sum']);
            $p['times'] = (int) $row['times_reached'];
            $p['reached_at'] = $row['reached_at'] !== null ? (int) $row['reached_at'] : null;
            unset($p);
        }
        foreach ($this->allLiveOutcomes($userId, $subject, ['subject_type' => $subject->type, 'subject_id' => $subject->id], false) as $row) {
            if ($row['ineligible_reason'] === null) {
                $state->reached[(int) $row['goal_id']] = true;
            }
        }

        return $state;
    }

    /**
     * Every live outcome a filter matches for one subject, or a refusal: a
     * read that stopped at its limit is not "all" (CLAUDE.md #1 — a short
     * read must not look like a complete one).
     *
     * @param array{goal_id?: int, subject_type?: string, subject_id?: int, goal_ids?: list<int>} $filters
     * @return list<array<string, mixed>>
     */
    private function allLiveOutcomes(int $userId, GoalSubject $subject, array $filters, bool $lock): array
    {
        // Locked only when there are any (writeOutcome()). The first look
        // misses none: every writer locks the subject's click or install
        // before its transaction reads anything (current(), LockedInstall).
        $rows = $this->goals->liveOutcomes($userId, $filters, self::MAX_LIVE_OUTCOMES_PER_SUBJECT + 1);
        if ($lock && $rows !== []) {
            $rows = $this->goals->liveOutcomes($userId, $filters, self::MAX_LIVE_OUTCOMES_PER_SUBJECT + 1, 0, true);
        }
        if (count($rows) > self::MAX_LIVE_OUTCOMES_PER_SUBJECT) {
            throw new GoalEngineException(
                $subject->type . ' ' . $subject->id . ' has more than ' . self::MAX_LIVE_OUTCOMES_PER_SUBJECT
                . ' live goal outcomes; it cannot be reconciled',
                GoalEngineException::INTEGRITY
            );
        }

        return $rows;
    }

    private function replaceProgress(int $userId, GoalSubject $subject, EvaluationState $state): void
    {
        // A delete that finds nothing locks the gap, as a locking read does.
        $any = $this->conn->prepareWrite('SELECT 1 FROM 202_goal_progress WHERE subject_type = ? AND subject_id = ? LIMIT 1');
        $this->conn->bind($any, 'si', [$subject->type, $subject->id]);
        if ($this->conn->fetchOne($any) !== null) {
            $stmt = $this->conn->prepareWrite('DELETE FROM 202_goal_progress WHERE subject_type = ? AND subject_id = ?');
            $this->conn->bind($stmt, 'si', [$subject->type, $subject->id]);
            $this->conn->executeUpdate($stmt);
        }
        $this->upsertProgress($userId, $subject, $state);
    }

    /**
     * Replace the progress of some goals only — the ones a re-evaluation
     * reconciled — leaving every other goal's progress, and a frozen goal
     * version's, as stored.
     *
     * @param list<int> $goals
     * @param array<string, true> $frozen "goal:version" => true
     */
    private function replaceProgressOf(int $userId, GoalSubject $subject, EvaluationState $state, array $goals, array $frozen): void
    {
        foreach ($goals as $goalId) {
            $keep = [];
            foreach (array_keys($frozen) as $key) {
                [$g, $v] = array_map('intval', explode(':', $key));
                if ($g === $goalId) {
                    $keep[] = $v;
                }
            }
            $sql = 'DELETE FROM 202_goal_progress WHERE subject_type = ? AND subject_id = ? AND goal_id = ?'
                . ($keep === [] ? '' : ' AND goal_version NOT IN (' . implode(',', array_fill(0, count($keep), '?')) . ')');
            $stmt = $this->conn->prepareWrite($sql);
            $this->conn->bind($stmt, 'sii' . str_repeat('i', count($keep)), [$subject->type, $subject->id, $goalId, ...$keep]);
            $this->conn->executeUpdate($stmt);
        }
        $only = new EvaluationState();
        foreach ($state->progress as $key => $p) {
            if (in_array($p['goal_id'], $goals, true) && !isset($frozen[$p['goal_id'] . ':' . $p['version']])) {
                $only->progress[$key] = $p;
            }
        }
        $this->upsertProgress($userId, $subject, $only);
    }

    private function upsertProgress(int $userId, GoalSubject $subject, EvaluationState $state): void
    {
        foreach ($state->progress as $p) {
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_goal_progress (subject_type, subject_id, goal_id, goal_version, user_id, `count`, `sum`, times_reached, reached_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE `count` = VALUES(`count`), `sum` = VALUES(`sum`),
                    times_reached = VALUES(times_reached), reached_at = VALUES(reached_at)'
            );
            $this->conn->bind($stmt, 'siiiiisii', [
                $subject->type, $subject->id, $p['goal_id'], $p['version'], $userId,
                $p['count'], Amount::fromUnits($p['sum']), $p['times'], $p['reached_at'],
            ]);
            $this->conn->executeUpdate($stmt);
        }
    }
}
